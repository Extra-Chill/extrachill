#!/usr/bin/env python3
"""Defer the monorepo deploy while a release train is unfinished (#2714).

Merged changes are released after a 60 minute wait, one component at a time in
one Release run (#2871). A deploy that runs before every component a merge
touched is released ships a partial train. On 2026-12-19 that sent the consumer
extrachill-users v0.93.0 to production 15 minutes before its providers
(extrachill-events v0.186.0 and extrachill-network v2.57.0), and about 850 page
loads returned 500.

"Unreleased" uses Release's own rule rather than a copy of it. The functions
come from homeboy-action's run-monorepo-releases.py (discover, release_tags,
last_tag, unchanged_since_release, incomplete_release), the script that
release.yml@v2 runs to decide which components to release. They run on main's tip
in a detached worktree.

That rule is broader than what Homeboy will actually release. A component
whose only commits since its tag are docs (no-releasable-commits), or that holds
back a breaking change (major-requires-flag), keeps "unreleased" commits
forever. Treating those as pending would block every monorepo deploy, so a
component counts only when its unreleased commits are newer than what the latest
successful full Release run evaluated. That is main's tip when its release job
ran, not the commit that triggered it (see evaluated_head). Single-component and
dry runs evaluate nothing for the other components.

With pending components, the monorepo deploy is deferred when either holds:
  - A Release run is queued or running. Its completion triggers the Deploy that
    ships the train. A run waiting for its timer does not count (see HELD).
  - A pending commit is already released for another component it touched: a
    Release run failed, was cancelled, or released a single component. The next
    full Release run finishes the train.
Otherwise the pending commits are just waiting for the next Release run.
Nothing released depends on them, so the latest releases ship as usual.

A failed Release run starts a deploy as well (#3148), and a component is tagged
before its GitHub Release is published. One that failed in between has no
unreleased commits, yet its release cannot ship. The monorepo deploy is therefore
also deferred, with or without pending components, when such an unfinished release
contains a commit that is already in another component's finished release. Release
commits do not count: one of them touches every component it releases. Only
components tagged since the evaluated commit are looked up, because a successful
full run finishes the releases before it. An unfinished release that shares no
commit with a finished one blocks nothing.

Inputs (environment):
  HOMEBOY_ACTION_DIR  homeboy-action checkout with scripts/release/
  SHA                 main's tip (fetched with tags by "Resolve monorepo source")
  GITHUB_REPOSITORY   owner/repo used to list Release runs and read GitHub
                      Releases, with gh's token in GH_TOKEN
  RELEASE_RUNS_FILE   optional JSON list of workflow runs, used instead of the
                      API (tests)
Outputs (GITHUB_OUTPUT): deferred=true|false, in_flight=<ids>, message=<line>.
"""
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

RULES = 'scripts/release/run-monorepo-releases.py'
FULL_RUN_TITLE = 'Release all'
# Run statuses that release nothing yet. GitHub reports `waiting` while a job
# waits for an environment's protection rules, such as the release window's timer,
# and `pending` while a run waits for a concurrency group. A release job that is
# pending waits for another release, and that run counts itself.
HELD = {'waiting', 'pending'}
RELEASE_SUBJECTS = ('release(', 'release:')


def load_release_rules(action_dir):
    path = Path(action_dir) / RULES
    spec = importlib.util.spec_from_file_location('homeboy_monorepo_releases', path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    # deploy.yml checks out homeboy-action's moving v2 tag, so a function can
    # disappear without a change here.
    for name in ('discover', 'release_tags', 'last_tag', 'unchanged_since_release', 'incomplete_release'):
        if not callable(getattr(module, name, None)):
            raise RuntimeError(f'{path} no longer provides {name}(); update deploy/release-train.py')
    return module


def git(*args, check=True):
    return subprocess.run(['git', *args], capture_output=True, text=True, check=check)


def unreleased_components(rules):
    """(component, path, last tag) rows Release still sees as changed, at HEAD."""
    return [(row['component'], row['path'], rules.last_tag(row['component']))
            for row in rules.discover() if not rules.unchanged_since_release(row)]


def release_runs():
    override = os.environ.get('RELEASE_RUNS_FILE')
    if override:
        return json.loads(Path(override).read_text())
    found = subprocess.run(
        ['gh', 'api', f"repos/{os.environ['GITHUB_REPOSITORY']}/actions/workflows/release.yml/runs"
         '?branch=main&per_page=100', '--jq', '.workflow_runs'],
        capture_output=True, text=True, timeout=60)
    if found.returncode != 0:
        raise RuntimeError(found.stderr.strip() or 'gh api failed')
    return json.loads(found.stdout)


def evaluated_head(runs):
    """Newest commit on main that a successful full Release run evaluated, if known.

    A run releases main's tip when its release job starts, up to an hour after
    head_sha, the commit that triggered it. The API does not report that tip, but
    releases are serial: every release commit made before a full run completed was
    either made by that run or was already on main when it started. A successful
    run evaluated everything below its last release commit.
    """
    # Manual runs may cover one component or be dry runs; release.yml's run-name tells.
    done = [r for r in runs if r.get('status') == 'completed' and r.get('conclusion') == 'success'
            and (r.get('event') != 'workflow_dispatch' or r.get('display_title') == FULL_RUN_TITLE)]
    heads = [sha for sha in {r.get('head_sha') for r in done}
             if sha and git('cat-file', '-e', f'{sha}^{{commit}}', check=False).returncode == 0]
    if not heads:
        return None
    # main is linear, so this is the newest one, whatever order the runs finished in.
    head = git('rev-list', '--topo-order', '--max-count=1', *heads).stdout.strip()
    completed = max(r.get('updated_at') or '' for r in done)
    if completed:
        for line in git('log', f'--before={completed}', '--format=%H %s', f'{head}..HEAD').stdout.splitlines():
            sha, _, subject = line.partition(' ')
            if subject.startswith(RELEASE_SUBJECTS):
                return sha
    return head


def commits(revision, head, path):
    """Commits touching path that are in `revision` but not in `head`."""
    exclude = [f'^{head}'] if head else []
    return set(git('rev-list', revision, *exclude, '--', path).stdout.split())


def not_yet_evaluated(rows, head):
    """{component: commits since its tag that `head` does not contain}, if any."""
    pending = {}
    for component, path, tag in rows:
        found = commits(f'{tag}..HEAD' if tag else 'HEAD', head, path)
        if found:
            pending[component] = found
    return pending


def partly_released(rules, pending, head):
    """Pending components sharing an unreleased commit with a component that released it."""
    released = set()
    for row in rules.discover():
        tag = rules.last_tag(row['component'])
        if tag:
            released |= commits(tag, head, row['path'])
    return [component for component, found in pending.items() if found & released]


def contains(head, tag):
    return bool(head) and git('merge-base', '--is-ancestor', tag, head, check=False).returncode == 0


def is_release_commit(sha):
    return git('log', '-1', '--format=%s', sha).stdout.startswith(RELEASE_SUBJECTS)


def partly_published(rules, head):
    """Components whose unfinished release shares a commit with a finished release."""
    unfinished, finished = [], []
    for row in rules.discover():
        component, path = row['component'], row['path']
        tag, previous = (*rules.release_tags(component), None, None)[:2]
        # incomplete_release makes up to two API calls, so ask only when needed.
        if tag and not contains(head, tag) and rules.incomplete_release(component):
            unfinished.append((component, path, tag, previous))
            tag = previous  # The release that component still ships.
        if tag:
            finished.append((path, tag))
    partial = []
    for component, path, tag, previous in unfinished:
        own = commits(tag, previous, path)
        shared = set()
        for other_path, other_tag in finished:
            shared |= own & commits(other_tag, previous, other_path)
        if not all(is_release_commit(sha) for sha in shared):
            partial.append(component)
    return partial


def decide(rules, runs_loader=release_runs):
    rows = unreleased_components(rules)
    try:
        runs = runs_loader()
    except Exception as error:  # noqa: BLE001 - any failure means unknown Release state.
        ids = [r[0] for r in rows]
        state = f"in flight: {', '.join(ids)}" if ids else 'unknown'
        return True, ids, (f'release train {state}; deferring monorepo deploy '
                           f'(could not read Release runs: {error})')
    head = evaluated_head(runs)
    pending = not_yet_evaluated(rows, head)
    ids = list(pending)
    if pending and any(r.get('status') not in {'completed', *HELD} for r in runs):
        return True, ids, f"release train in flight: {', '.join(ids)}; deferring monorepo deploy"
    partial = partly_released(rules, pending, head) if pending else []
    if partial:
        return True, partial, (f"release train incomplete: {', '.join(partial)} changed together with components "
                               'that are already released; deferring monorepo deploy until a Release run finishes it')
    partial = partly_published(rules, head)
    if partial:
        return True, partial, (f"release train incomplete: {', '.join(partial)} tagged without a finished GitHub "
                               'Release, but changed together with components that are already released; '
                               'deferring monorepo deploy until a Release run finishes it')
    if not rows:
        return False, [], 'release train settled: no monorepo component has unreleased commits'
    if not pending:
        held = ', '.join(r[0] for r in rows)
        return False, [], (f'release train settled: Release already evaluated the unreleased commits '
                           f'of {held} and did not release them')
    return False, [], (f"unreleased commits on {', '.join(ids)} wait for the next Release run; "
                       'deploying the latest releases')


def main():
    rules = load_release_rules(os.environ['HOMEBOY_ACTION_DIR'])
    sha = os.environ['SHA']
    with tempfile.TemporaryDirectory(prefix='release-train-') as scratch:
        worktree = Path(scratch) / 'main'
        git('worktree', 'add', '--quiet', '--detach', str(worktree), sha)
        here = os.getcwd()
        try:
            os.chdir(worktree)
            deferred, ids, message = decide(rules)
        finally:
            os.chdir(here)
            git('worktree', 'remove', '--force', str(worktree), check=False)
    # One line: GITHUB_OUTPUT is line-delimited.
    message = ' '.join(message.split())

    if deferred:
        print(f'::notice::{message}')
    else:
        print(message)
    with open(os.environ['GITHUB_OUTPUT'], 'a') as output:
        output.write(f"deferred={'true' if deferred else 'false'}\n")
        output.write(f"in_flight={','.join(ids)}\n")
        output.write(f"message={message}\n")
    summary = os.environ.get('GITHUB_STEP_SUMMARY')
    if summary:
        with open(summary, 'a') as out:
            out.write(f'## Release train\n\n{message}\n\n')
    return 0


if __name__ == '__main__':
    sys.exit(main())

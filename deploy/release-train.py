#!/usr/bin/env python3
"""Defer the monorepo deploy while a release train is still in flight (#2714).

One merge that touches several monorepo components is released one component
at a time: each release commit retriggers Release, which releases the next
component. Deploy runs after every Release run, so without this check it ships
a partial train. On 2026-12-19 that sent the consumer extrachill-users v0.93.0
to production 15 minutes before its providers (extrachill-events v0.186.0 and
extrachill-network v2.57.0), and about 850 page loads returned 500.

"Unreleased" uses Release's own rule rather than a copy of it. The functions
come from homeboy-action's run-monorepo-releases.py (discover, last_tag,
unchanged_since_release), the script that release.yml@v2 runs to decide which
components to release. They run on main's tip in a detached worktree.

That rule is broader than what Homeboy will actually release. A component
whose only commits since its tag are docs (no-releasable-commits), or that holds
back a breaking change (major-requires-flag), keeps "unreleased" commits
forever. Treating those as in flight would block every monorepo deploy, so a
component counts only when its unreleased commits are newer than the head of the
latest successful Release run. Those are commits Release has not evaluated yet.

The train is in flight only while such a component exists AND a Release run is
queued or running. That run will evaluate the component, and its completion
triggers the Deploy that ships the whole train together. With no Release run
queued or running, nothing will finish the train, so deferring would only
strand released packages. Deploy then ships the latest releases and warns.
That is what lets the 7,37 schedule pick up a deferred train once it settles.

Inputs (environment):
  HOMEBOY_ACTION_DIR  homeboy-action checkout with scripts/release/
  SHA                 main's tip (fetched with tags by "Resolve monorepo source")
  GITHUB_REPOSITORY   owner/repo used to list Release runs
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


def load_release_rules(action_dir):
    path = Path(action_dir) / RULES
    spec = importlib.util.spec_from_file_location('homeboy_monorepo_releases', path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    for name in ('discover', 'last_tag', 'unchanged_since_release'):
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
         '?branch=main&per_page=50', '--jq', '.workflow_runs'],
        capture_output=True, text=True, timeout=60)
    if found.returncode != 0:
        raise RuntimeError(found.stderr.strip() or 'gh api failed')
    return json.loads(found.stdout)


def evaluated_head(runs):
    """Head commit of the latest successful Release run, if it is known locally."""
    done = [r for r in runs if r.get('status') == 'completed' and r.get('conclusion') == 'success']
    done.sort(key=lambda r: (r.get('run_number') or 0, r.get('created_at') or ''), reverse=True)
    for run in done:
        sha = run.get('head_sha') or ''
        if sha and git('cat-file', '-e', f'{sha}^{{commit}}', check=False).returncode == 0:
            return sha
    return None


def not_yet_evaluated(rows, head):
    """Rows with at least one commit since their tag that `head` does not contain."""
    if head is None:
        return rows
    pending = []
    for component, path, tag in rows:
        since = [f'{tag}..HEAD'] if tag else ['HEAD']
        if git('rev-list', '-1', *since, f'^{head}', '--', path).stdout.strip():
            pending.append((component, path, tag))
    return pending


def decide(rules, runs_loader=release_runs):
    rows = unreleased_components(rules)
    if not rows:
        return False, [], 'release train settled: no monorepo component has unreleased commits'
    try:
        runs = runs_loader()
    except Exception as error:  # noqa: BLE001 - any failure means unknown Release state.
        ids = [r[0] for r in rows]
        return True, ids, (f"release train in flight: {', '.join(ids)}; deferring monorepo deploy "
                           f'(could not read Release runs: {error})')
    pending = not_yet_evaluated(rows, evaluated_head(runs))
    ids = [r[0] for r in pending]
    if not pending:
        held = ', '.join(r[0] for r in rows)
        return False, [], (f'release train settled: Release already evaluated the unreleased commits '
                           f'of {held} and did not release them')
    active = [r for r in runs if r.get('status') != 'completed']
    if active:
        return True, ids, f"release train in flight: {', '.join(ids)}; deferring monorepo deploy"
    return False, ids, (f"unreleased commits on {', '.join(ids)} are not covered by a successful Release "
                        'run and no Release run is queued or running; deploying the latest releases')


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
    elif ids:
        print(f'::warning::{message}')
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

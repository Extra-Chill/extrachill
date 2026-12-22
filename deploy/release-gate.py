#!/usr/bin/env python3
"""Hold releases while the merge queue is busy, and cancel superseded queue runs (#2835).

Every direct commit to main rebuilds all merge queue entries, and each release
pushes one commit per component. Releasing after every merge therefore keeps
restarting the entries behind it.

`release-gate.py decide` answers one question and exits: release now, or leave
it to a later run? It never waits, so it holds a runner only briefly.

  workflow_dispatch             release (the emergency path)
  schedule, nothing unreleased  hold
  queue unreadable              release, with a warning
  queue empty                   release
  queue busy                    hold, unless the oldest unreleased commit has
                                waited longer than MAX_WAIT_MINUTES and no
                                other run is already releasing

A held commit is never lost: the last merge of a batch, or the schedule in
release.yml, releases everything. "Unreleased" is deploy/release-train.py's
definition: Release's own component rule, minus commits a Release run already
evaluated and declined.

`release-gate.py cancel` cancels merge_group runs whose commit is no longer the
head of any live queue entry. It never fails the job.

Inputs (environment):
  GITHUB_REPOSITORY, GITHUB_EVENT_NAME, GITHUB_RUN_ID, GH_TOKEN
  HOMEBOY_ACTION_DIR  homeboy-action checkout with scripts/release/ (decide)
Output of decide (GITHUB_OUTPUT): release=true|false.
"""
from datetime import datetime
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import time

# Longest a commit on main waits for the merge queue to drain.
MAX_WAIT_MINUTES = 60
# Younger runs are kept: their queue entry may not be visible yet.
MIN_CANCEL_AGE_MINUTES = 2
ACTIVE_STATUSES = ('queued', 'in_progress', 'pending', 'waiting')

QUEUE_QUERY = '''query($owner: String!, $name: String!) {
  repository(owner: $owner, name: $name) {
    mergeQueue(branch: "main") {
      entries(first: 100) { totalCount nodes { headCommit { oid } } }
    }
  }
}'''


def load_release_train():
    spec = importlib.util.spec_from_file_location(
        'release_train', Path(__file__).resolve().with_name('release-train.py'))
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def gh(*args):
    found = subprocess.run(['gh', 'api', *args], capture_output=True, text=True, timeout=60)
    if found.returncode != 0:
        raise RuntimeError(found.stderr.strip() or 'gh api failed')
    return json.loads(found.stdout) if found.stdout.strip() else None


def warn(message):
    # Workflow commands are line-delimited.
    print(f"::warning::{' '.join(str(message).split())}")


def queue_heads():
    """Head commit of each live main queue entry; None for one not built yet."""
    owner, name = os.environ['GITHUB_REPOSITORY'].split('/')
    found = gh('graphql', '-f', f'query={QUEUE_QUERY}', '-f', f'owner={owner}', '-f', f'name={name}')
    entries = found['data']['repository']['mergeQueue']['entries']
    heads = [(node.get('headCommit') or {}).get('oid') for node in entries['nodes']]
    # Entries beyond the page are live, with an unknown head.
    return heads + [None] * (entries['totalCount'] - len(heads))


def oldest_unreleased(train, rules, runs):
    """Commit time of the oldest unreleased commit at HEAD, or None."""
    head = train.evaluated_head(runs)
    times = []
    for _, path, tag in train.not_yet_evaluated(train.unreleased_components(rules), head):
        log = train.git('log', '--format=%ct', *train.unevaluated_range(tag, head), '--', path)
        times += [int(line) for line in log.stdout.split()]
    return min(times, default=None)


def already_releasing(runs):
    """True when another Release run has a release job queued or running.

    That run releases main's tip (prepared-ref in release.yml). Without this
    check, each commit it pushes would queue one more release behind it.
    """
    for run in runs:
        if run.get('status') == 'completed' or str(run.get('id')) == os.environ.get('GITHUB_RUN_ID'):
            continue
        jobs = gh(f"repos/{os.environ['GITHUB_REPOSITORY']}/actions/runs/{run['id']}/jobs?per_page=100")['jobs']
        if any((job['name'] == 'release' or job['name'].startswith('release / '))
               and job['status'] != 'completed' for job in jobs):
            return True
    return False


def decide(event, queue, oldest, now, releasing=lambda: False):
    """(release?, reason). queue is None when unreadable; oldest is None when
    nothing is unreleased."""
    if event == 'workflow_dispatch':
        return True, 'manual run: releasing without checking the merge queue'
    if event == 'schedule' and oldest is None:
        return False, 'nothing is unreleased'
    if queue is None:
        return True, 'the merge queue could not be read; releasing'
    if not queue:
        return True, 'the merge queue is empty; releasing'
    busy = f'the merge queue has {len(queue)} live entries'
    if oldest is None:
        return False, f'{busy} and nothing is unreleased'
    waited = int((now - oldest) // 60)
    if now - oldest <= MAX_WAIT_MINUTES * 60:
        return False, (f'{busy}; the oldest unreleased commit has waited {waited} of at most '
                       f'{MAX_WAIT_MINUTES} minutes')
    if releasing():
        return False, f'{busy} and another Release run is already releasing'
    return True, (f'{busy}, but the oldest unreleased commit has waited {waited} minutes '
                  f'(maximum {MAX_WAIT_MINUTES}); releasing')


def gate(event):
    if event == 'workflow_dispatch':
        return decide(event, None, None, time.time())
    try:
        train = load_release_train()
        runs = train.release_runs()
        oldest = oldest_unreleased(train, train.load_release_rules(os.environ['HOMEBOY_ACTION_DIR']), runs)
    except Exception as error:  # noqa: BLE001 - a broken check must never block shipping.
        warn(f'Could not determine what is unreleased: {error}')
        return True, 'unreleased commits could not be determined; releasing'
    try:
        queue = queue_heads()
    except Exception as error:  # noqa: BLE001
        warn(f'Could not read the merge queue: {error}')
        queue = None

    def releasing():
        try:
            return already_releasing(runs)
        except Exception as error:  # noqa: BLE001
            warn(f'Could not read the jobs of other Release runs: {error}')
            return False

    return decide(event, queue, oldest, time.time(), releasing)


def superseded(runs, heads, now):
    """merge_group runs to cancel. heads is None when the queue is unreadable."""
    if heads is None or not all(heads):
        return []
    picked = {}
    for run in runs:
        created = datetime.fromisoformat(run['created_at'].replace('Z', '+00:00')).timestamp()
        if (run['event'] == 'merge_group' and run['status'] in ACTIVE_STATUSES
                and run['head_sha'] not in heads
                and now - created > MIN_CANCEL_AGE_MINUTES * 60):
            picked[run['id']] = run
    return list(picked.values())


def cancel_superseded():
    api = f"repos/{os.environ['GITHUB_REPOSITORY']}/actions/runs"
    try:
        # Runs first, queue second: an entry created in between is then live,
        # never mistaken for a superseded one.
        runs = []
        for status in ACTIVE_STATUSES:
            runs += gh(f'{api}?event=merge_group&status={status}&per_page=100')['workflow_runs']
        heads = queue_heads()
        stale = superseded(runs, heads, time.time())
    except Exception as error:  # noqa: BLE001
        warn(f'Cancelled nothing; could not compare merge_group runs with the queue: {error}')
        return
    if not all(heads):
        print('A live queue entry has no head commit yet; cancelling nothing.')
        return
    print(f'{len(runs)} active merge_group runs, {len(heads)} live entries, {len(stale)} superseded.')
    for run in stale:
        label = f"{run.get('name', 'run')} {run['id']} ({run['head_sha'][:12]})"
        try:
            gh('--method', 'POST', f"{api}/{run['id']}/cancel")
            print(f'Cancelled superseded {label}')
        except Exception as error:  # noqa: BLE001
            warn(f'Could not cancel {label}: {error}')


def main(command):
    if command == 'cancel':
        cancel_superseded()
        return 0
    release, reason = gate(os.environ['GITHUB_EVENT_NAME'])
    message = f"{'Release' if release else 'Hold'}: {reason}"
    print(f'::notice::{message}')
    with open(os.environ['GITHUB_OUTPUT'], 'a') as output:
        output.write(f"release={'true' if release else 'false'}\n")
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'], 'a') as out:
            out.write(f'## Release gate\n\n{message}\n')
    return 0


if __name__ == '__main__':
    if len(sys.argv) != 2 or sys.argv[1] not in ('decide', 'cancel'):
        sys.exit('usage: release-gate.py decide|cancel')
    sys.exit(main(sys.argv[1]))

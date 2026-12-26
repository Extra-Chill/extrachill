#!/usr/bin/env python3
"""Test stand-in for homeboy-action's scripts/release/run-monorepo-releases.py.

deploy/release-train.py imports discover, release_tags, last_tag,
unchanged_since_release and incomplete_release from the real script
(Extra-Chill/homeboy-action@v2) at deploy time. These are those functions and
their helpers as published, so deploy/tests can run offline with a fake gh. Set
HOMEBOY_ACTION_DIR to a homeboy-action checkout to test against the real one.
"""
import json
import os
from pathlib import Path
import subprocess


def discover():
    names = subprocess.check_output(['git', 'ls-files', '-z']).decode().split('\0')
    rows = []
    identities = set()
    for name in sorted(set(names)):
        path = Path(name)
        if path.name != 'homeboy.json' or not path.is_file():
            continue
        identity = json.loads(path.read_text())['id']
        if not isinstance(identity, str) or not identity or '\n' in identity:
            raise ValueError(f'Invalid component id in {name}')
        if identity in identities:
            raise ValueError(f'Duplicate component id: {identity}')
        identities.add(identity)
        rows.append({'component': identity, 'path': path.parent.as_posix()})
    return rows


def release_tags(identity):
    """<id>-vX.Y.Z tags reachable from HEAD, newest first."""
    found = subprocess.run(
        ['git', 'tag', '--merged', 'HEAD', '--list', f'{identity}-v*', '--sort=-v:refname'],
        capture_output=True, text=True)
    return found.stdout.split() if found.returncode == 0 else []


def last_tag(identity):
    """The newest <id>-vX.Y.Z tag reachable from HEAD, or None."""
    tags = release_tags(identity)
    return tags[0] if tags else None


MISSING = 'missing'


def release_asset_count(tag):
    """Asset count of tag's GitHub Release, MISSING without one, None when unknown."""
    repository = os.environ.get('GITHUB_REPOSITORY', '')
    if not repository:
        return None
    try:
        found = subprocess.run(
            ['gh', 'api', f'repos/{repository}/releases/tags/{tag}', '--jq', '.assets | length'],
            capture_output=True, text=True, timeout=60)
    except (OSError, subprocess.TimeoutExpired):
        return None
    if found.returncode != 0:
        return MISSING if 'HTTP 404' in found.stderr else None
    try:
        return int(found.stdout.strip())
    except ValueError:
        return None


def incomplete_release(identity):
    """The newest tag when its GitHub Release is unfinished, else None.

    Commits and tags are pushed before packaging, so a component that failed
    after the push has a tag without a GitHub Release. The release before it had
    one, or its only tag is on a Homeboy release commit; hand-made tags and
    components that never create GitHub Releases are left alone.

    A transient GitHub error mid-upload can leave a published release with no
    assets (homeboy#20725). The tag exists, so the component looks unchanged and
    would be skipped forever while release-sourced deploys refuse the release.
    Only a release whose predecessor did carry assets counts, so components that
    never publish assets are left alone. Unknown API state never triggers a repair.
    """
    tags = release_tags(identity)
    if not tags:
        return None
    newest = release_asset_count(tags[0])
    if newest not in (0, MISSING):
        return None
    if len(tags) < 2:
        return tags[0] if newest == MISSING and is_release_commit(tags[0]) else None
    previous = release_asset_count(tags[1])
    if previous in (None, MISSING):
        return None
    return tags[0] if newest == MISSING or previous > 0 else None


def is_release_commit(tag):
    subject = subprocess.run(['git', 'log', '-1', '--format=%s', f'refs/tags/{tag}'],
                             capture_output=True, text=True).stdout
    return subject.startswith(('release:', 'release('))


def unchanged_since_release(row):
    """True when nothing under the component's path changed since its last tag.

    Running the full action for such a component only to learn
    no-releasable-commits costs about a minute of setup each, which made a
    no-op monorepo release run take ~28 minutes. Components with no tag yet,
    or with any commit since their tag, still go through Homeboy, which keeps
    the final say on what is releasable.
    """
    tag = last_tag(row['component'])
    if tag is None:
        return False
    log = subprocess.check_output(
        ['git', 'log', '--format=%H', f'{tag}..HEAD', '--', row['path']]).decode()
    return not log.strip()

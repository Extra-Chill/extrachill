#!/usr/bin/env python3
"""Test stand-in for homeboy-action's scripts/release/run-monorepo-releases.py.

deploy/release-train.py imports discover, last_tag and unchanged_since_release
from the real script (Extra-Chill/homeboy-action@v2) at deploy time. These are
those three functions as published, so deploy/tests can run offline. Set
HOMEBOY_ACTION_DIR to a homeboy-action checkout to test against the real one.
"""
import json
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

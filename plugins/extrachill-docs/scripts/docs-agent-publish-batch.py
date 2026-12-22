#!/usr/bin/env python3
"""Publish one Docs Agent run's batch as the single nightly docs PR.

During a run, every component publishes to a per-run batch branch whose base is
frozen, so components accumulate there (see
plugins/extrachill-docs/docs/docs-agent-runner.md, "One PR per night"). This
script then rebuilds the shared branch as one commit on current main:

1. the batch's changed files, plus
2. files the open shared PR already changed that this batch did not touch.

A file that main changed in the meantime is left as main has it and reported.
The batch branches are deleted after the shared PR is published; deleting the
head branch closes the internal batch PR.

Runs in a full-history checkout whose origin can push as the homeboy-ci app.
Tests: plugins/extrachill-docs/tests/test_docs_agent_publish_batch.py
"""

import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

TITLE = "docs: nightly user docs maintenance"
AUTHOR = {"NAME": "homeboy-ci[bot]", "EMAIL": "homeboy-ci[bot]@users.noreply.github.com"}
PUSH_ATTEMPTS = 3
ABSENT = ("000000", "0" * 40)


def git(*args, repo=".", stdin=None, env=None):
    return subprocess.run(
        ["git", *args], cwd=repo, input=stdin, env={**os.environ, **(env or {})},
        check=True, stdout=subprocess.PIPE, text=True,
    ).stdout


def changes(old, new, repo="."):
    """{path: ((old mode, old blob), (new mode, new blob))} between two commits."""
    fields = git("diff-tree", "-r", "-z", "--raw", "--no-renames", "--no-abbrev", old, new, repo=repo).split("\0")
    result = {}
    for meta, path in zip(fields[0::2], fields[1::2]):
        old_mode, new_mode, old_blob, new_blob, _ = meta.lstrip(":").split(" ")
        result[path] = ((old_mode, old_blob), (new_mode, new_blob))
    return result


def entry(commit, path, repo="."):
    listed = git("--literal-pathspecs", "ls-tree", "-z", commit, "--", path, repo=repo)
    if not listed:
        return ABSENT
    mode, _, blob = listed.split("\t")[0].split(" ")
    return mode, blob


def combine(main, base, heads, shared=None, repo="."):
    """Build the shared commit on main. Returns (commit or None, skipped paths).

    heads: batch branch tips built on base. shared: tip of the open shared PR.
    commit is None when nothing differs from main.
    """
    wanted = {}
    if shared:
        wanted.update(changes(git("merge-base", main, shared, repo=repo).strip(), shared, repo))
    for head in heads:
        wanted.update(changes(base, head, repo))

    index_info, skipped = [], []
    for path, (old, new) in sorted(wanted.items()):
        current = entry(main, path, repo)
        if current == new:
            continue
        if current != old:
            skipped.append(path)
            continue
        index_info.append(f"{new[0]} {new[1]}\t{path}\0")
    if not index_info:
        return None, skipped

    with tempfile.TemporaryDirectory() as directory:
        env = {"GIT_INDEX_FILE": str(Path(directory) / "index")}
        git("read-tree", main, repo=repo, env=env)
        git("update-index", "-z", "--index-info", repo=repo, env=env, stdin="".join(index_info))
        tree = git("write-tree", repo=repo, env=env).strip()
    identity = {f"GIT_{role}_{key}": value for role in ("AUTHOR", "COMMITTER") for key, value in AUTHOR.items()}
    return git("commit-tree", tree, "-p", main, "-m", TITLE, repo=repo, env=identity).strip(), skipped


def remote_branches(repo="."):
    """{branch: sha} on origin."""
    lines = git("ls-remote", "--heads", "origin", "refs/heads/docs-agent/*", "refs/heads/main", repo=repo).splitlines()
    return {ref.removeprefix("refs/heads/"): sha for sha, ref in (line.split("\t") for line in lines)}


def batch_heads(branches, batch):
    """The batch branch and any <batch>-<base-sha-12> sibling. WP Codebox opens
    the sibling when the batch branch exists without an open PR."""
    pattern = re.compile(re.escape(batch) + r"(-[0-9a-f]{12})?")
    return {name: sha for name, sha in sorted(branches.items()) if pattern.fullmatch(name)}


def pr_body(paths, skipped, run_url):
    components = {}
    for path in sorted(paths):
        components.setdefault(path.split("/")[1] if path.startswith("plugins/") else "other", []).append(path)
    lines = [
        "Automated user docs maintenance by [Docs Agent](https://github.com/Automattic/docs-agent),"
        " one PR for every component.",
        "",
        f"- Latest workflow run: {run_url}",
        "",
        "### Changed files",
    ]
    for component, files in components.items():
        lines += ["", f"**{component}**", ""] + [f"- `{path}`" for path in files]
    if skipped:
        lines += ["", "### Left out", "", "`main` changed these files too, so its version was kept:", ""]
        lines += [f"- `{path}`" for path in skipped]
    lines += ["", "Merges on its own when it passes the gates in"
              " `plugins/extrachill-docs/docs/docs-agent-runner.md` (\"Review and auto-merge\")."]
    return "\n".join(lines)


def gh(*args, stdin=None):
    return subprocess.run(["gh", *args], check=True, stdout=subprocess.PIPE, input=stdin, text=True).stdout


def open_shared_pr(shared):
    prs = json.loads(gh("pr", "list", "--state", "open", "--base", "main", "--head", shared,
                        "--json", "number,isCrossRepository"))
    return next((pr["number"] for pr in prs if not pr["isCrossRepository"]), None)


def publish(base_branch, batch, shared, run_url):
    """One attempt. Raises CalledProcessError when the shared branch moved."""
    branches = remote_branches()
    heads = batch_heads(branches, batch)
    if not heads:
        print("No component changed its docs; nothing to publish.")
        return
    number = open_shared_pr(shared)
    # Without an open PR, a leftover shared branch is stale and gets replaced.
    previous = branches.get(shared) if number else None
    names = ["main", base_branch, *heads, *([shared] if shared in branches else [])]
    git("fetch", "--no-tags", "origin", *(f"refs/heads/{name}" for name in names))
    main, base = branches["main"], branches[base_branch]
    commit, skipped = combine(main, base, list(heads.values()), previous)
    for path in skipped:
        print(f"::warning::{path} also changed on main; kept main's version.")
    if commit is None:
        print("Every change is already on main or was superseded there.")
        if number:
            git("push", f"--force-with-lease=refs/heads/{shared}:{previous}", "origin", f":refs/heads/{shared}")
        return
    # The lease fails if anything else moved the branch since it was read.
    git("push", f"--force-with-lease=refs/heads/{shared}:{branches.get(shared, '')}",
        "origin", f"{commit}:refs/heads/{shared}")
    body = pr_body(changes(main, commit), skipped, run_url)
    if number:
        gh("pr", "edit", str(number), "--title", TITLE, "--body-file", "-", stdin=body)
        print(f"Updated #{number}")
    else:
        print(gh("pr", "create", "--base", "main", "--head", shared, "--title", TITLE,
                 "--body-file", "-", stdin=body).strip())


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--base-branch", required=True, help="Frozen base of this run's batch")
    parser.add_argument("--batch-branch", required=True)
    parser.add_argument("--shared-branch", required=True)
    parser.add_argument("--run-url", required=True)
    args = parser.parse_args(argv)
    for attempt in range(1, PUSH_ATTEMPTS + 1):
        try:
            publish(args.base_branch, args.batch_branch, args.shared_branch, args.run_url)
            break
        except subprocess.CalledProcessError as error:
            if attempt == PUSH_ATTEMPTS:
                raise
            print(f"Attempt {attempt} failed ({error}); retrying from current refs.", file=sys.stderr)
    branches = remote_branches()
    leftovers = [*batch_heads(branches, args.batch_branch), args.base_branch]
    for name in leftovers:
        if name in branches:
            git("push", "origin", f":refs/heads/{name}")
    return 0


if __name__ == "__main__":
    sys.exit(main())

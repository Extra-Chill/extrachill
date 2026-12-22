#!/usr/bin/env python3
"""Auto-merge Docs Agent PRs that pass deterministic gates.

Policy (plugins/extrachill-docs/docs/docs-agent-runner.md, "Review and
auto-merge"): a Docs Agent PR merges to main on its own only when all gates
pass. Otherwise it stays open with one comment naming the gates that held it.

1. Author: the homeboy-ci GitHub App, head branch starting with docs-agent/.
2. Paths: every changed file is under plugins/<component>/docs/user/. On the
   shared nightly branch (docs-agent/user-docs), <component> is any component
   with a runner block in platform-map.yml. On an older per-component PR it comes
   from the branch (docs-agent/<component>-user-docs[-<12hex>]) or the PR title
   (docs(<component>): ...).
3. Deletions, per component: deleted lines <= added lines and deleted lines <=
   MAX_DELETIONS.
4. Checks: every REQUIRED_CHECKS check run is green on the head commit.

Nothing merges and no comment is posted while a Docs Agent run is queued or
running, so a half-finished batch never lands. Per component, PRs are taken
oldest first and at most one merges per run.
A newer PR never merges while an older one for the same component is still
waiting on checks.

The gate functions are pure; main() is the GitHub REST glue.
Tests: plugins/extrachill-docs/tests/test_docs_agent_automerge.py
"""

import argparse
import importlib.util
import json
import os
from pathlib import Path
import re
import sys
import urllib.error
import urllib.request

# --- Tunable thresholds -------------------------------------------------------
MAX_DELETIONS = 10
# Deleted lines may not exceed added lines (net removal means stripped content).
DELETIONS_MAY_EXCEED_ADDITIONS = False
REQUIRED_CHECKS = ("homeboy / Components", "Site infrastructure", "User docs voice")
# ------------------------------------------------------------------------------

APP_LOGINS = {"homeboy-ci[bot]", "app/homeboy-ci", "homeboy-ci"}
BRANCH_PREFIX = "docs-agent/"
SHARED_BRANCH = "docs-agent/user-docs"
SHARED_COMMIT_TITLE = "docs: nightly user docs maintenance"
DOCS_AGENT_WORKFLOW = "docs-agent.yml"
BRANCH_RE = re.compile(r"^docs-agent/(?P<component>[a-z0-9][a-z0-9-]*?)-user-docs(?:-[0-9a-f]{12})?$")
TITLE_RE = re.compile(r"^docs\((?P<component>[a-z0-9][a-z0-9-]*)\)!?:")
COMMENT_MARKER = "<!-- docs-agent-automerge -->"
GREEN_CONCLUSIONS = {"success"}

# Gate outcomes.
PASS = "pass"
HOLD = "hold"  # Needs a human: author, paths, or deletions failed, or a check failed.
WAIT = "wait"  # Checks still running; re-evaluated on the next trigger.


def component_from(head_ref, title):
    """Return (component, error). The branch wins; the title must agree if it names one."""
    branch_match = BRANCH_RE.match(head_ref or "")
    title_match = TITLE_RE.match(title or "")
    branch_component = branch_match.group("component") if branch_match else None
    title_component = title_match.group("component") if title_match else None
    if branch_component and title_component and branch_component != title_component:
        return None, f"branch names `{branch_component}` but title names `{title_component}`"
    component = branch_component or title_component
    if not component:
        return None, "no component in the branch (`docs-agent/<component>-user-docs`) or title (`docs(<component>): ...`)"
    return component, None


def gate_author(author_login, head_ref):
    """Gate 1: authored by the homeboy-ci app on a docs-agent/ branch. Returns a list of reasons."""
    reasons = []
    if author_login not in APP_LOGINS:
        reasons.append(f"author is `{author_login}`, not the homeboy-ci app")
    if not (head_ref or "").startswith(BRANCH_PREFIX):
        reasons.append(f"head branch `{head_ref}` does not start with `{BRANCH_PREFIX}`")
    return reasons


def gate_paths(files, component):
    """Gate 2: every changed path (including a rename's old path) is under the component's docs/user/."""
    if not component:
        return ["cannot check paths without a component"]
    if not files:
        return ["the PR changes no files"]
    prefix = f"plugins/{component}/docs/user/"
    outside = []
    for item in files:
        for path in (item.get("filename"), item.get("previous_filename")):
            if path and (not path.startswith(prefix) or ".." in path.split("/")):
                outside.append(path)
    if outside:
        listed = ", ".join(f"`{path}`" for path in sorted(set(outside))[:10])
        return [f"{len(set(outside))} changed file(s) outside `{prefix}`: {listed}"]
    return []


def split_by_component(files, components):
    """Group a shared PR's files by component. Returns (groups, outside).

    outside lists paths that are not under any configured component's docs/user/.
    """
    groups, outside = {}, []
    for item in files:
        owners = {
            next((name for name in components if not gate_paths([{"filename": path}], name)), None)
            for path in (item.get("filename"), item.get("previous_filename")) if path
        }
        if len(owners) == 1 and None not in owners:
            groups.setdefault(owners.pop(), []).append(item)
        else:
            # Outside every docs/user/, or renamed from one component to another.
            outside.append(item.get("filename"))
    return groups, sorted(outside)


def gate_shared(files, components):
    """Gates 2 and 3 on the shared nightly PR. Returns (components touched, reasons)."""
    if not files:
        return [], ["the PR changes no files"]
    groups, outside = split_by_component(files, components)
    reasons = []
    if outside:
        listed = ", ".join(f"`{path}`" for path in outside[:10])
        reasons.append(f"{len(outside)} changed file(s) outside one configured component's `docs/user/`: {listed}")
    for component in sorted(groups):
        reasons += [f"`{component}`: {reason}" for reason in gate_deletions(*totals(groups[component]))]
    return sorted(groups), reasons


def totals(files):
    """Sum (additions, deletions) over the PR's files."""
    return (
        sum(int(item.get("additions", 0)) for item in files),
        sum(int(item.get("deletions", 0)) for item in files),
    )


def gate_deletions(additions, deletions, max_deletions=MAX_DELETIONS):
    """Gate 3: deletions <= additions and deletions <= max_deletions."""
    reasons = []
    if not DELETIONS_MAY_EXCEED_ADDITIONS and deletions > additions:
        reasons.append(f"deletes more lines than it adds ({deletions} deleted, {additions} added)")
    if deletions > max_deletions:
        reasons.append(f"deletes {deletions} lines; the auto-merge limit is {max_deletions}")
    return reasons


def latest_check_runs(check_runs):
    """Keep the newest run per check name (reruns create new runs)."""
    latest = {}
    for run in check_runs:
        name = run.get("name")
        key = (run.get("started_at") or "", run.get("id") or 0)
        if name not in latest or key > latest[name][0]:
            latest[name] = (key, run)
    return {name: run for name, (_, run) in latest.items()}


def gate_checks(check_runs, required=REQUIRED_CHECKS):
    """Gate 4: returns (state, reasons). state is PASS, WAIT, or HOLD."""
    runs = latest_check_runs(check_runs)
    failed, pending = [], []
    for name in required:
        run = runs.get(name)
        if run is None or run.get("status") != "completed":
            pending.append(name)
        elif run.get("conclusion") not in GREEN_CONCLUSIONS:
            failed.append(f"`{name}` concluded `{run.get('conclusion')}`")
    if failed:
        return HOLD, ["required check failed: " + ", ".join(failed)]
    if pending:
        return WAIT, ["waiting on required check(s): " + ", ".join(f"`{name}`" for name in pending)]
    return PASS, []


def evaluate(pr, files, check_runs, components=()):
    """Run every gate on one PR. Returns {state, components, reasons}.

    pr: {"author": login, "head_ref": str, "title": str}
    files: [{"filename", "previous_filename"?, "additions", "deletions"}]
    check_runs: [{"name", "status", "conclusion", "started_at"?, "id"?}]
    components: every configured component, used for the shared nightly PR.
    """
    reasons = gate_author(pr.get("author"), pr.get("head_ref"))
    if pr.get("head_ref") == SHARED_BRANCH:
        touched, shared_reasons = gate_shared(files, components)
        reasons += shared_reasons
    else:
        component, error = component_from(pr.get("head_ref"), pr.get("title"))
        touched = [component] if component else []
        if error:
            reasons.append(error)
        reasons += [f"`{component}`: {reason}" if component else reason
                    for reason in gate_paths(files, component) + gate_deletions(*totals(files))]
    check_state, check_reasons = gate_checks(check_runs)
    # A failing author/path/deletion gate needs a human whatever the checks say.
    if reasons or check_state == HOLD:
        state = HOLD
    else:
        state = check_state
    reasons += check_reasons
    return {"state": state, "components": touched, "reasons": reasons}


def plan(prs):
    """Decide actions for evaluated PRs.

    prs: [{"number", "created_at", "components", "state", ...}]
    Returns [(number, action)] with action in {"merge", "hold", "wait", "queued"}.
    Per component, oldest first: a WAIT PR blocks newer ones ("queued"), the first
    PASS PR merges, and newer PASS PRs are queued for the next run (main moved).
    The shared PR counts for every component it touches.
    """
    actions = []
    blocked = set()
    for pr in sorted(prs, key=lambda item: (item.get("created_at") or "", item["number"])):
        components = set(pr["components"])
        state = pr["state"]
        if state == HOLD:
            actions.append((pr["number"], "hold"))
            continue
        if components & blocked:
            actions.append((pr["number"], "queued"))
            continue
        if state == WAIT:
            actions.append((pr["number"], "wait"))
        else:
            actions.append((pr["number"], "merge"))
        blocked |= components
    return actions


def active_runs(runs):
    """Ids of workflow runs that have not finished (queued, waiting, running...)."""
    return [run["id"] for run in runs if run.get("status") != "completed"]


def commit_title(head_ref, title, number):
    """Squash commit title: fixed for the shared PR, the PR title otherwise."""
    return f"{SHARED_COMMIT_TITLE if head_ref == SHARED_BRANCH else title} (#{number})"


def hold_comment(reasons):
    """The single explanatory comment on a held PR."""
    lines = [
        COMMENT_MARKER,
        "**Docs Agent auto-merge: held for human review.**",
        "",
        "This PR did not pass these auto-merge gates:",
        "",
    ]
    lines += [f"- {reason}" for reason in reasons]
    lines += [
        "",
        "Review it with the checklist in `plugins/extrachill-docs/docs/docs-agent-runner.md`"
        " (\"Review and auto-merge\"), then merge or close it by hand.",
    ]
    return "\n".join(lines)


# --- GitHub REST glue ---------------------------------------------------------


class GitHub:
    def __init__(self, repo, token, api="https://api.github.com"):
        self.repo, self.token, self.api = repo, token, api

    def request(self, method, path, body=None):
        url = path if path.startswith("http") else f"{self.api}/repos/{self.repo}{path}"
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(url, data=data, method=method, headers={
            "Authorization": f"Bearer {self.token}",
            "Accept": "application/vnd.github+json",
            "X-GitHub-Api-Version": "2022-11-28",
        })
        with urllib.request.urlopen(req) as response:
            raw = response.read()
            return json.loads(raw) if raw else None

    def paged(self, path, key=None):
        items, page = [], 1
        while True:
            sep = "&" if "?" in path else "?"
            batch = self.request("GET", f"{path}{sep}per_page=100&page={page}")
            batch = batch[key] if key else batch
            items += batch
            if len(batch) < 100:
                return items
            page += 1


def load_components():
    """Components with a runner block, read by docs-agent-config.py (needs PyYAML)."""
    scripts = Path(__file__).resolve().parent
    spec = importlib.util.spec_from_file_location("docs_agent_config", scripts / "docs-agent-config.py")
    config = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(config)
    return config.configured_components(scripts.parent / "runner-configs/platform-map.yml")


def upsert_comment(gh, number, body, dry_run):
    comments = gh.paged(f"/issues/{number}/comments")
    existing = [c for c in comments if COMMENT_MARKER in (c.get("body") or "")]
    if existing and existing[0]["body"] == body:
        return
    if dry_run:
        print(f"#{number}: would {'update' if existing else 'post'} hold comment")
        return
    if existing:
        gh.request("PATCH", f"/issues/comments/{existing[0]['id']}", {"body": body})
    else:
        gh.request("POST", f"/issues/{number}/comments", {"body": body})


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--repo", default=os.environ.get("GITHUB_REPOSITORY"))
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args(argv)
    token = os.environ.get("GH_TOKEN") or os.environ.get("GITHUB_TOKEN")
    if not args.repo or not token:
        parser.error("--repo (or GITHUB_REPOSITORY) and GH_TOKEN are required")
    gh = GitHub(args.repo, token)
    # The workflow's own token has actions: read; the app token may not.
    actions = GitHub(args.repo, os.environ.get("ACTIONS_TOKEN") or token)
    recent = actions.request("GET", f"/actions/workflows/{DOCS_AGENT_WORKFLOW}/runs?per_page=100")["workflow_runs"]
    active = active_runs(recent)
    if active:
        print(f"Docs Agent run(s) still active: {', '.join(map(str, active))}; waiting for the batch to finish")
        return 0
    components = load_components()

    open_prs = [pr for pr in gh.paged("/pulls?state=open&base=main")
                if pr["head"]["ref"].startswith(BRANCH_PREFIX) and not pr.get("draft")]
    evaluated = {}
    for pr in open_prs:
        number = pr["number"]
        files = gh.paged(f"/pulls/{number}/files")
        runs = gh.paged(f"/commits/{pr['head']['sha']}/check-runs", key="check_runs")
        result = evaluate(
            {"author": pr["user"]["login"], "head_ref": pr["head"]["ref"], "title": pr["title"]},
            files, runs, components,
        )
        result.update(number=number, created_at=pr["created_at"], sha=pr["head"]["sha"],
                      shared=pr["head"]["ref"] == SHARED_BRANCH,
                      commit_title=commit_title(pr["head"]["ref"], pr["title"], number))
        evaluated[number] = result
        print(f"#{number} [{', '.join(result['components'])}] {result['state']}: " + ("; ".join(result["reasons"]) or "all gates pass"))

    status = 0
    for number, action in plan(list(evaluated.values())):
        result = evaluated[number]
        if action == "hold":
            upsert_comment(gh, number, hold_comment(result["reasons"]), args.dry_run)
        elif action == "merge":
            if args.dry_run:
                print(f"#{number}: would squash-merge")
                continue
            try:
                gh.request("PUT", f"/pulls/{number}/merge", {
                    "merge_method": "squash",
                    "sha": result["sha"],  # Refuse if the branch moved meanwhile.
                    "commit_title": result["commit_title"],
                })
                print(f"#{number}: merged")
            except urllib.error.HTTPError as error:
                detail = error.read().decode(errors="replace")
                print(f"#{number}: merge failed ({error.code}): {detail}", file=sys.stderr)
                if error.code in (405, 409):
                    # Not mergeable (conflict) or head moved.
                    next_step = ("the next Docs Agent run that changes docs rebuilds it on current main"
                                 if result["shared"] else "merge it by hand or close it")
                    upsert_comment(gh, number, hold_comment(
                        [f"{', '.join(f'`{name}`' for name in result['components'])}: all gates passed but "
                         f"GitHub refused the merge ({error.code}); {next_step}"]), args.dry_run)
                else:
                    status = 1
        else:
            print(f"#{number}: {action}")
    return status


if __name__ == "__main__":
    sys.exit(main())

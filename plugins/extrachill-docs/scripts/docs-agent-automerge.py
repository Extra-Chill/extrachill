#!/usr/bin/env python3
"""Auto-merge Docs Agent PRs that pass deterministic gates.

Policy (plugins/extrachill-docs/docs/docs-agent-runner.md, "Review and
auto-merge"): a Docs Agent PR merges to main on its own only when all gates
pass. Otherwise it stays open with one comment naming the gates that held it.

1. Author: the homeboy-ci GitHub App, head branch starting with docs-agent/.
2. Paths: every changed file is under plugins/<component>/docs/user/. On a
   nightly PR (docs-agent/user-docs-<run id>-<attempt>), <component> is any
   component with a runner block in platform-map.yml. On an older per-component
   PR it comes from the branch (docs-agent/<component>-user-docs[-<12hex>]) or
   the PR title (docs(<component>): ...).
3. Deletions, per component: deleted lines <= added lines and deleted lines <=
   MAX_DELETIONS.
4. Checks: every REQUIRED_CHECKS check run is green on the head commit.
5. Mergeable: the PR does not conflict with main.
6. Claims: a second agent compared every changed factual claim with source and
   live-facts.md (docs-agent-claims.py) and found none contradicted, and none
   unconfirmed on an added line. It runs only on PRs that pass gates
   1-5, once per head commit. The outcome is a "Docs claims" check run on that
   commit; without one the PR waits.

Only PRs based on main are considered: a nightly PR targets a frozen base until
its run finishes. Nothing merges and no comment is posted while a Docs Agent run
is queued or running, so a half-finished batch never lands.

Per component, PRs are taken oldest first and at most one merges per run.
A newer PR never merges while an older one for the same component is still
waiting on checks.

The workflow calls this script three times: --select writes a snapshot of each PR
that needs a claim check, --record turns the checker's results into check runs,
and a plain call merges or holds. Only --record and the plain call write.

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
DOCS_AGENT_WORKFLOW = "docs-agent.yml"
# WP Codebox adds the 12-hex suffix when the branch exists without an open PR.
NIGHTLY_RE = re.compile(r"^docs-agent/user-docs-\d+-\d+(?:-[0-9a-f]{12})?$")
BRANCH_RE = re.compile(r"^docs-agent/(?P<component>[a-z0-9][a-z0-9-]*?)-user-docs(?:-[0-9a-f]{12})?$")
TITLE_RE = re.compile(r"^docs\((?P<component>[a-z0-9][a-z0-9-]*)\)!?:")
COMMENT_MARKER = "<!-- docs-agent-automerge -->"
GREEN_CONCLUSIONS = {"success"}
CLAIMS_CHECK = "Docs claims"
CLAIMS_APP = "github-actions"  # Posted with the workflow's own token.
MAX_CLAIMS_CHARS = 50_000  # GitHub limits check output and comments to 65,535.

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


def gate_components(files, components):
    """Gates 2 and 3, per component. Returns (components touched, reasons)."""
    if not files:
        return [], ["the PR changes no files"]
    groups, outside = {}, []
    for item in files:
        component = next((name for name in components if not gate_paths([item], name)), None)
        if component:
            groups.setdefault(component, []).append(item)
        else:
            outside.append(item.get("filename"))
    reasons = []
    if outside:
        listed = ", ".join(f"`{path}`" for path in sorted(outside)[:10])
        allowed = f"`plugins/{components[0]}/docs/user/`" if len(components) == 1 else "one configured component's `docs/user/`"
        reasons.append(f"{len(outside)} changed file(s) outside {allowed}: {listed}")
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

    pr: {"author": login, "head_ref": str, "title": str, "mergeable"?: bool or None}
    files: [{"filename", "previous_filename"?, "additions", "deletions"}]
    check_runs: [{"name", "status", "conclusion", "started_at"?, "id"?}]
    components: every configured component, any of which a nightly PR may touch.
    """
    reasons = gate_author(pr.get("author"), pr.get("head_ref"))
    if not NIGHTLY_RE.match(pr.get("head_ref") or ""):
        component, error = component_from(pr.get("head_ref"), pr.get("title"))
        components = [component] if component else []
        if error:
            reasons.append(error)
    touched, file_reasons = gate_components(files, components)
    reasons += file_reasons
    # GitHub runs no pull_request checks on a conflicted PR, so waiting is useless.
    if pr.get("mergeable") is False:
        reasons.append(f"{', '.join(f'`{name}`' for name in touched)}: conflicts with `main`")
    check_state, check_reasons = gate_checks(check_runs)
    # A failing author/path/deletion gate needs a human whatever the checks say.
    if reasons or check_state == HOLD:
        state = HOLD
    else:
        state = check_state
    reasons += check_reasons
    return {"state": state, "components": touched, "reasons": reasons}


def claims_id(sha):
    """Marks a check run as a claim result for one commit. Ordinary workflow jobs cannot set it."""
    return f"docs-claims:{sha}"


def gate_claims(check_runs, sha):
    """Gate 6: the newest claim result for this exact commit. Returns (state, reasons)."""
    runs = [run for run in check_runs
            if run.get("name") == CLAIMS_CHECK and run.get("external_id") == claims_id(sha)
            and (run.get("app") or {}).get("slug") == CLAIMS_APP]
    run = max(runs, key=lambda item: item.get("id") or 0, default=None)
    if run is None or run.get("status") != "completed":
        return WAIT, ["waiting on the claim check for this commit"]
    if run.get("conclusion") == "success":
        return PASS, []
    text = (run.get("output") or {}).get("text") or ""
    reasons = [line[2:] for line in text.splitlines() if line.startswith("- ")]
    return HOLD, reasons or [f"claim check concluded `{run.get('conclusion')}`"]


def apply_claims(result, check_runs, sha):
    """Add gate 6 to an evaluate() result. needs_check: only the claim check is missing."""
    state, reasons = gate_claims(check_runs, sha)
    needs_check = result["state"] == PASS and state == WAIT
    if result["state"] == PASS or state == HOLD:
        result = dict(result, state=state, reasons=result["reasons"] + reasons)
    return dict(result, needs_check=needs_check)


def claims_check_run(sha, outcome):
    """The check run that stores a claim outcome on a commit.

    Reasons start with "- ", which gate_claims() reads back. Notes do not hold the PR, so they start with "* ".
    """
    lines, size = [], 0
    entries = [f"- {reason}" for reason in outcome["reasons"]] + [f"* not holding: {note}" for note in outcome["notes"]]
    for index, entry in enumerate(entries):
        size += len(entry) + 1
        if size > MAX_CLAIMS_CHARS:
            lines.append(f"{entry[:2]}{len(entries) - index} more; see the workflow log")
            break
        lines.append(entry)
    return {
        "name": CLAIMS_CHECK, "head_sha": sha, "external_id": claims_id(sha), "status": "completed",
        "conclusion": "success" if outcome["ok"] else "failure",
        "output": {"title": outcome["title"], "text": "\n".join(lines),
                   "summary": "Changed claims checked against source and live-facts.md."
                              " See plugins/extrachill-docs/docs/docs-agent-runner.md (\"Claim check\")."},
    }


def plan(prs):
    """Decide actions for evaluated PRs.

    prs: [{"number", "created_at", "components", "state", ...}]
    Returns [(number, action)] with action in {"merge", "hold", "wait", "queued"}.
    Per component, oldest first: a WAIT PR blocks newer ones ("queued"), the first
    PASS PR merges, and newer PASS PRs are queued for the next run (main moved).
    A nightly PR counts for every component it touches, also while queued.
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
        elif state == WAIT:
            actions.append((pr["number"], "wait"))
        else:
            actions.append((pr["number"], "merge"))
        blocked |= components
    return actions


def active_runs(runs):
    """Ids of workflow runs that have not finished (queued, waiting, running...)."""
    return [run["id"] for run in runs if run.get("status") != "completed"]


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


SCRIPTS = Path(__file__).resolve().parent
PLATFORM_MAP = SCRIPTS.parent / "runner-configs/platform-map.yml"


def load_script(name):
    spec = importlib.util.spec_from_file_location(name.replace("-", "_"), SCRIPTS / f"{name}.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def load_components():
    """Components with a runner block, read by docs-agent-config.py (needs PyYAML)."""
    return load_script("docs-agent-config").configured_components(PLATFORM_MAP)


def write_snapshots(directory, prs):
    """Write DIR/<number>.json for each (number, sha, files), and the job matrix to GITHUB_OUTPUT."""
    config = load_script("docs-agent-config")
    configured = config.configured_components(PLATFORM_MAP)
    directory.mkdir(parents=True, exist_ok=True)
    fields = ("filename", "previous_filename", "status", "additions", "deletions", "patch")
    for number, sha, files in prs:
        scope = {}
        for item in files:
            component = item["filename"].split("/")[1]
            scope[item["filename"]] = config.source_refs(component, PLATFORM_MAP) if component in configured else []
        (directory / f"{number}.json").write_text(json.dumps({
            "number": number, "sha": sha, "scope": scope,
            "files": [{key: item[key] for key in fields if key in item} for item in files],
        }))
    numbers = json.dumps([number for number, _, _ in prs])
    print(f"PRs needing a claim check: {numbers}")
    if os.environ.get("GITHUB_OUTPUT"):
        with open(os.environ["GITHUB_OUTPUT"], "a") as output:
            output.write(f"prs={numbers}\n")


def record(gh, snapshots, results, dry_run, root=SCRIPTS.parents[2]):
    """Judge each checked PR in plain Python and store the outcome on its commit.

    A PR with a snapshot but no readable result is held: its check crashed or timed out.
    """
    claims = load_script("docs-agent-claims")
    for path in sorted(snapshots.glob("*.json")):
        snapshot = json.loads(path.read_text())
        number, sha = snapshot["number"], snapshot["sha"]
        try:
            result = json.loads((results / path.name).read_text())
        except FileNotFoundError:
            result = None
        except ValueError:
            result = "unreadable"
        outcome = claims.outcome(snapshot, result, root)
        if outcome is None:
            print(f"#{number}: ignored a claim result for another commit")
            continue
        print(f"#{number} at {sha}: {outcome['title']}")
        for line in outcome["verdicts"] + [reason for reason in outcome["reasons"] if reason not in outcome["verdicts"]]:
            print(f"- {line}")
        if dry_run:
            print(f"#{number}: the claim check would {'pass' if outcome['ok'] else 'hold'} this PR; nothing was recorded")
        else:
            gh.request("POST", "/check-runs", claims_check_run(sha, outcome))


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
    parser.add_argument("--select", type=Path, metavar="DIR", help="only write snapshots of PRs that need a claim check")
    parser.add_argument("--pr", type=int, help="with --select: check this PR again; with --dry-run, whatever its gates say")
    parser.add_argument("--record", type=Path, nargs=2, metavar=("SNAPSHOTS", "RESULTS"), help="only store claim results")
    args = parser.parse_args(argv)
    token = os.environ.get("GH_TOKEN") or os.environ.get("GITHUB_TOKEN")
    if not args.repo or not token:
        parser.error("--repo (or GITHUB_REPOSITORY) and GH_TOKEN are required")
    gh = GitHub(args.repo, token)
    if args.record:
        record(gh, *args.record, args.dry_run)
        return 0
    if args.select and args.dry_run:
        # A plain dry run reports the gates without paying for a check.
        chosen = []
        if args.pr:
            files = [item for item in gh.paged(f"/pulls/{args.pr}/files")
                     if re.match(r"plugins/[^/]+/docs/(user|partner)/", item["filename"])]
            chosen = [(args.pr, gh.request("GET", f"/pulls/{args.pr}")["head"]["sha"], files)]
        write_snapshots(args.select, chosen)
        return 0
    # The workflow's own token has actions: read; the app token may not.
    actions = GitHub(args.repo, os.environ.get("ACTIONS_TOKEN") or token)
    recent = actions.request("GET", f"/actions/workflows/{DOCS_AGENT_WORKFLOW}/runs?per_page=100")["workflow_runs"]
    active = active_runs(recent)
    if active:
        print(f"Docs Agent run(s) still active: {', '.join(map(str, active))}; waiting for the batch to finish")
        return 0
    components = load_components()

    open_prs = [pr for pr in gh.paged("/pulls?state=open")
                if pr["base"]["ref"] == "main" and pr["head"]["ref"].startswith(BRANCH_PREFIX) and not pr.get("draft")]
    evaluated, changed = {}, {}
    for pr in open_prs:
        number = pr["number"]
        files = gh.paged(f"/pulls/{number}/files")
        runs = gh.paged(f"/commits/{pr['head']['sha']}/check-runs", key="check_runs")
        result = evaluate(
            {"author": pr["user"]["login"], "head_ref": pr["head"]["ref"], "title": pr["title"],
             "mergeable": gh.request("GET", f"/pulls/{number}").get("mergeable")},  # Not in the list response.
            files, runs, components,
        )
        if args.select and number == args.pr:
            runs = []  # A person asked for a new claim check.
        result = apply_claims(result, runs, pr["head"]["sha"])
        changed[number] = files
        result.update(number=number, created_at=pr["created_at"], sha=pr["head"]["sha"], title=pr["title"])
        evaluated[number] = result
        print(f"#{number} [{', '.join(result['components'])}] {result['state']}: " + ("; ".join(result["reasons"]) or "all gates pass"))

    if args.select:
        write_snapshots(args.select, [
            (number, evaluated[number]["sha"], changed[number])
            for number, action in plan(list(evaluated.values()))
            if action == "wait" and evaluated[number]["needs_check"]
        ])
        return 0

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
                    "sha": result["sha"],  # Refuse if Docs Agent force-pushed meanwhile.
                    "commit_title": f"{result['title']} (#{number})",
                })
                print(f"#{number}: merged")
            except urllib.error.HTTPError as error:
                detail = error.read().decode(errors="replace")
                print(f"#{number}: merge failed ({error.code}): {detail}", file=sys.stderr)
                if error.code in (405, 409):
                    # Not mergeable (conflict) or head moved.
                    upsert_comment(gh, number, hold_comment(
                        [f"{', '.join(f'`{name}`' for name in result['components'])}: all gates passed but "
                         f"GitHub refused the merge ({error.code})"]), args.dry_run)
                else:
                    status = 1
        else:
            print(f"#{number}: {action}")
    return status


if __name__ == "__main__":
    sys.exit(main())

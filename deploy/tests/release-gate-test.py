#!/usr/bin/env python3
"""Release gate and merge queue cleanup (#2835): python3 deploy/tests/release-gate-test.py

Runs offline: `gh` is a stub that answers from fixtures. Requires PyYAML and git.
"""
from datetime import datetime, timezone
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import unittest
import yaml

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "deploy/release-gate.py"
RELEASE_RULES = Path(os.environ.get("HOMEBOY_ACTION_DIR") or ROOT / "deploy/tests/fixtures/release-train")
WORKFLOW = yaml.safe_load((ROOT / ".github/workflows/release.yml").read_text())
SPEC = importlib.util.spec_from_file_location("release_gate", SCRIPT)
GATE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(GATE)
TRAIN = GATE.load_release_train()

NOW = 1_800_000_000
LIVE, OLD = "a" * 40, "b" * 40

# Logs each call, then answers with the first fixture whose key is in the arguments.
GH_STUB = """#!/usr/bin/env python3
import json, os, sys
args = ' '.join(sys.argv[1:])
with open(os.environ['GH_LOG'], 'a') as log:
    log.write(' '.join(args.split()) + '\\n')
for key, value in json.load(open(os.environ['GH_FIXTURES'])):
    if key in args:
        if value == 'fail':
            sys.exit('gh: HTTP 502')
        print(json.dumps(value))
        break
else:
    sys.exit('unexpected gh call: ' + args)
"""


def minutes_ago(minutes, now=NOW):
    return datetime.fromtimestamp(now - minutes * 60, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def merge_run(run_id, head, age=10, now=NOW, **extra):
    return {"id": run_id, "name": "Homeboy", "event": "merge_group", "status": "queued",
            "head_sha": head, "created_at": minutes_ago(age, now), **extra}


def queue(*heads):
    nodes = [{"headCommit": {"oid": h} if h else None} for h in heads]
    return {"data": {"repository": {"mergeQueue": {"entries": {"totalCount": len(nodes), "nodes": nodes}}}}}


def run_script(command, fixtures, cwd=ROOT, event="push"):
    with tempfile.TemporaryDirectory() as tmp:
        tmp = Path(tmp)
        (tmp / "gh").write_text(GH_STUB)
        (tmp / "gh").chmod(0o755)
        (tmp / "fixtures").write_text(json.dumps(fixtures))
        for name in ("log", "output"):
            (tmp / name).touch()
        env = {**os.environ, "PATH": f"{tmp}:{os.environ['PATH']}", "GH_LOG": str(tmp / "log"),
               "GH_FIXTURES": str(tmp / "fixtures"), "GITHUB_OUTPUT": str(tmp / "output"),
               "GITHUB_STEP_SUMMARY": str(tmp / "summary"), "GITHUB_EVENT_NAME": event, "GITHUB_RUN_ID": "99",
               "GITHUB_REPOSITORY": "Extra-Chill/extrachill", "HOMEBOY_ACTION_DIR": str(RELEASE_RULES)}
        env.pop("RELEASE_RUNS_FILE", None)
        proc = subprocess.run(["python3", str(SCRIPT), command], cwd=cwd, env=env, capture_output=True, text=True)
        return proc, (tmp / "output").read_text().strip(), (tmp / "log").read_text().splitlines()


class DecisionTest(unittest.TestCase):
    def decide(self, event="push", heads=(LIVE,), waited=5, releasing=False):
        oldest = None if waited is None else NOW - waited * 60
        return GATE.decide(event, None if heads is None else list(heads), oldest, NOW, lambda: releasing)[0]

    def test_empty_queue_releases(self):
        self.assertTrue(self.decide(heads=()))
        self.assertTrue(self.decide("schedule", heads=()))

    def test_busy_queue_holds(self):
        self.assertFalse(self.decide())
        self.assertFalse(self.decide("schedule"))
        self.assertFalse(self.decide(heads=(None,)), "an entry without a head commit is still live")
        self.assertFalse(self.decide(waited=None))

    def test_maximum_wait_releases(self):
        self.assertEqual(GATE.MAX_WAIT_MINUTES, 60)
        self.assertFalse(self.decide(waited=60))
        self.assertTrue(self.decide(waited=61))
        self.assertTrue(self.decide("schedule", waited=61))
        self.assertFalse(self.decide(waited=61, releasing=True), "another run is already releasing")

    def test_dispatch_always_releases(self):
        self.assertTrue(self.decide("workflow_dispatch", waited=None, releasing=True))

    def test_unreadable_queue_releases(self):
        self.assertTrue(self.decide(heads=None))
        self.assertTrue(self.decide("schedule", heads=None))

    def test_schedule_with_nothing_unreleased_holds(self):
        for heads in ((), (LIVE,), None):
            self.assertFalse(self.decide("schedule", heads=heads, waited=None))


class GateScriptTest(unittest.TestCase):
    """The whole decide command, on a real repository with a stubbed API."""

    def setUp(self):
        scratch = tempfile.TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        self.repo = Path(scratch.name)
        self.git("init", "--quiet", "--initial-branch=main")
        for component in ("events", "docs-only"):
            path = self.repo / "plugins" / component
            path.mkdir(parents=True)
            (path / "homeboy.json").write_text(json.dumps({"id": component}))
        self.commit("events", age=600)
        self.git("tag", "events-v1.0.0")
        self.git("tag", "docs-only-v1.0.0")
        # Evaluated and declined by Release: never counts as unreleased again.
        self.evaluated = self.commit("docs-only", age=500)

    def git(self, *args, **env):
        identity = {f"GIT_{who}_{key}": value for who in ("AUTHOR", "COMMITTER")
                    for key, value in (("NAME", "Gate test"), ("EMAIL", "gate@example.com"))}
        return subprocess.check_output(["git", *args], cwd=self.repo, text=True,
                                       env={**os.environ, **identity, **env}).strip()

    def commit(self, component, age):
        (self.repo / "plugins" / component / "code.php").write_text(str(age))
        self.git("add", "-A")
        self.git("commit", "--quiet", "-m", "change", GIT_COMMITTER_DATE=f"{int(time.time()) - age * 60} +0000")
        return self.git("rev-parse", "HEAD")

    def gate(self, event="push", merge_queue=None, active=(), jobs=()):
        done = {"id": 1, "run_number": 1, "status": "completed", "conclusion": "success", "head_sha": self.evaluated}
        # A held run succeeded at a newer head but evaluated nothing.
        held = {**done, "id": 2, "run_number": 2, "head_sha": self.git("rev-parse", "HEAD")}
        artifact = {"created_at": minutes_ago(400), "workflow_run": {
            "id": 1, "head_branch": "main", "head_repository_id": 7, "repository_id": 7}}
        return run_script("decide", [
            ["graphql", merge_queue or queue(LIVE)],
            ["workflows/release.yml/runs", {"workflow_runs": [*active, held, done]}],
            ["actions/artifacts", {"artifacts": [artifact]}],
            ["/jobs", {"jobs": list(jobs)}],
        ], cwd=self.repo, event=event)

    def test_waits_for_the_queue_up_to_the_maximum(self):
        self.commit("events", age=30)
        proc, output, _ = self.gate()
        self.assertEqual((proc.returncode, output), (0, "release=false"), proc.stderr)
        self.assertIn("waited 30 of at most 60 minutes", proc.stdout)
        self.assertEqual(self.gate(merge_queue=queue())[1], "release=true")

        # The oldest commit counts, not the newest.
        self.commit("events", age=90)
        self.commit("events", age=1)
        self.assertEqual(self.gate("schedule")[1], "release=true")

        running = [{"id": 5, "run_number": 5, "status": "in_progress"}]
        job = {"name": "release / Serial monorepo releases", "status": "in_progress"}
        self.assertEqual(self.gate(active=running, jobs=[job])[1], "release=false")
        self.assertEqual(self.gate(active=running, jobs=[{**job, "status": "completed"}])[1], "release=true")
        self.assertEqual(self.gate(active=[{**running[0], "id": 99}], jobs=[job])[1], "release=true", "not this run")

    def test_schedule_ends_when_only_declined_commits_remain(self):
        proc, output, _ = self.gate("schedule", merge_queue=queue())
        self.assertEqual(output, "release=false", proc.stderr)
        self.assertIn("nothing is unreleased", proc.stdout)

    def test_api_errors_warn_and_release(self):
        self.commit("events", age=1)
        for broken in ("fail", {"data": {"repository": {"mergeQueue": None}}}):
            proc, output, _ = self.gate(merge_queue=broken)
            self.assertEqual((proc.returncode, output), (0, "release=true"), proc.stderr)
            self.assertIn("::warning::Could not read the merge queue", proc.stdout)
        proc, output, _ = run_script("decide", [["", "fail"]], cwd=self.repo)
        self.assertEqual((proc.returncode, output), (0, "release=true"), proc.stderr)
        self.assertIn("::warning::Could not determine what is unreleased", proc.stdout)

    def test_dispatch_reads_nothing(self):
        proc, output, calls = run_script("decide", [["", "fail"]], cwd=self.repo, event="workflow_dispatch")
        self.assertEqual((proc.returncode, output, calls), (0, "release=true", []), proc.stderr)


class EvaluatedRunsTest(unittest.TestCase):
    @staticmethod
    def artifact(run_id, branch="main", head_repo=7):
        return {"created_at": minutes_ago(100 - run_id), "workflow_run": {
            "id": run_id, "head_branch": branch, "head_repository_id": head_repo, "repository_id": 7}}

    def test_only_real_evaluations_count(self):
        runs = [{"id": i, "status": "completed", "conclusion": "success"} for i in range(1, 6)]
        runs[1]["display_title"] = TRAIN.DRY_RUN_TITLE
        marked = TRAIN.mark_evaluated(runs, [self.artifact(1), self.artifact(2), self.artifact(3, branch="topic"),
                                             self.artifact(4, head_repo=8)], self.fail)
        self.assertEqual([r["id"] for r in marked if r["evaluated"]], [1])
        self.assertEqual(WORKFLOW["run-name"], "${{ inputs.dry-run && '" + TRAIN.DRY_RUN_TITLE + "' || '' }}")

    def test_finds_an_evaluation_older_than_the_listed_runs(self):
        older = {1: "success", 2: "failure"}
        marked = TRAIN.mark_evaluated(
            [{"id": 9, "conclusion": "success"}], [self.artifact(1), self.artifact(2)],
            lambda run_id: {"id": run_id, "status": "completed", "conclusion": older[run_id]})
        self.assertEqual([(r["id"], r["evaluated"]) for r in marked], [(9, False), (1, True)])


class CancelTest(unittest.TestCase):
    def picked(self, runs, heads):
        return [r["id"] for r in GATE.superseded(runs, heads, NOW)]

    def test_selection(self):
        runs = [merge_run(1, LIVE), merge_run(2, OLD, age=1), merge_run(3, OLD), merge_run(3, OLD),
                merge_run(4, OLD, status="in_progress"), merge_run(5, OLD, status="completed"),
                merge_run(6, OLD, event="pull_request")]
        self.assertEqual(self.picked(runs, [LIVE]), [3, 4])
        self.assertEqual(self.picked(runs, []), [1, 3, 4], "an empty queue has no live run")

    def test_uncertain_queue_cancels_nothing(self):
        self.assertEqual(self.picked([merge_run(3, OLD)], [LIVE, None]), [])
        self.assertEqual(self.picked([merge_run(3, OLD)], None), [])

    def cancel(self, merge_queue, cancel_result=None):
        now = time.time()
        return run_script("cancel", [
            ["/runs/3/cancel", cancel_result], ["/runs/4/cancel", {}],
            ["status=queued", {"workflow_runs": [merge_run(1, LIVE, now=now), merge_run(3, OLD, now=now)]}],
            ["status=in_progress", {"workflow_runs": [merge_run(4, OLD, now=now, status="in_progress")]}],
            ["status=", {"workflow_runs": []}], ["graphql", merge_queue]])

    def test_reads_runs_before_the_queue_and_survives_a_failed_cancel(self):
        proc, _, calls = self.cancel(queue(LIVE), cancel_result="fail")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertIn("::warning::Could not cancel Homeboy 3", proc.stdout)
        self.assertIn("Cancelled superseded Homeboy 4", proc.stdout)
        kinds = ["cancel" if "/cancel" in c else "queue" if "graphql" in c else "runs" for c in calls]
        self.assertEqual(kinds, ["runs"] * 4 + ["queue"] + ["cancel"] * 2)

    def test_unreadable_or_incomplete_queue_cancels_nothing(self):
        more = queue(LIVE)
        more["data"]["repository"]["mergeQueue"]["entries"]["totalCount"] = 2
        for merge_queue in ("fail", queue(LIVE, None), more):
            proc, _, calls = self.cancel(merge_queue)
            self.assertEqual(proc.returncode, 0, proc.stderr)
            self.assertFalse([c for c in calls if "/cancel" in c])


class WorkflowTest(unittest.TestCase):
    def test_release_workflow_contract(self):
        triggers = WORKFLOW[True] if True in WORKFLOW else WORKFLOW["on"]
        self.assertEqual(set(triggers), {"push", "schedule", "workflow_dispatch"})
        self.assertEqual(set(triggers["workflow_dispatch"]["inputs"]), {"dry-run", "component", "bump"})
        jobs = WORKFLOW["jobs"]
        # deploy.yml's route step looks for the jobs of the called workflow, "release / ...".
        self.assertNotIn("name", jobs["release"])
        self.assertEqual(jobs["release"]["needs"], "gate")
        self.assertIn("needs.gate.outputs.release != 'false'", jobs["release"]["if"])
        self.assertEqual(jobs["release"]["concurrency"], {"group": "release", "cancel-in-progress": False})
        self.assertNotIn("concurrency", WORKFLOW)

        self.assertNotIn("actions", WORKFLOW["permissions"])
        cancelling = {name for name, job in jobs.items()
                      if any("release-gate.py cancel" in s.get("run", "") for s in job.get("steps", []))}
        writers = {name for name, job in jobs.items() if job.get("permissions", {}).get("actions") == "write"}
        self.assertEqual(cancelling, {"gate", "cancel-superseded"})
        self.assertEqual(writers, cancelling)
        for name in cancelling:
            self.assertTrue(jobs[name]["continue-on-error"])


if __name__ == "__main__":
    unittest.main()

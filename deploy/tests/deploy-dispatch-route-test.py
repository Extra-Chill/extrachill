#!/usr/bin/env python3
"""Dispatch routing in deploy.yml (#1092): python3 deploy/tests/deploy-dispatch-route-test.py

Runs the real `route` step script from the workflow against this checkout, so
the test exercises the same bash and the same registry files CI would.
Requires PyYAML, bash and jq.
"""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = yaml.safe_load((ROOT / ".github/workflows/deploy.yml").read_text())


def route_script():
    steps = WORKFLOW["jobs"]["route"]["steps"]
    return next(s for s in steps if s.get("id") == "route")["run"]


def run_route(event, component="", version="", repository="", release_jobs=None):
    """release_jobs: job names a stub `gh` lists for the Release run; "fail" fails it."""
    with tempfile.TemporaryDirectory() as tmp:
        output = Path(tmp) / "output"
        summary = Path(tmp) / "summary"
        output.touch()
        summary.touch()
        env = dict(
            os.environ,
            EVENT=event,
            D_COMPONENT=component,
            D_VERSION=version,
            D_REPOSITORY=repository,
            GITHUB_OUTPUT=str(output),
            GITHUB_STEP_SUMMARY=str(summary),
            RELEASE_RUN_ID="",
        )
        if release_jobs is not None:
            stub = Path(tmp) / "gh"
            body = "exit 1" if release_jobs == "fail" else "cat <<'JOBS'\n" + "\n".join(release_jobs) + "\nJOBS"
            stub.write_text(f"#!/bin/sh\n{body}\n")
            stub.chmod(0o755)
            env.update(PATH=f"{tmp}:{os.environ['PATH']}", RELEASE_RUN_ID="42", GITHUB_REPOSITORY="Extra-Chill/extrachill")
        proc = subprocess.run(
            ["bash", "-c", route_script()], cwd=ROOT, env=env, capture_output=True, text=True
        )
        outputs = dict(l.split("=", 1) for l in output.read_text().splitlines() if "=" in l)
        return proc, outputs, summary.read_text()


def registered():
    return sorted(p.stem for p in (ROOT / "deploy/homeboy/components").glob("*.json"))


def monorepo_members():
    data = json.loads((ROOT / "deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json").read_text())
    return [c["id"] for c in data["components"]]


class DispatchRouteTest(unittest.TestCase):
    def test_deploy_job_is_gated_on_route(self):
        deploy = WORKFLOW["jobs"]["deploy"]
        self.assertEqual(deploy["needs"], "route")
        self.assertEqual(deploy["if"], "needs.route.outputs.deploy == 'true'")

    def test_registered_dispatch_deploys(self):
        for component in registered():
            proc, out, _ = run_route("repository_dispatch", component, "1.2.3", "Extra-Chill/x")
            self.assertEqual(proc.returncode, 0, proc.stderr)
            self.assertEqual(out.get("deploy"), "true", component)

    def test_unregistered_dispatch_is_a_logged_noop(self):
        proc, out, summary = run_route("repository_dispatch", "wp-native-shell", "0.4.0", "Extra-Chill/wp-native")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(out.get("deploy"), "false")
        self.assertIn("::notice::Skipping dispatched wp-native-shell 0.4.0 from Extra-Chill/wp-native", proc.stdout)
        self.assertIn("not a registered deployable", proc.stdout)
        self.assertIn("Dispatch ignored", summary)

    def test_monorepo_member_dispatch_is_a_logged_noop(self):
        members = monorepo_members()
        self.assertTrue(members)
        for component in members:
            proc, out, _ = run_route("repository_dispatch", component, "1.0.0", "Extra-Chill/extrachill")
            self.assertEqual(proc.returncode, 0, proc.stderr)
            self.assertEqual(out.get("deploy"), "false", component)
            self.assertIn("deploys through the monorepo project, not a release-asset dispatch", proc.stdout)

    def test_malformed_dispatch_reaches_plan_and_fails_there(self):
        # Missing or invalid ids are not silently dropped: Plan rejects them.
        for component in ("", "../etc", "Bad_Id"):
            proc, out, _ = run_route("repository_dispatch", component, "1.0.0")
            self.assertEqual(proc.returncode, 0, proc.stderr)
            self.assertEqual(out.get("deploy"), "true", repr(component))

    def test_other_events_always_deploy(self):
        # Manual runs naming an unknown component must still fail loudly in Plan.
        for event in ("schedule", "workflow_run", "workflow_dispatch"):
            proc, out, _ = run_route(event, "wp-native-shell", "0.4.0")
            self.assertEqual(proc.returncode, 0, proc.stderr)
            self.assertEqual(out.get("deploy"), "true", event)

    def test_held_release_run_does_not_deploy(self):
        # #2835: the gate ended the run, so the called release workflow has no jobs.
        proc, out, _ = run_route("workflow_run", release_jobs=["Release gate", "release", "Cancel superseded merge queue runs"])
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(out.get("deploy"), "false")
        self.assertIn("released nothing", proc.stdout)
        for jobs in (["Release gate", "release / Serial monorepo releases", "release / Release"], [], "fail"):
            proc, out, _ = run_route("workflow_run", release_jobs=jobs)
            self.assertEqual(proc.returncode, 0, proc.stderr)
            self.assertEqual(out.get("deploy"), "true", jobs)

    def test_skipped_runs_never_enter_the_deploy_queue(self):
        # GitHub keeps one pending run per group; a skipped run must not displace it.
        self.assertNotIn("concurrency", WORKFLOW)
        self.assertNotIn("concurrency", WORKFLOW["jobs"]["route"])
        self.assertEqual(WORKFLOW["jobs"]["deploy"]["concurrency"], {"group": "deploy-main", "cancel-in-progress": False})

    def test_toolchain_release_uses_normal_registration(self):
        self.assertNotIn("TOOLCHAIN_COMPONENT", WORKFLOW["env"])
        self.assertNotIn("wp-coding-agents", route_script())
        self.assertIn("wp-coding-agents", registered())
        proc, out, summary = run_route("repository_dispatch", "wp-coding-agents", "3.31.2", "Extra-Chill/wp-coding-agents")
        plugin_proc, plugin_out, plugin_summary = run_route("repository_dispatch", "data-machine", "1.2.3")
        self.assertEqual(proc.returncode, 0, proc.stderr)
        self.assertEqual(out.get("deploy"), "true")
        self.assertEqual((proc.stdout, out, summary), (plugin_proc.stdout, plugin_out, plugin_summary))

    def test_plan_turns_every_dispatch_into_poll_tick(self):
        plan = next(s for s in WORKFLOW["jobs"]["deploy"]["steps"] if s.get("id") == "plan")["run"]
        for component in ("wp-coding-agents", "data-machine"):
            with tempfile.TemporaryDirectory() as tmp:
                env = dict(os.environ, EVENT="repository_dispatch", D_COMPONENT=component, D_VERSION="1.2.3",
                           AUTOMATION="enabled",
                           GITHUB_OUTPUT=str(Path(tmp) / "o"))
                proc = subprocess.run(["bash", "-c", plan], cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(proc.returncode, 0, proc.stderr)
                outputs = dict(line.split("=", 1) for line in Path(env["GITHUB_OUTPUT"]).read_text().splitlines())
            self.assertEqual(outputs["scope"], "--outdated", component)
            self.assertEqual(outputs["command"], "deploy extrachill-site --outdated")
            # #2465: unattended monorepo deploys ship releases, never a dangerous --ref.
            self.assertEqual(outputs["monorepo_flags"], "--verify")
            self.assertEqual(outputs["monorepo_mode"], "release")

    def test_no_separate_toolchain_upgrade_step(self):
        for step in WORKFLOW["jobs"]["deploy"]["steps"]:
            self.assertNotEqual(step.get("id"), "coding_agents")
            self.assertNotIn("deploy/wp-coding-agents/upgrade.sh", step.get("run", ""))

    def test_plan_still_rejects_unregistered_components(self):
        plan = next(s for s in WORKFLOW["jobs"]["deploy"]["steps"] if s.get("id") == "plan")["run"]
        self.assertIn('test -f "deploy/homeboy/components/${component}.json" || {', plan)


if __name__ == "__main__":
    unittest.main()

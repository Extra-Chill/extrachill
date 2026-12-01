#!/usr/bin/env python3
"""Targeted tests: python3 deploy/tests/deploy-monorepo-test.py (requires PyYAML)."""
import json
from pathlib import Path
import os
import subprocess
import tempfile
import unittest
import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / ".github/workflows/deploy-monorepo.yml"


def components(path):
    return json.loads((ROOT / path).read_text())["components"]


class MonorepoDeployTest(unittest.TestCase):
    def test_projects_partition_members_from_the_release_poller(self):
        poller = {c["id"] for c in components("deploy/homeboy/projects/extrachill-site/extrachill-site.json")}
        attachments = components("deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json")
        members = {json.loads(m.read_text())["id"] for m in ROOT.glob("plugins/*/homeboy.json")}
        members |= {json.loads(m.read_text())["id"] for m in ROOT.glob("themes/*/homeboy.json")}
        self.assertEqual({a["id"] for a in attachments}, members)
        self.assertFalse(poller & members, "the release poller must never deploy a monorepo member")
        registry = {p.stem for p in (ROOT / "deploy/homeboy/components").glob("*.json")}
        self.assertEqual(registry, poller)
        # Homeboy resolves attachments from the workspace root at deploy time.
        for attachment in attachments:
            manifest = ROOT / attachment["local_path"] / "homeboy.json"
            self.assertFalse(Path(attachment["local_path"]).is_absolute())
            self.assertEqual(json.loads(manifest.read_text())["id"], attachment["id"])

    def test_booking_deploys_before_events(self):
        # Homeboy deploys project attachments one at a time, in order. Booking
        # must arrive before Events relinquishes the code it took over.
        ids = [a["id"] for a in components("deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json")]
        self.assertLess(ids.index("extrachill-booking"), ids.index("extrachill-events"))

    def test_workflow_contract(self):
        workflow = yaml.safe_load(WORKFLOW.read_text())
        legacy = yaml.safe_load((ROOT / ".github/workflows/deploy.yml").read_text())
        self.assertEqual(workflow["concurrency"], legacy["concurrency"])
        self.assertEqual(workflow["concurrency"], {"group": "deploy-main", "cancel-in-progress": False})
        triggers = workflow[True] if True in workflow else workflow["on"]
        self.assertEqual(set(triggers), {"workflow_run", "schedule", "workflow_dispatch"})
        # A pending deploy.yml run can replace a pending run of this workflow in
        # the shared group; the poll is what runs it again (#2079). Its minutes
        # must not collide with deploy.yml's poll.
        legacy_triggers = legacy[True] if True in legacy else legacy["on"]
        minutes = lambda t: set(t["schedule"][0]["cron"].split()[0].split(","))
        self.assertFalse(minutes(triggers) & minutes(legacy_triggers))
        steps = workflow["jobs"]["deploy"]["steps"]
        names = {s.get("name"): s for s in steps}
        # One Homeboy release everywhere: the gate binary and both actions.
        actions = [s for s in steps if s.get("uses") == "Extra-Chill/homeboy-action@v2"]
        self.assertEqual([s["name"] for s in actions], ["Select outdated components", "Deploy"])
        for step in actions:
            self.assertEqual(step["with"]["version"], "${{ env.HOMEBOY_VERSION }}")
            self.assertEqual(step["with"]["config-dir"], "deploy/homeboy")
        gate = names["Prepare pinned Homeboy binary for the gate"]["run"]
        self.assertIn('"${HOMEBOY_SHA256}"', gate)
        self.assertIn("sha256sum --check --strict", gate)
        # Selection never mutates; only an enabled, non-dry-run Deploy does.
        self.assertTrue(names["Select outdated components"]["with"]["commands"].endswith("--outdated --dry-run"))
        self.assertIn("steps.plan.outputs.dry_run == 'false'", names["Deploy"]["if"])
        self.assertIn("--outdated --verify --confirm-dangerous", names["Deploy"]["with"]["commands"])
        order = [s.get("name") for s in steps]
        self.assertLess(order.index("Network rig gate"), order.index("Deploy"))
        self.assertEqual(names["Network rig gate"]["env"]["HOMEBOY_SETTINGS_JSON"], "${{ steps.plan.outputs.gate_settings_json }}")

    def test_frontend_build_failures_fail_closed(self):
        # #2038: the WordPress build downgrades a failed frontend build to a
        # warning unless HOMEBOY_REQUIRE_FRONTEND=1, then ships a zip without
        # build/. Every packaging step must run with it set.
        workflow = yaml.safe_load(WORKFLOW.read_text())
        self.assertEqual(workflow["env"]["HOMEBOY_REQUIRE_FRONTEND"], "1")
        legacy = yaml.safe_load((ROOT / ".github/workflows/deploy.yml").read_text())
        packaging = [
            step for job in legacy["jobs"].values() for step in job.get("steps", [])
            if "--outdated --dry-run" in str(step.get("run", ""))
        ]
        self.assertTrue(packaging)
        for step in packaging:
            self.assertEqual(step["env"]["HOMEBOY_REQUIRE_FRONTEND"], "1", step.get("name"))

    def test_plan_passes_current_packages_to_the_gate(self):
        workflow = yaml.safe_load(WORKFLOW.read_text())
        plan = next(s for s in workflow["jobs"]["deploy"]["steps"] if s.get("id") == "plan")
        rows = [
            {"id": "extrachill-cache", "status": "current", "artifact_path": "/runner/cache/extrachill-cache.zip", "content_key": "cache-key"},
            {"id": "extrachill", "status": "planned", "artifact_path": "/runner/cache/extrachill.zip", "content_key": "theme-key"},
        ]
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "homeboy-select").mkdir()
            (root / "homeboy-select/operations-1.json").write_text(json.dumps({"data": {"results": rows}}))
            output = root / "output"
            subprocess.run(["bash", "-c", plan["run"]], check=True, env={
                **os.environ, "RUNNER_TEMP": directory, "GITHUB_OUTPUT": str(output),
                "GITHUB_STEP_SUMMARY": str(root / "summary"), "SHA": "fixture", "EVENT": "workflow_dispatch",
                "AUTOMATION": "paused",
            })
            outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
        self.assertEqual(json.loads(outputs["components"]), ["extrachill"])
        self.assertEqual(json.loads(outputs["gate_settings_json"]), {"extrachill_monorepo_packages": {
            row["id"]: {key: row[key] for key in ("artifact_path", "content_key")} for row in rows
        }})


if __name__ == "__main__":
    unittest.main()

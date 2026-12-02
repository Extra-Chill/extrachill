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
ACTIONS = ROOT / ".github/actions"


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
        pin = yaml.safe_load((ACTIONS / "setup-gate-homeboy/action.yml").read_text())
        self.assertEqual(pin["runs"]["using"], "composite")
        pin_script = pin["runs"]["steps"][0]["run"]
        self.assertIn('"${HOMEBOY_SHA256}"', pin_script)
        self.assertIn("sha256sum --check --strict", pin_script)
        for definition in (workflow, legacy):
            job_steps = definition["jobs"]["deploy"]["steps"]
            setup = next(s for s in job_steps if s.get("name") == "Prepare pinned Homeboy binary for the gate")
            self.assertEqual(setup["uses"], "./.github/actions/setup-gate-homeboy")
            report = next(s for s in job_steps if s.get("name") == "Report to Discord")
            self.assertEqual(report["env"]["GATE_OUTCOME"], "${{ steps.gate.outputs.rig-outcome }}")
            self.assertEqual(report["env"]["GATE_SITE_ERRORS"], "${{ steps.gate.outputs.gate-site-errors }}")
        # Selection never mutates; only an enabled, non-dry-run Deploy does.
        self.assertTrue(names["Select outdated components"]["with"]["commands"].endswith("--outdated --dry-run"))
        self.assertIn("steps.plan.outputs.dry_run == 'false'", names["Deploy"]["if"])
        self.assertIn("--outdated --verify --confirm-dangerous", names["Deploy"]["with"]["commands"])
        order = [s.get("name") for s in steps]
        self.assertLess(order.index("Network rig gate"), order.index("Deploy"))
        gate = names["Network rig gate"]
        self.assertEqual(gate["id"], "gate")
        self.assertEqual(gate["uses"], "./.github/actions/network-rig-gate")
        self.assertEqual(gate["if"], "steps.plan.outputs.deploy_count != '0'")
        self.assertEqual(gate["with"], {
            "settings-json": "${{ steps.plan.outputs.gate_settings_json }}",
            "config-root": "${{ runner.temp }}/gate-homeboy",
            "summary-label": "Monorepo packages selected for the gate",
        })
        # No status override: a failed composite blocks the later Deploy via
        # the workflow's implicit success() check.
        self.assertNotIn("continue-on-error", gate)
        self.assertEqual(names["Deploy"]["if"], "steps.plan.outputs.dry_run == 'false' && steps.plan.outputs.deploy_count != '0'")

    def test_shared_gate_contract(self):
        action = yaml.safe_load((ACTIONS / "network-rig-gate/action.yml").read_text())
        self.assertEqual(action["runs"]["using"], "composite")
        self.assertEqual(set(action["inputs"]), {"settings-json", "config-root", "summary-label"})
        steps = {s["name"]: s for s in action["runs"]["steps"]}
        self.assertEqual(steps["Set up Node.js for the network rig gate"]["with"]["node-version"], 24)
        self.assertIn("google-chrome --version", steps["Check Chrome for the network rig gate"]["run"])
        for name in ("Install extrachill-network rig", "Network rig gate"):
            self.assertEqual(steps[name]["env"]["HOMEBOY_CONFIG_ROOT"], "${{ inputs.config-root || env.HOMEBOY_CONFIG_ROOT }}")
            self.assertNotIn("continue-on-error", steps[name])
        self.assertEqual(steps["Network rig gate"]["env"]["HOMEBOY_SETTINGS_JSON"], "${{ inputs.settings-json }}")
        self.assertEqual(action["outputs"]["rig-outcome"]["value"], "${{ steps.gate.outcome }}")
        self.assertEqual(action["outputs"]["gate-site-errors"]["value"], "${{ steps.gate_summary.outputs.gate_site_errors }}")
        upload = steps["Upload network rig gate evidence"]
        for step in (steps["Summarize network gate result"], upload):
            self.assertEqual(step["if"], "always() && (steps.gate.outcome == 'success' || steps.gate.outcome == 'failure')")
        self.assertEqual(upload["with"]["name"], "network-gate-evidence-${{ github.run_id }}")
        self.assertEqual(upload["with"]["path"].splitlines(), [
            "${{ runner.temp }}/extrachill-network-gate/rig-up-result.json",
            "${{ runner.temp }}/extrachill-network-gate/artifacts",
        ])

    def test_codebox_check_runs_the_executable_launcher_and_fails_closed(self):
        action = yaml.safe_load((ACTIONS / "network-rig-gate/action.yml").read_text())
        check = next(s["run"] for s in action["runs"]["steps"] if s["name"] == "Verify WP Codebox from homeboy-action")
        with tempfile.TemporaryDirectory() as directory:
            launcher = Path(directory) / "wp-codebox"
            env = {**os.environ, "HOMEBOY_WP_CODEBOX_BIN": str(launcher)}

            def run_check():
                return subprocess.run(["bash", "-c", check], env=env, capture_output=True).returncode

            self.assertNotEqual(run_check(), 0)
            launcher.write_text('#!/bin/sh\n[ "$1" = --version ] && printf "%s\\n" "$FIXTURE_VERSION"\n')
            env["FIXTURE_VERSION"] = "0.28.2"
            self.assertNotEqual(run_check(), 0)
            launcher.chmod(0o755)
            for version, expected_pass in [("0.28.1", False), ("0.28.2", True), ("0.34.5", True), ("", False)]:
                with self.subTest(version=version):
                    env["FIXTURE_VERSION"] = version
                    self.assertEqual(run_check() == 0, expected_pass)

    def test_gate_rejects_missing_package_settings_before_boot(self):
        action = yaml.safe_load((ACTIONS / "network-rig-gate/action.yml").read_text())
        boot = next(s["run"] for s in action["runs"]["steps"] if s.get("id") == "gate")
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            cli = root / "homeboy"
            cli.write_text('#!/bin/sh\nprintf "%s\\n" "$*" > "$RUNNER_TEMP/invocation"\n')
            cli.chmod(0o755)
            env = {**os.environ, "RUNNER_TEMP": directory, "HOMEBOY_GATE_BIN_DIR": directory}
            for settings in ("", "not-json", "{}", '{"extrachill_monorepo_packages":{}}'):
                with self.subTest(settings=settings):
                    result = subprocess.run(["bash", "-c", boot], capture_output=True, env={
                        **env, "HOMEBOY_SETTINGS_JSON": settings,
                    })
                    self.assertNotEqual(result.returncode, 0)
                    self.assertFalse((root / "invocation").exists())
            subprocess.run(["bash", "-c", boot], check=True, env={
                **env, "HOMEBOY_SETTINGS_JSON": '{"extrachill_monorepo_packages":{"fixture":{}}}',
            })
            self.assertEqual((root / "invocation").read_text().strip(),
                             f"rig up extrachill-network --output {root}/extrachill-network-gate/rig-up-result.json")

    def test_failure_summary_extracts_site_errors_even_without_a_run_id(self):
        action = yaml.safe_load((ACTIONS / "network-rig-gate/action.yml").read_text())
        summary = next(s["run"] for s in action["runs"]["steps"] if s.get("id") == "gate_summary")
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            gate = root / "extrachill-network-gate"
            artifacts = gate / "artifacts"
            artifacts.mkdir(parents=True)
            error = "extrachill-network: docs.extrachill.com missing expected plugins"
            (artifacts / "errors.jsonl").write_text(json.dumps({"error": error}))
            (artifacts / "recipe.json").write_text(json.dumps({"template": "extrachill-network: $site missing expected plugins"}))
            (gate / "rig-up-result.json").write_text(json.dumps({"data": {"payload": {"pipeline": {
                "steps": [{"label": "Load site", "status": "fail"}],
            }}}}))
            subprocess.run(["bash", "-c", summary], check=True, capture_output=True, env={
                **os.environ, "RUNNER_TEMP": directory, "GITHUB_OUTPUT": str(root / "output"),
                "GITHUB_STEP_SUMMARY": str(root / "summary"), "GATE_OUTCOME": "failure",
                "SUMMARY_LABEL": "Fixture packages", "GATE_SETTINGS": "{}",
            })
            text = (root / "summary").read_text()
            for detail in ("FAILED — deploy blocked", "Fixture packages:", "Load site (fail)", error):
                self.assertIn(detail, text)
            self.assertNotIn("$site", text)
            self.assertIn(f"gate_site_errors<<GATE_SITE_ERRORS_EOF\n{error}\n", (root / "output").read_text())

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

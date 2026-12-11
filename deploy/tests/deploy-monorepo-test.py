#!/usr/bin/env python3
"""Targeted tests: python3 deploy/tests/deploy-monorepo-test.py (requires PyYAML)."""
import json
from pathlib import Path
import os
import shutil
import subprocess
import tempfile
import unittest
import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / ".github/workflows/deploy.yml"
DEFINITION = yaml.safe_load(WORKFLOW.read_text())
STEPS = {s.get("name"): s for s in DEFINITION["jobs"]["deploy"]["steps"]}
ACTIONS = ROOT / ".github/actions"
DEPLOYMENT_LOG_FIXTURES = ROOT / "deploy/tests/fixtures/deployment-log"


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
        triggers = DEFINITION[True] if True in DEFINITION else DEFINITION["on"]
        self.assertEqual(set(triggers), {"workflow_run", "schedule", "workflow_dispatch", "repository_dispatch"})
        self.assertEqual(triggers["workflow_run"], {"workflows": ["Release"], "types": ["completed"], "branches": ["main"]})
        self.assertEqual(len(triggers["schedule"]), 1)
        self.assertEqual(triggers["workflow_dispatch"]["inputs"]["sha"]["default"], "")
        self.assertTrue(triggers["workflow_dispatch"]["inputs"]["dry_run"]["default"])
        for step in STEPS.values():
            if step.get("uses") == "Extra-Chill/homeboy-action@v2":
                self.assertEqual(step["with"]["version"], "${{ env.HOMEBOY_VERSION }}")
                self.assertEqual(step["with"]["config-dir"], "deploy/homeboy")
        pin = yaml.safe_load((ACTIONS / "setup-gate-homeboy/action.yml").read_text())
        pin_script = pin["runs"]["steps"][0]["run"]
        self.assertIn('"${HOMEBOY_SHA256}"', pin_script)
        self.assertIn("sha256sum --check --strict", pin_script)
        self.assertEqual(STEPS["Prepare pinned Homeboy binary for the gate"]["uses"], "./.github/actions/setup-gate-homeboy")
        report = STEPS["Report to Discord"]["env"]
        self.assertEqual(report["GATE_OUTCOME"], "${{ steps.gate.outputs.rig-outcome }}")
        self.assertEqual(report["GATE_SITE_ERRORS"], "${{ steps.gate.outputs.gate-site-errors }}")
        prefix = "deploy extrachill-monorepo --ref ${{ steps.sha.outputs.sha }} --outdated"
        self.assertEqual(STEPS["Resolve monorepo packages"]["with"]["commands"], prefix + " --dry-run")
        self.assertEqual(STEPS["Deploy monorepo"]["with"]["commands"], prefix + " ${{ steps.plan.outputs.monorepo_flags }}")
        for scope, name in [("monorepo", "Deploy monorepo"), ("external", "Deploy external releases")]:
            self.assertLess(list(STEPS).index("Network rig gate"), list(STEPS).index(name))
            # No status override: the default success() check blocks both deploys on a gate failure.
            self.assertEqual(STEPS[name]["if"], f"steps.selection.outputs.{scope}_count != '0'")
        self.assertNotIn("continue-on-error", STEPS["Network rig gate"])
        self.assertEqual(DEFINITION["env"]["HOMEBOY_REQUIRE_FRONTEND"], "1")

    def test_plan_modes(self):
        plan = STEPS["Plan"]["run"]
        for event, automation, dry_run, component in [
            ("schedule", "enabled", "false", ""),
            ("workflow_run", "enabled", "false", ""),
            ("repository_dispatch", "paused", "true", ""),
            ("workflow_run", "paused", "true", ""),
            ("workflow_dispatch", "paused", "false", "data-machine"),
            ("workflow_dispatch", "enabled", "true", ""),
        ]:
            with self.subTest(event=event, automation=automation, dry_run=dry_run), tempfile.TemporaryDirectory() as directory:
                output = Path(directory) / "output"
                subprocess.run(["bash", "-c", plan], cwd=ROOT, check=True, capture_output=True, env={
                    **os.environ, "GITHUB_OUTPUT": str(output), "EVENT": event, "AUTOMATION": automation,
                    "M_DRY_RUN": dry_run, "M_COMPONENT": component, "M_VERSION": "1.2.3",
                    "D_COMPONENT": "data-machine", "D_VERSION": "1.2.3", "M_SKIP_GATE": "false",
                })
                outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
                external = f"{component} --version 1.2.3" if component else "--outdated"
                command = f"deploy extrachill-site {external}"
                self.assertEqual(outputs["resolve_command"], command + " --dry-run")
                self.assertEqual(outputs["command"], command + (" --dry-run" if dry_run == "true" else ""))
                self.assertEqual(outputs["dry_run"], dry_run)
                self.assertEqual(outputs["monorepo_flags"], "--dry-run" if dry_run == "true" else "--verify --confirm-dangerous")
                verify_scope = f" {component}" if component else ""
                self.assertEqual(outputs["verify_command"], f"deploy extrachill-site{verify_scope} --check")

    def test_ref_defaults_to_latest_main_and_honors_manual_override(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)

            def git(*args):
                return subprocess.check_output(["git", *args], cwd=root, text=True, stderr=subprocess.PIPE).strip()

            git("init", "--initial-branch=main")
            git("config", "user.name", "Deploy test")
            git("config", "user.email", "deploy-test@example.com")
            git("commit", "--allow-empty", "-m", "older ref")
            older = git("rev-parse", "HEAD")
            git("commit", "--allow-empty", "-m", "latest main")
            main = git("rev-parse", "HEAD")
            git("remote", "add", "origin", ".")
            git("checkout", "--detach", older)
            git("update-ref", "refs/remotes/origin/rollback", older)
            for ref, scope, expected in [("", "--outdated", main), (older, "--outdated", older),
                                         ("rollback", "--outdated", older), (older, "data-machine", main)]:
                with self.subTest(ref=ref, scope=scope):
                    output = root / "output"
                    output.write_text("")
                    subprocess.run(["bash", "-c", STEPS["Resolve monorepo SHA"]["run"]], cwd=root, check=True, capture_output=True, env={
                        **os.environ, "GITHUB_OUTPUT": str(output), "REF": ref, "SCOPE": scope,
                    })
                    self.assertEqual(output.read_text().strip(), f"sha={expected}")
                    self.assertEqual(git("rev-parse", "HEAD"), older)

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

    def test_combined_plan(self):
        for release, mono_status, scope, bypass, expected in [
            (True, "planned", "--outdated", False, (1, 1)),
            (True, "current", "--outdated", False, (1, 0)),
            (False, "planned", "--outdated", False, (0, 1)),
            (False, "current", "--outdated", False, (0, 0)),
            (True, "planned", "data-machine", False, (1, 0)),
            (True, None, "data-machine", True, (1, 0)),
            (False, None, "--outdated", False, None),  # Missing result fails closed.
        ]:
            with self.subTest(release=release, mono_status=mono_status, scope=scope, bypass=bypass), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                external = [{"id": "data-machine", "status": "planned", "deployed_ref": "data-machine-v1.2.3"}] if release else []
                monorepo = [
                    {"id": "extrachill-cache", "status": "current", "artifact_path": "/runner/cache/cache.zip", "content_key": "cache-key"},
                    {"id": "extrachill", "status": mono_status, "artifact_path": "/runner/cache/theme.zip", "content_key": "theme-key"},
                ] if mono_status else []
                for plan_dir, rows in [("external-plan", external), ("monorepo-plan", monorepo)]:
                    if plan_dir == "monorepo-plan" and not monorepo:
                        continue
                    (root / plan_dir).mkdir()
                    (root / plan_dir / "operations-1.json").write_text(json.dumps({"success": True, "data": {"results": rows}}))
                output = root / "output"
                result = subprocess.run(["bash", "-c", STEPS["Combine deploy plans"]["run"]], cwd=ROOT, capture_output=True, env={
                    **os.environ, "HOMEBOY_OUTPUT_DIR": directory, "GITHUB_OUTPUT": str(output),
                    "GITHUB_STEP_SUMMARY": str(root / "summary"), "SHA": "fixture", "DRY_RUN": "true",
                    "SCOPE": scope, "GATE_BYPASSED": str(bypass).lower(),
                })
                if expected is None:
                    self.assertNotEqual(result.returncode, 0)
                    self.assertFalse(output.exists())
                    continue
                self.assertEqual(result.returncode, 0, result.stderr)
                outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
                self.assertEqual((int(outputs["external_count"]), int(outputs["monorepo_count"])), expected)
                self.assertEqual(outputs["has_changes"], str(any(expected)).lower())
                self.assertEqual(json.loads(outputs["gate_settings_json"]), {
                    "extrachill_release_set": {"data-machine": {"ref": "data-machine-v1.2.3"}} if release else {},
                    "extrachill_monorepo_packages": {
                        row["id"]: {key: row[key] for key in ("artifact_path", "content_key")} for row in monorepo
                    },
                })

    def test_discord_names_both_scopes_and_ignores_a_healthy_noop(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            # Capture the webhook request without making a network call.
            curl = root / "curl"
            curl.write_text('#!/bin/sh\ncp "$RUNNER_TEMP/discord.json" "$RUNNER_TEMP/notification.json"\n')
            curl.chmod(0o755)
            env = {
                **os.environ, "PATH": f"{root}:{os.environ['PATH']}", "WEBHOOK": "fixture",
                "RUNNER_TEMP": directory, "HOMEBOY_OUTPUT_DIR": directory, "JOB_STATUS": "success",
                "RUN_URL": "https://example.com/run", "SCOPE": "--outdated", "SHA": "4b57dba06b24f4d6700e794ba620c2dbfedfdc34",
                "EXTERNAL_OUTCOME": "skipped", "MONOREPO_OUTCOME": "skipped", "VERIFY_OUTCOME": "skipped",
                "DRY_RUN": "true", "EXTERNAL_COUNT": "0", "MONOREPO_COUNT": "0",
                "GATE_BYPASSED": "false", "CODING_AGENTS_REPORT": "", "CODING_AGENTS_OUTCOME": "success",
            }
            script = STEPS["Report to Discord"]["run"]
            notification = root / "notification.json"
            subprocess.run(["bash", "-c", script], env=env, check=True, capture_output=True)
            self.assertFalse(notification.exists())
            subprocess.run(["bash", "-c", script], env={**env, "EXTERNAL_COUNT": "1", "MONOREPO_COUNT": "2"}, check=True, capture_output=True)
            message = json.loads(notification.read_text())["embeds"][0]
            self.assertIn("dry run", message["title"])
            self.assertEqual(message["description"],
                             "External (--outdated): 1 planned; monorepo (4b57dba06b24): 2 planned.\n\n"
                             "3 component(s) would deploy.")

    def test_discord_host_only_success_posts_exact_report(self):
        toolchain = "wp-coding-agents 3.28.14 → 3.28.15 (Roadie 0.101.3, Homeboy 0.542.1)"
        edge = "nginx config applied: extrachill-nginx-bots@83f9349292ab"
        for edge_report, toolchain_report, expected in (
            ("", toolchain, toolchain),
            (edge, "", edge),
            (edge, toolchain, f"{edge}\n{toolchain}"),
        ):
            with self.subTest(expected=expected), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                curl = root / "curl"
                curl.write_text('#!/bin/sh\ncp "$RUNNER_TEMP/discord.json" "$RUNNER_TEMP/notification.json"\n')
                curl.chmod(0o755)
                env = {
                    **os.environ, "PATH": f"{root}:{os.environ['PATH']}", "WEBHOOK": "fixture",
                    "RUNNER_TEMP": directory, "HOMEBOY_OUTPUT_DIR": directory, "JOB_STATUS": "success",
                    "RUN_URL": "https://example.com/run", "SCOPE": "--outdated", "SHA": "4b57dba06b24f4d6700e794ba620c2dbfedfdc34",
                    "EXTERNAL_OUTCOME": "skipped", "MONOREPO_OUTCOME": "skipped", "VERIFY_OUTCOME": "skipped",
                    "DRY_RUN": "false", "EXTERNAL_COUNT": "0", "MONOREPO_COUNT": "0", "GATE_BYPASSED": "false",
                    "EDGE_REPORT": edge_report, "CODING_AGENTS_REPORT": toolchain_report, "CODING_AGENTS_OUTCOME": "success",
                }
                script = STEPS["Report to Discord"]["run"]
                subprocess.run(["bash", "-c", script], cwd=ROOT, env=env, check=True, capture_output=True)
                message = json.loads((root / "notification.json").read_text())["embeds"][0]
                self.assertEqual(message["title"], "Host updated - extrachill.com")
                self.assertEqual(message["description"], expected)

    def deployment_log(self, *args, files=None):
        files = files or sorted(str(p) for p in DEPLOYMENT_LOG_FIXTURES.glob("*/operations-*.json"))
        result = subprocess.run(["bash", str(ROOT / "deploy/deployment-log.sh"), *args, *files], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout.rstrip("\n")

    def test_deployment_log_lists_shipped_changes_in_deploy_order(self):
        versions = [
            "- data-machine-events 0.111.2 → 0.112.0",
            "- legacy-homeboy -> 2.0.0",
            "- extrachill-events -> 0.174.0",
            "- extrachill-cache 1.3.9 → 1.4.0",
        ]
        bullets = [
            "• reject tracker emails in venue contact parser (data-machine-events)",
            "• import Dice.fm lineups (data-machine-events)",
            "• classify TicketWeb Event Discovery plugin venues (extrachill-events)",
            "• reject tracker emails in venue contact parser (extrachill-events)",
        ]
        full = "\n".join(versions + ["", "**Deployment log**"] + bullets)
        self.assertEqual(self.deployment_log("--log", "4000"), full)
        # Without --log (failures, partial runs) only the version lines remain.
        self.assertEqual(self.deployment_log("4000"), "\n".join(versions))
        # An older Homeboy reports neither previous_version nor changes.
        legacy = DEPLOYMENT_LOG_FIXTURES / "external-deploy/operations-1.json"
        with tempfile.TemporaryDirectory() as directory:
            old = Path(directory) / "external-deploy"
            old.mkdir()
            rows = json.loads(legacy.read_text())
            for row in rows["data"]["results"]:
                row.pop("previous_version", None)
                row.pop("changes", None)
            (old / "operations-1.json").write_text(json.dumps(rows))
            self.assertEqual(self.deployment_log("--log", "4000", files=[str(old / "operations-1.json")]),
                             "- data-machine-events -> 0.112.0\n- legacy-homeboy -> 2.0.0")

    def test_deployment_log_is_capped_to_the_budget(self):
        full = self.deployment_log("--log", "4000")
        versions = self.deployment_log("4000")
        for budget in range(len(full) - 1, len(versions) - 1, -7):
            with self.subTest(budget=budget):
                text = self.deployment_log("--log", str(budget))
                self.assertLessEqual(len(text), budget)
                self.assertTrue(text.startswith(versions))
                if "**Deployment log**" in text:
                    shown = text.count("\n• ")
                    self.assertTrue(text.endswith(f"+{4 - shown} more (see run)"), text)
        # Version lines are never cut; a budget too small for the log drops it.
        self.assertEqual(self.deployment_log("--log", "0"), versions)

    def test_discord_posts_the_deployment_log_only_for_real_deploys(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            shutil.copytree(DEPLOYMENT_LOG_FIXTURES, root / "out")
            curl = root / "curl"
            curl.write_text('#!/bin/sh\ncp "$RUNNER_TEMP/discord.json" "$RUNNER_TEMP/notification.json"\n')
            curl.chmod(0o755)
            env = {
                **os.environ, "PATH": f"{root}:{os.environ['PATH']}", "WEBHOOK": "fixture",
                "RUNNER_TEMP": directory, "HOMEBOY_OUTPUT_DIR": str(root / "out"), "JOB_STATUS": "success",
                "RUN_URL": "https://example.com/run", "SCOPE": "--outdated", "SHA": "4b57dba06b24f4d6700e794ba620c2dbfedfdc34",
                "EXTERNAL_OUTCOME": "success", "MONOREPO_OUTCOME": "success", "VERIFY_OUTCOME": "success",
                "DRY_RUN": "false", "EXTERNAL_COUNT": "2", "MONOREPO_COUNT": "2",
                "GATE_OUTCOME": "success", "GATE_SITE_ERRORS": "", "GATE_BYPASSED": "false",
                "CODING_AGENTS_REPORT": "", "CODING_AGENTS_OUTCOME": "success",
            }
            script = STEPS["Report to Discord"]["run"]
            notification = root / "notification.json"

            def post(**overrides):
                subprocess.run(["bash", "-c", script], cwd=ROOT, env={**env, **overrides}, check=True, capture_output=True)
                return json.loads(notification.read_text())["embeds"][0]

            message = post()
            self.assertEqual(message["title"], "Deployed to extrachill.com")
            self.assertEqual(message["url"], env["RUN_URL"])
            self.assertEqual(message["description"], self.deployment_log("--log", "4000"))

            header = "External (--outdated): 2 planned; monorepo (4b57dba06b24): 2 planned.\n\n"
            empty = root / "empty"
            empty.mkdir()
            no_deploy = {"HOMEBOY_OUTPUT_DIR": str(empty), "EXTERNAL_OUTCOME": "skipped", "MONOREPO_OUTCOME": "skipped"}
            for title, overrides in [
                ("Deploy failed - extrachill.com", {"MONOREPO_OUTCOME": "failure"}),
                ("Deploy OK, workflow failed - extrachill.com", {}),
                ("Deploy did not run: setup failed - extrachill.com", no_deploy),
                ("Network gate failed - extrachill.com (deploy blocked)", {**no_deploy, "GATE_OUTCOME": "failure"}),
            ]:
                with self.subTest(title=title):
                    failed = post(JOB_STATUS="failure", **overrides)
                    self.assertEqual(failed["title"], title)
                    self.assertTrue(failed["description"].startswith(header), failed["description"])
                    self.assertNotIn("Deployment log", failed["description"])
                    if "HOMEBOY_OUTPUT_DIR" not in overrides:
                        self.assertIn("\n- extrachill-cache 1.3.9 → 1.4.0", failed["description"])

            skip_only = empty / "external-plan"
            skip_only.mkdir()
            skip_output = skip_only / "operations-skipped.json"
            skip_output.write_text(json.dumps({"success": True, "data": {"results": [
                {"status": "skipped", "id": "misconfigured", "warnings": ["missing deploy config"]},
            ]}}))
            skipped = post(**no_deploy)
            self.assertEqual(skipped["title"], "Nothing deployed - 1 component(s) misconfigured")
            self.assertTrue(skipped["description"].startswith(header))
            skip_line = "- [external] misconfigured: missing deploy config"
            self.assertIn(skip_line, skipped["description"])

            mixed_output = Path(shutil.copy(skip_output, root / "out/external-plan"))
            mixed = post()
            self.assertTrue(mixed["description"].startswith(header + "4 component(s) updated."))
            self.assertIn(skip_line, mixed["description"])
            mixed_output.unlink()

            # A huge log still fits Discord's 4096-character description.
            big = root / "out/monorepo-deploy/operations-1.json"
            rows = json.loads(big.read_text())
            rows["data"]["results"][0]["changes"] = [
                {"version": "0.174.0", "type": "Added", "text": f"change number {i} " + "x" * 80} for i in range(200)
            ]
            big.write_text(json.dumps(rows))
            capped = post()
            self.assertLessEqual(len(capped["description"]), 4096)
            self.assertRegex(capped["description"], r"\n\+\d+ more \(see run\)$")

    def test_poll_guard_rejects_structural_and_all_unavailable_results(self):
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / "operations-fixture.json"
            for rows, expected in [
                ([], 0),
                ([{"id": "fixture", "status": "current"}], 0),
                ([{"id": "fixture", "status": "unavailable"}], 1),
                ([{"id": "fixture", "status": "planned"},
                  {"id": "other", "status": "skipped", "warnings": ["missing extension wordpress"]}], 1),
            ]:
                with self.subTest(rows=rows):
                    output.write_text(json.dumps({"data": {"results": rows}}))
                    result = subprocess.run(["bash", str(ROOT / "deploy/reject-empty-poll.sh"), str(output)], capture_output=True)
                    self.assertEqual(result.returncode, expected, result.stderr)


if __name__ == "__main__":
    unittest.main()

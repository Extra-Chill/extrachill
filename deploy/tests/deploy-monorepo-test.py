#!/usr/bin/env python3
"""Targeted tests: python3 deploy/tests/deploy-monorepo-test.py (requires PyYAML)."""
from datetime import datetime, timedelta, timezone
import json
from pathlib import Path
import os
import re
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
# Release's component rule; HOMEBOY_ACTION_DIR tests the real homeboy-action.
RELEASE_RULES = Path(os.environ.get("HOMEBOY_ACTION_DIR") or ROOT / "deploy/tests/fixtures/release-train")


def components(path):
    return json.loads((ROOT / path).read_text())["components"]


def expression(text, **values):
    """Evaluate the small part of GitHub's expression syntax these workflows use."""
    def value(match):
        python = re.sub(r"\b(?:github|inputs|needs)(?:\.[\w-]+)+", lambda m: f"get({m[0]!r})", match[1])
        python = re.sub(r"!(?!=)", " not ", python.replace("&&", " and ").replace("||", " or "))
        return str(eval(python.strip(), {  # noqa: S307 - checked-in workflow text
            "get": lambda key: values.get(key, ""), "format": str.format, "cancelled": lambda: False,
            "startsWith": lambda text, prefix: text.lower().startswith(prefix.lower())}))
    return re.sub(r"\$\{\{(.*?)\}\}", value, text)


def done(number, head, conclusion="success"):
    return {"run_number": number, "status": "completed", "conclusion": conclusion, "head_sha": head}


def active(number, head, status="queued"):
    return {"run_number": number, "status": status, "conclusion": None, "head_sha": head}


class TrainRepo:
    """A scratch monorepo with a fake gh, to run deploy/release-train.py in."""

    def __init__(self, test, directory):
        self.test = test
        self.directory = Path(directory)
        self.root = self.directory / "repo"
        self.root.mkdir()
        self.git("init", "--initial-branch=main")
        self.git("config", "user.name", "Deploy test")
        self.git("config", "user.email", "deploy-test@example.com")
        # Answers `gh api repos/<repo>/releases/tags/<tag>` with an asset count,
        # or 404 for the tags in UNFINISHED, and logs each tag it was asked for.
        gh = self.directory / "bin/gh"
        gh.parent.mkdir()
        gh.write_text('''#!/usr/bin/env bash
tag="${2#repos/Extra-Chill/extrachill/releases/tags/}"
echo "${tag}" >> "${GH_LOG}"
if [[ " ${UNFINISHED} " = *" ${tag} "* ]]; then echo "gh: Not Found (HTTP 404)" >&2; exit 1; fi
echo 1
''')
        gh.chmod(0o755)

    def git(self, *args):
        return subprocess.check_output(["git", *args], cwd=self.root, text=True, stderr=subprocess.PIPE).strip()

    def touch(self, component, text):
        path = self.root / "plugins" / component / "code.php"
        path.parent.mkdir(parents=True, exist_ok=True)
        (path.parent / "homeboy.json").write_text(json.dumps({"id": component}))
        path.write_text(text)

    def commit(self, subject, *components, tags=()):
        """Commit a change to each component, tag it, and return the commit."""
        for component in components:
            self.touch(component, subject)
        self.git("add", "-A")
        self.git("commit", "-m", subject)
        for tag in tags:
            self.git("tag", tag)
        return self.git("rev-parse", "HEAD")

    def run(self, runs, sha=None, unfinished=()):
        output = self.directory / "output"
        output.write_text("")
        self.gh_log = self.directory / "gh.log"
        self.gh_log.write_text("")
        runs_file = self.directory / "runs.json"
        env = {**os.environ, "GITHUB_OUTPUT": str(output), "SHA": sha or self.git("rev-parse", "HEAD"),
               "HOMEBOY_ACTION_DIR": str(RELEASE_RULES), "RELEASE_RUNS_FILE": str(runs_file),
               "GITHUB_STEP_SUMMARY": str(self.directory / "summary"),
               "GITHUB_REPOSITORY": "Extra-Chill/extrachill", "UNFINISHED": " ".join(unfinished),
               "GH_LOG": str(self.gh_log), "PATH": f"{self.directory / 'bin'}:{os.environ['PATH']}"}
        if runs is None:
            env["RELEASE_RUNS_FILE"] = str(self.directory / "missing.json")
        else:
            runs_file.write_text(json.dumps(runs))
        result = subprocess.run(["python3", str(ROOT / "deploy/release-train.py")], cwd=self.root,
                                capture_output=True, text=True, env=env)
        self.test.assertEqual(result.returncode, 0, result.stderr)
        self.test.assertEqual(self.git("worktree", "list").count("\n"), 0, "the scratch worktree is removed")
        return dict(line.split("=", 1) for line in output.read_text().splitlines()), result.stdout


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

    def test_every_component_ignores_its_release_notes(self):
        # #3207: Homeboy leaves these after publishing; untracked, they stop the next component's release.
        listed = subprocess.run(["git", "ls-files", "-z", "--", "homeboy.json", "**/homeboy.json"],
                                cwd=ROOT, check=True, capture_output=True, text=True).stdout
        manifests = [Path(path) for path in listed.split("\0") if path]
        self.assertTrue(manifests)
        for manifest in manifests:
            component = json.loads((ROOT / manifest).read_text())["id"]
            notes = manifest.parent / "build" / f"{component}-v1.0.0-release-notes.md"
            with self.subTest(component=component):
                # A developer's global excludes must not hide a missing rule.
                result = subprocess.run(["git", "-c", "core.excludesFile=/dev/null", "check-ignore", "-q", str(notes)],
                                        cwd=ROOT, capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, f"{notes} is not ignored {result.stderr}")

    def test_network_is_a_dependency_of_every_other_attachment(self):
        # Switch Network first so consumers don't call APIs the old version lacks.
        network = "extrachill-network"
        for attachment in components("deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json"):
            component = attachment["id"]
            with self.subTest(component=component):
                if component == network:
                    self.assertNotIn("depends_on", attachment, f"{component} must not declare depends_on")
                else:
                    dependencies = attachment.get("depends_on")
                    self.assertIsInstance(dependencies, list, f"{component} must declare a depends_on array")
                    self.assertIn(network, dependencies, f"{component} must depend on {network}")

    def test_booking_deploys_before_events(self):
        # Homeboy deploys project attachments one at a time, in order. Booking
        # must arrive before Events relinquishes the code it took over.
        ids = [a["id"] for a in components("deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json")]
        self.assertLess(ids.index("extrachill-booking"), ids.index("extrachill-events"))

    def test_toolchain_deploys_after_plugins(self):
        attachments = components("deploy/homeboy/projects/extrachill-site/extrachill-site.json")
        self.assertEqual(attachments[-1]["id"], "wp-coding-agents")
        self.assertEqual(attachments[-1]["remote_path"], "/opt/wp-coding-agents")
        self.assertLess(list(STEPS).index("Deploy monorepo"), list(STEPS).index("Deploy external releases"))
        self.assertEqual(STEPS["Deploy external releases"]["with"]["commands"], "${{ steps.plan.outputs.command }}")
        self.assertNotIn("Upgrade wp-coding-agents and pinned Roadie", STEPS)

    def test_workflow_contract(self):
        triggers = DEFINITION[True] if True in DEFINITION else DEFINITION["on"]
        self.assertEqual(set(triggers), {"workflow_run", "schedule", "workflow_dispatch", "repository_dispatch"})
        self.assertEqual(triggers["workflow_run"], {"workflows": ["Release"], "types": ["completed"], "branches": ["main"]})
        self.assertEqual(len(triggers["schedule"]), 1)
        self.assertNotIn("sha", triggers["workflow_dispatch"]["inputs"])
        self.assertEqual(triggers["workflow_dispatch"]["inputs"]["unreleased_ref"]["default"], "")
        # #2465, #3148: a cancelled or skipped Release run never starts a deploy.
        self.assertEqual(DEFINITION["jobs"]["route"]["if"],
                         "github.event_name != 'workflow_run' || github.event.workflow_run.conclusion == 'success'"
                         " || github.event.workflow_run.conclusion == 'failure'")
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
        # The gate's packages and the deploy come from the same resolved source.
        self.assertEqual(STEPS["Resolve monorepo packages"]["with"]["commands"], "${{ steps.sha.outputs.resolve_command }}")
        self.assertEqual(STEPS["Deploy monorepo"]["with"]["commands"], "${{ steps.sha.outputs.deploy_command }}")
        self.assertEqual(STEPS["Log unreleased deploy override"]["if"], "steps.plan.outputs.monorepo_mode == 'unreleased'")
        for scope, name in [("monorepo", "Deploy monorepo"), ("external", "Deploy external releases")]:
            self.assertLess(list(STEPS).index("Network rig gate"), list(STEPS).index(name))
            # No status override: the default success() check blocks both deploys on a gate failure.
            self.assertEqual(STEPS[name]["if"], f"steps.selection.outputs.{scope}_count != '0'")
        self.assertNotIn("continue-on-error", STEPS["Network rig gate"])
        self.assertEqual(DEFINITION["env"]["HOMEBOY_REQUIRE_FRONTEND"], "1")

    def test_plan_modes(self):
        plan = STEPS["Plan"]["run"]
        for event, automation, dry_run, component, ref, mode in [
            ("schedule", "enabled", "false", "", "", "release"),
            ("workflow_run", "enabled", "false", "", "", "release"),
            ("repository_dispatch", "paused", "true", "", "", "release"),
            ("workflow_run", "paused", "true", "", "", "release"),
            ("workflow_dispatch", "paused", "false", "data-machine", "", "release"),
            ("workflow_dispatch", "enabled", "true", "", "", "release"),
            # Only a manual, all-scope dispatch may deploy unreleased code.
            ("workflow_dispatch", "enabled", "false", "", "abc1234", "unreleased"),
            ("workflow_dispatch", "enabled", "true", "", "abc1234", "unreleased"),
            ("workflow_dispatch", "enabled", "false", "data-machine", "abc1234", "release"),
            ("schedule", "enabled", "false", "", "abc1234", "release"),
        ]:
            with self.subTest(event=event, automation=automation, dry_run=dry_run, ref=ref), tempfile.TemporaryDirectory() as directory:
                output = Path(directory) / "output"
                subprocess.run(["bash", "-c", plan], cwd=ROOT, check=True, capture_output=True, env={
                    **os.environ, "GITHUB_OUTPUT": str(output), "EVENT": event, "AUTOMATION": automation,
                    "M_DRY_RUN": dry_run, "M_COMPONENT": component, "M_VERSION": "1.2.3",
                    "D_COMPONENT": "data-machine", "D_VERSION": "1.2.3", "M_SKIP_GATE": "false",
                    "M_UNRELEASED_REF": ref,
                })
                outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
                external = f"{component} --version 1.2.3" if component else "--outdated"
                command = f"deploy extrachill-site {external}"
                self.assertEqual(outputs["resolve_command"], command + " --dry-run")
                self.assertEqual(outputs["command"], command + (" --dry-run" if dry_run == "true" else ""))
                self.assertEqual(outputs["dry_run"], dry_run)
                self.assertEqual(outputs["monorepo_mode"], mode)
                # #2714: only unattended release-mode polls check the train.
                self.assertEqual(outputs["train_check"], str(event != "workflow_dispatch").lower())
                self.assertEqual(outputs["unreleased_ref"], ref if mode == "unreleased" else "")
                live = "--verify --confirm-dangerous" if mode == "unreleased" else "--verify"
                self.assertEqual(outputs["monorepo_flags"], "--dry-run" if dry_run == "true" else live)
                verify_scope = f" {component}" if component else ""
                self.assertEqual(outputs["verify_command"], f"deploy extrachill-site{verify_scope} --check")

    def test_plan_rejects_a_malformed_unreleased_ref(self):
        for ref in ("-rf", "a b", "$(id)"):
            with self.subTest(ref=ref), tempfile.TemporaryDirectory() as directory:
                result = subprocess.run(["bash", "-c", STEPS["Plan"]["run"]], cwd=ROOT, capture_output=True, env={
                    **os.environ, "GITHUB_OUTPUT": str(Path(directory) / "output"), "EVENT": "workflow_dispatch",
                    "AUTOMATION": "enabled", "M_DRY_RUN": "true", "M_COMPONENT": "", "M_VERSION": "",
                    "M_SKIP_GATE": "false", "M_UNRELEASED_REF": ref,
                })
                self.assertNotEqual(result.returncode, 0)

    def test_source_is_latest_releases_unless_overridden(self):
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
            for mode, ref, flags, expected in [
                ("release", "", "--verify", main),
                ("release", "", "--dry-run", main),
                ("unreleased", older, "--verify --confirm-dangerous", older),
                ("unreleased", "rollback", "--dry-run", older),
                ("unreleased", "main", "--verify --confirm-dangerous", main),
            ]:
                with self.subTest(mode=mode, ref=ref):
                    output = root / "output"
                    output.write_text("")
                    subprocess.run(["bash", "-c", STEPS["Resolve monorepo source"]["run"]], cwd=root, check=True, capture_output=True, env={
                        **os.environ, "GITHUB_OUTPUT": str(output), "MODE": mode, "REF": ref, "MONOREPO_FLAGS": flags,
                    })
                    outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
                    self.assertEqual(outputs["sha"], expected)
                    if mode == "release":
                        # No --ref: Homeboy ships each component's latest release.
                        self.assertEqual(outputs["label"], "latest releases")
                        self.assertEqual(outputs["resolve_command"], "deploy extrachill-monorepo --outdated --dry-run")
                        self.assertEqual(outputs["deploy_command"], f"deploy extrachill-monorepo --outdated {flags}")
                    else:
                        self.assertEqual(outputs["label"], f"unreleased {expected[:12]}")
                        self.assertEqual(outputs["resolve_command"], f"deploy extrachill-monorepo --ref {expected} --outdated --dry-run")
                        self.assertEqual(outputs["deploy_command"], f"deploy extrachill-monorepo --ref {expected} --outdated {flags}")
                    self.assertEqual(git("rev-parse", "HEAD"), older)

    def test_release_waits_after_a_merge_and_releases_mains_tip(self):
        release = yaml.safe_load((ROOT / ".github/workflows/release.yml").read_text())
        triggers = release[True] if True in release else release["on"]
        self.assertEqual(set(triggers), {"push", "workflow_dispatch"})
        self.assertEqual(triggers["push"], {"branches": ["main"]})
        self.assertEqual(set(triggers["workflow_dispatch"]["inputs"]), {"dry-run", "component", "bump"})
        window, job = release["jobs"]["window"], release["jobs"]["release"]
        self.assertEqual(window["environment"], "release-window")
        self.assertEqual(job["needs"], "window")
        # One release at a time, and a newer pending one never cancels an older one.
        self.assertEqual(job["concurrency"], {"group": "release", "cancel-in-progress": False, "queue": "max"})
        self.assertIs(release["concurrency"]["cancel-in-progress"], False)
        # Without prepared-ref a run is skipped as stale once main has moved.
        self.assertEqual(job["with"]["prepared-ref"],
                         "${{ github.ref == 'refs/heads/main' && 'main' || '' }}")
        # A requested component that wasn't released fails the run.
        confirm = release["jobs"]["confirm-component"]
        self.assertEqual(confirm["needs"], "release")
        for component, dry_run, released, fails in (
            ("plugins/users", False, "true", False), ("plugins/users", False, "false", True),
            ("plugins/users", False, "", True), ("plugins/users", True, "false", False), ("", False, "", False),
        ):
            self.assertEqual(expression(confirm["if"], **{
                "inputs.component": component, "inputs.dry-run": dry_run,
                "needs.release.outputs.released": released}) == "True", fails, (component, dry_run, released))

        def plan(event, run_id, message="", **inputs):
            context = {"github.event_name": event, "github.run_id": run_id, "github.event.head_commit.message": message,
                       **{f"inputs.{name}": value for name, value in inputs.items()}}
            waits = expression(window["if"], **context) == "True"
            releases = expression(job["if"], **context, **{"needs.window.result": "success" if waits else "skipped"})
            return (expression(release["run-name"], **context), expression(release["concurrency"]["group"], **context),
                    waits, releases == "True")

        # Merges share a group, so one waits and the newest stays pending.
        for run_id, message in ((1, "fix(shop): payout (#1)"), (2, "fix: release(x) wording"), (3, "released: x")):
            self.assertEqual(plan("push", run_id, message), ("Release all", "release-window", True, True), message)
        # Release commits do nothing and never replace a pending merge.
        for run_id, message in ((4, "release(extrachill-events): v1.0.0"), (5, "release: v1.0.0")):
            self.assertEqual(plan("push", run_id, message),
                             ("Release skipped (release commit)", f"release-run-{run_id}", False, False), message)
        # Manual runs skip the wait and are not queued behind a waiting run.
        self.assertEqual(plan("workflow_dispatch", 6), ("Release all", "release-run-6", False, True))
        self.assertEqual(plan("workflow_dispatch", 7, component="plugins/users"),
                         ("Release plugins/users", "release-run-7", False, True))
        self.assertEqual(plan("workflow_dispatch", 8, **{"dry-run": True})[0], "Release all (dry run)")
        # release-train.py tells full manual runs from partial ones by this title.
        self.assertIn("FULL_RUN_TITLE = 'Release all'", (ROOT / "deploy/release-train.py").read_text())

    def test_only_deploying_runs_join_the_production_queue(self):
        def plan(event, conclusion=""):
            """(concurrency group, whether the route job runs)"""
            values = {"github.event_name": event, "github.run_id": 9, "github.event.workflow_run.conclusion": conclusion}
            starts = expression("${{ " + DEFINITION["jobs"]["route"]["if"] + " }}", **values)
            return expression(DEFINITION["concurrency"]["group"], **values), starts

        # The queue keeps one pending run: a no-op must not replace a deploy.
        for conclusion in ("skipped", "cancelled", "timed_out"):
            self.assertEqual(plan("workflow_run", conclusion), ("deploy-skipped-9", "False"), conclusion)
        # A failed Release run may have published releases (#3148).
        for conclusion in ("success", "failure"):
            self.assertEqual(plan("workflow_run", conclusion), ("deploy-main", "True"), conclusion)
        for event in ("schedule", "workflow_dispatch", "repository_dispatch"):
            self.assertEqual(plan(event), ("deploy-main", "True"), event)

    def test_release_train_step_contract(self):
        checkout = STEPS["Check out Release's component rule"]
        train = STEPS["Check monorepo release train"]
        for step in (checkout, train):
            self.assertEqual(step["if"], "steps.plan.outputs.train_check == 'true'")
        self.assertEqual(checkout["with"]["repository"], "Extra-Chill/homeboy-action")
        self.assertEqual(checkout["with"]["sparse-checkout"], "scripts/release/run-monorepo-releases.py")
        self.assertEqual(checkout["with"]["ref"], "v2")
        # incomplete_release reads GitHub Releases.
        self.assertEqual(train["env"]["GH_TOKEN"], "${{ github.token }}")
        self.assertEqual(train["env"]["SHA"], "${{ steps.sha.outputs.sha }}")
        order = list(STEPS)
        # Tags and main are fetched first; the plan is combined after.
        self.assertLess(order.index("Resolve monorepo source"), order.index("Check monorepo release train"))
        self.assertLess(order.index("Check monorepo release train"), order.index("Combine deploy plans"))
        self.assertEqual(STEPS["Combine deploy plans"]["env"]["MONOREPO_DEFERRED"], "${{ steps.train.outputs.deferred }}")
        self.assertEqual(STEPS["Combine deploy plans"]["env"]["RELEASE_TRAIN"], "${{ steps.train.outputs.message }}")

    def test_release_train_defers_until_the_train_settles(self):
        # The 2026-12-19 incident (#2714): one merge changed a consumer (users)
        # and a provider (events); Release shipped users first.
        with tempfile.TemporaryDirectory() as directory:
            repo = TrainRepo(self, directory)
            git, touch, run = repo.git, repo.touch, repo.run
            for component in ("users", "events", "artist-platform", "docs-only"):
                touch(component, "v1")
            git("add", "-A")
            git("commit", "-m", "initial")
            for component in ("users", "events", "artist-platform", "docs-only"):
                git("tag", f"{component}-v1.0.0")
            # Held back by Release (major-requires-flag, docs only): unreleased
            # commits a successful Release run already evaluated.
            touch("artist-platform", "breaking")
            touch("docs-only", "docs")
            git("commit", "-am", "held back")
            evaluated = git("rev-parse", "HEAD")
            touch("users", "calls provider")
            touch("events", "provides")
            touch("artist-platform", "also touched")
            git("commit", "-am", "feat: site contract (#2711)")
            merge = git("rev-parse", "HEAD")
            touch("users", "release 1.1.0")
            git("commit", "-am", "release(users): v1.1.0")
            git("tag", "users-v1.1.0")
            users_release = git("rev-parse", "HEAD")

            # Users released; the Release run for its release commit is queued.
            # Events has an unevaluated commit: defer, naming only events.
            outputs, log = run([active(4, users_release), done(3, evaluated), done(2, merge, "cancelled")])
            self.assertEqual(outputs["deferred"], "true")
            self.assertEqual(outputs["in_flight"], "artist-platform,events")
            self.assertEqual(outputs["message"], "release train in flight: artist-platform, events; deferring monorepo deploy")
            self.assertIn("::notice::release train in flight", log)
            self.assertIn("## Release train", (Path(directory) / "summary").read_text())

            # A failed Release run did not evaluate everything either.
            outputs, _ = run([active(5, users_release), done(4, users_release, "failure"), done(3, evaluated)])
            self.assertEqual(outputs["deferred"], "true")

            # No Release run is active, but users released its part of the
            # merge: wait for the next Release run instead of splitting the set.
            outputs, log = run([done(4, merge, "cancelled"), done(3, evaluated)])
            self.assertEqual(outputs["deferred"], "true")
            self.assertEqual(outputs["in_flight"], "artist-platform,events")
            self.assertIn("release train incomplete", outputs["message"])
            self.assertNotIn("::warning::", log)

            # Neither did a skipped run for a release commit.
            outputs, _ = run([{**done(4, users_release, "skipped"), "event": "push"}, done(3, evaluated)])
            self.assertEqual(outputs["deferred"], "true")

            # The run triggered before the merge released main's tip: what it left
            # below its last release commit is held back, not half released. A
            # run that completed before that release evaluated none of it.
            for hours, deferred in ((1, "false"), (-1, "true")):
                completed = (datetime.now(timezone.utc) + timedelta(hours=hours)).strftime("%Y-%m-%dT%H:%M:%SZ")
                outputs, _ = run([{**done(3, evaluated), "updated_at": completed}])
                self.assertEqual(outputs["deferred"], deferred, completed)
            # A manual run started later but finished first; both count.
            outputs, _ = run([done(5, evaluated), done(4, users_release)])
            self.assertEqual(outputs["deferred"], "false")

            # A single-component or dry run evaluated nothing for the others.
            for title in ("Release plugins/users", "Release all (dry run)"):
                manual = {**done(4, merge), "event": "workflow_dispatch", "display_title": title}
                outputs, _ = run([manual, done(3, evaluated)])
                self.assertEqual(outputs["deferred"], "true", title)
            # A full manual run did, so what it left unreleased is held back.
            outputs, _ = run([{**manual, "display_title": "Release all"}, done(3, evaluated)])
            self.assertEqual(outputs["deferred"], "false")

            # Unknown Release state fails closed for the monorepo scope only.
            outputs, _ = run(None)
            self.assertEqual(outputs["deferred"], "true")
            self.assertIn("could not read Release runs", outputs["message"])

            # Events released; the run that evaluated the merge completed.
            # Held-back components never block, even with a run queued.
            touch("events", "release 1.1.0")
            git("commit", "-am", "release(events): v1.1.0")
            git("tag", "events-v1.1.0")
            outputs, log = run([active(6, git("rev-parse", "HEAD")), done(5, users_release)])
            self.assertEqual(outputs["deferred"], "false")
            self.assertEqual(outputs["in_flight"], "")
            self.assertIn("release train settled", outputs["message"])
            self.assertNotIn("::warning::", log)

            # Between releases (#2846): a merge waits whole for the next
            # Release run. Earlier releases ship, without a warning.
            released = git("rev-parse", "HEAD")
            touch("users", "next")
            touch("events", "next")
            git("commit", "-am", "feat: next change")
            outputs, log = run([done(6, released)])
            self.assertEqual(outputs["deferred"], "false")
            self.assertEqual(outputs["in_flight"], "")
            self.assertIn("unreleased commits on events, users wait for the next Release run", outputs["message"])
            self.assertNotIn("::", log)
            # Runs held by the timer or behind another run are not releasing (#2871).
            head = git("rev-parse", "HEAD")
            outputs, _ = run([active(8, head, "pending"), active(7, head, "waiting"), done(6, released)])
            self.assertEqual(outputs["deferred"], "false")
            # Once that Release run starts, the monorepo scope waits for it.
            for status in ("queued", "in_progress"):
                outputs, _ = run([active(8, head, "pending"), active(7, head, status), done(6, released)])
                self.assertEqual(outputs["deferred"], "true", status)

            # Evaluated at main's tip, not at the checkout's HEAD.
            git("checkout", "--quiet", "--detach", evaluated)
            outputs, _ = run([active(6, users_release), done(3, evaluated)], sha=users_release)
            self.assertEqual(outputs["in_flight"], "artist-platform,events")

    def test_failed_release_run_ships_unless_a_merge_is_half_published(self):
        # #3148: a failed run's releases ship, unless a component was tagged but
        # its GitHub Release, for a merge others already released, is missing.
        with tempfile.TemporaryDirectory() as directory:
            repo = TrainRepo(self, directory)
            everything = ("events", "seo", "studio", "users")
            evaluated = repo.commit("release: all v1.0.0", *everything, tags=[f"{c}-v1.0.0" for c in everything])
            repo.commit("feat: shared contract", "studio", "users")
            merge = repo.commit("fix: events only", "events")
            # One release commit touches every component it releases.
            released = repo.commit("release: events v1.0.1, studio v1.1.0 and 1 more", "events", "studio", "users",
                                   tags=("events-v1.0.1", "studio-v1.1.0", "users-v1.1.0"))
            runs = [done(2, merge, "failure"), done(1, evaluated)]

            def asked():
                return set(repo.gh_log.read_text().split())

            # Everything was published. Only components tagged since the last
            # successful full run are looked up.
            outputs, _ = repo.run(runs)
            self.assertEqual(outputs["deferred"], "false")
            self.assertIn("release train settled", outputs["message"])
            self.assertEqual(asked(), {"events-v1.0.1", "studio-v1.1.0", "users-v1.1.0"})
            repo.run([done(3, released), *runs])
            self.assertEqual(asked(), set())

            # Studio failed after its tag was pushed, but users released the merge.
            outputs, log = repo.run(runs, unfinished=["studio-v1.1.0"])
            self.assertEqual((outputs["deferred"], outputs["in_flight"]), ("true", "studio"))
            self.assertIn("release train incomplete: studio tagged without", outputs["message"])
            self.assertIn("::notice::", log)

            # Events shares only the release commit with the others.
            outputs, _ = repo.run(runs, unfinished=["events-v1.0.1"])
            self.assertEqual((outputs["deferred"], outputs["in_flight"]), ("false", ""))

            # Neither side of the merge is published, so it is not split.
            outputs, _ = repo.run(runs, unfinished=["studio-v1.1.0", "users-v1.1.0"])
            self.assertEqual(outputs["deferred"], "false")

            # The run failed because a commit landed on an unrelated component.
            repo.commit("fix: landed mid-run", "seo")
            outputs, _ = repo.run(runs)
            self.assertEqual(outputs["deferred"], "false")
            self.assertIn("unreleased commits on seo wait for the next Release run", outputs["message"])
            # That does not hide the unfinished release.
            outputs, _ = repo.run(runs, unfinished=["studio-v1.1.0"])
            self.assertEqual((outputs["deferred"], outputs["in_flight"]), ("true", "studio"))

            # Users' next release is unfinished too; its last finished one still
            # has the merge that studio is missing.
            repo.commit("fix: users only", "users")
            repo.commit("release(users): v1.1.1", "users", tags=["users-v1.1.1"])
            outputs, _ = repo.run(runs, unfinished=["studio-v1.1.0", "users-v1.1.1"])
            self.assertEqual((outputs["deferred"], outputs["in_flight"]), ("true", "studio"))

    def test_unknown_release_runs_defer_a_fully_tagged_monorepo(self):
        with tempfile.TemporaryDirectory() as directory:
            repo = TrainRepo(self, directory)
            repo.commit("release(users): v1.0.0", "users", tags=["users-v1.0.0"])
            outputs, _ = repo.run(None)
            self.assertEqual((outputs["deferred"], outputs["in_flight"]), ("true", ""))
            self.assertIn("release train unknown; deferring monorepo deploy", outputs["message"])

    def test_deferred_train_ships_no_monorepo_packages(self):
        released = "extrachill-users-v0.93.0 (eeee31e)"
        message = "release train in flight: extrachill-events; deferring monorepo deploy"
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            rows = {
                "external-plan": [{"id": "data-machine", "status": "planned", "deployed_ref": "data-machine-v1.2.3"}],
                "monorepo-plan": [{"id": "extrachill-users", "status": "planned", "deployed_ref": released,
                                   "artifact_path": "/runner/users.zip", "content_key": "users-key"}],
            }
            for plan_dir, plan_rows in rows.items():
                (root / plan_dir).mkdir()
                (root / plan_dir / "operations-1.json").write_text(json.dumps({"success": True, "data": {"results": plan_rows}}))
            for deferred, expected in [("true", "0"), ("false", "1"), ("", "1")]:
                with self.subTest(deferred=deferred):
                    output = root / "output"
                    output.write_text("")
                    summary = root / "summary"
                    summary.write_text("")
                    result = subprocess.run(["bash", "-c", STEPS["Combine deploy plans"]["run"]], cwd=ROOT, capture_output=True, env={
                        **os.environ, "HOMEBOY_OUTPUT_DIR": directory, "GITHUB_OUTPUT": str(output),
                        "GITHUB_STEP_SUMMARY": str(summary), "SHA": "fixture", "DRY_RUN": "false",
                        "SCOPE": "--outdated", "GATE_BYPASSED": "false", "MONOREPO_MODE": "release",
                        "MONOREPO_LABEL": "latest releases", "MONOREPO_DEFERRED": deferred,
                        "RELEASE_TRAIN": message if deferred == "true" else "",
                    })
                    self.assertEqual(result.returncode, 0, result.stderr)
                    outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
                    self.assertEqual(outputs["monorepo_count"], expected)
                    self.assertEqual(outputs["external_count"], "1")
                    self.assertEqual(outputs["gate_needed"], "true")
                    # The deferred packages remain rig inputs for the external release.
                    self.assertIn("extrachill-users", json.loads(outputs["gate_settings_json"])["extrachill_monorepo_packages"])
                    text = summary.read_text()
                    if deferred == "true":
                        self.assertIn(f"  - deferred: {message}", text)
                        self.assertNotIn(released, text)
                    else:
                        self.assertIn(f"  - extrachill-users: {released}", text)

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
        released = "extrachill-v2.4.0 (4b57dba) [stale tag: HEAD was 3 commit(s) ahead, not deployed]"
        sha = "4b57dba06b24f4d6700e794ba620c2dbfedfdc34"
        for release, mono_status, scope, bypass, mode, ref, expected in [
            (True, "planned", "--outdated", False, "release", released, (1, 1)),
            (True, "current", "--outdated", False, "release", None, (1, 0)),
            (False, "planned", "--outdated", False, "release", released, (0, 1)),
            (False, "current", "--outdated", False, "release", None, (0, 0)),
            (True, "planned", "data-machine", False, "release", released, (1, 0)),
            (True, None, "data-machine", True, "release", None, (1, 0)),
            (False, None, "--outdated", False, "release", None, None),  # Missing result fails closed.
            # #2465: release-only runs refuse to gate or ship unreleased code.
            (False, "planned", "--outdated", False, "release", sha, None),
            (False, "planned", "--outdated", False, "release", None, None),
            (False, "planned", "--outdated", False, "release", "extrachill-network-v1.0.0", None),
            (False, "planned", "data-machine", False, "release", sha, None),
            # Only the explicit override may plan a commit build.
            (False, "planned", "--outdated", False, "unreleased", sha, (0, 1)),
        ]:
            with self.subTest(release=release, mono_status=mono_status, scope=scope, bypass=bypass, mode=mode, ref=ref), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                external = [{"id": "data-machine", "status": "planned", "deployed_ref": "data-machine-v1.2.3"}] if release else []
                theme = {"id": "extrachill", "status": mono_status, "artifact_path": "/runner/cache/theme.zip", "content_key": "theme-key"}
                if ref:
                    theme["deployed_ref"] = ref
                monorepo = [
                    {"id": "extrachill-cache", "status": "current", "artifact_path": "/runner/cache/cache.zip", "content_key": "cache-key"},
                    theme,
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
                    "SCOPE": scope, "GATE_BYPASSED": str(bypass).lower(), "MONOREPO_MODE": mode,
                    "MONOREPO_LABEL": "latest releases" if mode == "release" else f"unreleased {sha[:12]}",
                })
                if expected is None:
                    self.assertNotEqual(result.returncode, 0)
                    self.assertFalse(output.exists())
                    continue
                self.assertEqual(result.returncode, 0, result.stderr)
                outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
                self.assertEqual((int(outputs["external_count"]), int(outputs["monorepo_count"])), expected)
                self.assertEqual(outputs["gate_needed"], str(any(expected)).lower())
                summary = (root / "summary").read_text()
                if mode == "release":
                    self.assertIn("- Monorepo (latest releases):", summary)
                    if expected[1]:
                        self.assertIn(f"  - extrachill: {released}", summary)
                else:
                    self.assertIn(f"- Monorepo (unreleased {sha[:12]}): 1 planned", summary)
                self.assertEqual(json.loads(outputs["gate_settings_json"]), {
                    "extrachill_release_set": {"data-machine": {"ref": "data-machine-v1.2.3"}} if release else {},
                    "extrachill_monorepo_packages": {
                        row["id"]: {key: row[key] for key in ("artifact_path", "content_key")} for row in monorepo
                    },
                })

    def test_host_applied_toolchain_ships_without_the_rig_gate(self):
        # The project applies wp-coding-agents through a host command; the rig
        # never installs it, so it neither triggers nor enters the gate.
        toolchain = {"id": "wp-coding-agents", "status": "planned", "deployed_ref": "v3.31.7"}
        plugin = {"id": "data-machine", "status": "planned", "deployed_ref": "data-machine-v1.2.3"}
        for rows, gate_needed, release_set in [
            ([toolchain], "false", {}),
            ([plugin, toolchain], "true", {"data-machine": {"ref": "data-machine-v1.2.3"}}),
        ]:
            with self.subTest(ids=[row["id"] for row in rows]), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                for plan_dir, plan_rows in [("external-plan", rows), ("monorepo-plan", [])]:
                    (root / plan_dir).mkdir()
                    (root / plan_dir / "operations-1.json").write_text(json.dumps({"success": True, "data": {"results": plan_rows}}))
                output = root / "output"
                result = subprocess.run(["bash", "-c", STEPS["Combine deploy plans"]["run"]], cwd=ROOT, capture_output=True, env={
                    **os.environ, "HOMEBOY_OUTPUT_DIR": directory, "GITHUB_OUTPUT": str(output),
                    "GITHUB_STEP_SUMMARY": str(root / "summary"), "SHA": "fixture", "DRY_RUN": "true",
                    "SCOPE": "--outdated", "GATE_BYPASSED": "false", "MONOREPO_MODE": "release",
                    "MONOREPO_LABEL": "latest releases",
                })
                self.assertEqual(result.returncode, 0, result.stderr)
                outputs = dict(line.split("=", 1) for line in output.read_text().splitlines())
                self.assertEqual(outputs["external_count"], str(len(rows)))
                self.assertEqual(outputs["gate_needed"], gate_needed)
                self.assertEqual(json.loads(outputs["gate_settings_json"])["extrachill_release_set"], release_set)
                self.assertIn("(1 host-applied, not gated)", (root / "summary").read_text())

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
                "GATE_BYPASSED": "false", "EDGE_REPORT": "",
            }
            script = STEPS["Report to Discord"]["run"]
            notification = root / "notification.json"
            subprocess.run(["bash", "-c", script], env=env, check=True, capture_output=True)
            self.assertFalse(notification.exists())
            subprocess.run(["bash", "-c", script], env={**env, "EXTERNAL_COUNT": "1", "MONOREPO_COUNT": "2"}, check=True, capture_output=True)
            message = json.loads(notification.read_text())["embeds"][0]
            self.assertIn("dry run", message["title"])
            self.assertEqual(message["description"],
                             "External (--outdated): 1 planned; monorepo (latest releases): 2 planned.\n\n"
                             "3 component(s) would deploy.")

    def test_discord_host_only_success_posts_exact_nginx_report(self):
        edge = "nginx config applied: extrachill-nginx-bots@83f9349292ab"
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            curl = root / "curl"
            curl.write_text('#!/bin/sh\ncp "$RUNNER_TEMP/discord.json" "$RUNNER_TEMP/notification.json"\n')
            curl.chmod(0o755)
            env = {
                **os.environ, "PATH": f"{root}:{os.environ['PATH']}", "WEBHOOK": "fixture",
                "RUNNER_TEMP": directory, "HOMEBOY_OUTPUT_DIR": directory, "JOB_STATUS": "success",
                "RUN_URL": "https://example.com/run", "SCOPE": "--outdated",
                "EXTERNAL_OUTCOME": "skipped", "MONOREPO_OUTCOME": "skipped", "VERIFY_OUTCOME": "skipped",
                "DRY_RUN": "false", "EXTERNAL_COUNT": "0", "MONOREPO_COUNT": "0", "GATE_BYPASSED": "false",
                "EDGE_REPORT": edge,
            }
            script = STEPS["Report to Discord"]["run"]
            subprocess.run(["bash", "-c", script], cwd=ROOT, env=env, check=True, capture_output=True)
            message = json.loads((root / "notification.json").read_text())["embeds"][0]
            self.assertEqual(message["title"], "Host updated - extrachill.com")
            self.assertEqual(message["description"], edge)

    def deployment_log(self, *args, files=None):
        files = files or sorted(str(p) for p in DEPLOYMENT_LOG_FIXTURES.glob("*/operations-*.json"))
        result = subprocess.run(["bash", str(ROOT / "deploy/deployment-log.sh"), *args, *files], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout.rstrip("\n")

    def test_deployment_log_lists_shipped_changes_in_deploy_order(self):
        versions = [
            "- data-machine-events 0.111.2 → 0.112.0",
            "- legacy-homeboy -> 2.0.0",
            "- wp-coding-agents 3.31.1 → 3.31.2",
            "- extrachill-events -> 0.174.0",
            "- extrachill-cache 1.3.9 → 1.4.0",
        ]
        bullets = [
            "• reject tracker emails in venue contact parser (data-machine-events, extrachill-events)",
            "• import Dice.fm lineups (data-machine-events)",
            "• Update homeboy to 0.548.0 (wp-coding-agents)\n\u2003◦ accept object-cache checkouts"
            "\n\u2003◦ name the missing destination",
            "• classify TicketWeb Event Discovery plugin venues (extrachill-events)",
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
                             "- data-machine-events -> 0.112.0\n- legacy-homeboy -> 2.0.0\n- wp-coding-agents -> 3.31.2")

    def test_deferred_toolchain_does_not_fail_the_poll_or_list_unshipped_changes(self):
        fixture = DEPLOYMENT_LOG_FIXTURES / "deferred/external-deploy/operations-1.json"
        result = subprocess.run(["bash", str(ROOT / "deploy/reject-empty-poll.sh"), str(fixture)], capture_output=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.deployment_log("--log", "4000", files=[str(fixture)]),
                         "- wp-coding-agents deferred: Host command deferred deployment (exit 75)")

    def test_deployment_log_is_capped_to_the_budget(self):
        full = self.deployment_log("--log", "4000")
        versions = self.deployment_log("4000")
        total_changes = full.count("\n• ")
        for budget in range(len(full) - 1, len(versions) - 1, -7):
            with self.subTest(budget=budget):
                text = self.deployment_log("--log", str(budget))
                self.assertLessEqual(len(text), budget)
                self.assertTrue(text.startswith(versions))
                if "**Deployment log**" in text:
                    shown = text.count("\n• ")
                    self.assertTrue(text.endswith(f"+{total_changes - shown} more (see run)"), text)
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
                "EDGE_REPORT": "",
            }
            script = STEPS["Report to Discord"]["run"]
            notification = root / "notification.json"

            def post(**overrides):
                notification.unlink(missing_ok=True)
                subprocess.run(["bash", "-c", script], cwd=ROOT, env={**env, **overrides}, check=True, capture_output=True)
                return json.loads(notification.read_text())["embeds"][0]

            message = post()
            self.assertEqual(message["title"], "Deployed to extrachill.com")
            self.assertEqual(message["url"], env["RUN_URL"])
            self.assertEqual(message["description"], self.deployment_log("--log", "4000"))

            deferred = post(HOMEBOY_OUTPUT_DIR=str(DEPLOYMENT_LOG_FIXTURES / "deferred"),
                            EXTERNAL_COUNT="1", MONOREPO_COUNT="0", MONOREPO_OUTCOME="skipped")
            self.assertEqual(deferred["title"], "Deploy deferred - extrachill.com")
            self.assertEqual(deferred["description"], "- wp-coding-agents deferred: Host command deferred deployment (exit 75)")

            header = "External (--outdated): 2 planned; monorepo (latest releases): 2 planned.\n\n"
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
            self.assertTrue(mixed["description"].startswith(header + "5 component(s) updated."))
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

            # #2465: the unreleased override is loud even on a clean success.
            warning = (":warning: Unreleased deploy from 4b57dba06b24 (unreleased_ref override). "
                       "Monorepo packages were built from that commit, not from their releases.")
            self.assertNotIn("Unreleased", capped["description"])
            unreleased = post(MONOREPO_MODE="unreleased")
            self.assertEqual(unreleased["title"], "Deployed to extrachill.com")
            self.assertLessEqual(len(unreleased["description"]), 4096)
            self.assertTrue(unreleased["description"].endswith(warning), unreleased["description"])
            failed = post(MONOREPO_MODE="unreleased", JOB_STATUS="failure", MONOREPO_OUTCOME="failure")
            self.assertIn("monorepo (unreleased 4b57dba06b24): 2 planned.", failed["description"])
            self.assertTrue(failed["description"].endswith(warning))

    def test_poll_guard_reports_homeboy_failure_before_component_results(self):
        fixture = ROOT / "deploy/tests/fixtures/homeboy-deploy-failure.json"
        envelope = json.loads(fixture.read_text())

        def assert_failure(path, message):
            result = subprocess.run(["bash", str(ROOT / "deploy/reject-empty-poll.sh"), str(path)],
                                    capture_output=True, text=True)
            self.assertEqual(result.returncode, 1, result.stderr)
            self.assertNotIn("jq: error", result.stderr)
            self.assertIn(f"::error::Homeboy deploy failed before producing per-component results: {message}",
                          result.stdout)

        assert_failure(fixture, envelope["summary"])
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / fixture.name
            for results in [None, {}, "not an array"]:
                with self.subTest(results=results):
                    output.write_text(json.dumps({**envelope, "data": {"results": results}, "summary": None}))
                    assert_failure(output, envelope["diagnostics"]["message"])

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

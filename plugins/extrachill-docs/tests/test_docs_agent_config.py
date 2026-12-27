"""Local checks for the canonical map and dispatch workflow."""

import importlib.util
from pathlib import Path
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[3]
MAP = ROOT / "plugins/extrachill-docs/runner-configs/platform-map.yml"
SPEC = importlib.util.spec_from_file_location(
    "config", ROOT / "plugins/extrachill-docs/scripts/docs-agent-config.py"
)
config = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(config)


class DocsAgentConfigTest(unittest.TestCase):
    def test_dispatch_matches_configured_components(self):
        workflow = yaml.safe_load((ROOT / ".github/workflows/docs-agent.yml").read_text())
        # PyYAML's YAML 1.1 parser treats the Actions 'on' key as True.
        inputs = workflow[True]["workflow_dispatch"]["inputs"]
        self.assertIs(inputs["dry_run"]["default"], True)
        platforms = yaml.safe_load(MAP.read_text())["plugins"]
        expected = {key.split("/")[1] for key, value in platforms.items() if "runner" in value}
        self.assertEqual(set(inputs["component"]["options"]), expected)
        for component in expected:
            settings = config.resolve(component, MAP)
            # Partner guides are the one section written for web developers.
            partner = component == "extrachill-api"
            self.assertEqual(settings["audience"], "technical" if partner else "user")
            # One PR per run, but each component may only write its own docs.
            docs = f"plugins/{component}/docs/{'partner' if partner else 'user'}"
            self.assertEqual(settings["writable_paths"], f"{docs}/**")
            self.assertTrue(settings["drift_checks"][0]["command"].endswith(f"check-user-docs-voice.php {docs}"))
            self.assertIn(f"plugins/{component}/", settings["prompt"])
            self.assertIn(f"Read source only under plugins/{component}/", settings["prompt"])
            for item in settings["source_delta"]:
                for ref in item["source_refs"]:
                    # Every watched plugin or theme is one the brief lets the agent read.
                    plugin_dir = "/".join(ref.split("/")[:2]) + "/"
                    self.assertIn(plugin_dir, settings["prompt"].split("Read source only under")[1].split("(plus")[0], ref)
                    # A moved file must not silently stop triggering runs.
                    self.assertTrue((ROOT / ref.removesuffix("/**")).exists(), ref)
                    # A whole plugin would trigger runs on unrelated changes.
                    self.assertGreater(len(ref.removesuffix("/**").split("/")), 2, ref)
            self.assertIn("writing-rules.md", settings["prompt"])
            self.assertIn("plugins/extrachill-docs/runner-configs/live-facts.md", settings["prompt"])
            self.assertIn("overrides source", settings["prompt"])
            self.assertIn("replace or tighten the text", settings["prompt"])
            self.assertIn("say who, checked against the permission code", settings["prompt"])
            self.assertEqual(len(settings["drift_checks"]), 1)
            self.assertIsInstance(settings["max_turns"], int)
            # Every configured component has bootstrapped docs and runs
            # nightly maintenance that keeps the existing articles.
            self.assertEqual(settings["run_kind"], "maintenance")
            self.assertEqual(settings["bootstrap_contract"], {})
            self.assertTrue(settings["source_delta"])
            for item in settings["source_delta"]:
                self.assertIs(item["requires_documentation_change"], False)
            self.assertIn("existing", settings["prompt"])
            self.assertIn("keep", settings["prompt"].lower())

    def test_every_published_section_has_a_runner(self):
        platforms = yaml.safe_load(MAP.read_text())["plugins"]
        self.assertEqual([key for key, value in platforms.items() if "runner" not in value], [])
        published = {path.parents[2].name for path in ROOT.glob("plugins/*/docs/user/*.md")}
        self.assertLessEqual(published, set(config.configured_components(MAP)))

    def test_live_facts_are_dated(self):
        facts = (MAP.parent / "live-facts.md").read_text()
        items = [line for line in facts.splitlines() if line.startswith("- ")]
        self.assertTrue(items)
        for item in items:
            self.assertRegex(item, r"^- \*\*\d{4}-\d{2}-\d{2}:\*\* \S")
        for topic in ("Google sign-in", "Two-step sign-in", "reply subscriptions", "Door tab", "Promoter workspaces"):
            self.assertIn(topic, facts)

    def test_writing_rules_batch_reads_and_edits_and_name_only_real_features(self):
        rules = (MAP.parent / "writing-rules.md").read_text()
        self.assertIn("Change text only when source or the live facts show it is wrong, missing or out of date.", rules)
        section = rules.split("## Change only what is wrong")[1].split("\n## ")[0]
        self.assertIn("Read related files together", section)
        self.assertIn("in the same turn, not one per turn", section)
        self.assertIn("make all your edits to that article together", rules)
        self.assertNotIn("Following an artist", rules)

    def test_writing_rules_state_what_happens_not_what_the_form_says(self):
        rules = (MAP.parent / "writing-rules.md").read_text()
        section = rules.split("## Say what happens\n")[1].split("\n## ")[0]
        self.assertIn("State what happens, not what the screen says about it.", section)
        self.assertIn('"Voting signs your email up for Extra Chill emails."', section)
        self.assertIn('Do not replace that with "The form says', section)

    def test_rejects_unscoped_source_refs(self):
        import tempfile

        platforms = yaml.safe_load(MAP.read_text())
        platforms["plugins"]["plugins/extrachill-shop"]["runner"]["source_delta"][0]["source_refs"] = ["inc/**"]
        with tempfile.NamedTemporaryFile("w", suffix=".yml") as handle:
            yaml.safe_dump(platforms, handle)
            handle.flush()
            with self.assertRaises(ValueError):
                config.resolve("extrachill-shop", handle.name)

    def test_live_runs_share_one_pr_on_a_frozen_base_then_retarget_it(self):
        jobs = yaml.safe_load((ROOT / ".github/workflows/docs-agent.yml").read_text())["jobs"]
        freeze = next(step for step in jobs["config"]["steps"] if step.get("id") == "batch")
        self.assertIn("!inputs.dry_run", freeze["if"])
        self.assertIn('sha="$GITHUB_SHA"', freeze["run"])

        component = jobs["docs-agent"]
        branch = "docs-agent/user-docs-${{ github.run_id }}-${{ github.run_attempt }}"
        self.assertEqual(component["with"]["docs_branch"], branch)
        self.assertEqual(freeze["env"]["BASE"], f"{branch}-base")
        self.assertTrue(component["with"]["base_ref"].startswith("${{ needs.config.outputs.batch_base ||"))
        # Auto-merge requires the homeboy-ci app as the PR author.
        self.assertIn("PUBLISH_APP_ID", component["secrets"])
        self.assertIn("PUBLISH_APP_PRIVATE_KEY", component["secrets"])

        publish = jobs["publish"]
        self.assertEqual(publish["needs"], ["config", "docs-agent"])
        # A failed component must not stop the others from publishing.
        self.assertIn("!cancelled()", publish["if"])
        self.assertIn("needs.config.outputs.batch_base != ''", publish["if"])

    def run_publish(self, pr):
        """Run the publish step's shell with a fake gh. Returns the calls it made."""
        import os
        import subprocess
        import tempfile

        jobs = yaml.safe_load((ROOT / ".github/workflows/docs-agent.yml").read_text())["jobs"]
        with tempfile.TemporaryDirectory() as directory:
            fake = Path(directory) / "gh"
            fake.write_text('#!/bin/sh\necho "$*" >> "$LOG"\ncase "$*" in *state=open\\&base=*) echo "$PR" ;; esac\n')
            fake.chmod(0o755)
            log = Path(directory) / "log"
            subprocess.run(["bash", "-e", "-c", jobs["publish"]["steps"][-1]["run"]], check=True, env={
                "PATH": f"{directory}:{os.environ['PATH']}", "LOG": str(log), "PR": pr,
                "REPO": "repos/o/r", "BASE": "frozen", "RUN_URL": "url",
            })
            return log.read_text().splitlines()

    def test_publish_retargets_before_reopening_and_deleting_the_base(self):
        find, retarget, close, reopen, delete = self.run_publish("9")
        self.assertIn("repos/o/r/pulls?state=open&base=frozen", find)
        self.assertIn("PATCH repos/o/r/pulls/9 --silent -f base=main -f title=docs: nightly user docs maintenance", retarget)
        self.assertTrue(close.endswith("pulls/9 --silent -f state=closed"))
        self.assertTrue(reopen.endswith("pulls/9 --silent -f state=open"))
        self.assertEqual(delete, "api -X DELETE repos/o/r/git/refs/heads/frozen")

    def test_publish_without_a_pr_only_deletes_the_base(self):
        self.assertEqual(self.run_publish("")[1:], ["api -X DELETE repos/o/r/git/refs/heads/frozen"])

    def test_prompts_ask_for_batched_edits(self):
        for name in config.configured_components(MAP):
            prompt = config.resolve(name, MAP)["prompt"]
            self.assertIn("in one workspace_edit call", prompt, name)
            self.assertNotIn("one topic at a time", prompt, name)

    def test_max_turns_defaults_and_bounds(self):
        import tempfile

        self.assertEqual(config.resolve("extrachill-newsletter", MAP)["max_turns"], 40)
        self.assertEqual(config.resolve("extrachill-shop", MAP)["max_turns"], 120)
        self.assertEqual(config.resolve("extrachill-news-wire", MAP)["max_turns"], 80)
        self.assertEqual(config.resolve("extrachill-content-blocks", MAP)["max_turns"], 80)
        self.assertEqual(config.resolve("extrachill-studio", MAP)["max_turns"], 80)
        self.assertEqual(config.resolve("extrachill-api", MAP)["max_turns"], 80)
        workflow = (ROOT / ".github/workflows/docs-agent.yml").read_text()
        self.assertIn("max_turns: ${{ matrix.config.max_turns }}", workflow)
        for bad in (0, 121, "80", True):
            platforms = yaml.safe_load(MAP.read_text())
            platforms["plugins"]["plugins/extrachill-shop"]["runner"]["max_turns"] = bad
            with tempfile.NamedTemporaryFile("w", suffix=".yml") as handle:
                yaml.safe_dump(platforms, handle)
                handle.flush()
                with self.assertRaises(ValueError):
                    config.resolve("extrachill-shop", handle.name)

    def test_pr_title_scope_and_pin(self):
        workflow = (ROOT / ".github/workflows/docs-agent.yml").read_text()
        # Each component's commit is titled docs(<component>): user docs <run_kind>.
        self.assertIn("docs_scope: ${{ matrix.component }}", workflow)
        pins = [line for line in workflow.splitlines() if "maintain-docs.yml@" in line]
        self.assertEqual(len(pins), 1)
        self.assertRegex(pins[0], r"maintain-docs\.yml@[0-9a-f]{40}$")
        self.assertTrue((ROOT / "plugins/extrachill-docs/docs/docs-agent-runner.md").is_file())

    def test_schedule_workflow_fans_out_with_bounded_matrix(self):
        workflow = yaml.safe_load((ROOT / ".github/workflows/docs-agent.yml").read_text())
        triggers = workflow[True]
        self.assertEqual(len(triggers["schedule"]), 1)
        self.assertTrue(triggers["schedule"][0]["cron"])
        config_job = workflow["jobs"]["config"]
        self.assertEqual(config_job["steps"][0]["with"]["fetch-depth"], 0)
        self.assertIn("has_components", config_job["outputs"])
        job = workflow["jobs"]["docs-agent"]
        self.assertEqual(job["if"], "needs.config.outputs.has_components == 'true'")
        self.assertIs(job["strategy"]["fail-fast"], False)
        self.assertEqual(job["strategy"]["max-parallel"], 1)
        self.assertEqual(job["strategy"]["matrix"], "${{ fromJSON(needs.config.outputs.matrix) }}")
        self.assertEqual(job["concurrency"]["group"], "docs-agent-${{ matrix.component }}")
        self.assertIs(job["concurrency"]["cancel-in-progress"], False)
        # Scheduled runs are live; manual dispatch keeps its dry_run input.
        self.assertEqual(job["with"]["dry_run"], "${{ github.event_name != 'schedule' && inputs.dry_run }}")

    def test_dispatch_matrix_has_single_component(self):
        matrix = config.build_matrix("workflow_dispatch", MAP, "extrachill-shop")
        self.assertEqual([item["component"] for item in matrix["include"]], ["extrachill-shop"])
        self.assertEqual(matrix["include"][0]["config"], config.resolve("extrachill-shop", MAP))
        with self.assertRaises(ValueError):
            config.build_matrix("workflow_dispatch", MAP)
        with self.assertRaises(ValueError):
            config.build_matrix("push", MAP, "extrachill-shop")

    def test_schedule_matrix_derives_from_runner_blocks(self):
        everything = [config.source_refs(name, MAP)[0].replace("**", "file.php") for name in config.configured_components(MAP)]
        matrix = config.build_matrix("schedule", MAP, changed_paths=everything)
        platforms = yaml.safe_load(MAP.read_text())["plugins"]
        expected = [key.split("/")[1] for key, value in platforms.items() if "runner" in value]
        self.assertEqual([item["component"] for item in matrix["include"]], expected)
        for item in matrix["include"]:
            self.assertEqual(item["config"]["run_kind"], "maintenance")

    def test_schedule_skips_unchanged_and_docs_only_components(self):
        changed = [
            "plugins/extrachill-shop/inc/checkout.php",
            "plugins/extrachill-events/docs/user/browsing-events.md",
            "plugins/extrachill-news-wire/extrachill-news-wire.php",
            "plugins/extrachill-api/inc/routes/shop/orders.php",
            "plugins/extrachill-docs/inc/core/sidebar.php",
            "plugins/extrachill-users-extra/inc/file.php",
            "themes/extrachill/style.css",
        ]
        matrix = config.build_matrix("schedule", MAP, changed_paths=changed)
        self.assertEqual([item["component"] for item in matrix["include"]], ["extrachill-shop"])

    def test_source_changed_filter(self):
        refs = ["plugins/extrachill-blog/inc/**", "themes/extrachill/inc/single/comments.php"]
        self.assertTrue(config.source_changed(["plugins/extrachill-blog/inc/single/a.php"], refs))
        self.assertTrue(config.source_changed(["themes/extrachill/inc/single/comments.php"], refs))
        self.assertFalse(config.source_changed(["themes/extrachill/inc/single/related-posts.php"], refs))
        self.assertFalse(config.source_changed(["plugins/extrachill-blog/docs/user/faqs.md"], refs))
        self.assertFalse(config.source_changed(["plugins/extrachill-blogger/inc/a.php"], refs))
        self.assertFalse(config.source_changed([], refs))

    def test_related_source_changes_trigger_the_documenting_components(self):
        for changed, expected in (
            ("plugins/extrachill-link-pages/src/editor/TabsPanel.js", ["extrachill-artist-platform"]),
            ("plugins/extrachill-booking/inc/inquiry.php", ["extrachill-events"]),
            # Shop help went stale when this screen changed (#2900).
            ("plugins/extrachill-events/templates/ticket-setup.php", ["extrachill-events", "extrachill-shop"]),
            ("plugins/extrachill-events/inc/core/calendar-stats.php", ["extrachill-events"]),
            ("plugins/extrachill-network/inc/core/oauth-helpers.php", ["extrachill-users"]),
            ("plugins/extrachill-community/src/blocks/user-settings/view.tsx",
             ["extrachill-docs", "extrachill-community", "extrachill-events", "extrachill-users"]),
            ("plugins/extrachill-api/inc/routes/partner/events.php", ["extrachill-api"]),
            # Holds the sign-up messages readers see.
            ("plugins/extrachill-api/inc/routes/newsletter/subscription.php", ["extrachill-newsletter"]),
            ("themes/extrachill/inc/core/templates/searchform.php", ["extrachill-search"]),
        ):
            matrix = config.build_matrix("schedule", MAP, changed_paths=[changed])
            self.assertEqual([item["component"] for item in matrix["include"]], expected, changed)

    def test_schedule_with_no_changes_yields_empty_matrix(self):
        import contextlib
        import io
        import sys
        from unittest import mock

        self.assertEqual(config.build_matrix("schedule", MAP, changed_paths=[]), {"include": []})
        docs_only = ["plugins/extrachill-shop/docs/user/checkout.md"]
        self.assertEqual(config.build_matrix("schedule", MAP, changed_paths=docs_only), {"include": []})
        output = io.StringIO()
        with mock.patch.object(config, "git_changed_paths", return_value=docs_only), \
                mock.patch.object(sys, "argv", ["docs-agent-config.py", "--event", "schedule", "--map", str(MAP)]), \
                contextlib.redirect_stdout(output):
            config.main()
        self.assertEqual(output.getvalue().splitlines(), ['matrix={"include":[]}', "has_components=false"])

    def test_change_window_is_one_day(self):
        self.assertEqual(config.CHANGE_WINDOW_HOURS, 24)

    def test_rejects_unknown_or_unconfigured_component(self):
        for component in ("unknown", "extrachill-mcp", "../extrachill-community"):
            with self.assertRaises(ValueError):
                config.resolve(component, MAP)


if __name__ == "__main__":
    unittest.main()

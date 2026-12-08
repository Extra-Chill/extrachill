"""Pure-function tests for the Docs Agent auto-merge gates."""

import importlib.util
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[3]
SPEC = importlib.util.spec_from_file_location(
    "automerge", ROOT / "plugins/extrachill-docs/scripts/docs-agent-automerge.py"
)
automerge = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(automerge)

GREEN = [
    {"name": "homeboy / Components", "status": "completed", "conclusion": "success"},
    {"name": "homeboy / PR Policy", "status": "completed", "conclusion": "skipped"},
    {"name": "Site infrastructure", "status": "completed", "conclusion": "success"},
    {"name": "User docs voice", "status": "completed", "conclusion": "success"},
]


def doc(component, name, additions, deletions):
    return {
        "filename": f"plugins/{component}/docs/user/{name}.md",
        "additions": additions,
        "deletions": deletions,
    }


# Modeled on #2279 (events maintenance: same author, branch, title and files),
# with line counts trimmed to a small edit. The real #2279 deleted 24 lines,
# which the deletion limit holds; see test_real_2279_counts_are_held.
PR_2279 = {
    "author": "homeboy-ci[bot]",
    "head_ref": "docs-agent/extrachill-events-user-docs-f622d3b2bafa",
    "title": "docs(extrachill-events): user docs maintenance",
}
FILES_2279 = [
    doc("extrachill-events", "hosting-a-guest-list", 5, 3),
    doc("extrachill-events", "importing-eventbrite-buyers-to-your-venue-list", 1, 1),
    doc("extrachill-events", "inviting-bands-to-the-guest-list", 1, 1),
    doc("extrachill-events", "managing-a-venue", 2, 1),
    doc("extrachill-events", "promoter-organizations", 1, 0),
    doc("extrachill-events", "venue-and-promoter-guest-lists", 1, 0),
    doc("extrachill-events", "working-the-door", 3, 2),
]

# Modeled on shop #1493: the Lifetime Membership and Event Boost sections and
# the $25 fee example were stripped (22 added, 43 deleted). Author and branch
# are the current Docs Agent shape so only the deletion gate holds it.
PR_1493 = {
    "author": "homeboy-ci[bot]",
    "head_ref": "docs-agent/extrachill-shop-user-docs",
    "title": "docs(extrachill-shop): user docs maintenance",
}
FILES_1493 = [
    doc("extrachill-shop", "buying-event-tickets", 2, 2),
    doc("extrachill-shop", "checking-out-and-paying", 4, 5),
    doc("extrachill-shop", "connecting-your-payout-account", 2, 2),
    doc("extrachill-shop", "fees-payouts-and-taxes", 7, 13),
    doc("extrachill-shop", "selling-event-tickets", 1, 1),
    doc("extrachill-shop", "shopping-the-extra-chill-shop", 4, 18),
    doc("extrachill-shop", "your-orders", 2, 2),
]


class ComponentTest(unittest.TestCase):
    def test_branch_with_and_without_sha_suffix(self):
        self.assertEqual(automerge.component_from("docs-agent/extrachill-shop-user-docs", ""), ("extrachill-shop", None))
        self.assertEqual(
            automerge.component_from("docs-agent/extrachill-events-user-docs-f622d3b2bafa", ""),
            ("extrachill-events", None),
        )

    def test_title_fallback(self):
        self.assertEqual(
            automerge.component_from("docs-agent/other", "docs(extrachill-blog): refresh"),
            ("extrachill-blog", None),
        )

    def test_branch_and_title_must_agree(self):
        component, error = automerge.component_from(
            "docs-agent/extrachill-shop-user-docs", "docs(extrachill-users): x"
        )
        self.assertIsNone(component)
        self.assertIn("extrachill-users", error)

    def test_no_component(self):
        component, error = automerge.component_from("docs-agent/whatever", "Run Docs Agent")
        self.assertIsNone(component)
        self.assertTrue(error)


class GateTest(unittest.TestCase):
    def test_author(self):
        self.assertEqual(automerge.gate_author("homeboy-ci[bot]", "docs-agent/x"), [])
        self.assertEqual(automerge.gate_author("app/homeboy-ci", "docs-agent/x"), [])
        self.assertEqual(len(automerge.gate_author("github-actions[bot]", "docs-agent/x")), 1)
        self.assertEqual(len(automerge.gate_author("chubes4", "feature/x")), 2)

    def test_paths_reject_other_components_and_source(self):
        files = FILES_2279 + [
            {"filename": "plugins/extrachill-events/inc/core.php", "additions": 1, "deletions": 0},
            doc("extrachill-shop", "x", 1, 0),
        ]
        reasons = automerge.gate_paths(files, "extrachill-events")
        self.assertEqual(len(reasons), 1)
        self.assertIn("2 changed file(s)", reasons[0])

    def test_paths_check_rename_source(self):
        files = [{
            "filename": "plugins/extrachill-events/docs/user/a.md",
            "previous_filename": "plugins/extrachill-events/docs/developer/a.md",
            "additions": 0, "deletions": 0,
        }]
        self.assertTrue(automerge.gate_paths(files, "extrachill-events"))

    def test_paths_reject_traversal_and_empty(self):
        files = [doc("extrachill-events", "../../inc/x", 1, 0)]
        self.assertTrue(automerge.gate_paths(files, "extrachill-events"))
        self.assertTrue(automerge.gate_paths([], "extrachill-events"))

    def test_deletions(self):
        self.assertEqual(automerge.gate_deletions(14, 8), [])
        self.assertEqual(automerge.gate_deletions(10, 10), [])
        self.assertEqual(len(automerge.gate_deletions(30, 11)), 1)
        self.assertEqual(len(automerge.gate_deletions(3, 5)), 1)
        self.assertEqual(len(automerge.gate_deletions(22, 43)), 2)
        self.assertEqual(automerge.MAX_DELETIONS, 10)

    def test_checks(self):
        self.assertEqual(automerge.gate_checks(GREEN), (automerge.PASS, []))
        state, _ = automerge.gate_checks(GREEN[:3])
        self.assertEqual(state, automerge.WAIT)
        running = GREEN[:3] + [{"name": "User docs voice", "status": "in_progress", "conclusion": None}]
        self.assertEqual(automerge.gate_checks(running)[0], automerge.WAIT)
        failed = GREEN[:3] + [{"name": "User docs voice", "status": "completed", "conclusion": "failure"}]
        self.assertEqual(automerge.gate_checks(failed)[0], automerge.HOLD)

    def test_checks_use_latest_rerun(self):
        runs = GREEN[:3] + [
            {"name": "User docs voice", "status": "completed", "conclusion": "failure", "id": 1,
             "started_at": "2026-12-05T10:00:00Z"},
            {"name": "User docs voice", "status": "completed", "conclusion": "success", "id": 2,
             "started_at": "2026-12-05T11:00:00Z"},
        ]
        self.assertEqual(automerge.gate_checks(runs)[0], automerge.PASS)


class EvaluateTest(unittest.TestCase):
    def test_2279_shape_passes(self):
        result = automerge.evaluate(PR_2279, FILES_2279, GREEN)
        self.assertEqual(result, {"state": automerge.PASS, "component": "extrachill-events", "reasons": []})

    def test_real_2279_counts_are_held(self):
        # Actual per-file counts of #2279: 30 added, 24 deleted.
        counts = [(15, 10), (2, 2), (2, 2), (3, 3), (1, 1), (1, 1), (6, 5)]
        files = [dict(item, additions=a, deletions=d) for item, (a, d) in zip(FILES_2279, counts)]
        self.assertEqual(automerge.totals(files), (30, 24))
        self.assertEqual(automerge.evaluate(PR_2279, files, GREEN)["state"], automerge.HOLD)

    def test_1493_held_for_large_deletion(self):
        result = automerge.evaluate(PR_1493, FILES_1493, GREEN)
        self.assertEqual(result["state"], automerge.HOLD)
        self.assertEqual(result["component"], "extrachill-shop")
        self.assertEqual(len(result["reasons"]), 2)
        self.assertTrue(all("delete" in reason for reason in result["reasons"]))
        body = automerge.hold_comment(result["reasons"])
        self.assertTrue(body.startswith(automerge.COMMENT_MARKER))
        self.assertIn("43", body)

    def test_content_failure_holds_even_while_checks_run(self):
        result = automerge.evaluate(PR_1493, FILES_1493, GREEN[:2])
        self.assertEqual(result["state"], automerge.HOLD)

    def test_pending_checks_wait(self):
        result = automerge.evaluate(PR_2279, FILES_2279, GREEN[:2])
        self.assertEqual(result["state"], automerge.WAIT)

    def test_human_pr_on_docs_branch_held(self):
        result = automerge.evaluate(dict(PR_2279, author="chubes4"), FILES_2279, GREEN)
        self.assertEqual(result["state"], automerge.HOLD)


class PlanTest(unittest.TestCase):
    def pr(self, number, created_at, component, state):
        return {"number": number, "created_at": created_at, "component": component, "state": state}

    def test_oldest_first_one_merge_per_component(self):
        actions = automerge.plan([
            self.pr(2413, "2026-12-08", "extrachill-shop", automerge.PASS),
            self.pr(2350, "2026-12-01", "extrachill-shop", automerge.PASS),
            self.pr(2351, "2026-12-01", "extrachill-users", automerge.PASS),
        ])
        self.assertEqual(actions, [(2350, "merge"), (2351, "merge"), (2413, "queued")])

    def test_waiting_older_blocks_newer(self):
        actions = automerge.plan([
            self.pr(2, "2026-12-02", "extrachill-blog", automerge.PASS),
            self.pr(1, "2026-12-01", "extrachill-blog", automerge.WAIT),
        ])
        self.assertEqual(actions, [(1, "wait"), (2, "queued")])

    def test_held_older_does_not_block_newer(self):
        actions = automerge.plan([
            self.pr(2, "2026-12-02", "extrachill-blog", automerge.PASS),
            self.pr(1, "2026-12-01", "extrachill-blog", automerge.HOLD),
        ])
        self.assertEqual(actions, [(1, "hold"), (2, "merge")])


if __name__ == "__main__":
    unittest.main()

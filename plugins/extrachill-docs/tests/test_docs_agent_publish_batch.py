"""Real-git tests for combining a Docs Agent batch into the shared nightly PR."""

import contextlib
import importlib.util
import io
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[3]
SPEC = importlib.util.spec_from_file_location(
    "publish_batch", ROOT / "plugins/extrachill-docs/scripts/docs-agent-publish-batch.py"
)
batch = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(batch)

SHOP = "plugins/extrachill-shop/docs/user/checkout.md"
BLOG = "plugins/extrachill-blog/docs/user/faqs.md"
USERS = "plugins/extrachill-users/docs/user/profile.md"
SHARED = "docs-agent/user-docs"
BATCH = "docs-agent/batch-1-1"
GIT_ENV = {"GIT_CONFIG_GLOBAL": os.devnull, "GIT_CONFIG_SYSTEM": os.devnull}
for role in ("AUTHOR", "COMMITTER"):
    GIT_ENV.update({f"GIT_{role}_NAME": "t", f"GIT_{role}_EMAIL": "t@example.com"})


class PublishBatchTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        environment = mock.patch.dict(os.environ, GIT_ENV)
        environment.start()
        self.addCleanup(environment.stop)
        self.origin, self.repo = f"{temp.name}/origin.git", f"{temp.name}/repo"
        subprocess.run(["git", "init", "-q", "--bare", "-b", "main", self.origin], check=True)
        subprocess.run(["git", "init", "-q", "-b", "main", self.repo], check=True)
        self.git("remote", "add", "origin", self.origin)
        self.base = self.commit("main", None, {SHOP: "shop\n", BLOG: "blog\n", USERS: "users\n", "code.php": "1\n"})
        self.push(f"{BATCH}-base", self.base)
        self.pr = None
        self.gh_calls = []

    def git(self, *args):
        return batch.git(*args, repo=self.repo).strip()

    def push(self, branch, sha):
        self.git("push", "-q", "-f", "origin", f"{sha}:refs/heads/{branch}")

    def commit(self, branch, parent, files):
        """Commit files (None deletes) on parent and push it as branch."""
        if parent:
            self.git("checkout", "-q", "--detach", parent)
        for name, content in files.items():
            path = Path(self.repo, name)
            path.parent.mkdir(parents=True, exist_ok=True)
            path.unlink() if content is None else path.write_text(content)
        self.git("add", "-A")
        self.git("commit", "-q", "-m", branch)
        sha = self.git("rev-parse", "HEAD")
        self.push(branch, sha)
        return sha

    def fake_gh(self, *args, stdin=None):
        self.gh_calls.append((args[:2], stdin))
        if args[:2] == ("pr", "list"):
            return '[{"number": 5, "isCrossRepository": true}' + (
                f', {{"number": {self.pr}, "isCrossRepository": false}}]' if self.pr else "]")
        return "https://github.com/o/r/pull/9\n"

    def publish(self):
        here = os.getcwd()
        os.chdir(self.repo)
        try:
            with mock.patch.object(batch, "gh", self.fake_gh), contextlib.redirect_stdout(io.StringIO()) as output, \
                    contextlib.redirect_stderr(io.StringIO()):
                batch.main(["--base-branch", f"{BATCH}-base", "--batch-branch", BATCH,
                            "--shared-branch", SHARED, "--run-url", "https://run"])
        finally:
            os.chdir(here)
        return output.getvalue()

    def branches(self):
        return batch.remote_branches(self.repo)

    def published(self):
        """{path: content} that the shared branch changes relative to main."""
        branches = self.branches()
        self.git("fetch", "-q", "origin", SHARED)
        self.assertEqual(self.git("rev-parse", f"{branches[SHARED]}^"), branches["main"], "one commit on current main")
        changed = self.git("diff", "--name-only", branches["main"], branches[SHARED]).splitlines()
        return {path: self.git("show", f"{branches[SHARED]}:{path}") for path in changed}

    def written(self):
        return [args for args, _ in self.gh_calls if args != ("pr", "list")]

    def test_all_components_land_in_one_new_pr_after_main_moves(self):
        first = self.commit(BATCH, self.base, {SHOP: "shop new\n"})
        self.commit(BATCH, first, {BLOG: "blog new\n"})
        self.commit("main", self.base, {"code.php": "2\n"})
        self.publish()
        self.assertEqual(self.published(), {SHOP: "shop new", BLOG: "blog new"})
        self.assertEqual(self.written(), [("pr", "create")])
        body = self.gh_calls[-1][1]
        self.assertIn("**extrachill-shop**", body)
        self.assertIn("**extrachill-blog**", body)
        self.assertEqual(set(self.branches()), {"main", SHARED}, "batch branches are cleaned up")

    def test_batch_split_by_a_branch_without_an_open_pr_is_reunited(self):
        self.commit(BATCH, self.base, {SHOP: "shop new\n"})
        self.commit(f"{BATCH}-0123456789ab", self.base, {BLOG: "blog new\n"})
        self.publish()
        self.assertEqual(self.published(), {SHOP: "shop new", BLOG: "blog new"})
        self.assertEqual(set(self.branches()), {"main", SHARED})

    def test_open_pr_keeps_earlier_components_and_newest_file_wins(self):
        self.commit(SHARED, self.base, {USERS: "users held\n", SHOP: "shop held\n"})
        self.pr = 7
        main = self.commit("main", self.base, {"code.php": "2\n"})
        self.push(f"{BATCH}-base", main)
        self.commit(BATCH, main, {SHOP: "shop new\n", BLOG: None})
        self.publish()
        branches = self.branches()
        self.git("fetch", "-q", "origin", SHARED)
        self.assertEqual(batch.entry(branches[SHARED], BLOG, self.repo), batch.ABSENT)
        self.assertEqual(self.git("show", f"{branches[SHARED]}:{USERS}"), "users held")
        self.assertEqual(self.git("show", f"{branches[SHARED]}:{SHOP}"), "shop new")
        self.assertEqual(self.written(), [("pr", "edit")])

    def test_leftover_shared_branch_without_an_open_pr_is_replaced(self):
        self.commit(SHARED, self.base, {USERS: "users rejected\n"})
        self.commit(BATCH, self.base, {SHOP: "shop new\n"})
        self.publish()
        self.assertEqual(self.published(), {SHOP: "shop new"})
        self.assertEqual(self.written(), [("pr", "create")])

    def test_file_changed_on_main_meanwhile_is_not_reverted(self):
        self.commit(BATCH, self.base, {SHOP: "shop new\n", BLOG: "blog new\n"})
        self.commit("main", self.base, {SHOP: "shop fixed by hand\n"})
        output = self.publish()
        self.assertEqual(self.published(), {BLOG: "blog new"})
        self.assertIn(f"::warning::{SHOP}", output)
        self.assertIn("### Left out", self.gh_calls[-1][1])

    def test_fully_superseded_pr_is_closed(self):
        self.commit(SHARED, self.base, {SHOP: "shop held\n"})
        self.pr = 7
        self.commit(BATCH, self.base, {SHOP: "shop new\n"})
        self.commit("main", self.base, {SHOP: "shop fixed by hand\n"})
        self.publish()
        self.assertEqual(set(self.branches()), {"main"})
        self.assertEqual(self.written(), [])

    def test_no_docs_changes_leaves_the_open_pr_alone(self):
        held = self.commit(SHARED, self.base, {SHOP: "shop held\n"})
        self.pr = 7
        self.publish()
        self.assertEqual(self.branches(), {"main": self.base, SHARED: held})
        self.assertEqual(self.gh_calls, [])

    def test_failure_keeps_the_batch_for_a_rerun(self):
        self.commit(BATCH, self.base, {SHOP: "shop new\n"})
        with mock.patch.object(self, "fake_gh", side_effect=subprocess.CalledProcessError(1, "gh")):
            with self.assertRaises(subprocess.CalledProcessError):
                self.publish()
        self.assertIn(BATCH, self.branches())
        self.publish()
        self.assertEqual(self.published(), {SHOP: "shop new"})


if __name__ == "__main__":
    unittest.main()

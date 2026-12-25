import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

import { changedShippedFiles, isShippedPath, neverReleases } from '../check-release-title.mjs';

const script = fileURLToPath(new URL('../check-release-title.mjs', import.meta.url));

/** Commit `before`, then `after`, in a temporary repository. A null file is deleted. */
function repository(t, before, after) {
	const root = mkdtempSync(path.join(tmpdir(), 'release-title-'));
	t.after(() => rmSync(root, { recursive: true, force: true }));
	const git = (...args) => execFileSync('git', ['-c', 'user.name=t', '-c', 'user.email=t@example.com', ...args], { cwd: root, stdio: 'pipe' });
	git('init', '-q');
	for (const files of [before, after]) {
		for (const [file, content] of Object.entries(files)) {
			const target = path.join(root, file);
			if (null === content) {
				rmSync(target);
				continue;
			}
			mkdirSync(path.dirname(target), { recursive: true });
			writeFileSync(target, content);
		}
		git('add', '-A');
		git('commit', '-q', '--allow-empty', '-m', 'change');
	}
	return root;
}

function check(root, title) {
	try {
		execFileSync(process.execPath, [script], { cwd: root, env: { ...process.env, PR_TITLE: title }, stdio: 'pipe' });
		return 0;
	} catch (error) {
		return error.status;
	}
}

test('titles are matched by conventional commit type', () => {
	for (const title of ['test(shop): a', 'docs: a', 'ci: a', 'chore(small): a', 'build: a', 'style: a']) {
		assert.equal(neverReleases(title), true, title);
	}
	for (const title of ['fix(shop): a', 'feat: a', 'refactor(x): a', 'perf: a', 'Add tests', 'chore!: a', 'testing: a']) {
		assert.equal(neverReleases(title), false, title);
	}
});

test('only code that ships with a component counts', () => {
	for (const file of ['plugins/a/a.php', 'plugins/a/inc/b.php', 'plugins/a/blocks/x/block.json', 'themes/a/style.css', 'packages/a/src/index.ts']) {
		assert.equal(isShippedPath(file), true, file);
	}
	for (const file of ['plugins/a/tests/b.php', 'plugins/a/docs/b.md', 'plugins/a/homeboy.json', 'plugins/a/phpstan-bootstrap.php', 'plugins/a/webpack.config.js', 'packages/a/src/index.test.ts', 'tools/a.mjs', 'deploy/a.php']) {
		assert.equal(isShippedPath(file), false, file);
	}
});

test('a shipped change needs a title that releases', (t) => {
	const root = repository(t, { 'plugins/a/inc/b.php': '<?php\necho 1;\n' }, { 'plugins/a/inc/b.php': '<?php\necho 2;\n', 'plugins/a/tests/b.php': '<?php\n' });
	assert.deepEqual(changedShippedFiles(root, 'HEAD^1'), ['plugins/a/inc/b.php']);
	assert.equal(check(root, 'test(a): cover b'), 1);
	assert.equal(check(root, 'fix(a): correct b'), 0);
	assert.equal(check(root, ''), 2);
});

test('added and deleted shipped files count', (t) => {
	const root = repository(t, { 'plugins/a/old.php': '<?php\n' }, { 'plugins/a/old.php': null, 'plugins/a/new.php': '<?php\n' });
	assert.deepEqual(changedShippedFiles(root, 'HEAD^1'), ['plugins/a/new.php', 'plugins/a/old.php']);
});

test('comments, spacing and tests may merge under any title', (t) => {
	const root = repository(t, { 'plugins/a/inc/b.php': '<?php\necho 1;\n' }, { 'plugins/a/inc/b.php': '<?php\n// Prints one.\necho  1;\n', 'plugins/a/tests/b.php': '<?php\n' });
	assert.deepEqual(changedShippedFiles(root, 'HEAD^1'), []);
	assert.equal(check(root, 'test(a): cover b'), 0);
});

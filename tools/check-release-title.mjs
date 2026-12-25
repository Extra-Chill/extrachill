#!/usr/bin/env node
/**
 * Fail when a PR changes shipped code under a title that never releases.
 *
 * PRs squash-merge with their title, and Homeboy reads its type to decide on a
 * release. `test:`, `docs:`, `ci:`, `chore:`, `build:` and `style:` commits
 * don't make one, so a fix merged under such a title stays undeployed until
 * something else releases that component.
 *
 * Usage: PR_TITLE='test(shop): …' node tools/check-release-title.mjs [base-ref]
 */

import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const NEVER_RELEASES = /^(test|docs|ci|chore|build|style)(\([^)]*\))?:/i;
const SHIPPED_TYPES = /\.(php|js|jsx|mjs|ts|tsx|css|scss|html|svg)$|(^|\/)block\.json$/;
const NOT_SHIPPED = /(^|\/)(tests?|__tests__|tools|scripts|docs|vendor|node_modules)\/|(^|\/)(phpstan|webpack|eslint|\.eslintrc|babel|jest)[^/]*$|\.(test|spec|config)\.[a-z]+$/;

// Prints a file's code tokens, without comments and spacing.
const PHP_CODE_TOKENS = `foreach (token_get_all(stream_get_contents(STDIN)) as $t) {
	if (!is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
		echo trim(is_array($t) ? $t[1] : $t), "\\n";
	}
}`;

export function neverReleases(title) {
	return NEVER_RELEASES.test(title.trim());
}

export function isShippedPath(file) {
	const inComponent = file.match(/^(?:plugins|themes|packages)\/[^/]+\/(.+)$/);
	return Boolean(inComponent) && SHIPPED_TYPES.test(inComponent[1]) && !NOT_SHIPPED.test(inComponent[1]);
}

/** Shipped files whose code differs from the base. PHP comments and spacing don't count. */
export function changedShippedFiles(root, base) {
	const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
	const php = (ref, file) => {
		const source = git('show', `${ref}:${file}`);
		return execFileSync('php', ['-r', PHP_CODE_TOKENS], { input: source, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
	};
	return git('diff', '--name-status', '--no-renames', '-z', base, 'HEAD')
		.split('\0')
		.reduce((pairs, value, i, all) => (i % 2 ? [...pairs, [all[i - 1], value]] : pairs), [])
		.filter(([status, file]) => isShippedPath(file) && !('M' === status && file.endsWith('.php') && php(base, file) === php('HEAD', file)))
		.map(([, file]) => file);
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
	const title = process.env.PR_TITLE ?? '';
	if (!title) {
		console.error('Set PR_TITLE to the pull request title.');
		process.exit(2);
	}
	const files = neverReleases(title) ? changedShippedFiles(process.cwd(), process.argv[2] ?? 'HEAD^1') : [];
	if (files.length) {
		console.error(`"${title}" would not release these shipped changes:\n${files.map((file) => `  ${file}`).join('\n')}`);
		console.error('Title the PR by its shipped change, such as fix(...) or refactor(...), then re-run this job.');
		process.exit(1);
	}
	console.log('The PR title releases what it ships.');
}

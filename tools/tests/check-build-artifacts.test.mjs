import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

function runCheck(t, components) {
  const root = mkdtempSync(path.join(os.tmpdir(), 'build-artifacts-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const directory = path.join(root, 'tools');
  const checker = path.join(directory, 'check-build-artifacts.mjs');
  mkdirSync(directory);
  copyFileSync(new URL('../check-build-artifacts.mjs', import.meta.url), checker);

  for (const [location, { homeboy, pkg }] of Object.entries(components)) {
    const dir = path.join(root, location);
    mkdirSync(dir, { recursive: true });
    writeFileSync(path.join(dir, 'homeboy.json'), JSON.stringify(homeboy));
    if (pkg) writeFileSync(path.join(dir, 'package.json'), JSON.stringify(pkg));
  }
  return spawnSync(process.execPath, [checker], { encoding: 'utf8' });
}

const withArtifacts = (id, artifacts) => ({
  id,
  extensions: { wordpress: { settings: { package_artifacts: artifacts } } },
});

test('accepts build components that declare their output and ignores components without a build', (t) => {
  const result = runCheck(t, {
    'plugins/extrachill-content-blocks': {
      homeboy: withArtifacts('extrachill-content-blocks', ['build/blocks/trivia/view.js']),
      pkg: { scripts: { build: 'wp-scripts build' } },
    },
    'plugins/php-only': { homeboy: { id: 'php-only' } },
    'plugins/no-build': { homeboy: { id: 'no-build' }, pkg: { scripts: { test: 'node --test' } } },
  });
  assert.equal(result.status, 0, result.stderr);
});

test('rejects a new build component without package_artifacts', (t) => {
  const result = runCheck(t, {
    'plugins/extrachill-new': { homeboy: { id: 'extrachill-new' }, pkg: { scripts: { build: 'wp-scripts build' } } },
  });
  assert.equal(result.status, 1);
  assert.match(result.stderr, /extrachill-new: has a build script but no extensions\.wordpress\.settings\.package_artifacts/);
});

test('pending components pass until they declare, then must leave PENDING', (t) => {
  const pending = runCheck(t, {
    'plugins/extrachill-shop': { homeboy: { id: 'extrachill-shop' }, pkg: { scripts: { build: 'wp-scripts build' } } },
  });
  assert.equal(pending.status, 0, pending.stderr);

  const migrated = runCheck(t, {
    'plugins/extrachill-shop': {
      homeboy: withArtifacts('extrachill-shop', ['build/index.js']),
      pkg: { scripts: { build: 'wp-scripts build' } },
    },
  });
  assert.equal(migrated.status, 1);
  assert.match(migrated.stderr, /extrachill-shop: declares package_artifacts; remove it from PENDING/);
});

test('rejects patterns that escape the component', (t) => {
  const result = runCheck(t, {
    'plugins/extrachill-content-blocks': {
      homeboy: withArtifacts('extrachill-content-blocks', ['../../packages/components/dist/index.js', '/build/x.js']),
      pkg: { scripts: { build: 'wp-scripts build' } },
    },
  });
  assert.equal(result.status, 1);
  assert.match(result.stderr, /\.\.\/\.\.\/packages/);
  assert.match(result.stderr, /\/build\/x\.js/);
});

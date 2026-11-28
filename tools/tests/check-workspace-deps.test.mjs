import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

function runCheck(t, manifests) {
  const root = mkdtempSync(path.join(os.tmpdir(), 'workspace-deps-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const directory = path.join(root, 'tools');
  const checker = path.join(directory, 'check-workspace-deps.mjs');
  mkdirSync(directory);
  copyFileSync(new URL('../check-workspace-deps.mjs', import.meta.url), checker);

  for (const [location, manifest] of Object.entries(manifests)) {
    const dir = path.join(root, location);
    mkdirSync(dir, { recursive: true });
    writeFileSync(path.join(dir, 'package.json'), JSON.stringify(manifest));
  }
  return spawnSync(process.execPath, [checker], { encoding: 'utf8' });
}

test('accepts local file specs and leaves non-workspace packages alone', (t) => {
  const result = runCheck(t, {
    'packages/design-tokens': { name: '@extrachill/tokens' },
    'packages/components': {
      name: '@extrachill/components',
      peerDependencies: { '@extrachill/tokens': 'file:../design-tokens' },
    },
    'plugins/studio': {
      dependencies: { '@extrachill/chat': '^0.14.0' },
      devDependencies: { '@extrachill/components': 'file:../../packages/components' },
    },
    'themes/site': {
      dependencies: { '@extrachill/tokens': 'file:./../../packages/design-tokens/' },
    },
  });
  assert.equal(result.status, 0, result.stderr);
});

test('rejects registry, workspace protocol, and wrong file specs across all consumer types', (t) => {
  const result = runCheck(t, {
    'packages/tokens': { name: '@extrachill/tokens' },
    'packages/components': {
      name: '@extrachill/components',
      peerDependencies: { '@extrachill/tokens': '^0.9.1' },
    },
    'plugins/shop': { dependencies: { '@extrachill/components': '^0.9.4' } },
    'themes/site': {
      devDependencies: { '@extrachill/components': 'workspace:*' },
      optionalDependencies: { '@extrachill/tokens': 'file:../../packages/components' },
    },
  });
  assert.equal(result.status, 1);
  assert.deepEqual(result.stderr.trim().split('\n'), [
    'packages/components/package.json: peerDependencies.@extrachill/tokens is "^0.9.1"; expected "file:../tokens"',
    'plugins/shop/package.json: dependencies.@extrachill/components is "^0.9.4"; expected "file:../../packages/components"',
    'themes/site/package.json: devDependencies.@extrachill/components is "workspace:*"; expected "file:../../packages/components"',
    'themes/site/package.json: optionalDependencies.@extrachill/tokens is "file:../../packages/components"; expected "file:../../packages/tokens"',
  ]);
});

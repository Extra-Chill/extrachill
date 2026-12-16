import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { spawnSync } from 'node:child_process';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const root = fileURLToPath(new URL('../', import.meta.url));
const dir = await mkdtemp(path.join(os.tmpdir(), 'ec-rig-loopback-'));
const sites = [
  { domain: 'main.example.test', path: '/', title: 'Main', primary: true },
  { domain: 'events.example.test', path: '/', title: 'Events' },
];
const mount = (source, target) => ({ type: 'file', source: path.join(root, source), target, mode: 'readonly' });
try {
  const recipe = path.join(dir, 'recipe.json');
  await writeFile(recipe, JSON.stringify({
    schema: 'wp-codebox/workspace-recipe/v1',
    runtime: {
      backend: 'wordpress',
      ...(process.env.EC_RIG_TEST_WP ? { wp: process.env.EC_RIG_TEST_WP } : {}),
      phpVersion: '8.4',
      blueprint: { steps: [] },
      preview: { siteUrl: 'http://main.example.test/' },
    },
    inputs: {
      mounts: [
        mount('compat/loopback.php', '/wordpress/wp-content/mu-plugins/ec-rig-loopback.php'),
        mount('compat/loopback-worker.php', '/wordpress/wp-content/ec-rig-loopback-worker.php'),
        mount('tests/loopback-fixture.php', '/wordpress/wp-content/mu-plugins/ec-rig-loopback-fixture.php'),
      ],
      siteSeeds: [{
        type: 'parent_site', name: 'loopback-test',
        scopes: { options: { names: ['blogname'], maxRecords: 1 } },
        bootstrap: {
          multisite: { enabled: true, install: 'subdomain', sites: sites.map(({ domain, path, title }) => ({ domain, path, title })) },
          domains: sites.map(({ domain, path, primary }) => ({ domain, path, primary })),
        },
      }],
    },
    workflow: { steps: [{ command: 'wordpress.run-php', args: [`code-file=${path.join(root, 'tests/loopback-probe.php')}`] }] },
    artifacts: { directory: dir },
  }));
  const run = spawnSync(process.env.HOMEBOY_WP_CODEBOX_BIN || 'wp-codebox', [
    'recipe-run', '--recipe', recipe, '--output', path.join(dir, 'run.json'), '--timeout', '90s', '--json',
  ], { encoding: 'utf8', maxBuffer: 10 * 1024 * 1024 });
  if (run.error) throw run.error;
  const result = await readFile(path.join(dir, 'run.json'), 'utf8').catch(() => run.stdout);
  assert.equal(run.status, 0, `${run.stderr}\n${result.slice(0, 16000)}`);
  assert.match(result, /RIG_LOOPBACK_SMOKE_PASSED/);
  console.log('Loopback smoke passed in WP Codebox');
} finally {
  await rm(dir, { recursive: true, force: true });
}

import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { spawnSync } from 'node:child_process';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

import { codeboxEnv } from '../codebox-env.mjs';
import { runtimeWorkers } from '../run.mjs';

// EC_RIG_TEST_UNFIXED=1 runs WP Codebox without the rig's process-id fix, to
// reproduce "disk I/O error" (#2958). EC_RIG_TEST_ROUNDS sets the write rounds.
const unfixed = process.env.EC_RIG_TEST_UNFIXED === '1';
const rounds = Number(process.env.EC_RIG_TEST_ROUNDS || 5);
const root = fileURLToPath(new URL('../', import.meta.url));
const dir = await mkdtemp(path.join(os.tmpdir(), 'ec-rig-loopback-'));
const sites = [
  { domain: 'main.example.test', path: '/', title: 'Main', primary: true },
  { domain: 'events.example.test', path: '/', title: 'Events' },
];
const mount = (source, target) => ({ type: 'file', source: path.join(root, source), target, mode: 'readonly' });
const port = await new Promise((resolve, reject) => {
  const server = net.createServer().on('error', reject).listen(0, '127.0.0.1', () => {
    const { port: free } = server.address();
    server.close(() => resolve(free));
  });
});
try {
  const writesProbe = path.join(dir, 'concurrent-writes-probe.php');
  await writeFile(writesProbe, (await readFile(path.join(root, 'tests/concurrent-writes-probe.php'), 'utf8'))
    .replace('__ROUNDS__', String(rounds)).replace('__PORT__', String(port)));
  const recipe = path.join(dir, 'recipe.json');
  await writeFile(recipe, JSON.stringify({
    schema: 'wp-codebox/workspace-recipe/v1',
    runtime: {
      backend: 'wordpress',
      ...(process.env.EC_RIG_TEST_WP ? { wp: process.env.EC_RIG_TEST_WP } : {}),
      phpVersion: '8.5',
      workers: runtimeWorkers({}),
      blueprint: { steps: [] },
      preview: { siteUrl: 'http://main.example.test/', port },
    },
    inputs: {
      mounts: [
        mount('compat/loopback.php', '/wordpress/wp-content/mu-plugins/ec-rig-loopback.php'),
        mount('compat/loopback-worker.php', '/wordpress/wp-content/ec-rig-loopback-worker.php'),
        mount('tests/loopback-fixture.php', '/wordpress/wp-content/mu-plugins/ec-rig-loopback-fixture.php'),
        mount('tests/concurrent-writes-fixture.php', '/wordpress/wp-content/mu-plugins/ec-rig-concurrent-writes-fixture.php'),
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
    workflow: { steps: [path.join(root, 'tests/loopback-probe.php'), writesProbe]
      .map((file) => ({ command: 'wordpress.run-php', args: [`code-file=${file}`] })) },
    artifacts: { directory: dir },
  }));
  const run = spawnSync(process.env.HOMEBOY_WP_CODEBOX_BIN || 'wp-codebox', [
    'recipe-run', '--recipe', recipe, '--output', path.join(dir, 'run.json'), '--timeout', '480s', '--json',
  ], { env: unfixed ? process.env : codeboxEnv(), encoding: 'utf8', maxBuffer: 10 * 1024 * 1024 });
  if (run.error) throw run.error;
  const result = await readFile(path.join(dir, 'run.json'), 'utf8').catch(() => run.stdout);
  assert.equal(run.status, 0, `${run.stderr}\n${result.slice(0, 16000)}`);
  assert.match(result, /RIG_LOOPBACK_SMOKE_PASSED/);
  console.log('Loopback smoke passed in WP Codebox');

  const encoded = result.match(/RIG_WRITES<<([A-Za-z0-9+/=]+)>>/);
  assert.ok(encoded, `no concurrent-write report: ${result.slice(0, 16000)}`);
  const report = JSON.parse(Buffer.from(encoded[1], 'base64').toString('utf8'));
  const failedWrites = new Set(report.errors.map((error) => error.match(/^write (\S+)/)?.[1]));
  const errorKinds = {};
  for (const error of report.errors) {
    const kind = error.replace(/^(read|write) \S+/, '$1');
    errorKinds[kind] = (errorKinds[kind] || 0) + 1;
  }
  console.log(JSON.stringify({
    ...report,
    errors: errorKinds,
    lost: report.lost.length,
    lost_without_error: report.lost.filter((token) => !failedWrites.has(token)).length,
    failed_but_saved: [...failedWrites].filter((token) => token && !report.lost.includes(token)).length,
  }));
  assert.deepEqual(report.errors, [], 'every concurrent read, write and nested loopback call succeeds');
  assert.deepEqual(report.lost, [], 'no row is lost');
  assert.deepEqual(report.duplicated, [], 'no row is duplicated');
  assert.equal(report.rows, report.attempts);
  assert.equal(report.integrity, 'ok');
  assert.ok(report.shared_pids.every((pids) => pids.length === 0), 'PHP processes running together have distinct ids');
  console.log(`Concurrent writes passed: ${report.rows} rows over ${rounds} rounds`);
} finally {
  await rm(dir, { recursive: true, force: true });
}

/**
 * Journey selection contract for .github/workflows/journeys.yml (extrachill#2830).
 *
 * Runs the workflow's own shell scripts for each event, so a change that puts
 * journeys back on pull requests, or drops them from the merge queue, fails here.
 */
import { strict as assert } from 'node:assert';
import { spawnSync } from 'node:child_process';
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const workflow = await readFile(path.join(repoRoot, '.github/workflows/journeys.yml'), 'utf8');
const temporary = await mkdtemp(path.join(os.tmpdir(), 'extrachill-journeys-workflow-'));
after(() => rm(temporary, { recursive: true, force: true }));

const defaults = JSON.parse(workflow.match(/^  DEFAULT_JOURNEYS: '(.+)'$/m)[1]);

/** The step of `job` that contains `marker`, as source lines. */
function step(job, marker) {
  const jobSource = workflow.split(/^(?=  [\w-]+:$)/m).find((block) => block.startsWith(`  ${job}:\n`));
  assert.ok(jobSource, `journeys.yml has a ${job} job`);
  const found = jobSource.split(/^(?=      - )/m).slice(1).filter((source) => source.includes(marker));
  assert.equal(found.length, 1, `one ${job} step contains ${marker}`);
  return found[0];
}

function script(source) {
  const lines = source.split('\n');
  const start = lines.indexOf('        run: |');
  assert.ok(start > 0, 'the step has a run script');
  const body = lines.slice(start + 1);
  const end = body.findIndex((line) => line.trim() && !line.startsWith(' '.repeat(10)));
  return body.slice(0, end === -1 ? undefined : end).map((line) => line.slice(10)).join('\n');
}

const changesStep = step('plan', 'id: changes');
const selectStep = step('plan', 'id: select');
const resultStep = step('result', 'SELECTED:');

let runs = 0;
async function run(source, env, cwd = temporary) {
  const output = path.join(temporary, `output-${runs++}`);
  await writeFile(output, '');
  const result = spawnSync('bash', ['-e', '-c', script(source)], {
    cwd,
    encoding: 'utf8',
    env: { ...process.env, GITHUB_OUTPUT: output, GITHUB_STEP_SUMMARY: `${output}-summary`, ...env },
  });
  const outputs = Object.fromEntries((await readFile(output, 'utf8')).split('\n').filter(Boolean)
    .map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
  return { ...result, outputs };
}

async function select(env) {
  const result = await run(selectStep, { JOURNEYS: '', RELEVANT: '', DEFAULT_JOURNEYS: JSON.stringify(defaults), ...env });
  assert.equal(result.status, 0, result.stderr);
  return JSON.parse(result.outputs.journeys);
}

test('pull requests select no journeys', async () => {
  assert.match(workflow, /^  pull_request:$/m, 'the required check still reports on pull requests');
  for (const RELEVANT of ['', 'true', 'false']) {
    assert.deepEqual(await select({ EVENT: 'pull_request', RELEVANT }), []);
  }
});

test('the merge queue selects every default journey for relevant changes only', async () => {
  assert.ok(defaults.length > 1);
  assert.deepEqual(await select({ EVENT: 'merge_group', RELEVANT: 'true' }), defaults);
  assert.deepEqual(await select({ EVENT: 'merge_group', RELEVANT: 'false' }), []);
});

test('push, schedule and manual runs keep their selections', async () => {
  assert.deepEqual(await select({ EVENT: 'push' }), ['anonymous-event-submission']);
  assert.deepEqual(await select({ EVENT: 'schedule' }), defaults);
  assert.deepEqual(await select({ EVENT: 'workflow_dispatch' }), defaults);
  assert.deepEqual(await select({ EVENT: 'workflow_dispatch', JOURNEYS: '["ticket-web"]' }), ['ticket-web']);
});

test('change detection serves the merge queue and classifies queued paths', async () => {
  for (const source of [changesStep, step('plan', 'actions/checkout@')]) {
    assert.match(source, /^        if: github\.event_name == 'merge_group'$/m);
  }
  const repo = path.join(temporary, 'repo');
  await mkdir(repo);
  const git = (...args) => {
    const result = spawnSync('git', ['-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', ...args], { cwd: repo, encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr);
    return result.stdout.trim();
  };
  git('init', '-q');
  git('commit', '-q', '--allow-empty', '-m', 'base');
  for (const [file, relevant] of [['plugins/a/a.php', 'true'], ['plugins/a/README.md', 'false'], ['tools/other.mjs', 'false']]) {
    const BASE_SHA = git('rev-parse', 'HEAD');
    await mkdir(path.dirname(path.join(repo, file)), { recursive: true });
    await writeFile(path.join(repo, file), 'x');
    git('add', '.');
    git('commit', '-q', '-m', file);
    const result = await run(changesStep, { BASE_SHA, HEAD_SHA: git('rev-parse', 'HEAD') }, repo);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.outputs.relevant, relevant, file);
  }
});

test('the required check passes on an empty selection and says why', async () => {
  const skipped = { PLAN: 'success', JOURNEYS: 'skipped', SELECTED: '[]' };
  const pullRequest = await run(resultStep, { ...skipped, EVENT: 'pull_request' });
  assert.equal(pullRequest.status, 0, pullRequest.stderr);
  assert.match(pullRequest.stdout, /merge queue.*workflow_dispatch on the branch/);

  const queued = await run(resultStep, { ...skipped, EVENT: 'merge_group' });
  assert.equal(queued.status, 0, queued.stderr);
  assert.match(queued.stdout, /no journey-relevant changes/);

  for (const env of [{ PLAN: 'failure' }, { JOURNEYS: 'failure', SELECTED: '["ticket-web"]' }, { SELECTED: '["ticket-web"]' }]) {
    assert.notEqual((await run(resultStep, { ...skipped, EVENT: 'merge_group', ...env })).status, 0);
  }
});

/**
 * Journey selection contract for .github/workflows/journeys.yml (extrachill#2830).
 *
 * Evaluates the workflow's own expressions and runs its shell scripts for each
 * event, against a temporary git repo and a stub `gh`, so a change that puts
 * journeys back on pull requests, or drops them from main, fails here.
 *
 * Also covers the plugin source cache, the download-failure summary, and when
 * homeboy.yml, the other check that runs after a merge, runs.
 */
import { strict as assert } from 'node:assert';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { chmod, mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const workflow = await readFile(path.join(repoRoot, '.github/workflows/journeys.yml'), 'utf8');
const homeboy = await readFile(path.join(repoRoot, '.github/workflows/homeboy.yml'), 'utf8');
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

/** The `if:` of a step, including the folded form. */
function condition(source) {
  const match = source.match(/^        if: (?:>-\n((?: {10}.*\n)+)|(.*)$)/m);
  assert.ok(match, 'the step has an if');
  return (match[1] ?? match[2]).replace(/\s+/g, ' ').trim();
}

/** Evaluates a GitHub expression; its operators match JavaScript's for the strings used here. */
function evaluate(expression, context) {
  const functions = {
    always: () => true,
    startsWith: (value, prefix) => String(value ?? '').toLowerCase().startsWith(prefix.toLowerCase()),
    format: (template, ...values) => template.replace(/\{(\d)\}/g, (_, index) => values[index]),
  };
  const names = { ...functions, ...context };
  return new Function(...Object.keys(names), `return (${expression});`)(...Object.values(names));
}

/** Evaluates a workflow value such as `group: a-${{ b }}` found by `pattern`. */
function value(pattern, context, from = workflow) {
  const source = from.match(pattern)?.[1];
  assert.ok(source, `the workflow matches ${pattern}`);
  return source.replace(/\$\{\{(.*?)\}\}/g, (_, expression) => String(evaluate(expression, context)));
}

const baselineStep = step('plan', 'id: baseline');
const changesStep = step('plan', 'id: changes');
const selectStep = step('plan', 'id: select');
const resultStep = step('result', 'SELECTED:');
const alertStep = step('result', 'ALERT_URL:');

const MERGE = 'feat: something (#1)';
const RELEASES = ['release(extrachill-events): v1.0.0', 'release: v1.0.0'];

const github = (event, message, ref = event === 'pull_request' ? 'refs/pull/1/merge' : 'refs/heads/main') => (
  { event_name: event, ref, event: { head_commit: message ? { message } : {} } });
const releasePush = (context) => value(/^  RELEASE_PUSH: (.+)$/m, { github: context });
const concurrency = (context) => ({
  group: value(/^  group: (.+)$/m, { github: context }),
  cancel: value(/^  cancel-in-progress: (.+)$/m, { github: context }),
});

// A stub `gh api` that serves $GH_FIXTURE/runs.json and $GH_FIXTURE/jobs-<run id>.json.
const bin = path.join(temporary, 'bin');
await mkdir(bin);
await writeFile(path.join(bin, 'gh'), `#!/usr/bin/env bash
for argument; do url="$argument"; done
case "$url" in
  */workflows/journeys.yml/runs\\?branch=main\\&event=push*) cat "$GH_FIXTURE/runs.json" ;;
  */actions/runs/*/jobs*) id="\${url#*/actions/runs/}"; cat "$GH_FIXTURE/jobs-\${id%%/*}.json" ;;
  *) echo "unexpected gh call: $*" >&2; exit 1 ;;
esac
`);
// A stub `curl` that records the alert payload.
await writeFile(path.join(bin, 'curl'), `#!/usr/bin/env bash
while [ $# -gt 0 ]; do [ "$1" = --data ] && printf '%s' "$2" > "$CURL_PAYLOAD"; shift; done
`);
await Promise.all(['gh', 'curl'].map((name) => chmod(path.join(bin, name), 0o755)));

let runs = 0;
async function run(source, env, cwd = temporary) {
  const output = path.join(temporary, `output-${runs++}`);
  await writeFile(output, '');
  const result = spawnSync('bash', ['-e', '-c', script(source)], {
    cwd,
    encoding: 'utf8',
    env: {
      ...process.env,
      PATH: `${bin}:${process.env.PATH}`,
      REPO: 'example/repo',
      DEFAULT_JOURNEYS: JSON.stringify(defaults),
      GITHUB_OUTPUT: output,
      GITHUB_STEP_SUMMARY: `${output}-summary`,
      ...env,
    },
  });
  const outputs = Object.fromEntries((await readFile(output, 'utf8')).split('\n').filter(Boolean)
    .map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1)]));
  return { ...result, outputs };
}

const repo = path.join(temporary, 'repo');
await mkdir(repo);
function git(...args) {
  const result = spawnSync('git', ['-c', 'user.name=t', '-c', 'user.email=t@example.com', '-c', 'commit.gpgsign=false', ...args], { cwd: repo, encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
  return result.stdout.trim();
}
git('init', '-q');
git('commit', '-q', '--allow-empty', '-m', 'base');

async function commit(file) {
  await mkdir(path.dirname(path.join(repo, file)), { recursive: true });
  await writeFile(path.join(repo, file), `${runs++}`);
  git('add', '.');
  git('commit', '-q', '-m', file);
  return git('rev-parse', 'HEAD');
}

const BOOT = 'Boot the network and run journeys';
const job = (journey, conclusion = 'success', boot = conclusion) => (
  { name: `Journey ${journey}`, conclusion, steps: [{ name: BOOT, conclusion: boot }] });
const fullRun = () => defaults.map((journey) => job(journey));

/** Writes API fixtures for earlier main push runs, newest first. */
async function history(entries) {
  const fixture = await mkdtemp(path.join(temporary, 'gh-'));
  const workflowRuns = entries.map(({ sha, message = MERGE }, index) => (
    { id: 900 - index, run_number: 90 - index, head_sha: sha, head_commit: { message } }));
  // The current run is listed too and must not be its own baseline.
  workflowRuns.unshift({ id: 1000, run_number: 100, head_sha: git('rev-parse', 'HEAD'), head_commit: { message: MERGE } });
  await writeFile(path.join(fixture, 'runs.json'), JSON.stringify({ workflow_runs: workflowRuns }));
  await writeFile(path.join(fixture, 'jobs-1000.json'), JSON.stringify({ jobs: fullRun() }));
  await Promise.all(entries.map(({ jobs }, index) => jobs
    && writeFile(path.join(fixture, `jobs-${900 - index}.json`), JSON.stringify({ jobs }))));
  return fixture;
}

/** Runs the plan job for an event, honouring each step's `if`, and returns the selected journeys. */
async function plan(context, { fixture = '/nonexistent', JOURNEYS = '' } = {}) {
  const RELEASE_PUSH = releasePush(context);
  const active = (source) => evaluate(condition(source), { github: context, env: { RELEASE_PUSH } });
  const outputs = { sha: '', relevant: '' };
  assert.equal(active(step('plan', 'actions/checkout@')), active(changesStep), 'change detection has a checkout');
  for (const [source, env] of [
    [baselineStep, () => ({ GH_FIXTURE: fixture, RUN_NUMBER: '100' })],
    [changesStep, () => ({ BASE_SHA: outputs.sha, HEAD_SHA: git('rev-parse', 'HEAD') })],
  ]) {
    if (!active(source)) continue;
    const result = await run(source, env(), repo);
    assert.equal(result.status, 0, result.stderr);
    Object.assign(outputs, result.outputs);
  }
  const result = await run(selectStep, { EVENT: context.event_name, JOURNEYS, RELEASE_PUSH, RELEVANT: outputs.relevant });
  assert.equal(result.status, 0, result.stderr);
  return JSON.parse(result.outputs.journeys);
}

test('pull requests select no journeys', async () => {
  assert.match(workflow, /^  pull_request:$/m, 'the required check still reports on pull requests');
  await commit('plugins/a/pull-request.php');
  assert.deepEqual(await plan(github('pull_request')), []);
});

test('a push to main runs every default journey for relevant changes only', async () => {
  assert.ok(defaults.length > 1);
  for (const [file, expected] of [
    ['plugins/a/a.php', defaults],
    ['plugins/a/tests/e2e/fixture.md', defaults],
    ['plugins/a/README.md', []],
    ['plugins/a/tests/a.php', []],
    ['tools/other.mjs', []],
  ]) {
    const fixture = await history([{ sha: git('rev-parse', 'HEAD'), jobs: fullRun() }]);
    await commit(file);
    assert.deepEqual(await plan(github('push', MERGE), { fixture }), expected, file);
  }
});

test('a push covers the changes of the pending run it replaced', async () => {
  const sha = git('rev-parse', 'HEAD');
  const replaced = await commit('plugins/a/replaced.php');
  const released = await commit('plugins/a/CHANGELOG.md');
  await commit('README.md');
  const fixture = await history([
    { sha: released, message: RELEASES[0], jobs: [job('anonymous-event-submission')] },
    { sha: replaced, jobs: [] },
    { sha, jobs: fullRun() },
  ]);
  assert.deepEqual(await plan(github('push', MERGE), { fixture }), defaults);
});

test('only a run that started every default journey is the baseline', async () => {
  const sha = git('rev-parse', 'HEAD');
  const later = await commit('plugins/a/later.php');
  await commit('README.md');
  const [first, ...rest] = defaults;
  const others = rest.map((journey) => job(journey));
  const select = async (entry) => plan(github('push', MERGE), {
    fixture: await history([{ sha: later, ...entry }, { sha, jobs: fullRun() }]),
  });
  // A failed journey still ran, so its commit was tested.
  assert.deepEqual(await select({ jobs: [job(first, 'failure'), ...others] }), []);
  for (const [name, entry] of Object.entries({
    'one journey': { jobs: [job('anonymous-event-submission')] },
    'cancelled partway': { jobs: [job(first, 'cancelled'), ...others] },
    'failed before the network booted': { jobs: [job(first, 'failure', 'skipped'), ...others] },
    'release commit': { message: RELEASES[1], jobs: fullRun() },
  })) {
    assert.deepEqual(await select(entry), defaults, name);
  }
});

test('an unknown baseline runs every default journey', async () => {
  const sha = git('rev-parse', 'HEAD');
  await commit('README.md');
  const push = github('push', MERGE);
  assert.deepEqual(await plan(push, { fixture: await history([{ sha, jobs: fullRun() }]) }), [], 'control');
  assert.deepEqual(await plan(push), defaults, 'the API is unavailable');
  assert.deepEqual(await plan(push, { fixture: await history([]) }), defaults, 'no earlier run');
  assert.deepEqual(await plan(push, { fixture: await history([{ sha }]) }), defaults, 'jobs are unavailable');
  assert.deepEqual(await plan(push, { fixture: await history([{ sha: 'f'.repeat(40), jobs: fullRun() }]) }), defaults, 'commit is not on main');
});

test('a release commit push runs one journey', async () => {
  await commit('plugins/a/release.php');
  for (const message of RELEASES) {
    assert.deepEqual(await plan(github('push', message)), ['anonymous-event-submission']);
  }
  assert.equal(releasePush(github('push', 'fix: release(x) wording')), 'false');
  assert.equal(releasePush(github('push', 'released: wording')), 'false');
});

test('schedule and manual runs keep their selections', async () => {
  assert.deepEqual(await plan(github('schedule')), defaults);
  assert.deepEqual(await plan(github('workflow_dispatch')), defaults);
  assert.deepEqual(await plan(github('workflow_dispatch'), { JOURNEYS: '["ticket-web"]' }), ['ticket-web']);
});

test('started merge runs finish, and nothing else shares their group', () => {
  const merge = concurrency(github('push', MERGE));
  assert.equal(merge.cancel, 'false');
  assert.deepEqual(concurrency(github('push', 'fix: another (#2)')), merge);
  const releases = RELEASES.map((message) => concurrency(github('push', message)));
  assert.deepEqual(releases[0], releases[1]);
  const others = [releases[0], ...['schedule', 'workflow_dispatch', 'pull_request'].map((event) => concurrency(github(event)))];
  assert.ok(others.every(({ cancel }) => cancel === 'true'));
  assert.equal(new Set([merge, ...others].map(({ group }) => group)).size, 5);
});

test('the required check passes on an empty selection and says why', async () => {
  const skipped = { PLAN: 'success', JOURNEYS: 'skipped', SELECTED: '[]' };
  const pullRequest = await run(resultStep, { ...skipped, EVENT: 'pull_request' });
  assert.equal(pullRequest.status, 0, pullRequest.stderr);
  assert.match(pullRequest.stdout, /on main after the merge.*workflow_dispatch on the branch/);

  const push = await run(resultStep, { ...skipped, EVENT: 'push' });
  assert.equal(push.status, 0, push.stderr);
  assert.match(push.stdout, /no journey-relevant changes/);

  for (const env of [{ PLAN: 'failure' }, { JOURNEYS: 'failure', SELECTED: '["ticket-web"]' }, { SELECTED: '["ticket-web"]' }]) {
    assert.notEqual((await run(resultStep, { ...skipped, EVENT: 'push', ...env })).status, 0);
  }
});

test('failed nightly and full main runs alert', async () => {
  const alerts = (context, journey, planned = 'success') => evaluate(condition(alertStep), {
    github: context,
    env: { RELEASE_PUSH: releasePush(context) },
    needs: { plan: { result: planned }, journey: { result: journey } },
  });
  const push = github('push', MERGE);
  assert.equal(alerts(push, 'failure'), true);
  assert.equal(alerts(push, 'skipped', 'failure'), true);
  for (const result of ['success', 'skipped', 'cancelled']) assert.equal(alerts(push, result), false, result);
  assert.equal(alerts(push, 'skipped', 'cancelled'), false);
  assert.equal(alerts(github('push', RELEASES[0]), 'failure'), false);
  assert.equal(alerts(github('schedule'), 'failure'), true);
  assert.equal(alerts(github('schedule'), 'success'), false);
  for (const event of ['pull_request', 'workflow_dispatch']) assert.equal(alerts(github(event), 'failure'), false);

  const send = async (EVENT, jobs) => {
    const fixture = await mkdtemp(path.join(temporary, 'gh-'));
    await writeFile(path.join(fixture, 'jobs-1.json'), JSON.stringify({ jobs }));
    const CURL_PAYLOAD = path.join(fixture, 'payload.json');
    const result = await run(alertStep, {
      EVENT, CURL_PAYLOAD, GH_FIXTURE: fixture, RUN_ID: '1', RUN_URL: 'https://example.com/1', SHA: 'abc',
      PLAN: 'success', JOURNEYS: 'failure', ALERT_URL: 'https://example.com/alert', ALERT_TOKEN: 't', WEBHOOK: '',
    });
    assert.equal(result.status, 0, result.stderr);
    return readFile(CURL_PAYLOAD, 'utf8').then(JSON.parse, () => null);
  };
  const failed = [job('ticket-web', 'failure'), job('ticket-night')];
  const main = await send('push', failed);
  assert.match(main.title, /on main after a merge/);
  assert.match(main.failed_journeys, /^- Journey ticket-web: failure$/);
  assert.equal((await send('schedule', failed)).title, 'Nightly network journeys failed');
  assert.equal(await send('push', [...failed, job('fan-buys-tickets', 'cancelled')]), null, 'a cancelled run stays quiet');
});

const components = JSON.parse(await readFile(path.join(repoRoot, 'rigs/extrachill-network/components.json'), 'utf8'));
const CACHE_PATH = /^          path: \$\{\{ runner\.temp \}\}\/plugin-sources$/m;

test('the plugin source cache is keyed by the pins and used by the boot', async () => {
  const cwd = path.join(temporary, 'pins');
  const file = path.join(cwd, 'rigs/extrachill-network/components.json');
  await mkdir(path.dirname(file), { recursive: true });
  const key = async (change) => {
    const copy = structuredClone(components);
    change(copy.plugins.find(({ slug }) => slug === 'woocommerce'), copy);
    await writeFile(file, JSON.stringify(copy));
    const result = await run(step('journey', 'id: pins'), { RUNNER_TEMP: cwd }, cwd);
    assert.equal(result.status, 0, result.stderr);
    return result.outputs.key;
  };
  const current = await key(() => {});
  assert.match(current, /^journey-sources-[a-f0-9]{64}$/);
  assert.notEqual(await key((plugin) => { plugin.sha256 = 'f'.repeat(64); }), current);
  assert.equal(await key((plugin, copy) => { plugin.activations = []; copy.$comment = ''; }), current, 'other edits keep the cache');

  assert.match(step('journey', `- name: ${BOOT}`), /^          WP_CODEBOX_SOURCE_CACHE_DIR: \$\{\{ runner\.temp \}\}\/plugin-sources$/m);
  const restore = step('journey', '- name: Restore plugin source cache');
  const save = step('journey', '- name: Save plugin source cache');
  for (const source of [restore, save]) {
    assert.match(source, CACHE_PATH);
    assert.match(source, /^          key: \$\{\{ steps\.pins\.outputs\.key \}\}$/m);
  }
  assert.doesNotMatch(restore, /^        if:/m, 'every journey restores the cache');
});

test('only a complete plugin source cache is saved, from one job on main', async () => {
  const check = step('journey', 'id: sources');
  const saves = (context, journey, hit = '') => evaluate(condition(check).replaceAll('source-cache', 'sourceCache').replaceAll('cache-hit', 'hit'), {
    github: context,
    matrix: { journey },
    steps: { pins: { outcome: 'success' }, sourceCache: { outputs: { hit } } },
  });
  const saver = 'anonymous-event-submission';
  assert.equal(saves(github('push', MERGE), saver), true);
  assert.equal(saves(github('push', MERGE), saver, 'true'), false, 'already saved');
  assert.deepEqual(defaults.filter((journey) => saves(github('push', MERGE), journey)), [saver]);
  for (const event of ['schedule', 'workflow_dispatch', 'pull_request']) assert.equal(saves(github(event), saver), false, event);

  const cwd = await mkdtemp(path.join(temporary, 'sources-'));
  const archives = path.join(cwd, 'plugin-sources/archives');
  const digests = ['one', 'two'].map((zip) => createHash('sha256').update(zip).digest('hex')).sort();
  await writeFile(path.join(cwd, 'pinned-sources'), `${digests.join('\n')}\n`);
  const complete = async () => {
    const result = await run(check, { RUNNER_TEMP: cwd }, cwd);
    assert.equal(result.status, 0, result.stderr);
    return result.outputs.complete;
  };
  assert.equal(await complete(), undefined, 'a WP Codebox without the cache writes nothing');
  await mkdir(archives, { recursive: true });
  await writeFile(path.join(archives, 'one.zip'), 'one');
  assert.equal(await complete(), undefined, 'a boot stopped partway');
  await writeFile(path.join(archives, 'two.zip'), 'two');
  await writeFile(path.join(archives, 'unpinned.zip'), 'other');
  assert.equal(await complete(), 'true');
});

test('the summary reports a failed source download as infrastructure', async () => {
  const cwd = await mkdtemp(path.join(temporary, 'summary-'));
  await mkdir(path.join(cwd, 'journeys'));
  const summarize = async (envelope) => {
    await writeFile(path.join(cwd, 'journeys/result.json'), JSON.stringify({ success: false, executions: [], ...envelope }));
    const source = step('journey', '- name: Summarize journey results').replaceAll('${{ runner.temp }}', cwd);
    const result = await run(source, {}, cwd);
    assert.notEqual(result.status, 0);
    return result.stdout;
  };
  const url = 'https://downloads.wordpress.org/plugin/two-factor.0.17.0.zip';
  const phar = 'https://raw.githubusercontent.com/wp-cli/builds/d2dd0416fa396699c7a1fffd6ae2eb7788819a71/phar/wp-cli.phar';
  for (const [message, expectedUrl, status] of [
    [`Failed to download recipe source ${url}: HTTP 502`, url, '502'],
    [`Failed to download recipe source ${url}: HTTP 503 (after 4 attempts, final host downloads.wordpress.org)`, url, '503'],
    [`Failed to download recipe source ${url}: network error: fetch failed (ECONNRESET) (after 4 attempts, final host downloads.wordpress.org)`, url, 'none (network error: fetch failed (ECONNRESET) (after 4 attempts, final host downloads.wordpress.org))'],
    ['Unable to resolve Playground startup asset wordpress-archive-cache for WordPress 7.0 from https://wordpress.org/wordpress-7.0.zip: HTTP 502 Bad Gateway', 'https://wordpress.org/wordpress-7.0.zip', '502'],
    [`Recipe phase materialize_runtime_inputs failed: Error when executing the blueprint step #2: Failed to download wp-cli.phar ${phar}: HTTP 503 (after 4 attempts, final host raw.githubusercontent.com)`, phar, '503'],
    [`Recipe phase materialize_runtime_inputs failed: Error when executing the blueprint step #2: Could not download "${phar}".

Confirm that the URL is correct, the server is reachable, and the file is actually served at that URL. Original error:\x20
 ResourceDownloadError: Could not download "${phar}"`, phar, 'none (the error does not include one)'],
  ]) {
    const summary = await summarize({ error: { message } });
    assert.match(summary, /Infrastructure failure[\s\S]*not a journey regression/, message);
    assert.ok(summary.includes(`- URL: ${expectedUrl}\n- HTTP status: ${status}\n`), summary);
  }
  const other = await summarize({ error: { message: 'Plugin activation failed.' } });
  assert.doesNotMatch(other, /Infrastructure failure/);
  assert.match(other, /No journey results were found/);
});

test('homeboy.yml finishes a run for every merge and skips release commits', () => {
  const push = (sha, message = MERGE) => (
    { ...github('push', message), sha, event: { head_commit: { message }, pull_request: {} } });
  const pullRequest = (sha, number = 1) => ({ ...github('pull_request'), sha, event: { head_commit: {}, pull_request: { number } } });
  const settings = (context) => ({
    group: value(/^  group: (.+)$/m, { github: context }, homeboy),
    cancel: value(/^  cancel-in-progress: (.+)$/m, { github: context }, homeboy),
  });
  assert.equal(settings(push('a')).cancel, 'false');
  assert.notEqual(settings(push('a')).group, settings(push('b')).group, 'a later merge cannot replace a pending run');
  assert.equal(settings(pullRequest('a')).cancel, 'true');
  assert.equal(settings(pullRequest('a')).group, settings(pullRequest('b')).group, 'a PR shares one group');
  assert.notEqual(settings(pullRequest('a')).group, settings(pullRequest('a', 2)).group);

  const jobs = homeboy.slice(homeboy.indexOf('\njobs:\n')).split(/^(?=  [\w-]+:$)/m).slice(1);
  assert.equal(jobs.length, 3);
  for (const source of jobs.slice(0, 2)) {
    const runs = (context) => value(/^    if: (.+)$/m, { github: context }, source);
    assert.equal(runs(push('a')), 'true');
    assert.equal(runs(push('a', 'fix: release(x) wording')), 'true');
    assert.equal(runs(pullRequest('a')), 'true');
    for (const message of RELEASES) assert.equal(runs(push('a', message)), 'false');
  }
});

test('homeboy.yml alerts when a run on main fails', async () => {
  const source = homeboy.slice(homeboy.indexOf('\n  alert:\n'));
  const alerts = (event, homeboyResult, site = 'success') => value(/^    if: (.+)$/m, {
    github: github(event, MERGE), needs: { homeboy: { result: homeboyResult }, site: { result: site } },
  }, source);
  assert.equal(alerts('push', 'failure'), 'true');
  assert.equal(alerts('push', 'success', 'failure'), 'true');
  for (const result of ['success', 'skipped', 'cancelled']) assert.equal(alerts('push', result, result), 'false', result);
  assert.equal(alerts('pull_request', 'failure'), 'false');

  const fixture = await mkdtemp(path.join(temporary, 'gh-'));
  const CURL_PAYLOAD = path.join(fixture, 'payload.json');
  const named = (name, conclusion) => ({ name, conclusion });
  await writeFile(path.join(fixture, 'jobs-1.json'), JSON.stringify({ jobs: [
    named('homeboy / Component extrachill-shop', 'failure'), named('homeboy / Component extrachill-users', 'success'),
    named('homeboy / Components', 'failure'), named('Site infrastructure', 'failure'),
  ] }));
  const result = await run(source.slice(source.indexOf('      - env:')), {
    CURL_PAYLOAD, GH_FIXTURE: fixture, RUN_ID: '1', RUN_URL: 'https://example.com/1', SHA: 'abc',
    ALERT_URL: 'https://example.com/alert', ALERT_TOKEN: 't', WEBHOOK: '',
  });
  assert.equal(result.status, 0, result.stderr);
  const payload = JSON.parse(await readFile(CURL_PAYLOAD, 'utf8'));
  assert.match(payload.title, /^Homeboy checks failed on main/);
  assert.equal(payload.failed_journeys, '- homeboy / Component extrachill-shop\n- Site infrastructure');
  assert.equal(payload.run_id, '1');
});

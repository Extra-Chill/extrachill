/**
 * Deploy-gate probe contract (extrachill#2715).
 *
 * The gate once probed only homepages, so a fatal on single event pages
 * shipped (#2713). These checks keep every site's key templates in the gate:
 * each site declares at least one non-homepage probe in
 * network-topology.json, the events site probes a single event, every probe
 * path has a fixture in gate/seed.php, and the recipe fails on PHP fatals.
 */
import { strict as assert } from 'node:assert';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { buildRecipe, gateProbes, GATE_PHP_ERROR_SCAN_TARGET, setReleaseLookup } from '../run.mjs';

const packageRoot = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const topology = JSON.parse(await readFile(path.join(packageRoot, 'network-topology.json'), 'utf8'));
const seedSource = await readFile(path.join(packageRoot, 'gate/seed.php'), 'utf8');
const scanSource = await readFile(path.join(packageRoot, 'gate/php-error-scan.php'), 'utf8');
const logSource = await readFile(path.join(packageRoot, 'gate/php-error-log.php'), 'utf8');

// 1. Every site has at least one non-homepage probe.
for (const site of topology.sites) {
  const deep = (site.probes ?? []).filter((probe) => probe.path !== '/');
  assert.ok(deep.length >= 1, `${site.domain} must declare at least one non-homepage probe in network-topology.json`);
}

// 2. The events site probes a single event page (the #2713 template).
const events = topology.sites.find((site) => site.domain === 'events.extrachill.com');
const singleEvent = events.probes.find((probe) => probe.id === 'single-event');
assert.ok(singleEvent, 'events.extrachill.com must declare a single-event probe');
assert.match(singleEvent.path, /^\/events\/[a-z0-9-]+\/$/, 'the single-event probe targets one event permalink');
for (const id of ['venue', 'city']) {
  assert.ok(events.probes.some((probe) => probe.id === id), `events.extrachill.com must probe the ${id} template`);
}
const surfaces = new Map(topology.sites.flatMap((site) => site.probes.map((probe) => [probe.id, site.domain])));
assert.equal(surfaces.get('artist-profile'), 'artist.extrachill.com', 'the artist site probes an artist profile');
assert.equal(surfaces.get('link-page'), 'extrachill.link', 'extrachill.link probes a link page');
assert.equal(surfaces.get('single-post'), 'extrachill.com', 'the primary site probes a single blog post');
assert.equal(surfaces.get('community-topic'), 'community.extrachill.com', 'the community probes a topic');

// 3. Every probe path is a fixture gate/seed.php creates: its final slug
// appears in the seed, so a renamed fixture cannot leave a probe on a 404.
for (const { site, probe } of gateProbes(topology)) {
  const slug = probe.path.split('/').filter(Boolean).at(-1);
  assert.ok(seedSource.includes(`'${slug}'`), `${site.domain} probe '${probe.id}' path ${probe.path}: gate/seed.php never creates slug '${slug}'`);
}
assert.ok(seedSource.includes("'/gate-probe-band/'"), 'the seed checks the link page resolves to the declared probe path');

// 4. gateProbes validates the topology shape.
const site = (probes) => ({ sites: [{ domain: 'events.extrachill.com', probes }] });
assert.throws(() => gateProbes(site({})), /probes must be an array/);
assert.throws(() => gateProbes(site([{ id: 'Bad', path: '/x/' }])), /kebab-case id/);
assert.throws(() => gateProbes(site([{ id: 'home', path: '/' }])), /other than '\/'/);
assert.throws(() => gateProbes(site([{ id: 'abs', path: 'http://events.extrachill.com/x/' }])), /site-relative path/);
assert.throws(() => gateProbes(site([{ id: 'a', path: '/a/' }, { id: 'a', path: '/b/' }])), /more than once/);
assert.throws(() => gateProbes(site([{ id: 'a', path: '/a/', expect: '' }])), /non-empty CSS selector/);

// 5. The recipe: reset the log, seed, probe homepages and deep paths, then
// scan for fatals. Nothing in the gate may be skipped on failure except the
// best-effort cache purge.
const temporary = await mkdtemp(path.join(os.tmpdir(), 'extrachill-network-gate-'));
process.env.HOMEBOY_ARTIFACT_ROOT = temporary;
// Probe assertions need a recipe, not live GitHub release metadata.
const previousReleaseLookup = setReleaseLookup(async (_repo, prefix) => `${prefix}9.9.9`);
try {
  const recipe = await buildRecipe({}, packageRoot);
  const steps = recipe.workflow.steps;
  const kinds = steps.map((step) => step.metadata?.kind);
  const at = (kind) => kinds.indexOf(kind);
  const reset = at('extrachill-network-gate-php-errors-reset');
  const seed = at('extrachill-network-gate-seed');
  const scan = at('extrachill-network-gate-php-errors-scan');
  assert.ok(at('extrachill-network-assertion') < reset, 'the gate starts after the activation assertion');
  assert.ok(reset < seed, 'the PHP error log resets before the seed');
  assert.equal(scan, steps.length - 1, 'the fatal scan is the last gate step');
  for (const [index, kind] of kinds.entries()) {
    if (kind === 'extrachill-network-baseline-page-load' || kind === 'extrachill-network-deep-page-load') {
      assert.ok(index > seed && index < scan, `probe step ${index} runs after the seed and before the scan`);
    }
  }
  for (const index of [reset, seed, scan]) {
    assert.equal(steps[index].allowFailure, undefined, `${kinds[index]} must fail the gate`);
  }
  assert.match(steps[seed].args[0], /^code-file=.*gate\/seed\.php$/);
  assert.deepEqual(steps[reset].args, [`command=eval-file ${GATE_PHP_ERROR_SCAN_TARGET} reset`]);
  assert.deepEqual(steps[scan].args, [`command=eval-file ${GATE_PHP_ERROR_SCAN_TARGET} scan`]);

  const deepSteps = steps.filter((step) => step.metadata?.kind === 'extrachill-network-deep-page-load');
  assert.equal(deepSteps.length, gateProbes(topology).length);
  for (const { site: probeSite, probe } of gateProbes(topology)) {
    const step = deepSteps.find((candidate) => candidate.metadata.domain === probeSite.domain && candidate.metadata.probe === probe.id);
    assert.ok(step, `missing deep probe ${probeSite.domain} ${probe.id}`);
    assert.equal(step.allowFailure, undefined, 'deep probes fail the gate');
    assert.ok(step.args.includes(`url=http://${probeSite.domain}${probe.path}`));
    assert.ok(step.args.includes(`route-host=${probeSite.domain}`));
    assert.ok(step.args.includes('network-policy=block'));
    assert.ok(step.args.includes(`allow-host=${probeSite.domain}`));
    assert.ok(step.args.includes('assert=not-exists:.wp-die-message'), 'deep probes fail on the critical-error screen');
    assert.ok(step.args.includes('assert=not-exists:body.error404'), 'deep probes fail on a 404');
    assert.ok(step.args.includes('assert=no-page-errors'));
    if (probe.expect) assert.ok(step.args.includes(`assert=exists:${probe.expect}`));
    assert.equal(step.parallelGroup, 'baseline-page-loads', 'deep probes share the homepage probes\' parallel group');
  }

  const mounts = recipe.inputs.mounts;
  const logMount = mounts.find((mount) => mount.metadata?.kind === 'extrachill-network-gate-php-error-log');
  const scanMount = mounts.find((mount) => mount.metadata?.kind === 'extrachill-network-gate-php-error-scan');
  assert.match(logMount.target, /^\/wordpress\/wp-content\/mu-plugins\/[^/]+\.php$/, 'the PHP error log loads on every request');
  assert.equal(scanMount.target, GATE_PHP_ERROR_SCAN_TARGET);
  assert.doesNotMatch(scanMount.target, /mu-plugins/, 'the scanner is not a mu-plugin');
} finally {
  setReleaseLookup(previousReleaseLookup);
  await rm(temporary, { recursive: true, force: true });
}

// 6. The PHP error log writes where the scanner reads, survives Playground
// turning logging off, and the scanner fails on fatals with the summary prefix.
assert.match(logSource, /ini_set\( 'error_log', WP_CONTENT_DIR \. '\/debug\.log' \)/);
assert.match(logSource, /add_action\( 'muplugins_loaded', 'ec_rig_gate_enable_php_error_log', 1 \)/);
assert.match(scanSource, /WP_CONTENT_DIR \. '\/debug\.log'/);
assert.match(scanSource, /PHP \(\?:Fatal\|Parse\|Recoverable fatal\) error/);
assert.match(scanSource, /WP_CLI::error\(\s*sprintf\(\s*'extrachill-network: %d PHP fatal error/);

console.log('extrachill-network gate probe contract ok');

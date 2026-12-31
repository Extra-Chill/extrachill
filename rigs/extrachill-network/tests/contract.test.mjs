/**
 * Env-independent contract test for the extrachill-network rig's recipe
 * builder. No live WP Codebox infrastructure is touched here; this only
 * asserts the shape of the generated wp-codebox/workspace-recipe/v1 document.
 */
import { strict as assert } from 'node:assert';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdir, mkdtemp, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { assembleDemoArgs, buildRecipe, demoEncodeArgs, demoClickLeadMs, demoLoadCuts, demoTrimmedTime, journeyMarkers, paceDemoSteps, domainIdsMuPluginSource, DOMAIN_IDS_MU_PLUGIN_FILENAME, SANDBOX_COMPAT_MU_PLUGIN_FILENAME, journeySeedSetting, journeySelection, latestPrefixedReleaseTag, pinMonorepoReleases, recipeRunArgs, recipeRunTimeout, setReleaseLookup, validateJourneyDocument, wporgZipUrl } from '../run.mjs';
import { codeboxEnv } from '../codebox-env.mjs';
import { watchBrowserSteps, writeJourneyEvidence } from '../journey-evidence.mjs';
import { refreshPins } from '../refresh-pins.mjs';

const packageRoot = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const topology = JSON.parse(await readFile(path.join(packageRoot, 'network-topology.json'), 'utf8'));
const components = JSON.parse(await readFile(path.join(packageRoot, 'components.json'), 'utf8'));

const temporary = await mkdtemp(path.join(os.tmpdir(), 'extrachill-network-contract-'));
const themeDir = path.join(temporary, 'extrachill-theme');
const artifactsDir = path.join(temporary, 'artifacts');
process.env.HOMEBOY_ARTIFACT_ROOT = artifactsDir;

// Monorepo-released components resolve their newest prefixed tag over the
// network; the contract test stubs that lookup.
const releaseLookups = [];
setReleaseLookup(async (repo, prefix) => {
  releaseLookups.push([repo, prefix]);
  return `${prefix}9.9.9`;
});

try {
  // Data Machine extensions release from the data-machine monorepo, whose
  // GitHub Latest belongs to core, so they pin their own newest tag.
  for (const slug of ['data-machine-events', 'data-machine-socials', 'data-machine-business']) {
    const entry = components.plugins.find((component) => component.slug === slug);
    assert.equal(entry.repo, 'Extra-Chill/data-machine', slug);
    assert.equal(entry.releaseTagPrefix, `${slug}-v`, slug);
  }
  // wp-native is a multi-package repo too: its GitHub Latest can belong to
  // wp-native-shell/client/gutenberg, so wp-native-auth pins its own tag.
  const wpNativeAuth = components.plugins.find((component) => component.slug === 'wp-native-auth');
  assert.equal(wpNativeAuth.repo, 'Extra-Chill/wp-native');
  assert.equal(wpNativeAuth.releaseTagPrefix, 'wp-native-auth-v');
  const core = components.plugins.find((component) => component.slug === 'data-machine');
  assert.equal(core.releaseTagPrefix, undefined, 'core owns releases/latest');
  const extensions = components.plugins.filter((component) => component.releaseTagPrefix);
  const pinned = await pinMonorepoReleases(
    [...extensions, core],
    { 'data-machine-socials': '/override/socials' },
    { 'data-machine-business': { ref: 'data-machine-business-v1.0.0' } },
  );
  assert.equal(pinned['data-machine-events'].ref, 'data-machine-events-v9.9.9');
  assert.equal(pinned['data-machine-socials'], undefined, 'override wins');
  assert.equal(pinned['data-machine-business'].ref, 'data-machine-business-v1.0.0', 'caller pin wins');
  assert.equal(pinned['data-machine'], undefined, 'core keeps releases/latest');
  assert.equal(pinned['extrachill-booking'].ref, 'extrachill-booking-v9.9.9');
  assert.equal(pinned['wp-native-auth'].ref, 'wp-native-auth-v9.9.9');
  assert.deepEqual(releaseLookups, [
    ['Extra-Chill/extrachill', 'extrachill-booking-v'],
    ['Extra-Chill/wp-native', 'wp-native-auth-v'],
    ['Extra-Chill/data-machine', 'data-machine-events-v'],
  ]);
  const booking = components.plugins.find((component) => component.slug === 'extrachill-booking');
  assert.deepEqual(booking.activations, [{
    pluginFile: 'extrachill-booking/extrachill-booking.php',
    scope: ['events.extrachill.com'],
  }]);

  const releasePages = [
    [{ tag_name: 'data-machine-v0.201.0' }, { tag_name: 'data-machine-events-v0.79.0', draft: true }, { tag_name: 'data-machine-events-v0.78.1', prerelease: true }],
    [{ tag_name: 'data-machine-events-v0.78.0' }],
  ];
  const fakeFetch = async (url) => {
    const page = Number(new URL(url).searchParams.get('page'));
    const body = page === 1 ? [...releasePages[0], ...Array(97).fill({ tag_name: 'data-machine-v0.1.0' })] : releasePages[page - 1] ?? [];
    return { ok: true, json: async () => body };
  };
  assert.equal(await latestPrefixedReleaseTag('Extra-Chill/data-machine', 'data-machine-events-v', fakeFetch, {}), 'data-machine-events-v0.78.0');
  assert.equal(await latestPrefixedReleaseTag('Extra-Chill/data-machine', 'nope-v', fakeFetch, {}), null);
  // Authenticated lookups must send the token, but never expose it in errors.
  const token = 'offline-test-token';
  await assert.rejects(latestPrefixedReleaseTag('x/y', 'p', async (_url, { headers }) => {
    assert.equal(headers.Authorization, `Bearer ${token}`);
    return { ok: false, status: 403, headers: new Headers({ 'x-ratelimit-remaining': '0' }) };
  }, { GH_TOKEN: token }), (error) => {
    assert.equal(error.message, 'Listing x/y releases failed: HTTP 403. Likely a GitHub API rate limit (x-ratelimit-remaining: 0). Token sent: yes.');
    assert.ok(!error.message.includes(token));
    return true;
  });
  for (const status of [403, 429]) {
    await assert.rejects(latestPrefixedReleaseTag('x/y', 'p', async (_url, { headers }) => {
      assert.equal(headers.Authorization, undefined);
      return { ok: false, status, headers: new Headers() };
    }, {}), { message: `Listing x/y releases failed: HTTP ${status}. Likely a GitHub API rate limit. Token sent: no.` });
  }
  await assert.rejects(latestPrefixedReleaseTag('x/y', 'p', async () => ({ ok: false, status: 500 }), {}), {
    message: 'Listing x/y releases failed: HTTP 500.',
  });

  await mkdir(themeDir, { recursive: true });
  await writeFile(path.join(themeDir, 'style.css'), '/*\nTheme Name: Extra Chill\n*/\n');
  await writeFile(path.join(themeDir, 'index.php'), '<?php\n');

  // Prepare path fixtures (WP Codebox, not the recipe builder, reads zip contents).
  const { components: attachments } = JSON.parse(await readFile(path.join(packageRoot, '../../deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json'), 'utf8'));
  const attachedIds = new Set(attachments.map(({ id }) => id));
  const localPluginDirs = new Set(await readdir(path.join(packageRoot, '../../plugins')));
  for (const { slug } of components.plugins) {
    if (localPluginDirs.has(slug)) assert.ok(attachedIds.has(slug), `Missing ${slug} in extrachill-monorepo`);
  }
  assert.ok(attachedIds.has(components.theme.slug), `Missing ${components.theme.slug} in extrachill-monorepo`);
  const packages = {};
  for (const { id } of attachments) {
    const artifact_path = path.join(temporary, `${id}.zip`);
    await writeFile(artifact_path, '');
    packages[id] = { artifact_path, content_key: `key-${id}` };
  }
  const monorepo = await buildRecipe({
    extrachill_monorepo_packages: packages,
    extrachill_component_source_overrides: { 'extrachill-users': '/override/users' },
    extrachill_theme_source: '/old/theme',
    extrachill_release_set: { 'extrachill-users': { ref: 'old' } },
  }, packageRoot);
  for (const { id } of attachments) {
    if (id === components.theme.slug) continue;
    assert.equal(monorepo.inputs.extra_plugins.find((plugin) => plugin.slug === id)?.source, packages[id].artifact_path, id);
  }
  assert.deepEqual(monorepo.inputs.extra_themes, [{ source: packages.extrachill.artifact_path, slug: 'extrachill', activate: false }]);
  assert.ok(monorepo.workflow.steps.some((step) => step.metadata?.kind === 'wordpress-theme-activation'));
  const evidence = JSON.parse(await readFile(path.join(artifactsDir, 'component-packages.json'), 'utf8'));
  assert.deepEqual(evidence.components, Object.entries(packages).map(([id, pkg]) => ({ id, ...pkg })));

  const { 'extrachill-network': networkPackage, ...missing } = packages;
  const recipeWith = (entries) => buildRecipe({ extrachill_monorepo_packages: entries }, packageRoot);
  await assert.rejects(recipeWith(missing), /missing Homeboy preview package for extrachill-network/);
  await assert.rejects(recipeWith({ ...packages, 'extrachill-network': { ...networkPackage, artifact_path: 'relative.zip' } }), /invalid Homeboy preview package for extrachill-network/);
  await assert.rejects(recipeWith({ ...packages, 'extrachill-network': { ...networkPackage, content_key: null } }), /invalid Homeboy preview package for extrachill-network/);
  await rm(networkPackage.artifact_path);
  await assert.rejects(recipeWith(packages), /Homeboy preview package for extrachill-network is not a file on this runner/);

  // 1. No theme source supplied: recipe still builds (dry-run/check must not
  // require a local checkout of the theme repo), just without a theme mount.
  const withoutTheme = await buildRecipe({}, packageRoot);
  assert.equal(withoutTheme.schema, 'wp-codebox/workspace-recipe/v1');
  assert.equal(withoutTheme.runtime.backend, 'wordpress');
  assert.equal(withoutTheme.runtime.phpVersion, '8.5');
  assert.equal(withoutTheme.inputs.extra_themes, undefined);
  for (const plugin of withoutTheme.inputs.extra_plugins) {
    if (Object.hasOwn(packages, plugin.slug)) continue;
    assert.equal(monorepo.inputs.extra_plugins.find((entry) => entry.slug === plugin.slug).source, plugin.source, `${plugin.slug} retains its external source`);
  }
  assert.equal(withoutTheme.inputs.siteSeeds.length, 1);
  const seed = withoutTheme.inputs.siteSeeds[0];
  assert.equal(seed.type, 'parent_site');
  assert.equal(seed.bootstrap.multisite.enabled, true);
  assert.equal(seed.bootstrap.multisite.install, 'subdomain');
  assert.equal(seed.bootstrap.multisite.sites.length, topology.sites.length);
  assert.equal(seed.bootstrap.domains.filter((domain) => domain.primary).length, 1);
  assert.equal(withoutTheme.inputs.extra_plugins.length, components.plugins.length);
  assert.ok(!withoutTheme.inputs.extra_plugins.some((plugin) => plugin.slug === 'html-to-blocks-converter'),
    'the default recipe must not mount the retired html-to-blocks-converter plugin');
  for (const plugin of withoutTheme.inputs.extra_plugins) {
    assert.equal(plugin.activate, false, `${plugin.slug} must mount without wp-codebox's own activation; the rig activates plugins itself per-site`);
    assert.match(plugin.source, /^https:\/\//, `${plugin.slug} must default to a remote source`);
  }
  const deepProbeCount = topology.sites.reduce((count, site) => count + (site.probes?.length ?? 0), 0);
  // Gate: PHP error log reset, cache purge, fixture seed, probes, fatal scan.
  assert.equal(withoutTheme.workflow.steps.length, 3 + 2 * topology.sites.length + 4 + deepProbeCount, 'network + per-site + report activation, assert, gate reset + purge + seed, browser-probe-per-site, deep probes, fatal scan (no theme step when extrachill_theme_source is unset)');
  // Each site activates in its own PHP request: activating every site in one
  // process left Co-Authors Plus (extrachill.com) hooked but uninitialised
  // when WooCommerce's activation saved its Shop page on shop.extrachill.com.
  const activationSteps = withoutTheme.workflow.steps.filter((step) => step.metadata?.kind === 'extrachill-network-activation');
  assert.deepEqual(activationSteps.map((step) => step.metadata.scope), ['network', ...topology.sites.map((site) => site.domain), 'report']);
  assert.match(
    activationSteps[0].args[0],
    /update_site_option\( 'datamachine_sites_work_together', 1 \);[\s\S]*extrachill_network_activate_with_retries\(\$matrix\['network'\], true, \$activation_errors\);/,
    'the rig must enable Data Machine credential sharing before activating network plugins',
  );

  // 1b. The domain-ID mu-plugin is mounted on every boot: file mount exists,
  // the source was generated into the artifacts root, and the generated PHP
  // covers every topology domain with a constant mapping.
  const muMount = withoutTheme.inputs.mounts.find((mount) => mount.metadata?.kind === 'extrachill-network-domain-ids');
  assert.ok(muMount, 'the generated EC_BLOG_ID mu-plugin must be mounted on every boot');
  assert.equal(muMount.type, 'file');
  assert.match(muMount.target, /^\/wordpress\/wp-content\/mu-plugins\//);
  const muSource = await readFile(muMount.source, 'utf8');
  assert.match(muSource, /events\.extrachill\.com'\s+=>\s+'EC_BLOG_ID_EVENTS'/);
  for (const site of topology.sites) {
    assert.ok(
      muSource.includes(`'${site.domain}' => 'EC_BLOG_ID_`),
      `generated mu-plugin must map topology domain ${site.domain}`,
    );
  }
  assert.match(muSource, /WP_INSTALLING/, 'mu-plugin must skip while installing');
  assert.match(muSource, /function_exists\( ?'get_sites' ?\)/, 'mu-plugin must skip requests where the multisite API is not loaded yet');

  // 1b'. The sandbox-compat mu-plugin is mounted on every boot
  // (extrachill-network#302): http URL resolution, Playground redirect-host
  // re-merge, SQLite advisory-lock answers.
  const compatMount = withoutTheme.inputs.mounts.find((mount) => mount.metadata?.kind === 'extrachill-network-sandbox-compat');
  assert.ok(compatMount, 'the sandbox-compat mu-plugin must be mounted on every boot');
  assert.equal(compatMount.target, `/wordpress/wp-content/mu-plugins/${SANDBOX_COMPAT_MU_PLUGIN_FILENAME}`);
  const compatSource = await readFile(compatMount.source, 'utf8');
  assert.match(compatSource, /'ec_site_url_override'/);
  // Redirect hosts and the production egress fence are WP Codebox's job since v0.28.2 (#2533, #2534).
  assert.doesNotMatch(compatSource, /'allowed_redirect_hosts'|'pre_http_request'/);
  // #2572: the separate loopback bridge ships on every boot, even without a journey.
  for (const [kind, file, target] of [
    ['guard', 'loopback.php', '/wordpress/wp-content/mu-plugins/ec-rig-loopback.php'],
    ['worker', 'loopback-worker.php', '/wordpress/wp-content/ec-rig-loopback-worker.php'],
  ]) {
    const mount = withoutTheme.inputs.mounts.find((entry) => entry.metadata?.kind === `extrachill-network-loopback-${kind}`);
    assert.ok(mount, `loopback ${kind} must be mounted on every boot`);
    assert.equal(mount.source, path.join(packageRoot, 'compat', file));
    assert.equal(mount.target, target);
    assert.equal(mount.mode, 'readonly');
    assert.match(await readFile(mount.source, 'utf8'), /^<\?php/);
  }
  assert.match(compatSource, /'clean_url', 'ec_rig_downgrade_network_urls'/);
  assert.match(compatSource, /GET_LOCK\|RELEASE_LOCK\|IS_FREE_LOCK/);
  // One shared limiter store covers registration and every public REST route.
  assert.match(compatSource, /'extrachill_rate_limit_store'/);
  assert.match(compatSource, /'get' === \$operation/);
  assert.match(compatSource, /'reset' === \$operation/);
  assert.doesNotMatch(compatSource, /'extrachill_api_rate_limit_store'|'extrachill_users_registration_admitter'/);

  // 1c. domainIdsMuPluginSource refuses a topology that dropped a mapped domain.
  assert.throws(
    () => domainIdsMuPluginSource({ sites: topology.sites.filter((site) => site.domain !== 'events.extrachill.com') }),
    /events\.extrachill\.com/,
  );

  // 1d. journeySelection validates its shape.
  assert.deepEqual(journeySelection({}), []);
  assert.deepEqual(journeySelection({ extrachill_journeys: ['gardner-event-rsvp'] }), ['gardner-event-rsvp']);
  assert.throws(() => journeySelection({ extrachill_journeys: 'gardner-event-rsvp' }), /array/);
  assert.throws(() => journeySelection({ extrachill_journeys: [42] }), /non-empty journey ID/);
  assert.throws(() => journeySelection({ extrachill_journeys: ['a', 'a'] }), /more than once/);

  // 2. Local theme checkout path: mounts as a directory, adds a theme
  // activation workflow step (matching wordpress-multisite-e2e's own pattern).
  const withLocalTheme = await buildRecipe({ extrachill_theme_source: themeDir }, packageRoot);
  const themeMount = withLocalTheme.inputs.mounts.find((mount) => mount.metadata?.kind === 'wordpress-theme');
  assert.ok(themeMount, 'local theme checkout mounts as a directory beside the mu-plugin');
  assert.equal(themeMount.source, themeDir);
  assert.equal(withLocalTheme.inputs.extra_themes, undefined);
  assert.ok(withLocalTheme.workflow.steps.some((step) => step.metadata?.kind === 'wordpress-theme-activation'));

  // 3. Remote https zip theme source: forward-compatible inputs.extra_themes
  // (Automattic/wp-codebox#2519). No local mount, no activation step needed
  // since wp-codebox's own extra_themes activation handles it.
  const withRemoteTheme = await buildRecipe({ extrachill_theme_source: 'https://github.com/Extra-Chill/extrachill-theme/releases/latest/download/extrachill.zip' }, packageRoot);
  assert.equal(withRemoteTheme.inputs.mounts.find((mount) => mount.metadata?.kind === 'wordpress-theme'), undefined);
  assert.equal(withRemoteTheme.inputs.extra_themes.length, 1);
  assert.equal(withRemoteTheme.inputs.extra_themes[0].activate, true);
  assert.ok(!withRemoteTheme.workflow.steps.some((step) => step.metadata?.kind === 'wordpress-theme-activation'));

  // 4. Component source overrides and a release-set pin change the resolved
  // source without touching the checked-in default manifest.
  const overridden = await buildRecipe({
    extrachill_component_source_overrides: { 'extrachill-network': '/abs/local/extrachill-network' },
    extrachill_release_set: { 'extrachill-users': { ref: 'v0.42.8' } },
  }, packageRoot);
  const overriddenNetwork = overridden.inputs.extra_plugins.find((plugin) => plugin.slug === 'extrachill-network');
  assert.equal(overriddenNetwork.source, '/abs/local/extrachill-network');
  const pinnedUsers = overridden.inputs.extra_plugins.find((plugin) => plugin.slug === 'extrachill-users');
  assert.equal(pinnedUsers.source, 'https://github.com/Extra-Chill/extrachill-users/releases/download/v0.42.8/extrachill-users.zip');

  // 5. Excluded components (no public source) are not mounted by default and
  // require both the opt-in flag and an explicit override to appear.
  assert.ok(!withoutTheme.inputs.extra_plugins.some((plugin) => plugin.slug === 'intelligence'));
  const withIntelligence = await buildRecipe({
    extrachill_include_excluded_components: ['intelligence'],
    extrachill_component_source_overrides: { intelligence: '/abs/local/intelligence' },
  }, packageRoot);
  assert.ok(withIntelligence.inputs.extra_plugins.some((plugin) => plugin.slug === 'intelligence' && plugin.source === '/abs/local/intelligence'));

  // 6. Every wp.org component is pinned, and the versioned URL and hash reach
  // the recipe, so WP Codebox can serve the zip from its source cache (#2838).
  const wporg = components.plugins.filter((component) => component.source === 'wporg');
  assert.ok(wporg.length > 0);
  for (const { slug, wporgSlug, version, sha256 } of wporg) {
    assert.match(version ?? '', /^\d+(\.\d+)+$/, `${slug} is pinned to a release`);
    assert.match(sha256 ?? '', /^[a-f0-9]{64}$/, `${slug} is pinned to a hash`);
    const plugin = withoutTheme.inputs.extra_plugins.find((entry) => entry.slug === slug);
    assert.equal(plugin.source, `https://downloads.wordpress.org/plugin/${wporgSlug}.${version}.zip`);
    assert.equal(plugin.sha256, sha256, slug);
  }
  assert.ok(withoutTheme.inputs.extra_plugins.every((plugin) => Object.hasOwn(plugin, 'sha256') === wporg.some(({ slug }) => slug === plugin.slug)), 'only wp.org sources carry a hash');
  assert.throws(() => wporgZipUrl({ slug: 'x', wporgSlug: 'x' }), /x has no pinned version/);
  // An override replaces the zip, so the pinned hash must not apply to it.
  const overriddenWporg = (await buildRecipe({ extrachill_component_source_overrides: { woocommerce: '/abs/local/woocommerce.zip' } }, packageRoot))
    .inputs.extra_plugins.find((plugin) => plugin.slug === 'woocommerce');
  assert.equal(overriddenWporg.source, '/abs/local/woocommerce.zip');
  assert.ok(!Object.hasOwn(overriddenWporg, 'sha256'));

  // 6b. refresh-pins.mjs pins the stable version and the versioned zip's hash.
  {
    const stale = () => ({ plugins: [
      { slug: 'a', wporgSlug: 'a', source: 'wporg', version: '1.0', sha256: 'old' },
      { slug: 'b', wporgSlug: 'b', source: 'wporg', version: '1.0', sha256: 'old' },
      { slug: 'c', source: 'github' },
    ] });
    const wordpressOrg = async (url) => {
      if (url.startsWith('https://api.wordpress.org/')) return Response.json({ version: '2.0' });
      assert.match(url, /^https:\/\/downloads\.wordpress\.org\/plugin\/[ab]\.2\.0\.zip$/);
      return new Response('zip');
    };
    const pin = { version: '2.0', sha256: createHash('sha256').update('zip').digest('hex') };
    const all = stale();
    assert.equal((await refreshPins(all, [], wordpressOrg)).length, 2);
    assert.deepEqual(all.plugins, stale().plugins.map((plugin) => (plugin.source === 'wporg' ? { ...plugin, ...pin } : plugin)));
    assert.deepEqual(await refreshPins(all, [], wordpressOrg), [], 'a current pin does not change');
    const one = stale();
    await refreshPins(one, ['b'], wordpressOrg);
    assert.deepEqual(one.plugins.map(({ version }) => version), ['1.0', '2.0', undefined]);
    await assert.rejects(refreshPins(stale(), ['c'], wordpressOrg), /Not a WordPress\.org component.*: c/);
    await assert.rejects(refreshPins(stale(), [], async () => new Response('', { status: 502 })), /HTTP 502/);
  }

  // 6c. A failed run leaves WP Codebox's envelope for the job summary, and
  // the PHP error log its journey exported.
  {
    const bin = path.join(temporary, 'failing-wp-codebox');
    const resultFile = path.join(temporary, 'failed', 'result.json');
    const artifactRoot = path.join(temporary, 'failed', 'artifacts');
    await mkdir(artifactRoot, { recursive: true });
    const envelope = {
      success: false,
      error: { message: 'Failed to download recipe source' },
      executions: [{
        stdout: `EXTRACHILL_PHP_ERROR_LOG:${Buffer.from(JSON.stringify({ exists: true, fatals: [], log: 'logged\n' })).toString('base64')}`,
        recipeStepMetadata: { kind: 'php-error-log-export', php_log_journey: 'gardner-event-rsvp' },
      }],
    };
    await writeFile(bin, `#!/usr/bin/env node\nif (process.argv[2] === 'recipe-run') { console.log(${JSON.stringify(JSON.stringify(envelope))}); process.exitCode = 1; }\n`, { mode: 0o755 });
    const overrides = Object.fromEntries(components.plugins.filter(({ releaseTagPrefix }) => releaseTagPrefix).map(({ slug }) => [slug, `/override/${slug}`]));
    const run = spawnSync(process.execPath, [path.join(packageRoot, 'run.mjs')], {
      encoding: 'utf8',
      env: {
        ...process.env,
        HOMEBOY_WP_CODEBOX_BIN: bin,
        HOMEBOY_NETWORK_RESULT_FILE: resultFile,
        HOMEBOY_ARTIFACT_ROOT: artifactRoot,
        HOMEBOY_SETTINGS_JSON: JSON.stringify({ extrachill_component_source_overrides: overrides, extrachill_journeys: ['gardner-event-rsvp'] }),
      },
    });
    assert.notEqual(run.status, 0, 'the boot still fails');
    assert.deepEqual(JSON.parse(await readFile(resultFile, 'utf8')), envelope);
    assert.equal(await readFile(path.join(artifactRoot, 'php-errors-gardner-event-rsvp.log'), 'utf8'), 'logged\n');
  }

  // 6d. #2958: WP Codebox runs with the process-id preload, so loopback
  // children never share SQLite's lock identity with a request worker.
  {
    assert.match(codeboxEnv({}).NODE_OPTIONS, /^--import=file:.*\/compat\/unique-process-ids\.mjs$/);
    assert.match(codeboxEnv({ NODE_OPTIONS: '--max-old-space-size=4096', KEEP: '1' }).NODE_OPTIONS, /^--max-old-space-size=4096 --import=/);
    assert.equal(codeboxEnv({ KEEP: '1' }).KEEP, '1');

    const bin = path.join(temporary, 'env-wp-codebox');
    await writeFile(bin, '#!/usr/bin/env node\nconsole.log(JSON.stringify({ options: process.env.NODE_OPTIONS }));\n', { mode: 0o755 });
    const launched = spawnSync(process.execPath, ['--input-type=module', '-e', `import { runCodebox } from ${JSON.stringify(path.join(packageRoot, 'run.mjs'))}; console.log(JSON.stringify(await runCodebox([])));`], {
      encoding: 'utf8',
      env: { ...process.env, HOMEBOY_WP_CODEBOX_BIN: bin },
    });
    assert.equal(launched.status, 0, launched.stderr);
    assert.match(launched.stdout, /unique-process-ids\.mjs/, 'run.mjs starts WP Codebox with the preload');

    // A stand-in with Playground's allocator: main and worker threads each own one.
    const universal = path.join(temporary, 'node_modules/@php-wasm/universal');
    await mkdir(universal, { recursive: true });
    await writeFile(path.join(universal, 'package.json'), '{"type":"module"}');
    const allocator = `class ProcessIdAllocator {
  constructor(e = 1, r = 2 ** 31 - 1) {
    this.claimed = new Set(), this.initialId = e, this.maxId = r, this.nextId = e;
  }
  claim() {
    while (this.claimed.has(this.nextId)) this.nextId++;
    this.claimed.add(this.nextId);
    return this.nextId;
  }
}
export { ProcessIdAllocator };
`;
    const script = path.join(temporary, 'claim.mjs');
    await writeFile(script, `import { Worker, isMainThread, parentPort } from 'node:worker_threads';
import { ProcessIdAllocator } from '@php-wasm/universal/index.js';
const pids = new ProcessIdAllocator();
const claimed = [pids.claim(), pids.claim()];
if (isMainThread) {
  for (let i = 0; i < 2; i++) claimed.push(...await new Promise((resolve) => new Worker(new URL(import.meta.url)).once('message', resolve)));
  console.log(JSON.stringify(claimed));
} else {
  parentPort.postMessage(claimed);
}
`);
    const claim = (env) => spawnSync(process.execPath, [script], { encoding: 'utf8', env });
    await writeFile(path.join(universal, 'index.js'), allocator);
    assert.deepEqual(JSON.parse(claim(process.env).stdout), [1, 2, 1, 2, 1, 2], 'without the preload, threads reuse ids');
    const claimed = JSON.parse(claim(codeboxEnv()).stdout);
    assert.deepEqual(claimed.slice(0, 2), [1, 2], 'request workers keep their ids');
    assert.equal(new Set(claimed).size, 6, 'every thread claims distinct ids');
    await writeFile(path.join(universal, 'index.js'), allocator.replaceAll('ProcessIdAllocator', 'Renamed'));
    const changed = claim(codeboxEnv());
    assert.notEqual(changed.status, 0);
    assert.match(changed.stderr, /review .*unique-process-ids\.mjs/, 'an unknown allocator stops the run');
  }

  // 7. Every browser-probe step targets a real declared site domain and
  // blocks all other network egress.
  const probes = withoutTheme.workflow.steps.filter((step) => step.metadata?.kind === 'extrachill-network-baseline-page-load');
  assert.equal(probes.length, topology.sites.length);
  for (const site of topology.sites) {
    const probe = probes.find((step) => step.metadata.domain === site.domain);
    assert.ok(probe, `missing baseline browser probe for ${site.domain}`);
    assert.ok(probe.args.includes(`route-host=${site.domain}`));
    assert.ok(probe.args.includes('network-policy=block'));
  }

  // 8. Journey contract: selecting a journey appends seed -> steps -> grade
  // after the baseline, merges its runtimeEnv, and stamps every step.
  const withJourney = await buildRecipe({ extrachill_journeys: ['gardner-event-rsvp'] }, packageRoot);
  const journeyMeta = withJourney.metadata?.extrachillJourneys;
  assert.deepEqual(journeyMeta, [{ id: 'gardner-event-rsvp', persona: 'extra-chill-users/chris-gardner', sites: ['events.extrachill.com', 'extrachill.com'] }]);
  assert.equal(withJourney.inputs.runtimeEnv?.WP_AGENT_RUNTIME, '1', 'journey runtimeEnv merges into the recipe inputs');
  assert.equal(withoutTheme.inputs.runtimeEnv, undefined, 'no runtimeEnv when no journey is selected');

  const kinds = withJourney.workflow.steps.map((step) => step.metadata?.kind ?? 'baseline');
  const firstJourneyIndex = kinds.indexOf('journey-seed');
  assert.ok(firstJourneyIndex > 0, 'journey seed step exists');
  assert.equal(kinds[kinds.indexOf('extrachill-network-assertion')], 'extrachill-network-assertion');
  assert.ok(firstJourneyIndex > kinds.indexOf('extrachill-network-assertion'), 'journeys run after activation and the per-site assertion');
  assert.ok(!kinds.includes('extrachill-network-baseline-page-load'), 'journey runs skip the gate-only homepage probes');
  assert.ok(!kinds.some((kind) => kind.startsWith('extrachill-network-gate-') || kind === 'extrachill-network-deep-page-load'), 'journey runs skip the gate fixture, deep probes and fatal scan');
  assert.deepEqual(
    withJourney.inputs.mounts.filter((mount) => mount.metadata?.kind?.startsWith('extrachill-network-gate-')),
    withoutTheme.inputs.mounts.filter((mount) => mount.metadata?.kind === 'extrachill-network-gate-php-error-log'),
    'journey runs mount the gate\'s PHP error log mu-plugin and nothing else of the gate',
  );
  const gradeIndex = kinds.lastIndexOf('journey-grade');
  assert.ok(gradeIndex > firstJourneyIndex, 'grade runs after the journey steps');
  for (let i = firstJourneyIndex + 1; i < gradeIndex; ++i) {
    assert.equal(withJourney.workflow.steps[i].metadata.journey, 'gardner-event-rsvp', `step ${i} belongs to the journey`);
  }
  // The PHP error log is emptied before the seed and exported after the grade.
  // Its steps never stop the run, and carry no `journey`, so the workflow's
  // crash rule ignores them.
  assert.equal(kinds.indexOf('php-error-log-reset'), firstJourneyIndex - (kinds.includes('journey-seed-cache-purge') ? 2 : 1), 'the log starts empty for the journey');
  assert.equal(kinds.indexOf('php-error-log-export'), gradeIndex + 1, 'the log is exported after the grade');
  for (const mode of ['reset', 'export']) {
    const step = withJourney.workflow.steps[kinds.indexOf(`php-error-log-${mode}`)];
    assert.equal(step.allowFailure, true);
    assert.deepEqual(step.metadata, { kind: `php-error-log-${mode}`, php_log_journey: 'gardner-event-rsvp' });
    assert.ok(step.args.includes('bootstrap=none'), 'the log is readable when WordPress does not load');
  }
  assert.ok(!withoutTheme.workflow.steps.some((step) => step.metadata?.kind?.startsWith('php-error-log-')), 'the gate keeps its own reset and scan');
  const captures = withJourney.workflow.steps.filter((step) => step.metadata?.journey && step.command.startsWith('wordpress.browser-'))
    .map((step) => step.args.filter((arg) => arg.startsWith('capture=')));
  for (const capture of captures) {
    assert.equal(capture.length, 1);
    const captured = capture[0].slice('capture='.length).split(',');
    assert.ok(captured.includes('network') && captured.includes('console'), 'every browser step records its network and console logs');
  }
  // Journey isolation: every journey step may fail without stopping the
  // recipe; baseline steps (activation, assertion, page probes) stay fatal.
  for (const step of withJourney.workflow.steps) {
    if (step.metadata?.journey) {
      assert.equal(step.allowFailure, true, `journey step ${step.metadata.kind} must be isolated (allowFailure)`);
    }
  }
  assert.equal(withJourney.workflow.steps.find((step) => step.metadata?.kind === 'extrachill-network-assertion')?.allowFailure, undefined, 'baseline assertion stays fatal');

  const seedStep = withJourney.workflow.steps[firstJourneyIndex];
  assert.equal(seedStep.command, 'wordpress.run-php');
  assert.match(seedStep.args[0], /^code-file=/, 'seed runs a code-file from the journey directory');
  const gradeStep = withJourney.workflow.steps[gradeIndex];
  assert.equal(gradeStep.command, 'wordpress.run-php');
  assert.match(gradeStep.args[0], /^code-file=/);

  // 8b. Journey browser steps are domain-scoped: absolute URLs on declared
  // sites, route-host/allow-host within the journey's sites, no egress leaks.
  const journeyBrowserSteps = withJourney.workflow.steps.filter((step) => step.metadata?.kind === 'journey-browser-step');
  assert.ok(journeyBrowserSteps.length >= 5, 'the gardner-event-rsvp journey ships multiple browser steps');
  for (const step of journeyBrowserSteps) {
    const urlArg = step.args.find((arg) => arg.startsWith('url='));
    assert.ok(urlArg, 'journey browser step carries an absolute url');
    const host = new URL(urlArg.slice('url='.length)).host;
    assert.ok(['events.extrachill.com', 'extrachill.com'].includes(host), `journey step targets declared site, got ${host}`);
    assert.ok(step.args.some((arg) => arg === `route-host=${host}`), 'journey step pins route-host to the url host');
    assert.ok(step.args.includes('network-policy=block'), 'journey step blocks other network egress');
  }

  // 8c. Unknown journeys, foreign domains, and missing persona files fail loudly.
  await assert.rejects(
    () => buildRecipe({ extrachill_journeys: ['nope'] }, packageRoot),
    /Unknown extrachill_journeys entry 'nope'/,
  );

  const doc = (overrides = {}) => ({
    schema: 'extrachill-network/journey/v1',
    id: 'gardner-event-rsvp',
    sites: ['events.extrachill.com'],
    persona: { file: 'gardner.v2.json' },
    steps: [{ command: 'wordpress.browser-actions', args: ['url=http://events.extrachill.com/', 'route-host=events.extrachill.com'] }],
    ...overrides,
  });
  await assert.rejects(validateJourneyDocument(doc({ schema: 'other/v1' }), 'gardner-event-rsvp', topology), /must declare schema/);
  await assert.rejects(validateJourneyDocument(doc({ id: 'other' }), 'gardner-event-rsvp', topology), /must match the directory name/);
  await assert.rejects(validateJourneyDocument(doc({ sites: [] }), 'gardner-event-rsvp', topology), /non-empty "sites"/);
  await assert.rejects(validateJourneyDocument(doc({ sites: ['nonexistent.example'] }), 'gardner-event-rsvp', topology), /never by blog ID/);
  await assert.rejects(validateJourneyDocument(doc(), 'gardner-event-rsvp', topology, async () => false), /missing from rigs\/extrachill-network\/personas\//);
  await assert.rejects(validateJourneyDocument(doc({ grade: { codeFile: 'grade.php' } }), 'gardner-event-rsvp', topology, async () => true, async () => false), /grade\.php' does not exist/);
  await assert.rejects(validateJourneyDocument(doc({ steps: [{ command: 'wordpress.browser-actions', args: ['url=/events/x'] }] }), 'gardner-event-rsvp', topology), /non-absolute url/);
  await assert.rejects(validateJourneyDocument(doc({ steps: [{ command: 'wordpress.browser-actions', args: ['url=http://artist.extrachill.com/'] }] }), 'gardner-event-rsvp', topology), /outside the journey's declared sites/);
  await assert.rejects(validateJourneyDocument(doc({ steps: [{ command: 'wordpress.browser-actions', args: ['url=http://events.extrachill.com/', 'route-host=extrachill.com'] }] }), 'gardner-event-rsvp', topology), /route-host/);

  // Repeatable allow-host/route-host (a journey step driving a real
  // cross-site flow, e.g. a browser-handoff redirect, legitimately declares
  // more than one host): every declared host is checked, not just the first.
  const multiHostDoc = {
    schema: 'extrachill-network/journey/v1',
    id: 'gardner-event-rsvp',
    sites: ['events.extrachill.com', 'extrachill.com'],
    steps: [{ command: 'wordpress.browser-actions', args: ['url=http://events.extrachill.com/', 'route-host=events.extrachill.com', 'allow-host=events.extrachill.com', 'allow-host=extrachill.com'] }],
  };
  await validateJourneyDocument(multiHostDoc, 'gardner-event-rsvp', topology);
  await assert.rejects(
    validateJourneyDocument({ ...multiHostDoc, steps: [{ ...multiHostDoc.steps[0], args: [...multiHostDoc.steps[0].args, 'allow-host=outside.example'] }] }, 'gardner-event-rsvp', topology),
    /allow-host to 'outside\.example'/,
  );
  await assert.rejects(validateJourneyDocument(doc({ steps: [{ command: 'wordpress.browser-actions', metadata: { kind: 'baseline' }, args: [] }] }), 'gardner-event-rsvp', topology), /reserved metadata kind/);

  const demoDoc = doc({ demo: { video: { viewport: '390x844', size: '390x844', output: { width: 390, height: 844, fps: 30 } }, presentation: {}, theme: 'extra-chill.json', steps: [] } });
  await validateJourneyDocument(demoDoc, 'gardner-event-rsvp', topology);
  await assert.rejects(validateJourneyDocument({ ...demoDoc, demo: { ...demoDoc.demo, video: { viewport: 'phone' } } }, 'gardner-event-rsvp', topology), /viewport must be WxH/);
  await assert.rejects(validateJourneyDocument({ ...demoDoc, demo: { ...demoDoc.demo, theme: 'missing.json' } }, 'gardner-event-rsvp', topology), /unknown demo theme/);
  await assert.rejects(validateJourneyDocument({ ...demoDoc, demo: { ...demoDoc.demo, video: { ...demoDoc.demo.video, maxSeconds: 0 } } }, 'gardner-event-rsvp', topology), /maxSeconds/);
  const homepageDemo = JSON.parse(await readFile(path.join(packageRoot, 'journeys', 'calendar-going-share', 'journey.json'), 'utf8'));
  assert.ok(homepageDemo.demo.video.maxSeconds <= 59, 'calendar demo is capped under one minute');
  const recorded = [
    { kind: 'navigate', videoOffsetMs: { startMs: 0, endMs: 5000 } },
    { kind: 'annotate', videoOffsetMs: { startMs: 5000, endMs: 5010 } },
    { kind: 'waitFor', waitFor: 'duration', videoOffsetMs: { startMs: 5010, endMs: 7010 } },
    { kind: 'click', videoOffsetMs: { startMs: 7010, endMs: 26000 } },
    { kind: 'waitFor', waitFor: 'duration', videoOffsetMs: { startMs: 26000, endMs: 26900 } },
    { kind: 'waitFor', waitFor: 'load', videoOffsetMs: { startMs: 26900, endMs: 48000 } },
    { kind: 'click', videoOffsetMs: { startMs: 48000, endMs: 49000 } },
    { kind: 'expect', videoOffsetMs: { startMs: 49000, endMs: 49100 } },
  ];
  const cuts = demoLoadCuts(recorded, 600);
  assert.deepEqual(cuts, [[0, 5600], [7610, 26000], [26900, 48000]], 'the recorder lead-in through the first loaded frame is cut, as are later loads; authored waits and in-page clicks are kept');
  assert.equal(demoTrimmedTime(49100, cuts), 49100 - 5600 - 18390 - 21100);
  assert.equal(demoTrimmedTime(3000, cuts), 0, 'a time inside the initial lead-in maps to the clean opening frame');
  assert.equal(demoTrimmedTime(6000, cuts), 400, 'marker/still timestamps shift by the removed lead-in');
  assert.match(demoEncodeArgs('in.webm', 'out.mp4', { video: { viewport: '540x960' } }, [[600, 5000]])[6], /^select='not\(between\(t,0\.600,5\.000\)\)',setpts=N\/FRAME_RATE\/TB,format=yuv420p$/);
  assert.deepEqual(demoLoadCuts([{ kind: 'annotate', videoOffsetMs: { startMs: 2500, endMs: 2510 } }]), [[0, 2500]], 'lead-in before the first step is cut');
  {
    const clickNav = [
      { kind: 'navigate', videoOffsetMs: { startMs: 0, endMs: 100 } },
      { kind: 'click', videoOffsetMs: { startMs: 4000, endMs: 6000 } },
      { kind: 'waitFor', waitFor: 'load', videoOffsetMs: { startMs: 6000, endMs: 6200 } },
    ];
    const lead = demoClickLeadMs({ motion: { moveDurationMs: 600 }, clickFeedback: { enabled: true } });
    assert.equal(lead, 850, 'click lead covers the cursor glide plus click feedback');
    assert.deepEqual(demoLoadCuts(clickNav, 500, lead), [[0, 600], [5350, 6200]], 'a navigating click keeps its cursor glide and feedback before the load is cut');
    assert.deepEqual(demoLoadCuts(clickNav, 500), [[0, 600], [4500, 6200]], 'without presentation timing the old cut is unchanged');
    assert.equal(demoClickLeadMs(undefined), 250);
  }
  assert.match(homepageDemo.steps[0].args.find((arg) => arg.startsWith('url=')), /^url=http:\/\/extrachill\.com\/$/, 'calendar demo starts on the homepage');
  await assert.rejects(validateJourneyDocument({ ...demoDoc, demo: { ...demoDoc.demo, environment: { colorScheme: 'sepia' } } }, 'gardner-event-rsvp', topology), /colorScheme/);
  await assert.rejects(validateJourneyDocument({ ...demoDoc, demo: { ...demoDoc.demo, cover: { marker: 'missing' } } }, 'gardner-event-rsvp', topology), /cover.marker/);
  await assert.rejects(validateJourneyDocument({ ...demoDoc, steps: [{ marker: 'known' }], demo: { ...demoDoc.demo, steps: [{ after: 'missing' }] } }, 'gardner-event-rsvp', topology), /unknown markers/);
  const theme = { accentColor: '#53940b' };
  assert.deepEqual(assembleDemoArgs(demoDoc.demo, theme), ['capture=steps,console,errors,network,screenshot,video', 'viewport=390x844', 'video-size=390x844', 'presentation-json={}', 'annotation-theme-json={"accentColor":"#53940b"}', 'is-mobile=true', 'has-touch=true']);
  assert.ok(assembleDemoArgs({ ...demoDoc.demo, environment: { colorScheme: 'dark' } }).includes('browser-environment-json={"colorScheme":"dark"}'));
  const pacingInput = JSON.stringify([{ kind: 'navigate' }, { kind: 'annotate', shape: 'caption' }, { kind: 'click' }]);
  assert.deepEqual(JSON.parse(paceDemoSteps(pacingInput, { settleMs: 1800, minCaptionMs: 2500 })), [{ kind: 'navigate' }, { kind: 'waitFor', waitFor: 'duration', duration: '1800ms' }, { kind: 'annotate', shape: 'caption' }, { kind: 'waitFor', waitFor: 'duration', duration: '2500ms' }, { kind: 'click' }, { kind: 'waitFor', waitFor: 'duration', duration: '1800ms' }]);
  assert.equal(paceDemoSteps(pacingInput), pacingInput);
  assert.ok(!assembleDemoArgs({ ...demoDoc.demo, video: { viewport: '1280x720' } }).includes('is-mobile=true'));
  assert.deepEqual(demoEncodeArgs('in.webm', 'out.mp4', { video: { viewport: '540x960', output: { width: 1080, height: 1920, fps: 30 } } }).slice(5, 7), ['-vf', 'scale=1080:1920:flags=lanczos,fps=30,format=yuv420p']);
  const demoJourney = JSON.parse(await readFile(path.join(packageRoot, 'journeys', 'calendar-going-share', 'journey.json'), 'utf8'));
  assert.ok(journeyMarkers(demoJourney).includes('going'), 'calendar-going-share must mark its Going step');
  assert.ok(journeyMarkers(demoJourney).includes(demoJourney.demo.cover.marker), 'cover marker exists in the journey');
  const calendarSeed = await readFile(path.join(packageRoot, 'journeys', 'calendar-going-share', 'seed.php'), 'utf8');
  const calendarGrade = await readFile(path.join(packageRoot, 'journeys', 'calendar-going-share', 'grade.php'), 'utf8');
  const featuredSlug = calendarSeed.match(/array\( '(channel-bluff-[^']+)'/)[1];
  assert.ok(calendarGrade.includes(`'${featuredSlug}'`), 'journey featured slug matches its grade');
  const shippedTheme = JSON.parse(await readFile(path.join(packageRoot, 'demo-themes', 'extra-chill.json'), 'utf8'));
  for (const key of ['accentColor', 'textColor', 'background', 'fontFamily']) assert.ok(key in shippedTheme, `extra-chill theme declares ${key}`);
  const demoRecipe = await buildRecipe({ extrachill_journeys: ['calendar-going-share'], extrachill_demo: true }, packageRoot);
  assert.ok(demoRecipe.workflow.steps.some((step) => step.metadata?.journey === 'calendar-going-share' && step.args?.includes('viewport=540x960') && step.args?.some((arg) => arg.startsWith('annotation-theme-json={'))));
  const calendarRegression = await buildRecipe({ extrachill_journeys: ['calendar-going-share'] }, packageRoot);
  const calendarDemoBrowser = demoRecipe.workflow.steps.find((step) => step.metadata?.kind === 'journey-browser-step' && step.metadata?.journey === 'calendar-going-share');
  const calendarRegressionBrowser = calendarRegression.workflow.steps.find((step) => step.metadata?.kind === 'journey-browser-step' && step.metadata?.journey === 'calendar-going-share');
  assert.ok(calendarDemoBrowser.args.includes('browser-environment-json={"colorScheme":"dark"}'));
  assert.ok(!calendarRegressionBrowser.args.some((arg) => arg.startsWith('browser-environment-json=')));
  assert.equal(calendarRegressionBrowser.args.find((arg) => arg.startsWith('steps-json=')), demoJourney.steps[0].args.find((arg) => arg.startsWith('steps-json=')), 'regression steps remain unpaced');
  await assert.rejects(buildRecipe({ extrachill_journeys: ['gardner-event-rsvp'], extrachill_demo: true }, packageRoot), /has no demo contract/);
  const allowedRecipeStepKeys = new Set(['command', 'args', 'metadata', 'allowFailure', 'timeoutMs', 'env', 'code', 'codeFile', 'parallelGroup']);
  for (const step of demoRecipe.workflow.steps) {
    for (const key of Object.keys(step)) assert.ok(allowedRecipeStepKeys.has(key), `recipe step key '${key}' would fail the WP Codebox recipe schema`);
  }

  // Link Page setup must use the deliberate, nonce-checked UI action, not
  // assume create-artist provisioned a page (artist-platform#257).
  for (const [journeyId, setupIds] of [
    ['musician-link-page-onboarding', ['join-link-live-signup', 'musician-creates-artist-profile']],
    ['returning-artist-link-page', ['setup-first-session']],
  ]) {
    const journey = JSON.parse(await readFile(path.join(packageRoot, 'journeys', journeyId, 'journey.json'), 'utf8'));
    await validateJourneyDocument(journey, journeyId, topology);
    for (const setupId of setupIds) {
      const setup = journey.steps.find((step) => step.metadata.step === setupId);
      const actions = JSON.parse(setup.args.find((arg) => arg.startsWith('steps-json=')).slice('steps-json='.length));
      const artist = actions.findIndex((action) => action.kind === 'click' && action.selector.includes('Create Artist Profile'));
      const prompt = actions.findIndex((action) => action.kind === 'waitFor' && action.selector === '[data-link-page-setup-state="create"]');
      const cta = actions.findIndex((action) => action.kind === 'click' && action.selector === '[data-link-page-setup-state="create"] button[type="submit"]');
      const editor = actions.findIndex((action) => action.kind === 'waitFor' && action.selector === '.ec-editor');
      assert.ok(artist >= 0 && artist < prompt && prompt < cta && cta < editor, `${journeyId}/${setupId}: create artist -> prompt -> CTA -> editor`);
    }
  }
  const musicianGrade = await readFile(path.join(packageRoot, 'journeys/musician-link-page-onboarding/grade.php'), 'utf8');
  assert.ok(!musicianGrade.includes("'create-artist-provisions-link-page'"));
  assert.ok(musicianGrade.includes("'link-page-created-only-after-cta'"));

  const ticketNight = await buildRecipe({ extrachill_journeys: ['ticket-night'] }, packageRoot);
  const ticketSteps = ticketNight.workflow.steps.filter((step) => step.metadata?.journey === 'ticket-night');
  const ticketSeed = ticketSteps.findIndex((step) => step.metadata.kind === 'journey-seed');
  const ticketBrowser = ticketSteps.findIndex((step) => step.metadata.kind === 'journey-browser-step');
  assert.ok(ticketSeed >= 0 && ticketSeed < ticketBrowser, 'ticket-night seeds before opening the browser');
  assert.equal(ticketSteps.at(-1).metadata.kind, 'journey-grade');
  for (const id of ['seller-setup', 'anonymous-phone-checkout', 'complete-and-replay', 'checkout-admission', 'venue-refunds-and-cancellation', 'my-account-tickets']) {
    assert.ok(ticketSteps.some((step) => step.command === 'wordpress.browser-actions' && step.metadata.step === id), `ticket-night includes ${id}`);
  }

  const artistShow = await buildRecipe({ extrachill_journeys: ['artist-sells-own-show'] }, packageRoot);
  const artistSteps = artistShow.workflow.steps.filter((step) => step.metadata?.journey === 'artist-sells-own-show');
  assert.deepEqual(artistSteps.filter((step) => step.command === 'wordpress.browser-actions').map((step) => step.metadata.step), ['artist-onboards-and-submits', 'seller-picker-control', 'fan-opens-public-link-page', 'staff-publishes-show', 'artist-sets-up-tickets', 'artist-lists-show-on-link-page', 'fan-discovers-and-buys', 'artist-sees-sales-and-door', 'artist-invites-bandmate', 'bandmate-joins']);
  // Only the editorial reviewer is signed in by the rig; every artist, fan and bandmate step signs in or stays anonymous through the UI.
  for (const step of artistSteps.filter((s) => s.command === 'wordpress.browser-actions' && !['seller-picker-control', 'staff-publishes-show'].includes(s.metadata.step))) {
    assert.ok(!step.args.some((arg) => arg.startsWith('auth=')), `${step.metadata.step} must not use rig authentication`);
  }
  assert.ok(artistSteps.find((step) => step.metadata.step === 'staff-publishes-show').args.includes('auth-user-id=26041'));
  assert.ok(artistSteps.some((step) => step.metadata.step === 'fan-opens-public-link-page' && step.args.includes('viewport=390x844')));
  const personaStep = artistSteps.find((step) => step.metadata.step === 'artist-onboards-and-submits');
  assert.ok(!personaStep.args.some((arg) => arg.startsWith('auth=')), 'the new artist must sign up through the UI');
  assert.ok(artistSteps.findIndex((step) => step.metadata.kind === 'journey-seed') < artistSteps.indexOf(personaStep));
  assert.equal(artistSteps.at(-1).metadata.kind, 'journey-grade');

  const ticketWeb = await buildRecipe({ extrachill_journeys: ['ticket-night', 'ticket-web'] }, packageRoot);
  const webSteps = ticketWeb.workflow.steps.filter((step) => step.metadata?.journey === 'ticket-web');
  const webSeed = webSteps.findIndex((step) => step.metadata.kind === 'journey-seed');
  const webBrowser = webSteps.findIndex((step) => step.metadata.step === 'initial-event');
  assert.ok(webSeed >= 0 && webSeed < webBrowser, 'ticket-web seeds before opening the browser');
  assert.equal(webSteps.at(-1).metadata.kind, 'journey-grade');
  const webIds = webSteps.map((step) => step.metadata.step);
  for (const phase of ['initial', 'repriced', 'sold-out', 'cancelled']) {
    for (const surface of ['event', 'calendar', 'city', 'venue', 'artist', 'link', 'near', 'machine']) {
      assert.ok(webIds.includes(`${phase}-${surface}`), `ticket-web includes ${phase}-${surface}`);
    }
  }
  const cancelActions = JSON.parse(webSteps.find((step) => step.metadata.step === 'seller-cancels').args.find((arg) => arg.startsWith('steps-json=')).slice('steps-json='.length));
  const cancelClick = cancelActions.findIndex((action) => action.kind === 'click' && action.selector.includes('Show cancelled? Refund everyone'));
  const cancelEvidence = cancelActions.findIndex((action) => action.kind === 'evaluate' && action.expression.includes('label:"cancel"'));
  assert.ok(cancelClick > 0 && cancelEvidence > cancelClick);
  assert.ok(cancelActions.slice(0, cancelClick).some((action) => action.kind === 'waitFor' && action.selector?.includes('data-sales-totals') && action.selector.includes('Payouts are ready')), 'the initial Shop read settles before the cancel click');
  assert.ok(cancelActions.slice(0, cancelClick).some((action) => action.kind === 'evaluate' && action.expression.includes("url.includes('/shop/tickets/finances')")), 'the cancel step tracks the one Shop read the Tickets tab makes');
  assert.ok(cancelActions.slice(cancelClick + 1, cancelEvidence).some((action) => action.kind === 'waitFor' && action.selector?.includes('[role="status"]') && action.selector.includes('[role="alert"]')), 'the cancel result is rendered before evidence is written');
  assert.ok(cancelActions.every((action) => action.waitFor !== 'duration'), 'no fixed cancellation sleeps');
  assert.ok(webIds.indexOf('seller-cancels') < webIds.indexOf('cancelled-event') && webIds.indexOf('cancelled-machine') < webIds.indexOf('stripe-after-cancel'));
  assert.equal(ticketWeb.inputs.mounts.filter((mount) => mount.source === path.join(packageRoot, 'journeys/ticket-night/stripe.php')).length, 1, 'shared Stripe fake is mounted exactly once');

  // extrachill#3219: the rig has no cron, so both journeys that read an artist
  // profile's Shows section mount one fixture that runs the queued drain.
  const drainFixture = path.join(packageRoot, 'journeys/ticket-night/owner-projections.php');
  for (const ids of [['ticket-web'], ['artist-sells-own-show'], ['ticket-web', 'artist-sells-own-show']]) {
    const { inputs } = await buildRecipe({ extrachill_journeys: ids }, packageRoot);
    assert.equal(inputs.mounts.filter((mount) => mount.source === drainFixture && mount.target.includes('/mu-plugins/')).length, 1, `${ids.join(' + ')} mounts the projection drain once`);
  }
  // Run its shutdown callback against stand-ins for WordPress: blog 7 is Events.
  const drain = ({ blog = 7, nested = false, seeded = true, due = true, taken = false }) => {
    const run = spawnSync('php', ['-r', `
$c = json_decode( $argv[1], true ); $log = array(); $user = 5; $hooks = array(); $blogs = array( $c['blog'] );
define( 'ABSPATH', '/' ); define( 'EC_OWNER_PROJECTION_DRAIN_HOOK', 'ec_drain_owner_projections' );
if ( $c['nested'] ) { define( 'EC_RIG_LOOPBACK_DEPTH', 1 ); }
function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function get_site_option( $name ) { return $GLOBALS['c']['seeded'] && 'ticket_web_fixture' === $name; }
function ec_get_blog_id( $key ) { return 'events' === $key ? 7 : 0; }
function get_current_blog_id() { return end( $GLOBALS['blogs'] ); }
function switch_to_blog( $id ) { $GLOBALS['blogs'][] = $id; }
function restore_current_blog() { array_pop( $GLOBALS['blogs'] ); }
function wp_cache_flush_runtime() {}
function wp_next_scheduled( $hook ) { return 7 !== get_current_blog_id() ? false : time() + ( $GLOBALS['c']['due'] ? 0 : 60 ); }
function wp_unschedule_event( $time, $hook ) { $GLOBALS['log'][] = "clear $hook"; return ! $GLOBALS['c']['taken']; }
function get_current_user_id() { return $GLOBALS['user']; }
function wp_set_current_user( $id ) { $GLOBALS['user'] = $id; }
function do_action( $hook ) { $GLOBALS['log'][] = "fire $hook on " . get_current_blog_id() . ' as ' . get_current_user_id(); }
function get_site( $id ) { return (object) array( 'domain' => "blog-$id" ); }
function wp_remote_get( $url, $args ) { $GLOBALS['log'][] = "$url at " . $args['headers']['Host']; return 200; }
function wp_remote_retrieve_response_code( $response ) { return $response; }
require $argv[2];
$hooks['shutdown']();
echo json_encode( array( 'log' => $log, 'user' => $user, 'blogs' => $blogs ) );`, '--', JSON.stringify({ blog, nested, seeded, due, taken }), drainFixture], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stderr || run.stdout);
    const { log, user, blogs } = JSON.parse(run.stdout);
    assert.equal(user, 5, 'the browser user is restored');
    assert.deepEqual(blogs, [blog], 'the site is restored');
    return log;
  };
  const fired = ['clear ec_drain_owner_projections', 'fire ec_drain_owner_projections on 7 as 0'];
  assert.deepEqual(drain({}), fired, 'an Events request clears the event, then fires its hook anonymously');
  assert.deepEqual(drain({ nested: true }), fired, 'so does a nested Events request, such as a sale from Shop');
  assert.deepEqual(drain({ blog: 4 }), ['http://127.0.0.1/wp-json/ec-rig/v1/owner-projections at blog-7'], 'another site hands the event to an Events request');
  assert.deepEqual(drain({ blog: 4, nested: true }), [], 'a nested request elsewhere leaves it to the request waiting on it');
  assert.deepEqual(drain({ taken: true }), fired.slice(0, 1), 'an event another request took is not run twice');
  assert.deepEqual(drain({ due: false }), []);
  assert.deepEqual(drain({ seeded: false }), [], 'nothing runs without a journey fixture');

  const fan = await buildRecipe({ extrachill_journeys: ['ticket-night', 'fan-buys-tickets'] }, packageRoot);
  const fanSteps = fan.workflow.steps.filter((step) => step.metadata?.journey === 'fan-buys-tickets');
  assert.equal(fanSteps.filter((step) => step.metadata.kind === 'journey-seed').length, 1);
  assert.equal(fanSteps.at(-1).metadata.kind, 'journey-grade');
  for (const id of ['discover-calendar', 'discover-venue', 'discover-artist', 'validation', 'pay-and-refresh', 'open-mailed-pass', 'cancel-and-retry', 'expiry', 'show-sold', 'show-past', 'show-cancelled', 'desktop-signup']) {
    const step = fanSteps.find((entry) => entry.metadata.step === id);
    assert.equal(step?.command, 'wordpress.browser-actions', `fan-buys-tickets includes ${id}`);
    assert.ok(step.args.includes('network-policy=block') && !step.args.some((arg) => arg.startsWith('auth=')));
  }
  for (const file of ['stripe.php', 'loopback.php']) {
    assert.equal(fan.inputs.mounts.filter((mount) => mount.source?.endsWith(`/journeys/ticket-night/${file}`)).length, 1);
  }

  const venueSelling = await buildRecipe({ extrachill_journeys: ['venue-starts-selling'] }, packageRoot);
  const sellingSteps = venueSelling.workflow.steps.filter((step) => step.metadata?.journey === 'venue-starts-selling');
  assert.ok(sellingSteps.findIndex((step) => step.metadata.kind === 'journey-seed') >= 0);
  assert.ok(sellingSteps.findIndex((step) => step.metadata.kind === 'journey-seed') < sellingSteps.findIndex((step) => step.command === 'wordpress.browser-actions'));
  assert.equal(sellingSteps.at(-1).metadata.kind, 'journey-grade');
  for (const id of ['register-and-claim', 'connect-payouts', 'door-buyer-pays', 'member-denied-finances', 'phone-check-in', 'refund-other-buyer']) {
    const step = sellingSteps.find((candidate) => candidate.metadata.step === id);
    assert.equal(step?.command, 'wordpress.browser-actions', `venue-starts-selling includes ${id}`);
    if (id !== 'member-denied-finances') assert.ok(!step.args.some((arg) => arg.startsWith('auth=')), `${id} uses the public UI`);
  }
  const signupAndClaim = sellingSteps.find((step) => step.metadata.step === 'register-and-claim');
  const claimActions = JSON.parse(signupAndClaim.args.find((arg) => arg.startsWith('steps-json=')).slice('steps-json='.length));
  const archive = claimActions.findIndex((action) => action.kind === 'navigate' && action.url.endsWith('/venue/signal-room-fixture/'));
  assert.ok(archive >= 0, 'claim starts from the venue archive');
  const entry = claimActions.findIndex((action, index) => index > archive && action.kind === 'click');
  assert.deepEqual(claimActions[entry], { kind: 'click', selector: '[data-venue-workspace-action] a' }, 'click the always-visible archive CTA directly');
  assert.equal(claimActions[entry + 1]?.kind, 'waitFor');
  assert.equal(claimActions[entry + 1]?.selector, '#venue-claim-select', 'wait for the claimant form, not the staff queue');

  const sellingMounts = venueSelling.inputs.mounts.filter((mount) => mount.metadata?.journey === 'venue-starts-selling');
  assert.ok(sellingMounts.some((mount) => mount.source.endsWith('/ticket-night/stripe.php') && mount.mode === 'readonly'));

  // 8d. fixtureMuPlugins: journey-owned files mount into mu-plugins/ under a
  // journey-namespaced target, generically -- the rig never inspects their
  // content -- and a missing file fails validation loudly.
  await assert.rejects(
    validateJourneyDocument(doc({ fixtureMuPlugins: ['missing.php'] }), 'gardner-event-rsvp', topology, async () => true, async () => false),
    /fixtureMuPlugins entry 'missing\.php' does not exist/,
  );
  await assert.rejects(
    validateJourneyDocument(doc({ fixtureMuPlugins: [] }), 'gardner-event-rsvp', topology),
    /fixtureMuPlugins must be a non-empty array/,
  );

  // 9. journeySeedSetting: opaque passthrough, validated shape only.
  assert.equal(journeySeedSetting({}), undefined);
  assert.equal(journeySeedSetting({ extrachill_journey_seed: 'campaign-001' }), 'campaign-001');
  assert.throws(() => journeySeedSetting({ extrachill_journey_seed: '' }), /non-empty string/);
  assert.throws(() => journeySeedSetting({ extrachill_journey_seed: 42 }), /non-empty string/);

  const withSeed = await buildRecipe({ extrachill_journeys: ['gardner-event-rsvp'], extrachill_journey_seed: 'campaign-001' }, packageRoot);
  const seedStepIndex = withSeed.workflow.steps.findIndex((step) => step.metadata?.kind === 'journey-seed-setting');
  assert.ok(seedStepIndex > -1, 'a journey seed is selected passes through as one generic run-php step');
  assert.ok(seedStepIndex < withSeed.workflow.steps.findIndex((step) => step.metadata?.kind === 'journey-seed'), 'the seed-setting step runs before any journey seed step');
  assert.equal(withoutTheme.workflow.steps.some((step) => step.metadata?.kind === 'journey-seed-setting'), false, 'no journey selected means no seed-setting step');

  // 8e. allow-host (and route-host) accept a comma-separated host list, but
  // every listed host must still be a declared site -- a step may name more
  // than one declared site (a real cross-site click-through), never widen
  // beyond the journey's own sites.
  await assert.doesNotReject(
    validateJourneyDocument(
      doc({
        sites: ['events.extrachill.com', 'extrachill.com'],
        steps: [{ command: 'wordpress.browser-actions', args: ['url=http://events.extrachill.com/', 'route-host=events.extrachill.com', 'allow-host=events.extrachill.com,extrachill.com'] }],
      }),
      'gardner-event-rsvp',
      topology,
    ),
  );
  await assert.rejects(
    validateJourneyDocument(
      doc({
        sites: ['events.extrachill.com', 'extrachill.com'],
        steps: [{ command: 'wordpress.browser-actions', args: ['url=http://events.extrachill.com/', 'route-host=events.extrachill.com', 'allow-host=events.extrachill.com,artist.extrachill.com'] }],
      }),
      'gardner-event-rsvp',
      topology,
    ),
    /outside the journey's declared sites/,
  );

  // recipe-run --timeout: WP Codebox's 25m default kills the network rig
  // mid-journey, so the rig always passes its own (default 50m).
  const timeoutOf = (args) => args[args.indexOf('--timeout') + 1];
  const defaultArgs = recipeRunArgs('/tmp/recipe.json', '/tmp/artifacts', {}, { env: {} });
  assert.ok(defaultArgs.includes('--timeout'), 'recipe-run args must include --timeout');
  assert.equal(timeoutOf(defaultArgs), '50m');
  assert.deepEqual(defaultArgs.slice(0, 5), ['recipe-run', '--recipe', '/tmp/recipe.json', '--artifacts', '/tmp/artifacts']);
  assert.ok(!defaultArgs.includes('--dry-run'));
  const dryArgs = recipeRunArgs('/tmp/recipe.json', '/tmp/artifacts', {}, { dryRun: true, env: {} });
  assert.equal(dryArgs.at(-1), '--dry-run');
  assert.equal(timeoutOf(dryArgs), '50m');
  assert.equal(timeoutOf(recipeRunArgs('/r', '/a', { extrachill_recipe_timeout: '40m' }, { env: {} })), '40m');
  assert.equal(timeoutOf(recipeRunArgs('/r', '/a', { extrachill_recipe_timeout: 2400000 }, { env: {} })), '2400000');
  assert.equal(timeoutOf(recipeRunArgs('/r', '/a', { extrachill_recipe_timeout: '40m' }, { env: { HOMEBOY_WP_CODEBOX_RECIPE_TIMEOUT: '45m' } })), '45m', 'env override wins over the setting');
  assert.equal(recipeRunTimeout({}, { HOMEBOY_WP_CODEBOX_RECIPE_TIMEOUT: '' }), '50m', 'empty env override falls back');
  for (const bad of ['50 minutes', '0m', '-5m', '1h', true, '']) {
    assert.throws(() => recipeRunTimeout({ extrachill_recipe_timeout: bad }, {}), /extrachill_recipe_timeout must be a positive duration/);
  }
  assert.throws(() => recipeRunTimeout({}, { HOMEBOY_WP_CODEBOX_RECIPE_TIMEOUT: '1h' }), /HOMEBOY_WP_CODEBOX_RECIPE_TIMEOUT must be a positive duration/);

  console.log('extrachill-network rig contract ok');
} finally {
  delete process.env.HOMEBOY_ARTIFACT_ROOT;
  await rm(temporary, { recursive: true, force: true });
}

// Runtime workers: default 4, validated overrides.
{
  const { runtimeWorkers } = await import('../run.mjs');
  assert.equal(runtimeWorkers({}), 4);
  assert.equal(runtimeWorkers({ extrachill_runtime_workers: 1 }), 1);
  assert.equal(runtimeWorkers({ extrachill_runtime_workers: 'auto' }), 'auto');
  assert.throws(() => runtimeWorkers({ extrachill_runtime_workers: 0 }), /integer from 1 to 64/);
  assert.throws(() => runtimeWorkers({ extrachill_runtime_workers: '4' }), /integer from 1 to 64/);
}

// In-memory OPcache: only on PHP 8.1-8.4, where php-wasm runs it safely.
{
  const { inMemoryOpcacheInputs } = await import('../run.mjs');
  for (const version of ['8.1', '8.2', '8.3', '8.4']) {
    const entries = inMemoryOpcacheInputs(version).pluginRuntime?.php?.bootstrapIniEntries;
    assert.equal(entries?.['opcache.enable'], '1', `in-memory OPcache on PHP ${version}`);
    assert.equal(entries?.['opcache.file_cache_only'], '0', `no file-cache-only mode on PHP ${version}`);
  }
  for (const version of ['7.4', '8.0', '8.5', undefined]) {
    assert.deepEqual(inMemoryOpcacheInputs(version), {}, `wp-codebox default OPcache on PHP ${version}`);
  }
}

{
  const { applyCodeboxBinSetting } = await import('../run.mjs');
  const env = { HOMEBOY_WP_CODEBOX_BIN: '/ci/wp-codebox' };
  applyCodeboxBinSetting({}, env);
  assert.equal(env.HOMEBOY_WP_CODEBOX_BIN, '/ci/wp-codebox', 'no setting leaves the env binary alone');
  applyCodeboxBinSetting({ extrachill_wp_codebox_bin: '/lab/wp-codebox/index.js' }, env);
  assert.equal(env.HOMEBOY_WP_CODEBOX_BIN, '/lab/wp-codebox/index.js', 'setting pins the binary for the run');
  assert.throws(() => applyCodeboxBinSetting({ extrachill_wp_codebox_bin: 'relative/index.js' }, {}), /absolute path/);
}

// The journeys workflow's "Summarize journey results" step: a journey whose
// grade records no pass or finding (every check skipped) judged nothing and
// fails the run, like a journey that could not be judged at all.
{
  const { spawnSync } = await import('node:child_process');
  const repoRoot = path.dirname(path.dirname(packageRoot));
  const workflow = (await readFile(path.join(repoRoot, '.github/workflows/journeys.yml'), 'utf8')).split('\n');
  const start = workflow.findIndex((line) => line.includes("<<'NODE'"));
  const end = workflow.findIndex((line, index) => index > start && line.trim() === 'NODE');
  assert.ok(start > 0 && end > start, 'journeys.yml keeps the summary script in a NODE heredoc');
  const body = workflow.slice(start + 1, end);
  const indent = body.find((line) => line.trim())?.match(/^\s*/)[0].length ?? 0;
  const script = body.map((line) => line.slice(indent)).join('\n');
  const dir = await mkdtemp(path.join(os.tmpdir(), 'extrachill-journey-summary-'));
  const summarize = async (results) => {
    const file = path.join(dir, 'result.json');
    const stdout = `EXTRACHILL_JOURNEY_RESULT:${Buffer.from(JSON.stringify({ schema: 'extrachill-network/journey-result/fixture/v1', results })).toString('base64')}\n`;
    await writeFile(file, JSON.stringify({ executions: [{ stdout }] }));
    return spawnSync(process.execPath, ['-', file], { input: script, encoding: 'utf8' });
  };
  try {
    const allSkip = await summarize([{ id: 'a', outcome: 'skip' }, { id: 'b', outcome: 'skip' }]);
    assert.equal(allSkip.status, 1, `an all-skip grade fails the summary: ${allSkip.stderr}`);
    assert.match(allSkip.stdout, /Unjudged/);
    const empty = await summarize([]);
    assert.equal(empty.status, 1, 'a grade with no checks fails the summary');
    const judged = await summarize([{ id: 'a', outcome: 'skip' }, { id: 'b', outcome: 'pass' }]);
    assert.equal(judged.status, 0, `a grade with a pass is judged: ${judged.stderr}${judged.stdout}`);
    assert.doesNotMatch(judged.stdout, /Unjudged/);
    const finding = await summarize([{ id: 'a', outcome: 'finding' }]);
    assert.equal(finding.status, 0, 'a finding without a regressions list is judged and does not fail the summary');
  } finally {
    await rm(dir, { recursive: true, force: true });
  }
}

// A failed journey keeps its PHP error log and each failed browser step's own
// network and console log (extrachill#2916).
{
  const dir = await mkdtemp(path.join(os.tmpdir(), 'extrachill-journey-evidence-'));
  const exportLog = async (log) => {
    const file = path.join(dir, 'debug.log');
    await writeFile(file, log);
    const run = spawnSync('php', ['-r', '$ec_log_path = $argv[1]; require $argv[2];', '--', file, path.join(packageRoot, 'gate/php-error-export.php')], { encoding: 'utf8' });
    assert.equal(run.status, 0, `${run.error ?? ''}${run.stderr}`);
    const encoded = run.stdout.match(/^EXTRACHILL_PHP_ERROR_LOG:([A-Za-z0-9+/=]+)$/m)[1];
    return { stdout: run.stdout, ...JSON.parse(Buffer.from(encoded, 'base64').toString('utf8')) };
  };
  try {
    // The export groups repeated fatals and removes credentials, but keeps
    // what a diagnosis needs.
    const fatal = 'PHP Fatal error:  Uncaught Error: Call to undefined method WP_Session_Tokens::verify() in /wordpress/a.php:3';
    const secrets = {
      bearer: 'Authorization: Bearer secret-value-1',
      cookie: 'Cookie: wordpress_logged_in_abc=secret-value-2; other=secret-value-3',
      assignment: 'login failed password=secret-value-4 for user 7',
      json: 'response {"access_token":"secret-value-5","ok":true}',
      escaped: 'response {\\"refresh_token\\":\\"secret-value-6\\"}',
      dump: '    [api_key] => secret-value-7',
      url: 'GET https://user:secret-value-8@example.com/?key=secret-value-9&page=2',
      stripe: 'key sk_test_secretvalue10',
      frame: "#0 /wordpress/a.php(3): login('admin', 'secret-value-11')",
      query: "WordPress database error database is locked for query UPDATE wp_users SET user_pass = 'secret-value-12' WHERE ID = 1",
    };
    const exported = await exportLog(`${[`[01-Jan-2026 00:00:01 UTC] ${fatal}`, `[01-Jan-2026 00:00:02 UTC] ${fatal}`, ...Object.values(secrets)].join('\n')}\n`);
    assert.deepEqual(exported.fatals, [{ message: fatal, count: 2 }]);
    assert.doesNotMatch(exported.log, /secret-?value/);
    for (const kept of ['for user 7', '"ok":true', 'page=2', '/wordpress/a.php(3): login(', 'database is locked for query UPDATE wp_users']) {
      assert.ok(exported.log.includes(kept), `the export keeps: ${kept}\n${exported.log}`);
    }
    // A long log keeps its start, its end and every distinct fatal.
    const filler = `${'x'.repeat(99)}\n`.repeat(6000);
    const long = await exportLog(`first line\n${filler}${fatal}\n${filler}last line\n`);
    assert.ok(long.log.length < 260 * 1024, `the export is bounded, got ${long.log.length} bytes`);
    assert.match(long.log, /^first line\n[\s\S]*\[\.\.\. \d+ lines dropped \.\.\.\][\s\S]*\nlast line\n$/);
    assert.equal(long.fatals.length, 1);

    // Three browser steps write to one directory; the two that failed keep
    // their own logs. The fake recipe run waits for each copy, as a real step
    // takes seconds to reach its own first write.
    const artifacts = path.join(dir, 'artifacts');
    const staging = path.join(dir, 'staging');
    const browser = path.join(artifacts, 'runtime-a/files/browser');
    await mkdir(browser, { recursive: true });
    const stop = watchBrowserSteps(artifacts, staging, 5);
    const start = Date.parse('2026-01-01T00:00:00Z');
    const at = (seconds) => new Date(start + seconds * 1000).toISOString();
    for (const index of [0, 1, 2]) {
      await writeFile(path.join(browser, 'network.jsonl'), `${JSON.stringify({ status: 500 + index, method: 'POST', url: `http://events.extrachill.com/${index}` })}\n`);
      await writeFile(path.join(browser, 'console.jsonl'), `console ${index}\n`);
      await writeFile(path.join(browser, 'action-summary.json'), JSON.stringify({ startedAt: at(index * 10 + 1) }));
      for (let wait = 0; wait < 400; ++wait) {
        if ((await readdir(path.join(staging, String(start + (index * 10 + 1) * 1000))).catch(() => [])).length === 2) break;
        await new Promise((resolve) => setTimeout(resolve, 5));
      }
    }
    await stop();
    const failure = (index, step) => ({ command: 'wordpress.browser-actions', index: 40 + index, metadata: { journey: 'fixture', step }, startedAt: at(index * 10), finishedAt: at(index * 10 + 9) });
    const envelope = {
      executions: [{ stdout: exported.stdout, recipeStepMetadata: { kind: 'php-error-log-export', php_log_journey: 'fixture' } }],
      // The last failure never opened a browser, so it has no logs to keep.
      stepFailures: [failure(0, 'connect payouts'), failure(2, 'login'), failure(5, 'no-browser')],
    };
    await writeJourneyEvidence(envelope, artifacts, staging);
    assert.equal(await readFile(path.join(artifacts, 'php-errors-fixture.log'), 'utf8'), exported.log);
    assert.deepEqual((await readdir(path.join(artifacts, 'failed-browser-steps'))).sort(), ['40-fixture-connect-payouts', '42-fixture-login']);
    for (const [index, step] of [[0, '40-fixture-connect-payouts'], [2, '42-fixture-login']]) {
      assert.match(await readFile(path.join(artifacts, 'failed-browser-steps', step, 'network.jsonl'), 'utf8'), new RegExp(`"status":50${index}`));
      assert.equal(await readFile(path.join(artifacts, 'failed-browser-steps', step, 'console.jsonl'), 'utf8'), `console ${index}\n`);
    }

    // The job summary shows that evidence for a failed journey only, and the
    // log never decides the outcome.
    const workflow = await readFile(path.join(packageRoot, '../../.github/workflows/journeys.yml'), 'utf8');
    const script = workflow.match(/<<'NODE'.*\n([\s\S]*?)\n {10}NODE\n/)[1].replace(/^ {10}/gm, '');
    const summarize = async (result) => {
      const file = path.join(dir, 'result.json');
      const grade = { stdout: `EXTRACHILL_JOURNEY_RESULT:${Buffer.from(JSON.stringify(result)).toString('base64')}` };
      await writeFile(file, JSON.stringify({ ...envelope, executions: [grade, ...envelope.executions] }));
      return spawnSync(process.execPath, ['-', file], { input: script, encoding: 'utf8' });
    };
    const failed = await summarize({ results: [{ id: 'a', outcome: 'finding' }], regressions: ['a'] });
    assert.equal(failed.status, 1, failed.stderr);
    assert.ok(failed.stdout.includes(`- 2× \`${fatal.replace('  ', ' ')}\``), failed.stdout);
    assert.match(failed.stdout, /`42-fixture-login`\n {2}- 502 `POST http:\/\/events\.extrachill\.com\/2`/);
    const passed = await summarize({ results: [{ id: 'a', outcome: 'pass' }] });
    assert.equal(passed.status, 0, `a logged fatal does not fail a passing journey: ${passed.stderr}${passed.stdout}`);
    assert.doesNotMatch(passed.stdout, /PHP fatals|Failed browser steps/);
    const upload = workflow.slice(workflow.indexOf('- name: Upload journey evidence'));
    for (const file of ['failed-browser-steps/', 'php-errors-*.log']) {
      assert.ok(upload.includes(`\${{ runner.temp }}/journeys/artifacts/${file}\n`), `the artifact includes ${file}`);
    }
  } finally {
    await rm(dir, { recursive: true, force: true });
  }
}

// photo-contest-night walks the photo-first entry flow: the page upload
// button opens the entry modal, and email is only asked inside it.
{
  const journey = JSON.parse(await readFile(path.join(packageRoot, 'journeys/photo-contest-night/journey.json'), 'utf8'));
  const personas = Object.fromEntries(journey.steps.map((step) => [step.metadata.step, JSON.parse(step.args.find((arg) => arg.startsWith('steps-json=')).slice('steps-json='.length))]));
  assert.deepEqual(Object.keys(personas), ['entrant-at-venue', 'friend-voter', 'entrant-checks-in-later']);
  for (const [persona, steps] of Object.entries(personas)) {
    for (const step of steps.filter((s) => s.selector)) {
      assert.ok(!/photo-contest-form input|vote-form|placeholder="Display name"/.test(step.selector), `${persona} uses a pre-photo-first selector: ${step.selector}`);
    }
  }
  for (const persona of ['entrant-at-venue', 'entrant-checks-in-later']) {
    const steps = personas[persona];
    const tap = steps.findIndex((s) => s.kind === 'click' && /photo-contest-upload/.test(s.selector));
    const email = steps.findIndex((s) => s.kind === 'fill' && /^dialog\[open\] input\[type="email"\]$/.test(s.selector));
    assert.ok(tap >= 0 && email > tap, `${persona} taps Upload your costume photo before filling email in the modal`);
  }
}

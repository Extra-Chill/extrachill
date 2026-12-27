# extrachill-network Homeboy rig

Boots the full 11-site Extra Chill subdomain multisite network -- real
per-domain sites, every network and per-site plugin, and the shared theme --
inside a disposable WP Codebox WordPress Playground sandbox. It exists to gate
network-wide deploys (extrachill-network#223): verify the *combination* of
~30 independently-released components boots cleanly before treating a deploy
as safe, and to give any repo's CI or an agent session a way to reproduce a
cross-plugin fatal without touching production.

See [Extra-Chill/extrachill-network#223](https://github.com/Extra-Chill/extrachill-network/issues/223)
for the full spike history this rig's design is built on (domain-based
multisite topology, release-zip mounting, and the theme-remote-sourcing gap).

## What it boots

- **Topology** (`network-topology.json`): the 11 production sites as real
  `wp_insert_site()` records under `SUBDOMAIN_INSTALL`, sourced read-only from
  `wp site list` on extrachill.com. Sites are matched by **domain**, never by
  blog ID -- a fresh install assigns new sequential blog IDs, so nothing in
  this rig or a consumer's own scenarios should assume blog ID 4 is the artist
  platform, etc.
- **Components** (`components.json`): every network-active and per-site plugin
  plus the shared theme, each defaulting to its owning repository's **latest
  GitHub Release zip** (`.../releases/latest/download/<asset>.zip`) or, for
  WordPress.org-hosted third-party plugins, a pinned `downloads.wordpress.org`
  zip (see "WordPress.org plugin pins" below). A
  component released from another monorepo declares `releaseTagPrefix` (the
  Data Machine extensions use `<slug>-v`, because `releases/latest` in
  `Extra-Chill/data-machine` belongs to core); the rig pins it to the newest
  published release with that prefix, read through the GitHub API with
  `GH_TOKEN` when set. The
  per-site/network activation matrix is data read read-only from production
  (`wp plugin list --fields=name,file`), not shell.
- **Activation**: wp-codebox's own `extra_plugins[].activate` can only pick
  "network-wide" or "whatever blog is current," which cannot express a real
  11-site matrix. Every plugin mounts with `activate: false`; a single
  `wordpress.run-php` workflow step applies the exact per-site/network
  activation matrix itself, with dependency-tolerant multi-pass retries (see
  "Activation ordering" below). Activation runs with hooks **enabled**
  (`activate_plugin(..., $silent = false)`): core skips
  `register_activation_hook` callbacks entirely in silent mode, which left
  the 2026-09-23 baseline looking green while no plugin table existed
  anywhere. The rig also loads `wp-admin/includes/upgrade.php` (so `dbDelta`
  is available to callbacks the way a real admin activation provides it) and
  re-fires each network-activated plugin's activation hook per site, because
  network activation fires it only once from the current site -- per-site
  setup on the other 10 sites otherwise never runs.
- **Baseline scenario**: after activation, one assertion step compares actual
  vs. expected active plugins per site; then one `wordpress.browser-probe` per
  site asserts no console/page errors and no WordPress critical-error screen
  (`.wp-die-message`) on an anonymous page load, routed through the sandbox
  with `network-policy=block` scoped to that site's own host. (An earlier
  server-side `wp_remote_get(home_url('/'))` check was removed: the domains
  are real production hostnames and Playground resolves PHP HTTP on the real
  internet, so it measured production, not the boot. See #308.)
- **Domain-ID alignment** (generated mu-plugin): a fresh install assigns new
  sequential blog IDs, but the network plugin set routes through
  `EC_BLOG_ID_*` constants (production's IDs: events = 7, newsletter = 9,
  ...). On every boot the rig generates `ec-network-domain-ids.php` from
  `network-topology.json` and mounts it into `mu-plugins/`; it resolves each
  `EC_BLOG_ID_*` constant **by domain** against the actual sites table on
  every request, so `ec_is_events_site()` and every cross-site route built on
  `ec_get_blog_id()` target the right site. Without it, the events-site
  identity silently lands on whichever site draws blog 7 (docs, on this
  topology). This is rig infrastructure, not a product workaround; the
  upstream fix is for `ec_get_blog_id()` to resolve by domain itself.
- **Sandbox compatibility** (generated mu-plugin, extrachill-network#302):
  `ec-network-sandbox-compat.php` covers the gaps every browser journey hits.
  (1) The sandbox serves http, but the network builds production `https://`
  URLs, so the file answers `ec_site_url_override` with each site's real home
  URL and downgrades network URLs in redirects, escaped links and REST
  responses to http. (2) SQLite has no MySQL advisory locks, so it answers
  `GET_LOCK`/`RELEASE_LOCK`/`IS_FREE_LOCK` with `1` (requests are serialized).
  (3) Redis is excluded, so the network's shared fixed-window limiter (Extra
  Chill Users registration, every extrachill-api public-write and public-read
  route, including photo-contest submit and vote) would fail closed with a
  503; the file answers its one store seam (`extrachill_rate_limit_store`,
  increment/get/reset) with a site-option counter (#299). (4) The SQLite
  driver lacks some MySQL syntax the calendar uses, so the file registers
  `SUBSTRING_INDEX()` and rewrites reads that use `<col> - INTERVAL n HOUR`
  arithmetic or the `STRAIGHT_JOIN` hint (which hid the Past Events button).
  These are infrastructure substitutes, not
  product behaviour. Redirects between the mapped domains and the fence that
  stops server-side HTTP from reaching the real production hostnames come
  from WP Codebox itself (v0.28.2+: Automattic/wp-codebox#2533, #2534), which
  the journeys workflow pins and the deploy gate requires.
- **Server-side loopback** (#2572): every rig boot intercepts WordPress HTTP
  API requests to loopback. Blocking `/wp-json` requests to `127.0.0.1` with
  an exact sandbox site `Host` run in a fresh Playground PHP worker, using
  that site's plugins, REST authentication, and shared SQLite database.
  Unsupported loopback requests, redirects to loopback, and worker failures
  return errors rather than using the network. The bridge does not follow
  redirects from the worker and is not a general PHP network firewall.
  To exercise it in a disposable two-site sandbox with WP Codebox, run
  `node rigs/extrachill-network/tests/loopback-smoke.mjs` from the repo root.
- **Unique PHP process ids** (#2958): Playground locks SQLite by process id,
  but numbers loopback children per worker thread, so they shared id 1 with a
  request worker and wrote at the same time as it ("disk I/O error").
  `run.mjs` starts WP Codebox with `compat/unique-process-ids.mjs` preloaded,
  which gives each thread its own id range. It needs Node.js 22.15 or newer
  and stops the run if Playground's allocator changes shape. The loopback
  smoke test covers concurrent and nested writes; set `EC_RIG_TEST_UNFIXED=1`
  to reproduce the error without the preload.
- **Journeys** (optional): full user journeys -- seeded personas, real
  browser interactions, persona-oracle grading -- that run after the baseline
  when selected via `extrachill_journeys`. See "The journey contract" below.

## Running it

```bash
homeboy rig install <this repo checkout or its git URL>
homeboy rig lint extrachill-network
homeboy rig package lint <this repo checkout>
homeboy rig check extrachill-network
HOMEBOY_SETTINGS_JSON='{"extrachill_theme_source":"/absolute/path/to/extrachill-theme-checkout"}' \
  homeboy rig up extrachill-network
```

For a real `up`, supply a theme via `extrachill_theme_source` or the
`extrachill_monorepo_packages` map. The theme source can be omitted for the
`check` dry-run.

### Settings this rig reads (`HOMEBOY_SETTINGS_JSON`)

| Key | Purpose |
| --- | --- |
| `extrachill_monorepo_packages` | Complete map of deploy project component IDs to `{artifact_path, content_key}` from Homeboy's dry-run JSON. All zip paths must be absolute and available on the rig runner. |
| `extrachill_runtime_workers` | Playground request workers (1–64 or `"auto"`, default 4). wp-codebox lets the preview proxy forward that many requests at once, so parallel browser requests don't queue. Use 1 to serialize every request. |
| `extrachill_theme_source` | Absolute local theme directory or zip, or an `https://…zip` URL. Used when no theme package or explicit theme override is supplied. |
| `extrachill_journeys` | Array of journey IDs from `journeys/` to run after the baseline, e.g. `["gardner-event-rsvp"]`. Unknown IDs, wrong schemas, undeclared site domains, or missing persona files fail recipe validation loudly. |
| `extrachill_journey_seed` | Optional deterministic seed string, passed through opaquely as `get_site_option('ec_rig_journey_seed')` for any selected journey's `seed.php` to consume when it needs a replayable, seeded case plan (e.g. `auth-multisite`'s fuzz plan). The rig never inspects or names what a journey does with it. |
| `extrachill_demo` | Set `true` to render selected demo-capable journeys as instructional videos. Requires WP Codebox >= `0.31.2` and ffmpeg on PATH. |
| `extrachill_recipe_timeout` | WP Codebox `recipe-run --timeout` duration (`50m`, `3000s`, `3000000ms`; bare integers are milliseconds). Defaults to `50m` because Codebox's own 25m default is too short for the network boot plus journeys. `HOMEBOY_WP_CODEBOX_RECIPE_TIMEOUT` overrides it from the environment. |
| `extrachill_component_source_overrides` | `{ "<slug>": "<local path or URL>" }`. Overrides one component's mount source, e.g. to test an unreleased branch of `extrachill-network` itself. |
| `extrachill_release_set` | `{ "<slug>": { "ref": "<tag>" } }`. Pins a GitHub-hosted component to an explicit release tag instead of `latest`. There is no resolver that turns a `homeboy/release-set/v1` manifest into these entries yet -- a caller wanting deploy-parity pinning composes this map itself (see extrachill-network#223's spike notes on why `release-set/v1` is a gate, not a resolver). |
| `extrachill_include_excluded_components` | Array of slugs from `components.json`'s `excludedComponents` list to force-include; requires a matching `extrachill_component_source_overrides` entry (no default source exists for those). |
| `wordpress_runtime_php_version` | Overrides the rig's PHP `8.5` default. The declared floor remains `8.4` to match production. |
| `wordpress_runtime_prepare_steps` / `wordpress_runtime_post_steps` | Consumer-owned recipe steps inserted before/after this rig's own workflow (same contract as `wordpress-multisite-e2e`). |

## The journey contract

**Journeys live here. This rig is the only place a network boot / E2E
user-journey harness may live** (extrachill-network#291). Consumer repos do
not keep their own runners, recipes, persona fixtures, or journey workflows;
they are components of this boot and, when a journey must exercise
unreleased consumer code, callers pass that code through
`extrachill_component_source_overrides` -- never by adding scenario files to
the consumer repo.

A journey is a directory under `journeys/<journey-id>/`:

```
journeys/gardner-event-rsvp/
  journey.json   # the contract document (schema extrachill-network/journey/v1)
  seed.php       # optional: run-php step executed before the browser steps
  grade.php      # optional: run-php step executed after the browser steps
  README.md      # what the journey walks, seed decisions, evidence layout
  evidence/      # committed run artifacts: FINDINGS.md, screenshots, result JSON
```

Contract rules enforced by `run.mjs` and `tests/contract.test.mjs`:

- `schema` must be `extrachill-network/journey/v1`; `id` must match the
  directory name.
- `sites` is a non-empty array of **domains** from `network-topology.json`.
  Sites are resolved by domain, never by blog ID -- seed and grade scripts
  resolve their target site with `get_sites(['domain' => ...])`.
- Every browser step carries an absolute `http://<domain>/...` URL, and its
  `url`, `route-host`, and `allow-host` hosts must be inside the journey's
  declared `sites` (with `network-policy=block`, journey steps block all
  other egress).
- `persona.file` must exist in `personas/`, and `persona.id` and
  `persona.version` must match it (see `personas/README.md`). The rig mounts
  the pinned contract, and a seed calls `ec_rig_seed_persona_access()` to give
  the persona's user the roles and grants it declares. Single-scenario fixture users are not personas and
  stay inside the journey's seed.
- `seed`/`grade` are `wordpress.run-php` `code-file` steps read from the
  journey directory at boot time; no mount of the journey directory is
  needed.
- `runtimeEnv` entries (e.g. `WP_AGENT_RUNTIME=1`, which forces Data
  Machine's full runtime -- and abilities registration -- on front-end
  requests) merge into the recipe inputs when the journey is selected.
- `fixtureMuPlugins` (optional): an array of journey-owned PHP files, mounted
  into `mu-plugins/` for the lifetime of the boot when that journey is
  selected. Use this when a journey needs a filter or stub active on EVERY
  request -- not just the process a single `seed`/`grade` run-php step
  runs in -- because a browser-driven flow (registration, delivery, ...)
  makes its own separate HTTP requests against the boot. The rig only
  mounts the file generically; the vendor-specific content (a Turnstile
  bypass filter, a provider HTTP stub, ...) lives entirely inside the
  journey's own file (`auth-multisite`'s Turnstile bypass,
  `gardner-social-operator`'s provider stub), never in this rig.
  Fixture mu-plugins are mounted for the whole boot, so they are visible to
  every journey selected alongside. A journey that asserts behaviour another
  journey's fixture stubs (e.g. the real Turnstile gate) must undo that stub
  in its own seed/grade.
- The rig has no WP-Cron. Owner projections (such as the Shows section of an
  artist profile, see `plugins/extrachill-network/docs/owner-projections.md`)
  are built by a cron event on the Events site, so a journey that reads one
  lists `../ticket-night/owner-projections.php` in `fixtureMuPlugins`.
  `ticket-web` and `artist-sells-own-show` do. Before a request ends, the
  fixture runs the due `ec_drain_owner_projections` event as cron would: it
  clears the event and fires its hook on the Events site with no signed-in
  user. A request to another site runs it through the loopback bridge and waits.
  It is active only after one of those two journeys has been seeded; a new
  journey adds its own fixture option to `ec_rig_owner_projections_active()`.
- Steps run **after activation and the per-site assertion**, in the order
  the setting lists them; consumer `wordpress_runtime_post_steps` still run
  last. A run that selects journeys skips the anonymous per-site homepage
  probes: those are the deploy gate's check, and each journey judges its own
  pages.

Selecting journeys:

```bash
HOMEBOY_SETTINGS_JSON='{
  "extrachill_theme_source": "/path/to/extrachill-theme-checkout",
  "extrachill_journeys": ["gardner-event-rsvp"]
}' homeboy rig up extrachill-network
```

Testing unreleased consumer code remains a pure settings concern:

```bash
HOMEBOY_SETTINGS_JSON='{
  "extrachill_theme_source": "/path/to/extrachill-theme-checkout",
  "extrachill_journeys": ["gardner-event-rsvp"],
  "extrachill_component_source_overrides": { "extrachill-events": "/abs/worktree" }
}' homeboy rig up extrachill-network
```

Running journeys on the Lab: the rig declares `"lifecycle": {"mode": "disposable"}`
(no services; it boots, runs, writes artifacts and exits), so Homeboy can place
`rig up` on a Lab runner. Pass settings as flags instead of the env var:

```bash
homeboy rig up extrachill-network --placement lab \
  --setting-json extrachill_journeys='["show-ratings-fan"]' \
  --setting extrachill_wp_codebox_bin=/abs/path/to/wp-codebox
```

`extrachill_wp_codebox_bin` selects the WP Codebox executable on the Lab runner,
since Lab placement forwards settings, not env vars. To match CI, use the
release provisioned by the Homeboy version pinned in `journeys.yml` (WP Codebox
0.34.5 with Homeboy 0.518.0).

Writing a new journey: copy the shape of `journeys/gardner-event-rsvp/`,
grade against the oracles of a pinned persona (or document why there is no
persona), commit curated evidence under `journeys/<id>/evidence/` (FINDINGS.md
plus screenshots plus the result JSON), and file every product finding in
the repo that owns it after a duplicate search. Keep the honest-outcomes
rule from the events repo journeys: a **finding** is a real product defect,
a **skip** is a runtime that could not fairly judge the case, and neither is
ever silently converted into a pass.

### Regression journeys in CI

`.github/workflows/journeys.yml` runs the regression journeys nightly, on `main`
after merges, and on demand (`workflow_dispatch`, optionally with a `journeys`
JSON array). Pull requests run no journeys: the required `Journeys on the
network rig` check passes there with an empty selection. A broken journey is
therefore found after the merge and can already have been released. To run
journeys before merging, dispatch the workflow on the branch:
`gh workflow run journeys.yml --ref <branch>`.

What a push to `main` runs:

- **Merge:** every default journey if anything journey-relevant changed since
  the last push run that ran them all, otherwise none. If that run cannot be
  determined, every journey runs. A started run is never cancelled, and GitHub
  keeps only the newest pending one, so merges that land close together share a
  run. A failure alerts `#alerts`; a cancelled run does not.
- **Release commit** (`release(...)` or `release:`): one journey, to refresh the
  package cache. It has its own concurrency group and does not count as a full
  run.

Each journey job boots the network from Homeboy packages for the checked-out
commit and release artifacts for external components, then uploads the browser evidence. The
packaging step provisions WP Codebox, and the runner uses preinstalled Google
Chrome (`WP_CODEBOX_BROWSER_CHANNEL=chrome`). The job fails before boot if
it cannot execute either tool. A journey opts into regression semantics by
pinning its known findings to issues in its grade (see
`journeys/musician-link-page-onboarding/README.md`), so a new finding, or a
pinned one that now passes, fails the run.

The `network-journeys-<journey>` artifact holds, next to `result.json` and the
last browser step's files:

- `php-errors-<journey>.log`: every PHP error from the journey's seed to its
  grade. Journey boots mount the deploy gate's `gate/php-error-log.php`, and
  `gate/php-error-export.php` exports the log after the grade, even when steps
  failed or WordPress no longer loads. It keeps the first and last 128 KB and
  removes credentials (tokens, passwords, cookies, stack-trace string
  arguments, failed-query values) before the log leaves the sandbox.
- `failed-browser-steps/<step index>-<journey>-<step>/`: `network.jsonl` and
  `console.jsonl` of each failed browser step. WP Codebox writes every step to
  the same `files/browser/`, so `journey-evidence.mjs` copies the logs while the
  recipe runs. Every journey step captures both logs, whatever its
  `journey.json` lists.

When a journey fails, the job summary lists its distinct PHP fatals and the
server errors (HTTP 5xx) of each failed browser step. This is diagnostic only:
the grade and the crash rules decide the outcome, so a passing journey that
logged a fatal still passes. A run that hits the recipe timeout has no PHP log.

If the boot stops because a plugin, theme or WordPress zip could not be
downloaded, the job summary says "Infrastructure failure", with the URL and
HTTP status. No journey was judged; re-run the job.

### Demo Mode

Any journey can opt into a walkthrough by declaring `demo.video` (`viewport`,
optional `size` and output dimensions/fps), `demo.presentation`, and a
`demo.theme` filename under `demo-themes/`. Keep annotations and captions in
the journey's own browser steps so regression and demo share the same journey
contract. Optional demo overlays reference markers on journey steps.

Set `extrachill_demo` to `true` when selecting a demo-capable journey. The run
uses the disposable rig and writes `evidence/demo/<journey>.mp4`. Manual
`journeys` workflow dispatch supports `demo: true`; nightly regression behavior
is unchanged. Install WP Codebox `0.31.2` or later and ffmpeg to render.

### Journeys ported from extrachill-events (extrachill-network#292)

The Events repo's entire `tests/wp-codebox/`, `tests/NetworkE2E/`, and
`tests/browser/*.evidence.js` E2E harnesses moved here and were deleted from
that repo, per this rig being the only home for network boot / E2E
user-journey harnesses (extrachill-network#291):

| Journey | Ported from (extrachill-events) |
| --- | --- |
| `gardner-venue-booking` | `tests/wp-codebox/gardner-venue-booking.json`, `-seed.php`, `-journey.php` |
| `booking-invariants` | `tests/NetworkE2E/booking/{topology.php,assert.php,run.mjs,action-model.json}`, `.github/workflows/booking-network-e2e.yml`, `docs/booking-network-e2e.md` |
| `venue-booking-console` | `tests/browser/{booking-inquiry,booking-correspondence,booking-form-preview,booking-setup-copy,booking-embed}.evidence.js` |
| `venue-claim-and-discovery` | `tests/browser/venue-claim-acquisition.evidence.js` + `venue-claim-archive-fixture.php`, `tests/browser/city-calendar-priority.evidence.js` |
| `near-me-and-my-shows` | `tests/browser/near-me.evidence.js` + `near-me-fixture.html`, `tests/browser/my-shows-registration.evidence.js` |

Every one of these originals ran against a mocked WordPress runtime, a
hand-authored static HTML fixture, or fake domains intercepted by Playwright
routes — none of them ever exercised a real WordPress request. See each
journey's own README for exactly what changed, what could not be ported for
real (Cloudflare Turnstile is unconfigured on this rig by default, so widget
children never render; SQLite has no real multi-connection race primitive;
canonical event conversion's MySQL-only `GET_LOCK` primitive is unavailable),
and what real product findings the port surfaced.

### Testing an unreleased extrachill-events branch against these journeys

extrachill-events keeps no scenarios, runners, personas, or bespoke E2E
workflows of its own (see "The journey contract" above) — a developer or CI
job on that repo runs this rig with `extrachill_component_source_overrides`
pointed at their checkout and `extrachill_journeys` selecting the Events
journeys that exercise their change:

```bash
HOMEBOY_SETTINGS_JSON='{
  "extrachill_theme_source": "/path/to/extrachill-theme-checkout",
  "extrachill_journeys": ["gardner-venue-booking", "booking-invariants", "venue-booking-console", "venue-claim-and-discovery", "near-me-and-my-shows"],
  "extrachill_component_source_overrides": { "extrachill-events": "/abs/path/to/your/extrachill-events/checkout" }
}' homeboy rig up extrachill-network
```

From extrachill-events' own CI, the reusable `homeboy-action` rig workflow
(already used by every other component's Homeboy-based gate) is the
~10-line integration point — call it with this rig's ID and the settings
above rather than adding a new bespoke workflow file.

The old "consumer-owned scenario" pattern (a consumer repo layering its own
`wordpress_runtime_post_steps` browser scenario onto this baseline) is
superseded: `wordpress_runtime_prepare_steps` / `wordpress_runtime_post_steps`
remain for arbitrary workflow-level composition, but user journeys belong in
this directory.

## Activation ordering

`components.json` does not hand-order plugins by dependency (WooCommerce
before extrachill-shop, etc.) -- that's fragile the moment any component adds
a new "Requires Plugins" header or runtime check. Instead, `run.mjs`'s
activation step retries the pending list across multiple passes per site and
network-wide: each pass activates whatever's dependencies are already
satisfied, and the loop only throws once a full pass makes zero progress
(i.e., a real, non-ordering failure remains). This was hit and fixed live
during this rig's own verification run (`extrachill-shop` requires
WooCommerce to already be active).

## Monorepo package sourcing

Run Homeboy 0.509.3 or later with `deploy extrachill-monorepo --ref <sha>
--outdated --dry-run`, and keep its result JSON and packages on the same
runner as the rig.
Given that JSON in `select.json`:

```bash
settings="$(jq -ce '{extrachill_monorepo_packages: (.data.results
  | map({key: .id, value: {artifact_path, content_key}}) | from_entries)}' select.json)" || exit 1
HOMEBOY_SETTINGS_JSON="${settings}" homeboy rig up extrachill-network
```

Keep all result rows, including `current` rows: the rig boots the entire
network, not just the components that will deploy. If the package map is
supplied, every component attached to `extrachill-monorepo` needs a local zip
and content key. A missing package fails recipe creation by component ID;
the rig never rebuilds or falls back to a release for that component. The
validated paths and keys appear in `<artifact root>/component-packages.json`.

The package map takes precedence over individual source overrides for
monorepo components. For external components, source overrides and release
pins/defaults still work as before. Excluded components still require
explicit opt-in and overrides.

## WordPress.org plugin pins

Every `"source": "wporg"` entry in `components.json` pins a `version` and the
`sha256` of `https://downloads.wordpress.org/plugin/<slug>.<version>.zip`. The
rig passes both to WP Codebox, which rejects any other zip. To move every pin
to the current stable release, or only the slugs you name:

```bash
node rigs/extrachill-network/refresh-pins.mjs [slug ...]
```

Commit the `components.json` diff. Also run it if a boot fails with
`sha256 mismatch`, which means WordPress.org rebuilt that version's zip. A pin
follows the stable release, not the unversioned URL: that one serves trunk,
which for bbPress is a 2.7 alpha.

A source override replaces the pinned zip, and its hash is not checked.

With WP Codebox 0.62.3 or later, set `WP_CODEBOX_SOURCE_CACHE_DIR` to a
directory to reuse pinned zips between boots. The journeys workflow does this
and keeps the directory in the Actions cache, keyed by the pinned hashes. The
`anonymous-event-submission` job of a push to `main` saves it once it holds
every pinned zip; every journey restores it. Older WP Codebox versions ignore
the variable and download each time. WordPress itself is not pinned or cached.

## Theme sourcing

The rig passes a local theme zip to WP Codebox through `inputs.extra_themes`
with automatic activation disabled, then switches the theme on every site
in its own workflow. A local directory is mounted read-only and uses that
same per-site activation step. An `https://…zip` override retains the
legacy WP Codebox activation behavior, which only switches the current site.

## Excluded components (documented, not silent)

`components.json`'s `excludedComponents` list is the honest inventory of
production plugins this rig does **not** mount by default, and why:

| Slug | Site(s) in production | Reason |
| --- | --- | --- |
| `wp-codebox` | network | This rig runs the whole network inside a WP Codebox sandbox; mounting the WP Codebox WordPress companion plugin inside its own disposable sandbox is self-referential and out of scope. |
| `chubes-gallery-lightbox` | network | No GitHub Release and not on WordPress.org -- no zip to source. |
| `wp-coding-agents-integration` | extrachill.com | Agent-runtime development tooling, not network product code. |
| `intelligence` | studio.extrachill.com | Private repository with no public source (NETWORK-ARCHITECTURE.MD: "the installed repository is not publicly linkable"). |
| `mediavine-control-panel` | extrachill.com, events.extrachill.com, wire.extrachill.com | Proprietary vendor plugin with no public zip. |
| `redis-cache` | network | Requires a Redis server the disposable runtime does not run. Its activation hook (which the rig now fires for real) installs the `object-cache.php` drop-in; with no Redis reachable, every persistent option read fails through to defaults and the boot breaks. Production runs Redis; the sandbox documents the exclusion instead of pretending. |

Force-include one with `extrachill_include_excluded_components` +
`extrachill_component_source_overrides` if you have a private/local source for
it.

## Boundary

Like `wordpress-multisite-e2e`, this rig does not claim cross-domain cookie
parity -- `crossDomainCookieParity` is `"not-claimed"` in wp-codebox's own
site-seed topology evidence, and production doesn't rely on it either (cross-site
auth goes through auth.extrachill.com / wp-native Auth, not a shared session
cookie; there is no `COOKIE_DOMAIN` constant in production's `wp-config.php`).
`extrachill.link`'s homepage is expected to return either 200 or 404 (see
`network-topology.json`'s `expectedHomepageStatusNote`): `extrachill-artist-platform`
renders it through link-page routing that requires a provisioned link page, so
a brand-new disposable site with no seeded content 404s exactly like an
unclaimed slug would in production.

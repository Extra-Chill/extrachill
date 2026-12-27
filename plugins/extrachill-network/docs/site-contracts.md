# Site Contracts

Domain plugins on the network are **site-active**. `extrachill-events`, for example, runs only on `events.extrachill.com`. `switch_to_blog()` switches database tables, not code. On every other blog an owner's helper functions simply don't exist, so cross-site callers used to wrap them in `function_exists()`. Those branches were silently skipped everywhere except the owner's blog, which hid the bug.

A **site contract** fixes this. It is a small file of pure helpers that the owning plugin ships, and extrachill-network requires it on **every** blog. Callers on any site call the owner's helpers in-process. They need no guard and no HTTP hop. The owner keeps a single implementation.

Site contracts also declare who owns REST routes and abilities. The registry answers **where** an operation runs; [`cross-site-routing.md`](cross-site-routing.md) covers **how** it is dispatched. Use a plain helper when the caller only needs a value (a city, a timing state, a URL).

## The loader

The loader is `inc/core/site-contracts.php`, booted from `extrachill-network.php`.

| Function | Purpose |
|---|---|
| `ec_site_contracts()` | Registry: site key => declaration with `routes` and optional `plugin` + `file`. Defaults come from `ec_default_site_contracts()`; use the `ec_site_contracts` filter from an mu-plugin to change them. |
| `ec_site_contract_path( $entry )` | Resolves an entry to `realpath( WP_PLUGIN_DIR . "/$plugin/$file" )`. Returns `''` when the entry is malformed (plugin not a single dir name, file containing `..` or starting with `/`) or the file isn't installed. |
| `ec_load_site_contracts()` | `require_once`s every installed contract and records what loaded. Idempotent. |
| `ec_loaded_site_contracts()` / `ec_site_contract_loaded( $key )` | What loaded in this request. |
| `ec_boot_site_contracts()` | Runs the loader now, or on `muplugins_loaded` (priority 0) if that hook hasn't fired yet. |

**Load order.** `wp-settings.php` includes mu-plugins, fires `muplugins_loaded`, then includes network-active plugins, then site-active plugins. extrachill-network is network-active, so contracts load while it's being included. That is before any site-active plugin, including the contract's owner on its home blog. To change the registry for a request, add the `ec_site_contracts` filter from an mu-plugin.

**Symlinks and double loads.** In production, plugin dirs are symlinks into release dirs. The loader requires the **real** path. On its home blog, the owning plugin also `require_once`s its own contract (`require_once __DIR__ . '/contract.php'`). PHP resolves both to the same real file, so the second require is a no-op.

Two defences cover a copy of the contract at a *different* path, such as a stale release dir or a test fixture:

- the contract returns early when its sentinel constant (for example `EXTRACHILL_EVENTS_CONTRACT_FILE`) is already defined;
- every function is declared inside `if ( ! function_exists( ... ) )`.

Conditional declarations are bound at runtime rather than compile time, so neither a second copy nor a test double declared first can cause a redeclare fatal.

**Blog switching.** Use the existing `ec_with_blog( int $blog_id, callable $callback )` from `inc/core/blog-ids.php`. It skips the switch when the target blog is already current, and it restores the caller's blog in `finally`. Contracts resolve the owner blog with `ec_get_blog_id( '<site key>' )`.

## Ownership declarations

**Routes.** Events and Artist declare their `routes` lists in their own contract files; routing-only sites use `ec_default_site_contracts()`. `ec_get_route_site_affinity()` merges those lists on first use, checking the longest prefix first so `/extrachill/v1/events/tickets/checkout` belongs to Shop and the broader `/extrachill/v1/events/` family belongs to Events. Keep the trailing slash for a route family. If two declarations claim the same prefix, the last one wins. An uninstalled contract supplies no prefixes; routes with no matching prefix stay local.

## Site ability publication

**Ownership.** Each known site publishes its sorted REST-visible ability names to its own network option, `ec_site_abilities_<site_key>` (`hash` and `names`). Separate options avoid concurrent writes from different sites overwriting each other. The name hash means unchanged lists are not written again, even for external plugins and deployments outside the WordPress upgrader. Publication never switches blogs. The raw owner index inverts the publications from active sites; missing publications are empty. Local registrations win for single-name resolution, and multiple remote owners are never guessed. There is no ownership override filter; callers can select a site explicitly.

**Discovery.** Each site also publishes `name`, `label`, `description`, `category`, and `input_schema` as REST-shaped JSON in `ec_site_ability_catalog_<site_key>`. The separate `ec_site_ability_catalog_hash_<site_key>` fingerprint lets an unchanged publication skip loading or writing the catalog. Ownership resolution reads only the small names option. Consumers call `ec_get_site_ability_catalog( $site_key )` for array records or `null` if unpublished, with no HTTP or blog switch. Publication uses core's REST formatter without dispatching the route or impersonating a user.

**Refresh and rollout.** An admin or WP-Cron bootstrap schedules a recurring refresh about every 15 minutes and replaces the old daily event automatically. An admin visit also seeds a missing publication immediately. Activation, deactivation, and upgrades still queue a one-off refresh on the affected request's site so publication sees a fresh plugin bootstrap. Deployments that bypass the upgrader are picked up on the next recurring refresh. Make sure each site gets WP-Cron traffic. Ordinary front-end requests neither enumerate abilities nor schedule publication.

## Contract rules

A contract is loaded into every request on every site, so it must stay inert and cheap.

1. **Pure functions and registrations only.** Function and constant definitions are allowed, and so are registrations that every blog needs. A contract must not add render hooks (`the_content`, `wp_footer`, blocks), admin screens, asset enqueues, cron schedules or events, REST routes, or abilities. Those stay in the owning plugin, which loads only where it is active. Loading a contract should register no hooks at all, and `tests/site-contracts-smoke.php` asserts this for the Events contract.
2. **Depend only on core plus network-active plugins.** Contract code runs on blogs where the owner's other files, its Composer autoloader and its site-active dependencies are absent. Inline what you need, or guard optional calls to network-active plugins with `function_exists()` so the contract still works in pure unit tests. Constants the contract uses are defined in the contract, each guarded with `defined()`.
3. **Helpers that read owner data switch to the owner blog internally and return plain values.** The caller passes IDs, not `WP_Term` or `WP_Post` objects from the wrong blog, and gets back strings, ints, arrays or `null`. Return objects only from owner-side helpers that are meant to be called on the owner blog. Caches (transients, options) are therefore the owner blog's.
4. **Keep it small.** Every request pays to compile it. Measure the boot cost when you add to a contract. The target for loader plus all contracts is **under 1 ms** per request.

The owning plugin keeps its original function names working on its home blog. It moves the bodies into the contract and `require_once`s the contract from the files that used to declare them.

## Raw blog switch and table name ratchets

New cross-site reads go through the owner's contract; the ratchet test enforces it. It compares the combined count of unqualified `switch_to_blog()` and `ec_with_blog()` calls per PHP file under `plugins/*/` and `themes/*/`, excluding `vendor/`, `node_modules/`, `tests/`, and `build/`. It counts calls, not mentions in comments, docblocks, or strings, and not declarations or method calls. Replacing a raw switch with `ec_with_blog()` does not lower the count. A higher count or a call in a new file fails. The [baseline fixture](../tests/fixtures/switch-to-blog-baseline.json) lists the exact file exceptions and why they are allowed: the switch primitive and guard, contract plumbing and helpers, per-site maintenance CLI, and configuration reads. Don't add an exception to bypass a contract migration.

The same test counts `get_blog_prefix()` method calls, which build another site's table names for raw SQL. They have their own [baseline fixture](../tests/fixtures/get-blog-prefix-baseline.json) with the same rules. SQL that must join another site's tables gets the names from the owner's contract, as concert history does with `extrachill_events_table_names()`.

A lower count in either ratchet also fails until its baseline records the removal. From the monorepo root, run:

```sh
php plugins/extrachill-network/tests/switch-to-blog-ratchet-smoke.php --update
php plugins/extrachill-network/tests/switch-to-blog-ratchet-smoke.php
```

Commit the updated baselines with the removal. `--update` refreshes both and will not accept higher counts.

## Test fakes ratchet

Tests run on real WordPress via the Homeboy extension; don't define WordPress functions in tests. Hand-written fakes drift from core and sibling plugins, so a suite can pass on behavior production doesn't have ([#2761](https://github.com/Extra-Chill/extrachill/issues/2761)). The ratchet lets that surface only shrink. Under `plugins/*/` and `themes/*/`, excluding `vendor/` and `node_modules/`, it counts:

- **Global test functions**: function declarations in PHP files under `tests/`, including those inside `if ( ! function_exists() )` guards. Closures and methods are not counted. Namespaced functions are, because they shadow core functions for code in that namespace. Test helpers count too, so put new ones in the test class.
- **Host-mode configs**: `phpunit*.xml*` files whose root element has a `bootstrap` attribute, which lets the suite run without real WordPress.
- **Bootstraps**: the distinct files in the component that those attributes point to.

CI counts each change and the commit it builds on, and fails when any total goes up. Fakes may move between files. No baseline is stored, so removing fakes needs no extra step. To compare a branch locally, run from the monorepo root:

```sh
base="$(mktemp -d)"
git archive "$(git merge-base HEAD origin/main)" plugins themes | tar -x -C "$base"
php plugins/extrachill-network/tests/test-fakes-ratchet-smoke.php --base-dir="$base"
```

## Always-loaded guards ratchet

Don't ask whether always-loaded code exists: call the function or use the class directly. The check is always true in production, and if a load ever breaks, it turns a visible error into a feature that quietly does nothing ([#2762](https://github.com/Extra-Chill/extrachill/issues/2762)).

```php
// Don't.
$blog_id = function_exists( 'ec_get_blog_id' ) ? ec_get_blog_id( 'events' ) : 0;

// Do.
$blog_id = ec_get_blog_id( 'events' );
```

Always-loaded code is anything declared in a network-active plugin (`extrachill-analytics`, `extrachill-api`, `extrachill-cache`, `extrachill-link-pages`, `extrachill-network`, `extrachill-newsletter`, `extrachill-search`, `extrachill-seo`, `extrachill-users`) or in a `plugins/*/contract.php`. When that list changes, update `ALWAYS_ACTIVE` in the script.

The ratchet counts `function_exists()` and `class_exists()` calls whose string literal names such a function, class, interface or trait from a different plugin than the caller. It skips `tests/`, `vendor/`, `node_modules/`, `build/`, `stubs/` and each plugin's root `tools/`. These are still fine and not counted:

- Checks for optional third-party plugins such as WooCommerce, bbPress and Two Factor.
- Checks for site-active plugins' code outside their contract.
- `if ( ! function_exists( 'x' ) ) { function x() {} }`, which declares `x` itself.

It can't see checks with a variable or a `Name::class` argument, so avoid those for always-loaded code too.

CI counts each change and the commit it builds on, and fails when any plugin's count goes up. No baseline is stored, so removing checks needs no extra step. Moving a function into a contract makes existing checks for it count, so remove them in the same change. To compare a branch locally, extract the base as for the test fakes ratchet, then run:

```sh
php plugins/extrachill-network/tests/always-loaded-guards-ratchet-smoke.php --base-dir="$base"
```

## PHPStan and sibling code

Every component's PHPStan config includes [`phpstan-siblings.neon`](../phpstan-siblings.neon), which declares the network-active plugins and every `plugins/*/contract.php`, so calling them needs no `scanFiles` entry or stub. Add a line there for a new contract; keep an entry in the component's own config only for other code, such as a site-active plugin's files or the theme. Fix findings instead of suppressing them: `tests/phpstan-suppressions-ratchet-smoke.php` fails CI when a component's `ignoreErrors`, baseline and inline `@phpstan-ignore` count goes up, or when a neon file repeats a key.

## Namespaced `function_exists()` check

`function_exists()` ignores the current namespace and imports, so a namespaced function needs its full name: `function_exists( 'ExtraChill\SEO\Core\ec_seo_get_canonical_url' )`. With the short name the check is always false and the guarded code never runs. The check fails when a literal short name matches a function that `plugins/*/` and `themes/*/` declare only inside a namespace, with the same directory exclusions as the ratchet above. There is no baseline or allowlist. It can't see functions from outside this repo, such as Data Machine or the Agents API, so cover those guards with a test on real WordPress.

```sh
php plugins/extrachill-network/tests/namespaced-function-exists-smoke.php
```

## PHPUnit suite coverage check

A PHPUnit file that no suite lists never runs, and nothing reports it. The check finds every concrete test case under `plugins/*/` and `themes/*/`, and fails when no suite that Homeboy runs covers the file. It reads the suites registered in each `homeboy.json`, or Homeboy's default config when there are none. An unregistered `phpunit-*.xml.dist` doesn't count. To fix a failure, add the file to a registered config, or register its config under `wp_codebox_phpunit_suites`. If no suite can run the file yet, add it to `EXCEPTIONS` in the script with a reason; the check fails once the exception is no longer needed. It doesn't detect tests that a group filter leaves out or that skip themselves.

```sh
php plugins/extrachill-network/tests/phpunit-suite-coverage-smoke.php
```

## REST route ownership check

`extrachill-api` registers every custom REST route, in `inc/routes/`; the owning plugin keeps the handler and its rules. If the owner is active only on some sites, register the route only where its handler exists. The check fails on any `register_rest_route()` call outside `extrachill-api` under `plugins/*/` and `themes/*/`, skipping `tests/`, `vendor/`, `node_modules/`, `build/`, `stubs/` and each component's root `tools/`. The only exception is Network's internal cross-site route, which `extrachill-api` itself depends on; `ALLOWED` in the script holds its exact call count and reason, and a count that is too high fails too. It can't see calls through a variable or a callback string.

```sh
php plugins/extrachill-network/tests/rest-route-ownership-smoke.php
```

## Removal conditions check

Plugins deploy one after another, so a function that another component's live version still calls stays as a stub for one release. Tag the stub's docblock with one line per component to wait for, giving the last version that still needs the stub: `@removal-condition extrachill-events > 0.198.5 https://github.com/Extra-Chill/extrachill/issues/2765`. The check fails on a malformed tag or unknown component, and lists a stub as ready to delete, without failing, once every named component's `Version:` header in the checkout is higher.

```sh
php plugins/extrachill-network/tests/removal-conditions-smoke.php
```

## Canonical artist terms and Link Page storage

The `network` contract is published by **extrachill-network**, which registers the `artist` taxonomy. It owns canonical term lookup and creation, inverse profile metadata, genre mirrors, and coverage projections. The Artist contract owns profile-side pointers and projections. Keep the binding lock, write order, verification and compensation orchestration in the Artist workflow; a contract helper does not independently acquire the binding lock.

The `link_pages` contract is published by **extrachill-link-pages**. Its background sampler reads attachments and caches image samples in Link Pages storage without booting the editor runtime.
## The Blog contract: `extrachill-blog/contract.php`

Registered as `main`. Studio uses it to read article status, review-queue rows, resolve published article and legacy attachment URLs, and find an existing transcription draft. Its write helpers are limited to private metadata: submission provenance and transcription stamps. None of these writes needs a post-save or status-transition hook.

Creating or editing an article, creating attachments, and rendering the review article body use REST on the main-site runtime instead. The review endpoint checks both review permission and pending-team queue eligibility on main, including when called directly.

## The Events contract: `extrachill-events/contract.php`

Owner: `extrachill-events`, registered as `events`.

**Plain-value readers for other blogs.** Each one switches to the Events blog internally.

| Helper | Returns |
|---|---|
| `extrachill_events_event_scene_city( int $event_id, int $blog_id = 0 )` | The event's city-depth `location` term as `array{term_id, slug, name}`, or `null` |
| `extrachill_events_get_event_timing( int $event_id, int $blog_id = 0, ?string $unknown = null )` | `'upcoming'`, `'ongoing'` or `'past'` |
| `extrachill_events_now( int $blog_id = 0 )` | The current MySQL datetime in the Events timezone, for timing comparisons |
| `extrachill_events_timing_condition( string $timing, string $now, string $alias = 'ed' )` | SQL condition for `upcoming`, `ongoing`, `past` or `active` (not past), as `array{where, prepare}` |
| `extrachill_events_timing_case( string $now, string $alias = 'ed' )` | SQL `CASE` that returns the timing state, as `array{sql, prepare}` |
| `extrachill_events_table_names( int $blog_id = 0 )` | Names of the Events `dates`, `posts`, `term_relationships`, `term_taxonomy` and `terms` tables |
| `extrachill_events_artist_home_city_for_term( int $artist_term_id, int $blog_id = 0 )` | An Events artist term's home city, such as `"Charleston, SC"`, or `''` |
| `extrachill_events_artist_instagram_url( int $term_id, int $exclude_user_id = 0 )` | The Instagram profile URL on an Events artist term, or `''`. Leaves out an account the given user submitted as an event source |
| `extrachill_events_submit_url( string $venue = '', string $city = '', string $lineup = '' )` | The Events site's `/submit` URL with namespaced prefill args |
| `extrachill_events_concert_stats( int $user_id )` | The network-active Users stats payload for the current viewer, or `null` if unavailable or denied |
| `extrachill_events_public_venue( int $venue_id )` | Public venue identity as `array{id, name, link, avatar_url}`, or `null` if missing |
| `extrachill_events_can_manage_seller_finances( string $type, int $id, int $user_id )` | Whether the user may manage a venue's or promoter's finances, by the same policy as `extrachill/get-commerce-seller`; `false` for unknown sellers |
| `extrachill_events_managed_sellers( int $user_id )` | Venues and promoters whose finances the user may manage, sorted by name. Discovery only: code that moves money still asks the Events site. Authenticate the user first. `WP_Error` on a failed read |
| `extrachill_events_managed_venue_voices( int $user_id )` | Public identities of the venues the user actively represents. Authenticate the user first. `WP_Error` on a failed read, so an outage never looks like a revoked venue |
| `extrachill_events_contract_artist_term( int $id )`, `extrachill_events_contract_artist_slug_matches( string $slug )` | One Events artist term as a plain array or `null`; at most two exact-slug matches. `WP_Error` on a failed read |
| `extrachill_events_contract_site_artist_term( int $id, int $blog_id )`, `extrachill_events_contract_site_artist_slug_matches( string $slug, int $blog_id )` | The same reads on an explicit site, for canonical main-site artists. `$blog_id` has no Events default |
| `extrachill_events_contract_acquire_artist_mapping_lock( int $events_term_id )`, `extrachill_events_contract_release_artist_mapping_lock( string $lock_name )` | Take and release the network-wide lock on one Events artist mapping. `WP_Error` on failure |
| `extrachill_events_upcoming_published_count()` | Number of distinct published events starting today or later in the Events timezone, or `null` if the site or table is missing |

`$blog_id = 0` means the canonical Events blog (`ec_get_blog_id( 'events' )`). Callers that already carry an explicit Events blog ID (multisite tests, the users plugin's `extrachill_users_events_blog_id` filter) pass it through.

**Owner helpers.** These moved here from the plugin's `inc/` files and keep their names. They expect to run on the Events blog.

- `extrachill_events_get_event_scene_term()` returns a `WP_Term`.
- `extrachill_events_artist_home_city()` takes a `WP_Term`.
- The helpers behind `extrachill_events_artist_home_city()`:
  - `extrachill_events_pick_home_city_term()`
  - `extrachill_events_artist_location_counts()`
  - `extrachill_events_location_is_city()`
  - `extrachill_events_location_city_label()`
  - `extrachill_events_artist_profile_city()`
  - `extrachill_events_artist_claim_term_state()` and its normalizer
  - `extrachill_events_get_state_abbreviation_map()`

**Event timing.** `datamachine_get_event_timing()` belongs to data-machine-events, which is active only on the Events blog, and that plugin is not edited here. `extrachill_events_get_event_timing()` is our own reader over the same `{prefix}datamachine_event_dates` row and applies the same rules:

- `upcoming`: start ≥ now;
- `ongoing`: start < now and end ≥ now;
- `past`: anything else.

It compares against `extrachill_events_now()`, the Events site's local time. A missing row is `'past'`, like the original. The users reminder sweep passes `'upcoming'` as `$unknown`, so an event with no row or a zero start date never suppresses a live reminder.

`extrachill_events_timing_condition()` and `extrachill_events_timing_case()` hold the rules, and the single-event reader uses them too. A query that joins a network table to Events data, such as Users' attendance table in concert history, uses these fragments with `extrachill_events_table_names()` and stays one SQL statement. Capture `extrachill_events_now()` once per operation so filters, totals and labels agree. Don't build Events table names or timing rules in another plugin.

**Callers migrated in #2694.** Each call site lost its `function_exists()` guard and its dead fallback.

| Plugin | Call site | Contract helper |
|---|---|---|
| extrachill-users | `ec_users_guest_attendance_digest_city()` (`inc/concert-tracking/guest-attendance.php`) | `extrachill_events_event_scene_city()` |
| extrachill-users | `ec_users_reminder_event_timing()` (`inc/concert-tracking/notifications.php`). The copied `ec_users_reminder_event_timing_direct()` reader was deleted. | `extrachill_events_get_event_timing()` |
| extrachill-artist-platform | `extrachill_artist_platform_where_to_play_city()` (`inc/home/where-to-play-link.php`) | `extrachill_events_artist_home_city_for_term()` |
| extrachill-artist-platform | `ec_artist_shows_submit_url()` (`inc/artist-profiles/frontend/shows-section.php`) | `extrachill_events_submit_url()` |

## The Artist contract: `extrachill-artist-platform/contract.php`

The loader registers this contract as `artist`. Callers do not need Artist Platform active on their blog, but the plugin files must be installed. The public function names did not change.

| Helper | Returns |
|---|---|
| `ec_get_linked_members()` | Existing network users with active roster rows, only for a published `artist_profile`. |
| `ec_artist_active_member_ids()` | Active roster user IDs, subject to the same published-profile check. Finance access is a separate policy. |
| `ec_artist_profile_ids_for_member()` | Profile IDs for one user's active memberships; moderation can explicitly include unpublished profiles. |
| `ec_artist_published_profile_ids()` | Published profile IDs for callers that already checked admin authority. |
| `ec_get_artist_identity()` | Cached identity by profile ID, main-site term ID or published slug. Use `binding_valid` to check reciprocal pointers and `status` to enforce publication. |
| `ec_artist_binding_read_profile()` / `ec_artist_binding_read_term()` | Live binding-side records, without acquiring a lock. |
| `ec_artist_claim_term_state()` | An Events artist term's canonical main term and reciprocally bound Artist Platform profile. |
| `ec_artist_profile_hometown()` | The profile's Events scene slug and legacy city label. |
| `extrachill_artist_remove_deleted_term_binding()` | Removes a reciprocal or uniquely identifiable Artist-side pointer when a hub term is deleted. |

Artist reads run under `extrachill_artist_contract_run()`, backed by `ec_with_blog()`. Network wires up identity-cache invalidation separately because profile and term writes can originate on any blog. The contract itself adds no hooks. Hub-binding mutations and their lock stay in Artist Platform.

## The Shop contract: `extrachill-shop/contract.php`

`extrachill_shop_published_seller_product_count()` reads published products by typed seller ID without loading WooCommerce. It returns a count for a list of sellers of one type, or 0/1 for a single seller when only existence matters. The contract owns the seller metadata query; consumers still decide which seller IDs to query and whether to cache the result.
## Community and News Wire contracts

| Site | Helper | Returns |
|---|---|---|
| `community` | `extrachill_community_artist_discussions()` | Artist archive URL, artist name and up to four topic cards, or `null` when the destination is unavailable |
| `community` | `extrachill_community_has_composer_term()` | Whether the exact destination entity term exists |
| `community` | `extrachill_community_stats()` | The five totals `extrachill/community-get-stats` returns, or `WP_Error` when a read fails |
| `wire` | `extrachill_wire_legacy_post_target()` | Published slug and post type for a legacy redirect, or `null` when it cannot resolve |
## The Community contract: `extrachill-community/contract.php`

The loader registers this contract as `community`. `ec_community_has_published_contribution()` checks for a published bbPress topic or reply by a given user in a UTC observation window (inclusive start, exclusive end). It returns a boolean and keeps the Community query and its blog context out of the Analytics signup-cohort report.
## Community and Newsletter contracts

- `extrachill_community_published_forum_source()` reads standard published post fields on Community, including bbPress content, for callers that have already authorized the source. A closed topic is not `publish`. `extrachill_community_member_title()` reads Community's custom member title from network-wide usermeta without switching.
- `extrachill_newsletter_get_recent_snapshot()` serves the network snapshot and rebuilds it on the owner site on a cache miss. `extrachill_newsletter_get_operation_campaign_record()` validates the operation's identity and returns only the record and effect state needed for replay and reconciliation. Creating drafts and invoking Sendy require Newsletter's real runtime; the authorized worker dispatches that step to the owner via a short-lived, signed REST handoff instead of registering the post type on the worker.
- Shop validates event IDs with `extrachill_events_event_exists()` on Events. Drafts and other non-public event statuses are accepted for fee setup.

## Adding a contract

1. Create `<plugin>/contract.php` with an `ABSPATH` guard, a sentinel constant with an early return, and every function and constant inside its own existence guard.
2. Move the helper bodies into it, then `require_once` the contract from the files that used to declare them and from the plugin's main file.
3. Register it by adding an entry to `ec_default_site_contracts()` in extrachill-network. For a temporary or experimental contract, use the `ec_site_contracts` filter from an mu-plugin instead.
4. Make sure test runtimes for consumer plugins have the contract file at `WP_PLUGIN_DIR/<plugin>/contract.php`. For managed WP Codebox suites, mount the owner as an inactive extra plugin: `wp_codebox_extra_plugins: [ { "source": "../<plugin>", "slug": "<plugin>", "activate": false } ]`.
5. Extend `tests/site-contracts-smoke.php` (loads on a blog without the owner, double load, no hooks, real values, boot cost), and add one test per migrated call site in the consumer plugin.

## Boot cost

Run `php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 tests/site-contracts-smoke.php`. The smoke reports CPU time for the loader, the contracts, and the ability publisher's hook registration and normal-request guard. The combined target is under 1 ms with cached bytecode; timing is informational. Without CLI OPcache, behavior is still tested and timing is reported as cold.

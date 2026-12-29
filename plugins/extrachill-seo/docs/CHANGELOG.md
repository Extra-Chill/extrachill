# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0).

## [0.22.1] - 2026-12-29

### Fixed
- make permanent redirects from 404s cacheable

## [0.22.0] - 2026-12-29

### Added
- consume Data Machine term merge hooks

## [0.21.7] - 2026-12-27

### Fixed
- use the assigned venue and room in event schema

## [0.21.6] - 2026-12-26

### Changed
- delete finished cron, credential, key and term cleanups

## [0.21.5] - 2026-12-26

### Fixed
- fix 70 hidden PHPStan findings and delete the baseline

## [0.21.4] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [0.21.3] - 2026-12-23

### Changed
- retire festival_wire after migration (Release 2)

## [0.21.2] - 2026-12-22

### Fixed
- resolve namespaced functions by full name

## [0.21.1] - 2026-12-21

### Fixed
- align sitemap health assignments

## [0.21.0] - 2026-12-20

### Added
- artist site contract

## [0.20.0] - 2026-12-20

### Added
- register news_wire alongside festival_wire with gated migration

## [0.19.3] - 2026-12-17

### Fixed
- include native ticket offers in Event JSON-LD

## [0.19.2] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.19.1] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.19.0] - 2026-12-12

### Added
- drop past events from the sitemap after 14 days while keeping them indexable

## [0.18.7] - 2026-12-11

### Changed
- cache the recurring-event exclusions and build the upcoming snapshot in one query

## [0.18.6] - 2026-12-05

### Fixed
- stop advertising shortlink and per-post feed URLs to crawlers

## [0.18.5] - 2026-12-05

### Fixed
- crawl-safe login-intent links; disallow login endpoints in robots.txt

## [0.18.4] - 2026-12-05

### Fixed
- rename upcoming sitemap provider to letters-only 'upcoming' so child sitemaps route

## [0.18.3] - 2026-12-05

### Changed
- serve upcoming-events sitemap index from cached snapshot

## [0.18.2] - 2026-12-01

### Fixed
- resolve PHPStan findings for Data Machine settings cache and offer-URL callbacks

## [0.18.1] - 2026-11-30

### Fixed
- disallow crawling prefilled event submission URLs
- stop blocking AI crawlers by default
- resolve @extrachill workspace packages via file: specs

## [0.18.0] - 2026-11-28

### Added
- performer kind on artist profiles (music | comedy) drives schema type

## [0.17.0] - 2026-11-28

### Added
- serve agent discovery at /llms.txt

## [0.16.1] - 2026-11-28

### Fixed
- emit individual event performers from artist terms

## [0.16.0] - 2026-11-27

### Added
- keyed partner-scoped venue events API for partner websites
- index only the next K recurring artist+venue occurrences and link the artist hub
- noindex and drop from sitemaps events that ended more than 180 days ago

### Fixed
- exclude jsconfig.json from the release package
- prioritize upcoming event sitemap discovery

## [0.15.1] - 2026-11-16

### Fixed
- link internal pages at their canonical slashless URL

## [0.15.0] - 2026-11-15

### Added
- smart app banner and Android app prompt gated on store IDs

## [0.14.21] - 2026-11-14

### Changed
- the extrachill.link cutover is permanent; storage migration deleted

## [0.14.20] - 2026-11-14

### Changed
- the owner reference is the only artist↔page binding

## [0.14.19] - 2026-11-06

### Fixed
- sample each blog's live sitemap index in network health check

## [0.14.18] - 2026-11-05

### Changed
- resolve in-repo validation dependencies by path, not archived repos

## [0.14.17] - 2026-11-02

### Changed
- move scripts-30+ consumers to @wordpress/scripts ^37

## [0.14.16] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url

## [0.14.15] - 2026-10-31

### Changed
- consume in-tree @extrachill packages via local_workspace_dependencies

## [0.14.14] - 2026-10-24

### Fixed
- register sparse-term clause only for sitemap queries

## [0.14.13] - 2026-10-23

### Fixed
- keep noindexed sparse terms out of taxonomy sitemaps

## [0.14.12] - 2026-10-22

### Fixed
- Fix canonical test isolation and schema event fixture

## [0.14.11] - 2026-10-03

### Fixed
- cook extrachill-seo

## [0.14.10] - 2026-10-01

### Fixed
- publish price 0 for free events
- own the single Event entity; add venue url + geo to location
- fall back to the singular og:image for Event image

## [0.14.9] - 2026-09-25

### Fixed
- skip sites with sitemaps disabled in the sitemap health check

## [0.14.8] - 2026-09-23

### Fixed
- follow the serving site's Link Page post type for ProfilePage schema

## [0.14.7] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.14.6] - 2026-09-21

### Fixed
- unblock release lint gate — drop unused phpcompatibility-wp dependency, clear/baseline findings

## [0.14.5] - 2026-09-21

### Changed
- adopt the shared Homeboy release train
- delegate IndexNow delivery

### Fixed
- resolve event JSON-LD @type from event_type taxonomy
- decode HTML entities once at the JSON-LD serialization boundary
- stop publishing affiliate ticket URL in Event JSON-LD offers.url

## [0.14.4] - 2026-07-26

### Fixed
- suppress canonical output on 404s

## [0.14.3] - 2026-07-12

### Changed
- migrate network settings menu to EXTRACHILL_NETWORK_MENU_SLUG (#44)
- adopt shared Grid/.ec-card-grid primitive for Audit cards

### Fixed
- resolve PHPCS errors blocking release gate

## [0.14.2] - 2026-06-27

### Fixed
- derive meta description for block-rendered pages (empty post_content)

## [0.14.1] - 2026-06-27

### Fixed
- resolve unqualified WP_Post check suppressing meta/og descriptions

## [0.14.0] - 2026-06-21

### Added
- coverage/opportunity auditor
- conversion outcome tracking

### Fixed
- expose active-redirect lookup helper for 404 reporting

## [0.13.4] - 2026-06-17

### Fixed
- guard null queried object on non-singular SEO contexts

## [0.13.3] - 2026-06-16

### Changed
- Internal improvements

## [0.13.2] - 2026-06-15

### Changed
- sync package-lock.json with @wordpress/scripts@30 deps for npm ci
- pin ajv ^8 to fix wp-scripts webpack build on Node 25

### Fixed
- guard ability category registration against double-fire _doing_it_wrong notice

## [0.13.1] - 2026-06-15

### Fixed
- harden search-crawl defense against non-compliant bots

## [0.13.0] - 2026-06-13

### Added
- honor datamachine_indexnow_skip_auto_submit for bulk ops

### Changed
- dedupe SEO schema builders, name closures, externalize org config (closes #18)

## [0.12.0] - 2026-05-30

### Added
- add sitemap health guardrail asserting core sitemaps serve 200

### Changed
- apply WPCS array formatting to seo abilities registration

## [0.11.2] - 2026-05-30

### Changed
- Internal improvements

## [0.11.1] - 2026-05-17

### Fixed
- stop noindexing past event pages

## [0.11.0] - 2026-05-16

### Added
- emit schema.org Event JSON-LD on single-event pages

## [0.10.1] - 2026-05-10

### Changed
- migrate from @extrachill/api-client to wp-native-client

### Fixed
- consume data-machine-events public integration API

## [0.10.0] - 2026-04-25

### Added
- feat(open-graph): add singular OG image filter for plugin overrides

## [0.9.8] - 2026-04-02

### Changed
- use datamachine_get_event_timing() core primitive for noindex
- use ec_users_get_event_timing() for past event detection

### Fixed
- noindex past events to reduce crawl surface
- disambiguate event title tags with venue, city, and date

## [0.9.7] - 2026-03-30

### Added
- Taxonomy fallback redirect for deleted tag archives — automatically redirects `/tag/{slug}/` to the correct artist, venue, or festival archive when the slug exists in those taxonomies

### Fixed
- update changelog for release

## [0.9.5] - 2026-03-26

### Changed
- update shared components for edge shell rename

## [0.9.4] - 2026-03-25

### Changed
- Update SEO details surfaces to shared panel hierarchy

## [0.9.3] - 2026-03-25

### Changed
- Adopt shared shell wrapper in SEO admin

## [0.9.2] - 2026-03-25

### Changed
- reuse shared media field in seo

## [0.9.1] - 2026-03-25

### Changed
- use shared seo admin primitives

## [0.9.0] - 2026-03-18

### Added
- add ec_seo_render_head() for standalone templates

### Changed
- add homeboy.json for release/deploy automation
- chain legacy date-prefix redirects through redirect rules table

## [0.8.6] - 2026-03-09

### Changed
- Add bare date-prefix redirects for /YYYY/MM/slug URLs
- Add dynamic robots.txt via WordPress robots_txt filter

### Fixed
- Fix og:image missing on subsites and add taxonomy term image filter

## [0.8.5] - 2026-03-03

### Removed
- Remove RSD (xmlrpc) discovery link from head to reduce nginx error log noise

## [0.8.4] - 2026-03-02

### Fixed
- Use wp_loaded hook for sitemap provider registration to fix multisite compatibility

### Refactored
- Remove skip_meta_description and skip_canonical filters

### Refactored
- Add custom sitemap provider with extrachill_seo_sitemap_urls filter

### Refactored
- Add extrachill_seo_canonical_url filter for plugin canonical overrides

### Refactored
- Add extrachill_seo_meta_description filter for plugin description overrides

### Refactored
- Centralize SEO output with filter-driven architecture

## [0.8.3] - 2026-03-01

- feat: add extrachill_seo_skip_canonical filter and extrachill_seo_open_graph_data filter for plugin overrides

## [0.8.2] - 2026-03-01

### Fixed
- Update event post type archive check from `datamachine_events` to `data_machine_events` to match upstream rename

## [0.8.0] - 2026-01-23

- Add WordPress 6.9 Abilities API integration with 6 SEO abilities
- Add redirect link detection audit check for internal 301/302 redirects

## [0.7.1] - 2026-01-22

- Remove duplicate REST route registration - /seo/config endpoint now solely in extrachill-api

## [0.6.1] - 2026-01-07

### Added
- Network SEO config saving via REST: `PUT /extrachill/v1/seo/config` (updates Default OG image + IndexNow key stored as site options).
- React Config panel for network settings (media picker for Default OG image + IndexNow key input), rendered alongside the Audit dashboard.

### Changed
- Consolidated the network admin page into a single React app mount (`#extrachill-seo-admin-app`) and localized both `auditData` and `configData`.
- Removed the legacy config form + vanilla JS media picker assets after migrating config editing into React.
- Updated audit dashboard card severity styling and markup (`error` → `high`, className normalization).

## [0.6.0] - 2026-01-07

### Added
- React-based SEO Audit dashboard (built to `build/seo-admin.js`) using shared `@extrachill/components` styles.
- Initial audit-state hydration for the admin app via localized `auditData` passed to `ecSeoAdmin`.
- Cross-site canonical authority support for taxonomy archives in canonical link output, Open Graph canonical URL, and WebPage schema URL/`@id` via `ec_get_canonical_authority_url()`.

### Changed
- Replaced the legacy PHP-rendered + vanilla JS Audit tab UI (`inc/admin/admin-scripts.js`) with a React mount point (`#extrachill-seo-audit-app`) and build asset enqueueing using `build/seo-admin.asset.php`.

## [0.5.3] - 2026-01-06

### Added
- Network admin audit UI "View Details" panel with per-issue pagination and JSON export.
- New `EventVenue` schema output on `venue` taxonomy archives.
- New `Organization`/`Person` schema output on `promoter` taxonomy archives.

### Changed
- Added paginated data accessors for audit checks (missing excerpts, missing alt text, missing featured images, broken images, broken internal links, broken external links) to support per-issue drilldowns.
- Updated network admin page hook slug check to `extra-chill-multisite_page_extrachill-seo` for correct asset enqueueing.

## [0.5.2] - 2026-01-04

### Changed
- Updated breadcrumb home item from "Home" to "Extra Chill" to align with visual breadcrumbs.

### Added
- `extrachill_seo_breadcrumb_items` filter allowing site-specific plugins to override breadcrumb items for schema output to align with visual breadcrumbs.

## [0.5.1] - 2026-01-02

### Fixed
- Restricted event-specific archive and taxonomy title formats to only apply on the `events` subdomain (ID 7), preventing incorrect titles on other network sites that may share similar taxonomy names.

## [0.5.0] - 2026-01-02

### Added
- `MusicGroup` schema for Artist Profiles (`artist_profile`) including bio, genre, and social links.
- `ProfilePage` schema for Artist Link Pages (`artist_link_page`) referencing the associated `MusicGroup`.
- `subOrganization` support to Organization schema, listing all network sites derived from canonical blog-ids.php.
- Network-wide canonical and meta descriptions for login and password reset pages (canonicalized to community site).
- Article schema enhancements: description from excerpt and custom fields (`articleSection`, `keywords`) for `festival_wire` posts.

### Changed
- Simplified author breadcrumbs by removing the redundant "Authors" parent item.

## [0.4.1] - 2025-12-24

### Added
- Custom title format for datamachine_events post type archive: "Live Music Calendar"
- Custom title format for event-related taxonomies (location, festival, venue, promoter, artist): "{Term Name} Live Music Calendar"

## [0.4.0] - 2025-12-23

### Added
- Complete SEO audit system with REST API endpoints for running audits across the multisite network
- Tabbed network admin interface with Audit and Config tabs
- Six SEO health checks:
  - Posts missing excerpts (poor meta descriptions)
  - Images missing alt text
  - Posts without featured images
  - Broken images (missing featured attachments + 404 URLs in content)
  - Broken internal links (within network domains)
  - Broken external links (outside network domains)
- Full audit mode: synchronous audit of all sites (may timeout on large networks)
- Batch audit mode: progressive processing with real-time progress tracking for HTTP-based checks
- Continue audit functionality: resume long-running batch audits from where they left off
- Real-time dashboard cards with per-site breakdowns and severity color coding
- REST API endpoints:
  - `POST /extrachill/v1/seo/audit` - Start full or batch audit
  - `GET /extrachill/v1/seo/audit/status` - Get current audit status
  - `POST /extrachill/v1/seo/audit/continue` - Continue batch audit
- Audit results storage via network site options with status tracking
- Per-site post type support via `extrachill_get_site_post_types()` integration
- JavaScript admin interface for REST API communication with loading states and progress indicators
- Styling for audit dashboard cards, progress bar, and tabbed interface

### Changed
- Restructured network admin settings page with tabbed navigation
- Network admin menu item renamed from "SEO Settings" to "SEO"
- IndexNow error logging removed (cleanup)
- Audit components loaded unconditionally for REST API endpoint availability

## [0.3.2] - 2025-12-23

### Added
- Comprehensive error logging for IndexNow API submissions (status transitions, configuration errors, request/response details)
- Configuration section in README documenting network settings for Default OG Image and IndexNow Key

### Changed
- Clarified IndexNow documentation to explicitly state static key file requirement at domain root

## [0.3.1] - 2025-12-22

### Added
- Media picker UI for default OG image selection in network settings (replaces number input with interactive WordPress media library picker)
- Support for additional post types in article schema: 'festival_wire' (NewsArticle) and 'ec_doc' (TechArticle) with configurable schema type mapping
- Search URL handling in breadcrumb schema for proper search result breadcrumbs

### Changed
- Removed Yoast SEO disable code from main plugin file (no longer needed post-Yoast removal)
- Updated IndexNow integration: removed the dynamic key file endpoint (still requires hosting static `/{key}.txt` at the domain root) and added pings on published post updates
- Refactored schema base URLs to distinguish site-specific URLs (per-domain) from organization URLs (extrachill.com) for accurate cross-site schema references
- Updated PLAN.md documentation: version bump to 0.3.0, removed Yoast references, streamlined deployment checklist

### Fixed
- Schema website name now uses site-specific blog name instead of global organization name for better per-site accuracy

## [0.3.0] - 2025-12-22

### Added
- IndexNow integration with network setting for API key, verification endpoint, and automatic URL pings on content changes
- Network admin settings page under existing multisite menu for SEO configuration
- Configurable default OG image via network setting instead of hardcoded URL
- Enhanced front page title formatting with site tagline support
- Improved blog page title handling for better SEO context

### Changed
- Updated documentation (CLAUDE.md, PLAN.md) to reflect implemented features
- Refactored title generation logic in meta-tags.php for consistency

## [0.2.0] - 2025-12-22

### Added
- IndexNow integration (`inc/core/indexnow.php`): `/{key}.txt` endpoint and URL pings on publish/unpublish/delete.
- Network SEO settings page under the existing `extrachill-multisite` menu (`inc/admin/network-settings.php`).
- Network settings storage via site options (`inc/core/settings.php`) for IndexNow key and default OG image attachment ID.
- Slug-based site suffix logic in `inc/core/meta-tags.php` using canonical multisite helpers.

### Changed
- Front page titles now output `Site Title - Tagline` (if tagline exists).
- Default OG image is now controlled via a network setting instead of a hardcoded URL.
- Updated `composer.json` lint scripts (`lint:php` and `lint:fix`) to ignore `vendor/*` and `build/*` directories during PHP code sniffing.

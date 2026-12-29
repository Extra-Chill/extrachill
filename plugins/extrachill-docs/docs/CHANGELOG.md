# 0.4.0 - Apr 19, 2026

## [0.21.0] - 2026-12-29

### Added
- open the network menu from the site title on every site

### Changed
- remove legacy forum upvotes

## [0.20.3] - 2026-12-26

### Changed
- delete the finished sync and stray-post cleanups
- delete finished source-key, local-scene and image-vote migrations

## [0.20.2] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [0.20.1] - 2026-12-24

### Fixed
- call the wire News Wire in every reader-facing label

## [0.20.0] - 2026-12-23

### Added
- check changed docs claims against source before auto-merge

## [0.19.2] - 2026-12-23

### Fixed
- make section links work in help articles

## [0.19.1] - 2026-12-22

### Fixed
- stop core search rules hijacking pages under /search/

## [0.19.0] - 2026-12-22

### Added
- send editorial submissions to the team channel from the main site

## [0.18.0] - 2026-12-22

### Added
- send docs feedback to the team channel

## [0.17.3] - 2026-12-22

### Fixed
- report when packaged plugin docs disappear

## [0.17.2] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.17.1] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.17.0] - 2026-12-11

### Added
- split team role into pending / active / alumni with automatic lifecycle

## [0.16.6] - 2026-12-07

### Fixed
- make Studio docs public and propagate platform-map status changes

## [0.16.5] - 2026-12-05

### Fixed
- cover booking in the events docs run; document adding a plugin
- cover link pages in the artist-platform docs run

## [0.16.4] - 2026-12-05

### Fixed
- give the community maintenance run an 80-turn budget

## [0.16.3] - 2026-12-02

### Fixed
- tell the users Docs Agent Google sign-in is always available

## [0.16.2] - 2026-11-29

### Fixed
- align phase 2 plugin media queries with breakpoint tokens

## [0.16.1] - 2026-11-29

### Fixed
- migrate artist platform, link pages, and docs buttons

## [0.16.0] - 2026-11-29

### Changed
- remove Artist Dispatch

## [0.15.0] - 2026-11-28

### Added
- collect feedback on docs articles

## [0.14.1] - 2026-11-28

### Fixed
- render managed section landing pages from code

## [0.14.0] - 2026-11-28

### Added
- add event type filtering to the public calendar feed

## [0.13.3] - 2026-11-25

### Fixed
- skip README.md and other unmappable docs files instead of importing stray posts

## [0.13.2] - 2026-11-21

### Changed
- nightly network-wide Docs Agent maintenance run

## [0.13.1] - 2026-11-16

### Fixed
- merch sellers pay card processing

## [0.13.0] - 2026-11-16

### Added
- per-ticket service fee that keeps venues at full ticket price

## [0.12.6] - 2026-11-15

### Fixed
- name both checkout legal links in the shop Docs Agent prompt

## [0.12.5] - 2026-11-15

### Fixed
- keep documented shop fee values in Docs Agent maintenance

## [0.12.4] - 2026-11-15

### Fixed
- pin Docs Agent fcc284b and title docs PRs by component

## [0.12.3] - 2026-11-15

### Fixed
- give the shop maintenance run an 80-turn budget

## [0.12.2] - 2026-11-15

### Fixed
- scope runner briefs to the component and pin Docs Agent cbac654

## [0.12.1] - 2026-11-14

### Changed
- run newsletter docs as maintenance now that its pages exist

## [0.12.0] - 2026-11-10

### Added
- raise MCP ceiling to public with signed-in guard and entitlement seam

## [0.11.2] - 2026-11-05

### Changed
- resolve in-repo validation dependencies by path, not archived repos

## [0.11.1] - 2026-11-02

### Fixed
- load the ability category file again

## [0.11.0] - 2026-11-02

### Added
- publish docs through Markdown Database Integration

## [0.10.2] - 2026-11-01

### Changed
- consolidate and pin docs-agent workflows

## [0.10.1] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url

## [0.10.0] - 2026-10-22

### Added
- ask "Did this help?" at the end of docs articles

## [0.9.0] - 2026-10-11

### Added
- deterministic voice check for end-user help articles

## [0.8.0] - 2026-10-11

### Added
- publish installed plugins' user docs as pages

### Fixed
- report same-slug conflicts instead of duplicating pages

## [0.7.3] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.7.2] - 2026-09-21

### Changed
- adopt the shared Homeboy release train

## [0.7.1] - 2026-09-11

### Fixed
- register rewrite rules for top-level pages, not just children

## [0.7.0] - 2026-09-08

### Changed
- remove repo sync subsystem

## [0.6.1] - 2026-08-22

### Fixed
- regenerate docs with corrected transformer

## [0.6.0] - 2026-08-04

### Added
- support team-only documentation

## [0.5.7] - 2026-07-30

### Fixed
- strip source titles from synced docs

## [0.5.6] - 2026-07-30

### Fixed
- normalize docs sync ability failures

## [0.5.5] - 2026-07-21

### Fixed
- compile synced page rewrites first

## [0.5.4] - 2026-07-21

### Fixed
- prioritize synced documentation pages

## [0.5.3] - 2026-07-21

### Fixed
- resolve PHPCS + ESLint errors blocking release preflight
- restore production documentation sync
- make responsive card grids overflow-safe (min(100%, floor))

## [0.5.2] - 2026-06-15

### Fixed
- register extrachill-docs ability category to stop _doing_it_wrong notice

## [0.5.1] - 2026-06-15

### Fixed
- register upsert-doc-page ability on wp_abilities_api_init

## [0.5.0] - 2026-06-13

### Changed
- Platform taxonomy terms now derived from `ec_get_blog_ids()` (canonical multisite source of truth) instead of hardcoded list
- Renamed `ec_docs/artist-platform/` → `ec_docs/artist/` and `ec_docs/events-calendar/` → `ec_docs/events/` to match canonical slugs
- Removed phantom platform terms (stream, horoscopes) and added missing ones (wire, studio)
- Updated plugin requirements: PHP 8.2+, WordPress 6.9+

### Removed
- Legacy `build.sh` (replaced by homeboy build system)
- Legacy `.buildignore` (homeboy uses `homeboy.json` config)

### Added
- `homeboy.json` portable component config for standardized build/deploy
- `extrachill_docs_get_seed_slugs()` and `extrachill_docs_get_platform_label()` helper functions

# 0.3.3 - Jan 04, 2026

### Added
- Comprehensive breadcrumb schema support for SEO, aligning visual and search engine breadcrumbs
- New user documentation: Artist Merch Store management, Artist Roster management, and User Profile setup
- Community documentation: detailed guides for sharing music, notifications, and upvoting system
- Events calendar documentation: guide for submitting events and using calendar filters

### Changed
- Refined community forum documentation with updated terminology (Gutenberg block editor) and inline reply features
- Updated AI Chat documentation to reflect multi-turn conversation capabilities and sequence-based tool usage
- Expanded Artist Platform "Getting Started" guide with detailed sign-in flow and Google integration steps

### Maintenance
- Updated CLAUDE.md and README.md with current version and architectural details
- Standardized documentation formatting across all new platform guides

# 0.3.2 - Dec 31, 2025

### Added
- Artist platform documentation: artist access requirements, creating artist merch store, managing roster, managing artist profile
- Community documentation: getting started guide, notifications system
- Events calendar documentation: submitting an event, using calendar filters

### Changed
- Post meta filter now uses `extrachill_post_meta_parts` hook returning `['published', 'updated']` instead of hiding all metadata
- Improved documentation formatting: removed YAML frontmatter, expanded content with better structure
- Updated ec_docs/README.md with clearer file format guidelines and platform directory reference
- Enhanced artist platform docs with detailed join flow, Google sign-in, and editor instructions
- Expanded community docs with block editor features, social platform list, and sharing guidelines

### Maintenance
- Standardized documentation structure across all platform guides
- Added support sections with forum and contact links to all docs

# 0.3.1 - Dec 9, 2025

### Changed
- Simplified table of contents to h2-only headers for cleaner navigation
- Split taxonomy registration into focused files for better code organization
- Updated CSS styling for improved visual consistency

### Maintenance
- Cleaned up Composer dependencies and autoload files
- Removed outdated documentation files via sync process

# 0.3.0 - Dec 9, 2025

### Added
- Dynamic table of contents sidebar with scroll tracking and smooth scrolling
- Recent documentation preview in homepage platform cards
- TOC JavaScript for progressive enhancement on documentation pages
- Platform-based related posts for documentation articles

### Changed
- Homepage platform cards now show recent articles instead of just counts
- Replaced related docs sidebar with table of contents on single doc pages
- Improved documentation upload script with H1 header title parsing
- Updated getting started guide content
- Changed rewrite rule priorities to 'top' for better precedence

### Maintenance
- Updated Composer dependencies

# 0.2.5 - Dec 8, 2025

### Added
- Related documentation sidebar displaying posts from the same platform
- Enhanced CSS styling with design tokens for improved visual consistency
- Dynamic site URL support in breadcrumb navigation
- Custom back-to-home label for documentation pages

### Changed
- Updated breadcrumb functions to use dynamic blog ID detection
- Improved theme integration with sidebar content filters

### Maintenance
- Updated Composer dependencies

# 0.2.4 - Dec 8, 2025

### Added
- Custom URL structure `/{platform-slug}/{doc-slug}/` with new rewrite rules system
- Theme integration filters to hide author meta and related posts for documentation posts
- Enhanced breadcrumb navigation with dynamic blog ID detection and support for single docs and platform archives
- "Getting Started on the Artist Platform" user documentation guide
- 'blog' platform to default platform seeding

### Changed
- Simplified platform seeding by removing descriptions and streamlining data structure
- Disabled default post type/taxonomy rewrites in favor of custom rewrite rules
- Improved sync script `.env` parsing to properly handle quoted values
- Updated breadcrumb functions to use dynamic blog ID instead of hardcoded values

### Maintenance
- Updated Composer dependencies

# 0.2.3 - Dec 8, 2025

### Added
- Homepage intro section with title and description for better user experience
- Breadcrumb navigation integration on documentation homepage

### Changed
- Reorganized homepage rendering code from `inc/home/` to `inc/core/homepage.php` for better file structure
- Updated 'events' platform taxonomy slug to 'events-calendar' for improved URL clarity
- Updated CLAUDE.md with REST API endpoint documentation

### Maintenance
- Updated Composer dependencies

# 0.2.2 - Dec 7, 2025

### Added
- Breadcrumb integration for docs pages with "Extra Chill → Documentation" navigation
- Theme filter hooks for custom breadcrumb trails on homepage

### Changed
- Updated CLAUDE.md with current architecture and file structure documentation
- Removed outdated artist platform documentation files
- Minor formatting updates to main plugin file

### Maintenance
- Updated Composer dependencies

# 0.2.1 - Dec 7, 2025

### Changed
- Simplified platform seeding by removing descriptions and unused platforms (Getting Started, Your Account)
- Updated homepage to only display platforms with published documentation for cleaner navigation
- Added .gitignore to exclude build/, vendor/, and .env files
- Updated CLAUDE.md documentation to reflect platform changes

# 0.2.0 - Dec 7, 2025

### Added
- Documentation sync system for publishing user docs to WordPress
- Bash sync script (`scripts/sync.sh`) with environment variable support
- PHP upload script (`scripts/upload.php`) with frontmatter parsing
- WordPress REST API client (`scripts/WordPressClient.php`) for authenticated requests
- File finder utility (`scripts/FileFinder.php`) for recursive markdown discovery
- User documentation structure (`ec_docs/`) as source of truth
- Artist platform guides: link page creation and advanced features
- Documentation guidelines and sync process instructions

# 0.1.1 - Dec 7, 2024

### Changed
- Version bump to 0.1.1 following initial 0.1.0 release
- modernize repo: remove legacy build, add homeboy config, version bump 0.4.0
- Remove stream from docs platform taxonomy seed
- remove chat platform docs (chat.extrachill.com deprecated)
- Remove vendor directory from git tracking
- update
- added .gitignore
- Initial release: extrachill-docs v0.1.0

# 0.1.0 - Dec 7, 2024

### Added
- Complete documentation platform implementation
- ec_doc custom post type with hierarchical support
- ec_doc_platform taxonomy with default platform seeding
- Homepage platform cards for navigation
- Clean URL structure (/platform-slug/doc-slug/)
- Conditional asset loading with cache busting
- Plugin activation hook with rewrite rule flushing
- one-shot CLI migration of 16 ec_doc posts to hierarchical pages
- upsert-doc-page ability + scheduled cron + edit lockdown
- feat(docs-agent): register 'docs' execution mode with editorial voice rules

### Fixed
- derive platform terms from canonical multisite site map

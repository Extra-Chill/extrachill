# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.30.0] - 2026-12-29

### Added
- open the network menu from the site title on every site

## [0.29.0] - 2026-12-27

### Added
- make the homepage a router to the whole network

## [0.28.0] - 2026-12-27

### Added
- show the network dropdown on inside pages

## [0.27.0] - 2026-12-27

### Added
- add My Articles with status and views

## [0.26.5] - 2026-12-26

### Changed
- read homepage city counts and the News Wire card in-process

## [0.26.4] - 2026-12-26

### Changed
- own the Users, Blog and Booking REST routes

## [0.26.3] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [0.26.2] - 2026-12-24

### Fixed
- call the wire News Wire in every reader-facing label

## [0.26.1] - 2026-12-23

### Changed
- retire festival_wire after migration (Release 2)

## [0.26.0] - 2026-12-22

### Added
- send editorial submissions to the team channel from the main site

## [0.25.5] - 2026-12-22

### Changed
- Rebuilt with homeboy 0.562.2; no source changes

## [0.25.4] - 2026-12-21

### Changed
- remove raw cross-site switches from API, Booking, and Events

## [0.25.3] - 2026-12-21

### Fixed
- model cross-site REST string responses in PHPStan

## [0.25.2] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.25.1] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.25.0] - 2026-12-08

### Added
- show story thumbnails on mobile homepage

## [0.24.3] - 2026-12-06

### Fixed
- read owner activity projections from owner caches instead of cross-site HTTP

## [0.24.2] - 2026-11-29

### Fixed
- align phase 2 plugin media queries with breakpoint tokens

## [0.24.1] - 2026-11-29

### Fixed
- migrate Studio, Blog, Network, and News Wire button classes

## [0.24.0] - 2026-11-29

### Changed
- remove Artist Dispatch

## [0.23.2] - 2026-11-29

### Fixed
- generate readable colors for taxonomy badges

## [0.23.1] - 2026-11-25

### Fixed
- fail fast and negative-cache artist pillar loopbacks

## [0.23.0] - 2026-11-17

### Added
- all activity consumers show forum, blog and event comments

## [0.22.2] - 2026-11-17

### Changed
- single activity feed with comment source

## [0.22.1] - 2026-11-16

### Fixed
- link internal pages at their canonical slashless URL

## [0.22.0] - 2026-11-16

### Added
- public QR generator for musicians, logged-out ads opt-in

## [0.21.0] - 2026-11-15

### Added
- notify authors when main-blog submissions publish

## [0.20.0] - 2026-11-01

### Added
- share the Stories projection network-wide and expose Festival Wire stories

## [0.19.2] - 2026-11-01

### Fixed
- one loopback per taxonomy on a cold event-count cache; cache public cross-site reads

## [0.19.1] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url

## [0.19.0] - 2026-10-31

### Added
- REST-visible Stories abilities for the native app

## [0.18.2] - 2026-10-17

### Changed
- remove login-register comment CTA (moved to extrachill-users)

## [0.18.1] - 2026-10-02

### Fixed
- scope activity title styles away from taxonomy badges

## [0.18.0] - 2026-09-27

### Added
- pitch the Link Page on /power/ to visitors from a Link Page footer

## [0.17.0] - 2026-09-23

### Added
- give the Power page network cards stable analytics CTA ids

## [0.16.2] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.16.1] - 2026-09-21

### Changed
- adopt the shared Homeboy release train

## [0.16.0] - 2026-08-10

### Added
- expose public festival projections

### Changed
- retire artist and festival follow surfaces
- consume owner activity projections

### Fixed
- clear remaining release lint
- restore release lint for entity projections

## [0.15.3] - 2026-08-04

### Changed
- remove artist email-sharing controls

## [0.15.2] - 2026-07-30

### Fixed
- guard artist login redirect
- collapse artist preferences into one notice

## [0.15.1] - 2026-07-29

### Fixed
- satisfy typed receipt contracts
- make entity notification delivery retry-safe

## [0.15.0] - 2026-07-29

### Added
- add artist preference controls

## [0.14.5] - 2026-07-26

### Fixed
- simplify Recently Shipped release rows

## [0.14.4] - 2026-07-26

### Fixed
- remove Recently Shipped category labels

## [0.14.3] - 2026-07-18

### Fixed
- make Artist Dispatch copy artist-friendly

## [0.14.2] - 2026-07-18

### Changed
- adopt versioned geographic holdout lifecycle

### Fixed
- align Artist Dispatch with design system

## [0.14.1] - 2026-07-18

### Changed
- limit Artist Dispatch review queue

## [0.14.0] - 2026-07-18

### Added
- run geographic bridge holdout
- launch Artist Dispatch submissions
- bridge geographic stories to network destinations

### Changed
- Contextualize newsletter copy on entity-tagged stories

## [0.13.0] - 2026-07-15

### Added
- make the homepage a personalized network hub
- add artist event relationship badges

## [0.12.1] - 2026-07-13

### Fixed
- improve artist activity context

## [0.12.0] - 2026-07-13

### Added
- add artist activity timeline

## [0.11.0] - 2026-07-13

### Added
- add artist editorial routers

## [0.10.1] - 2026-07-12

### Fixed
- encode subscription status input (#49)

## [0.10.0] - 2026-07-12

### Added
- add festival subscription updates
- surface festival discussions on pillars (#44)
- compose festival archive pillars (#41)

### Changed
- consume canonical Local Scene

## [0.9.0] - 2026-07-12

### Added
- prioritize users default event market

### Fixed
- restore balanced homepage network grid

## [0.8.0] - 2026-07-12

### Added
- Recently Shipped homepage strip
- restructure homepage as live network dashboard

### Fixed
- make responsive card grids overflow-safe (min(100%, floor))

## [0.7.2] - 2026-06-27

### Changed
- own login/register CTA placement via theme hook
- consume shared network bridge primitive from multisite

## [0.7.1] - 2026-06-20

### Fixed
- differentiate /power hero from homepage + fix stale Austin location

## [0.7.0] - 2026-06-20

### Added
- add open-source/engineering door to /power network map + fix broken vision CTA

## [0.6.8] - 2026-06-20

### Fixed
- reframe /power calendar copy around its real mission

## [0.6.7] - 2026-06-20

### Fixed
- remove false 'independent / not ad buys' claims from /power calendar copy

## [0.6.6] - 2026-06-20

### Fixed
- de-dupe /power pillar titles

## [0.6.5] - 2026-06-20

### Fixed
- center /power section headings + sharpen pillar copy

## [0.6.4] - 2026-06-20

### Fixed
- make /power pillar titles h3 so they don't inherit the section-heading underline

## [0.6.3] - 2026-06-20

### Fixed
- remove inherited accent h2 underline from /power headings

## [0.6.2] - 2026-06-20

### Fixed
- render /power server-side with live design tokens for dark-mode support

## [0.6.1] - 2026-06-20

### Fixed
- correct /power artist benefits — drop per-artist forum and rollout-gated merch claims

## [0.6.0] - 2026-06-19

### Added
- add /power network manifesto landing page composed from pillar pattern + live NetworkStats

## [0.5.1] - 2026-06-15

### Fixed
- stop synthesizing crawlable community search URLs in single-post bridge

## [0.5.0] - 2026-06-13

### Added
- feat(network-bridge): surface artist profile and shop cards on single posts

## [0.4.0] - 2026-05-30

### Added
- add "From Around the Extra Chill Network" bridge on single posts

### Changed
- Rename coauthors REST field to coauthor_profiles to fix REST validation collision

### Fixed
- harden network-bridge type safety (json_encode guard, WP_Term check, cross-plugin function_exists)

## [0.3.15] - 2026-03-27

### Changed
- align homepage breakouts to theme edge shell
- remove shared blocks from blog plugin

## [0.3.14] - 2026-02-12

### Changed
- Remove vendor directory from git tracking
- Test message 1
- Bump version to 0.3.13 - Refactor homepage queries to use REST API
- Bump version to 0.3.12 - Remove redundant artist profile link logic
- Bump version to 0.3.11 - Refine homepage events section description
- Bump version to 0.3.10 - Restrict homepage event discovery to childless location terms
- Bump version to 0.3.9 - Implement dynamic network discovery grid on homepage
- Bump version to 0.3.8 - Refactor homepage CSS and cleanup redundant styles
- Bump version to 0.3.7 - Standardize CSS with theme variables
- Bump version to 0.3.6 - Add homepage search section
- Bump version to 0.3.5 - Refactor homepage to grid layout and add new content sections
- Bump version to 0.3.4 - Add single post share card
- Bump version to 0.3.3 - Add ads filtering, refactor artist profiles, and improve editor styles
- Bump version to 0.3.2 - Add artist profiles, co-authors integration, and admin customizations
- updated about section and some styles
- updated about section on homepage
- Bump version to 0.3.1 - Enhance block system with SSR and documentation
- gitignore node modules...
- Bump version to 0.3.0 - Add Gutenberg blocks system
- Bump version to 0.2.3
- Bump version to 0.2.2
- Bump version to 0.2.1
- Initial commit: extrachill-blog plugin v0.2.0

### Fixed
- Fix profile URL: rename ec_get_user_profile_url to extrachill_get_user_profile_url

## [0.3.13] - 2026-01-05

### Changed
- Refactored `extrachill_blog_get_location_event_counts()` and `extrachill_blog_get_wire_festival_counts()` to use internal REST API requests instead of direct multisite blog switching for better performance and reliability.

## [0.3.12] - 2026-01-05

### Changed
- Removed redundant `artist-profile-link.php` logic in favor of theme-level integration.

## [0.3.11] - 2026-01-05

### Changed
- Refined the events section description on the homepage to emphasize local event discovery and artist submissions.

## [0.3.10] - 2026-01-04

### Fixed
- Restricted homepage event discovery to childless location terms to prevent redundant parent category displays

## [0.3.9] - 2026-01-04

### Added
- Dynamic data-driven discovery components for the homepage network grid
- `extrachill_blog_get_location_event_counts()` function to fetch upcoming event counts from events.extrachill.com (Blog ID 7)
- `extrachill_blog_get_wire_festival_counts()` function to fetch festival wire post counts from wire.extrachill.com (Blog ID 11)
- Taxonomy badges with post counts for `section-events.php` and `section-wire.php`
- Dual-button CTA layouts with flexbox styling for `section-community.php` and `section-artist-platform.php`

### Changed
- Updated homepage architecture from static promotional cards to dynamic network discovery components
- Aligned documentation (CLAUDE.md, README.md, homepage-system.md) with new dynamic functionality

## [0.3.8] - 2026-01-02

### Changed
- Refactored homepage CSS for improved maintainability and adherence to theme standards
- Cleaned up redundant search and newsletter form styles in `assets/css/home.css`
- Standardized typography and spacing for 3x3 grid headers using theme variables
- Optimized homepage thumbnail hover effects and card transitions

## [0.3.7] - 2026-01-02

### Changed
- Migrated all homepage CSS styles to use theme-provided CSS custom properties (variables) for consistent typography, spacing, and colors
- Refactored `assets/css/home.css` with modernized layout patterns (CSS Grid) and improved responsiveness
- Updated homepage network cards with enhanced hover states and standardized padding/margins
- Standardized newsletter form styling within the homepage grid system

## [0.3.6] - 2026-01-02

### Added
- Homepage search section (`section-search.php`) with network-wide search functionality
- CSS styling for homepage search section in `assets/css/home.css`

### Changed
- Integrated search section into the homepage render hook after the grid layout

## [0.3.5] - 2026-01-02

### Added
- New homepage content sections: Artist Platform, Community, Events, Wire, and Docs
- Mobile-first CSS Grid layout for the homepage network section (`home-network-grid`)
- Unified card styling for homepage network components with hover effects and improved accessibility

### Changed
- Refactored homepage layout from flexbox to CSS Grid for better responsiveness and scalability
- Retired the legacy Extra Chill Link promo section in favor of the new Artist Platform component
- Updated About section styling and structure to align with the new grid system
- Updated all Gutenberg blocks to version 1.1.1

## [0.3.4] - 2026-01-02

### Added
- Share card component injected into single posts via `extrachill_after_post_content` (before the newsletter form)
- Frontend share card stylesheet `assets/css/share-card.css` registered on `wp_enqueue_scripts` and enqueued only on single posts

### Changed
- Homepage system documentation: updated archive filter bar ownership to the theme’s universal filter bar component

## [0.3.3] - 2025-12-20

### Added
- Mediavine blocklist rules for blog-specific ad filtering via `extrachill_should_block_ads` filter hook
- Blocks ads on homepage, pages, and search results; allows ads on archives

### Changed
- Refactored artist profile link integration to use centralized `ec_get_artist_profile_by_slug()` function for code reuse across sites
- Updated artist profile button hook from `extrachill_archive_filter_bar` to `extrachill_archive_header_actions` for improved theme integration
- Improved artist profile link component with enhanced type checking and security

### Fixed
- Placeholder text styling in trivia block editor using CSS variables for consistent appearance

## [0.3.2] - 2025-12-16

### Added
- Artist profile integration on taxonomy archives with cross-site profile linking to artist.extrachill.com
- Co-Authors Plus integration with REST API support and selective style loading
- Admin customizations removing navigation menus from theme customizer on blog sites
- Comprehensive homepage system documentation in docs/homepage-system.md

### Changed
- Updated about section bio text to highlight open-source platform positioning
- Simplified homepage about section CSS styling for cleaner presentation
- Removed unused section-more-recent-posts.php template from homepage system

### Fixed
- Proper integration hooks for new core functionality

## [0.3.1] - 2025-12-12

### Added
- Comprehensive block documentation in `docs/blocks.md` with usage guides for all 7 Gutenberg blocks
- Server-side rendering support with `render.php` files for all blocks
- Client-side interactivity with `view.js` scripts for enhanced user experiences
- Package dependency locking with `package-lock.json`

### Changed
- Migrated all blocks from `index.php` to `render.php` for proper WordPress server-side rendering
- Enhanced CLAUDE.md with detailed block descriptions and build process documentation
- Updated README.md to highlight Gutenberg blocks functionality
- Simplified webpack configuration by removing unnecessary copy operations
- Removed legacy assets directories and old block structure files

### Fixed
- Improved block asset management and loading performance
- Better separation of server-side and client-side block functionality

## [0.3.0] - 2025-12-11

### Added
- Complete Gutenberg blocks system with 7 interactive community engagement blocks
- Band Name Generator block for random band name generation
- Rapper Name Generator block for random rapper name generation
- Image Voting block with email capture functionality
- Trivia block with interactive questions and scoring
- AI Adventure block with branching text-based adventure game
- AI Adventure Path and Step components for adventure game structure
- Webpack configuration extending @wordpress/scripts defaults
- Package.json with WordPress scripts dependencies
- Enhanced newsletter form styling with input and button styles
- Block registration system supporting both development and production environments

### Changed
- Updated plugin description to include Gutenberg blocks functionality
- Enhanced .gitignore to exclude node_modules/, vendor/, and build/ directories
- Updated CLAUDE.md with comprehensive block documentation

## [0.2.3] - 2025-12-10

### Added
- .gitignore file to exclude build/ and vendor/ directories
- Responsive CSS styles for newsletter signup form on mobile devices
- Comprehensive newsletter grid section styles with proper typography and layout

### Changed
- Replaced hardcoded blog IDs with dynamic ec_get_blog_id() function calls for better multisite compatibility
- Replaced hardcoded URLs with ec_get_site_url() function calls in hero section navigation
- Updated newsletter archive link to use dynamic site URL function
- Added network-dropdown-target class to blog breadcrumb for enhanced navigation

### Fixed
- Proper blog switching logic with conditional restore_current_blog() to prevent errors when blog ID functions are unavailable

## [0.2.2] - 2025-12-07

### Added
- Breadcrumb integration for blog archive (/blog) with network dropdown support

### Changed
- Updated blog archive URL from /all to /blog across navigation and templates
- Updated CLAUDE.md version to 0.2.2

### Fixed
- Proper global $post handling in homepage template loops (section-3x3-grid.php, section-more-recent-posts.php)

## [0.2.1] - 2025-12-07

### Added
- Newsletter subscription form integration in homepage 3x3 grid
- Recent newsletters display from newsletter.extrachill.com (blog ID 9)
- Comprehensive README.md with features and development documentation

### Changed
- Replaced community activity section with newsletter-focused content
- Simplified extrachill.link promo section (removed features list, streamlined design)
- Reorganized homepage layout (moved extrachill.link promo to final section)
- Updated homepage CSS for new layout structure (renamed classes, adjusted spacing)
- Updated build artifacts and vendor metadata

### Removed
- Community activity rendering from homepage 3x3 grid
- Extrachill.link features list and expanded card styling

## [0.2.0] - 2025-12-05

### Added
- `/all` archive route for main blog with AI content exclusion
- Archive query modifications to exclude author ID 39 (AI-generated content)
- Archive template routing to theme's archive.php
- Query variable registration for `extrachill_blog_archive`

### Removed
- Blog button from homepage hero section

### Changed
- Updated archive routing @since tags to reflect 0.2.0

## [0.1.0] - 2025-11-XX

### Added
- Initial plugin release
- Secondary header navigation with category links (Latest, Interviews, Reviews)
- Homepage hero section with personalized welcome messages and site navigation buttons
- 3x3 grid layout for interviews and live music reviews
- Recent posts section with content exclusion logic
- Extrachill.link promotional section
- About section with community links
- Complete homepage styling with responsive design
- Conditional CSS loading for front page only
- Proper WordPress hooks integration

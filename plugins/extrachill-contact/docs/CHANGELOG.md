# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.2.13] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [2.2.12] - 2026-12-22

### Changed
- Rebuilt with homeboy 0.562.2; no source changes

## [2.2.11] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [2.2.10] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [2.2.9] - 2026-11-29

### Fixed
- align community, newsletter and contact breakpoints

## [2.2.8] - 2026-11-17

### Changed
- run contact and studio PHPUnit on Docker MySQL, guard against external DB config

## [2.2.7] - 2026-11-17

### Fixed
- make newsletter signup an unchecked opt-in on the contact form

## [2.2.6] - 2026-11-05

### Changed
- resolve in-repo validation dependencies by path, not archived repos

## [2.2.5] - 2026-10-21

### Fixed
- allow contact submissions from cached anonymous pages

## [2.2.4] - 2026-10-11

### Changed
- drop removed homeboy-action expected-commands input

## [2.2.3] - 2026-09-29

### Changed
- port contact tests to WP_UnitTestCase and delete the fake WordPress bootstrap

## [2.2.2] - 2026-09-29

### Changed
- adopt Homeboy review CI

## [2.2.1] - 2026-09-29

### Changed
- drop redundant mail authorization wrappers

## [2.2.0] - 2026-09-27

### Added
- preselect a contact subject from ?subject= and add Link Page topics

## [2.1.6] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [2.1.5] - 2026-09-22

### Changed
- commit the npm lockfile so releases can run
- adopt the shared Homeboy release train

### Fixed
- exclude src/ from release package completeness scope

## [2.1.4] - 2026-09-19

### Fixed
- pass source page and sender name to newsletter subscribe
- report contact submission side effects

## [2.1.3] - 2026-07-12

### Changed
- migrate to extrachill_network_subscribe (#8)

## [2.1.2] - 2026-06-15

### Fixed
- guard ability category registration against double-fire _doing_it_wrong notice

## [2.1.1] - 2026-05-18

### Fixed
- sync block.json version on release so style/script changes bust caches

## [2.1.0] - 2026-05-18

### Added
- register contact-submit ability

### Changed
- migrate contact form to ec_send_email + EC templates
- Migrate documentation to CLAUDE.md pattern
- Update contact form and clean build artifacts
- Update contact form core functionality
- added readme
- Initial commit: ExtraChill Contact Plugin

## v2.0.2
- **UI Refinement**: Replaced custom feedback styling with standard WordPress notice patterns for consistent user experience
- **Backend Consolidation**: Removed local REST API implementation in favor of centralized platform API
- **Integration Cleanup**: Simplified newsletter subscription logic and removed redundant integration filters
- **Documentation Overhaul**: Updated README and CLAUDE.md to fully reflect Gutenberg block architecture and remove legacy shortcode references
- **Asset Updates**: Refreshed compiled production assets

## v2.0.1
- **React Frontend Implementation**: Added complete TypeScript/React frontend with ContactForm component
- **Build System**: Implemented Vite-based build pipeline for compiling React components to IIFE bundles
- **Component Architecture**: Created reusable ContactForm component with Turnstile integration, form validation, and state management
- **Styling System**: Added CSS with Extra Chill design system variables and responsive design
- **TypeScript Integration**: Full type safety with interfaces for props, data structures, and component states
- **WordPress Integration**: Auto-mounting system for seamless integration with Gutenberg blocks

## v2.0.0
- **Major architectural overhaul**: Converted from shortcode-based to Gutenberg block-based contact form
- **Technology shift**: Implemented React-based frontend with REST API backend for headless architecture
- **New file structure**: Added `blocks/contact-form/` directory with block registration, rendering, and editor components
- **REST API implementation**: Added secure form submission endpoint at `extrachill/v1/contact/submit`
- **Email system consolidation**: Moved email handling to dedicated `includes/email-functions.php`
- **CSS rewrite**: Complete styling overhaul with new `.ec-contact-form*` class naming convention
- **Plugin refactoring**: Simplified main plugin file from class-based singleton to procedural registration
- **Breaking change**: Shortcode `[ec_custom_contact_form]` no longer supported - use Gutenberg block instead
- **WordPress version requirement**: Updated minimum requirement to WordPress 6.0 for block support

## v1.0.1
- Improved error handling: Replaced URL parameter-based error messages with proper notice system using `extrachill_set_notice()`
- Streamlined contact form subject options: Removed Press/Media, Artist Platform Support, Community Forum Support, and Account/Login Support options
- Updated CSS styling: Changed submit button colors from CSS variables to hardcoded values for better compatibility
- Documentation improvements: Restructured README with development status section and moved changelog to dedicated docs directory
- Code cleanup: Removed deprecated `display_contact_success_message()` function that displayed inline success/error messages
- Build system updates: Updated build output documentation to reflect current process

## v1.0.0
- Initial release
- Contact form with shortcode support
- HTML email templates with Extra Chill branding
- Sendy newsletter integration
- Cloudflare Turnstile protection
- Responsive CSS styling
- Build system for production deployment

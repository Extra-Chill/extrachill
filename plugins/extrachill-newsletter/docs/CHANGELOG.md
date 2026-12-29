# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.12.0] - 2026-12-29

### Added
- open the network menu from the site title on every site

## [0.11.18] - 2026-12-26

### Changed
- delete finished cron, credential, key and term cleanups

## [0.11.17] - 2026-12-26

### Changed
- own the Studio, AI Adventure and Newsletter REST routes

## [0.11.16] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [0.11.15] - 2026-12-26

### Changed
- Internal improvements

## [0.11.14] - 2026-12-22

### Changed
- Rebuilt with homeboy 0.562.2; no source changes

## [0.11.13] - 2026-12-21

### Changed
- move Phase 4 cross-site work behind owner boundaries

## [0.11.12] - 2026-12-19

### Fixed
- avoid a fatal when the network helper is missing

## [0.11.11] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.11.10] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.11.9] - 2026-12-05

### Changed
- Show plain reader-facing messages for single newsletter signups

## [0.11.8] - 2026-11-29

### Fixed
- align community, newsletter and contact breakpoints

## [0.11.7] - 2026-11-29

### Fixed
- migrate community, newsletter, and events button classes

## [0.11.6] - 2026-11-17

### Fixed
- repoint adapters at current community, newsletter and shop abilities

## [0.11.5] - 2026-11-17

### Fixed
- make newsletter signup an unchecked opt-in on the contact form

## [0.11.4] - 2026-11-15

### Changed
- sidebar reads a newsletter-owned snapshot

## [0.11.3] - 2026-11-14

### Changed
- Run Docs Agent

## [0.11.2] - 2026-11-05

### Changed
- resolve in-repo validation dependencies by path, not archived repos

## [0.11.1] - 2026-11-02

### Fixed
- run managed PHPUnit integration suites and standalone member smoke

## [0.11.0] - 2026-11-01

### Added
- unsubscribe on account deletion and member newsletter preference abilities

## [0.10.1] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url

## [0.10.0] - 2026-10-31

### Added
- tag network links with utm campaign parameters

## [0.9.0] - 2026-10-31

### Added
- send-campaign ability and CLI command (newsletter + cli)

## [0.8.9] - 2026-10-31

### Fixed
- decode entities in newsletter plain text

## [0.8.8] - 2026-10-31

### Changed
- hoist per-plugin workflows to the repo root

## [0.8.7] - 2026-10-22

### Fixed
- default optional ability inputs to empty arrays

## [0.8.6] - 2026-10-21

### Fixed
- allow newsletter subscriptions from cached anonymous pages

## [0.8.5] - 2026-10-15

### Fixed
- surface push errors; DMB is the only owner of Sendy credentials

## [0.8.4] - 2026-10-14

### Fixed
- enable revisions on newsletter post type

## [0.8.3] - 2026-10-11

### Changed
- run on gpt-6-luna

## [0.8.2] - 2026-10-11

### Changed
- Add user docs-agent bootstrap workflow

## [0.8.1] - 2026-09-29

### Changed
- drop the retired datamachine.run_result.v1 branch

## [0.8.0] - 2026-09-27

### Added
- accept the canonical agents-api run-result envelope alongside datamachine.run_result.v1

## [0.7.0] - 2026-09-23

### Added
- name every newsletter form for analytics form_submit tracking

## [0.6.4] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.6.3] - 2026-09-22

### Fixed
- reject scanner-residue payloads sanitize_email() launders into valid addresses

## [0.6.2] - 2026-09-21

### Changed
- adopt the shared Homeboy release train

## [0.6.1] - 2026-09-19

### Changed
- align newsletter WP Error contracts

### Fixed
- stamp Turnstile-verified newsletter signups as human
- handle newsletter failure envelopes

## [0.6.0] - 2026-08-10

### Added
- add delegated campaign operation

### Changed
- route Sendy campaigns through public abilities

### Fixed
- clear newsletter release lint blockers
- restore subscriber sync execution
- make delegated campaign replay durable
- harden delegated campaign contract

## [0.5.1] - 2026-07-12

### Changed
- rename extrachill_multisite_subscribe to extrachill_network_subscribe (#25)
- delete duplicate in-plugin Sendy client, hard-depend on DMB primitive

## [0.5.0] - 2026-06-21

### Changed
- consume DMB Sendy primitive; surface email-funnel metrics

## [0.4.2] - 2026-06-15

### Fixed
- guard ability category registration against double-fire _doing_it_wrong notice

## [0.4.1] - 2026-06-04

### Changed
- dedupe Sendy logic + replace cred-scrape with options (closes #13, closes #14)
- consolidate newsletter email-shell builder, derive logo URL (closes #10)
- derive main URL from ec_get_site_url instead of hardcoded domain (refs #36)

### Fixed
- remove dangling Turnstile data-callback that broke implicit auto-render of sibling widgets

## [0.4.0] - 2026-05-17

### Added
- render Turnstile widget on newsletter forms + send token on submit

## [0.3.0] - 2026-04-28

### Added
- add newsletter-subscriber-stats ability

## [0.2.12] - 2026-04-09

### Changed
- Add unsubscribe guard to sync ability
- Add campaign management + subscriber status abilities
- Add Abilities API: subscribe, sync, campaign, and settings abilities with legacy shims

### Fixed
- Fix push-campaign output: cast campaign_id to string|null

## [0.2.11] - 2026-03-29

### Changed
- Add homeboy.json for release and deploy management
- Add defer strategy to newsletter script
- Add ec-surface-card class to recent newsletters sidebar widget
- eliminate ec-edge-shell from newsletter
- align newsletter homepage to theme edge contract

## [0.2.10] - 2026-01-27

- Fixed ghost margin on single newsletter posts by removing theme layout override (.main-content, .sidebar) from newsletter.css, removed dead CSS selectors, and fixed CSS syntax errors in newsletter-forms.css

## [0.2.9] - 2026-01-27

### Changed
- Add sidebar styles filter registration for newsletter post type

## [0.2.7] - 2026-01-27

### Changed
- Consolidate theme integration into main plugin file

## [0.2.6] - 2026-01-27

- Reverted dark mode email support to fix rendering issues in email clients
- Updated logo to 2026 version with absolute URL for consistent display

## [0.2.5] - 2026-01-25

### Fixed
- Fixed analytics tracking with correct WordPress 6.9 Abilities API

## [0.2.4] - 2026-01-25

### Fixed
- Fixed analytics tracking timing issue with Abilities API

## [0.2.3] - 2026-01-23

- Add direct analytics tracking via Abilities API

## [0.2.1] - 2026-01-06

### Added
- Added `extrachill_subscribe_to_list()` low-level Sendy subscription helper that supports optional subscriber name and source tracking.
- Added `extrachill_newsletter_subscribed` action to support subscription tracking integrations.

### Changed
- Updated subscription workflow to accept optional subscriber name and source URL.
- Updated newsletter form REST payload to support batch-style `emails` array and send `source_url`.
- Updated newsletter schema breadcrumb items on the newsletter site to match the visible breadcrumb trail.

### Fixed
- Improved Sendy subscription result handling by returning explicit status codes for invalid, already subscribed, and general failure states.

## [0.2.0] - 2025-12-30

### Added
- Added 'contact' integration context for newsletter subscriptions via contact forms

### Changed
- Major overhaul of HTML email template with modern responsive design, dark mode support, and preheader text
- Replaced admin-ajax with REST API for "Push to Sendy" campaign management
- Refactored post meta integration to use `extrachill_post_meta_parts` and `extrachill_post_meta_published_prefix` filters for cleaner theme integration
- Updated breadcrumb customization to include the post title for newsletter posts
- Improved frontend asset loading by including `restUrl` in localized `newsletterParams`
- Refined newsletter inline form max-width on tablet/desktop displays
- Optimized YouTube thumbnail conversion in email templates with escaped URLs and improved regex

### Fixed
- Cleaned up redundant `newsletter_customize_post_meta` function from main plugin file
- Removed unused AJAX handling logic in favor of REST API endpoints
- Improved error handling and feedback in "Push to Sendy" admin interface

## [0.1.9] - 2025-12-10

### Changed
- Refactored plugin loading to use `plugins_loaded` hook with priority 20 for improved multisite dependency management
- Improved activation/deactivation handling with transient-based rewrite rule flushing for better performance

### Fixed
- Removed unnecessary screen reader label from newsletter form template for cleaner markup

## [0.1.7] - 2025-12-09

### Changed
- Replaced hardcoded blog IDs and URLs with dynamic functions for improved multisite flexibility
- Updated `is_newsletter_site()` and asset loading to use `ec_get_blog_id('newsletter')`
- Refactored breadcrumb and homepage hooks to use dynamic site URL functions
- Updated email templates to use `ec_get_site_url()` for logo and footer links
- Cleaned up newsletter forms CSS by removing unused festival wire, popup, and shortcode styles
- Simplified form button styling and removed redundant font-size declarations
- Added consistent button classes to form submit buttons
- Updated README to reference changelog file instead of inline version history

## [0.1.6] - 2025-12-07

### Changed
- Refined homepage newsletter form styling for better grid integration with reduced padding and compact layout
- Updated homepage form preset to use simpler "Subscribe" heading and shorter description
- Removed standalone newsletter grid display function (now handled by blog plugin)
- Modified admin asset loading to only enqueue on newsletter settings page
- Updated newsletter archive description for more concise messaging

### Fixed
- Improved visual consistency of newsletter forms across different display contexts

## [0.1.4] - 2025-12-05

### Changed
- Improved JavaScript error handling with better HTTP response validation and specific error messages
- Enhanced user feedback by always clearing email field and setting localStorage on successful subscription
- Refactored script localization to occur after enqueuing for better code organization

### Fixed
- Removed console error logging for cleaner production code
- Improved form submission reliability with consistent success handling

## [0.1.5] - 2025-12-05

### Changed
- Centralized asset loading by moving script enqueueing and localization to `inc/core/assets.php`
- Improved JavaScript error handling with validation for required REST nonce parameters

### Fixed
- Enhanced code organization for better maintainability of asset management

## [0.1.3] - 2025-12-04

### Added
- Newsletter subscription form display after single post content on all sites

### Fixed
- Corrected all @since version tags throughout codebase to reflect accurate release history (0.1.0 initial, 0.1.2 current)

## [0.1.2] - 2025-12-04

### Removed
- Festival wire tip submission system completely removed (form template, display functions, CSS loading, documentation)

### Changed
- Refactored JavaScript to use generic form handler with data attributes instead of specific form handlers
- Updated all subscription form templates to use `data-newsletter-form` and `data-newsletter-context` attributes
- Removed individual form IDs, action fields, and nonce fields from templates
- Changed homepage template from full page override to content-only inclusion via action hook
- Updated asset loading to remove festival wire CSS conditions
- Cleaned up documentation by removing festival wire references

### Fixed
- Improved form handling consistency across all subscription forms
- Enhanced maintainability of form JavaScript with single generic handler

## [0.1.1] - 2025-12-01

### Changed
- Refactored JavaScript from jQuery to vanilla JS for better performance and reduced dependencies
- Switched subscription forms from admin-ajax.php to REST API endpoints for improved security and maintainability
- Optimized asset loading with on-demand enqueuing strategy to reduce page load times
- Cleaned up CSS variables by removing fallback values for cleaner, more maintainable stylesheets
- Updated documentation for new architecture patterns and asset loading strategy
- Removed unused AJAX handlers file as functionality moved to REST API endpoints

### Fixed
- Improved error handling in subscription forms with better user feedback
- Enhanced CSS variable consistency across all stylesheet files

## [0.1.0] - 2025-11-XX

### Added
- Initial release with organized modular architecture
- Extracted newsletter functionality from ExtraChill theme
- Complete Sendy integration with centralized API configuration
- Multiple subscription forms (navigation, homepage, archive, content, footer)
- Template override system with plugin fallback
- Homepage-as-archive pattern for newsletter.extrachill.com
- Admin campaign management with push-to-Sendy functionality
- Integration system with declarative form registration
- Enhanced security with nonce verification and input sanitization
- Festival wire tip submission system with anti-spam protection
- Cloudflare Turnstile integration for spam prevention
- Rate limiting for tip submissions
- Centralized asset management with conditional loading
- Custom breadcrumb and post meta customization
- Sidebar widget for recent newsletters
- Responsive design and mobile optimization</content>
<parameter name="filePath">docs/CHANGELOG.md

# Changelog

All notable changes to extrachill-cache are documented here.

## [0.6.5] - 2027-01-02

### Fixed
- purge event pages after edits that skip post saves

## [0.6.4] - 2026-12-26

### Changed
- Internal improvements

## [0.6.3] - 2026-12-17

### Fixed
- purge cached event pages when the ticket offer changes

## [0.6.2] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.6.1] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.6.0] - 2026-12-08

### Added
- show story thumbnails on mobile homepage

## [0.5.0] - 2026-11-29

### Added
- compress page bodies and enforce per-blog disk budgets

## [0.4.1] - 2026-11-28

### Fixed
- preserve Link headers on cache hits

## [0.4.0] - 2026-11-11

### Added
- honour Cache-Control max-age as per-entry expiry

## [0.3.10] - 2026-10-31

### Fixed
- make drop-in refresh atomic and skip when current on disk

## [0.3.9] - 2026-10-29

### Fixed
- normalize trailing slash in page-cache URL identity

## [0.3.8] - 2026-10-26

### Fixed
- invalidate only term URLs on term create/edit/delete instead of purging the whole blog

## [0.3.7] - 2026-09-23

### Fixed
- document CLI options where WP-CLI reads them so --help shows the synopsis

## [0.3.6] - 2026-09-23

### Fixed
- purge the page cache on code changes and add a purge CLI

## [0.3.5] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.3.4] - 2026-09-21

### Fixed
- regenerate the drop-in when the plugin version changes

## [0.3.3] - 2026-09-21

### Changed
- adopt the shared Homeboy release train

### Fixed
- partition sunrise domain aliases and detect stale host maps
- add domain-authorized cache purges
- preserve safe browser policy headers
- purge programmatic post changes

## [0.3.2] - 2026-07-18

### Fixed
- ignore generated release artifacts
- exclude standalone harness from PHPUnit discovery
- skip purges for private post transitions

## [0.3.1] - 2026-07-12

### Fixed
- bound page cache growth

## [0.3.0] - 2026-07-10

### Added
- add garbage collection for expired page cache files

## [0.2.0] - 2026-07-05

### Added
- build lean full-page cache plugin to replace Breeze

### Changed
- satisfy PHPCS and PHPStan on the cache drop-in installer

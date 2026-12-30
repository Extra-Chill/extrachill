# Changelog

Maintained by Homeboy. Do not edit by hand.

## [0.6.0] - 2026-12-30

### Added
- let agents act as their own account with an agent token

## [0.5.7] - 2026-12-27

### Changed
- delete the temporary ability catalog rollout code

## [0.5.6] - 2026-12-27

### Changed
- search abilities from published site catalogs instead of HTTP

## [0.5.5] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [0.5.4] - 2026-12-22

### Fixed
- resolve namespaced functions by full name

## [0.5.3] - 2026-12-20

### Changed
- centralize route and ability ownership in site contracts

## [0.5.2] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.5.1] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.5.0] - 2026-12-11

### Added
- split team role into pending / active / alumni with automatic lifecycle

## [0.4.2] - 2026-12-05

### Fixed
- reject unknown parameter keys in ability-call

## [0.4.1] - 2026-12-04

### Fixed
- list remote abilities with their full input schema

## [0.4.0] - 2026-12-03

### Added
- require human confirmation for Seller Agreement acceptance

## [0.3.3] - 2026-12-02

### Fixed
- expose image result fields to the model as a text block

## [0.3.2] - 2026-11-29

### Fixed
- surface ability-call images as MCP content

## [0.3.1] - 2026-11-15

### Fixed
- register starting rollout tiers so promotion persists on multisite

## [0.3.0] - 2026-11-10

### Added
- raise MCP ceiling to public with signed-in guard and entitlement seam

## [0.2.9] - 2026-11-07

### Fixed
- split hyphenated ability-search terms, rank name segments, drop stopwords

## [0.2.8] - 2026-11-06

### Fixed
- match any plain ability search term

## [0.2.7] - 2026-11-04

### Fixed
- rank all network ability matches before limiting

## [0.2.6] - 2026-10-31

### Changed
- hoist per-plugin workflows to the repo root

## [0.2.5] - 2026-10-30

### Fixed
- dedupe across sites, rank results, global limit, schemas for top hits

## [0.2.4] - 2026-10-19

### Fixed
- network search for non-admin team members and WP 7.1 empty input

## [0.2.3] - 2026-10-19

### Fixed
- only dispatch abilities exposed via show_in_rest or mcp.public

## [0.2.2] - 2026-10-18

### Fixed
- route network ability search and ambiguous calls to the owning site's real registry

## [0.2.1] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.2.0] - 2026-09-21

### Added
- record MCP usage, carrying the resolved ability name

### Changed
- adopt the shared Homeboy release train
- fix NetworkStub namespace bug and wire it into real coverage

## [0.1.4] - 2026-09-18

### Fixed
- send WWW-Authenticate on a 401 from the MCP endpoint

## [0.1.3] - 2026-09-18

### Fixed
- declare WP_MCP_AUTOLOAD so the bundled adapter boots

## [0.1.2] - 2026-09-18

### Fixed
- boot after Data Machine, not alongside it

## [0.1.1] - 2026-09-18

### Changed
- Network-wide MCP endpoint: route abilities across sites, reuse platform gating
- wire managed Homeboy gate (review lint + review test)
- Phase 0: scaffold the MCP context server
- Initial commit

### Fixed
- point the access fallback at access_studio

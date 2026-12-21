# Changelog

## [0.11.3] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.11.2] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.11.1] - 2026-11-30

### Changed
- publish @extrachill/tokens to npm via trusted publishing

## [0.11.0] - 2026-11-29

### Added
- add breakpoints and extend spacing scale

## [0.10.2] - 2026-11-29

### Fixed
- generate readable colors for taxonomy badges

## [0.10.1] - 2026-11-28

### Fixed
- preserve contrast for primary buttons and search icons
- correct body and monospace font fallbacks

## [0.10.0] - 2026-11-15

### Added
- Extra Chill Supporter badge for lifetime members

## [0.9.2] - 2026-11-01

### Changed
- point package metadata at the monorepo

## [0.9.1] - 2026-10-31

### Changed
- install each component's declared extensions; add tokens tests (closes #439)

## [0.9.0] - 2026-10-22

### Added
- tune light-mode tokens with brand-green links and neutral surfaces

## [0.8.2] - 2026-08-13

### Fixed
- alternate venue badge contrast

## [0.8.1] - 2026-06-19

### Fixed
- generate tokens.css and tokens-dark.css from tokens.json

## [0.8.0] - 2026-06-19

### Added
- generate theme.json from tokens.json for core block brand inheritance

## [0.7.2] - 2026-04-07

### Changed
- remove bridges system from tokens

## [0.7.1] - 2026-04-07

### Changed
- align bridges with DM core token names, add core bridge

## [0.7.0]

### Added
- add bridges system for mapping EC tokens to plugin-namespaced CSS custom properties
- add Data Machine Frontend Chat bridge (--datamachine-* properties)

## [0.6.0] - 2026-04-02

### Added
- add interactive state, motion, font-weight, warning, and info tokens

## [0.5.0] - 2026-03-31

### Added
- add block-editor.css — shared Gutenberg theming via EC tokens

### Changed
- Add Queens location badge
- slim block-editor.css to EC-specific branding only

### Fixed
- use correct slug for Washington D.C. badge token

## [0.4.1] - 2026-03-23

### Fixed
- split duplicate location-washington into location-washington-state and location-washington-dc

## [0.4.0] - 2026-03-23

### Added
- add badge colors for 96 new cities

## [0.3.3] - 2026-03-22

### Fixed
- rename location-new-york badge to location-new-york-city

## [0.2.0] - 2026-03-06

### Changed
- Add badge color tokens, root.css generator, and cssRef support
- Remove private flag, fix theme migration guidance in README
- Initial scaffold: design tokens extracted from theme root.css

## [0.1.0] - 2026-03-05

- Initial release
- 57 design tokens across 7 categories: color, typography, font-size, border-radius, layout, line-height, spacing
- CSS custom properties (light, dark, combined)
- TypeScript constants with full type safety
- JSON source of truth (tokens.json)
- Helper functions: cssVar(), getAllCssVarNames()
- Validation script for JSON/CSS sync

# Changelog

All notable changes to this project will be documented in this file.

## [1.3.13] - 2026-12-26

### Changed
- own the Studio, AI Adventure and Newsletter REST routes

## [1.3.12] - 2026-12-26

### Changed
- call the public-write rate limiter directly

## [1.3.11] - 2026-12-25

### Changed
- Internal improvements

## [1.3.10] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [1.3.9] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [1.3.8] - 2026-12-05

### Fixed
- pass string error code to authoring validation error collector

## [1.3.7] - 2026-11-30

### Fixed
- fail package builds on missing frontend assets; fix ai-adventure styles and users login-register editor assets

## [1.3.6] - 2026-11-29

### Fixed
- load the progress_story executor after Agents API boots

## [1.3.5] - 2026-11-02

### Changed
- move scripts-30+ consumers to @wordpress/scripts ^37

## [1.3.4] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [1.3.3] - 2026-09-21

### Changed
- adopt the shared Homeboy release train
- adopt agents-api default provider-turn adapter for the GM loop

### Fixed
- exclude webpack.config.js from release package completeness check
- authorize and bound adventure gameplay context

## [1.3.2] - 2026-06-15

### Changed
- regenerate package-lock.json for ajv ^8 pin
- pin ajv ^8 to fix wp-scripts webpack build on Node 25

### Fixed
- guard ability category registration against double-fire _doing_it_wrong notice

## [1.3.1] - 2026-05-18

### Fixed
- align with agents-api WP_Agent_Tool_* renamed identifiers (closes #4)

## [1.3.0] - 2026-05-18

### Added
- replace ChatOrchestrator with AgentConversationLoop and wp-ai-client turn runner
- register game-master agent declaratively via agents-api

### Changed
- replace BaseTool with RuntimeToolDeclaration for progress_story

### Fixed
- sync block.json versions on release so style/script changes bust caches

## [1.2.0] - 2026-03-28

### Added
- add progress_story ability + tool for game-master agent

## [1.1.1] - 2026-03-28

### Changed
- replace direct AI calls with Data Machine ChatOrchestrator

## [1.1.0] - 2026-03-27

### Added
- initial release - standalone AI adventure plugin

## [1.0.0] - 2026-03-27

### Added
- Initial release as standalone plugin, extracted from extrachill-content-blocks
- Three-block hierarchy: ai-adventure (container), ai-adventure-path, ai-adventure-step
- AI game master with branching narrative paths and semantic trigger progression
- Oregon Trail-inspired terminal UI with [SCENE] and [DIALOGUE] tag rendering
- Rate-limited REST API endpoint at /extrachill/v1/ai-adventure
- Self-registering BE/IBE allowlists (Studio only, excluded from bbPress)
- Data Machine AI integration with legacy chubes_ai_request fallback

### Fixed
- CSS class mismatch: selectors now target correct .wp-block-extrachill-ai-adventure
- Hardcoded "Wilson" persona name in conversation history builder
- Wasted AI calls: progression analysis now runs before narrative generation
- Removed dead edit.js orphan file

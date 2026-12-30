# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.79.0] - 2026-12-30

### Added
- enable instant Artist Platform access from settings

## [0.78.9] - 2026-12-29

### Changed
- remove legacy forum upvotes

## [0.78.8] - 2026-12-27

### Changed
- read managed venues, sellers and community totals in-process

## [0.78.7] - 2026-12-26

### Changed
- delete the finished genre and Local Scene migrations

## [0.78.6] - 2026-12-26

### Changed
- delete the finished Link Page content backfill

## [0.78.5] - 2026-12-26

### Changed
- delete finished source-key, local-scene and image-vote migrations

## [0.78.4] - 2026-12-26

### Changed
- delete the finished revenue and is_bot migrations

## [0.78.3] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [0.78.2] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

### Fixed
- call always-loaded siblings directly and show the missing-Turnstile notice

## [0.78.1] - 2026-12-25

### Fixed
- stop revenue diagnose failing healthy Mediavine revenue

## [0.78.0] - 2026-12-24

### Added
- add repair-festival-terms ability and operator command

## [0.77.0] - 2026-12-22

### Added
- verify artists by Instagram DM and show reviewers only what matched

## [0.76.0] - 2026-12-22

### Added
- check whether the claimant's email is on the evidence page

## [0.75.0] - 2026-12-17

### Added
- account journey ability and CLI

## [0.74.4] - 2026-12-17

### Fixed
- resolve signup cohort PHPStan findings
- run monorepo CI and the network rig on PHP 8.5

## [0.74.3] - 2026-12-17

### Fixed
- Normalize signup attribution table fields to strings

## [0.74.2] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.74.1] - 2026-12-14

### Fixed
- phrase agent guidance positively

## [0.74.0] - 2026-12-13

### Added
- durable submission review telemetry + submissions report

## [0.73.1] - 2026-12-13

### Fixed
- use the single-argument artist icon call

## [0.73.0] - 2026-12-12

### Added
- add opt-in small-town web venue discovery

## [0.72.1] - 2026-12-11

### Fixed
- distinguish exact search matches and resolve network event counts

## [0.72.0] - 2026-12-11

### Added
- report empty calendar landings in search demand

## [0.71.0] - 2026-12-11

### Added
- classify zero-result search demand into typo, known_place and gap

## [0.70.0] - 2026-12-11

### Added
- split team role into pending / active / alumni with automatic lifecycle

## [0.69.0] - 2026-12-09

### Added
- uncovered-venues ability + wp extrachill venues uncovered (any location)

## [0.68.0] - 2026-12-09

### Added
- contact for booking from venue websites in where-to-play

## [0.67.3] - 2026-12-09

### Fixed
- fix email context detection, hash recipients, add email delivery abilities and CLI

## [0.67.2] - 2026-12-08

### Fixed
- cap venues qualify with the per-venue timeout

## [0.67.1] - 2026-12-08

### Fixed
- read platform health digest summary from the events site

## [0.67.0] - 2026-12-07

### Added
- observable guest digest confirm delivery, one-time reminder, typo guard

### Fixed
- normalize calendar_query search_term and report zero-result searches

## [0.66.0] - 2026-12-07

### Added
- team claims queue in the Studio Review tab, review_team_claims capability, claim notifications and CLI

## [0.65.0] - 2026-12-06

### Added
- count Local Scene digest subscribers and calendar demand per city
- small-room discovery preset and --query passthrough for venues expand

## [0.64.0] - 2026-12-06

### Added
- add "Where should my band play?" booking-intel lookup

## [0.63.2] - 2026-12-05

### Fixed
- pass string error code to authoring validation error collector

## [0.63.1] - 2026-12-01

### Fixed
- consolidate case-colliding directories in api, booking and events

## [0.63.0] - 2026-11-29

### Added
- resolve artist platforms from one URL

## [0.62.0] - 2026-11-29

### Added
- add wp extrachill features list|set for rollout tiers

## [0.61.0] - 2026-11-29

### Added
- report first-touch conversion sources

## [0.60.2] - 2026-11-29

### Fixed
- page owns its title and image; seed once, no live owner push or render fallback

## [0.60.1] - 2026-11-29

### Fixed
- page owns its bio — seed on create, backfill command, no render-time fallback, keep line breaks

## [0.60.0] - 2026-11-28

### Added
- track events calendar queries

## [0.59.0] - 2026-11-26

### Added
- keyed partner-scoped venue events API for partner websites

## [0.58.3] - 2026-11-24

### Changed
- move revenue storage onto the Data Machine revenue ledger

## [0.58.2] - 2026-11-24

### Fixed
- scope link-page daily tables to the storage blog and add safe cleanup

## [0.58.1] - 2026-11-20

### Fixed
- attribute event-page demand to market reports

## [0.58.0] - 2026-11-19

### Added
- commerce fees resolve global → seller → event overrides

## [0.57.0] - 2026-11-18

### Added
- let the events team add venues by city location

## [0.56.3] - 2026-11-17

### Fixed
- honor minute and hour analytics error windows

## [0.56.2] - 2026-11-17

### Fixed
- drop command-level --user options WP-CLI never passes

## [0.56.1] - 2026-11-17

### Fixed
- repoint adapters at current community, newsletter and shop abilities

## [0.56.0] - 2026-11-16

### Added
- require explicit per-user wp-admin grants

## [0.55.5] - 2026-11-15

### Fixed
- register hyphenated multiword subcommands

## [0.55.4] - 2026-11-15

### Changed
- move remaining operator commands to extrachill-cli

## [0.55.3] - 2026-11-15

### Changed
- event-source REST into extrachill-api; move or delete events CLI tools

## [0.55.2] - 2026-11-15

### Changed
- serve avatar URLs from a global ec_avatar_urls snapshot

## [0.55.1] - 2026-11-15

### Changed
- one ec_with_blog helper and restore-safe switches

## [0.55.0] - 2026-11-15

### Added
- measure in-article crosslink clicks with content_link_click and a per-post report
- count web server 5xx from the access log and page on sustained gateway errors

## [0.54.0] - 2026-11-14

### Added
- add wp extrachill shop operator commands

## [0.53.2] - 2026-11-14

### Changed
- the extrachill.link cutover is permanent; storage migration deleted

## [0.53.1] - 2026-11-14

### Fixed
- stream experiment summaries so long windows read in full

## [0.53.0] - 2026-11-14

### Added
- count REST 5xx responses and surface them in health and errors

## [0.52.0] - 2026-11-11

### Added
- grant-door-access ability + fix perk ticket_seller output validation

## [0.51.0] - 2026-11-10

### Added
- guest list access modes and host door view

## [0.50.0] - 2026-11-06

### Added
- venue and promoter permanent owner's guest list
- band spot requests and submitted lists with venue approve/deny

## [0.49.1] - 2026-11-05

### Fixed
- count live MCP team usage in team stats instead of retired Roadie events

## [0.49.0] - 2026-11-04

### Added
- venue invites bands/management to fill guest-list spots

## [0.48.0] - 2026-11-04

### Added
- hosts add comps to the guest list by name
- event poster as default pass art + pass image upload in the host guest-list panel

## [0.47.1] - 2026-11-03

### Fixed
- initialise WP_Filesystem before writing QR codes

## [0.47.0] - 2026-11-03

### Added
- artist profiles choose a canonical Local Scene

## [0.46.0] - 2026-11-01

### Added
- per-event artwork on the RSVP guest-list pass

## [0.45.1] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url

## [0.45.0] - 2026-10-31

### Added
- password-gated, capacity-limited guest list

## [0.44.1] - 2026-10-31

### Changed
- fix link-page parity fixture timestamps

## [0.44.0] - 2026-10-31

### Added
- send-campaign ability and CLI command (newsletter + cli)

## [0.43.1] - 2026-10-31

### Changed
- hoist per-plugin workflows to the repo root

## [0.43.0] - 2026-10-30

### Added
- add --entry-mode to giveaway run/schedule

## [0.42.0] - 2026-10-23

### Added
- artist-coverage commands for the Ticketmaster artist import

## [0.41.0] - 2026-10-20

### Added
- add display-preferences report command

## [0.40.0] - 2026-10-16

### Added
- roundup --layout flag; fix --tax synopsis

## [0.39.0] - 2026-10-16

### Added
- add wp extrachill content photo-contest top|hide|list

## [0.38.1] - 2026-10-16

### Changed
- drop roundup --picks flags

## [0.38.0] - 2026-10-16

### Added
- roundup event-type, venue-tier, and tax filter flags

## [0.37.0] - 2026-10-15

### Added
- roundup cover, picks, and closing flags

## [0.36.0] - 2026-10-14

### Added
- engaged-session traffic and non-human direct flag

## [0.35.2] - 2026-10-11

### Changed
- drop review audit and expected-commands from Homeboy workflow

## [0.35.1] - 2026-10-02

### Changed
- add Homeboy PR workflow (audit, lint, test)

## [0.35.0] - 2026-10-01

### Added
- add source-aliases subcommand over the venue source alias ability

## [0.34.1] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.34.0] - 2026-09-22

### Added
- add wp extrachill network regenerate-og-card

## [0.33.2] - 2026-09-22

### Changed
- skip revenue runtime assertions when no wp binary is reachable

## [0.33.1] - 2026-09-22

### Changed
- guard standalone WordPress doubles against the managed PHPUnit harness

## [0.33.0] - 2026-09-21

### Added
- expose Link Page storage migration

### Changed
- adopt the shared Homeboy release train

## [0.32.9] - 2026-09-20

### Fixed
- drop the negative enumeration disclaimer from AGENTS.md

## [0.32.8] - 2026-08-22

### Fixed
- label raw and trustworthy analytics counts

## [0.32.7] - 2026-08-19

### Fixed
- read nested compact queue summary

## [0.32.6] - 2026-08-19

### Fixed
- scope platform health errors to network
- read live queue summary shape

## [0.32.5] - 2026-08-10

### Changed
- use owner-site ability bootstrap

### Fixed
- clear full release lint gate
- scope platform queue health to bootstrap site

## [0.32.4] - 2026-07-27

### Changed
- make CLI agent guidance intent-based

## [0.32.3] - 2026-07-20

### Fixed
- make concert commands state-safe

## [0.32.2] - 2026-07-18

### Fixed
- consume experiment owner envelope

## [0.32.1] - 2026-07-18

### Fixed
- omit input for no-schema experiment abilities

## [0.32.0] - 2026-07-18

### Added
- expose platform experiment operations
- expose first-party route transitions
- expose conversion maturity and outcome coverage

### Fixed
- align outbound source coverage contract

## [0.31.4] - 2026-07-17

### Fixed
- preserve conversion outcome envelope
- preserve analytics summary detail

## [0.31.3] - 2026-07-16

### Fixed
- preserve retention referrer details

## [0.31.2] - 2026-07-16

### Fixed
- preserve conversion machine output

## [0.31.1] - 2026-07-14

### Fixed
- accept documented revenue filters

## [0.31.0] - 2026-07-13

### Added
- add ability-backed revenue commands

### Fixed
- satisfy revenue command coding standards

## [0.30.0] - 2026-07-12

### Added
- manage Local Scene preferences

### Fixed
- align crosslink targets with inbound contract

## [0.29.1] - 2026-07-12

### Fixed
- pass explicit fputcsv escape argument (#86)

## [0.29.0] - 2026-07-12

### Added
- add content quiz CLI wrapping trivia abilities

### Fixed
- use QR ability existence predicate
- repoint QR command ownership to network

## [0.28.0] - 2026-07-11

### Added
- surface SERP-captured definition-box rows in GSC opportunities

## [0.27.1] - 2026-07-11

### Fixed
- auto-target events blog for events report/ops subcommands (#79)

## [0.27.0] - 2026-07-03

### Added
- add `wp extrachill network migrate-post` command

## [0.26.0] - 2026-06-30

### Added
- add analytics bot-filter-impact CLI command

### Fixed
- label crosslink-targets CLI orphan count as zero-inbound

## [0.25.0] - 2026-06-29

### Added
- add `wp extrachill roadie chat` to talk to Roadie from the CLI

## [0.24.0] - 2026-06-22

### Fixed
- yoda condition in growth float formatting to clear release lint gate
- render demand-drill decliner/riser rows in table format
- guard against redeclare when two plugin copies load

## [0.23.0] - 2026-06-22

### Added
- wp extrachill analytics crosslink-targets CLI
- wp extrachill analytics demand-drill CLI

### Fixed
- type ability params as WP_Ability and drop dead all-time branch to clear phpstan findings
- prefer active-window error rate so platform health Errors/day reflects current firing
- read zero_result_total in compose_search_gaps so platform health reports real search-gap counts

## [0.22.0] - 2026-06-21

### Added
- wp extrachill analytics outbound CLI
- wp extrachill analytics gsc-opportunities
- wp extrachill analytics revenue fetch (Mediavine)

## [0.21.0] - 2026-06-21

### Added
- wp extrachill seo redirects opportunities
- wp extrachill analytics revenue CLI
- platform-surface stickiness instrument
- add redirects stats conversion subcommand
- surface content-flags confidence + query-intent caveat
- add conversion CLI wrapping get-conversion-map

## [0.20.0] - 2026-06-21

### Added
- surface category coverage ratio in content-audit
- content-flags command

### Changed
- align content-flags command with outcome-first ability

## [0.19.0] - 2026-06-21

### Added
- add content-audit command to rank category posts by engagement

### Fixed
- guard fuzzy redirect import against archive-breaking redirects

## [0.18.0] - 2026-06-20

### Added
- surface flow-fallback count in audit/fix-locations output

## [0.17.0] - 2026-06-20

### Added
- add analytics growth command wrapping get-surface-growth ability
- add --purge flag to users ban for hard-delete content (#135)
- surface community engagement in a single composed read

### Fixed
- document analytics reads take no acting user to stop ambiguous --user warning
- run artists CLI in artist platform site context (#75)

## [0.16.0] - 2026-06-18

### Added
- composed 'platform health' scorecard CLI command
- add wp extrachill analytics search-gaps command

## [0.15.0] - 2026-06-17

### Added
- add wp extrachill analytics retention command

### Fixed
- display exact UTC window bound in analytics summary output

## [0.14.0] - 2026-06-17

### Added
- measurability CLI wrappers (artists count, access/team stats)
- add `wp extrachill artists stats` measurability command

## [0.13.0] - 2026-06-16

### Added
- add `extrachill analytics errors` CLI command

## [0.12.3] - 2026-06-13

### Fixed
- fix(agents-md): generate Extra Chill CLI section from real command tree (#28)

## [0.12.2] - 2026-06-13

### Changed
- repoint CLI community notifications to network substrate abilities
- fix phpcs lint debt to pass release preflight

## [0.12.1] - 2026-05-30

### Changed
- migrate leaderboard command to canonical users-leaderboard ability

## [0.12.0] - 2026-05-24

### Added
- add --format flag to create-reply and create-topic

### Changed
- refactor(cli/users): invoke abilities (#19)
- refactor(cli/shop): invoke abilities (#19)
- refactor(cli/artists): invoke abilities (#19)
- refactor(cli/events): invoke abilities (#19)

## [0.11.0] - 2026-05-01

### Added
- add 'wp extrachill analytics attacks' command
- add 'subscribers' subcommand to newsletter CLI
- expose roundup scope option

### Changed
- 404 CLI wraps abilities, add top-ips subcommand

## [0.10.0] - 2026-04-25

### Added
- add wp extrachill events roundup command
- register Extra Chill CLI section in AGENTS.md composable file

## [0.9.1] - 2026-04-09

### Changed
- Add CLI commands for campaign management and subscriber status
- Add newsletter CLI commands wrapping abilities

## [0.9.0] - 2026-04-02

### Added
- add giveaway CLI commands (run, schedule, resolve)

### Changed
- Align CLI with ability contract: WP_Error returns, remove function_exists guards

## [0.8.3] - 2026-03-29

### Changed
- Add audit-times and fix-times CLI commands for event timezone diagnostics
- Add concert tracking CLI: wp extrachill shows

### Fixed
- add @subcommand annotation for list command

## [0.8.2] - 2026-03-28

### Fixed
- Fix venues add default interval: daily, not twicedaily
- set admin user context before ability execute in CLI

## [0.8.1] - 2026-03-25

### Changed
- Add CLI commands for user settings and profile management

## [0.8.0] - 2026-03-23

### Added
- add cache warm and status CLI commands

### Changed
- Add topic/reply CLI commands for community management
- Add market-report CLI command for events calendar

### Fixed
- use positional arg syntax in discover output to avoid --url conflict (fixes #48)

## [0.7.1] - 2026-03-20

### Changed
- Add wp extrachill community CLI commands

## [0.7.0] - 2026-03-19

### Added
- add artist access CLI commands (list, approve, reject)

## [0.6.2] - 2026-03-18

### Fixed
- update qualify CLI output for scraper-based results

## [0.6.1] - 2026-03-18

### Fixed
- rename --url to --events-url to avoid WP-CLI --url conflict

## [0.6.0] - 2026-03-18

### Added
- add subcommand for venues CLI

## [0.5.0] - 2026-03-18

### Added
- add qualify subcommand to venues CLI

## [0.4.0] - 2026-03-18

### Added
- add venue discovery CLI command
- add move-link command for reordering links within/across sections
- add save-styles and save-settings CLI commands for artist link pages
- add save-links, add-link, and remove-link CLI commands for artist link pages

## [0.3.0] - 2026-03-17

### Added
- add artist CLI commands wrapping abilities

### Changed
- add fuzzy title matching to redirects import command

## [0.2.3] - 2026-03-17

### Changed
- add build/ to gitignore
- add NetworkAwareTrait for multisite-aware CLI commands

### Fixed
- fix PHPCS lint issues across all command files

## [0.2.2] - 2026-03-16

### Added
- add `wp extrachill events audit-locations` and `wp extrachill events fix-locations` wrappers for event location reconciliation
- add `homeboy.json` component config for clean Homeboy registration and deployment

### Changed
- add event location reconciliation CLI commands

## [0.2.1] - 2026-03-13

### Added
- Add QR code generation command under wp extrachill tools qr.

### Changed
- Support moderation policies in user CLI
- Add user ban commands to extrachill CLI
- Add wp extrachill analytics summary command

## [0.2.0] - 2026-03-05

### Added
- Add `wp extrachill tools qr generate` command for QR PNG generation from URLs.
- Register new `extrachill tools qr` command namespace.
- Document QR CLI usage in README.

## [0.1.0] - 2026-03-03

### Added
- Initial release with `wp extrachill analytics 404` command group.
- Added `wp extrachill seo redirects` command group.
- Added WP-CLI plugin bootstrap and command registration architecture.

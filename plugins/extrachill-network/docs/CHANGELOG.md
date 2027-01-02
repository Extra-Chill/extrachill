# Changelog

## [2.68.1] - 2027-01-02

### Fixed
- purge event pages after edits that skip post saves

## [2.68.0] - 2026-12-29

### Added
- surface lineup headlines from the wire and blog

## [2.67.0] - 2026-12-29

### Added
- open the network menu from the site title on every site

### Changed
- remove legacy forum upvotes

## [2.66.1] - 2026-12-29

### Fixed
- make permanent redirects from 404s cacheable

## [2.66.0] - 2026-12-29

### Added
- consume Data Machine term merge hooks

## [2.65.1] - 2026-12-28

### Fixed
- read OG card event IDs once in the daily retention sweep

## [2.65.0] - 2026-12-27

### Added
- make the homepage a router to the whole network
- give every title menu button its own color

## [2.64.0] - 2026-12-27

### Added
- open a network menu from the site title on the events site

## [2.63.1] - 2026-12-27

### Fixed
- keep the site home link when the breadcrumb dropdown can't render

## [2.63.0] - 2026-12-27

### Added
- show the network dropdown on inside pages

### Fixed
- load the Network sessions chart for the team

## [2.62.18] - 2026-12-27

### Changed
- delete the temporary ability catalog rollout code

## [2.62.17] - 2026-12-27

### Changed
- search abilities from published site catalogs instead of HTTP

## [2.62.16] - 2026-12-27

### Changed
- read managed venues, sellers and community totals in-process

## [2.62.15] - 2026-12-26

### Changed
- read profile shows from an Events-owned projection

### Fixed
- keep pages with an unbuilt panel out of the page cache

## [2.62.14] - 2026-12-26

### Changed
- read homepage city counts and the News Wire card in-process

## [2.62.13] - 2026-12-26

### Changed
- delete compatibility stubs no live plugin calls
- delete the finished Link Page content backfill

## [2.62.12] - 2026-12-26

### Changed
- delete the finished source-URL redaction and an old admin redirect
- delete support for expired email links

## [2.62.11] - 2026-12-26

### Changed
- delete the old commerce fee settings fallback
- own the Studio, AI Adventure and Newsletter REST routes

## [2.62.10] - 2026-12-26

### Changed
- own event timing and table names used by concert history
- own the Users, Blog and Booking REST routes

## [2.62.9] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [2.62.8] - 2026-12-26

### Fixed
- let queued and approved booking marketing reach Socials and Newsletter

## [2.62.7] - 2026-12-25

### Changed
- Internal improvements

## [2.62.6] - 2026-12-24

### Fixed
- call the wire News Wire in every reader-facing label

## [2.62.5] - 2026-12-23

### Changed
- retire festival_wire after migration (Release 2)

## [2.62.4] - 2026-12-23

### Fixed
- stop unknown input crashing two abilities with empty schemas

## [2.62.3] - 2026-12-23

### Fixed
- resolve Events artist terms through the events contract

## [2.62.2] - 2026-12-23

### Fixed
- alert subscribers when topics are tagged after posting

## [2.62.1] - 2026-12-22

### Fixed
- test Network, Users and Booking against current Data Machine and repair the notification sweeps

## [2.62.0] - 2026-12-22

### Added
- send editorial submissions to the team channel from the main site

## [2.61.0] - 2026-12-22

### Added
- verify artists by Instagram DM and show reviewers only what matched

## [2.60.1] - 2026-12-22

### Fixed
- restore artist profile saves and explain rejected ones
- resolve namespaced functions by full name
- answer payout status from the synced seller record

## [2.60.0] - 2026-12-22

### Added
- turn the claim approval email into a guide to the platform tools

## [2.59.12] - 2026-12-21

### Changed
- move Phase 4 cross-site work behind owner boundaries

## [2.59.11] - 2026-12-21

### Fixed
- align sitemap health assignments

## [2.59.10] - 2026-12-21

### Changed
- remove raw cross-site switches from API, Booking, and Events

## [2.59.9] - 2026-12-21

### Fixed
- leave email sign-offs to the message body

## [2.59.8] - 2026-12-21

### Fixed
- model cross-site REST string responses in PHPStan

## [2.59.7] - 2026-12-21

### Changed
- route cross-site storage through owner contracts

## [2.59.6] - 2026-12-21

### Changed
- move cross-site reads into owner contracts

## [2.59.5] - 2026-12-21

### Changed
- route remaining cross-site reads through site contracts

## [2.59.4] - 2026-12-20

### Fixed
- count wrapper calls in the blog switch ratchet

## [2.59.3] - 2026-12-20

### Fixed
- keep boot timing informational and fix the CLI probe

## [2.59.2] - 2026-12-20

### Fixed
- cache legacy redirects that replace 404s

## [2.59.1] - 2026-12-20

### Changed
- centralize route and ability ownership in site contracts

## [2.59.0] - 2026-12-20

### Added
- artist site contract

## [2.58.1] - 2026-12-20

### Changed
- move Community reads onto the Events contract

## [2.58.0] - 2026-12-20

### Added
- register news_wire alongside festival_wire with gated migration

## [2.57.1] - 2026-12-19

### Fixed
- 404 page padding, single-line buttons, per-site links

## [2.57.0] - 2026-12-19

### Added
- site contract loader + events contract

## [2.56.0] - 2026-12-19

### Added
- manage the branded fatal-error drop-in

## [2.55.4] - 2026-12-18

### Fixed
- don't fail internal auth on a transient replay-marker write error

## [2.55.3] - 2026-12-18

### Fixed
- keep zero-decimal currencies in whole units end to end

## [2.55.2] - 2026-12-17

### Fixed
- release the hold when a fan leaves Stripe via Back

## [2.55.1] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [2.55.0] - 2026-12-17

### Added
- let buyers recover paid tickets by email

## [2.54.3] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [2.54.2] - 2026-12-17

### Fixed
- match signed Shop requests to WordPress ability methods

## [2.54.1] - 2026-12-17

### Fixed
- refund late payments for cancelled or unpublished shows

## [2.54.0] - 2026-12-16

### Added
- default Data Machine site mail to the branded template

## [2.53.3] - 2026-12-16

### Fixed
- use Yoda order for mail site comparison

## [2.53.2] - 2026-12-08

### Changed
- resolve QR default logo through brand logo token

## [2.53.1] - 2026-12-07

### Fixed
- resolve artist claim state in-process via shared network resolver

## [2.53.0] - 2026-12-07

### Added
- halftone art style for generate-qr-code

## [2.52.1] - 2026-12-06

### Fixed
- read owner activity projections from owner caches instead of cross-site HTTP

## [2.52.0] - 2026-12-05

### Added
- optional center logo on extrachill/generate-qr-code

### Fixed
- avoid undefined wp_tempnam() in QR poster provider outside wp-admin

## [2.51.0] - 2026-12-03

### Added
- require human confirmation for Seller Agreement acceptance

## [2.50.0] - 2026-12-02

### Added
- add per-page /{slug}/edit and /{slug}/analytics owner tools

## [2.49.0] - 2026-12-02

### Added
- support artist terms on Festival Wire posts

## [2.48.11] - 2026-11-30

### Fixed
- accept link page tab URLs as SSO return destinations

## [2.48.10] - 2026-11-30

### Fixed
- fail package builds on missing frontend assets; fix ai-adventure styles and users login-register editor assets

## [2.48.9] - 2026-11-30

### Fixed
- Interactivity phase 2: theme chrome (dropdown, nav, share, back-to-top) onto extrachill/ui

## [2.48.8] - 2026-11-29

### Fixed
- align phase 2 plugin media queries with breakpoint tokens

## [2.48.7] - 2026-11-29

### Fixed
- migrate Studio, Blog, Network, and News Wire button classes

## [2.48.6] - 2026-11-29

### Fixed
- correct MCP tool names in server card; advertise auth as sole OAuth authorization server

## [2.48.5] - 2026-11-29

### Fixed
- generate event OG cards in background tasks with retention

## [2.48.4] - 2026-11-29

### Fixed
- remove editor hint priming bounce

## [2.48.3] - 2026-11-29

### Fixed
- generate readable colors for taxonomy badges

## [2.48.2] - 2026-11-29

### Fixed
- end Link Pages and network sessions on logout

## [2.48.1] - 2026-11-28

### Fixed
- serve HEAD on MCP discovery endpoints

## [2.48.0] - 2026-11-28

### Added
- advertise MCP discovery on public hosts

### Fixed
- prevent duplicate Turnstile bot flags after verification

## [2.47.4] - 2026-11-28

### Fixed
- establish host-only Link Pages sessions via network SSO

## [2.47.3] - 2026-11-28

### Fixed
- render network dropdown experiment without duplicate crumb, symmetric exposure, v3

## [2.47.2] - 2026-11-25

### Fixed
- close comments on attachments and non-commentable sites network-wide

## [2.47.1] - 2026-11-22

### Fixed
- resolve set-post-ad-free policy for a logged-out visitor

## [2.47.0] - 2026-11-22

### Added
- extrachill/set-post-ad-free ability

## [2.46.0] - 2026-11-22

### Added
- per-post ad-free flag honored by the ad policy

## [2.45.2] - 2026-11-21

### Fixed
- add paging and filters to taxonomy post counts

## [2.45.1] - 2026-11-20

### Fixed
- reuse Turnstile verdicts during REST permission rechecks

## [2.45.0] - 2026-11-19

### Added
- commerce fees resolve global → seller → event overrides

## [2.44.0] - 2026-11-18

### Added
- honor core term_order for sort-enabled taxonomies; enable sort on artist

## [2.43.0] - 2026-11-17

### Added
- all activity consumers show forum, blog and event comments

## [2.42.1] - 2026-11-17

### Changed
- single activity feed with comment source

## [2.42.0] - 2026-11-17

### Added
- comments in activity feed and comment notifications

## [2.41.4] - 2026-11-17

### Fixed
- link pre-2024 comment authors whose account email matches

## [2.41.3] - 2026-11-16

### Fixed
- link internal pages at their canonical slashless URL

## [2.41.2] - 2026-11-16

### Fixed
- say who absorbs processing above the estimate

## [2.41.1] - 2026-11-16

### Fixed
- merch sellers pay card processing

## [2.41.0] - 2026-11-16

### Added
- per-ticket service fee that keeps venues at full ticket price

## [2.40.0] - 2026-11-16

### Added
- public QR generator for musicians, logged-out ads opt-in

## [2.39.14] - 2026-11-16

### Fixed
- restore current blog after leaked switch before templates render

## [2.39.13] - 2026-11-15

### Fixed
- release won disputes and settle lost ones

## [2.39.12] - 2026-11-15

### Changed
- one verified service-request grant check

## [2.39.11] - 2026-11-15

### Changed
- one cached artist identity read instead of cross-blog lookups

## [2.39.10] - 2026-11-15

### Changed
- remove no-op switch_to_blog calls on the logged-in hot path
- one ec_with_blog helper and restore-safe switches

## [2.39.9] - 2026-11-14

### Changed
- one commerce fee primitive; shipping pays for Extra Chill labels

## [2.39.8] - 2026-11-14

### Fixed
- checkout robustness — stored seller status, one open Session per order, expired/failed/dispute events

## [2.39.7] - 2026-11-14

### Changed
- read commerce credentials through ec_commerce_credential()

### Fixed
- auto-provision service assertion keys + retry Priority Boost grants

## [2.39.6] - 2026-11-14

### Changed
- the extrachill.link cutover is permanent; storage migration deleted

### Fixed
- resolve ticket seller payment status in the shop runtime
- show the shop-site Stripe webhook URL on the Payments page

## [2.39.5] - 2026-11-14

### Fixed
- derive exposure-token schemas from the signed-token primitive

## [2.39.4] - 2026-11-13

### Changed
- sign experiment exposure proofs and My Shows scope tokens with extrachill_sign

## [2.39.3] - 2026-11-12

### Changed
- sign long-lived email links with extrachill_sign, legacy window to 2026-12-20

## [2.39.2] - 2026-11-12

### Changed
- purpose-bound signed-token primitive; move short-lived signers onto it

## [2.39.1] - 2026-11-12

### Changed
- one rate-limit primitive in extrachill-network

## [2.39.0] - 2026-11-08

### Added
- add inactive breadcrumb dropdown experiment

## [2.38.1] - 2026-11-08

### Changed
- register cross-site-http-errors and link-editor-hint smoke tests

## [2.38.0] - 2026-11-08

### Added
- track breadcrumb network dropdown clicks via cta_click

## [2.37.2] - 2026-11-08

### Fixed
- only run the edit-token handoff redirect for likely editors

## [2.37.1] - 2026-11-06

### Fixed
- preserve cross-site error context and identify timeouts

## [2.37.0] - 2026-11-06

### Added
- ticket checkout on the seller's Stripe account, fulfilment and refunds

## [2.36.3] - 2026-11-06

### Fixed
- derived key + single-use nonce for loopback user assertions

## [2.36.2] - 2026-11-04

### Fixed
- distinct retryable errors for cross-site 429/503

## [2.36.1] - 2026-11-02

### Changed
- fix stale suite failures keeping main red

## [2.36.0] - 2026-11-01

### Added
- share the Stories projection network-wide and expose Festival Wire stories

## [2.35.4] - 2026-11-01

### Fixed
- correct taxonomy error returns and runtime input contracts

## [2.35.3] - 2026-11-01

### Changed
- register the events bulk-cache smoke test

### Fixed
- clear browser lint and correct ability type contracts

## [2.35.2] - 2026-11-01

### Fixed
- one loopback per taxonomy on a cold event-count cache; cache public cross-site reads

## [2.35.1] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url
- share network contract stubs from extrachill-network test support

## [2.35.0] - 2026-10-31

### Added
- Sign in with Apple for the native app (network + users + api)

## [2.34.1] - 2026-10-31

### Changed
- move the network plugin under plugins/, split deploy projects, monorepo CI

## [2.34.0] - 2026-10-30

### Added
- attach canonical venue/artist/location to the Studio wiki

## [2.33.6] - 2026-10-30

### Fixed
- include non-music performers in the /join artist intent

## [2.33.5] - 2026-10-23

### Changed
- show-ratings-fan — a non-technical fan rates the shows they went to

## [2.33.4] - 2026-10-23

### Fixed
- scope the pinned gate Homeboy binary so the cache-purge hook runs

## [2.33.3] - 2026-10-22

### Fixed
- pass a 50m recipe-run --timeout to WP Codebox for network journeys

## [2.33.2] - 2026-10-22

### Fixed
- default optional ability object inputs to empty arrays

## [2.33.1] - 2026-10-20

### Fixed
- fire generic action on Turnstile rejection

## [2.33.0] - 2026-10-20

### Added
- declare wp-coding-agents host opt-ins (WordPress chat agent)

## [2.32.0] - 2026-10-16

### Added
- supply QR images to the Data Machine poster template

## [2.31.0] - 2026-10-13

### Added
- route MCP transport requests on extrachill.com/mcp to the auth MCP endpoint

## [2.30.1] - 2026-10-11

### Changed
- drop removed homeboy-action inputs

## [2.30.0] - 2026-10-11

### Added
- light-ink logo and dark-mode palette for dark renders

## [2.29.6] - 2026-10-07

### Fixed
- stop /login -> /login/ redirect loop on subsites

## [2.29.5] - 2026-10-04

### Fixed
- require UPCOMING shows for events archive candidates

## [2.29.4] - 2026-10-03

### Fixed
- normalize every cross-site URL to its target blog's trailing-slash rule

## [2.29.3] - 2026-10-03

### Fixed
- Fix canonical URLs and relevance of cross-site linking candidates

## [2.29.2] - 2026-10-03

### Fixed
- replace O(keyspace) group flush with O(1) generation-key invalidation

## [2.29.1] - 2026-10-02

### Fixed
- journeys render the styled theme, and demo renders encode

## [2.29.0] - 2026-10-02

### Added
- dark-mode, paced Channel Bluff calendar demo with a cover frame

## [2.28.0] - 2026-10-02

### Added
- journey demo mode, rendering instructional walkthrough videos from the journey contract

## [2.27.6] - 2026-10-01

### Fixed
- keep upload URLs on the switched blog's host

## [2.27.5] - 2026-10-01

### Fixed
- block events crawlers and reconcile live server block

## [2.27.4] - 2026-09-30

### Fixed
- purge the page cache once after every deploy

## [2.27.3] - 2026-09-29

### Fixed
- send all platform mail as the system via PermissionHelper::run_as_system

## [2.27.2] - 2026-09-27

### Changed
- anonymous event submission journey (extrachill-events#910)

## [2.27.1] - 2026-09-27

### Fixed
- return a refused queued fallback instead of fataling

## [2.27.0] - 2026-09-27

### Added
- returning-artist journey — reach and edit an existing Link Page from anywhere

## [2.26.1] - 2026-09-27

### Fixed
- isolate journeys so one journey's crash can't discard the others

## [2.26.0] - 2026-09-27

### Added
- route /join by Link Page kind — artist, venue, or promoter

## [2.25.0] - 2026-09-27

### Added
- musician Link Page onboarding journey as a nightly regression test

## [2.24.1] - 2026-09-27

### Fixed
- deliver principal-less transactional mail (password resets) via system flag + queued fallback

## [2.24.0] - 2026-09-26

### Added
- journey contract + Gardner Oct 21 event-RSVP journey on the full network

## [2.23.2] - 2026-09-26

### Changed
- assert the real deploy gate and its fixed bugs, not a stale marker

## [2.23.1] - 2026-09-26

### Fixed
- rewrite migrate_post image URLs host-agnostically, gate --delete-source on unrewritten URLs

## [2.23.0] - 2026-09-25

### Added
- core-based image optimization (WebP on upload, serve existing WebP siblings) to replace Imagify

## [2.22.0] - 2026-09-25

### Added
- send /join onboarding to the right link page destination

## [2.21.0] - 2026-09-25

### Added
- answer Link Pages /edit endpoints

## [2.20.0] - 2026-09-25

### Added
- answer Link Pages public host and root page settings

## [2.19.8] - 2026-09-25

### Fixed
- route extrachill.link/join to artist signup from the host integration

## [2.19.7] - 2026-09-24

### Fixed
- bail cleanly from bootstrap when loaded outside multisite

## [2.19.6] - 2026-09-23

### Fixed
- post link page click beacons to the serving site after the cutover

## [2.19.5] - 2026-09-23

### Changed
- install the pinned Chromium before the deploy gate boots the rig

## [2.19.4] - 2026-09-23

### Changed
- use homeboy-action's WP Codebox in the deploy gate

## [2.19.3] - 2026-09-23

### Changed
- count planned results so the deploy gate actually runs

## [2.19.2] - 2026-09-23

### Changed
- always pass --dry-run to the deploy gate's resolve step

## [2.19.1] - 2026-09-23

### Changed
- run the extrachill-network rig as a pre-deploy gate
- wire managed Homeboy CI gate

## [2.19.0] - 2026-09-23

### Added
- answer Link Pages subscribe and edit endpoints for artist owners

## [2.18.0] - 2026-09-23

### Added
- Extra Chill host integration for the owner-neutral Link Pages runtime

## [2.17.6] - 2026-09-23

### Changed
- move extrachill-network Homeboy rig from Extra-Chill/.github

### Fixed
- exclude rigs/ from the release package-completeness check

## [2.17.5] - 2026-09-22

### Fixed
- move the deploy schedule off the peak hour boundaries

## [2.17.4] - 2026-09-22

### Changed
- seed the logo fixture instead of depending on a real main-site asset

## [2.17.3] - 2026-09-22

### Fixed
- ability contracts are untestable and orphaned test files run nowhere

## [2.17.2] - 2026-09-22

### Fixed
- return next_offset as 0, not null, when there is no next page

## [2.17.1] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [2.17.0] - 2026-09-22

### Added
- add extrachill/regenerate-og-card ability

## [2.16.1] - 2026-09-22

### Fixed
- report deploy config faults without blaming the component

## [2.16.0] - 2026-09-21

### Added
- supply a logo brand token for the event OG card

## [2.15.2] - 2026-09-21

### Fixed
- content-address OG card cache keys so regeneration busts the CDN cache

## [2.15.1] - 2026-09-21

### Fixed
- stop hiding components that never deployed

## [2.15.0] - 2026-09-21

### Added
- report real deploys and failures to Discord, stay silent on no-ops
- poll for tagged releases as the primary trigger; gate unattended runs on DEPLOY_AUTOMATION
- push-based network deploy workflow with checked-in Homeboy config

### Changed
- adopt the shared Homeboy release train

### Fixed
- do not report a workflow failure as a failed deployment
- export a github.com token so checkout-less resolution works
- runner.temp is step-scoped — set HOMEBOY_OUTPUT_DIR from a step
- move deploy.yml env into the job — runner/github.workspace are job-scoped

## [2.14.0] - 2026-09-19

### Added
- gate the extrachill.link Link Pages site cutover behind a network option

### Fixed
- guard extrachill-root style dependency for non-EC themes

## [2.13.0] - 2026-09-19

### Added
- let sites veto automatic term classification

## [2.12.0] - 2026-09-19

### Added
- add an ability-permission audit tool that does not run under WP-CLI

### Fixed
- stop paying for classification on no-op publish transitions

## [2.11.0] - 2026-09-17

### Added
- register auth.extrachill.com as a network site key
- track the live nginx server block as a deployable artifact
- add ability-to-site affinity index and routing docs

### Fixed
- make the QRCode permission test runnable in the sandbox
- migrate standalone core-stubbing tests to the smoke-file convention
- exclude stub files from PHPStan analysis
- clear the lint findings the release gate caught in ability-site-affinity
- allow /.well-known/ through the dotfile-deny nginx rule

## [2.10.0] - 2026-09-08

### Added
- register closed-vocabulary genre taxonomy with alias map and enforcement
- register dedicated Link Pages site

### Changed
- own network taxonomy registration instead of the theme
- isolate runtime probes from deployed plugin

### Fixed
- document the configurable blog-id guard for phpstan
- clear release preflight findings
- remove dead Breeze role-cookie wiring
- preserve cross-site retry metadata
- expose canonical profile edit URL
- purge site cache after ad delivery changes
- route site-only abilities through target bootstrap

## [2.9.0] - 2026-08-10

### Added
- add bounded cross-site service assertions

### Changed
- separate network foundation providers

### Fixed
- clear release lint blockers
- retry target-owned REST routes via loopback
- restore Composer validation compatibility

## [2.8.0] - 2026-07-28

### Added
- add approved network term classification

### Fixed
- clean stale artist term inverses
- clean deleted artist term bindings

## [2.7.0] - 2026-07-18

### Added
- complete experiment lifecycle primitive
- add cache-safe experiment assignment
- add Community composer fallback to empty bridges
- add artist profile discussions

### Fixed
- ignore hidden bridge impressions
- align bridge exposure and CTR semantics

## [2.6.0] - 2026-07-15

### Added
- measure homepage bridge destinations

## [2.5.0] - 2026-07-14

### Added
- add authoritative network ad policy

## [2.4.1] - 2026-07-14

### Fixed
- allow full resolver batches to complete

## [2.4.0] - 2026-07-14

### Added
- resolve canonical network frontend paths

## [2.3.0] - 2026-07-13

### Added
- route artist archives to Community

## [2.2.1] - 2026-07-12

### Fixed
- count Community taxonomy topics (#116)

## [2.2.0] - 2026-07-12

### Added
- route festival archives to Community (#114)

## [2.1.2] - 2026-07-12

### Fixed
- cover QR ability registration lifecycle (#110)

## [2.1.1] - 2026-07-12

### Fixed
- check QR ability registration safely

## [2.1.0] - 2026-07-12

### Added
- move QR generation to network ownership
- network menu landing page and DMB integrations settings page (#100, #101)

## [2.0.2] - 2026-07-12

### Fixed
- surface network manifesto in actual footer nav

## [2.0.1] - 2026-07-12

### Changed
- drop EXTRACHILL_MULTISITE_MENU_SLUG back-compat alias (#96)

## [2.0.0] - 2026-07-12

### Changed
- rename plugin extrachill-multisite → extrachill-network

## [1.22.1] - 2026-07-05

### Fixed
- move commerce auth providers to network layer so save works in network-admin

## [1.22.0] - 2026-07-04

### Added
- consolidate + harden network commerce credentials (Stripe + Shippo)

### Changed
- write network commerce credentials via encrypted auth providers
- retire artist-profile Coverage button-row section

### Fixed
- rewrite inline image src URLs via prefix swap during cross-site migration

## [1.21.0] - 2026-07-03

### Added
- add generic cross-site post migration primitive + ability

### Fixed
- harden Breeze role cookie to prevent auth users served cached anon pages

## [1.20.2] - 2026-06-30

### Fixed
- skip in-process community-stats fast-path off-blog to stop _doing_it_wrong notice #82

## [1.20.1] - 2026-06-30

### Changed
- extract single-post network bridge into shared multisite primitive

### Fixed
- route community-stats loopback through canonical extrachill/v1

## [1.20.0] - 2026-06-22

### Fixed
- clear phpstan always-true findings via direct array access and casts
- prefer entity matches over geography, link past-show artist archives, and skip thin stubs

## [1.19.2] - 2026-06-22

### Fixed
- emit one impression per rendered card with dest_site so CTR can pair impressions to destinations

## [1.19.1] - 2026-06-20

### Fixed
- events_count counts UPCOMING events, not all-time published total
- silence deprecated print_emoji_styles notice network-wide

## [1.19.0] - 2026-06-19

### Added
- add composable NetworkStats metric-provider registry + get-network-stats ability
- route internal links toward forward surfaces via cross-site candidates

### Changed
- own the online-users query in OnlineUsersProvider + add metric cache invalidation

## [1.18.1] - 2026-06-17

### Changed
- move bridge beacon receiver to canonical extrachill-api routes

## [1.18.0] - 2026-06-16

### Added
- feat(cross-site): instrument bridge click + impression events in shared engine

## [1.17.1] - 2026-06-15

### Fixed
- guard ability category registration against double-fire _doing_it_wrong notice

## [1.17.0] - 2026-06-15

### Added
- register cross-site Coverage section on artist profile hub

### Changed
- clear pre-existing phpcs errors in legacy-path-redirects

### Fixed
- validate festival-wire slug before forwarding to wire subsite

## [1.16.1] - 2026-06-15

### Fixed
- resolve cross-site term counts in-process to stop nginx loopback rate-limiting

## [1.16.0] - 2026-06-06

### Added
- render Turnstile widgets explicitly per-widget so one bad widget cannot break siblings

### Changed
- add cross-widget Turnstile browser smoke
- add PHPUnit coverage for Cloudflare Turnstile integration
- clear phpcs lint debt (release preflight)

### Fixed
- remove dead 'stream' and 'chat' entries from site labels

## [1.15.0] - 2026-05-30

### Added
- add comment editor abilities and editor helpers (#33)

### Changed
- cache cross-site term links in the object cache

## [1.14.1] - 2026-05-18

### Fixed
- single owner for extrachill-multisite ability category (closes #31)

## [1.14.0] - 2026-05-18

### Added
- EC email templates + ec_send_email wrapper (closes #26)

## [1.13.2] - 2026-05-18

### Fixed
- anchor README.md exclusion to repo root only

## [1.13.1] - 2026-05-18

### Fixed
- graceful activation in non-interactive contexts (Playground, CLI)

## [1.13.0] - 2026-05-17

### Added
- add reusable request-check + permission_callback helpers

## [1.12.4] - 2026-05-12

### Fixed
- guard admin-only function calls in activation hook for Playground bootstrap
- unblock the VPS's own IPv6 + CF origin path

## [1.12.3] - 2026-05-10

### Fixed
- make ec_cross_site_rest_request a universal cross-site REST primitive

## [1.12.2] - 2026-05-10

### Fixed
- fix(og-cards): consume data-machine-events public integration API

## [1.12.1] - 2026-05-10

### Changed
- dispatch cross-site REST in-process via switch_to_blog

## [1.12.0] - 2026-04-26

### Added
- add network-media-list and network-media-upload abilities for cross-site main media library access

## [1.11.0] - 2026-04-25

### Added
- feat(og-cards): generate branded OG cards for posts without featured images

### Changed
- Remove stream.extrachill.com (Blog ID 8) from network config

## [1.10.0] - 2026-04-04

### Added
- add blog/main route affinity to cross-site map

## [1.9.0] - 2026-04-03

### Added
- add universal cross-site REST request helper

## [1.8.5] - 2026-04-02

### Changed
- align TaxonomyCountAbilities with core WP_Ability contract

## [1.8.4] - 2026-03-29

### Changed
- Remove duplicate taxonomy-badges.css — theme already provides all badge styles

## [1.8.3] - 2026-03-28

### Changed
- Add ec-surface-card class to community activity sidebar widget
- Document why delete-after-create is used for default content
- Remove default WordPress content from new network sites
- Add ec_get_all_site_ids() for dynamic site discovery

## [1.8.2] - 2026-03-25

### Changed
- remove chat.extrachill.com (blog 5) from network registry

## [1.8.1] - 2026-03-24

### Changed
- show Posts menu in wp-admin on studio site

## [1.8.0] - 2026-03-23

### Added
- team-gated Studio in network dropdown and footer, add filter hooks

### Fixed
- sync taxonomy-badges.css with @extrachill/tokens@0.4.1 (232 badges, fix washington split)

## [1.7.0] - 2026-03-23

### Added
- sync taxonomy badge CSS from @extrachill/tokens (99 → 134 badges)

## [1.6.0] - 2026-03-23

### Added
- add taxonomy count ability and badge count cron warmer
- add minimum threshold for cross-site link count display

### Changed
- remove Studio from public multisite navigation
- add Studio as native multisite platform site
- replace hardcoded badge colors with CSS custom properties

### Fixed
- Fix Festival Wire footer link to point to wire.extrachill.com instead of extrachill.com/festival-wire
- remove double underline on sidebar activity card links
- enqueue community activity CSS on singular pages
- Restore original community activity CSS styling 1:1

## [1.5.0] - 2026-02-22

### Changed
- Move community activity from theme to multisite plugin

## [1.4.11] - 2026-01-28

### Changed
- Update cross-site link label to Festival Wire

## [1.4.10] - 2026-01-28

### Changed
- Migrate cross-site-links functions from ec_ to extrachill_ prefix

## [1.4.9] - 2026-01-28

### Changed
- Add community site to location taxonomy cross-site linking

## [1.4.8] - 2026-01-21

- Add descriptive cross-site taxonomy link button labels with term name and content type

## [1.4.7] - 2026-01-21

- Register social links data via extrachill_social_links_data filter for footer icons

## [1.4.5] - 2026-01-19

### Added
- Added theme integration hooks for 404 content, admin menu, DNS prefetch, footer main menu, network dropdown, and site title
- Updated cross-site links and canonical authority system
- Improved admin settings pages (OAuth, payments, security, shipping)
- Updated blog IDs and Turnstile integration
- Removed vendor directory from git tracking (now gitignored)

## [1.4.4] - 2026-01-19

### Added
- Added music-specific taxonomy badge colors (festivals, locations, venues, artists)
- Added artist dropdown filter for song-meanings and music-history categories
- Added EC footer bottom menu links via theme filter

## [1.4.3] - 2026-01-08
### Added
- Object Cache Pro configuration via `objectcache_config` filter to mark `co-authors-plus` as a non-prefetchable group.
- Canonical authority resolution for shared taxonomy archives across the multisite network.

### Changed
- Plugin initialization now loads the Object Cache Pro config module and canonical authority resolver.

## [1.4.2] - 2026-01-05
### Added
- Dynamic lookup for `EC_PLATFORM_ARTIST_ID` from network options with fallback to production ID.
- User-managed artist profile links in cross-site user link resolution via `ec_get_artists_for_user()`.

### Changed
- Refined cross-site user link resolution to include links to published artist profiles managed by the user.

## [1.4.1] - 2026-01-05
### Added
- REST API integration for cross-site taxonomy counts (Main, Events, Shop, Wire)
- Internal REST API calls via `rest_do_request()` for zero-overhead data retrieval
- Support for `events` site in artist taxonomy mapping

### Changed
- Refactored `ec_get_cross_site_artist_links` to use REST API for upcoming events and shop products
- Optimized `ec_get_cross_site_term_links` to use REST APIs for accurate cross-site content counts
- Removed `extrachill_archive_header_actions` hook for artist archive profile links (now handled via REST-backed resolution)
- Updated artist profile link resolution to use CPT matching on artist site instead of taxonomy

## [1.4.0] - 2026-01-05
### Added
- Unified Cross-Site Links system (`inc/cross-site-links/`) for network-wide navigation
- Taxonomy archive cross-linking with content existence verification
- User profile and artist profile cross-site link resolution
- Support for Blog ID 12 (Horoscope) as an active site
- Enhanced documentation for cross-domain authentication and REST nonces

### Changed
- Updated network site count to 11 active sites (IDs 1-5, 7-12)
- Refined Blog ID helper documentation with recommended patterns

## [1.3.1] - 2025-12-23
### Added
- `ec_get_allowed_redirect_hosts()` function to retrieve all network domains as allowed redirect hosts from domain map
- `ec_filter_allowed_redirect_hosts()` function to register network domains as allowed redirect targets for wp_safe_redirect()
- Automatic registration of all network subdomains as allowed redirect hosts via allowed_redirect_hosts filter
- `ec_allowed_redirect_hosts` filter for extensibility of allowed redirect hosts list

## [1.3.0] - 2025-12-22
### Added
- Support for wire.extrachill.com site (Blog ID 11) with EC_BLOG_ID_WIRE constant
- Legacy path redirects module (`inc/core/legacy-path-redirects.php`) for `/festival-wire` URLs to wire.extrachill.com
- Updated site count and blog ID mappings in documentation

### Changed
- Moved EC_BLOG_ID_HOROSCOPE from 11 to 12 to accommodate wire site
- Updated blog ID arrays and helper functions to include wire site
- Updated README.md site count description (9 active sites, IDs 1-5,7-11)
- Updated docs/blog-id-helpers.md with wire site documentation and horoscope ID correction

## [1.2.1] - 2025-12-20
### Added
- Network Shipping Settings admin page for Shippo API key configuration and shipping label integration
- `EC_PLATFORM_ARTIST_ID` constant (value: 12114) for internal artist profile identification
- Automatic Turnstile verification bypass for local development environments (WP_ENVIRONMENT_TYPE = 'local')

### Changed
- Enhanced `ec_verify_turnstile_response()` with environment-aware bypass logic for streamlined local testing

## [1.2.0] - 2025-12-20
### Added
- iOS OAuth Client ID field in network OAuth settings page for native iOS app authentication
- Android OAuth Client ID field in network OAuth settings page for native Android app authentication
- `ec_get_google_ios_client_id()` helper function to retrieve iOS OAuth client identifier
- `ec_get_google_android_client_id()` helper function to retrieve Android OAuth client identifier
- Setup instructions for iOS and Android OAuth client creation in network settings

### Changed
- Updated README.md to document OAuth and Payment Provider Settings features
- Enhanced network OAuth settings page with iOS and Android configuration fields
- Improved OAuth settings form layout with aligned variable declarations

## [1.1.1] - 2025-12-19
### Changed
- Refactored OAuth helper functions to dedicated `inc/core/oauth-helpers.php` module for better code organization
- Moved `ec_is_google_oauth_configured()` and `ec_is_apple_oauth_configured()` from `admin/network-oauth-settings.php` to core module

## [1.1.0] - 2025-12-19
### Added
- Network OAuth settings page for Google Sign-In and Apple Sign-In configuration
- Network Payments settings page for Stripe Connect configuration
- Documentation for blog ID helper functions and usage patterns
- Documentation for cross-domain authentication patterns
- Documentation for Cloudflare Turnstile integration in registration forms

## [1.0.3] - 2025-12-11
### Added
- `ec_site_url_override` filter hook in `ec_get_site_url()` for development environment URL overrides

## [1.0.2] - 2025-12-08
### Added
- `ec_get_site_url()` helper function for logical site URL resolution

### Changed
- Corrected extrachill.link domain mapping to artist.extrachill.com
- Fixed Turnstile verification failures affecting registration and contact forms
- Added avatar menu for cross-platform reusability

### Technical
- Updated composer vendor package references

## [1.0.1] - 2025-12-08
### Added
- Blog ID mapping system (`inc/core/blog-ids.php`) with comprehensive site routing
- Domain mapping support for extrachill.link → artist.extrachill.com
- Helper functions for cross-site blog ID resolution

### Changed
- Updated plugin description to reflect network administration focus
- Improved README with current architecture and site count
- Fixed plugin reference in security settings (community → users)

### Technical
- Added blog-ids.php include to plugin initialization
- Updated composer dependencies

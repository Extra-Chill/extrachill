# Changelog

## [0.104.1] - 2027-01-01

### Fixed
- remove the Get Tickets attendance offer

## [0.104.0] - 2026-12-30

### Added
- invite Artist Corner authors to create a profile

## [0.103.0] - 2026-12-30

### Added
- enable instant Artist Platform access from settings

## [0.102.11] - 2026-12-29

### Changed
- remove legacy forum upvotes

## [0.102.10] - 2026-12-29

### Fixed
- defer ticket attendance offers until return

## [0.102.9] - 2026-12-27

### Changed
- read managed venues, sellers and community totals in-process

## [0.102.8] - 2026-12-27

### Fixed
- send submissions that need a person to the standing review conversation

## [0.102.7] - 2026-12-26

### Changed
- delete the finished genre and Local Scene migrations

## [0.102.6] - 2026-12-26

### Changed
- delete compatibility stubs no live plugin calls

## [0.102.5] - 2026-12-26

### Changed
- delete support for expired email links

## [0.102.4] - 2026-12-26

### Changed
- delete finished ban, notification, guest list and booking upgrades
- delete finished source-key, local-scene and image-vote migrations

## [0.102.3] - 2026-12-26

### Changed
- delete finished one-time migrations

## [0.102.2] - 2026-12-26

### Changed
- own event timing and table names used by concert history
- own the Users, Blog and Booking REST routes

## [0.102.1] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

### Fixed
- show the guest email step after a ticket click and track where people leave

## [0.102.0] - 2026-12-25

### Added
- review the daily submissions digest in one standing agent conversation

## [0.101.4] - 2026-12-24

### Fixed
- return an error when the refresh token [REDACTED] be stored

## [0.101.3] - 2026-12-23

### Changed
- retire festival_wire after migration (Release 2)

## [0.101.2] - 2026-12-23

### Fixed
- find linked Google and Apple accounts network-wide; run their tests on real WordPress

## [0.101.1] - 2026-12-23

### Changed
- use the Agents API approval store and resolver

## [0.101.0] - 2026-12-23

### Added
- send claim and event submission review notices to the team channel

### Fixed
- say what can stay public before account deletion

## [0.100.2] - 2026-12-22

### Fixed
- let agent invite links reach their page

## [0.100.1] - 2026-12-22

### Fixed
- test Network, Users and Booking against current Data Machine and repair the notification sweeps
- store notification titles and email subjects as plain text

## [0.100.0] - 2026-12-22

### Added
- send editorial submissions to the team channel from the main site

## [0.99.0] - 2026-12-22

### Added
- verify artists by Instagram DM and show reviewers only what matched

## [0.98.0] - 2026-12-22

### Added
- send docs feedback to the team channel
- link the artist tour page from signup emails and the artist homepage
- check whether the claimant's email is on the evidence page

### Fixed
- resolve namespaced functions by full name

## [0.97.0] - 2026-12-22

### Added
- turn the claim approval email into a guide to the platform tools

## [0.96.0] - 2026-12-22

### Added
- center the logo on phones and replace the notification bell with an avatar dot

## [0.95.1] - 2026-12-21

### Changed
- route remaining cross-site reads through site contracts

## [0.95.0] - 2026-12-20

### Added
- offer attendance reminder after ticket clicks

## [0.94.2] - 2026-12-20

### Fixed
- guard events-contract calls so deploy order cannot fatal

## [0.94.1] - 2026-12-20

### Fixed
- gate footer online stats behind the admin rollout

## [0.94.0] - 2026-12-20

### Added
- artist site contract

## [0.93.0] - 2026-12-19

### Added
- site contract loader + events contract
- post-show rating email with one-tap private rating

## [0.92.0] - 2026-12-19

### Added
- send dedicated Going emails and guest reminders

## [0.91.2] - 2026-12-18

### Fixed
- only members with finance access see payouts and sell as the artist

## [0.91.1] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.91.0] - 2026-12-17

### Added
- let buyers recover paid tickets by email

## [0.90.1] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.90.0] - 2026-12-16

### Added
- grant Data Machine site email to team members

## [0.89.2] - 2026-12-14

### Fixed
- suggest guest email corrections and count confirmed signups

## [0.89.1] - 2026-12-13

### Fixed
- guest Going copy promises a reminder, not a reserved spot

## [0.89.0] - 2026-12-11

### Added
- classify zero-result search demand into typo, known_place and gap

## [0.88.3] - 2026-12-11

### Fixed
- count Co-Authors Plus bylines in team tier lifecycle

## [0.88.2] - 2026-12-11

### Fixed
- use extrachill-search matcher for My Shows quick-add and guard ability lookup

## [0.88.1] - 2026-12-11

### Fixed
- deduplicate concert auth encrypted fields

## [0.88.0] - 2026-12-11

### Added
- split team role into pending / active / alumni with automatic lifecycle

## [0.87.1] - 2026-12-10

### Fixed
- require auth for wp/v2/users read routes

## [0.87.0] - 2026-12-07

### Added
- guest attendance with email-only confirm, digest opt-in, and funnel events

## [0.86.0] - 2026-12-07

### Added
- team claims queue in the Studio Review tab, review_team_claims capability, claim notifications and CLI

## [0.85.0] - 2026-12-06

### Added
- count Local Scene digest subscribers and calendar demand per city

### Fixed
- scan network blog-id helpers for PHPStan

## [0.84.0] - 2026-12-05

### Added
- Claim this artist CTA on events artist pages, on the team claim flow

## [0.83.1] - 2026-12-04

### Fixed
- remove emojis from frontend UI

## [0.83.0] - 2026-12-04

### Added
- per-member on/off access switch for venue and promoter teams

## [0.82.0] - 2026-12-02

### Added
- add per-page /{slug}/edit and /{slug}/analytics owner tools

## [0.81.1] - 2026-12-02

### Fixed
- distinguish team invitations from signups

## [0.81.0] - 2026-12-02

### Added
- let authors edit and delete their own comments from the front end

## [0.80.1] - 2026-12-02

### Fixed
- hide Google sign-in controls when GIS is unavailable

## [0.80.0] - 2026-12-01

### Added
- sign in with Apple on the website

## [0.79.0] - 2026-12-01

### Added
- sign in with GitHub

## [0.78.1] - 2026-12-01

### Fixed
- resolve PHPStan findings for Two Factor, WP_CLI guards and push callable

## [0.78.0] - 2026-11-30

### Added
- add wp extrachill features list|set for rollout tiers

### Changed
- remove Artist Dispatch

### Fixed
- fail package builds on missing frontend assets; fix ai-adventure styles and users login-register editor assets
- migrate Users, Shop, and shared buttons to semantic classes
- align phase 2 plugin media queries with breakpoint tokens
- end Link Pages and network sessions on logout
- resolve @extrachill workspace packages via file: specs

## [0.77.3] - 2026-11-28

### Fixed
- establish host-only Link Pages sessions via network SSO

## [0.77.2] - 2026-11-28

### Fixed
- route partner RSVPs into My Shows

## [0.77.1] - 2026-11-25

### Fixed
- close comments on attachments and non-commentable sites network-wide

## [0.77.0] - 2026-11-24

### Added
- make Remember me a 30-day rolling login renewed in place

## [0.76.0] - 2026-11-21

### Added
- venue show-updates subscriptions + weekly venue digest

## [0.75.1] - 2026-11-18

### Fixed
- revoke artist membership via users-owned repository in authorization test

## [0.75.0] - 2026-11-17

### Added
- manage two-step sign-in from Settings → Security

### Fixed
- merge duplicate extrachill_users_user_uses_two_factor() declarations
- refresh never turns a session that skipped 2FA into a web session
- point Two Factor member links at Extra Chill pages
- hand 2FA members off without Two Factor's stock screen
- stop Google/Apple and password reset from skipping 2FA

## [0.74.1] - 2026-11-17

### Fixed
- shape recent comment activity items inside the comment's site

## [0.74.0] - 2026-11-17

### Added
- all activity consumers show forum, blog and event comments

### Changed
- single activity feed with comment source

## [0.73.0] - 2026-11-17

### Added
- comments in activity feed and comment notifications

## [0.72.0] - 2026-11-17

### Added
- complete two-factor sign-in in the app and login block

## [0.71.0] - 2026-11-17

### Added
- comments as network activity

## [0.70.5] - 2026-11-17

### Fixed
- plain Local Scene wording for artists and Frozen Foods Aisle rank label

## [0.70.4] - 2026-11-17

### Fixed
- give artist subscribers a way to unsubscribe

## [0.70.3] - 2026-11-17

### Fixed
- key Local Scene digest on the subscribed city

## [0.70.2] - 2026-11-16

### Fixed
- link internal pages at their canonical slashless URL

## [0.70.1] - 2026-11-16

### Fixed
- confirm email changes on the front-end Settings page

## [0.70.0] - 2026-11-16

### Added
- self-serve account deletion on the website

## [0.69.0] - 2026-11-16

### Added
- public QR generator for musicians, logged-out ads opt-in

## [0.68.0] - 2026-11-16

### Added
- add per-person read-only submission review tab

## [0.67.0] - 2026-11-16

### Added
- require explicit per-user wp-admin grants

## [0.66.1] - 2026-11-15

### Fixed
- route team writers to Studio instead of wp-admin

## [0.66.0] - 2026-11-15

### Added
- Extra Chill Supporter badge for lifetime members

## [0.65.1] - 2026-11-15

### Fixed
- register starting rollout tiers so promotion persists on multisite

## [0.65.0] - 2026-11-15

### Added
- push delivery channel for notifications

### Changed
- serve avatar URLs from a global ec_avatar_urls snapshot

## [0.64.2] - 2026-11-15

### Changed
- one cached artist identity read instead of cross-blog lookups

## [0.64.1] - 2026-11-15

### Changed
- remove no-op switch_to_blog calls on the logged-in hot path
- one ec_with_blog helper and restore-safe switches

## [0.64.0] - 2026-11-14

### Added
- open the shop — raise shop feature ceiling to public and remove under-construction banner

## [0.63.15] - 2026-11-14

### Changed
- one canonical seller record per order

## [0.63.14] - 2026-11-14

### Changed
- read commerce credentials through ec_commerce_credential()

## [0.63.13] - 2026-11-14

### Changed
- the extrachill.link cutover is permanent; storage migration deleted

## [0.63.12] - 2026-11-14

### Changed
- the owner reference is the only artist↔page binding

## [0.63.11] - 2026-11-13

### Fixed
- stop exposing email addresses in users-search results

## [0.63.10] - 2026-11-12

### Changed
- sign long-lived email links with extrachill_sign, legacy window to 2026-12-20

## [0.63.9] - 2026-11-12

### Changed
- purpose-bound signed-token primitive; move short-lived signers onto it

## [0.63.8] - 2026-11-12

### Changed
- one rate-limit primitive in extrachill-network

## [0.63.7] - 2026-11-12

### Changed
- one guarded membership store for venue and promoter

## [0.63.6] - 2026-11-11

### Changed
- artists use the network team invitation flow

## [0.63.5] - 2026-11-11

### Changed
- move onboarding lifecycle into users behind per-type adapters

## [0.63.4] - 2026-11-11

### Changed
- remove completed artist team migration

## [0.63.3] - 2026-11-11

### Changed
- network invitation and claim tables, delete VenueSchema

## [0.63.2] - 2026-11-10

### Changed
- artist membership as a network team type

## [0.63.1] - 2026-11-09

### Changed
- network team membership store owned by extrachill-users

## [0.63.0] - 2026-11-08

### Added
- seller storefronts at /<type>/<slug>/ instead of ?seller=

## [0.62.0] - 2026-11-08

### Added
- clean navigation between the shop manager, storefronts and seller homes

## [0.61.0] - 2026-11-08

### Added
- point every shop entry at the seller manager, retire artist block

## [0.60.0] - 2026-11-08

### Added
- seller shop manager at shop.extrachill.com/manage

## [0.59.1] - 2026-11-07

### Fixed
- route artist access email approval through Data Machine signed pending actions

## [0.59.0] - 2026-11-07

### Added
- show the Local Scene in guest digest signup admin email

## [0.58.1] - 2026-11-06

### Changed
- stop block-markup words and per-row subqueries from scanning every event

## [0.58.0] - 2026-11-06

### Added
- personal-data eraser + account-deletion cleanup for Users tables

## [0.57.6] - 2026-11-05

### Changed
- resolve in-repo validation dependencies by path, not archived repos

## [0.57.5] - 2026-11-05

### Fixed
- count live MCP team usage in team stats instead of retired Roadie events

## [0.57.4] - 2026-11-02

### Changed
- declare jest configs as intentional release package omissions
- move scripts-30+ consumers to @wordpress/scripts ^37

## [0.57.3] - 2026-11-02

### Changed
- Count only past concert attendance toward rank points

## [0.57.2] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url

## [0.57.1] - 2026-10-31

### Changed
- run PHPUnit in monorepo CI
- consume in-tree @extrachill packages via local_workspace_dependencies

## [0.57.0] - 2026-10-31

### Added
- self-service account deletion ability
- Sign in with Apple for the native app (network + users + api)

## [0.56.0] - 2026-10-31

### Added
- private personal show ratings (events + users)

## [0.55.0] - 2026-10-30

### Added
- grant datamachine_daily_memory to extra_chill_team

## [0.54.0] - 2026-10-25

### Added
- welcome framing and landing for unclaimed account claims

## [0.53.0] - 2026-10-23

### Added
- filter the comment login CTA heading

## [0.52.3] - 2026-10-23

### Fixed
- drop empty properties maps so core's JS client can compile input schemas

## [0.52.2] - 2026-10-22

### Fixed
- default optional ability object inputs to empty arrays

## [0.52.1] - 2026-10-19

### Fixed
- give moderation abilities a real permission boundary

## [0.52.0] - 2026-10-18

### Added
- grant datamachine_render_images to the extra_chill_team role

## [0.51.3] - 2026-10-17

### Fixed
- render login-register CTA for logged-out readers network-wide
- initialize GSI before rendering the button

## [0.51.2] - 2026-10-17

### Fixed
- assign team role to existing members on new sites and backfill missing sites

## [0.51.1] - 2026-10-15

### Changed
- make the full PHPUnit suite pass

## [0.51.0] - 2026-10-14

### Added
- attendance funnel analytics + subscription creation hook

## [0.50.1] - 2026-10-14

### Fixed
- keep the welcome-email fallback scheduled and limit it to recent signups
- keep the Going RSVP continuation valid through a slow signup

## [0.50.0] - 2026-10-14

### Added
- add extrachill/resolve-account-by-email account primitive

## [0.49.4] - 2026-10-11

### Changed
- drop removed homeboy-action expected-commands input

## [0.49.3] - 2026-09-30

### Fixed
- account for private attendees in the attendee strip

## [0.49.2] - 2026-09-29

### Changed
- drop redundant mail authorization wrappers

## [0.49.1] - 2026-09-27

### Fixed
- cook extrachill-users

## [0.49.0] - 2026-09-27

### Added
- /join onboarding asks what the Link Page is for via owner-registered intents

## [0.48.0] - 2026-09-27

### Added
- pre-check 'I am a musician' for /join onboarding

### Fixed
- scope the compiled-blocks exclude to package completeness only so block template fixes release (homeboy#15088)
- lead the /join onboarding role step with its instruction and drop the pre-checked fan box

## [0.47.0] - 2026-09-27

### Added
- add 'My Link Page' to the avatar menu for artist members

### Fixed
- wait for the invisible Turnstile token instead of failing early login/register submits

## [0.46.0] - 2026-09-26

### Added
- alert the editor when a main-site post enters core's pending status

## [0.45.2] - 2026-09-26

### Fixed
- stop redirecting off-main New Post to Studio (reverts #426)

## [0.45.1] - 2026-09-26

### Fixed
- steer team members off non-main wp-admin New Post into Studio

## [0.45.0] - 2026-09-25

### Added
- onboarding join destination is answered by owner integrations, not hardcoded

## [0.44.0] - 2026-09-25

### Added
- validate community profile link URLs through the shared social links rules

## [0.43.0] - 2026-09-24

### Added
- expose a full (private-inclusive) event attendee list for authorized hosts

## [0.42.9] - 2026-09-23

### Fixed
- query Link Pages through the storage helper instead of the artist blog

## [0.42.8] - 2026-09-22

### Fixed
- attendance visibility resolves private by default; RSVP control discloses visibility

## [0.42.7] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.42.6] - 2026-09-21

### Changed
- add continuous release pipeline

## [0.42.5] - 2026-09-19

### Fixed
- render the OAuth screens with the extrachill design system
- stop the abilities test polluting the global registry

## [0.42.4] - 2026-09-19

### Changed
- make the suite pass without depending on test order or process isolation

## [0.42.3] - 2026-09-19

### Fixed
- preserve the destination query string across the 2FA hand-off
- guard extrachill-root style dependency so badges/bell CSS loads on non-EC themes

## [0.42.2] - 2026-09-18

### Fixed
- honor the nonce action wp-native-auth passes to the consent screen

## [0.42.1] - 2026-09-18

### Fixed
- load activation.php on normal requests so its runtime hooks register

## [0.42.0] - 2026-09-17

### Added
- add period param to search-events-for-marking
- branded OAuth consent screen via wp_native_auth_oauth_consent_template

### Changed
- sync extrachill_set_notice stub signature and drop dead is_array guard
- declare extrachill-analytics as a validation dependency

### Fixed
- purge cross-site content silently and recompute bbPress counters

## [0.41.6] - 2026-09-07

### Changed
- Refactor account navigation composition
- define Gardner persona contract

### Fixed
- digest body counts and previews only never-emailed notifications
- stop unmatched Local Scene text from blocking onboarding

## [0.41.5] - 2026-08-23

### Changed
- account for malformed identity cache notice

### Fixed
- use canonical avatar profile URLs
- require newsletter consent during registration
- restore clean release lint
- send profile setup links to the editor

## [0.41.4] - 2026-08-22

### Fixed
- Fix first-session onboarding and registration feedback
- stabilize queued email tests
- authorize hourly digest queue
- handle moderation email queue errors
- harden moderation cleanup failures
- resume attendance intent after authentication
- remove redundant auth block heading

## [0.41.3] - 2026-08-10

### Changed
- require registered subscription identities

### Fixed
- provide Homeboy database test environment

## [0.41.2] - 2026-08-04

### Changed
- retire account email-sharing identities

## [0.41.1] - 2026-08-04

### Fixed
- clear publish notification lint blockers
- send immediate publication emails

## [0.41.0] - 2026-07-29

### Changed
- remove legacy notification compatibility
- restore managed WordPress release harness

## [0.40.0] - 2026-07-29

### Added
- support producer-owned notification email

### Changed
- canonicalize entity email consent

## [0.39.1] - 2026-07-26

### Changed
- Grant Studio team private Intelligence reads
- isolate auth fuzz rate limit phases
- persist auth fuzz requester identity
- isolate auth fuzz credential failures
- preserve auth fuzz limiter diagnostics

### Fixed
- test network plugin in multisite MySQL
- restore reproducible dependency installs
- restore auth fuzz rate limit seams

## [0.39.0] - 2026-07-25

### Added
- add idempotent notification receipts
- welcome new users into the clubhouse

### Fixed
- persist artist email consent identity
- remove follower language from artist email consent

## [0.38.0] - 2026-07-24

### Added
- make progressive registration method agnostic
- make Google registration progressive

### Changed
- provision event dates fixture

## [0.37.2] - 2026-07-24

### Fixed
- preserve registration counter ttl at rollover
- make auth rate counters atomic
- revoke native sessions during moderation
- enforce password policy for authenticated changes
- make browser handoff lock portable
- make browser handoff consumption atomic
- make registration admission atomic
- harden password registration against automation

## [0.37.1] - 2026-07-23

### Changed
- assert moderated login denial
- establish canonical moderated persona
- adversarially probe authentication invariants
- strengthen auth identity oracles
- diagnose auth cookie continuity
- keep auth redirects inside sandbox
- provision auth pages explicitly
- route auth browser cases through WordPress
- correct network auth fuzz oracles
- add multisite auth fuzz campaign

### Fixed
- throttle account login aliases together
- reject non-HTTPS browser handoffs
- rehydrate user after onboarding rename
- clear unclaimed state after password claim

## [0.37.0] - 2026-07-22

### Added
- track onboarding artist access grants ([#234](https://github.com/Extra-Chill/extrachill-users/pull/234)) (by Chris Huber)

### Fixed
- close core multisite signup surface ([#241](https://github.com/Extra-Chill/extrachill-users/pull/241)) (by Chris Huber)
- secure artist access administration ([#232](https://github.com/Extra-Chill/extrachill-users/pull/232)) (by Chris Huber)
- enforce reciprocal membership authorization ([#231](https://github.com/Extra-Chill/extrachill-users/pull/231)) (by Chris Huber)

## [0.36.0] - 2026-07-20

### Added
- add concert privacy controls
- add idempotent concert attendance contract

### Fixed
- bound public concert queries
- align concert history with canonical timing
- validate and serialize attendance writes
- hide non-public events from concert histories

## [0.35.0] - 2026-07-18

### Added
- add audited Artist Dispatch access lifecycle

### Fixed
- declare compiled block release scope
- honor request login continuations
- preserve safe login continuations
- keep onboarding views server-owned
- make onboarding resilient to browser failures
- revoke sessions when banning users
- require onboarding before profile writes

## [0.34.0] - 2026-07-13

### Added
- persist Local Scene prompt state

## [0.33.0] - 2026-07-13

### Added
- collect Local Scene during onboarding

## [0.32.0] - 2026-07-12

### Added
- list public Local Scene members

## [0.31.0] - 2026-07-12

### Added
- migrate deterministic Local Scenes
- add private entity subscriptions

### Fixed
- avoid newsletter ability collision (#187)

## [0.30.0] - 2026-07-12

### Added
- establish network Local Scene preference

## [0.29.1] - 2026-07-12

### Fixed
- own event market resolution

## [0.29.0] - 2026-07-12

### Added
- add default event location preference

## [0.28.0] - 2026-07-12

### Added
- own user administration abilities

### Fixed
- use ability existence predicate

## [0.27.0] - 2026-07-12

### Added
- add auto-subscribe-to-replies notification preference

### Changed
- migrate to extrachill-network names (#171)

## [0.26.0] - 2026-07-06

### Added
- add ec_get_network_bot_user_id() config helper + role/unclaimed create-user inputs (#207)

### Changed
- promote points/rank engine from community + add dated-contributions seam

## [0.25.0] - 2026-07-04

### Added
- make attendance + import-nudge renderers timing/variant aware

## [0.24.0] - 2026-07-03

### Added
- notify a submitter when their submission is published
- send team welcome + set-password email on first role grant (#159)

## [0.23.0] - 2026-06-28

### Added
- add durable last_login primitive + expose on user abilities

## [0.22.0] - 2026-06-27

### Added
- grant datamachine_view_analytics to extra_chill_team

### Fixed
- harden attendee strip CSS against .entry-content style leak

## [0.21.2] - 2026-06-27

### Fixed
- compute event timing cross-site instead of silently returning 'past'

## [0.21.1] - 2026-06-27

### Changed
- align assignment operators to satisfy phpcs MultipleStatementAlignment
- Stop emailing stale show reminders + auto-mark them read after the event passes

## [0.21.0] - 2026-06-20

### Added
- capture external referrer and UTM on registration for source attribution

### Fixed
- authorize notification click-to-read via HMAC token instead of REST cookie auth

## [0.20.0] - 2026-06-19

### Added
- per-reason customizable ban-notice email copy (#134)
- add per-person brand-socials access grant
- add opt-in hard-delete (purge) path for moderation

### Changed
- read online-users count from NetworkStats primitive, delete duplicate function

## [0.19.0] - 2026-06-18

### Added
- gate shared brand socials behind admin-only brand_socials feature

## [0.18.0] - 2026-06-17

### Added
- instrument team + artist-funnel events and add cohort read abilities

### Changed
- reference canonical analytics event-name constants (users#129)

## [0.17.3] - 2026-06-15

### Fixed
- guard ability category registration against double-fire _doing_it_wrong notice
- verify block.json version targets against shipped build/ path on deploy

## [0.17.2] - 2026-06-15

### Fixed
- defer concert-import auth provider requires until Data Machine base class is loaded

## [0.17.1] - 2026-06-12

### Fixed
- guard WP_Error before array access in password reset email path

## [0.17.0] - 2026-06-06

### Added
- group digest notification preview lines by target

### Changed
- cache per-user unread notification count in object cache

## [0.16.0] - 2026-06-06

### Added
- click-to-read redirect + mark-all-read control

## [0.15.2] - 2026-06-06

### Changed
- align assignment operators in emailed_at backfill

### Fixed
- nudge digest email once per notification, not daily forever
- send registration emails in authenticated context

## [0.15.1] - 2026-06-04

### Changed
- pin ajv ^8 to fix wp-scripts webpack build on Node 25
- refactor(concert-tracking): converge single-event toggle on shared React hook

### Fixed
- scope team role to own posts only, drop edit_others_posts

## [0.15.0] - 2026-06-01

### Added
- render notification bell network-wide (refs #104)
- digest email opt-out toggle + one-click unsubscribe
- feat(concert-tracking): award rank points for shows attended
- unread-notification email digest channel
- feat(concert-tracking): show reminders + milestone notifications
- network notification table + entry point + abilities
- feat(concert-tracking): enrich shows payload with cross-site term urls
- cross-site stat links + attendee 'who's going' surface
- feat(concert-import): route event creation through canonical upsert-post (fixes #81)
- add Feature Rollout network-admin page (closes #66)

### Changed
- remove dead bp_ follow-system from subscription abilities
- queue digest sends + schedule via DM RecurringScheduler
- delete duplicated token primitives, consolidate onto wp-native-auth (refs #76)
- consume theme tokens + clear phpcs lint debt

### Fixed
- expose user-facing abilities over Abilities REST /run with per-ability auth
- hash browser-handoff token cache key (closes #73)
- generate refresh tokens with random_bytes base64url (closes #72)

## [0.14.0] - 2026-05-30

### Added
- add Snowflake, Icicle, and Iceberg rank tiers
- data-driven, filterable rank tier registry with progress helpers
- capability gate + live-staging feature rollout primitives

### Changed
- rename Snowflake rank tier to Powder

### Fixed
- read requested_at key in artist access request list (closes #61)

## [0.13.2] - 2026-05-27

### Fixed
- fix(concert-tracking): empty search query returns empty results

## [0.13.1] - 2026-05-27

### Fixed
- surface and log ec_send_email failures (closes #56)
- fix(concert-import): scope sources to configured-only, create missing events, migrate to Data Machine auth

## [0.13.0] - 2026-05-27

### Added
- feat(concert-import): import framework + setlist.fm + phish.net adapters (Extra-Chill/extrachill-events#112)
- feat(concert-tracking): add search-events-for-marking ability

## [0.12.0] - 2026-05-23

### Added
- single-origin Google sign-in via canonical community redirect (closes #26)

## [0.11.1] - 2026-05-23

### Changed
- unit tests for password reset rate-limiter trio

### Fixed
- fix(bearer-auth): use narrow Authorization header sanitizer instead of sanitize_text_field

## [0.11.0] - 2026-05-23

### Added
- feat(team-role): make extra_chill_team WP role the source of truth, retire user_meta (#45)

### Fixed
- route wp-core password reset emails to /reset-password/ (closes #46)

## [0.10.2] - 2026-05-18

### Fixed
- sync block.json versions on release so style/script changes bust caches

## [0.10.1] - 2026-05-18

### Changed
- migrate user emails to datamachine/send-email (closes #40)

## [0.10.0] - 2026-05-18

### Added
- wire Cloudflare Turnstile into login panel

## [0.9.0] - 2026-05-18

### Added
- harden password reset with hooks, logging, and rate limiting

### Changed
- migrate both registration paths to ec_turnstile_check_request() helper

## [0.8.3] - 2026-05-12

### Changed
- clean up PHPCS warnings to restore release gate

### Fixed
- clean up ESLint errors to restore release gate
- resolve remaining PHPStan type errors
- drop dead permission_callback branches in users-search ability
- cast wp_json_encode() output to string before base64url encoding
- cast filemtime() to string for wp_enqueue_*() $ver argument
- narrow array|WP_Post union with instanceof checks before property access
- guard WP_User|false from get_userdata() in admin notification email
- annotate EC_Redirect_Handler terminating methods with @phpstan-return never

## [0.8.2] - 2026-05-11

### Fixed
- accept username or email in password reset form

## [0.8.1] - 2026-05-10

### Fixed
- content sweep silently misses bbPress and per-site CPTs

## [0.8.0] - 2026-05-10

### Added
- register user-domain abilities (#21)
- feat(wp-native-bridge): hook pre_register and after_register
- feat(wp-native-bridge): consume wp-native-auth filters

### Fixed
- hide content by default for abuse and fraud bans

## [0.7.20] - 2026-04-26

### Fixed
- harden Google sign-in render race and consolidate from_join source

## [0.7.19] - 2026-04-26

### Fixed
- auto-link Google OAuth on verified email match instead of returning a dead-end 409 error users could not recover from

## [0.7.18] - 2026-04-09

### Changed
- Clean up PHPCS, PHPStan, and integration test issues

## [0.7.17] - 2026-04-09

### Changed
- Pass redirect_to from login form through to 2FA flow

### Fixed
- Fix 2FA login flow: clear attempts and honor redirect_to

## [0.7.16] - 2026-04-03

### Changed
- Add .homeboy-build-meta.json to gitignore

### Fixed
- Fix login-register block incompatibility with Two-Factor Authentication

## [0.7.15] - 2026-04-02

### Changed
- optimize custom avatar rendering with static cache, size-aware images, and lazy loading
- delegate ec_users_get_event_timing() to core primitive

### Fixed
- whitelist two-factor 2FA challenge actions in wp-login redirect

## [0.7.14] - 2026-03-29

### Changed
- Add defer strategy to avatar-menu and auth-utils scripts
- Use button-medium for attendance button
- Add attendance button UI with time-derived labels and optimistic toggle
- Add concert tracking data layer: DB schema, CRUD, stats queries, and abilities
- Auto-create login pages on new network sites

### Fixed
- fallback to EventDatesTable class when convenience function unavailable
- use theme button classes and DM events date API
- Fix concert tracking queries to use datamachine_event_dates table

## [0.7.13] - 2026-03-27

### Fixed
- allow Google sign-in button to shrink below 360px

## [0.7.12] - 2026-03-27

### Changed
- align login-register block with standard pattern
- align login register tabs with shared shell defaults
- update shared components for edge shell rename

### Fixed
- remove dead classes and padding reset from login-register

## [0.7.11] - 2026-03-26

### Changed
- harden headless login register turnstile rendering

## [0.7.10] - 2026-03-26

### Changed
- migrate login register block to headless React

## [0.7.9] - 2026-03-26

### Changed
- fully align login register block with shared shell tabs

## [0.7.8] - 2026-03-26

### Changed
- restore login register google button rendering

## [0.7.7] - 2026-03-26

### Changed
- align login register shell with shared mobile edges

## [0.7.6] - 2026-03-26

### Changed
- update components dependency to 0.4.24
- migrate login block off theme shared tabs

## [0.7.5] - 2026-03-25

### Changed
- Remove login surface styling now owned by shared shells

## [0.7.4] - 2026-03-25

### Changed
- Add shell-contained header to login-register block structure

## [0.7.3] - 2026-03-25

### Fixed
- fix online users footer icons

## [0.7.2] - 2026-03-25

### Fixed
- fix team member meta check

## [0.7.1] - 2026-03-25

### Changed
- Add user settings, profile, and subscription abilities

### Fixed
- Fix three bugs found in cleanup audit

## [0.7.0] - 2026-03-19

### Added
- send approval email directly from ability instead of depending on artist-platform
- add artist access abilities (list, approve, reject)

### Changed
- reconcile workspace with production state
- Move moderation internals into core module
- Moderate owned artist content without CPT registry checks
- Include owned artist content in spam moderation
- Refactor user bans into moderation policies
- Move user ban commands into extrachill CLI
- Add reusable user ban system with abilities and CLI
- Update login register block for iframe editor compatibility
- Refactor user lifecycle to abilities-first architecture

### Fixed
- Fix ghost URLs in admin registration email

## [0.6.4] - 2026-02-12

### Fixed
- Fix fatal crash: rename ec_get_user_profile_url to extrachill_get_user_profile_url

## [0.6.3] - 2026-02-12

### Changed
- Revert disabled submit button that blocks registration when Turnstile PAT fails

## [0.6.2] - 2026-02-12

### Fixed
- Fix intermittent captcha error by resetting Turnstile widget after failed registration and disabling submit button until captcha loads

## [0.6.1] - 2026-02-06

### Changed
- Add forgot password link and register prompt to login form

## [0.6.0] - 2026-01-27

### Changed
- Add Abilities API integration for welcome email timing fix

## [0.5.15] - 2026-01-25

### Fixed
- Fixed analytics tracking with correct WordPress 6.9 Abilities API

## [0.5.14] - 2026-01-25

### Fixed
- Fixed analytics tracking timing issue with Abilities API

## [0.5.13] - 2026-01-23

- Add direct analytics tracking via Abilities API

## [0.5.11] - 2026-01-22

- Fixed shared-tabs assets not loading for login-register block on non-singular pages

## [0.5.10] - 2026-01-19

### Added
 - Added user badge CSS with color variables (--artist-badge-color, --team-badge-color, --professional-badge-color)
 - Added online users stats footer component
- Added PHPUnit test suite with bearer auth, user creation, password validation, tokens, and username generation tests
- Improved rank tier system with expanded level structure
- Refactored avatar display, menu items, and menu rendering
- Improved auth token service and bearer authentication
- Enhanced Google OAuth integration and JWT RS256 handling
- Improved admin access control and shop permissions
- Refactored registration emails and comment auto-approval
- Replaced AGENTS.md with CLAUDE.md documentation

## [0.5.9] - 2026-01-06

### Changed
- **Shop Management Permissions**: Restricted `ec_can_manage_shop()` to users with `manage_options` capability until public release.
- **Shop Product Count**: Replaced dummy count with a native cross-site `WP_Query` to the shop blog (Blog ID 3) for accurate user-artist product tracking.

### Documentation
- Updated `CLAUDE.md` with current cross-site artist linking architecture details.

## [0.5.8] - 2026-01-05

### Changed
- **Decommissioned Profile URL Resolution**: Removed the `inc/author-links.php` logic as profile resolution has been migrated to the `extrachill-multisite` plugin for better architectural consolidation.
- **Artist Profile Lookup**: Migrated `ec_get_artist_profile_by_slug()` to `extrachill-multisite` plugin; added a pointer comment in `inc/artist-profiles.php`.

## [0.5.7] - 2026-01-04

### Changed
- **Decommissioned Legacy Membership UI**: Removed the legacy `network-memberships.php` administrative interface.
- **Admin Tools Migration**: Lifetime Membership management is now handled exclusively by the `extrachill-admin-tools` plugin's React-based interface via REST API.

## [0.5.6] - 2025-12-22

### Added
- Registration source and method tracking across all authentication flows (standard, Google OAuth)
- User meta storage for `registration_source` (web, extrachill-app) and `registration_method` (standard, google)
- Enhanced admin notification emails to include registration source and method details

### Changed
- Browser handoff system now uses site transients for network-wide compatibility
- Browser handoff handler updated to use admin_post hooks with proper redirect security
- Registration data processing enhanced with new metadata fields and app client defaults

### Technical
- Added `registration_source` and `registration_method` parameters to user creation workflow
- Improved browser handoff token security with allowed_redirect_hosts filtering
- Enhanced payload validation and sanitization for registration metadata

## [0.5.5] - 2025-12-22

### Added
- Browser handoff token system for mobile app authentication integration
- Single-use tokens with 60-second expiration for secure cookie bootstrapping
- Browser handoff handler with URL validation and automatic redirect

### Changed
- Updated site references in documentation: Blog ID 11 designated as "wire" and Blog ID 12 designated as "horoscope"

## [0.5.4] - 2025-12-21

### Added
- Avatar menu items builder function `extrachill_users_get_avatar_menu_items()` for centralized menu construction with priority-based sorting
- Shop permission helpers: `ec_can_manage_shop()` and `ec_get_shop_product_count_for_user()` for unified shop access control
- Mediavine ad blocklist output with global ad-free checking and site-specific override via `extrachill_should_block_ads` filter

### Changed
- Refactored avatar menu display to use new canonical menu items builder instead of inline logic
- Improved REST root URL detection in auth-utils.js with fallback chain and URL normalization for robust multisite support
- Added REST request detection guards to login handlers to prevent interference with REST API authentication endpoints
- Simplified admin notification emails by removing obsolete onboarding status tracking fields

### Technical
- New `inc/avatar-menu-items.php` file with centralized menu item builder logic
- New `inc/shop-permissions.php` file with shop permission checking functions
- Enhanced auth-utils.js with `normalizeRestRoot()` helper for proper URL handling across different multisite configurations

## [0.5.3] - 2025-12-20

### Added
- Minimum password length requirement (8 characters) across registration forms
- Turnstile captcha bypass for mobile app clients and local development environments
- Auto-login functionality after onboarding completion

### Changed
- Standardized CSS variable usage in onboarding block styles
- Refined Google sign-in button styling (fixed width, improved centering)

### Fixed
- Enhanced turnstile widget validation with existence checks
- Added minlength attribute to password input fields

### Documentation
- Updated CLAUDE.md with comprehensive Google OAuth and onboarding system documentation
- Enhanced README.md feature descriptions
- Updated implementation status and added user management documentation

## [0.5.2] - 2025-12-19

### Fixed
- Removed redundant "Sign up here" link from login tab in login/register block
- Added editor preview check in onboarding block to prevent rendering in admin/REST contexts
- Corrected Google OAuth API endpoint path in authentication utilities
- Added fallback refresh token table creation for existing plugin installations

## [0.5.1] - 2025-12-19

### Changed
- Refactored onboarding block to use WordPress build system with ES modules instead of legacy inline registration
- Updated build process to compile onboarding block and generate build assets
- Added automatic onboarding page creation during plugin activation on community site

## [0.5.0] - 2025-12-19

### Added
- Google OAuth authentication system with Sign-In buttons and RS256 ID token verification
- User onboarding system with post-registration username and artist/professional flag setup
- Onboarding Gutenberg block for streamlined user setup flow
- Shared authentication utilities (auth-utils.js) for common auth functions
- Enhanced avatar menu with artist management, link pages, and shop options
- OAuth infrastructure with RS256 ID token verification and Google service integration

### Changed
- Simplified registration form to email/password only (username and artist flags moved to onboarding)
- Registration flow now redirects to onboarding page after account creation
- Auto-generated usernames from email addresses
- Updated admin notification emails to reflect onboarding status

### Technical
- Added `inc/oauth/` directory with Google OAuth services
- Added `inc/onboarding/` directory with onboarding handlers
- Added `blocks/onboarding/` Gutenberg block
- New JavaScript files: `assets/js/auth-utils.js`, `assets/js/google-signin.js`
- Documentation: `docs/PLAN-onboarding-system.md`

## [0.4.3] - 2025-12-18

### Added
- `ec_get_artist_profile_by_slug()` function for network-wide artist profile lookup by taxonomy term slug
- Enhanced artist profile resolution with proper multisite blog switching and input validation

### Technical
- Improved artist profile relationship functions with canonical slug-to-post mapping

## [0.4.1] - 2025-12-17

### Added
- Network-wide automatic login page creation on plugin activation
- Fallback login page creation for new sites added after initial activation

### Changed
- Refactored plugin activation logic into dedicated `inc/core/activation.php` file
- Replaced BuddyPress artist invitation functions with native ExtraChill functions (`ec_get_pending_invitations`, `ec_add_artist_membership`, `ec_remove_pending_invitation`)
- Updated invitation URL parameter from `bp_accept_invite` to `ec_accept_invite`

### Technical
- Improved code organization by extracting activation logic to separate file
- Removed BuddyPress dependency for artist invitation handling
- Enhanced multisite setup automation with automatic login page creation

## [0.4.0] - 2025-12-16

### Added
- Auth token system with access tokens (15min TTL) and refresh tokens (30 days TTL)
- Device-based authentication with UUID v4 device tracking
- Network-wide refresh token storage in dedicated database table
- User badges system for artists, professionals, and team members
- Point-based rank system with 22 tiers from "Dew" to "Frozen Deep Space"
- REST API integration for login, register, and token refresh endpoints
- Mobile app authentication foundation with device management
- "Remember me" checkbox in login form
- Centralized notice system for authentication forms
- Refresh token table auto-installation on plugin activation

### Changed
- Login and registration now use REST API instead of admin-post forms
- Password reset auto-login now sets persistent auth cookie (matches registration)
- Profile URL resolution now prioritizes community profiles over author archives
- Authentication JavaScript completely rewritten for token-based auth
- CSS cleaned up to rely on theme form tokens
- Password reset error handling uses centralized notices and redirects

### Technical
- Added `inc/auth-tokens/` directory with database, service, and token helpers
- Added `inc/badges/user-badges.php` for structured user badge resolution
- Added `inc/rank-system/rank-tiers.php` for point-based ranking
- Refactored profile URL functions with explicit community and author archive helpers
- Updated plugin dependencies to include extrachill-api

## [0.3.4] - 2025-12-10

### Added
- Validation requiring artist or professional selection in join flow registration

### Changed
- Simplified avatar menu management URLs by removing pre-selection of latest artist

## [0.3.5] - 2025-12-11

### Added
- `ec_can_manage_artist()` function for network-wide artist profile permission checking

### Changed
- Updated avatar menu "Create Artist Profile" link to use dynamic site URL resolution
- Enhanced welcome email with improved link organization and added help resources (Contact Us, Tech Support)

### Technical
- Improved URL maintainability in avatar menu system
- Enhanced user onboarding experience in registration emails

## [0.3.3] - 2025-12-08

### Changed
- Replaced all hardcoded site URLs with dynamic `ec_get_site_url()` function calls for improved maintainability
- Updated CSS to use CSS variables for font sizes instead of hardcoded values
- Enhanced avatar display system with null safety checks for community blog ID
- Simplified avatar menu icon rendering by removing unused CSS classes

### Added
- New user management system overview documentation (`docs/user-management.md`)

### Technical
- Refactored URL handling in: login-register block, password reset system, author links, avatar menu, and registration emails
- Improved CSS maintainability with variable-based font sizing

## [0.3.2] - 2025-12-08

### Added
- `extrachill_new_user_registered` action hook fired after successful user creation for plugin extensibility

### Changed
- Removed fallback handling for `ec_icon()` function in avatar menu system - now always uses `ec_icon('user', 'avatar-default-icon')`
- Eliminated redundant fallback code following architectural principles

### Fixed
- PHP syntax error in avatar-display.php (removed unmatched closing brace)

## [0.3.1] - 2025-12-08

### Changed
- Replaced hardcoded blog IDs with dynamic `ec_get_blog_id()` lookups across all multisite operations for improved maintainability
- Enhanced security in redirect handler with proper `wp_unslash()` usage on REQUEST_URI
- Added validation for registration source URL with user-friendly error messaging
- Improved admin notification emails with better artist/professional flag handling
- Reordered user meta updates to prioritize registration page tracking

### Technical
- Refactored blog switching in: artist-profiles.php, author-links.php, avatar-display.php, online-users.php, user-creation.php, team-members.php
- Added fallback handling for missing `ec_get_blog_id()` function to maintain backward compatibility

## [0.3.0] - 2025-12-07

### Added
- Avatar menu now displays for logged-out users with login/register links
- Comprehensive accessibility improvements to avatar menu (ARIA attributes, keyboard navigation, screen reader support)
- Default user icon display for logged-out state using ec_icon() function

### Changed
- Refactored avatar menu from link-based to button-based toggle with proper semantic markup
- Removed redundant headings and descriptions from login/register block forms
- Reduced form container margins for better spacing (30px → 10px)
- Updated CLAUDE.md to reflect 9 active sites (Blog IDs 1–5, 7–11) with docs at Blog ID 10

### Accessibility
- Added aria-expanded attribute to avatar menu toggle button
- Implemented keyboard support (Enter/Space) for menu activation
- Added screen reader text for menu toggle
- Enhanced focus management and visual focus indicators
- Added role="menu" to dropdown container

## [0.2.4] - 2025-12-05

### Changed
- Relocated avatar upload UI functionality to extrachill-community plugin for better architectural separation of concerns
- Removed `inc/avatar-upload.php` file (avatar upload UI now provided by extrachill-community plugin)
- Removed `assets/js/avatar-upload.js` (avatar upload JavaScript now provided by extrachill-community plugin)
- Updated plugin initialization to remove require_once for avatar-upload.php
- Refactored include file loading order in main plugin file to prioritize authentication handlers

### Refactoring
- Consolidated avatar handling: extrachill-users provides network-wide display logic, extrachill-community provides upload UI
- Both plugins now use unified REST API endpoint `/wp-json/extrachill/v1/media` from extrachill-api for all avatar operations
- Cleaner separation of concerns between plugins following KISS (Keep It Simple, Stupid) principle
- Reduced modular organization from 18 to 17 include files

### Documentation
- Updated CLAUDE.md to reflect consolidated avatar system architecture
- Updated plugin loading order documentation to reflect include file reorganization
- Clarified that avatar upload interface now lives exclusively in extrachill-community plugin
- Added note that both plugins use centralized REST API endpoint for upload operations

## [0.2.3] - 2025-12-05

### Changed
- Refactored avatar upload system to use unified REST media endpoint (`/wp-json/extrachill/v1/media`) instead of dedicated user avatar endpoint
- Removed `extrachill_process_avatar_upload()` function from `inc/avatar-upload.php` - processing logic now handled by unified media endpoint in extrachill-api plugin
- Updated avatar upload JavaScript to include context and target_id parameters for unified endpoint
- Enhanced error handling in avatar upload script with additional safety checks

### Technical
- Consolidated media upload handling across plugins for better maintainability
- Updated `inc/avatar-upload.php` to focus solely on UI rendering and asset loading

## [0.2.2] - 2025-12-05

### Fixed
- Improved avatar upload nonce handling by using dedicated REST nonce instead of wpApiSettings
- Removed unnecessary wp-api script enqueue from avatar upload assets

## [0.2.1] - 2025-12-05

### Added
- `ec_get_latest_artist_for_user()` function to determine most recently active artist profile based on link page modification times
- `ec_get_link_page_count_for_user()` function to count link pages across all user artist profiles
- Enhanced logged-in user display in login/register block with avatar card and improved action buttons
- Comprehensive CLAUDE.md documentation file consolidating all architectural and development information
- Dynamic avatar menu labels that adapt based on number of artists and link pages

### Changed
- Improved error handling in avatar upload JavaScript with better fetch API response processing
- Refactored avatar menu system to leverage new artist utility functions for cleaner code
- Enhanced EC_Redirect_Handler integration with theme notice system for consistent messaging
- Simplified registration form by removing redundant explanatory text from checkboxes
- Updated README.md to reference new CLAUDE.md documentation and highlight v0.2.0 features

### Fixed
- Removed redundant message displays from password reset forms to prevent duplicate notifications
- Streamlined login/register block by removing unused notice rendering code

### Documentation
- Migrated from CLAUDE.md to comprehensive CLAUDE.md with complete plugin architecture documentation

## [0.2.0] - 2025-12-02

### Version Reset & Strategy
**Version Reset**: Intentionally reset from 1.1.1 to 0.1.1 to establish proper semantic versioning foundation. Previous versioning was inconsistent with semantic versioning principles. Starting fresh allows us to properly track architectural improvements and feature additions going forward.

### Added
- EC_Redirect_Handler class for centralized authentication flow management
- Direct block rendering for login/register and password reset forms
- Enhanced roster invitation token validation and artist profile integration
- REST API-compatible avatar upload system with vanilla JavaScript
- Improved mobile responsiveness with proper icon sprite handling

### Changed
- Major architectural refactor: moved authentication files to inc/auth/ directory
- Moved core business logic to inc/core/ directory for better organization
- Replaced jQuery AJAX with native fetch API for avatar uploads
- Removed CSS variable fallback values throughout stylesheets
- Enhanced error handling with centralized message system
- Improved nonce verification and input sanitization security

### Deprecated
- Flat file structure for authentication files (now organized in auth/ and core/ subdirectories)

### Fixed
- Improved mobile icon display using proper sprite system
- Enhanced form validation and error messaging consistency

### Security
- Enhanced CSRF protection with improved nonce verification
- Strengthened input sanitization across authentication forms
- Better security headers in REST API avatar upload endpoint

### Architecture
- **OOP Implementation**: Began implementing Object-Oriented Programming patterns with EC_Redirect_Handler class
- **Single Responsibility**: Improved code organization by separating authentication handlers from core business logic
- **Maintainability**: Enhanced code structure for better long-term maintenance and extensibility

## [0.1.1] - 2025-11-29

### Added
- Registration page and timestamp tracking for user analytics
- REST API-compatible avatar upload function for extrachill-api integration
- Team member access to wp-admin and admin bar

### Changed
- Refactored avatar upload system to use WordPress REST API instead of AJAX
- Updated plugin description to emphasize single source of truth role
- Enhanced admin notification emails with registration page information
- Improved CSS to use CSS variables without fallbacks
- Added consistent button styling across login/registration forms

### Fixed
- Removed jQuery dependency from avatar upload JavaScript
- Updated site count references to the active multisite sites (docs at Blog ID 10; wire at Blog ID 11; horoscope at Blog ID 12) in documentation

### Dependencies
- Added extrachill-api as required plugin

# Changelog

## [2.2.0] - 2026-12-30

### Added
- invite Artist Corner authors to create a profile

## [2.1.0] - 2026-12-30

### Added
- enable instant Artist Platform access from settings

### Fixed
- embed shared videos when the URL is linked or inline

## [2.0.0] - 2026-12-29

### Added
- open the network menu from the site title on every site

### Changed
- remove legacy forum upvotes

## [1.38.8] - 2026-12-27

### Changed
- read managed venues, sellers and community totals in-process

## [1.38.7] - 2026-12-26

### Changed
- delete finished ban, notification, guest list and booking upgrades

## [1.38.6] - 2026-12-26

### Changed
- delete finished one-time migrations

## [1.38.5] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [1.38.4] - 2026-12-23

### Fixed
- say what can stay public before account deletion

## [1.38.3] - 2026-12-23

### Fixed
- alert subscribers when topics are tagged after posting

## [1.38.2] - 2026-12-22

### Fixed
- honor the reply form's subscription checkbox

## [1.38.1] - 2026-12-22

### Changed
- Rebuilt with homeboy 0.562.2; no source changes

## [1.38.0] - 2026-12-22

### Added
- center the logo on phones and replace the notification bell with an avatar dot

## [1.37.7] - 2026-12-21

### Changed
- move Phase 4 cross-site work behind owner boundaries

## [1.37.6] - 2026-12-21

### Fixed
- align sitemap health assignments

## [1.37.5] - 2026-12-21

### Changed
- move cross-site reads into owner contracts

## [1.37.4] - 2026-12-20

### Changed
- move Community reads onto the Events contract

## [1.37.3] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [1.37.2] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [1.37.1] - 2026-12-02

### Fixed
- load topic/reply entity config on edit pages so edit autosave runs

## [1.37.0] - 2026-11-30

### Added
- extrachill/ui modal piece; move Link Page tabs onto the Interactivity router

## [1.36.1] - 2026-11-30

### Fixed
- align community, newsletter and contact breakpoints
- migrate community, newsletter, and events button classes
- generate readable colors for taxonomy badges
- resolve @extrachill workspace packages via file: specs

## [1.36.0] - 2026-11-28

### Added
- ship shared component styles and migrate the topic modal

## [1.35.2] - 2026-11-28

### Fixed
- logged-out upvote links to login instead of a dead control
- single complete breadcrumb on reply edit

## [1.35.1] - 2026-11-28

### Fixed
- boot core-dependent smokes from HOMEBOY_WORDPRESS_CORE_ROOT

## [1.35.0] - 2026-11-17

### Added
- manage two-step sign-in from Settings → Security
- all activity consumers show forum, blog and event comments

## [1.34.1] - 2026-11-17

### Changed
- single activity feed with comment source

## [1.34.0] - 2026-11-17

### Added
- comments in activity feed and comment notifications

## [1.33.1] - 2026-11-17

### Fixed
- repoint adapters at current community, newsletter and shop abilities

## [1.33.0] - 2026-11-17

### Added
- comments as network activity

## [1.32.5] - 2026-11-17

### Fixed
- link registered comment authors to community profiles

## [1.32.4] - 2026-11-17

### Fixed
- plain Local Scene wording for artists and Frozen Foods Aisle rank label

## [1.32.3] - 2026-11-17

### Fixed
- give artist subscribers a way to unsubscribe

## [1.32.2] - 2026-11-16

### Fixed
- link internal pages at their canonical slashless URL

## [1.32.1] - 2026-11-16

### Fixed
- confirm email changes on the front-end Settings page

## [1.32.0] - 2026-11-16

### Added
- self-serve account deletion on the website

## [1.31.1] - 2026-11-16

### Changed
- Run Docs Agent

## [1.31.0] - 2026-11-15

### Added
- push delivery channel for notifications

## [1.30.6] - 2026-11-15

### Changed
- one cached artist identity read instead of cross-blog lookups

## [1.30.5] - 2026-11-15

### Changed
- one ec_with_blog helper and restore-safe switches

## [1.30.4] - 2026-11-14

### Changed
- Run Docs Agent

## [1.30.3] - 2026-11-12

### Changed
- one rate-limit primitive in extrachill-network

## [1.30.2] - 2026-11-05

### Changed
- resolve in-repo validation dependencies by path, not archived repos

## [1.30.1] - 2026-11-02

### Changed
- declare jest configs as intentional release package omissions
- move scripts-30+ consumers to @wordpress/scripts ^37

## [1.30.0] - 2026-11-02

### Added
- contextual help links from product screens to docs articles

## [1.29.0] - 2026-11-01

### Added
- actor user_id in recent activity and author_id filter on list-topics

## [1.28.0] - 2026-11-01

### Added
- report content and block members

### Changed
- package on PHP 8.4 and give community's Node build its workspace deps
- drop function_exists guards on ec_get_blog_id / ec_get_site_url
- consume in-tree @extrachill packages via local_workspace_dependencies

### Fixed
- untrack npm pack tarball committed by a release
- ship mapped plugin user documentation

## [1.27.7] - 2026-10-31

### Changed
- hoist per-plugin workflows to the repo root

## [1.27.6] - 2026-10-22

### Changed
- Replace block clients with core abilities and fix anonymous public reads

## [1.27.5] - 2026-10-22

### Fixed
- default optional ability object inputs to empty arrays

## [1.27.4] - 2026-10-20

### Changed
- opt out of npm publish — this is a WordPress plugin, not an npm package

## [1.27.3] - 2026-10-20

### Changed
- add end-user docs gate (count, titles, pinned voice check)
- run on gpt-6-luna
- maintain end-user docs with Automattic/docs-agent

### Fixed
- require Node >=22 so the release runner stops installing Node 14
- 404 banned users' public profiles; drop them from sitemap + leaderboard
- nofollow ugc on user profile links and noindex non-participant profiles

## [1.27.2] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [1.27.1] - 2026-09-21

### Changed
- commit the npm lockfile so releases can run
- add continuous release pipeline

## [1.27.0] - 2026-09-18

### Added
- add Connected Apps section to user settings Security tab

### Changed
- wire managed Homeboy CI gate

## [1.26.2] - 2026-09-08

### Fixed
- guard the legacy shortlink resolver with get_post_status()
- redirect legacy ?p= shortlinks to the canonical blog post
- replace dead Breeze cache calls with extrachill-cache API

## [1.26.1] - 2026-08-23

### Fixed
- announce profile mutation outcomes
- normalize notification author IDs
- show profile save feedback

## [1.26.0] - 2026-08-15

### Added
- expose canonical forum read abilities

### Fixed
- satisfy Community release type checks
- clear release lint findings
- separate topic engagement actions

## [1.25.0] - 2026-08-12

### Added
- expose recent public community activity

### Changed
- resolve subscription presentation through owners

### Fixed
- satisfy public voices release lint
- bootstrap venue voice authority

## [1.24.2] - 2026-08-04

### Changed
- remove email-sharing permissions

### Fixed
- distinguish Community posts from blog articles

## [1.24.1] - 2026-07-31

### Changed
- Make the test suite discoverable and runnable

### Fixed
- restore homepage topic form filter after errors
- allow homepage topic creation for participants

## [1.24.0] - 2026-07-29

### Added
- add accountable managed public voices
- centralize account subscription inventory
- centralize Local Scene digest consent

### Changed
- migrate community notifications to receipts

### Fixed
- align subscription recipient test contract
- satisfy receipt notification contracts
- resolve bbPress validation dependency to the real plugin
- resolve release lint findings from merged topic classification
- use network classification for community topics
- resolve scoped release lint findings
- prevent community author spoofing
- simplify homepage post composer
- clarify artist email access settings

## [1.23.0] - 2026-07-20

### Added
- add concert privacy settings

## [1.22.1] - 2026-07-18

### Fixed
- defer composer contract publication

## [1.22.0] - 2026-07-18

### Added
- publish discussion composer contract
- continue entity discussions in composer
- add role-aware artist platform CTA

### Fixed
- use canonical artist profile permalinks

## [1.21.0] - 2026-07-15

### Added
- welcome community newcomers

## [1.20.5] - 2026-07-14

### Fixed
- redirect retired article topics to blog posts

## [1.20.4] - 2026-07-13

### Fixed
- declare webpack config as build-only
- cache and bound Twitter oEmbed requests during content rendering (#196)
- claim community topic notifications before delivery

## [1.20.3] - 2026-07-13

### Fixed
- restore accurate topic pagination label

## [1.20.2] - 2026-07-13

### Fixed
- honor reply pagination on topics

## [1.20.1] - 2026-07-13

### Fixed
- integrate Local Scene prompt with notices

## [1.20.0] - 2026-07-13

### Added
- prompt members to choose Local Scene

## [1.19.1] - 2026-07-13

### Changed
- Clear residual gate lint errors (dependency-group + smoke script)

## [1.19.0] - 2026-07-13

### Added
- notify artist subscribers of new discussions

## [1.18.1] - 2026-07-13

### Changed
- Internal improvements

## [1.18.0] - 2026-07-13

### Added
- add artist-tagged community discussions

## [1.17.1] - 2026-07-12

### Changed
- convert contribution heatmap to headless Gutenberg block

## [1.17.0] - 2026-07-12

### Added
- heatmap year navigation back to the user's join year

## [1.16.3] - 2026-07-12

### Fixed
- deep-link Recent Conversations cards to the user's latest reply

## [1.16.2] - 2026-07-12

### Changed
- Use let/const in heatmap tooltip JS
- Clear remaining phpcs errors blocking release lint gate

### Fixed
- clear phpcs errors from profile-polish changes

## [1.16.1] - 2026-07-12

### Changed
- Profile polish: reorder page flow and compose topic cards in the feed

### Fixed
- style Local Scene member cards

## [1.16.0] - 2026-07-12

### Added
- add Local Scene member archives

## [1.15.0] - 2026-07-12

### Added
- link Local Scene profile badges
- notify festival subscribers about discussions
- add festival-tagged community discussions

## [1.14.0] - 2026-07-12

### Added
- adopt canonical Local Scene

## [1.13.2] - 2026-07-12

### Fixed
- consume corrected ability client

## [1.13.1] - 2026-07-12

### Fixed
- use Users-owned event market search

## [1.13.0] - 2026-07-12

### Added
- add default event market setting
- add Notifications tab to user-settings block + link from notifications page (#152)
- bridge bbPress topic subscriptions into notification system

## [1.12.0] - 2026-07-06

### Added
- add GitHub-style contribution heatmap to user profiles

### Changed
- convert community to points-engine consumer, contribute bbPress sources

## [1.11.4] - 2026-07-05

### Fixed
- align concert/music-fan cards with profile card styling, correct template div nesting, prune dead CSS
- correct community profile visual bugs (artist list bullets, half-width activity feed, empty about card, stray hr, overflow, h3 headings)

## [1.11.3] - 2026-07-05

### Fixed
- restore bbPress reply-editor autofocus after IBE removal

## [1.11.2] - 2026-06-30

### Changed
- keep community-get-stats off the core abilities REST surface

## [1.11.1] - 2026-06-30

### Fixed
- expose community-get-stats over REST for cross-site NetworkStats #140

## [1.11.0] - 2026-06-28

### Added
- show 'last seen' / 'online now' status on forum profiles

### Changed
- relabel the live forum-archive flag so it stops posing as a homepage lever

## [1.10.2] - 2026-06-16

### Changed
- Internal improvements

## [1.10.1] - 2026-06-15

### Fixed
- add .npmrc legacy-peer-deps to unblock release build npm install
- guard ability category registration against double-fire _doing_it_wrong notice
- point no-JS new-topic button fallback at a working topic form

## [1.10.0] - 2026-06-06

### Added
- click-to-read on the notifications page

## [1.9.4] - 2026-06-06

### Changed
- remove dead artist-cards-on-homepage CSS from home.css
- migrate community blocks to wp-native-client

### Fixed
- expose bbPress reply/topic CPT to REST on front-end edit pages

## [1.9.3] - 2026-06-01

### Fixed
- finish community homepage layout — center feed, fix stale forum-archive grid (#107)

## [1.9.2] - 2026-06-01

### Changed
- clear WPCS yoda false positive in room chip status filter

### Fixed
- remove O(author lifetime posts) points recompute from forum write path
- remove phpcs:enable comment embedded in $wpdb->prepare() SQL strings
- render browse-rooms chips with canonical taxonomy-badge pill (#106)

## [1.9.1] - 2026-06-01

### Changed
- remove bell render (moved to extrachill-users) (refs Extra-Chill/extrachill-users#104)
- remove dead bp_ follow-system remnants

### Fixed
- exclude hidden/private forums from homepage room chips (#104)

## [1.9.0] - 2026-05-31

### Added
- attach artist taxonomy to community topic post type
- pluggable point sources via ec_rank_extra_points filter
- link concert-history top terms to cross-site profiles
- realize The Lab as the platform differentiator room (#69)
- bridge My Shows concert history onto community profile
- feed-first community homepage — promote activity feed, demote forum index to room chips
- composer term-picker for curated network taxonomy tagging (#59)
- consolidate geographic forums into Live Shows & Scenes (#58)
- wire community topics into canonical location-badge architecture

### Changed
- phpcbf autofix sweep for WordPress coding standards (#39)
- split topic-reply-abilities.php god-file by concern
- drop blob migration, start fresh on network substrate
- migrate community notifications onto network substrate
- prune draft-system overlap with core /autosaves (#76)
- Phase 4 follow-up: retire Shakedown Street marketplace forum + salvage origin story + re-add 14090
- remove dead TinyMCE editor stack
- decouple global /recent feed from profile activity feed (#67)
- clear phpcs lint debt (release preflight)
- consume theme tokens + clear phpcs lint debt

### Fixed
- route topic/reply edit autosaves through WP core /autosaves (#37)
- schedule points-recalc cron in activation, unschedule in deactivation (closes #49)

## [1.8.1] - 2026-05-30

### Changed
- drop ad-hoc --brand-blue token, use theme --link-color
- derive artist URL from ec_get_site_url instead of hardcoded domain (refs #36)

## [1.8.0] - 2026-05-30

### Added
- add rank-progress bar to bbPress profile

### Changed
- retire duplicate community-get-leaderboard ability

### Fixed
- define --brand-blue-rgb token for rank-progress track

## [1.7.3] - 2026-05-30

### Changed
- drop duplicated rank ladder, delegate to extrachill-users (closes #40)

### Fixed
- Fix output escaping in community templates (issue #39)
- add missing text domain to user verification i18n calls

## [1.7.2] - 2026-05-30

### Changed
- apply phpcbf auto-fixes for WordPress Coding Standards

## [1.7.1] - 2026-05-30

### Fixed
- remove paragraph tag from community latest post markup

## [1.7.0] - 2026-05-29

### Added
- add forum topic/reply editor abilities (community-multisite#33)

### Fixed
- replace user_meta blob with custom table to eliminate lost-update race

## [1.6.2] - 2026-05-25

### Changed
- migrate bbPress iframe styles to canonical enqueue_block_assets

## [1.6.1] - 2026-05-24

### Fixed
- port @mentions completer from blocks-everywhere

## [1.6.0] - 2026-05-24

### Added
- add markdown format support to community-create-reply/topic

## [1.5.0] - 2026-05-24

### Added
- register community-domain abilities (#24)

### Fixed
- enforce user identity at the bbPress draft ability boundary

## [1.4.0] - 2026-04-02

### Added
- unify bbPress notices into theme notice system

### Changed
- remove function_exists('wp_get_ability') guards
- Add mobile gutter to forum description and create topic button
- Revert "refactor: remove inline styles from edit-profile, use shared components"
- remove inline styles from edit-profile, use shared components
- align edit-profile and user-settings to same block pattern
- kill phantom classes and fix double-nesting in community blocks
- remove main-content wrapper from community templates
- restore working edit-profile and user-settings blocks
- remove redundant wrappers and panel classes
- align user blocks with layout contract

### Fixed
- align block.json versions with plugin version
- add gutter to edit-profile block on bbPress route
- enqueue upvote JS on community homepage
- align block.json version with plugin version
- restore block header titles
- breadcrumbs mobile gutter on community pages
- replace dead page-content wrappers with community-section-header
- community-section-header mobile gutter on all bbpress pages
- single topic gutters and sidebar card mobile treatment
- community homepage card padding and header gutters
- restore mobile full-width panels on tab panels

## [1.3.86] - 2026-03-26

### Fixed
- restore forum subscription gutter

## [1.3.85] - 2026-03-26

### Changed
- align community layout with full-width utilities

## [1.3.84] - 2026-03-26

### Changed
- align community surfaces with shared padding
- align headless community blocks with shared and theme systems

### Fixed
- restore homepage topic action gutters

## [1.3.83] - 2026-03-26

### Changed
- rely on shell header defaults

### Fixed
- remove homepage topic actions gutter

## [1.3.82] - 2026-03-26

### Fixed
- scope community gutters to page chrome

## [1.3.81] - 2026-03-26

### Changed
- remove legacy community page wrappers

## [1.3.80] - 2026-03-26

### Fixed
- center community settings shells

## [1.3.79] - 2026-03-26

### Changed
- remove community panel titles

## [1.3.78] - 2026-03-26

### Fixed
- remove double gutters from forum homepage cards

## [1.3.77] - 2026-03-26

### Changed
- align forum homepage cards to theme edge contract

### Fixed
- add gutter to community homepage actions

## [1.3.76] - 2026-03-26

### Fixed
- restore shared edge gutters on homepage topics

## [1.3.75] - 2026-03-26

### Changed
- standardize mobile edge classes

## [1.3.74] - 2026-03-26

### Changed
- normalize homepage mobile edge breakout

## [1.3.73] - 2026-03-26

### Changed
- restore shared topic grid layout

## [1.3.72] - 2026-03-26

### Changed
- move shared topic card styles upstream

## [1.3.71] - 2026-03-26

### Changed
- match topics loop wrapper on homepage

## [1.3.70] - 2026-03-26

### Fixed
- fix homepage topic card include path

## [1.3.69] - 2026-03-26

### Changed
- restore homepage card rendering and padding

## [1.3.68] - 2026-03-26

### Changed
- reuse BlockShellInner for leaderboard layout

### Fixed
- fix homepage topic card context regression

## [1.3.67] - 2026-03-26

### Changed
- pass explicit topic context to shared card template
- remove leftover homepage topic overrides

## [1.3.66] - 2026-03-26

### Changed
- reuse topic card template on homepage

## [1.3.65] - 2026-03-26

### Changed
- remove homepage forum chrome wrappers

## [1.3.64] - 2026-03-26

### Changed
- unify forum card inner layout

## [1.3.63] - 2026-03-26

### Changed
- align recently active mobile breakout

## [1.3.62] - 2026-03-26

### Changed
- remove recently active footer chrome

## [1.3.61] - 2026-03-26

### Changed
- remove recently active heading chrome

## [1.3.60] - 2026-03-26

### Changed
- remove homepage action chrome wrappers

## [1.3.59] - 2026-03-26

### Changed
- simplify forum homepage and chrome layout

## [1.3.57] - 2026-03-26

### Fixed
- fix forum chrome and homepage card surfaces
- fix single forum create topic action

## [1.3.56] - 2026-03-26

### Changed
- reuse surface card primitive in bbPress

## [1.3.55] - 2026-03-26

### Changed
- wrap forum description in page chrome

## [1.3.54] - 2026-03-26

### Changed
- adopt theme mobile surface primitive

## [1.3.53] - 2026-03-26

### Changed
- simplify community bbPress CSS
- refine community mobile and bbPress list styling
- update community components dependency to 0.4.31

## [1.3.52] - 2026-03-26

### Changed
- merge released community lineage into main
- align community block source of truth
- v1.3.41
- remove redundant bbPress mobile chrome override
- v1.3.40
- update components dependency to 0.4.31

### Fixed
- fix bbPress mobile forum page spacing

## [1.3.51] - 2026-03-26

### Changed
- update components dependency to 0.4.30
- remove duplicate edit profile shell gap

## [1.3.50] - 2026-03-26

### Changed
- update components dependency to 0.4.29

## [1.3.49] - 2026-03-26

### Changed
- update components dependency to 0.4.28

## [1.3.48] - 2026-03-26

### Changed
- update components dependency to 0.4.27

## [1.3.47] - 2026-03-26

### Changed
- use shared inner wrapper across community blocks
- use shared block inner wrapper in community

## [1.3.46] - 2026-03-26

### Changed
- use standard button sizes in edit profile

## [1.3.45] - 2026-03-26

### Changed
- consume shared tab layout in community blocks

## [1.3.44] - 2026-03-26

### Changed
- align community block metadata versions
- update components dependency to 0.4.24
- align headless community blocks with shared shell model
- Update community to components 0.4.23
- Bump block assets after accordion collapse behavior
- Bump block assets after responsive tabs root cleanup
- Bump block assets after responsive tabs phone breakpoint fix
- Bump block assets after removing mobile color overrides
- Bump block assets after responsive tabs interaction fix
- Update community to components 0.4.16
- Add block metadata to Homeboy version targets

## [1.3.43] - 2026-03-25

### Changed
- Bump block assets after shared surface tweaks

## [1.3.42] - 2026-03-25

### Changed
- Bump block assets after shared desktop panel fix

## [1.3.41] - 2026-03-25

### Changed
- Bump block asset versions after mobile tabs fix

## [1.3.40] - 2026-03-25

### Changed
- Adopt clean-break shared settings shell and tabs

## [1.3.39] - 2026-03-25

### Changed
- Reduce settings shell styling to shared component usage

## [1.3.38] - 2026-03-25

### Changed
- Restore desktop tab spacing after responsive tabs refactor

## [1.3.37] - 2026-03-25

### Changed
- Use shared responsive tabs with mobile accordion settings

## [1.3.36] - 2026-03-25

### Changed
- Restore mobile inset padding inside unwrapped settings shell

## [1.3.35] - 2026-03-25

### Changed
- Add breathing room below settings tab divider

## [1.3.34] - 2026-03-25

### Changed
- Prototype unwrapped settings shell with carded panels

## [1.3.33] - 2026-03-25

### Changed
- Allow settings shell to expand edge to edge on mobile

## [1.3.32] - 2026-03-25

### Changed
- Bump block asset versions for settings cache busting

## [1.3.31] - 2026-03-25

### Changed
- Align settings shell and panels with shared depth surfaces

## [1.3.30] - 2026-03-25

### Changed
- Group settings tabs into the shell header region

## [1.3.29] - 2026-03-25

### Changed
- Remove legacy settings page shell and tab bridge

## [1.3.28] - 2026-03-25

### Changed
- Refactor settings shell layout around shared header and tabs

## [1.3.27] - 2026-03-25

### Changed
- Update community settings surfaces for shared mobile shell hierarchy

## [1.3.26] - 2026-03-25

### Changed
- Add shell-contained headers and deeper nesting to community blocks

## [1.3.25] - 2026-03-25

### Changed
- Adopt shared shell wrapper at community block roots

## [1.3.24] - 2026-03-25

### Changed
- Update shared components to 0.4.2 for mobile panel behavior

## [1.3.23] - 2026-03-25

### Changed
- Use shared panel and action primitives in community blocks

## [1.3.22] - 2026-03-25

### Changed
- Use shared Tabs in edit-profile block

## [1.3.21] - 2026-03-25

### Changed
- Enqueue shared tabs styles for user settings block

## [1.3.20] - 2026-03-25

### Changed
- Use shared Tabs and expose existing artist state in settings

## [1.3.19] - 2026-03-25

### Changed
- Update @extrachill/api-client dependency to 0.3.0
- Remove legacy settings and profile editor code
- Patch parity gaps in settings and edit-profile blocks
- Add headless Gutenberg blocks for user settings and edit profile
- Add topic/reply CRUD abilities for programmatic forum interaction

### Fixed
- Fix fatal error: replace undefined bbp_is_user_moderator() with user_can moderate check

## [1.3.18] - 2026-03-20

### Changed
- Rewrite leaderboard block as headless React/TypeScript with tokens

## [1.3.17] - 2026-03-20

### Changed
- Migrate leaderboard block to @extrachill/api-client

## [1.3.16] - 2026-03-20

### Changed
- Add location-colored borders to Local Scenes forum cards

## [1.3.15] - 2026-03-20

### Changed
- Render Local Scenes subforums as taxonomy badges with topic counts

## [1.3.14] - 2026-03-20

### Changed
- Add community abilities for upvotes, notifications, ranks, forums, stats, and cache

## [1.3.13] - 2026-03-13

### Changed
- Register community ability category safely
- Register community ability category
- Make community drafts abilities first
- Inject bbPress editor endpoints for Blocks Everywhere
- Show forum create topic shortcut before cross site links
- Append forum create topic shortcut to visible description output
- Render forum create topic shortcut with description hook

## [1.3.12] - 2026-03-12

### Changed
- Show forum create topic shortcut before login gate

## [1.3.11] - 2026-03-12

### Changed
- Add create topic shortcut on bottom level forums
- Update changelog for v1.3.9 and v1.3.10

## [1.3.10] - 2026-02-27

### Changed
- Migrate hardcoded border-radius values to CSS variables across 9 files
- Normalize 767px breakpoints to 768px in topics-loop.css and home.css

### Fixed
- Fix duplicate font-size rule in leaderboard.css

## [1.3.9] - 2026-02-27

### Changed
- Bump edge-to-edge breakpoint from 400px to 480px in replies-loop.css, topics-loop.css, bbpress.css

## [1.3.8] - 2026-02-12

### Fixed
- Fix bbpress-editor jQuery dependency warning when theme deregisters jQuery

## [1.3.7] - 2026-02-01

### Fixed
- Fix profile reply/topic counts using raw database queries

## [1.3.6] - 2026-01-31

### Changed
- Add edge-to-edge forum cards on small screens (≤400px)

### Fixed
- Fix user profile reply count and add pagination to user content pages

## [1.3.5] - 2026-01-30

### Fixed
- Fix revision log spacing override from content list rules

## [1.3.4] - 2026-01-30

### Fixed
- Fix revision log showing unlogged edits, refine styling

## [1.3.3] - 2026-01-28

### Changed
- Standardize forum cross-site links with centralized renderer

## [1.3.2] - 2026-01-28

### Fixed
- Fix printf argument count mismatch in forum location links

## [1.3.1] - 2026-01-28

### Changed
- Remove redundant label from forum location cross-site links

## [1.3.0] - 2026-01-28

### Changed
- Remove hardcoded URL fallback in schema breadcrumbs
- Add location taxonomy support for bbPress forums

## [1.2.5] - 2026-01-27

### Changed
- Remove redundant link styling that blocked theme hover states

## [1.2.4] - 2026-01-27

### Added
- Enhanced reply card UI with footer actions

### Changed
- Version 1.2.3: Add schema breadcrumbs for community pages
- Version 1.2.2: Modularize TinyMCE CSS and update documentation
- Version 1.2.1
- Version 1.2.0: Inline reply system and TinyMCE refactoring
- Version 1.1.4: Subforum activity improvements and settings UI refinement
- Version 1.1.3: Artist access request API modernization
- Version 1.1.2: Filter bar integration and UI refactoring
- Version 1.1.1: Gutenberg block addition and JavaScript modernization
- Version 1.1.0: bbPress drafts and UTF-8 hotfix
- Version 1.0.17: Activation setup, homepage modal, editor compatibility
- Merge branch 'experimental/blocks-everywhere'
- Update AGENTS.md: Add branch strategy and document new topic modal
- Add Blocks Everywhere integration (experimental)
- Add new topic modal for homepage topic creation
- Version 1.0.16: Forum freshness improvements and cache invalidation enhancements
- Version 1.0.15: UI improvements and form layout enhancements
- Version 1.0.14: CSS standardization and template fixes
- Version 1.0.13: CSS standardization, responsive design improvements, and JavaScript enhancements
- Version 1.0.12: JavaScript architecture refactoring and bbPress UI consolidation
- Version 1.0.11: Dynamic blog ID resolution and multisite configuration improvements
- Version 1.0.10: Dynamic blog ID resolution and multisite configuration improvements
- Version bump to 1.0.9
- Version 1.0.8: Cache invalidation system, asset refactoring, and performance improvements
- Version 1.0.7: JavaScript refactoring and script dependency fixes
- Version 1.0.6: REST API integration for media uploads and avatar upload UI
- Version 1.0.5: Artist platform access integration and JavaScript improvements
- Version bump to 1.0.4
- Version 1.0.3: Navigation integration and recent feed refactoring
- Version 1.0.2: Enhanced reply card UI with footer actions
- Version 1.0.1: JavaScript migration, UI improvements, and feature enhancements
- jquery -> vanilla javascript migration in the system
- breadcrumbs update
- back to home link update
- many updates
- documentation alignment
- aligned button classes with theme styles
- Refactor user profile features, remove custom avatar functionality, and enhance bbpress integration
- replaced standard logged out reply form with login-register block
- working on splittling out artist platform from community for cleaner separation of concerns
- finishing the migration from theme to plugin. just sent it live. final bugfixes underway
- continued cleanup of community plugin.
- more cleanup and removal of unneccesary functionality. not quite done yet, but getting closer.
- removed settings page template, converted to use hook based system
- pulled out login register and other elements into components
- Comprehensive code updates and documentation alignment
- continued cleanup of theme functions and templates, transforming into plugin. still much to do.
- started migrating this theme to plugin. removed header and footer. that is the point of no return.
- Remove QR code dependency from composer.json
- modified recent feed to fix topic starter not showing
- Reducing bbPress dependency, fixing some bugs and adjusting styles
- removed most active users. removed hardcoded menu from notification avatar menu in favor of filter system for the artist platform to use
- Complete artist platform migration: Remove all band/link page functionality
- total theme reorganization
- Major wp_surgeon cleanup: Phase 1 - Function prefixes and file organization
- Update repository for migration 🤖 Generated with [Claude Code](https://claude.ai/code)
- Priority 1 cleanup: Remove dead code and misleading comments
- Comprehensive documentation alignment and architectural improvements
- Update documentation and fix theme architecture references
- Pre-migration backup: Add CLAUDE.md project documentation
- added subscribers featture, featured link, and social icon position option
- refactored live preview, stablized logic, cleaned up and optimized for future expansion. this version is stable as far as i'm aware, just has lots of debug logs
- working version
- launched extrachill.link
- band platform & link page functional
- added bank link page and more
- lots of changes, more to come
- added some css modularity
- footer matches blog
- paginated search... more
- customized search template to mimic bbpress format
- moved custom forum descriptions to their own file
- test
- implemented cross site upvote sync
- removed topic form from 1494
- no changes realy
- cross site login should work seamlessly now
- quick post feature added
- notifications to editng
- made user id available to upvote script
- bolded username for logged out users
- made work better on phones
- deleted - typo file name
- maxes out at 5 retries now
- moved to new js file
- hide if user is not logged in
- created for non technologically inclined
- added quick post
- duplicated, mistake, was messing me up
- made deshboard more engaging with stats and more detailed content, removed back to previous page link
- commented out posting tips
- added more links to welcome email
- this is my custom generatepress child theme for bbpress.

### Fixed
- fixed templating and styles to properly align with our new system
- fixed recent feed template to properly show replies and topic openers
- fixed homepage bug with collapsable forum
- fixing all errors related to migrating the artist platform into a plugin. some reorganization, lots more to be done
- fixed some errors and optimized some queries
- fixed broken link saves
- fixed the save once and for all
- fixed custom avatar uploads
- fixed instagram oEmbeds
- fixed follows . unfollows
- fixed registration to properly log in and set 6 month session token like all logins
- fixed comment count display for both dashboard and profile

## [1.2.3] - 2026-01-06

### Added
- Added `extrachill_seo_breadcrumb_items` handler for community pages to align schema breadcrumbs with the theme breadcrumb UI, including bbPress forum/topic/reply/user contexts.

## [1.2.2] - 2026-01-02

### Added
- New `tinymce-page.css` file for TinyMCE toolbar and UI styling, ensuring dark mode consistency when Blocks Everywhere is inactive.

### Changed
- Improved asset loading logic in `inc/core/assets.php` to conditionally enqueue `tinymce-page.css` only when Blocks Everywhere is inactive.
- Refactored `inc/assets/css/bbpress.css` by moving TinyMCE-specific toolbar and UI styles to the new `tinymce-page.css` for better modularity.
- Updated documentation (README.md, CLAUDE.md, docs/core-features.md) to reflect the latest file structure, JavaScript architecture, and integration patterns.
- Synchronized documentation regarding cross-site data aggregation and homepage content injection hooks.

### Fixed
- Corrected various documentation inaccuracies regarding script loading counts and integration methods.

## [1.2.1] - 2025-12-22

### Changed
- Updated CLAUDE.md documentation to clarify build system creates only ZIP file, not directory
- Changed the artist access tab from a generic button to the theme’s medium primary button for consistency

## [1.2.0] - 2025-12-20

### Added
- Inline reply form system for bbPress topics with smart context-aware form repositioning
- Reply depth tracking with CSS custom properties for visual indentation of threaded replies
- New reply shim template (`bbpress/loop-single-reply.php`) for seamless threaded reply support
- New dedicated TinyMCE functionality file (`inc/assets/js/bbpress-tinymce.js`) consolidating mentions and autosave
- User @mention display in reply form legend when replying to specific users
- Cancel button for inline reply form to restore bottom form position
- Responsive mobile styles for nested replies and inline reply forms

### Changed
- Major refactoring of `inc/assets/js/bbpress-ui.js`: removed TinyMCE autosave logic, added inline reply system with form repositioning
- Enhanced `bbpress/form-reply.php` with dynamic reply legend showing `@username` context and reply action wrapper
- Improved `bbpress/loop-single-reply-card.php` with depth tracking via `data-depth` attribute and CSS custom properties
- Updated CSS styling in `inc/assets/css/replies-loop.css` with nested reply compression and mobile responsiveness
- Consolidated reply author display in `bbpress/topic-sidebar.php` (removed explicit avatar size)
- Enhanced `inc/assets/css/home.css` to include `.bbp-forum-activity-location` selector
- TinyMCE mentions functionality now in separate `bbpress-tinymce.js` file for better organization

### Removed
- TinyMCE autosave handler from `bbpress-ui.js` (moved to `bbpress-tinymce.js`)
- `inc/assets/js/extrachill-mentions.js` (consolidated into `bbpress-tinymce.js`)
- `.bbp-submit-button` margin style (inline form actions handle spacing)

### Fixed
- Better visual hierarchy for nested replies using CSS custom property-based depth tracking
- Improved responsive design for reply cards on mobile devices
- Cleaner reply form context with @mention legend for targeted replies

## [1.1.4] - 2025-12-20

### Changed
- Improved subforum ordering to display most recently active subforums first using `_bbp_last_active_time` meta
- Enhanced forum activity display to show which subforum contains recent activity when nested

### Fixed
- Removed duplicate "Settings" page heading in user settings page

## [1.1.3] - 2025-12-18

### Changed
- Improved artist access request approval system to use REST API endpoint instead of admin-ajax.php for better security and modern API patterns
- Enhanced artist access request authentication with token-based system replacing nonce-based approach

## [1.1.2] - 2025-12-17

### Added
- New filter bar integration (`inc/core/filter-bar.php`) that provides sorting (Recent, Upvotes, Popular) and search functionality for bbPress topics using the theme's universal filter bar system
- Integration with theme's `extrachill_filter_bar_items` filter for consistent UI across the platform

### Changed
- Major refactoring of bbPress topics loop: removed hardcoded sorting/search UI from `bbpress/loop-topics.php` and replaced with theme filter bar integration
- Removed sorting/search CSS (~140 lines) from `inc/assets/css/topics-loop.css` as functionality moved to theme's filter bar
- Removed sort select JavaScript handler from `inc/assets/js/bbpress-ui.js` (handled by theme filter bar)
- Updated artist management URLs from `/manage-artist-profiles/` to `/manage-artist/` in `bbpress/form-user-edit.php` and `bbpress/user-profile.php`
- Updated button text from "Manage Artist Profiles" to "Manage Artist" for consistency
- Updated CLAUDE.md to reflect Blocks Everywhere as production-ready integration (removed experimental branch documentation)
- Enhanced `docs/content-editor.md` with comprehensive dual editor system documentation (Blocks Everywhere + TinyMCE fallback)

### Fixed
- Improved consistency between artist platform URLs and button text across user profile interfaces

## [1.1.1] - 2025-12-15

### Added
- New leaderboard Gutenberg block for enhanced WordPress editor integration
- Block-based leaderboard page content with configurable per-page settings

### Changed
- Complete JavaScript modernization to ES6+ standards across all frontend components
- Enhanced TinyMCE autosave functionality with improved draft handling and error management
- Standardized WordPress coding standards throughout codebase (spacing, formatting)
- Improved avatar upload UI with better error handling and user feedback
- Updated build system to include Gutenberg block compilation

### Fixed
- Better error handling in JavaScript components with async/await patterns
- Improved CSS styling for TinyMCE editor and user profile components

## [1.1.0] - 2025-12-14

### Added
- bbPress draft functionality with server-backed autosave for topics and replies
- UTF-8 display name hotfix for WordPress 6.9+ compatibility
- Enhanced TinyMCE autosave with improved draft handling and reduced save delay

### Changed
- Improved user profile author URL generation using centralized functions
- Updated plugin file loading counts (39 total files)
- Enhanced JavaScript initialization for better draft management

## [1.0.17] - 2025-12-11

### Added
- Plugin activation handler that auto-creates the core community pages and starter forums
- New Topic modal on the homepage (CSS + JS + template component) for creating bbPress topics without leaving the forum archive
- Blocks Everywhere compatibility layer to enable Gutenberg for bbPress when the Blocks Everywhere plugin is active

### Changed
- Homepage now enqueues modal assets on the front page and treats the editor as active for modal usage
- Avatar upload UI now displays the current avatar using `get_avatar()`
- User profile templates now link to the artist platform "create artist" flow when eligible
- Image inline-style stripping now removes DOMDocument XML preamble output

## [1.0.16] - 2025-12-10

### Changed
- Improved forum freshness display with direct timestamp resolution and proper author link handling
- Refactored forum freshness calculation to use recursive timestamp checking across subforum hierarchies
- Enhanced cache invalidation to update parent forum last active times when subforum activity occurs
- Separated artist access request processing from general settings form handling
- Removed unused CSS for community latest post lists and jump-to-latest button

### Fixed
- Better forum hierarchy freshness detection and display
- Improved settings form processing flow and validation

## [1.0.15] - 2025-12-10

### Changed
- Improved bbPress form layouts by removing line breaks from form labels for better responsive design
- Enhanced CSS styling for form controls and focus states across bbPress forms
- Simplified content filtering by removing Apple/Word markup cleanup functionality
- Added topic edit breadcrumb support for improved navigation
- Hidden topic and reply counts from subforum listings for cleaner UI

### Fixed
- Better responsive design for bbPress form elements

## [1.0.14] - 2025-12-09

### Changed
- Standardized CSS font sizes using CSS custom properties across all stylesheets for better consistency
- Improved CSS indentation and formatting consistency

### Fixed
- Removed unused variables in artist management URL construction in user profile template

## [1.0.13] - 2025-12-09

### Changed
- Improved forum display layout: converted from ul/li structure to CSS Grid for better responsive design
- Standardized CSS font sizes using CSS custom properties (var(--font-size-base)) across all stylesheets
- Enhanced JavaScript initialization with improved DOM ready state handling for reply functionality
- Consolidated CSS indentation and color variable usage for consistency
- Removed jQuery dependency from mentions script and improved TinyMCE plugin loading

### Fixed
- Better responsive design for forum cards on mobile and tablet devices
- Improved CSS Grid layout for homepage forum display

## [1.0.12] - 2025-12-08

### Added
- New bbpress-ui.js file consolidating bbPress UI handlers (jump-to-latest, sort auto-submit, TinyMCE autosave)
- Enhanced multisite configuration with improved error handling for blog ID resolution
- Consolidated TinyMCE editor setup with better dependency management

### Changed
- Major JavaScript architecture refactoring: separated reply handlers, removed jQuery dependencies
- Removed inline JavaScript from bbpress.php template, moved to dedicated bbpress-ui.js
- Updated plugin file counts: 36 total files loaded (core: 8, content: 6, social: 11, user-profiles: 7, home: 4)
- Improved content filtering with Apple/Word markup cleanup
- Enhanced multisite blog switching with null safety checks

### Removed
- Deprecated user-mention-api.php file (moved to extrachill-api plugin)
- Admin-ajax upvote handler (consolidated to REST API)
- Duplicate TinyMCE setup functions and jQuery dependency checks

## [1.0.11] - 2025-12-08

### Changed
- Replaced hardcoded blog IDs with dynamic lookups using `ec_get_blog_id()` function across all multisite integration points
- Added null safety checks and error handling for blog ID resolution in user profile editing, template routing, breadcrumb navigation, mention notifications, and notification cleanup
- Improved multisite configuration flexibility for artist platform, main site, and community site integrations
- Enhanced error handling in cross-site data aggregation and blog switching operations

### Added
- Comprehensive documentation for core plugin features and forum badges system
- Enhanced CSS styling for reply cards and content truncation in recent activity feeds

## [1.0.10] - 2025-12-08

### Changed
- Replaced hardcoded blog IDs with dynamic lookups using `ec_get_blog_id()` function across all multisite integration points
- Added null safety checks and error handling for blog ID resolution
- Improved multisite configuration flexibility for artist platform, main site, and community site integrations

## [1.0.9] - 2025-12-07

### Added
- REST nonce setup in TinyMCE editor for improved security (`window.extrachillCommunityEditor` object)

### Changed
- Consolidated editor script loading in assets.php (removed duplicate enqueues and separate nonce function)
- Added `network-dropdown-target` CSS class to homepage breadcrumb for enhanced navigation

### Fixed
- Optimized TinyMCE editor dependency loading and nonce handling

## [1.0.8] - 2025-12-06

### Added
- New cache invalidation system (cache-invalidation.php) that automatically clears caches on bbPress events
- Comprehensive transient management for leaderboard, user points, forum stats, and recent feeds
- Edge cache purging support for Breeze/Varnish caching engines
- New `extrachill_get_leaderboard_users()` function with 5-minute transient caching for performance
- New `extrachill_get_leaderboard_total_users()` function with built-in caching
- Content cleanup permission check system to allow moderators/keymasters to bypass automatic content cleanup
- Enhanced TinyMCE editor dependency management with explicit script dependencies

### Changed
- Refactored asset loading in assets.php with improved editor dependency handling
- Extracted TinyMCE editor initialization to use inline scripts instead of wp_localize_script
- Simplified mentions.js reply click handler with cleaner data attribute usage
- Moved leaderboard caching logic from template to point-calculation.php for better code organization
- Improved permission handling for content cleanup with `ec_can_bypass_content_cleanup()` function

### Fixed
- TinyMCE editor now properly enqueues all required WordPress dependencies (editor, utils, underscore, wp-i18n, etc.)
- Editor availability detection now properly checks for function existence before calling bbPress conditionals
- Leaderboard pagination now benefits from proper caching and performance optimization

## [1.0.7] - 2025-12-05

### Changed
- Refactored TinyMCE image upload JavaScript to remove IIFE wrapper for cleaner initialization
- Added proper script dependencies to extrachill-mentions and custom-tinymce-plugin scripts
- Improved button styling in user settings with the theme’s large primary button style

### Fixed
- Ensured proper script loading order with correct dependency declarations
- Simplified TinyMCE image upload plugin initialization (removed internal retry logic)

## [1.0.6] - 2025-12-05

### Added
- New avatar upload UI component for bbPress profile editing (avatar-upload.php)
- Avatar upload JavaScript using unified REST API endpoint

### Changed
- Refactored TinyMCE image upload to use unified REST endpoint (/wp-json/extrachill/v1/media)
- Removed admin-ajax handlers for image uploads (moved to REST API)
- Updated plugin file count documentation (34 files total: core 7, content 6, social 11, user-profiles 7, home 4)

### Fixed
- Better REST API integration for media uploads across all contexts (content embeds, user avatars)

## [1.0.5] - 2025-12-05

### Added
- New artist platform access tab in user settings with request system
- Admin email notifications for artist access requests
- Artist access request form with artist/professional type selection

### Changed
- Improved error handling in TinyMCE image upload JavaScript
- Enhanced error handling and response validation in upvote system
- Refactored settings form handler to use notice system instead of transients

### Fixed
- Better error handling for failed AJAX requests in image upload and upvoting

## [1.0.4] - 2025-12-04

### Added
- Enhanced search button with icon and improved accessibility in topics loop
- Better artist management UI with dynamic labeling based on profile count

### Changed
- Simplified artist platform button logic to show consistent CTA for all users
- Improved form styling and search button design in topics loop
- Refactored artist profile management to use centralized function for latest artist retrieval

### Removed
- Unused share button CSS loading from theme integration

## [1.0.3] - 2025-12-04

### Added
- Navigation integration with secondary header links for Recent, Local Scenes, and Music Discussion
- New inc/core/nav.php file for community navigation features

### Changed
- Major refactoring of recent feed system to use single-blog queries instead of multisite cross-blog queries
- Improved search button styling in topics loop with theme-consistent button classes
- Updated homepage rendering to use action hooks for better extensibility
- Updated documentation references from CLAUDE.md to CLAUDE.md

### Removed
- CLAUDE.md documentation file (superseded by CLAUDE.md)
- Redundant CSS styling for search buttons and sticky topic icons

## [1.0.2] - 2025-12-01

### Added
- New reply card footer with improved action button layout
- Better separation of admin and user actions in reply cards

### Changed
- Major refactoring of reply card UI with action buttons moved to footer
- Removed jQuery dependency from shared-tabs script for better performance
- Updated CSS styling to support new reply card layout

### Fixed
- Improved reply link handling in mentions system
- Removed duplicate edit/reply links from admin area

## [1.0.1] - 2025-11-30

### Added
- Comprehensive feature documentation (content-editor.md, core-features.md, home.md, user-profiles.md)
- Enhanced bbPress template system with improved user forms and reply cards
- New content expansion functionality (renamed from home-collapse.js)

### Changed
- Complete migration from jQuery to vanilla JavaScript across all frontend components
- Major CSS optimization and styling improvements across 11 stylesheet files
- Enhanced notification system with improved UI and cleanup mechanisms
- Refactored user profile management with better social link handling
- Improved breadcrumb navigation and forum display logic

### Removed
- Deprecated avatar system components (moved to extrachill-users plugin)
- Online users count functionality
- Unused utility functions and legacy code
- QR code dependency from composer.json

### Fixed
- Various bbPress template rendering issues
- JavaScript compatibility and performance optimizations
- User profile editing and verification flows
- Content filtering and recent feed display

# Changelog

## [0.15.0] - 2026-12-30

### Added
- enable instant Artist Platform access from settings

## [0.14.4] - 2026-12-29

### Changed
- remove legacy forum upvotes

## [0.14.3] - 2026-12-26

### Changed
- delete the dead AI Adventure method and stale Studio checks

## [0.14.2] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.14.1] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.14.0] - 2026-11-28

### Added
- performer kind on artist profiles (music | comedy) drives schema type

## [0.13.2] - 2026-11-17

### Fixed
- retire /users/me/subscriptions routes that wrap retired abilities

## [0.13.1] - 2026-11-16

### Fixed
- merch sellers pay card processing

## [0.13.0] - 2026-11-16

### Added
- per-ticket service fee that keeps venues at full ticket price

## [0.12.0] - 2026-11-15

### Added
- seller fee rates, dispute holds, refund reconciliation, partial refunds, return policy

## [0.11.2] - 2026-11-15

### Fixed
- require Terms at ticket checkout; show tickets in My Account

## [0.11.1] - 2026-11-15

### Fixed
- label parcel sizes and keep spent shipping on refunds

## [0.11.0] - 2026-11-14

### Added
- record buyer ToS consent and Seller Agreement acceptance

## [0.10.6] - 2026-11-14

### Changed
- one canonical seller record per order

## [0.10.5] - 2026-11-14

### Changed
- one seller permission primitive for every shop surface

## [0.10.4] - 2026-11-12

### Fixed
- stop exposing email addresses in users-search results

## [0.10.3] - 2026-11-11

### Changed
- artists use the network team invitation flow

## [0.10.2] - 2026-11-01

### Fixed
- untrack npm pack tarball committed by a release

## [0.10.1] - 2026-11-01

### Changed
- point package metadata at the monorepo

## [0.10.0] - 2026-10-31

### Changed
- remove retired taxonomy sync client

## [0.9.0] - 2026-08-05

### Added
- support exact artist analytics dates

### Fixed
- add artist email consent type

## [0.8.0] - 2026-07-18

### Added
- add SocialPlatformConfig.preview type for #140

### Changed
- remove obsolete analytics view client

## [0.7.0] - 2026-05-10

### Added
- broaden SocialImageInput with alt and title metadata

## [0.6.0] - 2026-04-27

### Added
- add social job wait helper
- normalize async publish contract and add job status types

## [0.5.0] - 2026-04-26

### Added
- add NetworkMediaResource for /extrachill/v1/network-media list and upload

## [0.3.1] - 2026-04-03

### Changed
- update socials API paths to datamachine/v1/socials namespace

## [0.3.0] - 2026-03-25

### Added
- add auth fields to SocialPlatformConfig type

### Changed
- Add Homeboy component config
- Add typed methods for user settings, profile, subscriptions, and artist access
- drop activity resource, types, and exports
- add socials resource to universal API client

### Fixed
- Fix LeaderboardResponse types to match actual REST endpoint

## [0.2.2] - 2026-03-02

- fix: updateSocials pass-through body, generateQrCode size param

## [0.2.1] - 2026-03-02

- Align AdminResource, SeoResource, and AnalyticsResource methods with actual REST API signatures

## [0.2.0] - 2026-03-02

- Add AuthFetchTransport with full token lifecycle (proactive refresh, 401 retry, refresh lock, auth failure callback)

## [0.1.2] - 2026-03-02

### Changed
- Align events types with live wrapper endpoints (locations filter, search/past params, venue geo proximity)

## [0.1.1] - 2026-03-02

### Added
- Initial release: universal typed API client with FetchTransport and WpApiFetchTransport
- 12 typed resource modules: auth, artists, blog, community, events, analytics, media, shop, users, admin, activity, seo
- Separate WordPress entry point to keep main bundle dependency-free

### Changed
- Moved all events endpoints to extrachill/v1 namespace — no more direct datamachine/v1 calls
- Events data (calendar, venues, geocode) now accessed through Extra Chill wrapper endpoints

## [0.1.0] - 2026-03-02
- Initial release

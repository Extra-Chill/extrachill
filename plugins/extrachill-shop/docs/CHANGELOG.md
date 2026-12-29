# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.42.0] - 2026-12-29

### Added
- open the network menu from the site title on every site

## [0.41.8] - 2026-12-27

### Changed
- read managed venues, sellers and community totals in-process

## [0.41.7] - 2026-12-26

### Changed
- delete the old commerce fee settings fallback

## [0.41.6] - 2026-12-26

### Changed
- call always-loaded sibling functions directly

## [0.41.5] - 2026-12-25

### Changed
- Internal improvements

## [0.41.4] - 2026-12-22

### Changed
- load Tickets tab payouts and totals in one request

### Fixed
- answer payout status from the synced seller record

## [0.41.3] - 2026-12-22

### Changed
- Rebuilt with homeboy 0.562.1; no source changes

## [0.41.2] - 2026-12-21

### Changed
- move Phase 4 cross-site work behind owner boundaries

## [0.41.1] - 2026-12-21

### Changed
- route remaining cross-site reads through site contracts

## [0.41.0] - 2026-12-20

### Added
- artist site contract

## [0.40.1] - 2026-12-19

### Fixed
- resolve artist seller order recipients without artist-platform code

## [0.40.0] - 2026-12-19

### Added
- link docs from shop manager payments

## [0.39.6] - 2026-12-18

### Changed
- Let artist sellers see their buyers, sales and door list

## [0.39.5] - 2026-12-18

### Fixed
- only members with finance access see payouts and sell as the artist

## [0.39.4] - 2026-12-18

### Fixed
- keep zero-decimal currencies in whole units end to end

## [0.39.3] - 2026-12-17

### Fixed
- tell a fan when their checkout timed out

## [0.39.2] - 2026-12-17

### Fixed
- release the hold when a fan leaves Stripe via Back

## [0.39.1] - 2026-12-17

### Fixed
- show buyers paid, fees, refunds and net on the Tickets tab

## [0.39.0] - 2026-12-17

### Added
- show ticket subtotal, service fee and total before Stripe

## [0.38.1] - 2026-12-17

### Fixed
- run monorepo CI and the network rig on PHP 8.5

## [0.38.0] - 2026-12-17

### Added
- let buyers recover paid tickets by email

### Fixed
- show the payout setup path when tickets can't go on sale

## [0.37.5] - 2026-12-17

### Fixed
- raise the monorepo PHP floor to 8.4

## [0.37.4] - 2026-12-17

### Fixed
- match signed Shop requests to WordPress ability methods

## [0.37.3] - 2026-12-17

### Fixed
- restore WooCommerce My Account pages
- refund late payments for cancelled or unpublished shows

## [0.37.2] - 2026-12-17

### Fixed
- reject overlong buyer names and refund failed issuance

## [0.37.1] - 2026-12-17

### Fixed
- prevent ticket issuance after early refunds or disputes

## [0.37.0] - 2026-12-04

### Added
- team-gated limited presale products
- hide Sale Price behind a Reduce price toggle

## [0.36.0] - 2026-12-03

### Added
- require human confirmation for Seller Agreement acceptance

## [0.35.0] - 2026-12-02

### Added
- brand in-person checkout and add seller merch-table QR

## [0.34.0] - 2026-12-02

### Added
- in-person sales with pay-me link and QR, Stripe onboarding prefill

## [0.33.1] - 2026-12-01

### Fixed
- register the products source where link pages run

## [0.33.0] - 2026-12-01

### Added
- products link page feed source and price card (Shop tab)

## [0.32.0] - 2026-12-01

### Added
- Buy now merch checkout via Stripe hosted checkout

## [0.31.0] - 2026-11-30

### Added
- add extrachill/ui Interactivity store and server-rendered tabs

### Fixed
- migrate Users, Shop, and shared buttons to semantic classes
- align phase 2 plugin media queries with breakpoint tokens
- generate readable colors for taxonomy badges
- resolve @extrachill workspace packages via file: specs

## [0.30.0] - 2026-11-22

### Added
- per-show ticket sales report, door list CSV, walk-up QR

## [0.29.0] - 2026-11-22

### Added
- ticket types and discount/access codes

## [0.28.1] - 2026-11-21

### Fixed
- show held-aware tickets remaining on the event page

## [0.28.0] - 2026-11-21

### Added
- reconcile paid ticket orders when the fulfilment webhook is missed and retry undelivered pass emails

## [0.27.1] - 2026-11-21

### Fixed
- hold ticket inventory during checkout and use unique idempotency keys per refund attempt
- make duplicate and late fulfilment safe

## [0.27.0] - 2026-11-21

### Added
- venue show-updates opt-in at ticket checkout + consent-filtered Eventbrite list import

## [0.26.0] - 2026-11-19

### Added
- commerce fees resolve global → seller → event overrides

## [0.25.0] - 2026-11-17

### Added
- team-owned editable QR codes, 10 free per team, unlimited for supporters

## [0.24.4] - 2026-11-17

### Changed
- record ticket sales as WooCommerce orders

## [0.24.3] - 2026-11-16

### Fixed
- close ability input schemas

## [0.24.2] - 2026-11-16

### Fixed
- merch sellers pay card processing

## [0.24.1] - 2026-11-16

### Fixed
- ticket application fee follows the processing fee payer

## [0.24.0] - 2026-11-16

### Added
- per-ticket service fee that keeps venues at full ticket price

## [0.23.1] - 2026-11-16

### Fixed
- reissue ticket passes after a won dispute

## [0.23.0] - 2026-11-15

### Added
- supporter copy for the lifetime membership product

## [0.22.1] - 2026-11-15

### Fixed
- release won disputes and settle lost ones

## [0.22.0] - 2026-11-15

### Added
- seller fee rates, dispute holds, refund reconciliation, partial refunds, return policy

## [0.21.4] - 2026-11-15

### Fixed
- require Terms at ticket checkout; show tickets in My Account

## [0.21.3] - 2026-11-15

### Fixed
- label parcel sizes and keep spent shipping on refunds

## [0.21.2] - 2026-11-15

### Fixed
- show buyers tracking and seller details

## [0.21.1] - 2026-11-15

### Fixed
- enforce product approval for seller listings

## [0.21.0] - 2026-11-14

### Added
- open the shop — raise shop feature ceiling to public and remove under-construction banner

## [0.20.0] - 2026-11-14

### Added
- add wp extrachill shop operator commands
- record buyer ToS consent and Seller Agreement acceptance

## [0.19.6] - 2026-11-14

### Changed
- one canonical seller record per order

## [0.19.5] - 2026-11-14

### Changed
- one commerce fee primitive; shipping pays for Extra Chill labels

## [0.19.4] - 2026-11-14

### Fixed
- checkout robustness — stored seller status, one open Session per order, expired/failed/dispute events

## [0.19.3] - 2026-11-14

### Changed
- read commerce credentials through ec_commerce_credential()

### Fixed
- direct-charge refunds; remove transfer-era refund code
- auto-provision service assertion keys + retry Priority Boost grants
- provision the US shipping zone
- register a blocks payment method for the Stripe Checkout gateway

## [0.19.2] - 2026-11-14

### Changed
- one seller permission primitive for every shop surface

## [0.19.1] - 2026-11-09

### Fixed
- venue and promoter merch order emails go through Events

## [0.19.0] - 2026-11-09

### Added
- handle disputes, refund everyone for a cancelled show, keep passes on partial refunds

## [0.18.0] - 2026-11-08

### Added
- seller storefronts at /<type>/<slug>/ instead of ?seller=

## [0.17.0] - 2026-11-08

### Added
- clean navigation between the shop manager, storefronts and seller homes

## [0.16.1] - 2026-11-08

### Fixed
- ship compiled build/ blocks in release artifact

## [0.16.0] - 2026-11-08

### Added
- point every shop entry at the seller manager, retire artist block

## [0.15.0] - 2026-11-08

### Added
- seller shop manager at shop.extrachill.com/manage

## [0.14.0] - 2026-11-07

### Added
- merch checkout as a direct charge on the seller's Stripe account, one seller per cart
- order notifications for every seller type
- seller-owned shipping addresses with migration from artist meta
- seller-scoped product and order listing with an order seller index

## [0.13.0] - 2026-11-06

### Added
- record Extra Chill checkout sales as settlement evidence

## [0.12.0] - 2026-11-06

### Added
- ticket checkout on the seller's Stripe account, fulfilment and refunds

## [0.11.1] - 2026-11-02

### Fixed
- store commission as a decimal and make seller refunds work

## [0.11.0] - 2026-11-01

### Added
- venue and promoter sellers for Stripe, products, and checkout

## [0.10.0] - 2026-11-01

### Added
- Stripe account records keyed by typed seller (#562 part 2)

## [0.9.4] - 2026-11-01

### Changed
- drop function_exists guards on ec_get_blog_id / ec_get_site_url

## [0.9.3] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.9.2] - 2026-09-22

### Changed
- declare the PHP version this plugin actually needs
- adopt the shared Homeboy release train
- isolate commerce state behind owner contracts

### Fixed
- exclude editor config from the release package scope
- correct the stale Requires PHP header
- correct composer.json PHP floor to match union-type syntax in use
- authorize paid priority boost fulfillment
- preserve blog context for priority boosts

## [0.9.1] - 2026-07-05

### Changed
- consume commerce credentials via the network-layer filter contract

## [0.9.0] - 2026-07-04

### Added
- open artist self-serve wp-admin gates

### Changed
- store Stripe + Shippo credentials via DM encrypted auth provider

### Fixed
- make responsive card grids overflow-safe (min(100%, floor))

## [0.8.1] - 2026-06-15

### Fixed
- guard ability category registration against double-fire _doing_it_wrong notice

## [0.8.0] - 2026-06-13

### Added
- own product write business logic in shop abilities (refs #67)

### Changed
- drop jQuery dependency from raffle admin script (#16)
- derive events host from ec_get_site_url instead of hardcoded domain (refs #36)
- parameterize product provisioning (closes #12)

## [0.7.0] - 2026-05-18

### Added
- register remaining shop abilities
- register shop-domain abilities (#4)
- add homeboy.json with wordpress extension
- add under-construction notice and 'Artist Profile' badge label

### Changed
- route shipping-label email through ec_send_email + branded template
- migrate artist order emails to datamachine/send-email (closes #7)

### Fixed
- include vendor/ in production builds
- correct function name mismatch in manage shop button
- revert 'Artist Profile' on shop badges, add cross-site links to shop archives
- use WooCommerce placeholder image instead of CSS-generated gradient

## [0.6.1] - 2026-03-01

### Fixed
- Update event post type references from `datamachine_events` to `data_machine_events` in priority-boost to match upstream rename

## [0.6.0] - 2026-01-26

### Changed
- Add Event Priority Boost product
- Version bump to 0.5.3 - Shipping and schema breadcrumbs
- Remove vendor directory from git tracking
- Test message 2
- Version bump to 0.5.2 - Shipping free items + schema breadcrumbs
- Version bump to 0.5.1 - Rename Ad-Free License to Lifetime Membership
- Version bump to 0.5.0 - Shipping + Stripe transfer payouts
- Version bump to 0.4.1 - Enhanced shop integration and refactoring
- Version bump to 0.4.0 - Artist Order Notifications & Shop Enhancements
- Version bump to 0.3.0 - Artist Dashboard Removal & Stripe Payout Integration
- Version bump to 0.2.0 - Artist Marketplace & Stripe Connect
- Initial release 0.1.0
- getting this bitch up and running
- basic integration of woocommerce system
- Update shop integration and clean build files
- Update shop plugin templates and functionality
- Documentation alignment: Fix PSR-4 autoloading claims
- moved ad free license logic into this plugin out of theme.
- Initial commit: WordPress plugin conversion from theme

## [0.5.2] - 2026-01-06

### Added
- **Schema Breadcrumb Overrides for Shop**: Added `extrachill_shop_schema_breadcrumb_items()` filter handler to align SEO/schema breadcrumbs with the shop’s visual breadcrumb structure on `shop.extrachill.com` (homepage, product categories with ancestors, single products, cart/checkout/account).
- **Free-Shipping Cart Logic**: Added `extrachill_shop_cart_ships_free()` and updated the custom WooCommerce shipping method to return a `Free Shipping` rate when all cart items have `_ships_free` meta set.

### Changed
- **Single Product Layout**: Displays taxonomy badges in the product summary when `extrachill_display_taxonomy_badges()` is available.
- **Product Admin UX**: Artist meta box now shows a tip for using `EC_PLATFORM_ARTIST_ID` when the constant is defined.
- **WooCommerce CSS**: Adds spacing for `.product-summary .taxonomy-badges`.

## [0.5.1] - 2026-01-03

### Changed
- **Renamed Ad-Free License System to Lifetime Extra Chill Membership**: Updated all internal terminology, file names, and logic to reflect the new membership branding (ad-free remains the core benefit).
- **Documentation Refinement**: Comprehensive updates to README and CLAUDE.md detailing the Stripe Connect payout pattern and Shippo shipping label integration.

## [0.5.0] - 2026-01-02

### Added
- Shipping system integration (settings, Shippo client, and checkout shipping flow)
- Cross-site helper `extrachill_shop_get_product_count_for_user()` for aggregating product counts across a user’s artists

### Changed
- Stripe Connect payout flow refactored to use Stripe “Separate Charges and Transfers” (creates Transfers post-payment instead of separate PaymentIntents)
- Stripe key + webhook secret sourcing updated to use Network Admin (site options) and filters for overrides
- Artist storefront “Manage Shop” button restricted to admins (development-only gate)
- Lifetime membership product auto-provisioning now links the product to the platform artist for shop manager visibility
- Artist product meta save: ignore empty artist profile selections to avoid accidental overwrites

## [0.4.1] - 2025-12-18

### Added
- Custom WooCommerce archive template with filter bar integration for product taxonomy pages
- Enhanced archive header with actions slot for manage buttons on artist storefronts
- Filter bar display on product category and taxonomy archive pages

### Changed
- Refactored artist profile lookup to use centralized `ec_get_artist_profile_by_slug()` function
- Improved artist storefront manage button integration with theme hooks
- Removed default WooCommerce result count and ordering on archives (replaced with filter bar)
- Simplified artist manage URL construction

### Technical Details
- Added custom `woocommerce/archive-product.php` template
- Added custom `woocommerce/loop/header.php` for archive headers
- Enhanced template loader to handle product taxonomy archives

## [0.4.0] - 2025-12-17

### Added
- **Artist Order Notifications**: Automated email system notifying artists when their products are ordered, with detailed HTML emails including order items, payouts, and shipping information
- **Shop Filter Bar**: Universal filter integration with artist taxonomy dropdown, sort options (price, popularity, date), and search functionality with preserved pagination parameters
- **Artist Taxonomy Badges**: Visual artist attribution on product cards with clickable links to artist archives

### Changed
- **Homepage Template**: Enhanced with filter bar integration and advanced WP_Query support for artist filtering and multiple sort options
- **WooCommerce Styling**: Complete CSS modernization using theme CSS variables, responsive design improvements, and placeholder image styling

## [0.3.0] - 2025-12-16

### Removed
- **Artist Dashboard System**: Complete removal of artist self-management functionality (endpoints, product forms, order management, settings, CSS)
- **Artist Dashboard CSS**: Removed comprehensive dashboard styling (377 lines)

### Added
- **Stripe Connect Payment Integration**: Automatic destination charges for artist payouts with commission handling
- **Product Gallery JavaScript**: Interactive image gallery with thumbnail navigation on single product pages
- **Artist Storefront Manage Button**: "Manage Shop" CTA for artists on their storefront archives
- **Lifetime Extra Chill Membership Auto-Provisioning**: Automatic maintenance of membership product using SKU `ec-lifetime-membership` (ad-free)
- **WooCommerce Template Overrides**: Custom cart and add-to-cart templates with enhanced styling
- **Button Classes Filter**: Consistent button styling across WooCommerce elements
- **E-commerce Integration Documentation**: Comprehensive docs for payment and license systems

### Changed
- **CLAUDE.md**: Simplified documentation structure and updated feature overview
- **README.md**: Updated setup instructions for auto-provisioned license product
- **WooCommerce CSS**: Complete overhaul using theme CSS variables, responsive design, and dark mode support
- **Raffle CSS**: Updated font sizes to use theme CSS variables for consistency
- **Stripe Integration**: Enhanced webhook handling and account management functions
- **Core Assets**: Added conditional loading for product gallery JavaScript

### Technical Details
- Removed 6 artist dashboard files (endpoints, orders, product-form, products-list, settings, CSS)
- Added 9 new files for enhanced e-commerce functionality
- Updated WooCommerce styling from 49 to 176+ lines with theme integration
- Enhanced Stripe Connect for production-ready artist payouts
- Improved responsive design across all WooCommerce components

## [0.2.0] - 2025-12-08

### Added
- **Artist Marketplace System**: Complete artist marketplace with taxonomy integration, cross-site artist profile lookups, and artist store URLs
- **Stripe Connect Integration**: Full Stripe Express account management, onboarding flows, webhook handling, and payment processing (**⚠️ NOT YET TESTED**)
- **Artist Dashboard**: My Account endpoints for artists to manage products, orders, and Stripe settings
- **Commission System**: Platform commission rate configuration with per-product overrides and WooCommerce settings integration
- **Navigation**: Product category navigation functionality
- **Dependencies**: Added Stripe PHP SDK (^13.0)

### Changed
- **Homepage Template**: Updated to use action hook instead of filter for better theme integration
- **Breadcrumbs**: Labels updated from "Merch Store" to "Shop" with dynamic blog ID lookups
- **Asset Loading**: Added conditional CSS loading for artist dashboard

### Technical Details
- Added 8 new include files for marketplace functionality
- Cross-site artist integration with multisite support
- WooCommerce settings integration for commission rate management
- Artist dashboard CSS asset loading on account pages
- Dynamic blog ID lookups using ec_get_blog_id() function

## [0.1.0] - 2025-12-01

### Added
- **Cross-Domain Lifetime Extra Chill Membership System**: Complete WooCommerce integration for membership purchases with username validation, cart/checkout flow, and auto-completion (ad-free)
- **Raffle Product System**: Tag-based activation with admin fields for max tickets, frontend progress counter with color-coded states, and conditional asset loading
- **Breadcrumb Integration**: Theme-integrated breadcrumbs with "Extra Chill › Merch Store" structure and context-aware trails
- **Cart Icon**: Header cart icon integration with FontAwesome SVG
- **WooCommerce Styling**: Comprehensive CSS styling (492 lines) with responsive design, dark mode support, and theme integration
- **Asset Management**: Conditional loading system for WooCommerce CSS, raffle assets, and cache busting
- **Hybrid Template System**: Homepage override with WooCommerce template filters for single products, cart, and checkout
- **Plugin Architecture**: Singleton pattern with modular includes, WordPress hooks, and security best practices

### Technical Details
- WordPress-native storage using user meta (no custom tables)
- Conditional asset loading (only loads when needed)
- Responsive design with mobile breakpoints (768px, 600px, 480px)
- Theme integration via filters and action hooks
- Security: Input sanitization, output escaping, prepared statements
- Multisite-compatible cross-domain functionality

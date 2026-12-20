# Extra Chill News Wire Documentation

## Architecture

Extra Chill News Wire provides a specialized platform for automated festival news. It is designed to run on a dedicated multisite instance (`wire.extrachill.com`, Blog ID 11) to isolate high-volume automated feeds from main editorial content.

### Core Components

1.  **Festival Wire CPT (`festival_wire`)**: The legacy content container for news items, kept live until the gated migration moves its posts.
2.  **News Wire CPT (`news_wire`)**: The general music-news container (`/news/`). Registered alongside `festival_wire`; see [News Wire migration](#news-wire-migration).
3.  **Taxonomy System**: Attaches the network-owned `artist`, `festival`, and `location` taxonomies to Wire stories (`news_wire` also takes `venue` and `genre`), plus the site-local hierarchical `wire_topic` taxonomy (`/news/topic/`) seeded with festivals, releases, tours, industry, and scene.
4.  **Wire Hub Homepage**: A dedicated template (`home-wire.php`) that serves as the entry point for the wire site.
5.  **Data Machine Pipelines**: Fetch, AI, and publish steps create Wire stories while retaining execution evidence outside this plugin.

### Multisite Integration

- **Blog ID**: 11 (wire.extrachill.com)
- **Shared Authentication**: Uses network-wide WordPress multisite authentication.
- **Dynamic URLs**: Uses `ec_get_site_url('community')` and other helpers for cross-site navigation.

## News Wire migration

During the transition every in-plugin post type check goes through `ec_news_wire_post_types()` (`festival_wire`, `news_wire`), and downstream plugins (network, SEO, search, API, analytics) list both types inline.

- **Meta**: `news_wire` registers `ec_wire_release_title`, `ec_wire_release_type`, `ec_wire_release_date`, `ec_wire_label`, `ec_wire_credit_name`, `ec_wire_credit_org`, and `ec_wire_event_ids` (all REST-visible). When a credit is set, the single template renders a "Via {name}, {org}" line.
- **Migration**: the `news-wire.post-type` Data Machine migration (`datamachine_migrations`) changes `festival_wire` posts to `news_wire` in batches, keeping each post's slug and terms and adding the `festivals` topic. It is **gated**: until the `ec_news_wire_migration_enabled` option is set, `isComplete()` returns true and `apply()` does nothing. To run it, set the option (`wp option update ec_news_wire_migration_enabled 1`); the marker changes, so the runner picks the migration up again.
- **Redirects**: on the wire site, `/festival-wire/<slug>/` returns a 301 to `/news/<slug>/` only once that slug belongs to a published `news_wire` post. `/festival-wire/` and its pages redirect to `/news/` only once no published `festival_wire` posts remain. The main site's `/festival-wire/*` redirects go straight to the final URL, so there are no chains.

## Publish notifications

When a Wire story first enters `publish`, News Wire sends one notification per user subscribed to any of its attached festival terms. Updates to published stories and republication after a successful send do not deliver again. Migrated stories with the old Festival Wire sent marker are also skipped.

Artist terms are not yet notification audiences: the Users entity subscription service requires a registered artist identity and a separate opt-in for these alerts. Artist Platform mailing-list subscribers are not used. See [#2748](https://github.com/Extra-Chill/extrachill/issues/2748).

## Abilities

The plugin exposes a public, read-only recent-activity projection for cross-site consumers. See [abilities.md](abilities.md).

## Templates

The plugin implements a robust template override system:

-   `archive-festival_wire.php`: Grid-based archive with native pagination.
-   `single-festival_wire.php`: Clean single post view with metadata.
-   `home-wire.php`: The homepage for the wire domain, showcasing latest updates.
-   `content-card.php`: Modular component used across archives and homepage.

## Provenance

Machine-published Wire stories use Data Machine's generic source URL, handler, flow, processed-item, and job-artifact primitives. News Wire owns story-level editorial and deduplication policy rather than duplicating that infrastructure.

See [provenance.md](provenance.md) for the required publication evidence, source-truth boundary, and identity rules.

## Frontend Integration

The plugin enqueues specific assets (`festival-wire.css`, `festival-wire.js`) only when a News Wire post type (`festival_wire` or `news_wire`) is active or when on the wire site homepage. It integrates with the theme's breadcrumb and pagination systems.

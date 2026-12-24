# Extra Chill News Wire Documentation

## Architecture

Extra Chill News Wire provides a platform for automated music news. It is designed to run on a dedicated multisite instance (`wire.extrachill.com`, Blog ID 11) to isolate high-volume automated feeds from main editorial content.

### Core Components

1.  **News Wire CPT (`news_wire`)**: The only Wire content type, with its archive at `/news/`.
2.  **Taxonomy System**: Attaches the network-owned `artist`, `festival`, `location`, `venue`, and `genre` taxonomies to Wire stories. The site-local `wire_topic` taxonomy (`/news/topic/`) organizes coverage into festivals, releases, tours, industry, and scene. Festival term archives still show the festival hub header when dates or a location are available.
3.  **Wire Hub Homepage**: A dedicated template (`home-wire.php`) that serves as the entry point for the wire site.
4.  **Data Machine Pipelines**: Fetch, AI, and publish steps create Wire stories while retaining execution evidence outside this plugin. All Wire flows publish to `news_wire`.

### Multisite Integration

- **Blog ID**: 11 (wire.extrachill.com)
- **Shared Authentication**: Uses network-wide WordPress multisite authentication.
- **Dynamic URLs**: Uses `ec_get_site_url('community')` and other helpers for cross-site navigation.

## Story metadata and URLs

- **Meta**: `news_wire` registers `ec_wire_release_title`, `ec_wire_release_type`, `ec_wire_release_date`, `ec_wire_label`, `ec_wire_credit_name`, `ec_wire_credit_org`, and `ec_wire_event_ids` (all REST-visible). When a credit is set, the single template renders a "Via {name}, {org}" line.
- **Redirects**: the old `/festival-wire/` archive, pagination, and published story URLs on the wire and main sites permanently redirect to their final `/news/` URLs. The production migration is finished and no longer registered. After deploying, flush rewrite rules on the wire site (`wp --url=https://wire.extrachill.com rewrite flush`) to remove stale rules for the retired post type; the redirects match request paths without those rules.
- **Sitemaps**: WordPress advertises `wp-sitemap-posts-news_wire-*.xml` in the Wire site's live sitemap index. SEO sitemap health samples the advertised first and last pages.

## Publish notifications

When a Wire story first enters `publish`, News Wire sends one notification per user subscribed to any of its attached festival terms. Updates to published stories and republication after a successful send do not deliver again. Migrated stories with the old Festival Wire sent marker are also skipped.

Artist terms are not yet notification audiences: the Users entity subscription service requires a registered artist identity and a separate opt-in for these alerts. Artist Platform mailing-list subscribers are not used. See [#2748](https://github.com/Extra-Chill/extrachill/issues/2748).

## Abilities

The plugin exposes a public, read-only recent-activity projection for cross-site consumers. See [abilities.md](abilities.md).

## Templates

The plugin implements a robust template override system:

-   `archive-news_wire.php`: Grid-based archive with native pagination.
-   `single-news_wire.php`: Clean single post view with metadata.
-   `home-wire.php`: The homepage for the wire domain, showcasing latest updates.
-   `content-card.php`: Modular component used across archives, homepage, and related stories. A story without a featured image has no media region. Cards show at most 3 badges, chosen by `ec_news_wire_card_badges()`: festival, lead artist, and location for festival stories; wire topic and lead artist otherwise; or the first available badge. The story page shows the full set.

## Provenance

Machine-published Wire stories use Data Machine's generic source URL, handler, flow, processed-item, and job-artifact primitives. News Wire owns story-level editorial and deduplication policy rather than duplicating that infrastructure.

See [provenance.md](provenance.md) for the required publication evidence, source-truth boundary, and identity rules.

## Frontend Integration

The plugin enqueues `news-wire.css` and `news-wire.js` for the News Wire archive and wire site homepage, and only the stylesheet on single stories. It integrates with the theme's breadcrumb and pagination systems.

The archive uses the theme's filter bar. `includes/core/filter-bar.php` registers Festival and Location as type-to-find dropdowns beside the theme's sort and search, and adds a reset link while a festival, location, or search is active. The `festival`, `location`, `sort`, and `s` parameters can be combined, and a search stays on the archive.

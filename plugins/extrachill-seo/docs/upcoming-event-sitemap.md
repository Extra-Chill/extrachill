# Upcoming event discovery (#1798)

## Summary / proposed PR body

Adds `wp-sitemap-upcoming-1.xml` (paginated at WordPress's configured
limit) before the core providers in the sitemap index. Only published events
matching Data Machine Events' `UpcomingFilter` enter this lane, including ongoing
events. Missing dates do not enter it. Newest-modified events lead, with descending
ID as the deterministic tie-break. Each URL includes its GMT modification time.
The existing recurring ranking SQL excludes occurrences beyond the rolling four.

Both upcoming pages and core event pages receive index `lastmod` via
`wp_sitemaps_index_entry`. Each timestamp is the newest `post_modified_gmt` in
that exact ordered page, not the subtype-wide maximum. WordPress builds the
query with the shared retention/recurring filters; a scoped `posts_pre_query`
callback substitutes one aggregate SELECT over that limited query. It avoids
loading posts or caching empty query results. Empty pages have no fabricated date.

### Provider name must be letters only (#2226)

The provider is registered as `upcoming`. Core's sitemap rewrite is
`^wp-sitemap-([a-z]+?)-([a-z\d_-]+?)-(\d+?)\.xml$`, so the provider segment
only matches `[a-z]+`. The original `upcoming-events` name produced URLs like
`wp-sitemap-upcoming-events-1.xml`, which core parsed as provider `upcoming`,
subtype `events`, and every child page returned 404. A unit test pins the name
to core's provider segment so a hyphenated name cannot regress.

### Cached index snapshot (#2219)

The exact page count needs the recurring-window `ROW_NUMBER()` over every
upcoming date, and so does each page's lastmod aggregate; at ~38k upcoming dates
the index took ~40 s. `get_max_num_pages()` and the upcoming `lastmod` entries
now read one transient snapshot (`ec_seo_upcoming_sitemap_index`: page count plus
per-page lastmod), built by `refresh_snapshot()` with the same WP_Query
membership as `get_url_list()`.

- An hourly cron (`ec_seo_refresh_upcoming_sitemap_index`) keeps it fresh.
- Publishing, editing, or unpublishing an event marks it stale and queues one
  debounced refresh (60 s). Stale snapshots are still served, so the index never
  recounts while a snapshot exists. Only a missing snapshot (first hit or cache
  flush) computes inline. The transient expires after a day as a safety net.
- Core ID-ordered event pages keep their live per-page aggregate.

### Decisions

- Keep upcoming URLs in the existing ID-ordered sitemap pages too. Cross-sitemap
  duplicates are valid; retaining them avoids disrupting existing discovery while
  the small upcoming lane gives crawlers a more focused entry point. At current
  volume this is roughly 31k upcoming URLs instead of 137k mixed URLs, paginated
  rather than truncated to a single file.
- Order by most recently modified rather than start date: freshly published weekly
  occurrences and corrected shows reach the head immediately, even when an older
  event starts sooner.
- Register the upcoming provider while core registers its posts provider, before
  core stores that provider. This ensures first position without modifying private
  registry state or initializing WordPress's sitemap server prematurely.
- Leave the 180-day past-event retention and robots policies unchanged. Shortening
  sitemap-only retention is worth a follow-up to reduce crawl volume, separately
  from whether past event pages remain indexable. Stable residency/series URLs
  remain a product decision for Chubes, outside this change.

### Tests

Targeted `UpcomingSitemapTest|ExpiredEventsTest|RecurringEventsTest`: **19 tests,
57 assertions passed** using locally available PHPUnit 9.6 (which warns that the
project's newer PHPUnit configuration contains unsupported attributes).
SQL-backed membership/order tests use SQLite with real core sitemap provider
fixtures and a minimal WP_Query SQL-building boundary. They exercise publication,
ongoing/recent/expired/undated events, recurring ranks, pagination, registration
order, per-page GMT timestamps, and one aggregate per index entry. Fixtures are
from WordPress wordpress-develop `src/wp-includes/sitemaps/` (GPL-2.0-or-later).

Homeboy owns the declared full test/lint gates; they were not run in this session.
No version or changelog changes. Chubes merges; do not auto-merge.

Closes Extra-Chill/extrachill#1798.

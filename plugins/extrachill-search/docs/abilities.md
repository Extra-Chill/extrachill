# Extra Chill Search abilities

Extra Chill Search registers two abilities, in the `extrachill-search` category (registered by this plugin). `extrachill/multisite-search` wraps the network-wide search primitive `extrachill_network_search()`, which also powers the frontend results page. `extrachill/search-term-suggestions` wraps the shared typo-tolerant name matcher `extrachill_search_term_suggestions()`.

### `extrachill/multisite-search`

- **Purpose:** Searches posts across all network sites, or a chosen subset, and ranks the results by relevance.
- **Input:**
  - `search_term` (string, required).
  - `site_urls` (string[], optional): site URLs or domains to limit the search to. When empty, all network sites are searched.
  - `limit` (integer, default 10).
  - `offset` (integer, default 0).
  - `post_status` (string[], default `["publish"]`).
  - `orderby` (string, default `date`).
  - `order` (string, default `DESC`).
  - `return_count` (boolean, default false).
  - `correct` (boolean, default true): with `return_count`, a query that finds nothing is re-run once with a name the term matcher is sure of (the query after normalization, such as "hedhi" for "Hed Hi", or one confident close match, such as "headhi" for "Hed Hi Studio").
- **Output:**
  - When `return_count` is false: an array of result objects. Each has `ID`, `post_title`, `post_content`, `post_excerpt`, `post_date`, `post_modified`, `post_type`, `post_name`, `post_author`, `site_id`, `site_name`, `site_url` (host), `permalink`, `taxonomies`, `thumbnail` (`thumbnail_id`, `thumbnail_url`, `thumbnail_srcset`, `thumbnail_sizes`, `thumbnail_alt`) and `_search_score`.
  - When `return_count` is true: `{ results, total, corrected_from, corrected_to }`. `corrected_from` is the query as typed and `corrected_to` the name the results came from when a correction ran; both are null otherwise. Without `return_count` no correction runs, since the plain array cannot report it.
  - Returns an empty array outside multisite or when no sites resolve.
  - Errors: `missing_search_term` (400); `search_function_unavailable` (500).
- **Permission:** `current_user_can( 'read' )`, so any logged-in user with the `read` capability on the current site can call it.
  - `post_status` is passed through to the per-site `WP_Query` unchanged. The ability itself does not stop a `read`-level caller from asking for non-public statuses.
  - The ability does not support the primitive's `meta_query` and `tax_query` arguments.
- **Exposure:** `show_in_rest` true (annotations: readonly, idempotent, not destructive, with agent `instructions`). No `extrachill-api` route or `wp extrachill` command found that calls the ability. Those surfaces call `extrachill_network_search()` directly where they need search.
- **Side effects:**
  - Fires the `extrachill_search_performed` action once, for the query as typed. Corrected searches pass a fourth context argument (`corrected`, `corrected_to`, `corrected_from`, `total`); the frontend `search` analytics event keeps the typed term and its own `result_count`, and adds `corrected`, `corrected_to` and `corrected_result_count`. Its analytics listener ignores REST, cron, admin and WP-CLI requests, so calls through the ability do not record search analytics.
  - Uses the plugin's object-cache candidate slots and the noise-word transient.

### `extrachill/search-term-suggestions`

- **Purpose:** Resolves a possibly misspelled artist, venue or location name to real terms. It is the one matcher behind "Did you mean", close-match fallbacks and exact-name entity rows in network search, the events calendar and homepage "Find shows".
- **Input:**
  - `query` (string, required).
  - `taxonomies` (string[], default `["artist", "venue", "location"]`).
  - `blog_id` (integer, optional): site whose terms are matched. Defaults to the events site.
  - `limit` (integer, default 5, 1 to 25).
- **Output:** an array of suggestions ranked by match tier (`exact`, `normalized`, `prefix`, `collapsed`, `fuzzy`), then edit distance, then event count. Each has `term_id`, `term_taxonomy_id`, `name`, `taxonomy`, `url` (term archive on its own host), `count`, `match` and `distance`.
  - Zero-count terms are eligible: a name can occur in event text without any events tagged with the term. Count only breaks ties after match tier and distance.
  - Queries shorter than three normalized characters return an empty array.
  - Errors: `missing_query` (400).
- **Matching:** names are normalized (case, accents, a leading "the", `&` to "and", punctuation). Matching is also space-insensitive: `collapsed` means the query with its spaces removed starts a run of the name's words ("hedhi" in "Hed Hi Studio"), and fuzzy matching also compares the collapsed query with collapsed runs of name words ("headhi" is one edit from "hedhi"). Candidates are pre-filtered in SQL by slug anchors before any `levenshtein()` call. The edit budget is 0 up to 3 characters, 1 up to 6, and 2 from 7.
- **Permission:** `__return_true`. Term names, counts and archive URLs are public, and the frontend consumers run for anonymous visitors.
- **Exposure:** `show_in_rest` false (annotations: readonly, idempotent, not destructive, with agent `instructions`). The consumers are PHP callers on the network, with no `extrachill-api` route or `wp extrachill` command.
- **Side effects:** none. Results are cached in the object cache per blog, keyed by a version that is bumped when a matched term is created, edited or deleted.

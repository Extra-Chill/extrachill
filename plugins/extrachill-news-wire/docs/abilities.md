# Extra Chill News Wire abilities

Extra Chill News Wire owns the `extrachill-news-wire` ability category. Its recent activity projection exposes public stories without exposing Wire storage details.

### Pulse operator abilities

On Wire (blog 11), `extrachill/pulse-snapshot-charts` runs snapshots and retention.
Pass `dry_run: true` to fetch without writing. `extrachill/pulse-list-sources`
takes no input and returns the configured charts without fetching feeds. Both
require `manage_options` or a local WP-CLI invocation and are not exposed via
REST. See [Pulse operations](pulse.md) for configuration and CLI usage.

### `extrachill-news-wire/get-recent-activity`

- **Purpose:** Returns the newest published Festival Wire (`festival_wire`) posts in a stable, versioned shape for cross-site composition.
- **Input:** (`additionalProperties: false`, defaults to `{}`)
  - `limit` (integer, optional, default 10, range 1–20). Out-of-range values are clamped.
- **Output:** `{ schema_version: "1", items: [...] }`, newest first, at most `limit` items.
  - Each item is `{ canonical_url, title, timestamp, image, summary, source, type }`.
  - `timestamp` is a W3C GMT timestamp.
  - `image` is the `medium_large` thumbnail URL or `null`.
  - `summary` is the plain-text excerpt or `null`.
  - `source` is always `"extra-chill-news-wire"` and `type` is always `"festival-wire"`.
  - Only published posts without a password are included.
- **Permission:** `__return_true`, so it is public.
- **Exposure:** `show_in_rest` true (annotations: readonly, idempotent, not destructive). No `extrachill-api` route or `wp extrachill` command found. In-repo caller: the Extra Chill Blog homepage (`extrachill_blog_get_wire_latest()` in `plugins/extrachill-blog/inc/home/homepage-queries.php`). It requests `GET /wp-abilities/v1/abilities/extrachill-news-wire/get-recent-activity/run` on the `wire` site through a cached cross-site loopback request.

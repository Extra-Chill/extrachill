# Extra Chill News Wire abilities

Extra Chill News Wire exposes read-only abilities for published `news_wire` stories across all Wire topics.

### `extrachill-news-wire/get-recent-activity`

- **Purpose:** Returns the newest published News Wire posts in a stable, versioned shape for cross-site composition.
- **Input:** (`additionalProperties: false`, defaults to `{}`)
  - `limit` (integer, optional, default 10, range 1–20). Out-of-range values are clamped.
- **Output:** `{ schema_version: "1", items: [...] }`, newest first, at most `limit` items.
  - Each item is `{ canonical_url, title, timestamp, image, summary, source, type }`.
  - `timestamp` is a W3C GMT timestamp.
  - `image` is the `medium_large` thumbnail URL or `null`.
  - `summary` is the plain-text excerpt or `null`.
  - `source` is always `"extra-chill-news-wire"` and `type` remains `"festival-wire"` in schema version 1 for existing consumers. It is a projection label, not a WordPress post type or a topic filter.
  - Only published posts without a password are included.
- **Permission:** `__return_true`, so it is public.
- **Exposure:** `show_in_rest` true (annotations: readonly, idempotent, not destructive). No `extrachill-api` route or `wp extrachill` command found. In-repo caller: the Extra Chill Blog homepage (`extrachill_blog_get_wire_latest()` in `plugins/extrachill-blog/inc/home/homepage-queries.php`). It requests `GET /wp-abilities/v1/abilities/extrachill-news-wire/get-recent-activity/run` on the `wire` site through a cached cross-site loopback request.

Wire also registers the network Stories abilities (`extrachill/list-stories`, `extrachill/get-story`) through the shared network helper, so they are documented there. Both abilities read only published, non-password-protected `news_wire` posts. See the [shared Stories contract](../../extrachill-network/docs/abilities.md) for the request and response shapes.

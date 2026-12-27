# Owner activity projections

Page renders never make cross-site HTTP requests for activity panels. The site that owns the data builds a projection in its own runtime and stores it in its own blog's transients. Every other site reads it in-process with `switch_to_blog()` + `get_transient()`, the same pattern the taxonomy badge counts use (`inc/cache/badge-count-warmer.php`, `extrachill_get_events_count_from_bulk_cache()`).

Code: `inc/owner-projections/owner-projections.php` (definitions, read helper, owner build, backstop) and `inc/owner-projections/change-hooks.php` (owner change hooks).

## Projections

| Name | Owner | Built by | Consumer inputs |
| --- | --- | --- | --- |
| `events-artist-activity` | events | `data-machine-events/events-by-term` (`taxonomy=artist`, `scope=all`, `limit=4`) | one key per artist slug (blog artist timeline) |
| `events-artist-shows` | events | `extrachill-events/events-by-artist` (`scope=all`, `limit=12`) | one key per canonical main-site `artist_term_id` (artist profile Shows section) |
| `events-tonight` | events | `extrachill-events/events-tonight` (one show later tonight per city) | one key, no inputs (blog homepage) |
| `community-recent-activity` | community | `extrachill/community-recent-public-activity` | `limit=5` (sidebar widget), `limit=3` (blog homepage card), `artist_slug` + `limit=4` (blog artist timeline), any `activity_types` variant |
| `wire-recent-activity` | wire | `extrachill-news-wire/get-recent-activity` | `limit` 1–20; `limit=4` (blog homepage card) |

Every stored value is the version-one envelope `array( 'schema_version' => '1', 'items' => array( ... ) )`. The events projection puts the ability's upcoming rows, then its past rows, in `items`. The artist shows projection stores the whole ability result (`taxonomy`, `term_id`, `term_slug`, `found`, `upcoming`, `past`) as its only item, or no items when the artist has no Events term. The community and Wire projections store the ability's own envelope.

The artist timeline's Artist Platform row is not a projection: `ec_get_artist_profile_activity( $slug )` reads the published profile's permalink (from the cached artist identity) and `post_modified_gmt` in-process.

## Reading

- `ec_get_owner_projection( $name, $input )` returns the envelope, or `null` on a cold miss. A miss adds the key to the owner blog's pending set and returns immediately. Consumers render their empty state. The page is kept out of the page cache (`DONOTCACHEPAGE`), so a later visit shows the built panel.
- `ec_read_owner_projection( $site_key, $key )` is the raw read: switch, `get_transient()`, restore, `null` on a miss or a value that is not a version-one envelope.

## Refreshing

- **Pending set.** `ec_schedule_owner_projection_refresh( $name, $input )` adds `[name, normalized input]`, keyed by the projection key, to one pending set in the owner blog's transients (`ec_owner_projection_pending`, Redis-backed in production). The set holds at most 200 keys; a key already pending, or a full set, writes nothing. A crawler sweeping `/artist/*` therefore never grows the owner's cron array.
- **Drain event.** Each owner blog has at most one argument-less `ec_drain_owner_projections` event queued. It runs in the owner blog's cron, anonymously, with the owner plugin loaded, and builds up to 50 pending keys per run: it executes the owner ability, writes the envelope for three hours, and adds the key to the owner's registry of active keys (`ec_owner_projection_registry`, at most 500, least recently requested dropped first). A failed build stores an empty envelope for ten minutes. For artist shows, a 404 (no Events term) is a normal result and is stored for the full three hours. The remaining keys are written back and the drain requeues itself while any remain.
- **Change hooks.** Saving, trashing, or deleting an event, or changing its artist terms, adds each affected artist's activity and shows keys to the pending set. Shows are queued only for artists with a published, bound profile, found through the canonical artist mapping or, before one exists, by exact slug. Events fires `extrachill_cache_purge_post` for an event on every ticket offer change (settings, cancellation, sales including a sell-out, refunds); that queues its artists' shows. Publishing an artist profile, or writing either side of a published profile's artist term binding, queues that artist's shows. A forum topic or reply entering or leaving `publish`, and any approved-comment change on any site, schedules one `ec_rebuild_owner_projection` for the community projection, delayed a minute to coalesce bursts. A `news_wire` post entering, leaving, or changing while in `publish` on the Wire site schedules the same delayed rebuild for the Wire projection. Permanently deleting a published topic, reply, or story without trashing it fires no status change, so the backstop picks it up. Change requests never build projections inline.
- **Backstop.** Each owner blog runs `ec_owner_projection_backstop` hourly. It rebuilds the projection's seeds (tonight's shows, community `limit=5` and `limit=3`, Wire `limit=4`, and the bound artist term of every published artist profile for artist shows) and every registered key. The artist shows seeds are computed during the rebuild and cover every active key, so that projection never uses the 500-key registry.
- **Page cache.** When an artist shows build stores a value different from the previous one, or there was no previous one, it purges that artist's profile URL with `extrachill_cache_delete_url()`. When tonight's shows change, it purges the main site's homepage the same way, so the page never keeps last night's shows. An unchanged rebuild purges nothing.

# Background OG cards (#1795)

## Runtime behavior

- Call `DataMachine\Abilities\Media\ImageTemplateAbilities::renderTemplate()` directly, the implementation wrapped by the public ability. This is a trusted internal caller; public ability permissions are unchanged. No impersonation or permission filters.
- Drop lazy rendering entirely. SEO reads only current cached cards; misses/stale cards return the existing filter value. Both Open Graph and Event JSON-LD already consume this filter, so no SEO change is needed.
- Save, post-meta and taxonomy-assignment hooks coalesce into one site-local WP-Cron event per post, delayed 30 seconds. The callback inspects final data (including importer writes after `save_post`) and dispatches the existing `og_card_generation` SystemTask only when needed. Scheduler failures requeue. WP-Cron and Data Machine workers must run normally.
- Preserve old files until successful replacement; stale cards are not served. Featured images and the enabled toggle retain precedence. Unchanged signatures do not render again.
- An event card is served or generated only through seven days after its end (start if there is no end). Events without a usable date fall back instead of rendering. A successful render invalidates cached HTML for that permalink so pages cached before backfill can pick up the card.
- After deploying, use the backfill below to populate cards for existing events. Venue-term attribute changes without reassignment can be picked up by a subsequent backfill scan.

## Bounded backfill

Run in the events site's context, initially with `--dry-run`:

```sh
wp --url=https://events.extrachill.com extrachill og-cards backfill --limit=100 --dry-run
wp --url=https://events.extrachill.com extrachill og-cards backfill --limit=100
# Continue with the returned cursor, until "scan complete":
wp --url=https://events.extrachill.com extrachill og-cards backfill --limit=100 --after=12345
```

Each call scans at most 1000 published event IDs, applies the same seven-day window as rendering, skips featured images/current cards, and queues missing/stale cards. Cursors advance across skipped records too. Repeat scans are safe. Allow cron and task workers to drain between batches; dry-run performs no scheduling or rendering.

## Retention and storage status

Trashing or permanently deleting a post removes its card and cache metadata. The site-local Data Machine task `og_card_retention` runs daily, walking card metadata by post ID and streaming the upload bucket in batches of 250. It drops expired event cards and removes unreferenced files once they are at least one hour old, so it does not race a renderer publishing a new file. It does not delete referenced cards on the basis of age alone if the event date is unavailable.

```sh
wp --url=https://events.extrachill.com extrachill og-cards status
wp --url=https://events.extrachill.com datamachine system run og_card_retention
```

Status returns `card_count` and `bytes` for the site's bucket, including files awaiting cleanup. The task result includes those totals and the numbers of expired cards and orphans removed. Storage is bounded by retention, not by a byte quota: all eligible cards can coexist.

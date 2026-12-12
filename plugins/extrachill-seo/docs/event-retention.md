# Event sitemap and indexing retention

Published `data_machine_events` pages use two independent windows:

| Policy | Default | Filter |
| --- | --- | --- |
| Core event sitemap | 14 days | `extrachill_seo_event_sitemap_retention_days` |
| Search indexing | 180 days | `extrachill_seo_event_retention_days` |

By default, an event that ended 30 days ago is omitted from the core sitemap but remains indexable. An event that ended more than 180 days ago remains accessible but receives `noindex, follow` and is omitted from the sitemap. Undated events remain indexable and eligible for the core sitemap.

Both filters take nonnegative integer days. For example:

```php
add_filter( 'extrachill_seo_event_sitemap_retention_days', static fn() => 21 );
add_filter( 'extrachill_seo_event_retention_days', static fn() => 90 );
```

Sitemap retention is capped at index retention, so an event noindexed by the retention policy is never listed. Both cutoffs use the site's local wall time, matching the event dates table. An event exactly at either cutoff is not excluded by that policy.

Both policies use the Data Machine Events definition of past: the start is before the cutoff, and the end is absent or before the cutoff. Robots reads dates via `EventDatesTable::get()`. Sitemap URL and page-count queries share a correlated `NOT EXISTS` lookup on the event dates table using `UpcomingFilter::past_where()`. Core index page timestamps use the same sitemap query arguments. The upcoming provider inherits those arguments and still requires an upcoming or ongoing date, so shortening past-event retention does not change which URLs qualify for it.

The sitemap health check samples the first and last pages advertised in the live index; it does not calculate page counts itself. Data Machine Events' `prevent_sitemap_404()` still allows core sitemap rendering; core can return its normal 404 for pages beyond the reduced page count.

# Pulse chart snapshots

Pulse stores one row per chart position per calendar day on the News Wire site
(blog 11). The daily WP-Cron run uses the Wire site's local date. Reruns update
existing positions instead of duplicating them. The same run removes entries
strictly older than 400 days, even if a feed fails. Pulse does not detect movers,
match artists, publish stories, or expose a public chart page.

## Configuration

The Wire-site option `ec_pulse_charts` is a list of chart definitions. With no
option set, Pulse fetches Apple Music's top 100 most-played songs and albums for
`us`, `gb`, `ca`, `au`, and `de`. An explicit empty list disables feed fetches
but leaves retention running. For example, a list with one chart is:

```json
[
  {
    "source": "apple-music",
    "chart": "most-played-us-songs",
    "country": "us",
    "type": "songs",
    "limit": 100
  }
]
```

Keep `chart` stable for the same chart across runs. It must be unique within its
source and contain only lowercase letters, digits, or hyphens (up to 96
characters). Apple's `type` is `songs` or `albums`; `country` is a lowercase
two-letter storefront code. `track_name` contains the ranked item's name, so it
holds the album title for album feeds.

## Operator commands

Bootstrap the Wire site with `--url`:

```sh
wp --url=https://wire.extrachill.com extrachill pulse sources
wp --url=https://wire.extrachill.com extrachill pulse snapshot --dry-run
wp --url=https://wire.extrachill.com extrachill pulse snapshot
```

`sources` only reads configuration. `--dry-run` fetches and validates feeds
without installing the Pulse table, storing chart rows, or pruning. The
snapshot report includes fetched and upserted row counts and an error per
chart when applicable, plus the retention result. An unchanged row still counts
as an upsert. Scheduled failures are written to the PHP error log.

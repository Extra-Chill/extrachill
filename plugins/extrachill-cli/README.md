# Extra Chill CLI

WP-CLI command surface for the [Extra Chill](https://extrachill.com) platform. Network-activated WordPress plugin that wraps abilities from feature plugins into a unified `wp extrachill` namespace.

## Architecture

```
extrachill-cli   →  WP-CLI surface (agents + operators)
extrachill-api   →  REST surface (frontend + mobile)
feature plugins  →  abilities (core primitives)
```

extrachill-cli is the **sibling** to [extrachill-api](https://github.com/Extra-Chill/extrachill-api). Both consume the same underlying abilities registered by feature plugins via the WordPress Abilities API. The CLI never implements business logic — it delegates to abilities and query functions exposed by the feature plugins.

## Requirements

- WordPress 6.0+
- WP-CLI 2.0+
- WordPress Multisite (network activated)
- [extrachill-analytics](https://github.com/Extra-Chill/extrachill-analytics) (for analytics commands)

## Installation

```bash
# Clone into your plugins directory
git clone https://github.com/Extra-Chill/extrachill-cli.git wp-content/plugins/extrachill-cli

# Network activate
wp plugin activate extrachill-cli --network --allow-root
```

## Commands

### Platform Health

The platform health command keeps host-wide and site-owned signals in distinct
machine-readable scopes. JSON returns a `network` object and a `sites` array.
CSV returns one row with `scope=network`, followed by `scope=site` rows; the
`network_errors_per_day` cell is populated only on the network row.

```bash
wp extrachill platform health --format=json
wp extrachill platform health --format=csv
```

This scoped contract intentionally replaces the older JSON/CSV shape that
repeated the host-wide error rate on every site record.

### Feature Rollout

Thin adapters over the `extrachill/list-feature-rollouts` and
`extrachill/set-feature-rollout` abilities owned by extrachill-users. They read
and write the live rollout tier (`ec_feature_tier_{feature}`) through the same
code path as the Network Admin Feature Rollout screen. Both abilities require
`manage_network_options`, so pass the global `--user` flag with a network admin's
login (`admin` below). Prefer logins over numeric IDs: when a `user_login` is
also a number, `--user=<id>` prints an `Ambiguous user match detected` warning.

```bash
wp --user=admin extrachill features list
wp --user=admin extrachill features list --format=json
wp --user=admin extrachill features set shop team
```

`list` shows each feature's code ceiling, starting tier, stored tier (empty when
unset) and effective tier. `set` refuses unknown features, invalid tiers and
tiers above the code ceiling; the error names the ceiling and nothing is
written. It never clamps silently.

### Multisite Owner Context

Commands backed by site-only abilities must use WP-CLI's native `--url` bootstrap
for the site that owns those abilities. The CLI does not load another plugin's
PHP after startup.

```bash
wp --url=https://events.extrachill.com extrachill events market-report
wp --url=https://events.extrachill.com extrachill events where-to-play some-band austin --venues=5
wp --url=https://artist.extrachill.com extrachill artists count
```

Running either command group against another network site exits with the exact
owner URL. If the owner plugin is inactive or incomplete on that site, the
command exits with an owner-plugin capability error.

### Venue booking contacts

`wp extrachill venues booking-contact` is a thin adapter over the
`extrachill/venue-booking-contact-discover` and
`extrachill/venue-booking-contact-backfill` Events abilities. It reads each
venue's own website (home page plus at most two booking/contact links) for a
public booking email or booking page, which "Where should my band play?" shows
as "Contact for booking". Summaries count found email / found url / none / error.

```bash
wp --url=https://events.extrachill.com extrachill venues booking-contact the-pour-house
wp --url=https://events.extrachill.com extrachill venues booking-contact --backfill --limit=50 --city=philadelphia
wp --url=https://events.extrachill.com extrachill venues booking-contact --backfill --city=new-york --force --dry-run
```

### City and venue expansion

Thin adapters over the `extrachill/add-city`, `extrachill/expand-venues` and
`extrachill/venue-expansion-report` Events abilities. They replace the old
`wp extrachill-events add-city|expand|expand-report` root commands. Run them
against the Events site as an administrator:

```bash
wp --url=https://events.extrachill.com --user=admin extrachill events add-city "Nashville, TN" --dry-run
wp --url=https://events.extrachill.com --user=admin extrachill venues expand --cities-file=cities.txt
wp --url=https://events.extrachill.com --user=admin extrachill venues expand --cities-file=cities.txt --apply
wp --url=https://events.extrachill.com --user=admin extrachill venues expand-report --batch-job-id=123
```

`venues expand` only prints the plan unless `--apply` is passed. Pass
`--query=<text>` for a custom discovery query, or `--preset=small-room` to also
run small-room queries (live music bar, dive bar live music, small concert venue,
listening room) on top of the default query. Use `--preset=small-town` to
supplement the default Places search with nearby venues found via Data Machine
web search. Both presets merge results by place ID.

### Uncovered venues

`wp extrachill venues uncovered` is a thin adapter over the
`extrachill/uncovered-venues` Events ability: venues with upcoming events but no
active automatic import (no enabled, scheduled flow that produced an event there
or is bound to the venue). Works for any location (descendants included) or
network-wide. Statuses are `no_flow`, `flow_inactive` and `flow_zero_yield`.

```bash
wp --url=https://events.extrachill.com --user=admin extrachill venues uncovered --location=charleston
wp --url=https://events.extrachill.com --user=admin extrachill venues uncovered --state=SC --format=json
```

### Guest digest requests

Thin adapter over the admin-only `extrachill/list-guest-digest-requests` Events
ability. Lists every email-only weekly digest request with its confirm-email
delivery record (`queued`, `sent` or `failed`, sends, reminder). Emails are masked.

```bash
wp --url=https://events.extrachill.com --user=admin extrachill events digest-requests --status=pending
wp --url=https://events.extrachill.com --user=admin extrachill events digest-requests --format=json
```

### Festival term repair

Thin adapter over the admin-only `extrachill/repair-festival-terms` Events
ability. Lists events whose festival term was derived from an ordinary word, such
as "Jazz" from "Jazz at Lincoln Center". Dry run by default; `--apply` removes the
term from the rows marked `remove`, and `--restore` puts removed terms back. Every
run, dry runs included, needs an administrator `--user`.

```bash
wp --url=https://events.extrachill.com --user=admin extrachill events repair-festival-terms --format=csv
wp --url=https://events.extrachill.com --user=admin extrachill events repair-festival-terms --festival=123 --apply
wp --url=https://events.extrachill.com --user=admin extrachill events repair-festival-terms --events=456 --restore
```

### Shop

Operator commands for the Shop site. Each one is a thin adapter over an
`extrachill-shop` ability, so run it against the Shop site as a Shop manager
(`manage_woocommerce`):

```bash
wp --url=https://shop.extrachill.com --user=admin extrachill shop sellers list
wp --url=https://shop.extrachill.com --user=admin extrachill shop seller status artist:12
wp --url=https://shop.extrachill.com --user=admin extrachill shop orders list --seller=venue:1524 --status=processing
wp --url=https://shop.extrachill.com --user=admin extrachill shop order show 1234
wp --url=https://shop.extrachill.com --user=admin extrachill shop order refund 1234 --reason="Out of stock"
wp --url=https://shop.extrachill.com --user=admin extrachill shop webhook replay evt_123 --account=acct_123
wp --url=https://shop.extrachill.com --user=admin extrachill shop boost retry 1234
```

`order refund` asks for confirmation (`--yes` skips it) and refunds everything
still refundable. Pass `--amount=<n>` for a partial refund; the ability rejects
amounts above what is left. `webhook replay` reads the event from the Stripe API and routes it
through the Shop webhook router again. Pass `--account` for Connect events.

### Platform Experiments

Inspect registered definitions and orphaned lifecycle records, transition
registered experiments, and request Analytics-owned experiment summaries:

```bash
wp --allow-root --path=/var/www/extrachill.com extrachill experiments list
wp --allow-root --path=/var/www/extrachill.com extrachill experiments get geo-bridge-holdout
wp --allow-root --path=/var/www/extrachill.com extrachill experiments state geo-bridge-holdout active
wp --allow-root --path=/var/www/extrachill.com extrachill experiments report geo-bridge-holdout --outcome-event-types=bridge_click
```

Network authorizes these private administrative Abilities for trusted local
WP-CLI execution. Use the standard local invocation above without `--user`.
Web and REST contexts still require Network's administrative capability.
Orphaned rows are inspectable through `list` and `get`, but cannot be
transitioned or reported because they have no registered code definition.

### Tools — QR Code

Generate print-ready QR code PNG files through the `extrachill/generate-qr-code` ability owned by extrachill-network.

```bash
# Generate a QR code in current directory
wp extrachill tools qr generate https://example.com

# Write to a specific output path
wp extrachill tools qr generate https://example.com --output=/tmp/example-qr.png
```

### Content — Photo Contest

Thin adapters over the `extrachill/photo-contest-top`, `extrachill/photo-contest-hide`,
and `extrachill/photo-contest-list` abilities owned by
[extrachill-content-blocks](https://github.com/Extra-Chill/extrachill-content-blocks).
The top and hide abilities require a user with `edit_others_posts`, so pass the
global `--user` flag.

```bash
# Ranked top-N finalists by vote count (contest-night staff tooling)
wp extrachill content photo-contest top --post=12345 --contest=contest-1729 --user=admin
wp extrachill content photo-contest top --post=12345 --contest=contest-1729 --limit=25 --include-hidden --format=csv --user=admin

# Hide an inappropriate entry (or restore it)
wp extrachill content photo-contest hide 98765 --user=admin
wp extrachill content photo-contest hide 98765 --unhide --user=admin

# List entries with live vote counts
wp extrachill content photo-contest list --post=12345 --contest=contest-1729
wp extrachill content photo-contest list --post=12345 --contest=contest-1729 --include-hidden --format=json --user=admin
```

### Analytics — 404 Errors

Analyze, categorize, and manage 404 errors tracked by extrachill-analytics.

```bash
# Summary with daily chart
wp extrachill analytics 404 summary

# Categorized breakdown
wp extrachill analytics 404 patterns

# Top URLs by hit count
wp extrachill analytics 404 top --days=30 --min-hits=5

# Drill into a category (cross-references posts for redirect opportunities)
wp extrachill analytics 404 drill legacy-html
wp extrachill analytics 404 drill content --limit=50

# Recent events
wp extrachill analytics 404 list --days=1

# Purge old data
wp extrachill analytics 404 purge --days=30 --dry-run
```

### Pattern Categories

The 404 analyzer categorizes URLs into 15 buckets:

| Category | Description | Actionable |
|---|---|---|
| `legacy-html` | Old Blogger-era `.html` permalinks | Yes — redirect to current slug |
| `content` | Slugs with no matching published post | Yes — redirect or investigate |
| `date-prefix` | `/YYYY/MM/slug` without `.html` | Yes — redirect to current slug |
| `missing-upload` | Missing images/media files | Yes — regenerate or clean up |
| `community-thread` | `/t/` URLs (bbPress threads) | Yes — cross-site routing |
| `events` | `/events/` URLs | Yes — cross-site routing |
| `festival` | `/festival` URLs | Yes — redirect or create page |
| `ad-txt` | `/ads.txt`, `/app-ads.txt`, etc. | Yes — create static files |
| `old-sitemap` | Legacy sitemap URLs | Yes — redirect to current sitemap |
| `join-page` | `/join` page | Yes — create or redirect |
| `bot-probe` | `/login`, `/admin`, `/cgi-bin` | No — attack noise |
| `php-probe` | `.php` file probes | No — attack noise |
| `plugin-probe` | `/wp-content/plugins/` probes | No — attack noise |
| `wp-includes-probe` | `/wp-includes/` probes | No — attack noise |
| `author-enum` | `/?author=N` enumeration | No — attack noise |

### Analytics — Reads (no acting user)

The aggregate analytics reads are network/site queries that take **no acting-user
context**:

```bash
wp extrachill analytics summary
wp extrachill analytics search-gaps
wp extrachill analytics calendar-queries --days=30
wp extrachill analytics search-demand --days=30
wp extrachill analytics search-demand --report=empty-landings --limit=20
wp extrachill analytics retention
wp extrachill analytics signup-cohorts --weeks=8 --source=web/google --format=json
wp extrachill analytics signup-attribution --days=28 --source=web --format=json
wp extrachill analytics display-preferences --site=all
wp extrachill analytics errors
```

Do **not** pass the global `--user` flag to these commands — it is unused. On
installs where a `user_login` collides with a numeric user ID (e.g. a login of
`"1"` alongside user ID `1`), passing `--user=1` makes WP-CLI print a harmless
but noisy `Ambiguous user match detected` warning before the output, which
clutters scripted captures. Omit `--user` entirely.

`calendar-queries` shows human query counts and distinct first-party visitors by
trigger, top scopes, taxonomy terms and search terms, and the total number of
zero-result queries. Use `--format=json` for scripted reads. Filter-modal opens
are recorded separately as the `calendar-filter-open` CTA; query rows require a
Data Machine calendar that emits query-change detail (Data Machine #4076).

`signup-cohorts` shows signup-week engagement, email-UTM returns, and the
biggest next-step drop-off. In table output, `n/a` means the cohort is not yet
old enough to measure that horizon. Omit `--source` to see every entry path.

`signup-attribution` groups registrations by source and method and keeps suspect
accounts separate from headline metrics. Add `--end-days-ago` to compare an
older window or `--detail` to include individual account journeys.

### Analytics — Account Journey (operator use)

```bash
wp extrachill analytics account-journey 1657
wp extrachill analytics account-journey example-login --format=json
```

Pass the account ID or login as the positional argument, not the global
`--user` flag. This command shows private account-level activity, so use
aggregate reports for routine reporting and treat its output as personal data.

### Analytics — Display Preferences

`wp extrachill analytics display-preferences` reads dark/light/unknown splits from
`extrachill/get-display-preferences` (requires an up-to-date extrachill-analytics).
Use `--days=28` and `--end-days-ago=0`, or paired inclusive UTC dates:

```bash
wp extrachill analytics display-preferences --start-date=2026-05-01 --end-date=2026-05-31 --site=all
wp extrachill analytics display-preferences --site=2 --format=csv
```

The table shows overall then per-blog counts and percentage shares for pageviews
and unique visitors. JSON preserves the raw ability response; CSV flattens each
scope into a row with UTC window bounds and fractional shares. The returned
`until` bound is exclusive. Site filtering follows the other analytics commands:
current site by default, network-wide on the main site or with `--site=all`.

### Analytics — Revenue

Revenue commands are thin adapters over the Data Machine Business and Extra
Chill Analytics abilities. Fetches replace the deterministic snapshot for the
source site and period, so repeating a monthly fetch is safe.

Use `--mode=additive --snapshot=<label>` only for an intentional parallel
snapshot; the ingestion ability validates that mode and snapshot. The default
`replace` mode owns deterministic snapshot identity in analytics.

The legacy `revenue import` and `revenue batches` commands are intentionally
retired. They bypassed the ability-owned ingestion identity and persistence
contract; use `revenue fetch` for supported Mediavine ingestion.

```bash
# Fetch a month directly from Mediavine and replace that period's snapshot.
wp extrachill analytics revenue fetch --start=2026-05-01 --end=2026-05-31 --period=2026-05

# Inspect resolved pages without direct database access.
wp extrachill analytics revenue pages --period=2026-05 --min-views=100 --sort-by=derived_rpm

# Inspect unresolved report routes separately.
wp extrachill analytics revenue pages --period=2026-05 --cohort=unresolved --format=csv

# Run store-integrity checks. Warnings remain successful; failures exit nonzero.
wp extrachill analytics revenue diagnose --format=json
```

### Email Delivery

Thin adapters over the Extra Chill Analytics email delivery abilities. The
analytics plugin stores only keyed recipient hashes, never addresses or
subjects, for 30 days. `status` exits nonzero when the `wp_mail` logging hooks
are missing, so it works as a health check. It never prints SMTP credentials.

```bash
# Logging health, recent sent/failed counts, cleanup error, active mailer.
wp extrachill email status

# Was mail sent to this address? Matches by keyed hash.
wp extrachill email lookup artist@example.com --since=2026-12-09 --format=json
```

### Output Formats

All list/query commands support `--format=table|json|csv`:

```bash
# Export top 404s as CSV
wp extrachill analytics 404 top --format=csv > /tmp/top-404s.csv

# JSON for piping to other tools
wp extrachill analytics 404 patterns --format=json
```

## Adding Commands

1. Create a command class in `inc/Commands/<Domain>/<Command>.php`
2. Namespace: `ExtraChill\CLI\Commands\<Domain>`
3. Register in `inc/CommandRegistry.php` (`inc/bootstrap.php` registers every entry)
4. Delegate to abilities or query functions from the feature plugin
5. Always check that the required plugin is active

## Planned Command Domains

- `wp extrachill seo` — redirects, meta, audits
- `wp extrachill newsletter` — subscribers, campaigns
- `wp extrachill community` — forums, users
- `wp extrachill blog` — posts, categories

## License

GPL-2.0-or-later

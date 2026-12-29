# deploy/nginx — applied nginx artifacts

Files here are **whole files that get installed verbatim** onto the production
VPS. They are not examples and not fragments.

| File | Installed at |
|------|--------------|
| `conf.d/bot-blocking.conf` | `/etc/nginx/conf.d/bot-blocking.conf` |
| `sites-enabled/extrachill` | `/etc/nginx/sites-enabled/extrachill` |

## How this differs from `docs/nginx/`

`docs/nginx/` is a **reference**: snippets and notes describing directives to
paste in by hand, with prose explaining why each one exists. It is written for a
human reading about the edge.

`deploy/` is a **source of truth**: byte-for-byte what is live. Changing a file
here and merging it is how the live config changes. Nothing here is illustrative.

The two answer different questions — "why is the edge shaped like this" versus
"what exactly is running" — and both are worth keeping. Only `deploy/` is
authoritative for the second.

## Testing changes

From the repository root, run the rate-limit regression guard and the existing
login routing guard:

```sh
php deploy/tests/nginx-loopback-rate-limit-smoke.php
php deploy/tests/nginx-login-no-redirect-smoke.php
php deploy/tests/nginx-page-cache-smoke.php
php deploy/tests/nginx-query-cache-admission-smoke.php
php deploy/tests/nginx-where-to-play-rate-limit-smoke.php
```

`nginx-query-cache-admission-smoke.php` needs Docker (`nginx:stable`). It runs
`nginx -t` on the production server block (certificates and the host-only 404
snippet stubbed), then starts a harness server that includes
`bot-blocking.conf` and reports the production cache key, `$page_cache_skip`
and the anonymous limit keys, so assertions run against nginx's own map
evaluation. It also checks per-IP throttling and fills each concurrency lane
using a location carrying the production admission directives. Without Docker it prints `SKIP` and exits 0; CI sets `NGINX_SMOKE_REQUIRED=1`
so a missing Docker fails instead.

For an isolated syntax check of the HTTP-scope bot configuration (requires Docker):

```sh
docker run --rm \
  -v "$PWD/deploy/nginx/conf.d/bot-blocking.conf:/etc/nginx/conf.d/bot-blocking.conf:ro" \
  nginx:stable nginx -t
```

This checks the bot configuration against the container's stock nginx config,
not the production server block and its host-specific dependencies. The operator's
edge-apply still validates the complete production configuration before reloading.

## Applying a change

Open a pull request, get it reviewed, merge it. The Deploy workflow applies it
on its next tick (`deploy/nginx/apply.sh`, within about 30 minutes of the merge).
Every tick runs:

```
sudo /usr/local/sbin/homeboy-edge-apply homeboy-edge-apply
sudo /usr/local/sbin/homeboy-edge-apply extrachill-nginx-bots
sudo /usr/local/sbin/homeboy-edge-apply extrachill-nginx
```

The first one updates the wrapper itself from Homeboy's `main`, through the same
reviewed-content path, so fixes to the wrapper ship like code too. A failed
self-update rolls back and only warns; the nginx targets still run.

An unchanged file is a no-op without a reload. A failed apply or a drifted
live file fails the Deploy run and posts to Discord. To apply sooner, run the
two commands on the host, or dispatch Deploy with `dry_run` off.

The `deploy` account may run exactly those three invocations, with no commit or
`--adopt` argument, so CI can only converge production on `main`. The grant
lives in `/etc/sudoers.d/homeboy-edge-apply` (install it with `visudo -f`):

```
deploy ALL=(root) NOPASSWD: /usr/local/sbin/homeboy-edge-apply homeboy-edge-apply, /usr/local/sbin/homeboy-edge-apply extrachill-nginx-bots, /usr/local/sbin/homeboy-edge-apply extrachill-nginx
```

The self-update target is `/etc/homeboy-edge.d/homeboy-edge-apply.conf`
(root:root, 0644). Anyone who can merge to Homeboy's `main` can change this
root-run script, the same trust the nginx targets give this repository's `main`:

```
REPO_URL=https://github.com/Extra-Chill/homeboy.git
SOURCE_PATH=scripts/homeboy-edge-apply
DEST_PATH=/usr/local/sbin/homeboy-edge-apply
DEST_MODE=0755
VALIDATE_CMD=/bin/bash -n /usr/local/sbin/homeboy-edge-apply
RELOAD_CMD=/bin/true
```

Apply `extrachill-nginx-bots` before `extrachill-nginx`: the server block
references maps and limit zones defined by the bot-blocking file. When the live
file already matches the repository, adopt it on the first apply:

```
sudo /usr/local/sbin/homeboy-edge-apply extrachill-nginx-bots --adopt
```

The wrapper fetches this repository itself, reads the file out of the git object
store at a commit that is an ancestor of `main`, snapshots the live file, runs
`nginx -t`, reloads, probes, and rolls back if anything fails. It cannot apply
an unmerged commit and it cannot be pointed at a local checkout, which is what
makes it safe to grant an agent. See
[Homeboy: applying reviewed edge config](https://github.com/Extra-Chill/homeboy/blob/main/docs/operations/edge-config-apply.md).

**Edit here, not on the server.** The wrapper records a hash of what it applied
and refuses to run when the live file no longer matches, so a hand edit on the
box blocks the next deploy until someone reconciles it. That refusal is the
point: it converts silent drift into a visible error.

The server block references `$crawler_block_net`, `$events_scraper`, and
`zone=wp_login` from `/etc/nginx/conf.d/bot-blocking.conf`, deployed by
`extrachill-nginx-bots` above, along with the page-cache and anonymous admission maps and zones. Configure that root-owned target once with:

```ini
REPO_URL=https://github.com/Extra-Chill/extrachill.git
TRUST_REF=refs/heads/main
SOURCE_PATH=deploy/nginx/conf.d/bot-blocking.conf
DEST_PATH=/etc/nginx/conf.d/bot-blocking.conf
DEST_MODE=0644
VALIDATE_CMD=/usr/sbin/nginx -t
RELOAD_CMD=/usr/bin/systemctl reload nginx
PROBE=https://extrachill.com/ 200 extrachill.com:443:127.0.0.1
PROBE=https://extrachill.com/ 200
```

Because Matrix is decommissioned, remove the `/.well-known/matrix/server`
probe from the root-owned `extrachill-nginx` target config before applying.

## Query-string caching (#2361)

A query string does not bypass the page cache by itself. `$page_cache_skip_args`
in `bot-blocking.conf` admits a request when every arg is either:

- **public**, part of the cache key: `past`, `paged`, `artist`, `city`, and the
  data-machine-events calendar filters `scope`, `month`, `date_start`,
  `date_end`, `event_search`, `venue_tier`; or
- **tracking**, dropped from the key: `utm_*`, `fbclid`, `gclid`, `cb`, `_`, `_fcb` (a crawler cache-buster on sitemap URLs).

Everything else goes to PHP uncached. That covers per-user or signed args
(`ec_events_intent*`, `s`, `replytocom`, nonces, `preview`), unknown args,
array args such as `tax_filter[]`, uppercase or percent-encoded names, and a
public arg given twice. A new parameter is therefore uncached until someone adds
it here. The cache key is `$scheme$host` + path + the public arg values in a
fixed order. A URL without public args keeps the old key, so the cache stays
warm across the deploy.

Tracking args are not hidden from PHP. On a cache miss, WordPress sees them, and
helpers that rebuild the current URL (`paginate_links()`, `add_query_arg()` with
no URL) can copy them into links in the cached HTML. That is cosmetic, not a
privacy leak.

## Device-split homepage key (#2375)

The homepage (`/` on any host) renders different HTML for mobile user agents
(Latest Stories thumbnails), so its cache key gets a `#mobile` or `#desktop`
suffix from `$page_cache_device`. The UA rules mirror
`extrachill_cache_device_class()` in extrachill-cache, which also keys the PHP
page cache: tablets and unrecognised UAs are desktop. Every other path keeps its
device-less key. If you change the regex in one place, change it in the other;
`nginx-page-cache-smoke.php` checks that they match.

## Anonymous PHP admission control (#2361, #3288)

A request is anonymous when it is not from this host (`$is_loopback`) and
carries no `wordpress_logged_in_` cookie (`$wp_logged_in`). Logged-in and local
requests have empty anonymous admission keys. All other requests have a
per-IP key and exactly one concurrency lane, selected in this order:

1. **Verified crawler:** the client address after nginx's trusted real-IP
   processing is in the published Googlebot, bingbot, OAI-SearchBot or
   ChatGPT-User ranges. The user agent does not grant access to this lane.
2. **Search referral:** an HTTP(S) referrer from a search or ChatGPT host
   allowlisted in `$search_referrer`, or `utm_source=chatgpt.com`. These hints
   are spoofable, so this lane is small and still subject to the per-IP rate.
3. **Shared:** everything else, including crawlers with addresses missing from
   the snapshot and no referral hint.

| Limit | Value | Over limit |
|---|---|---|
| `anon_php`, per client IP across lanes | 1 r/s, burst 20, nodelay | `429`, `Retry-After: 5` |
| `anon_php_conn`, all lanes combined | 30 concurrent requests | `503`, `Retry-After: 10` |
| `anon_php_shared_conn` | 24 concurrent requests | `503`, `Retry-After: 10` |
| `anon_php_crawler_conn` | 10 concurrent requests | `503`, `Retry-After: 10` |
| `anon_php_referral_conn` | 8 concurrent requests | `503`, `Retry-After: 10` |

The PHP and `/where-to-play` locations use the same lanes. Existing edge blocks
and crawler budgets are unchanged. `/wp-json/` keeps its own `wpjson` per-IP
rate rather than counting against `anon_php` a second time.

**Sizing.** Every anonymous request counts against the total and its own lane.
Shared traffic stops at 24 of the 30, so at least 6 slots are always left for
search, and the search lanes can go above 6 while the site is quiet. The lane
caps add up to more than the total on purpose; the total is what protects the
pool. With `pm.max_children = 40` it leaves 10 workers for logged-in editors,
loopback REST/MCP calls and WP-Cron.

The search caps come from five days of access logs (2026-12-21 to 12-28). With
renders of about 1 second, a cap of 4 would have refused 0.2-1.1% of verified
crawler requests on ordinary days; at 8 it is 0.04% or less. Before changing a
cap, compare peak in-flight anonymous traffic with FPM `active processes`. If
`pm.max_children` changes, keep the total at or below three-quarters of it.

**Refreshing ranges.** From the repository root, run
`python3 deploy/nginx/refresh-search-crawler-ranges.py`. It fetches the four
operator feeds and regenerates the marked IPv4/IPv6 `geo` block in
`conf.d/bot-blocking.conf` only after all four lists validate. Review the diff,
run `nginx-query-cache-admission-smoke.php` (update its sample addresses if a
feed removed them), and commit the result through the normal PR process. No
runtime download or new nginx include is needed. Both the old and
updated site configs use the `anon_php_conn` zone, so the two-step apply is safe.

The per-IP rate allows a person to open a burst of 20 pages at once and then
browse at 1 page a second, well past human pace. At 3 r/s, one crawler IP walking
uncached event pages (about 2 s each) held 3 workers for as long as it ran. Static assets never reach PHP.
One IP can still hold a few workers, and the concurrency cap bounds a fleet that
rotates IPs.

**Limits:**

- `limit_conn` runs before the cache lookup, so when a lane is full, a cache
  hit in that lane is also refused with `503`. `fastcgi_cache_use_stale`
  still serves stale pages when PHP errors or times out on an admitted request.
- The logged-in exemption checks only the cookie name, like the existing
  `wpjson` exemption. A client that forges the cookie skips the limits and the
  cache. A separate, capped FPM pool for anonymous traffic (#2361 part 4) closes
  that gap at the PHP layer.

## Crawlable surface (#2361 part 3)

This directory does not own `robots.txt`. extrachill-seo generates it through
the WordPress `robots_txt` filter (`plugins/extrachill-seo/inc/core/robots-txt.php`),
which already disallows `/*?ec_events_intent_request=`. The `/where-to-play`
`Disallow`, `noindex` and `nofollow` belong to #2358.

## Why this directory exists

`/etc/nginx/sites-available/extrachill` and `/etc/nginx/sites-enabled/extrachill`
on the VPS were separate regular files rather than the conventional symlink, and
had diverged by 1,142 bytes. `sites-enabled` — the one nginx actually serves —
carried the 2026-05-10 abuse mitigation, the Matrix `.well-known` delegation, and
the `/wp-json/` rate limit. `sites-available`, the file anyone would think to
edit, had none of it.

Nothing was wrong with either file. The problem was that the live config existed
only on one disk, where the only way to see what was running was to log in and
look, and where a VPS rebuild would have taken it with it. This file is that
config, committed, so review and deployment act on the same bytes.

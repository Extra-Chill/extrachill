# Cross-Site Routing

The Extra Chill network is one WordPress multisite install with eleven sites (see the table below). Code on one site often needs something another site owns. This document says how to get it.

## Choosing how to reach another site

`switch_to_blog()` changes tables, not code: a plugin active on one site is not loaded anywhere else. Take the first row that fits.

| You need | Use | Runs |
|---|---|---|
| A value the owner can read with a few queries | A function from the owner's [site contract](site-contracts.md), called directly | In this process |
| A value that needs the owner's plugins or is slow to build, shown on a page | An [owner projection](owner-projections.md): `ec_get_owner_projection()` | A stored copy, built in the owner's cron |
| An action on another site, or an answer that must come from its running code | `ec_cross_site_rest_request()` | In this process when the route is loaded here, otherwise as an HTTP request to the owner |

HTTP to another site starts a second PHP worker while the first one waits, so page rendering does not use it for reads. It stays for work that is only correct when the owner's own hooks run:

- **Money.** Events and Shop use `ec_cross_site_rest_request_http()` for checkout, refunds, payouts and seller authority, so the owner checks authority itself.
- **Writing content on another site.** Studio saves posts and media to the main site with `target_runtime`, so the main site's editorial and media hooks run.
- **Running any ability by name.** The MCP server and the REST route-affinity middleware send a request to whichever site owns it. MCP search and remote input-schema lookup read [published site catalogs](site-contracts.md#site-ability-publication) instead.
- **Rare or cached reads**, such as a link page's shows for a venue. Move one to a contract or projection when it starts showing up in the access log.

## The site-key vocabulary

Every mechanism below speaks the same site keys, defined once in `inc/core/blog-ids.php`:

| Site key | Domain | Blog ID |
|---|---|---|
| `main` | extrachill.com | 1 |
| `community` | community.extrachill.com | 2 |
| `shop` | shop.extrachill.com | 3 |
| `artist` | artist.extrachill.com | 4 |
| `events` | events.extrachill.com | 7 |
| `newsletter` | newsletter.extrachill.com | 9 |
| `docs` | docs.extrachill.com | 10 |
| `wire` | wire.extrachill.com | 11 |
| `studio` | studio.extrachill.com | 12 |
| `link_pages` | extrachill.link | 13 |
| `auth` | auth.extrachill.com | 14 |

See `docs/blog-id-helpers.md` for the full helper reference (`ec_get_blog_id()`, `ec_get_site_url()`, `ec_get_blog_slug_by_id()`). One additional helper matters specifically for routing: `ec_get_all_site_ids()` returns every active blog ID from `get_sites()` dynamically, not just the ones with a known site key — useful for "touch every site" operations, but note that a site without an entry in `ec_get_blog_ids()` has no site key to route to or attribute ownership to.

## Finding the owner and sending the request

| Mechanism | Answers | Input | Cost |
|---|---|---|---|
| `ec_get_route_site_affinity()` | Which site owns this REST route? | A route path prefix | In-memory map from site contracts |
| `ec_get_ability_site_affinity()` / `ec_get_network_abilities()` | Which site owns this ability? | An ability name | One stored list per site, published from that site's own bootstrap |
| `ExtraChillNetwork\Editor\BlogResolver::resolve()` | Which blog does *this specific ability call* target? | Caller-supplied `blog_id` in ability input | Free — trusts the caller |
| `ec_cross_site_rest_request()` | How do I actually get there? | A resolved site key | In-process (cheap) or HTTP loopback (an extra FPM worker) |
| The site-key registry (`ec_get_blog_ids()`, `ec_get_site_url()`, `ec_get_all_site_ids()`, `ec_get_blog_slug_by_id()`) | What blog ID / URL / slug corresponds to a site key? | A site key or blog ID | Free — static map or one `get_sites()` call |

The first two answer **"where"**; `BlogResolver` answers **"where, because I was told"**; the dispatcher answers **"how"**; the registry is the shared vocabulary all four others speak. A consumer resolving affinity always ends by calling the dispatcher — affinity resolution and dispatch are deliberately separate concerns.

### 1. Route affinity — `ec_get_route_site_affinity()`

```php
ec_get_route_site_affinity( '/extrachill/v1/events/upcoming' ); // => 'events'
```

Route prefixes live in [site contracts](site-contracts.md). `extrachill-api`'s route-affinity middleware (`inc/middleware/route-affinity.php`) checks the longest matching prefix on `rest_pre_dispatch` and forwards when the current site doesn't match. The bare `/extrachill/v1/artists` collection is still forwarded by the middleware's exact-path exception; historically the prefix resolver itself returns `null` for it.

Use this when you're routing an **incoming REST request** by its path and the route family is entirely owned by one site.

### 2. Ability affinity — `ec_get_ability_site_affinity()` / `ec_get_network_abilities()`

```php
ec_get_ability_site_affinity( 'extrachill/add-venue' ); // => 'events'
ec_get_ability_site_affinity( 'extrachill/get-user-profile' ); // => null (local, or ambiguous)
```

Ability names do not partition by prefix. Each site publishes the REST-visible names from its own WordPress bootstrap. Ownership reads use only those [publications](site-contracts.md#ownership-declarations), not HTTP.

Three outcomes, all explicit rather than guessed:

- **Registered locally** → `null`. No affinity needed; call the ability directly.
- **Registered on exactly one other (known) site** → that site's key.
- **Not published, or published by more than one site** → `null`. If ownership is ambiguous, use `ec_get_network_ability_owner_index()` to see the candidates and select a site explicitly.

Use this when a consumer needs to invoke an ability by name and doesn't already know which site owns it — the case `BlogResolver` explicitly does not cover (below).

### 3. Explicit target — `BlogResolver::resolve()`

```php
$blog_id = \ExtraChillNetwork\Editor\BlogResolver::resolve( $input, $default_blog_id );
```

Every editor ability across the network accepts an optional `blog_id` in its input. `BlogResolver::resolve()` reads it, falling back to a caller-supplied default or the current blog. This is **not discovery** — it only works when the caller already knows the target, e.g. an editor UI operating on a post it already knows lives on `community`. It answers a narrower question than ability affinity: "where does *this specific call* go," not "where does *this ability generally live*." Ability affinity exists precisely because most cross-site consumers (the network-wide MCP endpoint that motivated this document, for one) don't have that input to read.

### 4. The dispatcher — `ec_cross_site_rest_request()`

```php
ec_cross_site_rest_request( 'events', 'POST', '/wp-abilities/v1/abilities/extrachill/add-venue/run', array( 'body' => $params ) );
```

Once a site key is resolved (by any of the three mechanisms above, or known ahead of time), this is the only way to actually get there. It never resolves affinity itself — it only executes. See "Dispatch: in-process vs. HTTP loopback" and "Identity preservation" below for how it works and why both paths preserve the calling user.

### 5. The site-key registry

`ec_get_blog_ids()`, `ec_get_site_url()`, `ec_get_blog_slug_by_id()`, and `ec_get_all_site_ids()` are the vocabulary every other mechanism speaks — a site key in, a blog ID/URL/slug out (or the reverse). See `docs/blog-id-helpers.md` for the complete reference. The one routing-specific note: `ec_get_all_site_ids()` is the only one of these that reflects sites *without* a known site key (e.g. immediately after a new site is created but before a deploy adds its slug to `ec_get_blog_ids()`) — every other helper, and both affinity mechanisms, silently skip a site they can't name.

## Public MCP discovery

On `extrachill.com` and `extrachill.link`, `GET /.well-known/mcp` and `GET /.well-known/mcp.json` return the same JSON server card. `HEAD` on either path returns the same status and headers without the body. Front-end responses also advertise the connection guide with `Link: <https://extrachill.com/mcp/>; rel="mcp"`, including on `HEAD /`.

Use the card's `endpoint` for Streamable HTTP and `authorization.protected_resource_metadata` for OAuth discovery. Both point to `auth.extrachill.com`; the protected resource is `https://auth.extrachill.com`, not the main site. The `/mcp/` URL on `extrachill.com` is the connection guide and a friendly transport alias: POST, DELETE, and GET with `Accept: text/event-stream` still receive a 307 to the canonical auth endpoint.

### OAuth protected-resource metadata

Every site serves its own `/.well-known/oauth-protected-resource` (wp-native-auth). `extrachill-network` filters each one so `authorization_servers` is always auth (`https://auth.extrachill.com`). Auth issues every network token, and bearer auth accepts those tokens on every site.

`resource` intentionally stays the site serving the document, e.g. `https://extrachill.com` on the main host. RFC 9728 section 3.3 requires clients to reject metadata whose `resource` does not match the URL it was fetched from, so naming auth there would break strict clients. MCP clients that follow the server card or the endpoint's `WWW-Authenticate` challenge receive auth's document, where resource and authorization server match.

## Dispatch: in-process vs. HTTP loopback

`ec_cross_site_rest_request()` has two transports:

- **In-process (default).** `switch_to_blog( $target )` then `rest_do_request()`. Zero HTTP overhead, no extra FPM worker. Correct for any route or ability whose handler depends only on **network-activated** plugins and blog-scoped options/queries — which is most of `extrachill/v1`.
- **HTTP loopback.** `wp_remote_request()` to `https://127.0.0.1` with the target's `Host` header, which spins up a fresh PHP-FPM worker that bootstraps the target site's **entire** plugin stack independently.

The reason both exist: `switch_to_blog()` changes the database/options context but does **not** load a target site's per-site-activated plugins into the current PHP process — those plugins' `init`/`rest_api_init` hooks already ran (or didn't) once, when this process first bootstrapped. A route or ability registered only by a per-site plugin (e.g. `extrachill-events`, active only on `events`) is simply not defined in any other site's process, no matter how many times you `switch_to_blog()` into it.

Loopback is selected:

- **Automatically**, when the in-process attempt returns `rest_no_route` (the target route genuinely doesn't exist in this process — a missing route is loud, so the automatic fallback is safe).
- **Automatically**, for the `/wp-abilities/v1/abilities/{name}/run` shape specifically, when `wp_has_ability()` is false locally — this avoids the abilities registry logging a "not found" notice before falling through to the correct 404, and skips straight to the site that actually has it.
- **Explicitly**, via the `target_runtime` request argument or the `ec_cross_site_use_http_loopback` filter, when in-process dispatch could succeed with the wrong result. Studio uses `target_runtime` for core post and attachment writes so the main site's editorial and media hooks run. When already on the destination, `target_runtime` alone does not force loopback.

Studio's media relay sends validated upload bytes through `raw_body` with `Content-Type` and `Content-Disposition` headers. `rest_response` opts into a success envelope containing `data`, `status`, and `headers` instead of just the response body. Over HTTP only REST pagination and resource location headers are kept. Errors still return `WP_Error`.

Loopback costs an extra FPM worker per call. Force it only when the handler's *correctness*, not just its existence, depends on the target's own bootstrap.

## Identity preservation

Both transports exist specifically so that **per-user permission scoping keeps working across a cross-site hop** — a request forwarded from `community` to `events` still runs as the same user, with the same capabilities, on the target site.

- **In-process**: `ec_cross_site_rest_request_in_process()` captures `get_current_user_id()` *before* calling `switch_to_blog()`, calls `wp_set_current_user()` for the desired user inside the target blog context (capability checks need the user record loaded against the target site's roles), dispatches, then restores the original user *and* blog in a `finally` block — regardless of whether the dispatched request errored.
- **HTTP loopback**: the caller signs the user ID into `X-EC-Internal-*` headers with `ec_cross_site_build_auth_headers()`. The target accepts them once, from localhost only, in `ec_cross_site_authenticate_internal_request()`. See [internal loopback user authentication](internal-loopback-auth.md).

Either way, the target site's permission callbacks see the real calling user, not an anonymous or service identity — which is what makes it safe for a route or ability to apply its normal `current_user_can()` checks regardless of which site the request originated on. (Service assertions, documented separately in `docs/service-assertions.md`, are the deliberate exception: they authorize one exact machine-to-machine operation *without* a user identity, for cases where impersonating a user would be wrong.)

## Registering new affinity

Add REST prefixes to the owning site's `routes` declaration. Abilities need no manual ownership entry: register them on their owner and mark them `show_in_rest` where appropriate. Once a site key is resolved, dispatch through the existing transport:

```php
$site_key = ec_get_ability_site_affinity( 'extrachill/add-venue' );
if ( $site_key ) {
	$result = ec_cross_site_rest_request(
		$site_key,
		'POST',
		'/wp-abilities/v1/abilities/extrachill/add-venue/run',
		array( 'body' => $params )
	);
}
```

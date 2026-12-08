# Short Links (managed QR codes)

Short Links are team-owned `extrachill.link/q/<code>` short URLs whose destination stays editable after the link is printed or shared. Every short link has a QR version, so a QR code is one way to share it, not the feature itself. Hits are counted as fan reach over the last 90 days. The storage and API keep their original names: the `ec_qr_code` post type, the `extrachill/*-managed-qr-code` abilities, the `qr_*` error codes, and the `/q/` path. Existing codes resolve unchanged.

The public QR generator block at `/qr-code-generator` includes a team-grouped “Short Links” panel. `?view=mine` opens it directly; anonymous visitors receive join/login links with a return URL. Active team members can create, rename, retarget, copy, download and delete codes. The static generator remains available to everyone. Scan counts are presented as fan reach over the last 90 days, not lifetime analytics.

## Short Links panel

`plugins/extrachill-content-blocks/src/blocks/qr-code-generator/managed.tsx` lists each team's short links with label, short URL (with copy), destination, stats, and edit/delete actions.

- **QR downloads:** plain, logo, and art PNGs come from `extrachill/generate-qr-code`, run as a read-only core ability (`GET /wp-abilities/v1/abilities/extrachill/generate-qr-code/run?input[...]`). Every variant starts from the record's `qr_input.url`, used verbatim (it may carry `?src=qr`). Plain sends `{url}`; logo sends `{url, logo: record.logo ?? 'default'}`; art sends `{url, style: 'art', image, dot?, strength?}` from `record.art`. Files are named after the code: `<code>.png`, `<code>-logo.png`, `<code>-art.png`.
- **Art photos:** "Art QR" appears only when `record.art.image` is set. Otherwise the row offers "Add an art photo", which opens the edit form with an art photo field and sends `art_image`. The offer is hidden only when the team's `teams[].art_photos` is `false`. The backend doesn't gate art today, so if the field is missing the offer is shown.
- **Stats:** shows `qr_scans` and `link_clicks` when present, and otherwise falls back to `scans` (the total), labelled "last 90 days".
- **Custom slugs:** the create form shows an optional custom slug field only when the selected team's `teams[].custom_slugs` is `true`, and sends it as `slug`. The errors `qr_invalid_slug`, `qr_slug_taken`, and `qr_custom_slug_supporters` show inline as `.notice-error`. Teams without the flag see a short supporter upsell instead.

All newer fields are read defensively, so the panel works whatever order the backend changes land in.

## Storage and authorization

`ec_qr_code` posts exist only on `ec_get_blog_id( 'link_pages' )`. Public access and the admin post editor are disabled. Post author is the creator, not the owner. `team_type`, `team_id`, and `destination` post meta store ownership and the HTTP(S) destination; the post title stores the label. The random 12-character slug is immutable through the abilities.

Every operation checks current active membership through `TeamMembershipRepository`, or permits a network admin. Listing returns codes across all active memberships, with team fields for grouping. Network admins can operate on any known code; listing still enumerates their active memberships. Creates are serialized with the existing advisory-lock helper and limited to 10 published codes per team (`EC_MANAGED_QR_FREE_QUOTA`). A team with any active member who is an Extra Chill supporter (`ec_is_supporter()`) is unlimited. Override with the `ec_managed_qr_team_quota( $quota, $team_type, $team_id )` filter, where 0 means unlimited. The quota only limits creation: codes over the cap stay editable. Trashing frees quota. `list` returns per-team `quota` / `used` / `unlimited`.

## Transport

Authenticated core abilities, deliberately `show_in_rest: true`:

- `extrachill/create-managed-qr-code`: `team_type`, `team_id`, `destination`, optional `label`.
- `extrachill/list-managed-qr-code`: empty input; returns `items`.
- `extrachill/update-managed-qr-code`: `id`, optional `destination` and/or `label`.
- `extrachill/delete-managed-qr-code`: `id`; trashes the post.
- `extrachill/get-stats-managed-qr-code`: `id`; returns the authorized record including `scans` (total), `qr_scans` and `link_clicks`.

Use core `/wp-abilities/v1/abilities/<name>/run` with the normal authenticated REST nonce. No feature-owned REST namespace or main-site storage is introduced. Returned records include `short_url` and `qr_input`; pass `qr_input` to existing `extrachill/generate-qr-code` to obtain a PNG. An optional `logo` (attachment ID, image URL, or `"default"`) is stored as post meta and forwarded in `qr_input`, so partner logos render centered on managed codes. An optional `art_image` (attachment ID or image URL), with optional `art_dot` and `art_strength`, switches `qr_input` to the generator's halftone `style: "art"` (`image`, `dot`, `strength`), replacing the logo. Managed short links (extrachill.link) produce low-density codes, so they render far cleaner art QRs than long destination URLs.

## Custom short link slugs

`extrachill/create-managed-qr-code` accepts an optional `slug` (`extrachill.link/q/gardner2027`). Without it the code stays a random 12-character hex string. The slug is trimmed and lowercased, then must be 3–40 characters of `a-z`, `0-9` and single inner hyphens, and not a reserved word (`q`, `admin`, `api`, `login`, `wp-admin`, `extrachill`, `qr`, `link`, … — extend with the `ec_managed_qr_reserved_slugs` filter). Invalid input returns `qr_invalid_slug` (400).

Custom slugs are a supporter perk: allowed when `ec_managed_qr_team_custom_slugs( $allowed, $team_type, $team_id )` returns true, defaulting to `ec_managed_qr_team_has_supporter()`; otherwise `qr_custom_slug_supporters` (403). `list` exposes `custom_slugs` on each `teams[]` entry so the UI can show or hide the field.

A slug held by any `ec_qr_code` post in any status, trash included (core's `__trashed` suffix and `_wp_desired_post_slug` are both checked), is taken: `qr_slug_taken` (409). The check runs inside the create lock, and after insert the stored `post_name` must equal the requested slug; a silently suffixed slug is deleted and rejected instead of returning a different URL. Random codes retry on collision. Slugs are immutable: `update` with a `slug` other than the current code returns `qr_slug_immutable` (400). `/q/<code>` lowercases the requested code, so hand-typed `Gardner2027` resolves.

## Resolution and analytics

The existing public runtime's special-route filter resolves `/q/<code>` to a non-cacheable 302. Missing, trashed, or invalid destinations fall back to the link-pages home URL. No management UI is served on that host.

Scans use Analytics' existing link-page click writer and daily table, keyed by QR post ID and immutable short URL. No new table or post-meta counter. `scans` sums retained daily rows (currently 90 days), not lifetime scans. QR IDs occupy the same storage-site posts namespace as link-page IDs and cannot collide with a link-page post. Counts are stable through destination and label changes. The later team analytics UI can group QR records using their team fields. Analytics must be active for recording/reporting; redirects remain available if it is not.

### Source attribution: QR scans vs link clicks

Codes created from this change on get `src_attribution` = `1` post meta at create. For those codes, `qr_input.url` is `short_url` plus `?src=qr`, so printed QRs identify themselves, while `short_url` stays clean (`…/q/<code>`) for sharing as a plain Short Link. The route reads `src` with `sanitize_key( wp_unslash( $_GET['src'] ) )`: `?src=qr` logs `QR scan`; no `src` or any other value logs `Link click`. The redirect target, 302 status and `nocache_headers()` don't change, and `src` is never forwarded to the destination. Analytics always records the clean `short_url` as `link_url`.

Legacy codes (no `src_attribution` meta, e.g. live post 13763 / `78fb35cdefdd`) were printed without `?src`, so every hit keeps logging `QR scan` and their `qr_input.url` stays the clean short URL. No migration.

Records and `get-stats` return `qr_scans` and `link_clicks` (`SUM(click_count)` grouped by `link_text` for the QR post ID, same 90-day retention), plus `scans`, which stays the total of all rows (`scans == qr_scans + link_clicks` for labelled hits) so existing consumers keep working.

## Tests

UI tests: run `node --test tests/qr-code-generator.test.js` from `plugins/extrachill-content-blocks`. They cover the static generator, onboarding states, team grouping, core ability mutations, confirmation and errors.

Run `php tests/managed-qr-codes-smoke.php`, `php tests/managed-qr-src-attribution-smoke.php` (source attribution, stats split, legacy behaviour), `php tests/managed-qr-custom-slugs-smoke.php` (custom slugs: validation, uniqueness including trash, supporter gate, immutability, legacy `78fb35cdefdd` compatibility) and `php tests/short-links-naming-smoke.php` (Short Links labels, descriptions and stable ability names), or `composer test` from `tools/`. The standalone smoke exits nonzero on failure and covers the issue's backend gate plus cross-blog isolation, list visibility, anonymous access, trash fallback and core ability registration. It stubs WordPress, membership persistence and the analytics writer; real WordPress/database integration is not claimed.

# Extra Chill Link Pages abilities

Extra Chill Link Pages registers 19 abilities, all in the core `site` category:

- two for the editor: configuration and unsaved draft rendering;
- ten that list, manage or set up tabs and feed sections;
- two that list and switch one-switch sections, such as Upcoming Shows, which every page owner can use;
- five that manage team-owned QR codes (`ec_qr_code` posts on the Link Pages storage site).

## Editor

### `extrachill/get-link-page-editor-configuration`

- **Purpose:** Returns the Link Page editor configuration for the current user: the owner adapter, editable identities, adapter scripts and optional exit `links`. The `/edit` shell uses it to mount the editor.
- **Input:** `link_page_id` (integer, optional, default 0).
- **Output:** a free-form object (`additionalProperties: true`).
  - The configuration comes from the `ec_link_page_editor_configuration` filter, which Artist Platform answers in `plugins/extrachill-artist-platform/inc/link-pages/editor-adapter.php`.
  - The ability keeps only `scripts` entries that have a valid http(s) `src`. It then adds `apiRoot` (the current `rest_url()`) and `available: true`.
  - It returns `{ available: false }` when no filter supplies both `adapter` and `identities`.
  - Link Pages adds `sourceSections` for every owner: the editor descriptors (`id`, `label`, `icon`, `description`, `feed_schema`) of the registered feed sources that need nothing typed (see [One-switch sections](#one-switch-sections)). It adds `pageLayout` (tab presets and every feed source) only when the `link_page_tabs` gate allows the viewer.
- **Permission:** `is_user_logged_in`. The ability does no page-level check itself. Which pages a user can edit is decided by the owner adapter answering the filter.
- **Exposure:** `show_in_rest` false. REST: `GET /wp-json/extrachill/v1/link-pages/editor-configuration` (`plugins/extrachill-api/inc/routes/link-pages/editor-configuration.php`; see [route docs](../../extrachill-api/docs/routes/link-pages/editor-configuration.md)). No `wp extrachill` command found. See the [README](../README.md) "Editor configuration: exit links" section for the `links` contract.

### `extrachill/render-link-page-draft`

- **Input:** `link_page_id` (canonical page ID), `draft` (the editor save document containing `identity`, `page`, and `socials`), and `dirty_areas` (the areas to apply over saved data). An empty `dirty_areas` list previews the saved page.
- **Output:** `{ html }`, a document rendered with the public template, styles, and fonts. The editor displays it in a sandboxed iframe without public scripts, tracking, redirects, or live form submissions.
- **Permission:** The caller must be logged in and authorized for the page's `save` operation by its owner provider. The ability does not invoke the save callback or allocate persistent link IDs.
- **Exposure:** `show_in_rest` false. The editor uses `POST /wp-json/extrachill/v1/link-pages/editor-preview` through the existing authenticated `wp.apiFetch` transport.

## Tabs and feed sections

All ten abilities share these rules:

- **Input:** `link_page_id` (required integer ≥ 1), the canonical Link Page post ID. Additional inputs are listed below. Use the stable IDs returned by the list ability, not tab slugs or labels.
- **Gate:** The Users feature gate must allow `link_page_tabs` for the caller (the feature declares a `team` ceiling: admins and the Extra Chill team can author tabs). If the gate is unavailable or denies access, the ability returns `link_page_tabs_unavailable` (403). The gate controls layout authoring, including these abilities, not public viewing: anyone can view saved tabs, tab URLs, and feed sections on a published Link Page. Turning a one-switch section on or off is not layout authoring and skips this gate (see [One-switch sections](#one-switch-sections)).
- **Permission:** The page's owner operation provider must authorize `read` for listing or `save` for mutations. The feature gate does not grant page access on its own.
- **Exposure:** `show_in_rest` is true for all ten. Only the list ability is marked read-only.
- **Output:** The current layout, `{ tabs, sections }`, after the operation succeeds. Tabs include `id`, `label`, `slug`, and `section_ids`; editable sections include `id` and, where present, `section_title`, `type`, and `source_config`. Feed sections also include a read-only `source_status` list aligned with `source_config.sources`: `null` for sources without status, otherwise `{ state, fetched_at, item_count, title, error }` where `state` is `pending`, `ok`, or `error`. Status reads stored ingestion state only; it never fetches.
- **Editor state:** The output also carries `hidden_tab_ids`. The list and set-up abilities also return `presets`; other abilities leave it out because it asks every preset source.
  - `hidden_tab_ids` lists tabs the public page leaves out of its tab bar because every section on them is managed (not manual) and has nothing to show. A tab with no sections is never hidden. A hidden tab's URL redirects (302) to the page URL. If the default tab is hidden, the page opens on the first tab that has something to show. The editor marks such tabs "Hidden until it has something to show".
  - `presets` maps each feed preset (`shows`, `feed`, `news`, `shop`) to `{ count, summary, addable, action? }`. `count` is how many items its sources have for the page owner, capped at 10. `summary` is a short phrase such as `3 upcoming` or `no products yet`. `addable` is true when every section of the preset has items and none of its source types is on the page yet. `action` (`{ url, label }`, only when `count` is 0) points at the place that fills the preset: for artist pages, Shop links to the seller's shop manager and Shows to Manage Artist. Plugins can add actions with the `ec_link_page_preset_action` filter (`$action, $preset, $owner_reference`).

For feed abilities, `source_config` accepts `limit` (integer 1–25, default 10) and `sources` (an ordered list of up to 10 entries, default empty). Each entry requires a registered `type` and accepts the fields defined by that source. Each source declares its order when it registers (`order` of `newest`, the default, or `upcoming`). Sections with `newest` sources list items newest first. Sections with `upcoming` sources, such as `shows`, list items soonest first and drop items dated before today when the page renders. Each show is a single card that links to the Extra Chill event page, which carries the ticket and RSVP actions. The card shows the date and a subtitle chosen by owner type: artist and promoter pages show the venue, and venue pages show the start time and lineup (artists already named by the title are left out). A section can't mix the two orders: saving one returns `mixed_link_page_feed_order` (400). The `rss` source requires an absolute HTTP(S) `url` and accepts an optional `label` (up to 100 characters) that is shown when items span more than one source; without it, the feed host (without `www.`) is used. The `rss` source's `url` may be a site address or a feed URL. When an add or update feed ability saves a new or changed `rss` URL, it fetches that URL once. If the URL is a web page rather than a feed, the ability finds the page's `<link rel="alternate">` RSS or Atom feed, stores the feed in `url` and the pasted address in `site_url`. A page that advertises no feed returns `link_page_feed_not_found` (400) with a message naming the services that work (Substack, WordPress, Medium, Ghost, YouTube). Addresses on hosts known to have no feed, such as `bandcamp.com` and its subdomains, return `link_page_feed_host_unsupported` (400) without fetching (filter: `ec_link_page_feedless_hosts`). Omitted Extra Chill coverage filters are resolved from the page owner on save: artist pages keep using the artist binding, and other post owners get `author_id` set to the owner post's author (filter: `ec_link_page_owner_author_id`). Pages never fetch a feed while rendering. Saving a section registers each `rss` source for background ingestion and removing a source unregisters it. An hourly job fetches each feed (through Data Machine's `HttpClient` when available, retrying with a browser user agent after a 403), parses RSS or Atom, and stores up to 25 items per source, deduplicated by GUID and then URL. Images come from feed media (`media:content`, `media:thumbnail`, an image enclosure, or the first `<img>`). When the feed has none, the job reads the item page's `og:image` once at ingestion time and stores it with the item. The job then downloads each item image once (same URL validation as feeds, 5 MB cap, at most 10 downloads per page per run), crops it to a 160px square with core's image editor, and stores it under the storage site's uploads in `link-page-feed-thumbs/<link page ID>/`, named by a hash of the source image URL. Cards render that local thumbnail; later polls reuse it, and files no longer referenced by a stored item are deleted. If the download or resize fails, the item is stored without an image and the failure time and attempt count are recorded; later polls retry it after about 1 hour, 6 hours, then 24 hours, within the same 10-download budget, and stop after 4 failed attempts until the feed names a different image. Disable with the `ec_link_page_feed_local_thumbnails` filter.

### `extrachill/list-link-page-tabs`

- **Purpose:** Lists ordered tabs, editable sections, and the effective `default_tab_id`. A missing or stale selection falls back to the first tab, or `null` if there are no tabs.
- **Input:** No additional fields.
- **Permission:** Owner-provider `read`, subject to the shared gate.

### `extrachill/create-link-page-tab`

- **Purpose:** Appends a tab with a unique slug derived from its label. Assigning a section moves it from any previous tab.
- **Input:** `label` (required non-empty string, up to 100 characters); `section_ids` (optional ordered list of up to 100 unique existing section IDs, default empty).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/update-link-page-tab`

- **Purpose:** Renames a tab and/or replaces its section assignments. Renaming regenerates the slug. Assigned sections move from their previous tabs; unassigned sections appear on the first tab.
- **Input:** `tab_id` (required); `label` and `section_ids` (optional, same constraints as for creation). Omit a field to leave it unchanged.
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/set-link-page-default-tab`

- **Purpose:** Changes which tab opens at the bare page URL without moving tabs or sections. The default tab's slug URL permanently redirects to the bare URL.
- **Input:** `tab_id` (required, an existing tab ID from `list-link-page-tabs`).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/reorder-link-page-tabs`

- **Purpose:** Changes display order without changing an explicit default. Unassigned sections appear on the first tab.
- **Input:** `tab_ids` (required ordered list of all current tab IDs, each exactly once, up to 20).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/delete-link-page-tab`

- **Purpose:** Removes a tab without deleting its sections. Removing the default clears the selection and falls back to the first remaining tab.
- **Input:** `tab_id` (required).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/apply-link-page-tab-preset`

- **Purpose:** Appends an editable tab from a preset. `links` assigns unclaimed manual sections; `shows` adds a shows feed; `news` adds an Extra Chill coverage feed; `feed` adds two feed sections to one tab: Shows, then News (Extra Chill coverage); `shop` adds a products feed (registered by Extra Chill Shop).
- **Input:** `preset` (required: `links`, `shows`, `feed`, `news`, or `shop`).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/add-link-page-feed-section`

- **Purpose:** Adds a feed section and optionally assigns it to a tab. Without an assignment, it appears on the first tab if the page has tabs.
- **Input:** `tab_id` (optional); `section_title` (optional string, up to 200 characters, default empty); `source_config` (optional, defaults as described above).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/update-link-page-feed-section`

- **Purpose:** Changes a feed section's title and/or replaces its source configuration. A supplied `source_config` replaces the entire configuration rather than merging with it.
- **Input:** `section_id` (required, must identify a feed section); `section_title` and `source_config` (optional, same constraints as for creation).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/remove-link-page-feed-section`

- **Purpose:** Deletes a feed section and its source configuration. The layout drops the deleted section from any tab that referenced it.
- **Input:** `section_id` (required, must identify a feed section).
- **Permission:** Owner-provider `save`, subject to the shared gate.

### `extrachill/setup-link-page-layout`

- **Purpose:** Builds tabs from what the platform already has for the page owner. This is the "Set up my page" button in the editor's Layout panel, and the same builder runs when a page is first claimed.
  - It makes sure the page has a tab (`Links`, when there are none).
  - For each feed preset, it asks the preset's sources for a few items for the owner (RSS reads stored items only). It adds the preset's tab only when every section would show something, so an empty tab is never created.
  - It's safe to run again. A preset is skipped when any of its source types is already used by a feed section on the page. Matching is by source type, not label, so the owner's own tabs are never duplicated, renamed, reordered or removed. Nothing is saved when nothing would change.
- **Input:** No additional fields.
- **Permission:** Owner-provider `save`, subject to the shared gate.

## One-switch sections

A one-switch section is a feed section built from a registered section source that asks the owner for nothing: every required field in its `feed_schema` is resolved by the platform (`ui: auto` or `hidden`). Today that is `shows` (Upcoming Shows from the Events calendar), `products` (Shop) and `extra_chill_coverage`. `rss` needs a typed URL, so it stays in the Layout builder. The list comes from `ec_link_page_toggle_sources()`, a filter over the same registry the Layout builder reads; a newly registered source that needs no input appears automatically.

Both abilities take `link_page_id` (required integer ≥ 1) and are allowed by the page's owner operation provider alone (`read` for listing, `save` for switching). There is no feature gate: they are free for every owner, including artist and venue pages. `show_in_rest` is true for both; the editor's Links tab shows them as switches under "Show automatically". Output for both is `{ sources: [ { id, enabled, count? } ] }`, in registry order: `enabled` is true when any feed section on the page reads the source. Listing reads stored sections only, so opening the editor never calls another site. When the set ability turns a source on, that source's entry also carries `count`: how many items it has for the page owner now, capped at 10.

Storage does not change: a switched-on source is an ordinary feed section (`type: feed`, `source_config.sources: [ { type } ]`) rendered by the same template as Layout-built sections. `ec_save_link_page_persistence()` accepts `edit_feeds` from callers without the `link_page_tabs` gate only when every feed section the save adds, removes or changes reads one-switch sources alone (`ec_link_page_feed_change_is_toggle_only()`); anything else still returns `link_page_tabs_unavailable` (403).

### `extrachill/list-link-page-source-sections`

- **Purpose:** Lists the one-switch sections for the page and whether each is on. Read-only; it reads stored sections only and never calls another site.
- **Input:** `link_page_id`.

### `extrachill/set-link-page-source-section`

- **Purpose:** Turns one section on or off and saves at once, under the page lock, then purges the page cache.
  - On: appends one feed section titled with the source's display label (for example "Upcoming Shows") after the existing sections, unless a feed section already reads the source. Before the lock is taken, `ui: auto` fields are resolved from the owner and the source's `connect` callback runs. For `shows` on an artist page, `connect` asks the Events `extrachill-events/events-by-artist` adapter to resolve the artist once, which creates the Events artist mapping if it is missing; the read-only renderer never creates it, so without this the section stayed empty until someone opened the artist profile. A failed lookup never blocks the switch. The response counts the source's items. No tab is created; on a page with tabs the section appears on the first tab.
  - Off: removes the source from every feed section and deletes sections left with no source.
  - Manual sections, tabs and other feed sections are left as they are. Switching to the current state saves nothing.
- **Input:** `link_page_id`; `source` (required, a source ID from the list ability); `enabled` (required boolean). Any other source returns `invalid_link_page_source_section` (400).

## Managed QR codes

All five QR abilities are registered in one loop in `inc/managed-qr/codes.php`. Names are built as `extrachill/` + `<operation>` + `-managed-qr-code`, where the operation is `create`, `list`, `update`, `delete` or `get-stats`.

The five abilities share one input schema. Every field is optional at the schema level, and each operation reads only some of them:

- `id` (integer ≥ 1)
- `team_type` (`artist` | `venue` | `promoter`)
- `team_id` (integer ≥ 1)
- `label` (string ≤ 200)
- `destination` (string ≤ 2000)
- `logo` (integer | string | boolean | null): optional center logo for the generated PNG, e.g. a partner logo. A media attachment ID, an http(s) image URL, or `true`/`"default"` for the Extra Chill mark; empty/null clears it. Used by `create` and `update` only.

The output schema is free-form. Rules that apply to all five:

- **Permission:** `is_user_logged_in`. Each execute callback then switches to the Link Pages storage blog. Every operation except `list` requires an active membership on the owning team (`TeamMembershipRepository`) or a super admin. Failure returns `qr_forbidden` (403).
- **Exposure:** `show_in_rest` true, so the abilities can be run at `/wp-abilities/v1/abilities/<name>/run`. The QR Code Generator block's "Short Links" panel calls them (`plugins/extrachill-content-blocks/src/blocks/qr-code-generator/managed.tsx`). No `extrachill-api` route or `wp extrachill` command found.
- **Record shape:** returned records are `{ id, label, code, short_url, destination, logo, art, qr_input, team_type, team_id, scans }`. `short_url` is `<link_pages site>/q/<code>`. `logo` is the stored center logo or null. `art` is `{ image, dot, strength }` (dot/strength null when unset) when an art photo is stored, else null; create/update accept `art_image` (attachment ID or image URL; empty clears), `art_dot`, and `art_strength` (numbers; empty clears). `qr_input` is ready-made input for `extrachill/generate-qr-code`: `{ url: short_url }`, plus `logo` when set, or, when an art photo is set, `style: "art"`, `image`, and any stored `dot`/`strength` instead of the logo (the generator lets art win over logo). The generator resolves the logo/photo safely and falls back to the plain QR if it cannot, or if the art render does not decode. Short extrachill.link URLs give low-density codes, which make much cleaner art QRs than long URLs. `scans` is the sum of retained daily rows in the Analytics link-page clicks table, which covers about 90 days.
- **Common errors:**
  - `qr_storage_unavailable`: no Link Pages storage blog.
  - `qr_not_found` (404): the code is missing, not a published QR post, or not readable.
  - `qr_invalid_url` (400): the destination is not a full http(s) URL.
  - `qr_invalid_logo` (400): `logo` is not an attachment ID, http(s) URL, or `"default"`.
  - `qr_invalid_art` (400): `art_image` is not an attachment ID or http(s) URL, or `art_dot`/`art_strength` is not numeric.

The full design is in [managed-qr-codes.md](managed-qr-codes.md).

### `extrachill/create-managed-qr-code`

- **Purpose:** Creates a QR code for a team.
- **Input:**
  - `team_type` and `team_id` (required in practice).
  - `destination` (required, must be a full http(s) URL).
  - `label` (optional).
  - `logo` (optional).
- **Output:** the new record.
  - `qr_quota` (409) when the team has reached its quota. The error data includes `quota`, `used` and `unlimited`.
  - `qr_create_failed` when the new post cannot be read back.
- **Permission/Exposure:** see the shared rules above.
- **Side effects:**
  - Inserts an `ec_qr_code` post with a random 12-character hex slug, meta `team_type`, `team_id` and `destination`, and the label as post title.
  - Runs under the Link Pages advisory lock so parallel creates cannot exceed the quota.
  - The quota is 10 published codes per team by default. Teams with a supporter member have no limit. The `ec_managed_qr_team_quota` filter can change it (0 = unlimited).

### `extrachill/list-managed-qr-code`

- **Purpose:** Lists QR codes across every team where the current user has an active membership.
- **Input:** none used.
- **Output:** `{ items: [record...], teams: [{ team_type, team_id, quota, used, unlimited }] }`.
  - `qr_teams_unavailable` when the membership repository is missing.
  - Super admins also see only the teams they actively belong to.
- **Permission/Exposure:** see the shared rules above.

### `extrachill/update-managed-qr-code`

- **Purpose:** Renames a code and/or changes its destination. The slug and short URL never change.
- **Input:**
  - `id` (required in practice).
  - `label` (optional).
  - `destination` (optional, must be a full http(s) URL when present).
  - `logo` (optional; empty clears it).
- **Output:** the updated record. Returns the `wp_update_post` error, or `qr_update_failed` when the destination meta cannot be saved.
- **Permission/Exposure:** see the shared rules above.
- **Side effects:** updates the post title and/or the `destination` meta. `/q/<code>` redirects use the new destination right away, because redirects are never cached.

### `extrachill/delete-managed-qr-code`

- **Purpose:** Deletes a code by moving it to the trash, which frees one unit of team quota.
- **Input:** `id` (required in practice).
- **Output:** `{ deleted: true }`, or `qr_delete_failed`.
- **Permission/Exposure:** see the shared rules above.
- **Side effects:** calls `wp_trash_post()`. After that, `/q/<code>` falls back to the Link Pages home URL.

### `extrachill/get-stats-managed-qr-code`

- **Purpose:** Returns one authorized record, including its retained scan count. There is no separate stats branch: it is the shared lookup plus `ec_managed_qr_present()`.
- **Input:** `id` (required in practice).
- **Output:** a record (see the shared rules above).
- **Permission/Exposure:** see the shared rules above.

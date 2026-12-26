# Extra Chill Link Pages

Owner-neutral Link Pages storage and operation runtime for the Extra Chill network.

## Documentation

- [Abilities](docs/abilities.md): editor configuration, tabs and feed sections, and managed QR codes.
- [Managed QR codes](docs/managed-qr-codes.md)

## Loading

`extrachill-link-pages.php` loads every file with plain `require_once` lines, so
the generic API is available before `plugins_loaded` priority 20. To add a
function, declare it in a loaded file; there is no list to update. Consumers
check that the plugin is active and that `ec_get_link_page_storage_blog_id()`
returns a site before registering adapters.

`ec_validate_link_pages_runtime()` and `ec_link_pages_runtime_ready()` always
return `true`. They remain only for deployed consumer versions that still call
them (#2765); do not add new calls.

`ec_register_link_page_owner_compatibility_provider()` and
`ec_can_register_link_page_owner_compatibility_provider()` also always return
`true` and ignore their arguments. They remain only until the Events version
that stopped calling them is live (#2765).

Link Pages are stored as the `ec_link_page` post type on the dedicated Link
Pages site; `ec_link_page_post_type()` returns that slug. Owner references live
in `EC_LINK_PAGE_OWNER_META_KEY` (`_ec_link_page_owner_reference`), the only
source of ownership: a page without a stored reference has no owner.

## Public tabs and feeds

The `link_page_tabs` rollout flag controls who can author tabs and feed sections,
not who can view them. Published Link Pages render saved tabs, tab URLs, and feeds
for everyone, including logged-out visitors. Pages without saved tabs render
without tab navigation.

In the editor, flagged owners edit tabs on a tab bar (click a selected pill to
rename it, Alt + arrow keys or drag to reorder, "+" to add) and add sections
from a card picker built from the section-source registry. Sources registered
with `ec_register_link_page_section_source()` can add optional, generic hints:
`icon` and `description` for the card, and per-field `label` and `ui` in
`feed_schema`. Fields marked `ui: auto` (resolved by the source's `auto_config`
callback when omitted) or `ui: hidden` (managed by its `connect` callback) are
never shown. `connect` runs only when a feed section is saved with a new or
changed source, never while a page renders; the `rss` source uses it to
discover the feed behind a pasted site URL. An optional `status` callback
reports read-only state shown under each connected source.

## Backfilling legacy artist content

Artist, venue, and promoter Link Pages seed their title, bio, and any available
profile image at creation. Later owner edits do not change those fields. Public
pages and editor previews use page content, not an owner fallback.

After deploying, for existing artist pages, run `wp extrachill artists backfill-link-page-content`
with ExtraChill CLI, Artist Platform, and Link Pages active to preview the
migration. Review the listed page IDs and fields, then rerun with `--apply` to
copy missing values. The command uses the canonical Link Pages storage site and
copies images into its media library. It never replaces populated fields.
Run it once as a migration, not on a schedule: a later run can seed fields
that an editor intentionally cleared after the migration.

## Owner adapter contract

Owner plugins keep authorization and management operations in an operation
provider, but delegate generic persistence to:

- `ec_read_link_page_persistence( int $link_page_id, array $overrides = array() )`
- `ec_save_link_page_persistence( int $link_page_id, array $data )`
- `ec_save_link_page_persistence_composed( int $link_page_id, array $data, callable $finalizer )`
- `ec_create_owned_link_page( string|array $owner, string $title, string $slug, bool $force = false )`
- `ec_provision_owned_link_page( string|array $owner, string $title, string $slug, bool $force = false, ?callable $precondition = null )`
- `ec_provision_owned_link_page_composed( string|array $owner, string $title, string $slug, callable $finalizer, bool $force = false, ?callable $precondition = null )`

The create primitive validates the canonical owner, rejects an occupied slug,
verifies that WordPress did not suffix the requested slug, assigns the owner,
and deletes the new post if assignment fails. Existing owner records are
returned unless `$force` is true. Owner adapters may maintain reciprocal legacy
metadata around this primitive, but generic storage does not know that policy.
The provisioning primitive serializes by canonical owner and returns
`array( 'link_page_id' => int, 'created' => bool )`. Its optional precondition
runs inside the owner lock immediately before lookup or creation; the historical
create wrapper continues returning only the integer ID.

On multisite, canonical storage resolves in this order: a valid
`EC_LINK_PAGE_STORAGE_BLOG_ID` configuration constant, then the
`ec_link_page_storage_blog_id` filter (registered by extrachill-network, which
returns `EC_BLOG_ID_LINK_PAGES`). With neither, storage is unavailable. The
constant supports fresh network activation before host plugins can register
runtime filters.

The composed save finalizer receives `( $link_page_id, $persistence )`; the
composed provision finalizer receives `( $link_page_id, $owner_reference, $created )`.
`$created` is true for new or force-replaced pages and false for existing pages.
Finalizers return exactly
`true` or `WP_Error`. Both run under the exact Link Page lock before any generic
success hook. On failure, generic save metadata is restored or a newly created
page is removed; an existing page remains unchanged. The finalizer owns
compensation for state outside the generic Link Page storage snapshots.

Destructive-write safety is a storage property. A links save that would take a
populated page from one or more links to zero is refused with
`link_page_refuses_silent_empty` unless the save data carries explicit intent as
`'allow_empty' => true`. Before any overwrite of populated links, storage writes
exactly one restore point — the prior value to `_link_page_links_previous` plus
a UTC timestamp to `_link_page_links_previous_stored_at` — inside the per-page
lock. It is a safety net, not a revision system: each overwrite replaces the
previous generation. The restore point is retrievable through
`ec_get_link_page_previous_links( int $link_page_id )` (returns
`array( 'links' => ..., 'stored_at' => ... )` or null) and through the
`previous_links` key of `ec_read_link_page_persistence()`. A refused save leaves
storage untouched. Owner interfaces that legitimately empty a page must surface
an explicit confirmation and pass `allow_empty`.

Public display is registered with
`ec_register_link_page_public_projection_provider( $name, $callback, $priority = 10 )`.
The callback receives a local context containing `link_page_id`, parsed `owner`,
`owner_reference`, `public_url`, and request scalar data. It returns `null` when
it does not own the reference, otherwise one strict projection:

```php
array(
	'display_title'    => 'Required title',
	'bio'              => '',
	'profile_img_url'  => '',
	'social_links'     => array(),
	'social_renderer'  => null, // callable( $links, $position, $context ): string
	'management_url'   => '',
	'body_attributes'  => array(),
	'seo'              => array(),
	'tracking_url'     => '',
	'components'       => array(), // before_header, after_header, after_links, footer
	'assets'           => null, // callable( $context, $projection ): true|WP_Error
)
```

Component slots contain ordered callback arrays. Provider and component calls
are context-checked and exceptions fail closed. A live provider takes precedence;
when no provider is loaded, `ec_save_link_page_public_projection_snapshot()` and
`ec_read_link_page_public_projection_snapshot()` provide the versioned,
owner-checksummed, serializable fallback. The public renderer makes no HTTP
request to discover owner data.

The Artist companion registers a public provider and delegates its existing
management callbacks to generic persistence. Historical Artist-named query variables, body
attributes, and the `extrachill_artist_link_page_minimal_head` hook remain only
as documented compatibility identifiers; the companion supplies its historical
body attributes and optional domain components.

The CPT's structural registration settings and English labels remain unchanged.
The standalone plugin intentionally owns label translation through the
`extrachill-link-pages` text domain; this is a translation-ownership change,
not a storage, capability, rewrite, or public-routing change.

### Editor configuration: exit links

The configuration an owner returns from `ec_link_page_editor_configuration`
may include `links`, an array of `{ "label": string, "url": string }` entries.
The editor renders them in its header next to **View page** so an owner can
get back to their own management surfaces. Entries without a label or with a
non-http(s) URL are dropped. The editor itself names no owner pages.

## Consumers

This plugin is the only provider of the generic `ec_*link_page*` runtime.
Artist Platform declares `Requires Plugins: extrachill-link-pages`, carries no
copy of the runtime, and registers its artist adapters at `plugins_loaded`
priority 20 after checking that this plugin is loaded and has a storage site.

## Multisite lifecycle

Storage is never persisted: activation and runtime resolve it from the
`EC_LINK_PAGE_STORAGE_BLOG_ID` constant or the `ec_link_page_storage_blog_id`
filter. Network activation with neither source fails closed. Activation and deactivation touch only that storage
site and restore the caller's exact multisite context. Query, switch, callback, and
context-restoration failures are exposed as `WP_Error`,
logged, published through `ec_link_pages_runtime_error`, and shown in site and
network admin notices. Activation terminates on such an error so WordPress does
not report a broken runtime as successfully activated.

Deactivation unregisters the standalone-owned storage type before
flushing affected sites, so standalone rewrites are removed rather than
re-created.

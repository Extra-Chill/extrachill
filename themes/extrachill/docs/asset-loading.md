# Asset Loading System

Conditional CSS/JS loading with `filemtime()` cache busting comes from `/inc/core/assets.php`, which guards every enqueue with `file_exists()` checks and context-aware logic.

## CSS Architecture

| File | Context | Entry Point |
|------|---------|-------------|
| `assets/css/root.css` | All pages | `extrachill_enqueue_root_styles()` (priority 5)
| `assets/css/components.css` | Theme frontend and editor canvas | `extrachill-components` (after `extrachill-root`) on the frontend; `add_editor_style()` in the post editor |
| `style.css` | All pages | `extrachill_modify_default_style()` (priority 20) replaces the default WordPress style
| `assets/css/taxonomy-badges.css` | All pages that render taxonomy badges | `extrachill_enqueue_taxonomy_badges()` (priority 10)
| `assets/css/single-post.css` | Posts, newsletter | `extrachill_enqueue_single_post_styles()` (priority 20)
| `assets/css/archive.css` | Archive, search, and blog archive (`/all`) | `extrachill_enqueue_archive_styles()` (priority 20)
| `assets/css/search.css` | Search results | `extrachill_enqueue_search_styles()` (priority 20)
| `assets/css/sidebar.css` | Sidebar-enabled singular/post templates, 404 pages | `extrachill_enqueue_sidebar_styles()` (priority 20; only when `extrachill_sidebar_content` filter returns `false`)|
| `assets/css/editor-style.css` | Block editor | `extrachill_enqueue_admin_styles()` (via `admin_enqueue_scripts` when editing posts)

### Shared component stylesheet

The theme build copies the compiled stylesheet from `@extrachill/components` alongside the token assets. PHP templates and React blocks use the same `.ec-*` classes; see the generated `design-system.html` for the class reference. Theme-rendered frontend blocks can use `extrachill-components` in `viewStyle` instead of bundling the Sass entry. Community's Edit Profile, Leaderboard and User Settings views use that handle.

The shared stylesheet supplies appearance, not interaction. For PHP dialogs, put `hidden` on `.ec-modal` and toggle it in the feature script. Nest the backdrop and content in the dialog, then put the header and scrolling body in the content. Keep focus management and Escape handling in the script.

The frontend handle is not an admin-page or standalone-shell asset. Keep editor/admin bundles that need styles outside the theme canvas (for example SEO's admin UI and Community's editor entries). Link Pages uses a minimal head instead of `wp_head()` and supports other themes, so its public and preview assets remain self-contained for now. Shared editor/frontend imports in other plugins should not be removed without separating their editor assets and checking their non-theme contexts. Deploy the theme build before the frontend blocks that depend on it.

## JavaScript Architecture

| Script | Context | Entry Point |
|--------|---------|-------------|
| `assets/js/ui.js` | `extrachill/ui` Interactivity store (script module) | Registered by `extrachill_ui_register_script_module()` on `init`; enqueued by `extrachill_ui_enqueue()` only when a UI renderer such as `extrachill_ui_tabs()` prints markup
| `assets/js/ui/<piece>.js` | `extrachill/ui` pieces: `dropdown`, `share`, `nav` (header search), `back-to-top`, `modal` | `extrachill_ui_enqueue_piece( $piece )`, called by the piece's renderer only when it prints markup
| `assets/js/ui/modal.js` | `extrachill/ui/modal` piece: modal actions merged into the `extrachill/ui` store (script module) | Registered and enqueued by `extrachill_ui_modal_enqueue()` (via `extrachill_ui_enqueue_piece( 'modal' )`) when `extrachill_ui_modal()` renders, or earlier by a host that prints the dialog after script modules (community composer) |
| (none) | View tracking | Not present in current theme assets; the theme does not enqueue a view-tracking script. |

### Header Search Overlay Assets

`extrachill_ui_header_search()` (`inc/components/ui-nav.php`) renders the search toggle and overlay and enqueues the `nav` piece. There is no separate navigation script.

### UI Store & Sidebar Assets

`extrachill/ui` is the theme's Interactivity API store for generic server-rendered UI pieces. `assets/js/ui.js` is a plain ES module that imports `@wordpress/interactivity` from core, so it needs no build step. Renderers in `inc/components/` call `extrachill_ui_enqueue()`, which enqueues the module and seeds server-side derived state with `wp_interactivity_state()`.

`extrachill_ui_tabs( array $tabs, array $args = array() )` (`inc/components/ui-tabs.php`) returns responsive tabs as `ec-responsive-tabs` / `ec-tabs` markup with `data-wp-*` directives, passed through `wp_interactivity_process_directives()` so the first paint is complete. Each tab takes an `id`, a plain-text `label`, and either `content` HTML or a `callback` that echoes it. Panel ids are `{id_prefix}{id}` (default prefix `tab-`) and double as deep-link hashes. Below bp-md the panels render as an accordion; at bp-md and up a `tablist` selects the visible panel with arrow, Home and End keys. The layout styles live in the `@extrachill/components` stylesheet.

Phase 2 pieces live in their own files: `assets/js/ui/<piece>.js` (a script module calling `store( 'extrachill/ui', ... )`; stores sharing a namespace merge) and `inc/components/ui-<piece>.php`. `extrachill_ui_enqueue_piece( $piece )` registers the module as `extrachill/ui/<piece>` and enqueues it.

- `extrachill_ui_dropdown( array $args )` (`ui-dropdown.php`, piece `dropdown`): `ec-mini-dropdown` disclosure. Opens from the toggle; any click outside the toggle and Escape close it, and Escape returns focus to the toggle. Used by the share button and the network dropdown.
- `extrachill_share_button()` (`inc/core/templates/share.php`, piece `share`): builds share URLs in PHP and renders a dropdown whose toggle tries the native share sheet first, with copy actions and funnel tracking.
- `extrachill_ui_header_search()` (`ui-nav.php`, piece `nav`): header search modal overlay.
- `extrachill_ui_back_to_top()` (`ui-back-to-top.php`, piece `back-to-top`): footer back-to-top button on singular views (`extrachill_show_back_to_top` filter).
- `extrachill_ui_modal( array $args )` (`inc/components/ui-modal.php`) returns an `ec-modal` dialog (`role="dialog"`, `aria-modal`, labelled by its title) that is `hidden` on first paint. Its behavior is the `modal` piece (`assets/js/ui/modal.js`, module `extrachill/ui/modal`), which adds to the same `extrachill/ui` store: `state.modals[id]` holds `{ open, payload }`; triggers built with `extrachill_ui_modal_trigger_attributes( $id, $payload )` run `actions.openModal`; the close button and backdrop run `actions.closeModal`; Escape closes (unless `escape_unless` matches the document element, e.g. a fullscreen editor); Tab and Shift+Tab are trapped inside the dialog; on open focus moves to `initial_focus` (or the close button) and on close returns to the trigger. Body scroll is locked while any modal is open. `auto_open` opens on hydration. Header and body HTML are passed through untouched, so they can carry directives for another store (`extrachill-link-pages` reads `state.modals['extrch-share-modal'].payload`). Other code can drive a dialog with `actions.openModalById( id, payload )` and `actions.closeModalById( id )`.

Sidebar assets (including `sidebar.css`) load via `extrachill_enqueue_sidebar_styles()` only when no `extrachill_sidebar_content` override replaces the sidebar, ensuring widgets render styled content without extra overhead.

### View Tracking

The theme does not enqueue a dedicated view-tracking script. View-count storage (`ec_post_views`) exists for archive sorting, but event capture is handled outside the theme.

### Share Assets

`extrachill_share_button()` enqueues the `share` and `dropdown` pieces itself; callers never enqueue share scripts.


## Admin/Editor Styles

`extrachill_enqueue_admin_styles()` enqueues `root.css` and `editor-style.css` for post editing screens (`post.php`, `post-new.php`), mirroring the frontend design tokens for a consistent editing experience.

## Cache Busting & Priorities

Every style and script uses `filemtime()` on the source file for the version argument, so browsers refresh when files change. The enqueue priorities (5, 10, 20) guarantee root variables load before dependent styles, and the navigation/styles enqueues avoid redundant loading by checking for contextual flags (e.g., `is_archive()`, `is_search()`, post types).

## Performance Benefits

- **Conditional Loading**: CSS/JS only executes when necessary (archive styles on archives, sidebar styles when widgets appear)
- **Dependency Safety**: Root variables come first, ensuring derived styles inherit the correct custom properties
- **Cache Busting**: Files emit new version numbers whenever their modification time changes
- **Minimal Overhead**: Each enqueue guards file existence to avoid 404s
- **Shared Components**: Shared tabs CSS/JS are registered centrally so downstream templates can opt in while keeping their behaviors consistent


**Benefit**: Browser cache automatically invalidates when files change.

## CSS Loading Functions

### extrachill_enqueue_root_styles()
Loads root CSS variables and theme colors.

**Priority**: 5 (loads first)
**Dependencies**: None
**Hook**: `wp_enqueue_scripts`

### extrachill_enqueue_main_styles()
Loads badge color styles.

**Priority**: 10
**Dependencies**: `extrachill-root`
**Hook**: `wp_enqueue_scripts`

### extrachill_modify_default_style()
Loads main theme stylesheet.

**Priority**: 20 (loads after root)
**Dependencies**: `extrachill-root`
**Hook**: `wp_enqueue_scripts`


### extrachill_enqueue_single_post_styles()
Loads single post styles.

**Condition**: `is_singular('post')`
**File**: `/assets/css/single-post.css`
**Dependencies**: `extrachill-root`, `extrachill-style`

### extrachill_enqueue_archive_styles()
Loads archive page styles.

**Condition**: `is_archive() || is_search() || get_query_var('extrachill_blog_archive')`
**File**: `/assets/css/archive.css`
**Dependencies**: `extrachill-root`, `extrachill-style`

### extrachill_enqueue_search_styles()
Loads search result styles.

**Condition**: `is_search()`
**File**: `/assets/css/search.css`
**Dependencies**: `extrachill-root`, `extrachill-style`

### extrachill_ui_enqueue()
Enqueues the `extrachill/ui` script module and seeds its derived state. Called by UI renderers such as `extrachill_ui_tabs()`; templates do not enqueue tab assets themselves.

**File**: `assets/js/ui.js`
**Dependencies**: `@wordpress/interactivity` (core script module); styles come from `extrachill-components`

## JavaScript Loading

### Navigation Scripts

The header search overlay is the `nav` piece of the `extrachill/ui` store (`assets/js/ui/nav.js`), enqueued by `extrachill_ui_header_search()` when the header renders.

## Admin/Editor Styles

```php
function extrachill_enqueue_admin_styles($hook) {
    if ($hook == 'post.php' || $hook == 'post-new.php') {
        wp_enqueue_style( 'extrachill-admin-root', ... );
        wp_enqueue_style( 'extrachill-admin-editor', ... );
    }
}
```

**Hook**: `admin_enqueue_scripts`
**Files**: `root.css`, `editor-style.css`
**Context**: Post editor pages only

## Loading Priority

1. **Priority 5**: Root CSS variables
2. **Priority 10**: Badge colors
3. **Priority 20**: Main stylesheet, page-specific CSS
4. **Default**: Navigation, utility styles

## File Existence Checks

All enqueue functions check file existence before loading:

```php
$css_path = get_stylesheet_directory() . '/assets/css/archive.css';
if ( file_exists( $css_path ) ) {
    wp_enqueue_style( ... );
}
```

## Performance Benefits

**Conditional Loading**: CSS/JS only loads when needed
**Dependency Management**: Proper load order ensures root variables available
**Cache Busting**: Automatic version updates on file changes
**Minimal Overhead**: File existence checks prevent 404 errors

## Disabling Sticky Header

The sticky header can be disabled via filter:

```php
// Disable sticky header
add_filter( 'extrachill_enable_sticky_header', '__return_false' );
```

## Asset Directory Structure

```
assets/
  /css/
    root.css              # CSS variables, theme colors
    style.css             # Main stylesheet (loaded via get_stylesheet_uri)
    taxonomy-badges.css   # Taxonomy badge colors
    single-post.css       # Single post styles
    archive.css           # Archive page styles
    search.css            # Search result styles
    share.css             # Social share buttons
    sidebar.css           # Sidebar component styles
    editor-style.css      # Block editor styles
    embed.css             # Embed iframe styles
    network-dropdown.css  # Network dropdown styles
  /js/
    ui.js                 # extrachill/ui Interactivity store (script module)
    ui/dropdown.js        # extrachill/ui dropdown piece (mini dropdown)
    ui/share.js           # extrachill/ui share piece (native share, copy)
    ui/nav.js             # extrachill/ui nav piece (header search overlay)
    ui/back-to-top.js     # extrachill/ui back-to-top piece
    ui/modal.js           # extrachill/ui modal piece
  /fonts/
    extrachill.svg        # Icon sprite with QR/download icons
```

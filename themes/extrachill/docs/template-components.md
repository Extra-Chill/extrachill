# Template Components

Reusable template components for consistent display across the theme.

## Pagination Component

**Location**: `/inc/core/templates/pagination.php`
**Function**: `extrachill_pagination( $query, $context )`

### Parameters

- `$query` (WP_Query|null) - Custom query or global `$wp_query`
- `$context` (string) - Styling context: 'default', 'archive', 'search'

### Features

- Post count display with intelligent formatting
- Previous/Next navigation
- Page number links with ellipsis
- URL parameter preservation
- Mobile responsive

### Usage

```php
// Use global query
extrachill_pagination();

// Use custom query
$query = new WP_Query( $args );
extrachill_pagination( $query, 'archive' );
```

### Output Format

```
Viewing posts 1-10 of 156 total
[« Previous] [1] [2] [3] ... [16] [Next »]
```

### Count Display Logic

- Single post: "Viewing 1 post"
- Single result on page: "Viewing post 5 of 156"
- Multiple results: "Viewing posts 1-10 of 156 total"

## Post Meta Component

**Location**: `/inc/core/templates/post-meta.php`
**Function**: `extrachill_entry_meta()`

### Displays

**Standard Posts**:
- Publication date
- Author (filterable via `extrachill_post_meta_author`)
- Last updated date (if modified)

**Forum Posts** (multisite):
- Post date
- Forum author with community link
- Forum name with link

### Filter Hook

```php
apply_filters( 'extrachill_post_meta', $default_meta, $post_id, $post_type )
```

### Usage

```php
// In templates
extrachill_entry_meta();

// Customize output
add_filter( 'extrachill_post_meta', function( $meta, $post_id, $post_type ) {
    return $meta . '<div>Custom meta</div>';
}, 10, 3 );
```

### Author Output Override

Use the author override filter if you need to customize the author HTML:

```php
add_filter( 'extrachill_post_meta_author', function( $author_html, $post_id ) {
    return $author_html;
}, 10, 2 );
```

### Update Detection

Shows "Last Updated" date only when:
- Modification date differs from publication date
- Difference is at least 1 day

## Taxonomy Badges Component

**Location**: `inc/core/templates/taxonomy-badges.php`
**Function**: `extrachill_display_taxonomy_badges( $post_id, $args )`

### Parameters

- `$post_id` (int|null) - Post ID (defaults to current post)
- `$args` (array) - Configuration options

### Arguments

```php
$args = array(
    'wrapper_class' => 'taxonomy-badges',
    'show_wrapper'  => true,
    'wrapper_style' => '',
    'badges'        => null,
);
```

### Displays Badges For

- Any taxonomy attached to the post type
- Skips the `author` taxonomy
- Limits to 3 terms per taxonomy (stored term order for sort-enabled taxonomies such as `artist`, then highest `count`, then alphabetical)
- Supports cross-site search results by switching to the origin blog when needed

### Usage

```php
extrachill_display_taxonomy_badges();
extrachill_display_taxonomy_badges( 123 );

extrachill_display_taxonomy_badges( null, array(
    'wrapper_class' => 'custom-badges',
    'wrapper_style' => 'margin-bottom: 20px;'
) );

extrachill_display_taxonomy_badges( null, array(
    'show_wrapper' => false,
) );
```

To show a chosen subset, pass rows from `extrachill_collect_taxonomy_badges()` as `badges`. Its `$term_limit` argument sets the maximum terms per taxonomy, so `1` returns the lead term of each:

```php
$badges = extrachill_collect_taxonomy_badges( $post_id, array(), 0, 1 );
extrachill_display_taxonomy_badges( $post_id, array( 'badges' => array_slice( $badges, 0, 2 ) ) );
```

### Badge Styling

Badges use predictable CSS classes:

- `.taxonomy-badge` (base)
- `.{taxonomy}-badge` and `.{taxonomy}-{term-slug}`
- Categories use `.category-{slug}-badge` for the term class
- `.badge-palette-{0–15}` selects a fallback pair from the shared tokens

When rendering a term outside the main helper, add `extrachill_taxonomy_badge_palette_class( $taxonomy, $slug )` to the existing badge classes. The slot is stable across sites and uses the raw slug, before HTML class sanitization. Curated term selectors win over the palette, and both sets of color pairs are tested for 4.5:1 contrast.

**Styling file**: `assets/css/taxonomy-badges.css` (generated from `packages/tokens`)

## Breadcrumb Component

**Location**: `inc/core/templates/breadcrumbs.php`
**Function**: `extrachill_breadcrumbs()`

### Extension Points

Breadcrumbs are designed for plugin overrides (bbPress/WooCommerce/etc.):

- **Root override**: `extrachill_breadcrumbs_root`
- **Trail override**: `extrachill_breadcrumbs_override_trail`
- **Append extra items**: `extrachill_breadcrumbs_append`

### Usage

```php
extrachill_breadcrumbs();
```

### Format Examples

**Single Post**:
```
Home › Category › Tag › Post Title
```

**Page with Parent**:
```
Home › Parent Page › Current Page
```

**Category Archive**:
```
Home › Parent Category › Child Category
```

**Taxonomy Archive**:
```
Home › Locations › Colorado › Denver
```

## Social Links Component

**Location**: `/inc/core/templates/social-links.php`
**Function**: `extrachill_social_links()`
**Hook**: `extrachill_social_links`

### Social Platforms

- Facebook: facebook.com/extrachill
- Twitter/X: twitter.com/extra_chill
- Instagram: instagram.com/extrachill
- YouTube: youtube.com/@extra-chill
- Pinterest: pinterest.com/extrachill
- GitHub: github.com/Extra-Chill

### Icon Source

Uses `ec_icon()` helper with extrachill.svg sprite:
```php
<?php echo ec_icon('facebook'); ?>
```

### Usage

```php
// Display social links
do_action( 'extrachill_social_links' );

// Or direct function call
extrachill_social_links();
```

### Output Structure

```html
<div class="social-links">
    <ul>
        <li><a href="..." aria-label="Facebook"><svg>...</svg></a></li>
        <!-- ... more platforms ... -->
    </ul>
</div>
```

## Share Button Component

**Location**: `/inc/core/templates/share.php`
**Function**: `extrachill_share_button( $args )`
**Hook**: `extrachill_share_button`

### Parameters

```php
$args = array(
    'share_url'   => get_permalink(),  // URL to share
    'share_title' => get_the_title(),  // Title to share
    'button_size' => 'button-small',   // Also accepts button-medium or button-large
);
```

### Share Options

- Native share sheet when the browser supports it
- Fallback menu: Facebook, X, Reddit, Bluesky, Email, Copy Link, and Copy Markdown

Shared page URLs use `utm_source=<destination>`, `utm_medium=share`, and `utm_campaign=share`, which the analytics plugin reads on landing pageviews. X uses `twitter` and Copy Link uses `copy_link`. Copy Markdown still exports the original Markdown.

### Usage

```php
// Display with defaults
do_action( 'extrachill_share_button' );

// Custom share data
extrachill_share_button( array(
    'share_url'   => 'https://example.com/page',
    'share_title' => 'Custom Title',
) );
```

### Features

- Open the native share sheet first; use the dropdown when the API is unavailable or fails for reasons other than cancellation.
- Close the dropdown on outside click or Escape.
- Show "Copied!" after successful clipboard copy.
- Open external social links in a new tab.

The `share` piece of the `extrachill/ui` store (`assets/js/ui/share.js`) records `share_click` events via the existing click endpoint. Use `destination=toggle` as the funnel denominator (opening attempts only, not closing clicks), and count menu destinations and `native` as picks. `native` means the browser's share promise resolved, not that a message was delivered. A cancelled native sheet records `destination=native_cancelled` separately; exclude it from picks.

## Notice System Component

**Location**: `/inc/core/notices.php`
**Functions**: `extrachill_add_notice()`, `extrachill_display_notices()`
**Hook**: `extrachill_notices`

### Parameters for extrachill_add_notice()

```php
extrachill_add_notice( $type, $message, $options = array() );
```

Where `$options` can include:
```php
$options = array(
    'dismissible' => true,                    // Allow dismissal
    'action_url'  => '/dashboard',            // Action button URL
    'action_text' => 'Go to Dashboard',       // Action button text
    'cookie_key'  => 'custom_notice_key',     // Cookie dismissal key
    'priority'    => 10,                      // Display priority
);
```

### Notice Types

- `success` - Green success notices
- `error` - Red error notices
- `warning` - Yellow warning notices
- `info` - Blue informational notices

### Usage

```php
// Simple notice
extrachill_add_notice( 'success', 'Settings saved successfully!' );

// Dismissible notice with action
extrachill_add_notice( 'warning', 'Please update your profile', array(
    'dismissible' => true,
    'action_url'  => '/profile',
    'action_text' => 'Update Profile',
    'cookie_key'  => 'profile_update_notice'
) );

// Display all notices
do_action( 'extrachill_notices' );
```

### Features

- Multiple notice support
- Cookie-based dismissal tracking
- Action buttons for user guidance
- Priority-based ordering
- Anonymous user cookie support
- Automatic cleanup of expired notices

## No Results Component

**Location**: `/inc/core/templates/no-results.php`

Displays when no content found:
- Search pages with zero results
- Empty archives
- 404 pages

### Features

- Contextual messaging
- Search form for new search
- Helpful suggestions

## 404 Error Component

**Location**: `/inc/core/templates/404.php`

Standard 404 error page template.

## Search Form Component

**Location**: `/inc/core/templates/searchform.php`
**Function**: `extrachill_search_form()`

Standard WordPress search form with theme styling.

### Usage

```php
// Display search form
extrachill_search_form();

// Or WordPress function
get_search_form();
```

## Community Activity Component

**Location**: extrachill-network `inc/community-activity/community-activity.php`
**Functions**: `extrachill_get_community_activity_items()`, `extrachill_render_community_activity()`

Network-wide adapter onto the one community activity feed (`extrachill_build_activity_feed()` in extrachill-community), for the sidebar widget and the blog homepage community card.

### Features

- **One feed**: Reads the `extrachill/community-recent-public-activity` ability cross-site, so forum topics, replies, and article and event comments arrive already merged by date. Nothing here queries or merges activity.
- **Type narrowing**: `activity_types` limits items to `discussion`, `reply`, and/or `comment`.
- **Configurable Rendering**: Customizable HTML structure and CSS classes
- **Network cache**: 10-minute site transient per input (1 minute after a failed read)

### Data Function

**Function**: `extrachill_get_community_activity_items( $limit, $args = array() )`

**Parameters**:
- `$limit` (int) - Number of activity items to return (1-20)
- `$args['activity_types']` (string[]) - Optional item types (`discussion`, `reply`, `comment`). Default all.

**Returns**: Array of activity items, newest first:
- `type` - 'Topic', 'Reply', or 'Comment'
- `username` - Author display name
- `user_profile_url` - Profile URL ('' for guests)
- `topic_title` - Topic title, or the article/event title for comments
- `forum_title` - Forum title ('' for comments)
- `date_time` - ISO 8601 datetime
- `forum_url` - Forum permalink ('' for comments)
- `topic_url` - Item permalink (topic, reply, or comment anchor)
- `site_key` - Network site hosting `topic_url`: `community` (topics, replies), `events` (event comments), or `main` (article comments)

### Render Function

**Function**: `extrachill_render_community_activity( $args )`

**Parameters**:
```php
$args = array(
    'limit'          => 5,                         // Number of items to display
    'wrapper_tag'    => 'div',                     // HTML tag for container
    'wrapper_class'  => 'community-activity-list', // Container CSS class
    'item_class'     => '',                        // Activity card CSS class
    'empty_class'    => '',                        // Empty state CSS class
    'render_wrapper' => true,                      // Whether to render container
    'counter_offset' => 0,                         // Topic ID counter offset
    'items'          => null,                      // Pre-fetched items (bypasses query)
);
```

### Usage Examples

```php
// Fetch and render with defaults
extrachill_render_community_activity();

// Custom styling for sidebar
$items = extrachill_get_community_activity_items( 5 );
extrachill_render_community_activity( array(
    'items'          => $items,
    'render_wrapper' => false,
    'item_class'     => 'sidebar-activity-card',
) );

// Custom styling for homepage grid
extrachill_render_community_activity( array(
    'limit'         => 9,
    'wrapper_class' => 'home-activity-grid',
    'item_class'    => 'grid-activity-card',
) );
```

### Implementation Locations

- **Sidebar Widget**: `/inc/sidebar/community-activity.php` - Calls shared helper with sidebar styling
- **Homepage Community card**: extrachill-blog's `inc/home/templates/router.php` - Reads `extrachill_get_community_activity_items()` and prints its own rows
- **Legacy Wrapper**: `/inc/home/templates/community-activity.php` - Deprecated wrapper (v1.1.1+)

### Output Format

```html
<div class="community-activity-list">
    <div class="community-activity-card">
        <a href="/profile/username">Username</a> replied to
        <a href="/topic/slug/">Topic Title</a> in
        <a href="/forum/slug/">Forum Name</a> - 2 hours ago
    </div>
    <!-- More activities... -->
</div>
```

### Caching

Activities are cached for 10 minutes in a network site transient keyed by the ability input (`ec_community_activity_<md5>`); a failed read is cached for 1 minute.

## Filter Bar Component

**Location**: `/inc/components/filter-bar.php`, `/inc/components/filter-bar-defaults.php`
**Styles**: `/assets/css/filter-bar.css`
**Function**: `extrachill_filter_bar()`

### Purpose

Universal filter bar component providing consistent sorting and filtering UI across archives, forums, and other list views.

### API (filters/actions)

`extrachill_filter_bar()` does not accept arguments. Items are registered via filters.

- **Register items**: `extrachill_filter_bar_items` (filter)
  - Each item is an associative array with `type` (`dropdown`, `search` or `reset`) and the configuration consumed by the renderer.
- **Override output**: `extrachill_filter_bar_override` (filter)
  - Return non-empty HTML to short-circuit the default rendering.
- **Form action**: `extrachill_filter_bar_form_action` (filter)
  - Defaults to the site search on search results and to the current path elsewhere.
- **Inline extension points**:
  - `extrachill_filter_bar_start` (action)
  - `extrachill_filter_bar_end` (action)

### Type-to-find dropdowns

Set `searchable` on a dropdown with a long list to let readers type part of a name:

```php
$items[] = array(
    'type'       => 'dropdown',
    'name'       => 'festival',
    'label'      => 'Festival',               // Accessible name.
    'options'    => array( '' => 'All Festivals' ) + $festivals, // "All" first, with an empty value.
    'current'    => $current_slug,
    'searchable' => true,
);
```

The `<select>` stays in the form, so the parameter is the same and readers without JavaScript get the plain dropdown. `assets/js/filter-bar-picker.js` loads only when a bar uses the option. It has no effect on `redirect` dropdowns.

### Reset link

Add `array( 'type' => 'reset', 'url' => $url )` while filters are active. `label` defaults to "Reset filters".

### Phone layout

With one or two dropdowns, the bar is one row. With three or more, it gets the `extrachill-filter-bar--grid` class, which lays the controls out in two columns below 768px.

### Theme default items

The theme registers archive defaults in `inc/components/filter-bar-defaults.php` (via `extrachill_filter_bar_items`):
- Category dropdown (blog archive)
- Child term dropdown (category + `location` taxonomy)
- Artist dropdown (specific categories)
- Sort dropdown (`sort=recent|oldest|random|popular`)
- Search input (`s`)

Sort option labels are filterable via `extrachill_filter_bar_sort_options`.

### Integration Points

- **Theme Archives**: the theme outputs the bar via `extrachill_archive_above_posts`.
- **Community Forums**: extrachill-community registers additional items for bbPress via `extrachill_filter_bar_items`.

### Output Structure

```html
<form method="get" action="/current/path" class="extrachill-filter-bar">
    <div class="filter-bar-dropdowns">
        <select name="sort">...</select>
        <!-- other dropdowns ... -->
    </div>

    <div class="filter-bar-search">
        <input type="text" name="s" value="...">
        <button type="submit">...</button>
    </div>
</form>
```

## Component Integration

All components designed for:
- **Modularity**: Use independently
- **Consistency**: Uniform output across theme
- **Flexibility**: Configurable via parameters/filters
- **Accessibility**: ARIA labels, semantic HTML
- **Performance**: Efficient database queries
- **JavaScript Enhancement**: Interactive features with graceful degradation

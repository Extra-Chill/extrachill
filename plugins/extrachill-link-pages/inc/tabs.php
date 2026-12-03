<?php
/**
 * Owner-defined groups of existing Link Page sections.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

// The feature owner declares the ceiling; Users supplies the viewer and rollout policy.
if ( function_exists( 'add_filter' ) ) {
	add_filter(
		'ec_feature_ceilings',
		static function ( $ceilings ) {
			$ceilings['link_page_tabs'] = 'team';
			return $ceilings;
		}
	);
}

/** Fail closed for layout authoring when the Users gate is unavailable. */
function ec_link_page_tabs_available() {
	return function_exists( 'ec_feature_available' ) && ec_feature_available( 'link_page_tabs' );
}

/** Return groups from the same post-meta store as the page's sections. */
function ec_read_link_page_tabs( $link_page_id ) {
	$tabs = ec_with_link_page_storage_blog( static fn() => get_post_meta( $link_page_id, '_link_page_tabs', true ) );
	return is_array( $tabs ) ? array_values( array_filter( $tabs, static fn( $tab ) => ! ec_is_link_page_tool( $tab['slug'] ?? '' ) ) ) : array();
}

/** Resolve the landing tab without changing navigation order or section ownership. */
function ec_link_page_default_tab( $link_page_id, array $tabs ) {
	if ( ! $tabs ) {
		return null;
	}
	$id = ec_with_link_page_storage_blog( static fn() => get_post_meta( $link_page_id, '_link_page_default_tab_id', true ) );
	foreach ( $tabs as $tab ) {
		if ( ( $tab['id'] ?? null ) === $id ) {
			return $tab;
		}
	}
	return $tabs[0];
}

/** Normalize groups against persistent section IDs, dropping stale references. */
function ec_sanitize_link_page_tabs( $tabs, array $sections ) {
	if ( ! is_array( $tabs ) || count( $tabs ) > 20 ) {
		return new WP_Error( 'invalid_link_page_tabs', 'A Link Page can have at most 20 tabs.', array( 'status' => 400 ) );
	}
	$section_ids = array_column( $sections, 'id' );
	$claimed     = array();
	$ids         = array();
	$slugs       = array();
	$clean       = array();
	foreach ( $tabs as $tab ) {
		$id    = $tab['id'] ?? '';
		$label = sanitize_text_field( $tab['label'] ?? '' );
		$slug  = $tab['slug'] ?? '';
		if ( ! is_string( $id ) || '' === $id || '' === $label || ! is_string( $slug ) || '' === $slug || sanitize_title( $slug ) !== $slug || ec_is_link_page_tool( $slug ) || isset( $ids[ $id ] ) || isset( $slugs[ $slug ] ) || ! is_array( $tab['section_ids'] ?? null ) ) {
			return new WP_Error( 'invalid_link_page_tab', 'A Link Page tab is invalid.', array( 'status' => 400 ) );
		}
		$ids[ $id ]     = true;
		$slugs[ $slug ] = true;
		$members        = array();
		foreach ( $tab['section_ids'] as $section_id ) {
			if ( in_array( $section_id, $section_ids, true ) && ! isset( $claimed[ $section_id ] ) ) {
				$members[]              = $section_id;
				$claimed[ $section_id ] = true;
			}
		}
		$clean[] = array(
			'id'          => $id,
			'label'       => $label,
			'slug'        => $slug,
			'section_ids' => $members,
		);
	}
	return $clean;
}

/** Build a unique label-derived slug without changing siblings' addresses. */
function ec_link_page_tab_slug( $label, array $used ) {
	$base   = sanitize_title( $label );
	$base   = '' === $base ? 'tab' : $base;
	$slug   = $base;
	$suffix = 2;
	while ( ec_is_link_page_tool( $slug ) || in_array( $slug, $used, true ) ) {
		$slug = $base . '-' . ( $suffix++ );
	}
	return $slug;
}

/** Project the stored groups over the current sections (deleted references are ignored). */
function ec_link_page_tab_sections( array $sections, array $tabs, $active_id ) {
	if ( ! $tabs ) {
		return $sections;
	}
	$claimed = array();
	$active  = array();
	$indexed = array_column( $sections, null, 'id' );
	foreach ( $tabs as $tab ) {
		foreach ( $tab['section_ids'] as $id ) {
			if ( isset( $indexed[ $id ] ) && ! isset( $claimed[ $id ] ) ) {
				$claimed[ $id ] = true;
				if ( $tab['id'] === $active_id ) {
					$active[] = $indexed[ $id ];
				}
			}
		}
	}
	if ( $tabs[0]['id'] === $active_id ) {
		foreach ( $sections as $section ) {
			if ( ! isset( $claimed[ $section['id'] ?? '' ] ) ) {
				$active[] = $section;
			}
		}
	}
	return $active;
}

/** These second segments belong to private owner tools, not tabs. */
function ec_is_link_page_tool( $segment ) {
	return in_array( $segment, array( 'edit', 'analytics' ), true );
}

/** Split a two-segment Link Page path into its page and child slugs. */
function ec_link_page_split_child_path( $path ) {
	if ( ! preg_match( '#^([^/.]+)/([^/.]+)$#D', $path, $matches ) ) {
		return null;
	}
	return array( $matches[1], sanitize_title( rawurldecode( $matches[2] ) ) );
}

/** Match a tab path, never a reserved owner tool. */
function ec_link_page_split_tab_path( $path ) {
	$child = ec_link_page_split_child_path( $path );
	return $child && ! ec_is_link_page_tool( $child[1] ) ? $child : null;
}

/** Only non-default tabs extend the page's slug URL. */
function ec_get_link_page_tab_url( $link_page_id, array $tab, ?array $tabs = null ) {
	$base    = ec_get_link_page_public_url( $link_page_id );
	$default = ec_link_page_default_tab( $link_page_id, $tabs ?? ec_read_link_page_tabs( $link_page_id ) );
	if ( $tab['id'] === ( $default['id'] ?? null ) ) {
		$root_slug = ec_link_page_root_slug();
		$root_url  = ec_link_page_public_base_url();
		return $root_slug && $base === $root_url . rawurlencode( $root_slug ) . '/' ? $root_url : $base;
	}
	return $base ? $base . $tab['slug'] . '/' : '';
}

/** Read the resolved tab only for the current page. */
function ec_link_page_active_route_tab( $link_page_id ) {
	$route = $GLOBALS['ec_link_page_tab_route'] ?? null;
	return ( $route['link_page_id'] ?? null ) === (int) $link_page_id ? $route['tab'] : null;
}

/**
 * Render navigation as ordinary page links, not an ARIA tab widget.
 *
 * The links work without JavaScript. Inside the tabs router region (see
 * templates/link-page.php) the `extrachill-link-pages` store turns a click into
 * an Interactivity router navigation, and the nav's watch syncs the per-tab
 * state (share URL, canonical) and focus after each swap.
 */
function ec_render_link_page_tabs( $link_page_id, array $tabs, $active_id ) {
	if ( ! $tabs ) {
		return;
	}
	echo '<nav class="extrch-link-page-tabs" aria-label="' . esc_attr__( 'Link Page sections', 'extrachill-link-pages' ) . '" data-wp-watch="callbacks.syncTabPage" data-wp-on-window--popstate="actions.rememberTabFocus">';
	foreach ( $tabs as $tab ) {
		echo '<a href="' . esc_url( ec_get_link_page_tab_url( $link_page_id, $tab, $tabs ) ) . '" data-wp-on--click="actions.navigateTab"' . ( $tab['id'] === $active_id ? ' aria-current="page"' : '' ) . '>' . esc_html( $tab['label'] ) . '</a>';
	}
	echo '</nav>';
}

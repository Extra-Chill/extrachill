<?php
/**
 * BreadcrumbList Schema
 *
 * Outputs BreadcrumbList schema for non-homepage pages.
 * Generates breadcrumb trail based on page context.
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Schema;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add BreadcrumbList schema to graph
 *
 * @param array $graph Current schema graph.
 * @return array Graph with the BreadcrumbList entity appended when applicable.
 */
function ec_seo_emit_breadcrumb_schema( $graph ) {
		// No breadcrumbs on homepage
	if ( is_front_page() ) {
		return $graph;
	}

		$items = ec_seo_get_breadcrumb_items();

	if ( empty( $items ) ) {
		return $graph;
	}

		$item_list = array();
		$position  = 1;

	foreach ( $items as $item ) {
		$list_item = array(
			'@type'    => 'ListItem',
			'position' => $position,
			'name'     => $item['name'],
		);

		// Add URL for all except last item
		if ( ! empty( $item['url'] ) ) {
			$list_item['item'] = $item['url'];
		}

		$item_list[] = $list_item;
		++$position;
	}

		// Get current page URL for breadcrumb ID
		$current_url = ec_seo_get_current_url();

		$breadcrumb = array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $current_url . '#breadcrumb',
			'itemListElement' => $item_list,
		);

		$graph[] = $breadcrumb;

		return $graph;
}
add_filter( 'extrachill_seo_schema_graph', __NAMESPACE__ . '\\ec_seo_emit_breadcrumb_schema' );

/**
 * Generate breadcrumb items based on current page context
 *
 * Site-specific plugins can override via the extrachill_seo_breadcrumb_items filter
 * to align schema breadcrumbs with visual breadcrumbs.
 *
 * @return array Breadcrumb items with name and optional url
 */
function ec_seo_get_breadcrumb_items() {
	$items = array();

	// Always start with Extra Chill (matches visual breadcrumbs)
	$items[] = array(
		'name' => 'Extra Chill',
		'url'  => home_url( '/' ),
	);

	// Null or false on archives that resolve no single term or author.
	$queried = get_queried_object();

	// Singular posts
	if ( is_singular( 'post' ) && $queried instanceof \WP_Post ) {
		$post = $queried;

		// Add primary category if available
		$categories = get_the_category( $post->ID );
		if ( ! empty( $categories ) ) {
			$primary_cat = $categories[0];
			$items[]     = array(
				'name' => $primary_cat->name,
				'url'  => get_category_link( $primary_cat->term_id ),
			);
		}

		// Current post (no URL for last item)
		$items[] = array(
			'name' => get_the_title( $post->ID ),
			'url'  => '',
		);
	}

	// Singular pages
	if ( is_singular( 'page' ) && $queried instanceof \WP_Post ) {
		$page = $queried;

		// Add parent pages if hierarchical
		$ancestors = get_post_ancestors( $page->ID );
		if ( ! empty( $ancestors ) ) {
			$ancestors = array_reverse( $ancestors );
			foreach ( $ancestors as $ancestor_id ) {
				$items[] = array(
					'name' => get_the_title( $ancestor_id ),
					'url'  => get_permalink( $ancestor_id ),
				);
			}
		}

		// Current page
		$items[] = array(
			'name' => get_the_title( $page->ID ),
			'url'  => '',
		);
	}

	// Category archive
	if ( is_category() && $queried instanceof \WP_Term ) {
		$category = $queried;

		// Add parent categories
		$ancestors = get_ancestors( $category->term_id, 'category' );
		if ( ! empty( $ancestors ) ) {
			$ancestors = array_reverse( $ancestors );
			foreach ( $ancestors as $ancestor_id ) {
				$ancestor = get_category( $ancestor_id );

				// The parent may have been deleted without updating its children.
				if ( ! $ancestor instanceof \WP_Term ) {
					continue;
				}

				$items[] = array(
					'name' => $ancestor->name,
					'url'  => get_category_link( $ancestor_id ),
				);
			}
		}

		$items[] = array(
			'name' => $category->name,
			'url'  => '',
		);
	}

	// Tag archive
	if ( is_tag() && $queried instanceof \WP_Term ) {
		$items[] = array(
			'name' => $queried->name,
			'url'  => '',
		);
	}

	// Author archive
	if ( is_author() && $queried instanceof \WP_User ) {
		$items[] = array(
			'name' => $queried->display_name,
			'url'  => '',
		);
	}

	// Blog archive (posts page)
	if ( is_home() && ! is_front_page() ) {
		$items[] = array(
			'name' => 'Blog',
			'url'  => '',
		);
	}

	// Search results
	if ( is_search() ) {
		$items[] = array(
			'name' => 'Search Results',
			'url'  => '',
		);
	}

	/**
	 * Filter breadcrumb items for schema output
	 *
	 * Allows site-specific plugins to override breadcrumb items
	 * to align schema breadcrumbs with visual breadcrumbs.
	 *
	 * @param array $items Breadcrumb items with 'name' and 'url' keys
	 */
	return apply_filters( 'extrachill_seo_breadcrumb_items', $items );
}

/**
 * Get current page URL
 *
 * @return string Current URL
 */
function ec_seo_get_current_url() {
	if ( is_search() ) {
		return home_url( '/?s=' . rawurlencode( get_search_query() ) );
	}

	global $wp;
	return home_url( add_query_arg( array(), $wp->request ) );
}

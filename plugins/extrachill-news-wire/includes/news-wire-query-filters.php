<?php
/**
 * News Wire Query Filters and Modifications
 *
 * Handles WordPress query modifications for News Wire functionality:
 * - Custom query variables for taxonomy filtering
 * - Archive page query modifications
 * - Search and taxonomy archive integration
 * - Homepage and feed exclusions
 *
 * @package ExtraChillNewsWire
 * @since 0.1.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/core/post-types.php';

/**
 * Add custom query variables for News Wire filtering
 *
 * Registers festival and location as valid query variables
 * for use in News Wire archive filtering and URL parameters.
 *
 * @since 0.1.0
 * @param array $query_vars Existing query variables
 * @return array Modified query variables array
 */
function news_wire_add_query_vars( $query_vars ) {
	$query_vars[] = 'festival';
	$query_vars[] = 'location';
	return $query_vars;
}
add_filter( 'query_vars', 'news_wire_add_query_vars' );

/**
 * Modify News Wire archive query for taxonomy filtering
 *
 * Applies taxonomy filters on News Wire archive pages based on
 * URL query parameters. Supports multiple taxonomy filtering with AND logic.
 *
 * @since 0.1.0
 * @param WP_Query $query The WordPress query object
 * @return WP_Query Modified query object
 */
function news_wire_modify_archive_query( $query ) {
	// Target only News Wire archive pages on frontend
	if ( ! is_admin() && $query->is_main_query() && is_post_type_archive( ec_news_wire_post_types() ) ) {

		// Configure pagination for archive pages
		$query->set( 'posts_per_page', 12 );

		// Build taxonomy query clauses based on URL parameters
		$tax_query_clauses = array();

		// Festival taxonomy filtering
		$festival = get_query_var( 'festival' );
		if ( ! empty( $festival ) ) {
			$tax_query_clauses[] = array(
				'taxonomy' => 'festival',
				'field'    => 'slug',
				'terms'    => $festival,
			);
		}

		// Location taxonomy filtering
		$location = get_query_var( 'location' );
		if ( ! empty( $location ) ) {
			$tax_query_clauses[] = array(
				'taxonomy' => 'location',
				'field'    => 'slug',
				'terms'    => $location,
			);
		}

		// Apply taxonomy query if filters are active
		if ( ! empty( $tax_query_clauses ) ) {
			$final_tax_query = $tax_query_clauses;

			// Use AND logic for multiple taxonomy filters
			if ( count( $tax_query_clauses ) > 1 ) {
				$final_tax_query = array( 'relation' => 'AND' ) + $tax_query_clauses;
			}

			$query->set( 'tax_query', $final_tax_query );
		}

		// WordPress orders a search by relevance unless told otherwise.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only public sort selection.
		if ( $query->is_search() && isset( $_GET['sort'] ) && 'recent' === $_GET['sort'] ) {
			$query->set( 'orderby', 'date' );
			$query->set( 'order', 'DESC' );
		}
	}

	return $query;
}
add_action( 'pre_get_posts', 'news_wire_modify_archive_query' );

/**
 * Drop an empty search from News Wire archive requests.
 *
 * The filter bar submits its search field even when it is blank, and WordPress
 * treats any `s` parameter as a search results page.
 *
 * @param array $query_vars Parsed request.
 * @return array
 */
function news_wire_drop_empty_search( $query_vars ) {
	if (
		isset( $query_vars['s'] ) && is_string( $query_vars['s'] ) && '' === trim( $query_vars['s'] )
		&& ec_news_wire_is_wire_post_type( $query_vars['post_type'] ?? '' )
	) {
		unset( $query_vars['s'] );
	}
	return $query_vars;
}
add_filter( 'request', 'news_wire_drop_empty_search' );

/**
 * Let the News Wire archive run its own search.
 *
 * The search plugin (priority 20) empties the main query of every front-end
 * search, because its results template queries the network itself. The News
 * Wire archive lists the main query, so a search there would find nothing.
 *
 * @param WP_Query $query Query being prepared.
 */
function news_wire_keep_archive_search( $query ) {
	if ( ! is_admin() && $query->is_main_query() && $query->is_search() && $query->is_post_type_archive( ec_news_wire_post_types() ) ) {
		$query->set( 'extrachill_template_owned_search', false );
	}
}
add_action( 'pre_get_posts', 'news_wire_keep_archive_search', 30 );


/**
 * Include News Wire posts in WordPress archives and search
 *
 * Integrates News Wire posts into search results and author archives,
 * while excluding from homepage and custom feeds. Maintains content
 * discoverability across the site.
 *
 * @since 0.1.0
 * @param WP_Query $query The WordPress query object
 */
function news_wire_include_in_archives( $query ) {
	// Skip admin, non-main queries, and News Wire specific pages
	if ( is_admin() || ! $query->is_main_query() || is_post_type_archive( ec_news_wire_post_types() ) ) {
		return;
	}

	$wire_types = ec_news_wire_post_types();

	// Exclude News Wire when another integration explicitly adds it to the homepage.
	if ( $query->is_home() ) {
		$post_types = $query->get( 'post_type' );
		// Remove News Wire types from post type arrays.
		if ( is_array( $post_types ) && array_intersect( $wire_types, $post_types ) ) {
			$post_types = array_diff( $post_types, $wire_types );
			$query->set( 'post_type', $post_types );
		} elseif ( is_string( $post_types ) && in_array( $post_types, $wire_types, true ) ) {
			$query->set( 'post_type', 'post' );
		}
	}

	// Exclude from the custom aggregate feed independently of homepage context.
	if ( 'all' === $query->get( 'feed_type' ) ) {
		$post_types = $query->get( 'post_type' );
		if ( is_array( $post_types ) && array_intersect( $wire_types, $post_types ) ) {
			$query->set( 'post_type', array_values( array_diff( $post_types, $wire_types ) ) );
		} elseif ( is_string( $post_types ) && in_array( $post_types, $wire_types, true ) ) {
			$query->set( 'post_type', 'post' );
		}
	}

	if ( $query->is_tax( 'artist' ) ) {
		$query->set( 'post_type', $wire_types );
		return;
	}

	// Include News Wire on location taxonomy archives and author archives.
	if ( $query->is_tax( 'location' ) || $query->is_author() ) {
		$post_types = $query->get( 'post_type' );

		if ( empty( $post_types ) || 'any' === $post_types || ( is_string( $post_types ) && 'post' === $post_types ) ) {
			$query->set( 'post_type', array_merge( array( 'post' ), $wire_types ) );
		} elseif ( is_array( $post_types ) ) {
			$missing = array_diff( $wire_types, $post_types );
			if ( $missing ) {
				$query->set( 'post_type', array_values( array_merge( $post_types, $missing ) ) );
			}
		}
	}
}
add_action( 'pre_get_posts', 'news_wire_include_in_archives' );

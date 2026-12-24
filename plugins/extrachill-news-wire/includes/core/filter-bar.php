<?php
/**
 * News Wire Filter Bar Items
 *
 * Adds Festival and Location to the theme's shared filter bar on the News Wire
 * archive. The theme supplies sort and search and renders every control.
 *
 * @package ExtraChillNewsWire
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/post-types.php';

/**
 * URL of the unfiltered News Wire archive.
 *
 * @return string
 */
function ec_news_wire_archive_url() {
	return (string) get_post_type_archive_link( EC_NEWS_WIRE_POST_TYPE );
}

/**
 * Read one slug filter from the current request.
 *
 * @param string $taxonomy Taxonomy, which is also the query variable.
 * @return string Term slug, or '' when the filter is off.
 */
function ec_news_wire_current_filter( $taxonomy ) {
	$slug = get_query_var( $taxonomy );
	return is_string( $slug ) ? $slug : '';
}

/**
 * Whether a festival, location or search narrows the archive.
 *
 * @return bool
 */
function ec_news_wire_archive_is_filtered() {
	return '' !== ec_news_wire_current_filter( 'festival' )
		|| '' !== ec_news_wire_current_filter( 'location' )
		|| '' !== get_search_query( false );
}

/**
 * Build a type-to-find dropdown of the terms that have stories.
 *
 * @param string $taxonomy  Taxonomy, which is also the query parameter.
 * @param string $label     Accessible name.
 * @param string $all_label Text of the choice that turns the filter off.
 * @return array|null Dropdown item, or null when there is nothing to choose.
 */
function ec_news_wire_build_term_dropdown( $taxonomy, $label, $all_label ) {
	$terms = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => true,
		)
	);

	$options = array( '' => $all_label );
	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			$options[ $term->slug ] = $term->name;
		}
	}

	// A link can filter by a term without stories. Show it rather than "All".
	$current = ec_news_wire_current_filter( $taxonomy );
	if ( ! isset( $options[ $current ] ) ) {
		$term                = get_term_by( 'slug', $current, $taxonomy );
		$options[ $current ] = $term instanceof WP_Term ? $term->name : $current;
	}

	if ( 1 === count( $options ) ) {
		return null;
	}

	return array(
		'type'       => 'dropdown',
		'id'         => 'filter-bar-' . $taxonomy,
		'name'       => $taxonomy,
		'label'      => $label,
		'options'    => $options,
		'current'    => $current,
		'searchable' => true,
	);
}

/**
 * Register the News Wire filters ahead of the theme's sort and search.
 *
 * @param array $items Items registered so far.
 * @return array
 */
function ec_news_wire_filter_bar_items( $items ) {
	if ( ! is_post_type_archive( ec_news_wire_post_types() ) ) {
		return $items;
	}

	// ?location= makes the theme offer a sub-location dropdown that leaves this page.
	$items = array_filter(
		$items,
		static function ( $item ) {
			return 'filter-bar-child-terms' !== ( $item['id'] ?? '' );
		}
	);

	$filters = array_filter(
		array(
			ec_news_wire_build_term_dropdown( 'festival', __( 'Festival', 'extrachill' ), __( 'All Festivals', 'extrachill' ) ),
			ec_news_wire_build_term_dropdown( 'location', __( 'Location', 'extrachill' ), __( 'All Locations', 'extrachill' ) ),
		)
	);

	$items = array_merge( $filters, $items );

	if ( ec_news_wire_archive_is_filtered() ) {
		$items[] = array(
			'type' => 'reset',
			'url'  => ec_news_wire_archive_url(),
		);
	}

	return $items;
}
add_filter( 'extrachill_filter_bar_items', 'ec_news_wire_filter_bar_items', 20 );

/**
 * Submit filters to the first page of the archive.
 *
 * The theme would otherwise send a search to the site-wide results, and a
 * filter set on page 3 to page 3 of the new results.
 *
 * @param string $form_action Theme default.
 * @return string
 */
function ec_news_wire_filter_bar_form_action( $form_action ) {
	return is_post_type_archive( ec_news_wire_post_types() ) ? ec_news_wire_archive_url() : $form_action;
}
add_filter( 'extrachill_filter_bar_form_action', 'ec_news_wire_filter_bar_form_action' );

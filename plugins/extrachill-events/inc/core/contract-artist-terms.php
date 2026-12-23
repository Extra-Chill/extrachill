<?php
/**
 * Events artist term queries.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read at most two exact-slug artists, preserving database failures.
 *
 * @param string $slug Exact artist slug on the current site.
 * @return array<int,array{term_id:int,slug:string}>|WP_Error Matching terms or a read error.
 */
function extrachill_events_read_artist_slug_matches( string $slug ) {
	global $wpdb;

	$wpdb->flush();
	$query = new WP_Term_Query();
	$terms = $query->query(
		array(
			'taxonomy'      => 'artist',
			'hide_empty'    => false,
			'slug'          => $slug,
			'number'        => 2,
			'cache_results' => false,
		)
	);
	if ( '' !== (string) $wpdb->last_error || ! is_array( $terms ) ) {
		return new WP_Error( 'artist_term_query_failed', __( 'Artist taxonomy data could not be read.', 'extrachill-events' ), array( 'status' => 503 ) );
	}
	$matches = array();
	foreach ( $terms as $term ) {
		if ( $term instanceof WP_Term && $slug === (string) $term->slug ) {
			$matches[] = array(
				'term_id' => (int) $term->term_id,
				'slug'    => (string) $term->slug,
			);
		}
	}
	return $matches;
}

/**
 * Read one uncached artist term while preserving database failures.
 *
 * @param int $artist_term_id Artist term ID on the current site.
 * @return array{term_id:int,slug:string,taxonomy:string}|null|WP_Error Term, absence, or read error.
 */
function extrachill_events_read_artist_term( int $artist_term_id ) {
	global $wpdb;

	$wpdb->flush();
	$query = new WP_Term_Query();
	/** @var \WP_Term[]|string $terms Default `fields => all` queries return WP_Term objects. */
	$terms          = $query->query(
		array(
			'taxonomy'      => 'artist',
			'hide_empty'    => false,
			'include'       => array( $artist_term_id ),
			'number'        => 1,
			'cache_results' => false,
		)
	);
	$database_error = (string) $wpdb->last_error;
	if ( '' !== $database_error || ! is_array( $terms ) ) {
		return new WP_Error( 'artist_term_query_failed', __( 'Artist taxonomy data could not be read.', 'extrachill-events' ), array( 'status' => 503 ) );
	}
	$term = reset( $terms );
	return $term instanceof WP_Term ? array(
		'term_id'  => (int) $term->term_id,
		'slug'     => (string) $term->slug,
		'taxonomy' => (string) $term->taxonomy,
	) : null;
}

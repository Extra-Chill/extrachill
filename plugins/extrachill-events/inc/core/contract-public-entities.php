<?php
/**
 * Canonical Events location and public entity reads, loaded on demand.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read locations in the current Events context.
 *
 * @param array $input Validated ability input.
 * @return array|WP_Error
 */
function extrachill_events_read_locations( array $input ): array|WP_Error {
	$mode = sanitize_key( $input['mode'] ?? '' );
	if ( ! taxonomy_exists( 'location' ) ) {
		return new \WP_Error( 'location_taxonomy_unavailable', __( 'The canonical location taxonomy is unavailable.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	if ( 'search' === $mode ) {
		$search = trim( sanitize_text_field( $input['search'] ?? '' ) );
		if ( '' === $search ) {
			return array(
				'locations' => array(),
				'location'  => null,
			);
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'location',
				'hide_empty' => false,
				'search'     => $search,
				'number'     => 100,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return new \WP_Error( 'location_search_failed', $terms->get_error_message(), array( 'status' => 500 ) );
		}

		$locations = array();
		$limit     = min( 20, max( 1, (int) ( $input['limit'] ?? 10 ) ) );
		foreach ( $terms as $term ) {
			$location = extrachill_events_prepare_canonical_location( $term );
			if ( null === $location ) {
				continue;
			}
			$locations[] = $location;
			if ( count( $locations ) >= $limit ) {
				break;
			}
		}

		return array(
			'locations' => $locations,
			'location'  => null,
		);
	}

	if ( 'resolve' !== $mode ) {
		return new \WP_Error( 'invalid_location_mode', __( 'mode must be search or resolve.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	$slug = sanitize_title( $input['slug'] ?? '' );
	if ( '' === $slug ) {
		return new \WP_Error( 'invalid_location_slug', __( 'A location slug is required for resolve mode.', 'extrachill-events' ), array( 'status' => 400 ) );
	}

	$term     = get_term_by( 'slug', $slug, 'location' );
	$location = $term ? extrachill_events_prepare_canonical_location( $term ) : null;
	if ( null === $location ) {
		return new \WP_Error( 'location_not_found', __( 'No selectable canonical event location matched that slug.', 'extrachill-events' ), array( 'status' => 404 ) );
	}

	return array(
		'locations' => array(),
		'location'  => $location,
	);
}


/**
 * Format a selectable city term for public consumers.
 *
 * The canonical hierarchy is region root, state/province, then city. Deeper
 * children remain selectable because the taxonomy also models city districts.
 *
 * @param WP_Term $term Location term.
 * @return array|null Formatted location, or null when not selectable.
 */
function extrachill_events_prepare_canonical_location( WP_Term $term ): ?array {
	$ancestor_ids = get_ancestors( $term->term_id, 'location', 'taxonomy' );
	if ( count( $ancestor_ids ) < 2 ) {
		return null;
	}

	$ancestors = array();
	foreach ( array_reverse( $ancestor_ids ) as $ancestor_id ) {
		$ancestor = get_term( $ancestor_id, 'location' );
		if ( $ancestor && ! is_wp_error( $ancestor ) ) {
			$ancestors[] = $ancestor;
		}
	}

	if ( count( $ancestors ) < 2 ) {
		return null;
	}

	$archive_url = get_term_link( $term );
	$state       = $ancestors[ count( $ancestors ) - 1 ]->name;

	return array(
		'term_id'     => (int) $term->term_id,
		'name'        => $term->name,
		'slug'        => $term->slug,
		'archive_url' => is_wp_error( $archive_url ) ? '' : $archive_url,
		'coordinates' => extrachill_events_get_location_coordinates( (int) $term->term_id ),
		'hierarchy'   => array(
			'region' => $ancestors[0]->name,
			'state'  => $state,
			'label'  => sprintf( '%s, %s', $term->name, $state ),
		),
	);
}

/**
 * Read public entity projections in the current Events context.
 *
 * @param array $input Validated ability input.
 * @return array|WP_Error
 */
function extrachill_events_read_public_entity_projections( array $input ): array|WP_Error {
	$requested = array();
	foreach ( $input['items'] as $item ) {
		$taxonomy                                = 'venue' === $item['entity_type'] ? 'venue' : 'location';
		$requested[ $taxonomy ][ $item['slug'] ] = true;
	}

	$terms_by_taxonomy = array();
	foreach ( $requested as $taxonomy => $slugs ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new \WP_Error(
				'events_taxonomy_unavailable',
				__( 'A canonical Events taxonomy is unavailable.', 'extrachill-events' ),
				array(
					'status'   => 500,
					'taxonomy' => $taxonomy,
				)
			);
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'slug'       => array_keys( $slugs ),
			)
		);
		if ( is_wp_error( $terms ) ) {
			return new \WP_Error(
				'events_entity_lookup_failed',
				$terms->get_error_message(),
				array(
					'status'   => 500,
					'taxonomy' => $taxonomy,
				)
			);
		}

		foreach ( $terms as $term ) {
			$terms_by_taxonomy[ $taxonomy ][ $term->slug ] = $term;
		}
	}

	$items = array();
	foreach ( $input['items'] as $item ) {
		$taxonomy = 'venue' === $item['entity_type'] ? 'venue' : 'location';
		$term     = $terms_by_taxonomy[ $taxonomy ][ $item['slug'] ] ?? null;
		$row      = array(
			'entity_type' => $item['entity_type'],
			'slug'        => $item['slug'],
			'status'      => 'not_found',
			'name'        => '',
			'url'         => '',
		);

		if ( ! $term instanceof \WP_Term || ! is_term_publicly_viewable( $term ) ) {
			$items[] = $row;
			continue;
		}

		if ( 'location' === $taxonomy ) {
			$location = extrachill_events_prepare_canonical_location( $term );
			if ( null === $location ) {
				$items[] = $row;
				continue;
			}
			$url = $location['archive_url'];
		} else {
			$url = get_term_link( $term );
		}

		if ( is_wp_error( $url ) || '' === $url ) {
			return new \WP_Error(
				'events_entity_url_failed',
				__( 'A canonical Events entity URL could not be generated.', 'extrachill-events' ),
				array(
					'status'   => 500,
					'taxonomy' => $taxonomy,
					'slug'     => $term->slug,
				)
			);
		}

		$row['status'] = 'resolved';
		$row['name']   = $term->name;
		$row['url']    = $url;
		$items[]       = $row;
	}

	return array(
		'schema_version' => '1',
		'items'          => $items,
	);
}

/**
 * Get parsed coordinates for a location term.
 *
 * @param int $term_id Location term ID.
 * @return array|null Array with 'lat' and 'lon' floats, or null if not set.
 */
function extrachill_events_get_location_coordinates( int $term_id ): ?array {
	$coordinates = get_term_meta( $term_id, '_location_coordinates', true );

	if ( empty( $coordinates ) || strpos( $coordinates, ',' ) === false ) {
		return null;
	}

	$parts = explode( ',', $coordinates );
	$lat   = floatval( trim( $parts[0] ) );
	$lon   = floatval( trim( $parts[1] ) );

	if ( 0.0 === $lat && 0.0 === $lon ) {
		return null;
	}

	return array(
		'lat' => $lat,
		'lon' => $lon,
	);
}

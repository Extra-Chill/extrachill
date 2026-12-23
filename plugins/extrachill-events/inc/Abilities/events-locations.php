<?php
/**
 * Canonical Event Locations Ability
 *
 * Searches and resolves selectable locations from the Events site's
 * authoritative location taxonomy.
 *
 * @package ExtraChillEvents
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_events_register_locations_ability' );

/**
 * Register extrachill/events-locations.
 */
function extrachill_events_register_locations_ability(): void {
	$location_schema         = array(
		'type'       => 'object',
		'properties' => array(
			'term_id'     => array( 'type' => 'integer' ),
			'name'        => array( 'type' => 'string' ),
			'slug'        => array( 'type' => 'string' ),
			'archive_url' => array( 'type' => 'string' ),
			'coordinates' => array(
				'type'       => array( 'object', 'null' ),
				'properties' => array(
					'lat' => array( 'type' => 'number' ),
					'lon' => array( 'type' => 'number' ),
				),
			),
			'hierarchy'   => array(
				'type'       => 'object',
				'properties' => array(
					'region' => array( 'type' => 'string' ),
					'state'  => array( 'type' => 'string' ),
					'label'  => array( 'type' => 'string' ),
				),
			),
		),
	);
	$resolved_schema         = $location_schema;
	$resolved_schema['type'] = array( 'object', 'null' );

	wp_register_ability(
		'extrachill/events-locations',
		array(
			'label'               => __( 'Canonical Event Locations', 'extrachill-events' ),
			'description'         => __( 'Search or resolve selectable locations from the canonical Events taxonomy.', 'extrachill-events' ),
			'category'            => 'extrachill-events',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'mode' ),
				'properties' => array(
					'mode'   => array(
						'type' => 'string',
						'enum' => array( 'search', 'resolve' ),
					),
					'search' => array( 'type' => 'string' ),
					'slug'   => array( 'type' => 'string' ),
					'limit'  => array(
						'type'    => 'integer',
						'default' => 10,
						'minimum' => 1,
						'maximum' => 20,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'locations' => array(
						'type'  => 'array',
						'items' => $location_schema,
					),
					'location'  => $resolved_schema,
				),
			),
			'execute_callback'    => 'extrachill_events_ability_locations',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'   => true,
					'idempotent' => true,
				),
			),
		)
	);
}

/**
 * Search or resolve canonical event locations.
 *
 * Search returns an empty locations array for an empty query or no matches.
 * Resolve returns location_not_found for unknown or non-selectable slugs.
 *
 * @param array $input Ability input.
 * @return array|WP_Error Canonical location response or error.
 */
function extrachill_events_ability_locations( array $input ): array|\WP_Error {
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	$events_blog_id = (int) apply_filters( 'extrachill_events_canonical_blog_id', $events_blog_id );

	if ( $events_blog_id <= 0 || ( is_multisite() && ! get_site( $events_blog_id ) ) ) {
		return new \WP_Error( 'events_site_unavailable', __( 'The canonical Events site is unavailable.', 'extrachill-events' ), array( 'status' => 500 ) );
	}

	require_once dirname( __DIR__, 2 ) . '/contract.php';
	// switch_to_blog() always returns true; site existence was checked above.
	return extrachill_events_canonical_locations( $input, $events_blog_id );
}

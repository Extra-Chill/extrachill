<?php
/**
 * Upcoming Event Counts Endpoint
 *
 * Returns counts of upcoming events (date >= today) for taxonomy terms.
 * Route affinity middleware ensures this runs on the events site.
 *
 * The heavy SQL query result is cached in a transient (6hr TTL) and
 * pre-warmed by the cron warmer in extrachill-multisite.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_events_upcoming_counts_route' );

/**
 * Register the upcoming counts endpoint.
 */
function extrachill_api_register_events_upcoming_counts_route() {
	register_rest_route(
		'extrachill/v1',
		'/events/upcoming-counts',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'extrachill_api_events_upcoming_counts_handler',
			'permission_callback' => '__return_true',
			'args'                => array(
				'taxonomy'      => array(
					'required'          => true,
					'type'              => 'string',
					'enum'              => array( 'venue', 'location', 'artist', 'festival' ),
					'description'       => 'Taxonomy to query: venue, location, artist, or festival',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'slug'          => array(
					'required'          => false,
					'type'              => array( 'string', 'null' ),
					'description'       => 'Specific term slug. If provided, returns single term data.',
					'sanitize_callback' => 'sanitize_title',
				),
				'location_slug' => array(
					'required'          => false,
					'type'              => array( 'string', 'null' ),
					'description'       => 'Optional location term slug to scope bulk venue counts to a single city. Only applied when taxonomy is "venue".',
					'sanitize_callback' => 'sanitize_title',
				),
				'limit'         => array(
					'required'          => false,
					'type'              => 'integer',
					'default'           => 0,
					'minimum'           => 0,
					'description'       => 'Max terms to return for bulk queries. 0 = unlimited (default).',
					'sanitize_callback' => 'absint',
				),
				'rollup'        => array(
					'required' => false,
					'type'     => 'boolean',
					'default'  => false,
				),
			),
		)
	);
}

/**
 * Handle upcoming counts request.
 *
 * Invokes the extrachill/events-upcoming-counts ability (registered in extrachill-events,
 * which is active only on the events site). Because this REST route is network-wide, it can
 * be called from any site in the network. To reach the events-registered ability — and the
 * events-site taxonomy/post tables it reads — dispatch the ability to the Events runtime.
 *
 * switch_to_blog() changes only the DB context — it does not load the
 * extrachill-events plugin code, so the ability is registered only when this
 * request actually runs on a site where extrachill-events is active. We
 * therefore guard local invocations with wp_has_ability() before calling wp_get_ability().
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response data or error.
 */
function extrachill_api_events_upcoming_counts_handler( WP_REST_Request $request ) {
	$input = array(
		'taxonomy' => $request->get_param( 'taxonomy' ),
		'limit'    => (int) $request->get_param( 'limit' ),
		'rollup'   => (bool) $request->get_param( 'rollup' ),
	);

	$slug = $request->get_param( 'slug' );
	if ( is_string( $slug ) && '' !== $slug ) {
		$input['slug'] = $slug;
	}

	$location_slug = $request->get_param( 'location_slug' );
	if ( is_string( $location_slug ) && '' !== $location_slug ) {
		$input['location_slug'] = $location_slug;
	}

	// Resolve the events blog. The ability and its data live on the events site.
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( is_multisite() && $events_blog_id > 0 && get_current_blog_id() !== $events_blog_id ) {
		// Core parses REST query booleans as true/false strings, not 1/0.
		$input['rollup'] = $input['rollup'] ? 'true' : 'false';
		$result          = ec_cross_site_rest_request(
			'events',
			'GET',
			'/wp-abilities/v1/abilities/extrachill/events-upcoming-counts/run',
			array(
				'query'            => array( 'input' => $input ),
				'target_runtime' => true,
			)
		);
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	// Guard with wp_has_ability() before resolving. switch_to_blog() only
	// changes the DB context — it does NOT load extrachill-events' code.
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/events-upcoming-counts' ) ) {
		return new WP_Error( 'ability_not_found', 'extrachill-events plugin is required.', array( 'status' => 500 ) );
	}

	$ability = wp_get_ability( 'extrachill/events-upcoming-counts' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', 'extrachill-events plugin is required.', array( 'status' => 500 ) );
	}

	$result = $ability->execute( $input );
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

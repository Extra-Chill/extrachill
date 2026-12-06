<?php
/**
 * "Where should my band play?" lookup: thin REST adapter.
 *
 * GET /extrachill/v1/where-to-play?artist=<slug>&city=<slug or "City, ST">
 *
 * Public and read-only. Maps request params onto the extrachill-events
 * `extrachill/booking-intel-query` ability, which owns ranking, server caps,
 * caching and the per-IP rate limit. The ability is registered on the
 * events site only, so the route has events-site affinity. When a request
 * is forwarded there, the verified client IP from the affinity hop is handed
 * to the ability so anonymous lookups are limited per caller, not per
 * loopback address.
 *
 * The city is passed through as a label (`sanitize_text_field`, not
 * `sanitize_title`) so `Charleston, SC` keeps its state; the ability
 * resolves slugs, bare names, `City, ST` and `City, State`.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const EXTRACHILL_API_WHERE_TO_PLAY_ROUTE   = '/extrachill/v1/where-to-play';
const EXTRACHILL_API_WHERE_TO_PLAY_ABILITY = 'extrachill/booking-intel-query';

add_filter( 'ec_route_site_affinity_map', 'extrachill_api_add_where_to_play_route_affinity' );
add_action( 'extrachill_api_register_routes', 'extrachill_api_register_where_to_play_route' );

/**
 * Give the lookup route events-site affinity.
 *
 * @param array $affinity_map Route prefix to site key map.
 * @return array
 */
function extrachill_api_add_where_to_play_route_affinity( $affinity_map ) {
	$affinity_map[ EXTRACHILL_API_WHERE_TO_PLAY_ROUTE ] = 'events';
	return $affinity_map;
}

/** Register the lookup adapter. */
function extrachill_api_register_where_to_play_route() {
	register_rest_route(
		'extrachill/v1',
		'/where-to-play',
		array(
			'methods'               => WP_REST_Server::READABLE,
			'callback'              => 'extrachill_api_where_to_play',
			'permission_callback'   => '__return_true',
			'_extrachill_abilities' => array( EXTRACHILL_API_WHERE_TO_PLAY_ABILITY ),
			'args'                  => array(
				'artist'      => array(
					'required'          => true,
					'type'              => 'string',
					'minLength'         => 1,
					'maxLength'         => 200,
					'sanitize_callback' => 'sanitize_title',
				),
				'city'        => array(
					'required'          => true,
					'type'              => 'string',
					'minLength'         => 1,
					'maxLength'         => 200,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'venue_limit' => array(
					'required' => false,
					'type'     => 'integer',
					'minimum'  => 1,
					'maximum'  => 10,
					'default'  => 8,
				),
				'act_limit'   => array(
					'required' => false,
					'type'     => 'integer',
					'minimum'  => 1,
					'maximum'  => 10,
					'default'  => 8,
				),
			),
		)
	);
}

/**
 * Resolve the caller IP: the verified affinity client when forwarded.
 *
 * @param WP_REST_Request $request Request.
 * @return string
 */
function extrachill_api_where_to_play_client( WP_REST_Request $request ) {
	$context = function_exists( 'extrachill_api_route_affinity_context' ) ? extrachill_api_route_affinity_context( $request ) : array();
	$remote  = sanitize_text_field( (string) ( $context['remote_addr'] ?? '' ) );
	if ( '' !== $remote && false !== filter_var( $remote, FILTER_VALIDATE_IP ) ) {
		return $remote;
	}
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * Run the lookup.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_where_to_play( WP_REST_Request $request ) {
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( EXTRACHILL_API_WHERE_TO_PLAY_ABILITY ) ) {
		return new WP_Error( 'ability_not_found', 'extrachill-events plugin is required.', array( 'status' => 500 ) );
	}
	$ability = wp_get_ability( EXTRACHILL_API_WHERE_TO_PLAY_ABILITY );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', 'extrachill-events plugin is required.', array( 'status' => 500 ) );
	}

	$client = extrachill_api_where_to_play_client( $request );
	$filter = static function () use ( $client ) {
		return $client;
	};
	add_filter( 'extrachill_events_where_to_play_client', $filter );
	try {
		$result = $ability->execute(
			array(
				'artist'      => (string) $request->get_param( 'artist' ),
				'city'        => (string) $request->get_param( 'city' ),
				'venue_limit' => (int) $request->get_param( 'venue_limit' ),
				'act_limit'   => (int) $request->get_param( 'act_limit' ),
			)
		);
	} finally {
		remove_filter( 'extrachill_events_where_to_play_client', $filter );
	}

	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['retry_after'] ) ) {
			return $result;
		}
		$response = rest_convert_error_to_response( $result );
		$response->header( 'Retry-After', (string) (int) $data['retry_after'] );
		return $response;
	}

	return rest_ensure_response( $result );
}

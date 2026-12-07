<?php
/**
 * Team Claims REST API Endpoint
 *
 * POST /wp-json/extrachill/v1/team-claims/run - List or review artist and venue claims
 *
 * Thin transport bridge for the Studio Review tab (extrachill#2291). Artist
 * claims live on the artist site and venue claims on the events site, while
 * Studio is a separate host. This route forwards one call to the owner site's
 * `/wp-abilities/v1` run endpoint for the matching `list-*-claims` or
 * `review-*-claim` ability under the current user. The owner-site abilities
 * stay authoritative: they re-check `review_team_claims` and the claim's
 * `expected_version`, so the bridge only narrows which abilities it forwards.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_team_claims_route' );

/**
 * Owner site, ability, and HTTP method for each claim type and action.
 *
 * The method follows the abilities REST transport: readonly abilities run
 * over GET and destructive ones over DELETE.
 *
 * @return array<string, array<string, array{site: string, ability: string, method: string}>>
 */
function extrachill_api_team_claims_ability_map(): array {
	return array(
		'artist' => array(
			'list'   => array(
				'site'    => 'artist',
				'ability' => 'extrachill/list-artist-claims',
				'method'  => 'GET',
			),
			'review' => array(
				'site'    => 'artist',
				'ability' => 'extrachill/review-artist-claim',
				'method'  => 'DELETE',
			),
		),
		'venue'  => array(
			'list'   => array(
				'site'    => 'events',
				'ability' => 'extrachill/list-venue-claims',
				'method'  => 'GET',
			),
			'review' => array(
				'site'    => 'events',
				'ability' => 'extrachill/review-venue-claim',
				'method'  => 'DELETE',
			),
		),
	);
}

/**
 * Register the team claims bridge route.
 */
function extrachill_api_register_team_claims_route() {
	register_rest_route(
		'extrachill/v1',
		'/team-claims/run',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_team_claims_run',
			'permission_callback' => 'extrachill_api_team_claims_permission',
			'args'                => array(
				'type'   => array(
					'required' => true,
					'type'     => 'string',
					'enum'     => array_keys( extrachill_api_team_claims_ability_map() ),
				),
				'action' => array(
					'required' => true,
					'type'     => 'string',
					'enum'     => array( 'list', 'review' ),
				),
				'input'  => array(
					'type'    => 'object',
					'default' => array(),
				),
			),
		)
	);
}

/**
 * Permission check: the shared `review_team_claims` authority from extrachill-users.
 *
 * @return true|WP_Error
 */
function extrachill_api_team_claims_permission() {
	if ( function_exists( 'ec_users_team_claims_permission' ) ) {
		return ec_users_team_claims_permission();
	}
	return new WP_Error(
		'team_claims_review_unavailable',
		__( 'Team claim review requires Extra Chill Users.', 'extrachill-api' ),
		array( 'status' => 503 )
	);
}

/**
 * The owner-site request for one claim type and action.
 *
 * @param string $type   Claim type: artist or venue.
 * @param string $action Ability action: list or review.
 * @param array  $input  Ability input.
 * @return array{site: string, method: string, path: string, args: array}|WP_Error
 */
function extrachill_api_team_claims_target( string $type, string $action, array $input = array() ) {
	$map = extrachill_api_team_claims_ability_map();
	if ( ! isset( $map[ $type ][ $action ] ) ) {
		return new WP_Error( 'team_claims_invalid_request', __( 'Unknown claim type or action.', 'extrachill-api' ), array( 'status' => 400 ) );
	}
	$target = $map[ $type ][ $action ];
	return array(
		'site'   => $target['site'],
		'method' => $target['method'],
		'path'   => '/wp-abilities/v1/abilities/' . $target['ability'] . '/run',
		'args'   => empty( $input ) ? array() : array( 'query' => array( 'input' => $input ) ),
	);
}

/**
 * POST /team-claims/run
 *
 * @param WP_REST_Request $request Request.
 * @return mixed|WP_Error Ability output or error (status preserved, e.g. 409 on a stale version).
 */
function extrachill_api_team_claims_run( WP_REST_Request $request ) {
	$input  = $request->get_param( 'input' );
	$target = extrachill_api_team_claims_target(
		(string) $request->get_param( 'type' ),
		(string) $request->get_param( 'action' ),
		is_array( $input ) ? $input : array()
	);
	if ( is_wp_error( $target ) ) {
		return $target;
	}
	if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
		return new WP_Error( 'team_claims_bridge_unavailable', __( 'Cross-site requests are unavailable.', 'extrachill-api' ), array( 'status' => 503 ) );
	}
	return ec_cross_site_rest_request( $target['site'], $target['method'], $target['path'], $target['args'] );
}

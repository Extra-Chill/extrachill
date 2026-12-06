<?php
/**
 * Studio bridge to the owner-site team claim abilities (extrachill#2291).
 *
 * Artist claims live on the artist site and venue claims on the events site.
 * Studio is a separate host, so the Review pane posts to one Studio-local
 * route that forwards to the owner site's `/wp-abilities/v1` run endpoint via
 * `ec_cross_site_rest_request()` under the current user. The owner-site
 * abilities stay authoritative: they re-check `review_team_claims` and the
 * claim's `expected_version`, so this bridge only narrows which abilities it
 * will forward to.
 *
 * @package ExtraChillStudio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the current user may review team claims.
 *
 * @return bool
 */
function ec_studio_can_review_claims(): bool {
	return function_exists( 'ec_users_can_review_team_claims' ) && ec_users_can_review_team_claims();
}

/**
 * Owner site, ability, and HTTP method for each claim type and action.
 *
 * The method follows the abilities REST transport: readonly abilities run
 * over GET and destructive ones over DELETE.
 *
 * @return array<string, array<string, array{site: string, ability: string, method: string}>>
 */
function ec_studio_claim_ability_map(): array {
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
 * Permission callback for the claims bridge.
 *
 * @return true|WP_Error
 */
function ec_studio_claims_permission() {
	if ( function_exists( 'ec_users_team_claims_permission' ) ) {
		return ec_users_team_claims_permission();
	}
	return new WP_Error( 'team_claims_review_unavailable', __( 'Team claim review requires Extra Chill Users.', 'extrachill-studio' ), array( 'status' => 503 ) );
}

/**
 * Forward one claim ability run to its owner site.
 *
 * @param string $type   Claim type: artist or venue.
 * @param string $action Ability action: list or review.
 * @param array  $input  Ability input.
 * @return mixed|WP_Error Ability output or error (status preserved, e.g. 409 on a stale version).
 */
function ec_studio_run_claim_ability( string $type, string $action, array $input = array() ) {
	$map = ec_studio_claim_ability_map();
	if ( ! isset( $map[ $type ][ $action ] ) ) {
		return new WP_Error( 'team_claims_invalid_request', __( 'Unknown claim type or action.', 'extrachill-studio' ), array( 'status' => 400 ) );
	}
	if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
		return new WP_Error( 'team_claims_bridge_unavailable', __( 'Cross-site requests are unavailable.', 'extrachill-studio' ), array( 'status' => 503 ) );
	}

	$target = $map[ $type ][ $action ];
	$args   = array();
	if ( ! empty( $input ) ) {
		$args['query'] = array( 'input' => $input );
	}

	return ec_cross_site_rest_request( $target['site'], $target['method'], '/wp-abilities/v1/abilities/' . $target['ability'] . '/run', $args );
}

/**
 * REST callback for the claims bridge.
 *
 * @param WP_REST_Request $request Request.
 * @return mixed|WP_Error
 */
function ec_studio_claims_rest_run( $request ) {
	$input = $request->get_param( 'input' );
	return ec_studio_run_claim_ability(
		(string) $request->get_param( 'type' ),
		(string) $request->get_param( 'action' ),
		is_array( $input ) ? $input : array()
	);
}

/** Register the Studio claims bridge route. */
function ec_studio_register_claims_route(): void {
	register_rest_route(
		'extrachill/v1',
		'/studio/claims/run',
		array(
			'methods'             => 'POST',
			'callback'            => 'ec_studio_claims_rest_run',
			'permission_callback' => 'ec_studio_claims_permission',
			'args'                => array(
				'type'   => array(
					'required' => true,
					'type'     => 'string',
					'enum'     => array_keys( ec_studio_claim_ability_map() ),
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
add_action( 'rest_api_init', 'ec_studio_register_claims_route' );

<?php
/**
 * Social Media REST adapters. Team policy and campaign state live in Extra Chill Socials.
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_socials_routes' );

/** Register the team campaign and recent post routes. */
function extrachill_api_register_socials_routes(): void {
	$routes = array(
		array( '/socials/campaigns', WP_REST_Server::READABLE, 'campaigns-list' ),
		array( '/socials/campaigns', WP_REST_Server::CREATABLE, 'campaigns-save' ),
		array( '/socials/campaigns/disable', WP_REST_Server::CREATABLE, 'campaigns-disable' ),
		array( '/socials/recent-posts', WP_REST_Server::READABLE, 'recent-posts' ),
	);
	foreach ( $routes as list( $path, $method, $operation ) ) {
		$ability = extrachill_api_socials_ability( $operation );
		register_rest_route(
			'extrachill/v1',
			$path,
			array(
				'methods'             => $method,
				'args'                => $ability ? rest_get_endpoint_args_for_schema( $ability->get_input_schema(), $method ) : array(),
				'permission_callback' => 'is_user_logged_in',
				'callback'            => static fn( WP_REST_Request $request ) => extrachill_api_socials_campaign_request( $operation, $request ),
			)
		);
	}
}

/** Resolve the owning plugin's ability if installed. */
function extrachill_api_socials_ability( string $operation ): ?WP_Ability {
	$name = 'extrachill/socials-' . $operation;
	return function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
}

/** Validate the whole payload so unknown campaign keys cannot be dropped silently. */
function extrachill_api_socials_campaign_request( string $operation, WP_REST_Request $request ) {
	$ability = extrachill_api_socials_ability( $operation );
	if ( ! $ability ) {
		return new WP_Error( 'socials_ability_missing', __( 'Social Media is not available on this site.', 'extrachill-api' ), array( 'status' => 501 ) );
	}
	$input = $request->get_params();
	unset( $input['_locale'], $input['rest_route'], $input['_wpnonce'] );
	$valid = rest_validate_value_from_schema( $input, $ability->get_input_schema(), 'input' );
	if ( is_wp_error( $valid ) ) {
		return new WP_Error( $valid->get_error_code(), $valid->get_error_message(), array( 'status' => 400 ) );
	}
	// REST query parameters and form bodies carry integers as strings.
	$input['team_id'] = (int) $input['team_id'];
	if ( true !== $ability->check_permissions( $input ) ) {
		return new WP_Error( 'socials_forbidden', __( 'An active membership on this team is required.', 'extrachill-api' ), array( 'status' => 403 ) );
	}
	$result = $ability->execute( $input );
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

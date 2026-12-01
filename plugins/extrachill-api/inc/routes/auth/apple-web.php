<?php
/**
 * Browser adapter for Sign in with Apple on the community origin.
 *
 * Native Apple sign-in stays on POST /auth/apple; these routes serve the
 * website's redirect flow. Apple returns with a cross-site form POST.
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

/** Register the front-channel start (GET) and form_post callback (POST). */
function extrachill_api_register_auth_apple_web_routes() {
	$routes = array(
		'start'    => WP_REST_Server::READABLE,
		'callback' => WP_REST_Server::CREATABLE,
	);
	foreach ( $routes as $action => $methods ) {
		register_rest_route(
			'extrachill/v1',
			'/auth/apple/web/' . $action,
			array(
				'methods'             => $methods,
				'callback'            => 'extrachill_api_auth_apple_web_' . $action,
				'permission_callback' => 'extrachill_api_auth_apple_web_available',
			)
		);
	}
}
add_action( 'extrachill_api_register_routes', 'extrachill_api_register_auth_apple_web_routes' );

/**
 * Do not run the flow on other subsites, without TLS, unconfigured, or for HEAD probes.
 *
 * @param WP_REST_Request $request Incoming browser request.
 */
function extrachill_api_auth_apple_web_available( WP_REST_Request $request ): bool {
	return 'HEAD' !== $request->get_method()
		&& function_exists( 'ec_apple_web_available' )
		&& ec_apple_web_available();
}

/**
 * Begin an authorization request.
 *
 * @param WP_REST_Request $request Browser request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_auth_apple_web_start( WP_REST_Request $request ) {
	if ( ! function_exists( 'ec_apple_web_start_redirect' ) ) {
		return extrachill_api_auth_oauth_web_dependency_missing();
	}

	$query     = $request->get_query_params();
	$return_to = $query['redirect_to'] ?? '';
	$url       = ec_apple_web_start_redirect( is_string( $return_to ) ? $return_to : '', 'true' === ( $query['from_join'] ?? '' ) );
	return extrachill_api_auth_oauth_web_response( null, 302, $url );
}

/**
 * Hand Apple's form POST to the users service, which validates state before exchanging the code.
 *
 * @param WP_REST_Request $request Apple's form_post request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_auth_apple_web_callback( WP_REST_Request $request ) {
	if ( ! function_exists( 'ec_apple_web_callback_redirect' ) ) {
		return extrachill_api_auth_oauth_web_dependency_missing();
	}

	$body  = $request->get_body_params();
	$state = $body['state'] ?? '';
	$code  = $body['code'] ?? '';
	$code  = ! isset( $body['error'] ) && is_string( $code ) ? $code : '';
	$user  = $body['user'] ?? '';
	$url   = ec_apple_web_callback_redirect(
		is_string( $state ) ? $state : '',
		$code,
		is_string( $user ) ? $user : ''
	);
	// 303 turns Apple's POST into a GET on the destination.
	return extrachill_api_auth_oauth_web_response( null, 303, $url );
}

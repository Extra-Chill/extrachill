<?php
/**
 * Browser adapter for GitHub OAuth on the community origin.
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

/** Register the front-channel routes. The 2FA handoff is shared: see oauth-web.php. */
function extrachill_api_register_auth_github_routes() {
	foreach ( array( 'start', 'callback' ) as $action ) {
		register_rest_route(
			'extrachill/v1',
			'/auth/github/' . $action,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'extrachill_api_auth_github_' . $action,
				'permission_callback' => 'extrachill_api_auth_github_available',
			)
		);
	}
}
add_action( 'extrachill_api_register_routes', 'extrachill_api_register_auth_github_routes' );

/**
 * Do not run the OAuth flow on other subsites, without TLS, or for HEAD probes.
 *
 * @param WP_REST_Request $request Incoming browser request.
 */
function extrachill_api_auth_github_available( WP_REST_Request $request ): bool {
	return 'HEAD' !== $request->get_method()
		&& function_exists( 'ec_github_oauth_available' )
		&& ec_github_oauth_available();
}

/**
 * Begin an authorization request.
 *
 * @param WP_REST_Request $request Browser request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_auth_github_start( WP_REST_Request $request ) {
	if ( ! function_exists( 'ec_github_oauth_start_redirect' ) ) {
		return extrachill_api_auth_oauth_web_dependency_missing();
	}

	$query     = $request->get_query_params();
	$return_to = $query['redirect_to'] ?? '';
	$url       = ec_github_oauth_start_redirect( is_string( $return_to ) ? $return_to : '', 'true' === ( $query['from_join'] ?? '' ) );
	return extrachill_api_auth_oauth_web_response( null, 302, $url );
}

/**
 * Hand GitHub's redirect to the users service, which validates state before exchanging the code.
 *
 * @param WP_REST_Request $request GitHub's redirect request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_auth_github_callback( WP_REST_Request $request ) {
	if ( ! function_exists( 'ec_github_oauth_callback_redirect' ) ) {
		return extrachill_api_auth_oauth_web_dependency_missing();
	}

	$query = $request->get_query_params();
	$state = $query['state'] ?? '';
	$code  = $query['code'] ?? '';
	$code  = ! isset( $query['error'] ) && is_string( $code ) ? $code : '';
	$url   = ec_github_oauth_callback_redirect( is_string( $state ) ? $state : '', $code );
	return extrachill_api_auth_oauth_web_response( null, 302, $url );
}


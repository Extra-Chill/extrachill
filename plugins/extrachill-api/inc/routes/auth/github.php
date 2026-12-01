<?php
/**
 * Browser adapter for GitHub OAuth on the community origin.
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

/** Register the front-channel routes and same-origin 2FA handoff. */
function extrachill_api_register_auth_github_routes() {
	foreach ( array( 'start', 'callback', 'challenge' ) as $action ) {
		register_rest_route(
			'extrachill/v1',
			'/auth/github/' . $action,
			array(
				'methods'             => 'challenge' === $action ? WP_REST_Server::CREATABLE : WP_REST_Server::READABLE,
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
 * Shape a non-cacheable browser response; no token or state may reach a referrer.
 *
 * @param array|null $data   Optional response data.
 * @param int        $status HTTP status.
 * @param string     $url    Optional redirect (fixed provider URL or validated network URL).
 */
function extrachill_api_auth_github_response( ?array $data, int $status, string $url = '' ): WP_REST_Response {
	$response = new WP_REST_Response( $data, $status );
	$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
	$response->header( 'Referrer-Policy', 'no-referrer' );
	if ( '' !== $url ) {
		$response->header( 'Location', wp_sanitize_redirect( $url ) );
	}
	return $response;
}

/**
 * Begin an authorization request.
 *
 * @param WP_REST_Request $request Browser request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_auth_github_start( WP_REST_Request $request ) {
	if ( ! function_exists( 'ec_github_oauth_start_redirect' ) ) {
		return extrachill_api_auth_github_dependency_missing();
	}

	$query     = $request->get_query_params();
	$return_to = $query['redirect_to'] ?? '';
	$url       = ec_github_oauth_start_redirect( is_string( $return_to ) ? $return_to : '', 'true' === ( $query['from_join'] ?? '' ) );
	return extrachill_api_auth_github_response( null, 302, $url );
}

/**
 * Hand GitHub's redirect to the users service, which validates state before exchanging the code.
 *
 * @param WP_REST_Request $request GitHub's redirect request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_auth_github_callback( WP_REST_Request $request ) {
	if ( ! function_exists( 'ec_github_oauth_callback_redirect' ) ) {
		return extrachill_api_auth_github_dependency_missing();
	}

	$query = $request->get_query_params();
	$state = $query['state'] ?? '';
	$code  = $query['code'] ?? '';
	$code  = ! isset( $query['error'] ) && is_string( $code ) ? $code : '';
	$url   = ec_github_oauth_callback_redirect( is_string( $state ) ? $state : '', $code );
	return extrachill_api_auth_github_response( null, 302, $url );
}

/** Error when extrachill-users is not loaded. */
function extrachill_api_auth_github_dependency_missing(): WP_Error {
	return new WP_Error(
		'extrachill_dependency_missing',
		'GitHub sign-in is not available.',
		array( 'status' => 500 )
	);
}

/**
 * Return the pending 2FA challenge only to a same-origin browser request.
 *
 * @param WP_REST_Request $request Login block request.
 */
function extrachill_api_auth_github_challenge( WP_REST_Request $request ): WP_REST_Response {
	// WordPress REST can allow credentialed CORS, so require the origin, not just the cookie.
	$home = wp_parse_url( home_url( '/', 'https' ) );
	if ( empty( $home['host'] ) ) {
		return extrachill_api_auth_github_response( null, 403 );
	}
	$origin = 'https://' . $home['host'] . ( isset( $home['port'] ) && 443 !== $home['port'] ? ':' . $home['port'] : '' );
	if ( $request->get_header( 'origin' ) !== $origin ) {
		return extrachill_api_auth_github_response( null, 403 );
	}

	if ( ! function_exists( 'ec_github_read_login_challenge' ) ) {
		return extrachill_api_auth_github_response( null, 404 );
	}

	$data = ec_github_read_login_challenge();
	return extrachill_api_auth_github_response( $data, null === $data ? 404 : 200 );
}

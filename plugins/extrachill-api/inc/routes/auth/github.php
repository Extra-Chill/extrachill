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
		&& is_ssl()
		&& function_exists( 'ec_is_github_oauth_configured' )
		&& ec_is_github_oauth_configured()
		&& ec_users_is_canonical_google_origin();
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
 */
function extrachill_api_auth_github_start( WP_REST_Request $request ): WP_REST_Response {
	$query     = $request->get_query_params();
	$return_to = $query['redirect_to'] ?? '';
	$url       = ec_github_start_oauth( is_string( $return_to ) ? $return_to : '', 'true' === ( $query['from_join'] ?? '' ) );
	return extrachill_api_auth_github_response( null, 302, is_wp_error( $url ) ? extrachill_api_auth_github_retry_url() : $url );
}

/**
 * Validate the browser-bound callback before exchanging the code.
 *
 * @param WP_REST_Request $request GitHub's redirect request.
 */
function extrachill_api_auth_github_callback( WP_REST_Request $request ): WP_REST_Response {
	$query = $request->get_query_params();
	$state = $query['state'] ?? '';
	$flow  = ec_github_consume_state( is_string( $state ) ? $state : '', ec_github_flow_cookie( EC_GITHUB_STATE_COOKIE ) );
	if ( is_wp_error( $flow ) ) {
		return extrachill_api_auth_github_response( null, 302, extrachill_api_auth_github_retry_url() );
	}

	ec_github_set_flow_cookie( EC_GITHUB_STATE_COOKIE, '', -HOUR_IN_SECONDS );
	$code   = $query['code'] ?? '';
	$result = ! isset( $query['error'] ) && is_string( $code ) && '' !== $code ? ec_github_complete_oauth( $code, $flow ) : ec_github_oauth_error();
	$url    = is_wp_error( $result ) ? extrachill_api_auth_github_retry_url( $flow ) : $result['redirect_url'];
	return extrachill_api_auth_github_response( null, 302, $url );
}

/**
 * Send failures back to the login block without exposing upstream errors.
 *
 * @param array $flow Validated flow when available.
 */
function extrachill_api_auth_github_retry_url( array $flow = array() ): string {
	$url = ec_users_login_url_with_redirect( home_url( '/login/' ), $flow['return_to'] ?? '' );
	if ( ! empty( $flow['from_join'] ) ) {
		$url = add_query_arg( 'from_join', 'true', $url );
	}
	return add_query_arg( 'github_error', '1', $url );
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

	$data = ec_github_read_login_challenge();
	return extrachill_api_auth_github_response( $data, null === $data ? 404 : 200 );
}

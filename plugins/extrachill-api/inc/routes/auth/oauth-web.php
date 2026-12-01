<?php
/**
 * Shared browser OAuth transport: response shaping and the same-origin
 * two-step sign-in handoff used by GitHub and Apple web sign-in.
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

/** Register the same-origin 2FA handoff. */
function extrachill_api_register_auth_oauth_web_routes() {
	register_rest_route(
		'extrachill/v1',
		'/auth/oauth/challenge',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_auth_oauth_challenge',
			'permission_callback' => 'extrachill_api_auth_oauth_challenge_available',
		)
	);
}
add_action( 'extrachill_api_register_routes', 'extrachill_api_register_auth_oauth_web_routes' );

/** The handoff only runs on the canonical login origin over TLS. */
function extrachill_api_auth_oauth_challenge_available(): bool {
	return function_exists( 'ec_oauth_web_origin_available' ) && ec_oauth_web_origin_available();
}

/**
 * Shape a non-cacheable browser response; no token or state may reach a referrer.
 *
 * @param array|null $data   Optional response data.
 * @param int        $status HTTP status.
 * @param string     $url    Optional redirect (fixed provider URL or validated network URL).
 */
function extrachill_api_auth_oauth_web_response( ?array $data, int $status, string $url = '' ): WP_REST_Response {
	$response = new WP_REST_Response( $data, $status );
	$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
	$response->header( 'Referrer-Policy', 'no-referrer' );
	if ( '' !== $url ) {
		$response->header( 'Location', wp_sanitize_redirect( $url ) );
	}
	return $response;
}

/** Error when extrachill-users is not loaded. */
function extrachill_api_auth_oauth_web_dependency_missing(): WP_Error {
	return new WP_Error(
		'extrachill_dependency_missing',
		'Sign-in is not available.',
		array( 'status' => 500 )
	);
}

/**
 * Return the pending 2FA challenge only to a same-origin browser request.
 *
 * @param WP_REST_Request $request Login block request.
 */
function extrachill_api_auth_oauth_challenge( WP_REST_Request $request ): WP_REST_Response {
	// WordPress REST can allow credentialed CORS, so require the origin, not just the cookie.
	$home = wp_parse_url( home_url( '/', 'https' ) );
	if ( empty( $home['host'] ) ) {
		return extrachill_api_auth_oauth_web_response( null, 403 );
	}
	$origin = 'https://' . $home['host'] . ( isset( $home['port'] ) && 443 !== $home['port'] ? ':' . $home['port'] : '' );
	if ( $request->get_header( 'origin' ) !== $origin ) {
		return extrachill_api_auth_oauth_web_response( null, 403 );
	}

	if ( ! function_exists( 'ec_oauth_web_read_challenge' ) ) {
		return extrachill_api_auth_oauth_web_response( null, 404 );
	}

	$data = ec_oauth_web_read_challenge();
	return extrachill_api_auth_oauth_web_response( $data, null === $data ? 404 : 200 );
}

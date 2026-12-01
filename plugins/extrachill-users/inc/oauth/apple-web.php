<?php
/**
 * Sign in with Apple for the Extra Chill web login.
 *
 * Authorization-code flow on the canonical community origin using the Apple
 * Services ID (extrachill_apple_client_id). Apple returns to the callback with
 * a cross-site form POST, so the browser binding cookie is SameSite=None. The
 * code is exchanged server-side with the ES256 client secret; the returned
 * identity token is verified with the same ec_verify_apple_token() the native
 * app uses, including the nonce, and the refresh token is stored so account
 * deletion can revoke it.
 *
 * @package ExtraChill\Users\OAuth
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/apple-token-revocation.php';

const EC_APPLE_STATE_COOKIE = '__Host-ec_apple_oauth';

/** Whether the Services ID and the server signing credentials are all set. */
function ec_is_apple_web_configured(): bool {
	return function_exists( 'ec_is_apple_server_credentials_configured' )
		&& ec_is_apple_server_credentials_configured();
}

/** Whether Apple web sign-in can run on this request's site. */
function ec_apple_web_available(): bool {
	return ec_is_apple_web_configured() && ec_oauth_web_origin_available();
}

/**
 * Canonical-origin Apple web route.
 *
 * @param string $action Start or callback.
 */
function ec_apple_web_url( string $action ): string {
	return ec_oauth_web_route_url( 'apple/web/' . $action );
}

/**
 * Browser entry point for the login block, carrying only a safe continuation.
 *
 * @param string $return_to Post-login destination.
 * @param bool   $from_join Whether to require artist onboarding.
 */
function ec_apple_web_signin_url( string $return_to, bool $from_join ): string {
	if ( ! ec_is_apple_web_configured() ) {
		return '';
	}

	$url = ec_apple_web_url( 'start' );
	if ( '' === $url ) {
		return '';
	}

	if ( ec_users_is_valid_return_to_url( $return_to ) ) {
		$url = add_query_arg( 'redirect_to', rawurlencode( $return_to ), $url );
	}
	return $from_join ? add_query_arg( 'from_join', 'true', $url ) : $url;
}

/** Browser-safe error, never including a code, token, or Apple response. */
function ec_apple_web_error(): WP_Error {
	return new WP_Error( 'apple_signin_failed', __( 'Apple sign-in could not be completed. Please try again.', 'extrachill-users' ) );
}

/**
 * Login-block URL for a failed attempt.
 *
 * @param array $flow Validated flow when available.
 */
function ec_apple_web_retry_url( array $flow = array() ): string {
	return ec_oauth_web_login_url( $flow, 'apple_error' );
}

/**
 * Persist a short-lived flow and return Apple's authorization URL.
 *
 * @param string $return_to Post-login destination.
 * @param bool   $from_join Whether to require artist onboarding.
 * @return string|WP_Error
 */
function ec_apple_web_start_oauth( string $return_to, bool $from_join ) {
	$nonce = bin2hex( random_bytes( 32 ) );
	$state = ec_oauth_web_begin_flow(
		'ec_apple_state_',
		EC_APPLE_STATE_COOKIE,
		array(
			'nonce'     => $nonce,
			'return_to' => ec_users_is_valid_return_to_url( $return_to ) ? esc_url_raw( $return_to ) : '',
			'from_join' => $from_join,
		),
		10 * MINUTE_IN_SECONDS,
		'None'
	);
	if ( false === $state ) {
		return ec_apple_web_error();
	}

	return 'https://appleid.apple.com/auth/authorize?' . http_build_query(
		array(
			'client_id'     => trim( (string) get_site_option( 'extrachill_apple_client_id', '' ) ),
			'redirect_uri'  => ec_apple_web_url( 'callback' ),
			'response_type' => 'code',
			'response_mode' => 'form_post',
			'scope'         => 'name email',
			'state'         => $state,
			// ec_verify_apple_token() compares the claim with sha256( raw nonce ).
			'nonce'         => hash( 'sha256', $nonce ),
		),
		'',
		'&',
		PHP_QUERY_RFC3986
	);
}

/**
 * Creation-only name from Apple's first-authorization `user` form field.
 *
 * @param string $user_json Raw JSON posted by Apple, or empty.
 * @return array given_name and family_name when present.
 */
function ec_apple_web_profile( string $user_json ): array {
	$user = json_decode( $user_json, true );
	$name = is_array( $user ) && is_array( $user['name'] ?? null ) ? $user['name'] : array();
	return array(
		'given_name'  => is_string( $name['firstName'] ?? null ) ? $name['firstName'] : '',
		'family_name' => is_string( $name['lastName'] ?? null ) ? $name['lastName'] : '',
	);
}

/**
 * Exchange the code, verify the identity, and sign in.
 *
 * @param string $code      Authorization code.
 * @param array  $flow      Consumed server-side flow.
 * @param string $user_json Apple's first-authorization `user` field.
 * @return array|WP_Error Redirect for the browser.
 */
function ec_apple_web_complete_oauth( string $code, array $flow, string $user_json = '' ) {
	$client_id = trim( (string) get_site_option( 'extrachill_apple_client_id', '' ) );
	$secret    = extrachill_users_apple_client_secret( $client_id );
	if ( is_wp_error( $secret ) || '' === $secret ) {
		return ec_apple_web_error();
	}

	$response = wp_remote_post(
		'https://appleid.apple.com/auth/token',
		array(
			'redirection' => 0,
			'headers'     => array( 'Accept' => 'application/json' ),
			'body'        => array(
				'client_id'     => $client_id,
				'client_secret' => $secret,
				'code'          => $code,
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => ec_apple_web_url( 'callback' ),
			),
		)
	);
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return ec_apple_web_error();
	}
	$token    = json_decode( wp_remote_retrieve_body( $response ), true );
	$id_token = is_array( $token ) && is_string( $token['id_token'] ?? null ) ? $token['id_token'] : '';
	if ( '' === $id_token ) {
		return ec_apple_web_error();
	}

	$identity = ec_verify_apple_token( $id_token, (string) $flow['nonce'] );
	if ( is_wp_error( $identity ) ) {
		return ec_apple_web_error();
	}

	$registration = array(
		'registration_source' => 'web',
		'registration_method' => 'apple',
		'registration_page'   => $flow['return_to'],
	);
	$result       = ec_oauth_apple_user( $identity, ec_apple_web_profile( $user_json ), $registration );
	if ( is_wp_error( $result ) ) {
		return ec_apple_web_error();
	}

	// Lets account deletion revoke the Apple grant (apple-token-revocation.php).
	if ( is_string( $token['refresh_token'] ?? null ) && '' !== $token['refresh_token'] ) {
		update_user_meta( (int) $result['user_id'], EXTRACHILL_USERS_APPLE_REFRESH_TOKEN_META_KEY, $token['refresh_token'] );
	}

	$device_id = wp_generate_uuid4();
	$login     = ec_oauth_complete_token_login(
		$result,
		$device_id,
		array(
			'device_name'          => 'Apple web sign-in',
			'set_cookie'           => true,
			'remember'             => true,
			'from_join'            => $flow['from_join'],
			'success_redirect_url' => $flow['return_to'],
			'registration_method'  => 'apple',
		),
		$registration
	);
	if ( is_wp_error( $login ) ) {
		return ec_apple_web_error();
	}

	if ( ! empty( $login['challenge_required'] ) ) {
		$staged = ec_oauth_web_stage_challenge( $login, $device_id, $flow );
		return false === $staged ? ec_apple_web_error() : $staged;
	}
	// This browser adapter never sends the shared service's access or refresh tokens.
	return array( 'redirect_url' => $login['redirect_url'] );
}

/**
 * Start entry point: Apple's authorization URL, or the retry URL on failure.
 *
 * @param string $return_to Requested post-login destination.
 * @param bool   $from_join Whether to require artist onboarding.
 */
function ec_apple_web_start_redirect( string $return_to, bool $from_join ): string {
	$url = ec_apple_web_start_oauth( $return_to, $from_join );
	return is_wp_error( $url ) ? ec_apple_web_retry_url() : $url;
}

/**
 * Callback entry point for Apple's form POST.
 *
 * @param string $state     Provider callback state.
 * @param string $code      Authorization code; empty when Apple reported an error.
 * @param string $user_json First-authorization `user` field, or empty.
 */
function ec_apple_web_callback_redirect( string $state, string $code, string $user_json = '' ): string {
	$flow = ec_oauth_web_consume_flow( 'ec_apple_state_', $state, ec_oauth_web_cookie( EC_APPLE_STATE_COOKIE ) );
	if ( false === $flow ) {
		return ec_apple_web_retry_url();
	}

	ec_oauth_web_set_cookie( EC_APPLE_STATE_COOKIE, '', -HOUR_IN_SECONDS, 'None' );
	$result = '' !== $code ? ec_apple_web_complete_oauth( $code, $flow, $user_json ) : ec_apple_web_error();
	return is_wp_error( $result ) ? ec_apple_web_retry_url( $flow ) : $result['redirect_url'];
}

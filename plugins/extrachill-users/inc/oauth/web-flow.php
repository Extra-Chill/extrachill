<?php
/**
 * Shared browser redirect flow for web OAuth providers (GitHub, Apple).
 *
 * Providers own their authorization request, code exchange and identity
 * rules. This file owns what they have in common: a short-lived server-side
 * flow bound to the browser by a host-only cookie, the login-block return
 * URL, and the two-step sign-in handoff back to the login block.
 *
 * @package ExtraChill\Users\OAuth
 */

defined( 'ABSPATH' ) || exit;

const EC_OAUTH_CHALLENGE_COOKIE = '__Host-ec_oauth_challenge';

/**
 * Set or clear a host-only browser binding.
 *
 * @param string $name     Cookie name.
 * @param string $value    Opaque browser secret; empty clears the cookie.
 * @param int    $ttl      Lifetime in seconds.
 * @param string $samesite Lax for top-level GET callbacks, None for cross-site form_post callbacks.
 */
function ec_oauth_web_set_cookie( string $name, string $value, int $ttl, string $samesite = 'Lax' ): bool {
	$attributes = array(
		'expires'  => time() + $ttl,
		'path'     => '/',
		'secure'   => true,
		'httponly' => true,
		'samesite' => 'None' === $samesite ? 'None' : 'Lax',
	);

	/**
	 * Short-circuits a browser-binding cookie, as `send_auth_cookies` does for core's cookies.
	 *
	 * @param bool|null $sent       Null to send the header, or the result to report instead.
	 * @param string    $name       Cookie name.
	 * @param string    $value      Cookie value; empty clears the cookie.
	 * @param array     $attributes setcookie() options.
	 */
	$sent = apply_filters( 'ec_oauth_web_pre_set_cookie', null, $name, $value, $attributes );
	return null === $sent ? setcookie( $name, $value, $attributes ) : (bool) $sent;
}

/**
 * Read an opaque OAuth cookie. Callers check it against stored flow data.
 *
 * @param string $name Cookie name.
 */
function ec_oauth_web_cookie( string $name ): string {
	return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
}

/**
 * Persist a flow keyed by a fresh state and bind it to this browser.
 *
 * @param string $prefix   Transient prefix, e.g. ec_apple_state_.
 * @param string $cookie   Browser-binding cookie name.
 * @param array  $flow     Provider flow data (return_to, from_join, secrets).
 * @param int    $ttl      Lifetime in seconds.
 * @param string $samesite Cookie SameSite mode.
 * @return string|false State to send to the provider, or false on failure.
 */
function ec_oauth_web_begin_flow( string $prefix, string $cookie, array $flow, int $ttl, string $samesite = 'Lax' ) {
	$state   = bin2hex( random_bytes( 32 ) );
	$browser = bin2hex( random_bytes( 32 ) );
	$flow    = array_merge(
		$flow,
		array(
			'browser_hash' => hash( 'sha256', $browser ),
			'expires_at'   => time() + $ttl,
		)
	);
	if ( ! set_site_transient( $prefix . hash( 'sha256', $state ), $flow, $ttl ) || ! ec_oauth_web_set_cookie( $cookie, $browser, $ttl, $samesite ) ) {
		return false;
	}
	return $state;
}

/**
 * Validate and consume a state before contacting the provider or resolving an account.
 *
 * @param string $prefix  Transient prefix used by ec_oauth_web_begin_flow().
 * @param string $state   Provider callback state.
 * @param string $browser Browser binding from the host-only cookie.
 * @return array|false Stored flow, or false when missing, expired, replayed, or from another browser.
 */
function ec_oauth_web_consume_flow( string $prefix, string $state, string $browser ) {
	if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $state ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $browser ) ) {
		return false;
	}

	$key  = $prefix . hash( 'sha256', $state );
	$flow = get_site_transient( $key );
	if ( ! is_array( $flow ) || $flow['expires_at'] <= time() || ! hash_equals( $flow['browser_hash'], hash( 'sha256', $browser ) ) || ! delete_site_transient( $key ) ) {
		return false;
	}
	return $flow;
}

/**
 * Login-block URL carrying the flow's destination, join intent, and one UI flag.
 *
 * @param array  $flow Validated flow when available.
 * @param string $flag Query flag, e.g. apple_error or oauth_challenge.
 */
function ec_oauth_web_login_url( array $flow, string $flag ): string {
	$url = ec_users_login_url_with_redirect( home_url( '/login/' ), $flow['return_to'] ?? '' );
	if ( ! empty( $flow['from_join'] ) ) {
		$url = add_query_arg( 'from_join', 'true', $url );
	}
	return add_query_arg( $flag, '1', $url );
}

/**
 * Resume the login block's two-step sign-in without putting a credential in a URL.
 *
 * @param array  $challenge Shared login continuation response.
 * @param string $device_id Device UUID bound to the continuation.
 * @param array  $flow      Consumed server-side flow.
 * @return array|false Redirect to the login block, or false on failure.
 */
function ec_oauth_web_stage_challenge( array $challenge, string $device_id, array $flow ) {
	$ttl    = 5 * MINUTE_IN_SECONDS;
	$handle = bin2hex( random_bytes( 32 ) );
	$data   = array(
		'challenge'   => $challenge,
		'deviceId'    => $device_id,
		'continueUrl' => rest_url( 'extrachill/v1/auth/login/continue' ),
	);
	if ( ! set_site_transient( 'ec_oauth_challenge_' . hash( 'sha256', $handle ), $data, $ttl ) || ! ec_oauth_web_set_cookie( EC_OAUTH_CHALLENGE_COOKIE, $handle, $ttl ) ) {
		return false;
	}
	return array( 'redirect_url' => ec_oauth_web_login_url( $flow, 'oauth_challenge' ) );
}

/** Load the browser-bound challenge on the canonical login page only. */
function ec_oauth_web_read_challenge(): ?array {
	$handle = ec_oauth_web_cookie( EC_OAUTH_CHALLENGE_COOKIE );
	if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $handle ) ) {
		return null;
	}

	$data = get_site_transient( 'ec_oauth_challenge_' . hash( 'sha256', $handle ) );
	return is_array( $data ) ? $data : null;
}

/** Whether a browser OAuth handoff can run here: canonical login origin over TLS. */
function ec_oauth_web_origin_available(): bool {
	return is_ssl()
		&& function_exists( 'ec_users_is_canonical_google_origin' )
		&& ec_users_is_canonical_google_origin();
}

/**
 * Canonical-origin REST URL for a web OAuth route, never the caller's subsite.
 *
 * @param string $path Route path under extrachill/v1/auth/.
 */
function ec_oauth_web_route_url( string $path ): string {
	$community_id = (int) ec_get_blog_id( 'community' );
	return $community_id ? get_rest_url( $community_id, 'extrachill/v1/auth/' . $path, 'https' ) : '';
}

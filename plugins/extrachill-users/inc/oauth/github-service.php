<?php
/**
 * GitHub OAuth for the Extra Chill web login.
 *
 * @package ExtraChill\Users\OAuth
 */

defined( 'ABSPATH' ) || exit;

const EC_GITHUB_STATE_COOKIE     = '__Host-ec_github_oauth';
const EC_GITHUB_CHALLENGE_COOKIE = '__Host-ec_github_challenge';

/** Whether both network-level GitHub OAuth App credentials are set. */
function ec_is_github_oauth_configured(): bool {
	return '' !== trim( (string) get_site_option( 'extrachill_github_client_id', '' ) )
		&& '' !== trim( (string) get_site_option( 'extrachill_github_client_secret', '' ) );
}

/**
 * Build a GitHub auth route on the community origin, never the caller's subsite.
 *
 * @param string $action Start or callback.
 */
function ec_github_oauth_url( string $action ): string {
	$community_id = (int) ec_get_blog_id( 'community' );
	return $community_id ? get_rest_url( $community_id, 'extrachill/v1/auth/github/' . $action, 'https' ) : '';
}

/**
 * Build the browser entry point, carrying only a safe continuation.
 *
 * @param string $return_to Post-login destination.
 * @param bool   $from_join Whether to require artist onboarding.
 */
function ec_github_signin_url( string $return_to, bool $from_join ): string {
	if ( ! ec_is_github_oauth_configured() ) {
		return '';
	}

	$url = ec_github_oauth_url( 'start' );
	if ( '' === $url ) {
		return '';
	}

	if ( ec_users_is_valid_return_to_url( $return_to ) ) {
		$url = add_query_arg( 'redirect_to', rawurlencode( $return_to ), $url );
	}
	return $from_join ? add_query_arg( 'from_join', 'true', $url ) : $url;
}

/**
 * Set or clear a host-only browser binding. Lax permits GitHub's top-level GET.
 *
 * @param string $name  Cookie name.
 * @param string $value Opaque browser secret; empty clears the cookie.
 * @param int    $ttl   Lifetime in seconds.
 */
function ec_github_set_flow_cookie( string $name, string $value, int $ttl ): bool {
	return setcookie(
		$name,
		$value,
		array(
			'expires'  => time() + $ttl,
			'path'     => '/',
			'secure'   => true,
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
}

/**
 * Read an opaque GitHub OAuth cookie. The service checks it against stored flow data.
 *
 * @param string $name Cookie name.
 */
function ec_github_flow_cookie( string $name ): string {
	return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
}

/**
 * Persist a short-lived OAuth flow and return the provider authorization URL.
 *
 * @param string $return_to Post-login destination.
 * @param bool   $from_join Whether to require artist onboarding.
 * @return string|WP_Error
 */
function ec_github_start_oauth( string $return_to, bool $from_join ) {
	$ttl     = 10 * MINUTE_IN_SECONDS;
	$state   = bin2hex( random_bytes( 32 ) );
	$browser = bin2hex( random_bytes( 32 ) );
	$pkce    = bin2hex( random_bytes( 32 ) );
	$key     = 'ec_github_state_' . hash( 'sha256', $state );
	$flow    = array(
		'browser_hash' => hash( 'sha256', $browser ),
		'pkce'         => $pkce,
		'return_to'    => ec_users_is_valid_return_to_url( $return_to ) ? esc_url_raw( $return_to ) : '',
		'from_join'    => $from_join,
		'expires_at'   => time() + $ttl,
	);
	if ( ! set_site_transient( $key, $flow, $ttl ) || ! ec_github_set_flow_cookie( EC_GITHUB_STATE_COOKIE, $browser, $ttl ) ) {
		return ec_github_oauth_error();
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE S256 uses base64url.
	$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $pkce, true ) ), '+/', '-_' ), '=' );
	return 'https://github.com/login/oauth/authorize?' . http_build_query(
		array(
			'client_id'             => trim( (string) get_site_option( 'extrachill_github_client_id', '' ) ),
			'redirect_uri'          => ec_github_oauth_url( 'callback' ),
			'scope'                 => 'user:email',
			'state'                 => $state,
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
		),
		'',
		'&',
		PHP_QUERY_RFC3986
	);
}

/**
 * Validate and consume state before contacting GitHub or resolving an account.
 *
 * @param string $state   Provider callback state.
 * @param string $browser Browser binding from the host-only cookie.
 * @return array|WP_Error
 */
function ec_github_consume_state( string $state, string $browser ) {
	if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $state ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $browser ) ) {
		return ec_github_oauth_error();
	}

	$key  = 'ec_github_state_' . hash( 'sha256', $state );
	$flow = get_site_transient( $key );
	if ( ! is_array( $flow ) || $flow['expires_at'] <= time() || ! hash_equals( $flow['browser_hash'], hash( 'sha256', $browser ) ) || ! delete_site_transient( $key ) ) {
		return ec_github_oauth_error();
	}
	return $flow;
}

/** Browser-safe error, never including a code, token, or GitHub response. */
function ec_github_oauth_error(): WP_Error {
	return new WP_Error( 'github_signin_failed', __( 'GitHub sign-in could not be completed. Please try again.', 'extrachill-users' ) );
}

/**
 * Decode a successful provider response without exposing the response body.
 *
 * @param array|WP_Error $response WordPress HTTP response.
 */
function ec_github_response_data( $response ): array {
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return array();
	}
	$data = json_decode( wp_remote_retrieve_body( $response ), true, 512, JSON_BIGINT_AS_STRING );
	return is_array( $data ) ? $data : array();
}

/**
 * Exchange the code on the server and resolve the immutable GitHub identity.
 *
 * @param string $code Authorization code.
 * @param array  $flow Consumed server-side flow.
 * @return array|WP_Error
 */
function ec_github_complete_oauth( string $code, array $flow ) {
	$token  = ec_github_response_data(
		wp_remote_post(
			'https://github.com/login/oauth/access_token',
			array(
				'redirection' => 0,
				'headers'     => array( 'Accept' => 'application/json' ),
				'body'        => array(
					'client_id'     => trim( (string) get_site_option( 'extrachill_github_client_id', '' ) ),
					'client_secret' => trim( (string) get_site_option( 'extrachill_github_client_secret', '' ) ),
					'code'          => $code,
					'code_verifier' => $flow['pkce'],
					'redirect_uri'  => ec_github_oauth_url( 'callback' ),
				),
			)
		)
	);
	$access = $token['access_token'] ?? '';
	if ( ! is_string( $access ) || ! preg_match( '/\A[A-Za-z0-9_]+\z/', $access ) ) {
		return ec_github_oauth_error();
	}

	$args    = array(
		'redirection' => 0,
		'headers'     => array(
			'Accept'        => 'application/vnd.github+json',
			'Authorization' => 'Bearer ' . $access,
			'User-Agent'    => 'ExtraChill',
		),
	);
	$profile = ec_github_response_data( wp_remote_get( 'https://api.github.com/user', $args ) );
	$id      = $profile['id'] ?? '';
	if ( ( ! is_int( $id ) && ! is_string( $id ) ) || ! preg_match( '/\A[1-9][0-9]*\z/', (string) $id ) ) {
		return ec_github_oauth_error();
	}

	$registration = array(
		'registration_source' => 'web',
		'registration_method' => 'github',
		'registration_page'   => $flow['return_to'],
	);
	// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Provider identity is stored in usermeta, as with Google and Apple.
	$users = get_users(
		array(
			'blog_id'    => 0,
			'meta_key'   => 'github_user_id',
			'meta_value' => (string) $id,
			'number'     => 2,
		)
	);
	// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	if ( count( $users ) > 1 ) {
		return ec_github_oauth_error();
	}
	if ( $users ) {
		$result = array(
			'user_id' => $users[0]->ID,
			'user'    => $users[0],
			'is_new'  => false,
		);
	} else {
		$emails = ec_github_response_data( wp_remote_get( 'https://api.github.com/user/emails?per_page=100', $args ) );
		$result = ec_github_link_or_create_user( (string) $id, $emails, $flow['from_join'], $registration );
	}

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$device_id = wp_generate_uuid4();
	$login     = ec_oauth_complete_token_login(
		$result,
		$device_id,
		array(
			'device_name'          => 'GitHub web sign-in',
			'set_cookie'           => true,
			'remember'             => true,
			'from_join'            => $flow['from_join'],
			'success_redirect_url' => $flow['return_to'],
			'registration_method'  => 'github',
		),
		$registration
	);
	if ( is_wp_error( $login ) ) {
		return $login;
	}

	if ( ! empty( $login['challenge_required'] ) ) {
		return ec_github_stage_login_challenge( $login, $device_id, $flow );
	}
	// This browser adapter never sends the shared service's access or refresh tokens.
	return array( 'redirect_url' => $login['redirect_url'] );
}

/**
 * Resolve an unlinked ID using only the verified primary email from /user/emails.
 *
 * @param string $id           Verified GitHub numeric ID.
 * @param array  $emails       GitHub email records.
 * @param bool   $from_join    Whether this is a join-flow registration.
 * @param array  $registration Registration attribution.
 * @return array|WP_Error
 */
function ec_github_link_or_create_user( string $id, array $emails, bool $from_join, array $registration ) {
	$email = '';
	foreach ( $emails as $record ) {
		if ( is_array( $record ) && true === ( $record['primary'] ?? false ) && true === ( $record['verified'] ?? false ) && is_string( $record['email'] ?? null ) && is_email( $record['email'] ) ) {
			$email = $record['email'];
			break;
		}
	}
	if ( '' === $email ) {
		return ec_github_oauth_error();
	}

	$user   = get_user_by( 'email', $email );
	$is_new = ! $user;
	if ( $user ) {
		// Never replace a different GitHub identity on an already-linked account.
		$linked = (string) get_user_meta( $user->ID, 'github_user_id', true );
		if ( '' !== $linked && $linked !== $id ) {
			return ec_github_oauth_error();
		}
	} else {
		$user_id = apply_filters(
			'extrachill_create_community_user',
			false,
			array_merge(
				$registration,
				array(
					'username'  => ec_generate_username_from_email( $email ),
					'password'  => wp_generate_password( 24, true, true ),
					'email'     => $email,
					'from_join' => $from_join,
				)
			)
		);
		$user    = is_numeric( $user_id ) ? get_user_by( 'id', (int) $user_id ) : false;
		if ( ! $user ) {
			return ec_github_oauth_error();
		}
	}

	if ( ! add_user_meta( $user->ID, 'github_user_id', $id, true ) && get_user_meta( $user->ID, 'github_user_id', true ) !== $id ) {
		return ec_github_oauth_error();
	}
	return array(
		'user_id' => $user->ID,
		'user'    => $user,
		'is_new'  => $is_new,
	);
}

/**
 * Resume the shared login block's 2FA step without putting a credential in a URL.
 *
 * @param array  $challenge Shared login continuation response.
 * @param string $device_id Device UUID bound to the continuation.
 * @param array  $flow      Consumed server-side flow.
 * @return array|WP_Error
 */
function ec_github_stage_login_challenge( array $challenge, string $device_id, array $flow ) {
	$ttl    = 5 * MINUTE_IN_SECONDS;
	$handle = bin2hex( random_bytes( 32 ) );
	$data   = array(
		'challenge'   => $challenge,
		'deviceId'    => $device_id,
		'continueUrl' => rest_url( 'extrachill/v1/auth/login/continue' ),
	);
	if ( ! set_site_transient( 'ec_github_challenge_' . hash( 'sha256', $handle ), $data, $ttl ) || ! ec_github_set_flow_cookie( EC_GITHUB_CHALLENGE_COOKIE, $handle, $ttl ) ) {
		return ec_github_oauth_error();
	}

	$url = ec_users_login_url_with_redirect( home_url( '/login/' ), $flow['return_to'] );
	if ( $flow['from_join'] ) {
		$url = add_query_arg( 'from_join', 'true', $url );
	}
	return array( 'redirect_url' => add_query_arg( 'github_challenge', '1', $url ) );
}

/** Load the browser-bound challenge on the canonical login page only. */
function ec_github_read_login_challenge(): ?array {
	$handle = ec_github_flow_cookie( EC_GITHUB_CHALLENGE_COOKIE );
	if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $handle ) ) {
		return null;
	}

	$data = get_site_transient( 'ec_github_challenge_' . hash( 'sha256', $handle ) );
	return is_array( $data ) ? $data : null;
}

/** Whether GitHub sign-in can run on this request's site (canonical origin, TLS, configured). */
function ec_github_oauth_available(): bool {
	return is_ssl()
		&& ec_is_github_oauth_configured()
		&& function_exists( 'ec_users_is_canonical_google_origin' )
		&& ec_users_is_canonical_google_origin();
}

/**
 * Login-block URL for a failed attempt, without exposing upstream errors.
 *
 * @param array $flow Validated flow when available.
 */
function ec_github_oauth_retry_url( array $flow = array() ): string {
	$url = ec_users_login_url_with_redirect( home_url( '/login/' ), $flow['return_to'] ?? '' );
	if ( ! empty( $flow['from_join'] ) ) {
		$url = add_query_arg( 'from_join', 'true', $url );
	}
	return add_query_arg( 'github_error', '1', $url );
}

/**
 * Start entry point: provider authorization URL, or the retry URL on failure.
 *
 * @param string $return_to Requested post-login destination.
 * @param bool   $from_join Whether to require artist onboarding.
 */
function ec_github_oauth_start_redirect( string $return_to, bool $from_join ): string {
	$url = ec_github_start_oauth( $return_to, $from_join );
	return is_wp_error( $url ) ? ec_github_oauth_retry_url() : $url;
}

/**
 * Callback entry point: validate the browser-bound state, exchange the code,
 * sign in, and return where the browser should go next.
 *
 * @param string $state Provider callback state.
 * @param string $code  Authorization code; empty when GitHub reported an error.
 */
function ec_github_oauth_callback_redirect( string $state, string $code ): string {
	$flow = ec_github_consume_state( $state, ec_github_flow_cookie( EC_GITHUB_STATE_COOKIE ) );
	if ( is_wp_error( $flow ) ) {
		return ec_github_oauth_retry_url();
	}

	ec_github_set_flow_cookie( EC_GITHUB_STATE_COOKIE, '', -HOUR_IN_SECONDS );
	$result = '' !== $code ? ec_github_complete_oauth( $code, $flow ) : ec_github_oauth_error();
	return is_wp_error( $result ) ? ec_github_oauth_retry_url( $flow ) : $result['redirect_url'];
}

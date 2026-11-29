<?php
/** Browser SSO for the mapped Link Pages host. */

defined( 'ABSPATH' ) || exit;

const EC_LINK_EDITOR_HINT_COOKIE = 'ec_link_editor';

/**
 * Scheme the Link Pages site is configured to serve.
 *
 * Production is HTTPS and requires TLS end to end; a disposable HTTP rig keeps
 * the same flow without the Secure-only cookie prefix.
 */
function ec_network_link_session_scheme(): string {
	$scheme = wp_parse_url( (string) ec_get_site_url( 'link_pages' ), PHP_URL_SCHEME );
	return 'http' === $scheme ? 'http' : 'https';
}

/** Whether this request satisfies the configured transport security. */
function ec_network_link_session_transport_ok(): bool {
	return 'http' === ec_network_link_session_scheme() || is_ssl();
}

/** Browser-state cookie name (`__Host-` needs Secure, so only on HTTPS). */
function ec_network_link_session_state_cookie(): string {
	return 'https' === ec_network_link_session_scheme() ? '__Host-ec_link_session_state' : 'ec_link_session_state';
}

/** Set or clear the host-only browser-state cookie. */
function ec_network_link_session_set_state_cookie( string $value, int $expires ): void {
	ec_network_link_session_set_cookie( ec_network_link_session_state_cookie(), $value, $expires );
}

/** Host-only marker read by /edit and by the cacheable public pencil. */
function ec_network_link_signed_out_cookie(): string {
	return 'https' === ec_network_link_session_scheme() ? '__Host-ec_link_signed_out' : 'ec_link_signed_out';
}

function ec_network_link_is_signed_out(): bool {
	return isset( $_COOKIE[ ec_network_link_signed_out_cookie() ] );
}

/**
 * A signed-in Link Pages session is an editor signal for the public pencil.
 *
 * Set on SSO finish and whenever /edit serves a signed-in user, so a session
 * that predates the hint (or arrived without SSO) still primes the pencil.
 */
function ec_network_link_editor_hint_remember(): void {
	if ( headers_sent() ) {
		return;
	}
	foreach ( ec_network_link_editor_hint_changes( $_COOKIE ) as $name => $value ) {
		ec_network_link_session_set_cookie( $name, $value, '' === $value ? 1 : time() + YEAR_IN_SECONDS, false );
	}
}

/**
 * Cookie writes needed to record a signed-in editor ('' clears a cookie).
 *
 * @param array $cookies Request cookies.
 * @return array<string,string>
 */
function ec_network_link_editor_hint_changes( array $cookies ): array {
	$changes = array();
	if ( isset( $cookies[ ec_network_link_signed_out_cookie() ] ) ) {
		$changes[ ec_network_link_signed_out_cookie() ] = '';
	}
	if ( '1' !== ( $cookies[ EC_LINK_EDITOR_HINT_COOKIE ] ?? '' ) ) {
		$changes[ EC_LINK_EDITOR_HINT_COOKIE ] = '1';
	}
	return $changes;
}

/** Set a host-only Lax cookie, Secure when Link Pages is served over HTTPS. */
function ec_network_link_session_set_cookie( string $name, string $value, int $expires, bool $http_only = true ): void {
	setcookie(
		$name,
		$value,
		array(
			'expires'  => $expires,
			'path'     => '/',
			'secure'   => 'https' === ec_network_link_session_scheme(),
			'httponly' => $http_only,
			'samesite' => 'Lax',
		)
	);
}

/** Build a handoff endpoint on the Link Pages site. */
function ec_network_link_session_url( string $action, array $args = array() ): string {
	$base = ec_get_site_url( 'link_pages' );
	return $base ? add_query_arg( array( 'action' => $action ) + $args, $base . '/wp-admin/admin-post.php' ) : '';
}

/** Allow only an HTTPS Link Pages root, public slug or owner tool URL. */
function ec_network_link_session_return_url( string $url ): string {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || ec_network_link_session_scheme() !== ( $parts['scheme'] ?? '' )
		|| ec_network_link_page_public_host() !== ( $parts['host'] ?? '' )
		|| isset( $parts['port'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
		return '';
	}
	$path = $parts['path'] ?? '/';
	// Per-page owner tools may carry the SSO marker query.
	$tool_path = (bool) preg_match( '~^/(?:[a-z0-9_-]|%[89a-f][a-f0-9])+/(?:edit|analytics)/?$~Di', $path );
	// A public slug or slug/tab path. Permit encoded non-ASCII slug bytes, not encoded ASCII delimiters.
	if ( ! preg_match( '~^/(?:(?:[a-z0-9_-]|%[89a-f][a-f0-9])+(?:/(?:[a-z0-9_-]|%[89a-f][a-f0-9])+)?/?)?$~Di', $path ) ) {
		return '';
	}
	$query = $parts['query'] ?? '';
	if ( '' !== $query && ! ( $tool_path && 'ec_link_sso=1' === $query ) && ( '/edit' !== rtrim( $path, '/' ) || ! preg_match( '/^(?:ec_link_sso=1(?:&link_page=[0-9]+)?|link_page=[0-9]+)$/D', $query ) ) ) {
		return '';
	}
	return $url;
}

/** Read an untrusted return parameter without accepting array input. */
function ec_network_link_session_requested_return(): string {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only return URL; redemption checks the token and state.
	$requested = isset( $_GET['return'] ) && is_string( $_GET['return'] ) ? esc_url_raw( wp_unslash( $_GET['return'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	return '' !== $requested ? ec_network_link_session_return_url( $requested ) : '';
}

/** A state-bound payload may only be accepted by the browser that started SSO. */
function ec_network_link_session_matches_state( array $payload, string $state ): bool {
	return 1 === preg_match( '/^[a-zA-Z0-9]{64}$/D', $state )
		&& hash_equals( (string) ( $payload['browser_state_hash'] ?? '' ), hash( 'sha256', $state ) );
}

/** Build the front-end login continuation; ordinary members cannot enter wp-admin. */
function ec_network_link_session_mint_url( string $return_url, string $challenge, bool $prompt = false, ?string $signed_out_at = null ): string {
	$args = array(
		'ec_link_session_mint' => '1',
		'return'               => rawurlencode( $return_url ),
		'challenge'            => $challenge,
	);
	if ( null !== $signed_out_at ) {
		$args['signed_out_at'] = rawurlencode( $signed_out_at );
	} elseif ( $prompt ) {
		$args['login'] = '1';
	}
	return add_query_arg( $args, trailingslashit( ec_get_site_url( 'artist' ) ) );
}

/** Send the browser to the network with state bound to a host-only cookie. */
function ec_network_link_session_start() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- State and authentication are checked on redemption.
	$return   = ec_network_link_session_requested_return();
	$prompt   = '1' === ( $_GET['login'] ?? '' );
	$auto     = '1' === ( $_GET['auto'] ?? '' );
	$explicit = $prompt && ! isset( $_GET['auto'] );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( ! ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) || ! ec_network_link_session_transport_ok() ) {
		wp_die( 'Invalid Link Page sign-in request.', '', array( 'response' => 400 ) );
	}
	if ( ! $return ) {
		// Background sign-in must never strand a visitor on an error page.
		if ( $auto && ! $explicit ) {
			nocache_headers();
			wp_safe_redirect( trailingslashit( (string) ec_get_site_url( 'link_pages' ) ) );
			exit;
		}
		wp_die( 'Invalid Link Page sign-in request.', '', array( 'response' => 400 ) );
	}

	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Referrer-Policy: no-referrer' );
	}
	$signed_out_at = null;
	if ( ec_network_link_is_signed_out() && ! $explicit ) {
		if ( ! $auto ) {
			wp_safe_redirect( $return );
			exit;
		}
		$marker        = $_COOKIE[ ec_network_link_signed_out_cookie() ];
		$signed_out_at = is_string( $marker ) ? sanitize_text_field( wp_unslash( $marker ) ) : '';
	}
	if ( is_user_logged_in() ) {
		wp_safe_redirect( $return );
		exit;
	}
	$state = wp_generate_password( 64, false, false );
	ec_network_link_session_set_state_cookie( $state, time() + 15 * MINUTE_IN_SECONDS );
	wp_safe_redirect( ec_network_link_session_mint_url( $return, hash( 'sha256', $state ), $prompt, $signed_out_at ) );
	exit;
}
add_action( 'admin_post_ec_link_session_start', 'ec_network_link_session_start' );
add_action( 'admin_post_nopriv_ec_link_session_start', 'ec_network_link_session_start' );

/** Return the authenticated network user, subject to the automatic re-login rule. */
function ec_network_link_session_mint_user( ?string $signed_out_at ): int {
	$user_id = (int) wp_validate_auth_cookie( '', 'logged_in' );
	if ( ! $user_id || get_current_user_id() !== $user_id ) {
		return 0;
	}
	if ( null !== $signed_out_at ) {
		// A legacy marker ('1') or an invalid timestamp cannot prove a fresh sign-in.
		if ( ! ctype_digit( $signed_out_at ) || (int) $signed_out_at <= 1 ) {
			return 0;
		}
		$session = WP_Session_Tokens::get_instance( $user_id )->get( wp_get_session_token() );
		if ( (int) ( $session['login'] ?? 0 ) <= (int) $signed_out_at ) {
			return 0;
		}
	}
	return $user_id;
}

/** Mint on the network, where the shared auth cookie is first-party. */
function ec_network_link_session_mint() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The opaque state is verified on redemption.
	if ( ! isset( $_GET['ec_link_session_mint'] ) || (int) get_current_blog_id() !== ec_get_blog_id( 'artist' ) ) {
		return;
	}
	$return        = ec_network_link_session_requested_return();
	$challenge     = sanitize_text_field( wp_unslash( $_GET['challenge'] ?? '' ) );
	$signed_out_at = isset( $_GET['signed_out_at'] ) ? sanitize_text_field( wp_unslash( $_GET['signed_out_at'] ) ) : null;
	$prompt        = null === $signed_out_at && isset( $_GET['login'] );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( ! ec_network_link_session_transport_ok() || ! $return || ! preg_match( '/^[a-f0-9]{64}$/D', $challenge ) ) {
		wp_die( 'Invalid Link Page sign-in request.', '', array( 'response' => 400 ) );
	}

	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Referrer-Policy: no-referrer' );
	}
	$user_id = ec_network_link_session_mint_user( $signed_out_at );
	if ( ! $user_id ) {
		if ( $prompt && function_exists( 'ec_users_login_url_with_redirect' ) ) {
			$resume = ec_network_link_session_mint_url( $return, $challenge );
			wp_safe_redirect( ec_users_login_url_with_redirect( home_url( '/login/' ), $resume ) );
		} else {
			wp_safe_redirect( $return );
		}
		exit;
	}
	if ( ! function_exists( 'extrachill_users_create_browser_handoff_token' ) ) {
		wp_die( 'Link Page sign-in is unavailable.', '', array( 'response' => 503 ) );
	}
	$token = extrachill_users_create_browser_handoff_token( $user_id, $return, $challenge );
	wp_safe_redirect( ec_network_link_session_url( 'ec_link_session_finish' ) . '#handoff=' . rawurlencode( $token ) );
	exit;
}
add_action( 'template_redirect', 'ec_network_link_session_mint', 0 );

/** Receive the fragment on an isolated page and submit it in a same-origin POST. */
function ec_network_link_session_finish() {
	if ( ! ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) || ! ec_network_link_session_transport_ok() ) {
		wp_die( 'Invalid Link Page sign-in host.', '', array( 'response' => 400 ) );
	}
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$script_nonce = wp_generate_password( 32, false, false );
		header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-{$script_nonce}'; form-action 'self'; frame-ancestors 'none'" );
		?>
		<!doctype html><html lang="en"><meta charset="utf-8"><title>Signing in</title>
		<form method="post" action="<?php echo esc_url( ec_network_link_session_url( 'ec_link_session_finish' ) ); ?>"><input type="hidden" name="handoff"></form>
		<p>Signing in to Link Pages…</p><noscript>JavaScript is required to finish signing in.</noscript>
		<script nonce="<?php echo esc_attr( $script_nonce ); ?>">
			const token = new URLSearchParams( location.hash.slice( 1 ) ).get( 'handoff' );
			history.replaceState( null, '', location.pathname + location.search );
			if ( token ) {
				document.forms[ 0 ].elements.handoff.value = token;
				document.forms[ 0 ].submit();
			} else {
				document.querySelector( 'p' ).textContent = 'Sign-in expired. Return to Link Pages and try again.';
			}
		</script></html>
		<?php
		exit;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The shared service consumes a one-time token, then we verify the browser state cookie.
	$token = sanitize_text_field( wp_unslash( $_POST['handoff'] ?? '' ) );
	$state = sanitize_text_field( wp_unslash( $_COOKIE[ ec_network_link_session_state_cookie() ] ?? '' ) );
	if ( ! preg_match( '/^[a-zA-Z0-9]{64}$/D', $token ) || ! function_exists( 'extrachill_users_consume_browser_handoff_token' ) || ! function_exists( 'extrachill_users_establish_browser_handoff_session' ) ) {
		wp_die( 'Invalid Link Page sign-in token.', '', array( 'response' => 400 ) );
	}
	$payload = extrachill_users_consume_browser_handoff_token( $token );
	if ( ! is_array( $payload ) || ! ec_network_link_session_matches_state( $payload, $state ) || ! ec_network_link_session_return_url( $payload['redirect_url'] ) ) {
		wp_die( 'Link Page sign-in expired or does not match this browser. Please try again.', '', array( 'response' => 400 ) );
	}
	ec_network_link_session_set_state_cookie( '', 1 );
	$user = get_user_by( 'id', (int) $payload['user_id'] );
	if ( ! $user || ! extrachill_users_establish_browser_handoff_session( $user, (int) ( $payload['two_factor_verified_at'] ?? 0 ) ) ) {
		wp_die( 'Please sign in to the network again and complete any two-factor challenge, then retry.', '', array( 'response' => 403 ) );
	}
	ec_network_link_editor_hint_remember();
	wp_safe_redirect( $payload['redirect_url'], 303 );
	exit;
}
add_action( 'admin_post_ec_link_session_finish', 'ec_network_link_session_finish' );
add_action( 'admin_post_nopriv_ec_link_session_finish', 'ec_network_link_session_finish' );

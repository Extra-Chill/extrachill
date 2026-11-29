<?php
/** Front-channel logout between Link Pages and the WordPress network. */

defined( 'ABSPATH' ) || exit;

const EC_LINK_LOGOUT_TTL = 60;

/** Forget the editor hint and record when this browser signed out. */
function ec_network_link_mark_signed_out(): void {
	if ( ! ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) || ! ec_network_link_session_transport_ok() || headers_sent() ) {
		return;
	}
	$now = time();
	ec_network_link_session_set_cookie( EC_LINK_EDITOR_HINT_COOKIE, '', 1, false );
	ec_network_link_session_set_cookie( ec_network_link_signed_out_cookie(), (string) $now, $now + YEAR_IN_SECONDS, false );
	ec_network_link_session_set_state_cookie( '', 1 );
}
add_action( 'wp_logout', 'ec_network_link_mark_signed_out', 10, 0 );

/** Accept only configured network hosts (not Link Pages or arbitrary allowed redirects). */
function ec_network_link_logout_network_return( string $url ): string {
	$host    = wp_parse_url( $url, PHP_URL_HOST );
	$blog_id = $host ? ( ec_get_domain_map()[ $host ] ?? null ) : null;
	if ( ! $blog_id || ec_get_blog_id( 'link_pages' ) === (int) $blog_id ) {
		return '';
	}
	return wp_validate_redirect( $url, '' );
}

/** Sign the destination, return URL and initiating account, and register one use. */
function ec_network_link_logout_issue( string $destination, int $user_id, string $return_url ): string {
	$token = extrachill_sign(
		'link-logout-' . $destination,
		array(
			'user_id' => $user_id,
			'return'  => $return_url,
			'id'      => wp_generate_uuid4(),
		),
		EC_LINK_LOGOUT_TTL
	);
	return $token && set_site_transient( 'ec_link_logout_' . hash( 'sha256', $token ), 1, EC_LINK_LOGOUT_TTL ) ? $token : '';
}

/** Redeem only for the intended host and account (or an already signed-out browser). */
function ec_network_link_logout_redeem( string $destination, string $token, int $cookie_user ): string {
	$claims = extrachill_verify( 'link-logout-' . $destination, $token );
	if ( ! $claims || ( $cookie_user && $cookie_user !== $claims['user_id'] ) ) {
		return '';
	}
	$return = 'link' === $destination
		? ec_network_link_logout_network_return( $claims['return'] )
		: ec_network_link_session_return_url( $claims['return'] );
	$key    = 'ec_link_logout_' . hash( 'sha256', $token );
	// Only the request that deletes the grant may proceed, even on concurrent redemption.
	return $return && delete_site_transient( $key ) ? $return : '';
}

/** Send a verified local logout to the other host, without changing the default network landing page. */
function ec_network_link_logout_redirect( string $url, int $user_id ): string {
	if ( ! ec_network_link_session_transport_ok() ) {
		return $url;
	}
	if ( ec_network_link_page_cookie_host( $_SERVER['HTTP_HOST'] ?? '' ) ) {
		$base = ec_get_site_url( 'link_pages' );
		$main = ec_get_site_url( 'main' );
		if ( ! $base || ! $main ) {
			return $url;
		}
		$request = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The full URL is validated below.
		$path    = explode( '?', $request, 2 )[0];
		$return  = ec_network_link_session_return_url( remove_query_arg( array( 'custom_logout', 'logout_nonce' ), $base . $request ) );
		if ( ! $return && str_starts_with( $path, '/' ) ) {
			$return = ec_network_link_session_return_url( $base . $path );
		}
		$return = $return ? $return : trailingslashit( $base );
		$token  = ec_network_link_logout_issue( 'network', $user_id, $return );
		return $token ? add_query_arg(
			array(
				'action' => 'ec_network_session_logout',
				'grant'  => $token,
			),
			$main . '/wp-admin/admin-post.php'
		) : $return;
	}

	$return = ec_network_link_logout_network_return( $url );
	$token  = $return && ec_get_site_url( 'link_pages' ) ? ec_network_link_logout_issue( 'link', $user_id, $return ) : '';
	return $token ? ec_network_link_session_url( 'ec_link_session_logout', array( 'grant' => $token ) ) : $url;
}
add_filter( 'ec_users_custom_logout_redirect', 'ec_network_link_logout_redirect', 10, 2 );

/** Complete the remote half of logout. Never dispatch another logout hop. */
function ec_network_link_logout_handle(): void {
	$link       = in_array( current_action(), array( 'admin_post_ec_link_session_logout', 'admin_post_nopriv_ec_link_session_logout' ), true );
	$host       = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
	$main       = (string) ec_get_site_url( 'main' );
	$host       = (string) preg_replace( '/:\d+$/D', '', $host );
	$valid_host = $link
		? ec_network_link_page_cookie_host( $host )
		: ec_get_blog_id( 'main' ) === (int) get_current_blog_id() && wp_parse_url( $main, PHP_URL_HOST ) === $host;
	if ( ! ec_network_link_session_transport_ok() || ! $valid_host ) {
		wp_die( 'Invalid logout host.', '', array( 'response' => 400 ) );
	}

	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Referrer-Policy: no-referrer' );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verify the exact bytes of the signed single-use CSRF grant.
	$token       = isset( $_GET['grant'] ) && is_string( $_GET['grant'] ) ? wp_unslash( $_GET['grant'] ) : '';
	$cookie_user = (int) wp_validate_auth_cookie( '', 'logged_in' );
	$current     = get_current_user_id();
	$return      = ( $current && $cookie_user && $current !== $cookie_user )
		? ''
		: ec_network_link_logout_redeem( $link ? 'link' : 'network', $token, $cookie_user ? $cookie_user : $current );
	if ( ! $return ) {
		wp_die( 'Invalid or expired logout request.', '', array( 'response' => 403 ) );
	}
	if ( $cookie_user ) {
		wp_set_current_user( $cookie_user );
	}
	wp_logout();
	wp_safe_redirect( $return, 303 );
	exit;
}
add_action( 'admin_post_ec_link_session_logout', 'ec_network_link_logout_handle' );
add_action( 'admin_post_nopriv_ec_link_session_logout', 'ec_network_link_logout_handle' );
add_action( 'admin_post_ec_network_session_logout', 'ec_network_link_logout_handle' );
add_action( 'admin_post_nopriv_ec_network_session_logout', 'ec_network_link_logout_handle' );

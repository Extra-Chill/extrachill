<?php
/**
 * Logout Functionality
 *
 * Custom logout handler with nonce verification and a post-logout redirect.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filter logout URL for custom redirect.
 *
 * @param string $logout_url Default logout URL
 * @param string $redirect   Redirect destination
 * @return string Modified logout URL
 */
// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress logout_url filter signature.
function extrachill_custom_logout_url( $logout_url, $redirect ) {
	$current_url = set_url_scheme(
		( is_ssl() ? 'https://' : 'http://' ) . $_SERVER['HTTP_HOST'] . strtok( $_SERVER['REQUEST_URI'], '?' )
	);
	$logout_url  = add_query_arg( 'custom_logout', '1', $current_url );
	$logout_url  = wp_nonce_url( $logout_url, 'custom-logout-action', 'logout_nonce' );
	return $logout_url;
}
add_filter( 'logout_url', 'extrachill_custom_logout_url', 10, 2 );

/**
 * Handle custom logout with nonce verification.
 */
function extrachill_handle_custom_logout() {
	if ( ! isset( $_GET['custom_logout'] ) || '1' !== $_GET['custom_logout'] ) {
		return;
	}

	$nonce   = isset( $_GET['logout_nonce'] ) && is_string( $_GET['logout_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['logout_nonce'] ) ) : '';
	$user_id = get_current_user_id();
	if ( ! $user_id || ! wp_verify_nonce( $nonce, 'custom-logout-action' ) ) {
		return;
	}

	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Referrer-Policy: no-referrer' );
	}
	wp_logout();

	/**
	 * Filter where a verified custom logout goes after the local session ends.
	 *
	 * @param string $url     Default destination.
	 * @param int    $user_id The user who just signed out.
	 */
	$url = apply_filters( 'ec_users_custom_logout_redirect', home_url(), $user_id );
	wp_safe_redirect( $url, 303 );
	exit;
}
add_action( 'init', 'extrachill_handle_custom_logout' );

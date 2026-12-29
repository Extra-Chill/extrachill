<?php
/**
 * Cache policy for redirects that replace a WordPress 404.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get header changes for a redirect from a 404.
 *
 * @param int  $status_code  HTTP redirect status.
 * @param bool $is_logged_in Whether the visitor is logged in.
 * @return array<string, string|null> Headers to replace, or remove when the value is null.
 */
function ec_404_redirect_cache_headers( int $status_code, bool $is_logged_in ): array {
	if ( $is_logged_in || ! in_array( $status_code, array( 301, 308 ), true ) ) {
		return array();
	}

	return array(
		'Expires'       => null,
		'Pragma'        => null,
		'Cache-Control' => 'public, max-age=600',
	);
}

/**
 * Replace the 404's no-cache policy before sending a cacheable redirect.
 *
 * @param int $status_code HTTP redirect status.
 */
function ec_send_404_redirect_cache_headers( int $status_code ): void {
	if ( ! is_404() ) {
		return;
	}

	foreach ( ec_404_redirect_cache_headers( $status_code, is_user_logged_in() ) as $name => $value ) {
		if ( null === $value ) {
			header_remove( $name );
		} else {
			// header() replaces the existing Cache-Control header by default.
			header( $name . ': ' . $value );
		}
	}
}

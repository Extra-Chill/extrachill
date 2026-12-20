<?php
/**
 * Legacy path redirects.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'template_redirect', 'ec_handle_legacy_path_redirects', 1 );

/**
 * Handle legacy path redirects on the main site.
 *
 * Forwards legacy /festival-wire/* paths to the wire subsite, validating the
 * requested slug against wire before redirecting so stale or duplicate slugs
 * fall through to a natural 404 instead of forwarding to a guaranteed 404.
 *
 * Redirect directly to the canonical /news/ URL without a redirect chain.
 *
 * @return void
 */
function ec_handle_legacy_path_redirects() {
	$main_blog_id = ec_get_blog_id( 'main' );
	if ( null === $main_blog_id || (int) get_current_blog_id() !== (int) $main_blog_id ) {
		return;
	}

	if ( empty( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}

	$request_uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
	$path        = wp_parse_url( $request_uri, PHP_URL_PATH );
	if ( ! is_string( $path ) ) {
		return;
	}

	if ( ! preg_match( '#^/festival-wire(?:/|$)#', $path ) ) {
		return;
	}

	$wire_url = ec_get_site_url( 'wire' );
	if ( ! $wire_url ) {
		return;
	}

	$target_url = ec_resolve_legacy_wire_path( $path, $wire_url );
	if ( null === $target_url ) {
		return;
	}

	if ( is_404() && ! is_user_logged_in() ) {
		// Replace the 404 cache policy now that the wire destination is known.
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		header( 'Cache-Control: public, max-age=600' );
	}

	wp_safe_redirect( $target_url, 301 );
	exit;
}

/**
 * Resolve a legacy path directly to the canonical URL on wire.
 *
 * @param string $path     Request path.
 * @param string $wire_url Wire site URL.
 * @return string|null Redirect target, or null if no target exists.
 */
function ec_resolve_legacy_wire_path( $path, $wire_url ) {
	if ( ! preg_match( '#^/festival-wire(?:/|$)#', $path ) ) {
		return null;
	}

	$suffix  = trim( substr( $path, strlen( '/festival-wire' ) ), '/' );
	$archive = untrailingslashit( $wire_url ) . '/news/';
	if ( '' === $suffix ) {
		return $archive;
	}
	if ( preg_match( '#^page/(\d+)$#', $suffix, $matches ) ) {
		return $archive . 'page/' . (int) $matches[1] . '/';
	}

	// Preserve historical redirects for nested paths with a valid final slug.
	$segments = explode( '/', $suffix );
	$slug     = sanitize_title( end( $segments ) );
	if ( '' === $slug ) {
		return null;
	}
	$resolved = ec_resolve_festival_wire_slug( $slug );

	return null === $resolved ? null : $archive . $resolved . '/';
}

/**
 * Find a published wire slug, retrying without a numeric disambiguation suffix.
 *
 * @param string $slug Requested festival-wire post slug (already sanitized).
 * @return string|null Valid published slug on wire, or null if nothing resolves.
 */
function ec_resolve_festival_wire_slug( $slug ) {
	$wire_blog_id = ec_get_blog_id( 'wire' );
	if ( null === $wire_blog_id ) {
		return null;
	}

	$candidates = array( $slug );
	$clean      = preg_replace( '/-\d+$/', '', $slug );
	if ( is_string( $clean ) && '' !== $clean && $clean !== $slug ) {
		$candidates[] = $clean;
	}

	switch_to_blog( $wire_blog_id );
	try {
		foreach ( $candidates as $candidate ) {
			$post = get_page_by_path( $candidate, OBJECT, array( 'news_wire' ) );
			if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
				return $post->post_name;
			}
		}
	} finally {
		restore_current_blog();
	}

	return null;
}

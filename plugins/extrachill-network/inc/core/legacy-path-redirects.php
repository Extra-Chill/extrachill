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
 * Posts migrated from festival_wire to news_wire are sent straight to their
 * final /news/<slug>/ URL, and the archive root goes straight to /news/ once
 * no published festival_wire posts remain, so there is never a redirect chain
 * through the wire site's own /festival-wire/ redirects.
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

	// Resolve the festival-wire post slug from the path so we can validate it
	// against the wire subsite before forwarding. A blind forward 301s stale or
	// duplicate slugs (e.g. a "-2" suffixed slug Google has indexed) verbatim to
	// wire, which then returns a 404 because the real post lives at the clean
	// slug. See extrachill-seo#2 for the broader Festival Wire SEO leak.
	$base   = '/festival-wire';
	$suffix = substr( $path, strlen( $base ) );
	$suffix = trim( $suffix, '/' );
	$slug   = '';
	if ( '' !== $suffix ) {
		// The post slug is the last path segment (ignore any nested archive paths).
		$segments = explode( '/', $suffix );
		$slug     = sanitize_title( end( $segments ) );
	}

	// Archive root (/festival-wire or /festival-wire/) has no slug to validate;
	// forward to whichever wire archive is canonical right now.
	if ( '' === $slug ) {
		$target_url = ec_get_legacy_wire_archive_url( $wire_url );
	} else {
		$target = ec_resolve_festival_wire_target( $slug );

		// Unresolved slugs should 404 here instead of forwarding to a 404 on wire.
		if ( null === $target ) {
			return;
		}

		$target_url = ec_build_legacy_wire_post_url( $wire_url, $target['post_type'], $target['slug'] );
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
 * Final wire URL for a resolved legacy post.
 *
 * @param string $wire_url  Wire site URL.
 * @param string $post_type Resolved post type (festival_wire or news_wire).
 * @param string $slug      Resolved published slug.
 * @return string
 */
function ec_build_legacy_wire_post_url( $wire_url, $post_type, $slug ) {
	$base = 'news_wire' === $post_type ? '/news/' : '/festival-wire/';

	return trailingslashit( untrailingslashit( $wire_url ) . $base . $slug );
}

/**
 * Canonical wire archive for the legacy /festival-wire/ root.
 *
 * /festival-wire/ while published festival_wire posts remain on wire, /news/
 * once the migration has moved them all (the wire site 301s its own
 * /festival-wire/ archive to /news/ at that point).
 *
 * @param string $wire_url Wire site URL.
 * @return string
 */
function ec_get_legacy_wire_archive_url( $wire_url ) {
	$base = ec_wire_has_published_festival_wire_posts() ? '/festival-wire/' : '/news/';

	return untrailingslashit( $wire_url ) . $base;
}

/**
 * Whether the wire site still has published festival_wire posts.
 *
 * Reads the wire posts table directly: the post types are registered by a
 * per-site plugin that is not loaded on the main site. Unknown (no wire blog)
 * counts as "yes" so the legacy archive keeps its historical target.
 *
 * @return bool
 */
function ec_wire_has_published_festival_wire_posts() {
	$wire_blog_id = ec_get_blog_id( 'wire' );
	if ( null === $wire_blog_id ) {
		return true;
	}

	global $wpdb;

	switch_to_blog( $wire_blog_id );
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-row existence check on a redirect path.
		$found = $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'festival_wire' AND post_status = 'publish' LIMIT 1" );
	} finally {
		restore_current_blog();
	}

	return null !== $found;
}

/**
 * Resolve a festival-wire request slug to a real published slug on the wire subsite.
 *
 * Checks the slug as-given first. If that fails and the slug carries a trailing
 * numeric "-N" disambiguation suffix (e.g. "-2", "-3"), retries with the suffix
 * stripped. This recovers stale/duplicate slugs that 404 on wire while the clean
 * slug exists.
 *
 * @param string $slug Requested festival-wire post slug (already sanitized).
 * @return string|null Valid published slug on wire, or null if nothing resolves.
 */
function ec_resolve_festival_wire_slug( $slug ) {
	$target = ec_resolve_festival_wire_target( $slug );

	return null === $target ? null : $target['slug'];
}

/**
 * Resolve a festival-wire request slug to a published post on wire.
 *
 * Same candidates as ec_resolve_festival_wire_slug(), but looks at both
 * festival_wire and news_wire (migrated posts keep their slug) and reports
 * which post type matched so the caller can build the final URL.
 *
 * @param string $slug Requested festival-wire post slug (already sanitized).
 * @return array{slug:string,post_type:string}|null
 */
function ec_resolve_festival_wire_target( $slug ) {
	$wire_blog_id = ec_get_blog_id( 'wire' );
	if ( null === $wire_blog_id ) {
		return null;
	}

	$candidates = array( $slug );

	// Strip a trailing numeric disambiguation suffix (e.g. "...-tradition-2").
	$clean = preg_replace( '/-\d+$/', '', $slug );
	if ( is_string( $clean ) && '' !== $clean && $clean !== $slug ) {
		$candidates[] = $clean;
	}

	$resolved = null;

	switch_to_blog( $wire_blog_id );
	foreach ( $candidates as $candidate ) {
		foreach ( array( 'festival_wire', 'news_wire' ) as $post_type ) {
			$post = get_page_by_path( $candidate, OBJECT, $post_type );
			if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
				$resolved = array(
					'slug'      => $post->post_name,
					'post_type' => $post->post_type,
				);
				break 2;
			}
		}
	}
	restore_current_blog();

	return $resolved;
}

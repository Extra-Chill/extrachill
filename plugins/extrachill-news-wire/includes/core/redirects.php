<?php
/**
 * Festival Wire → News Wire redirects on the wire site.
 *
 * - /festival-wire/<slug>/ whose post is now news_wire: 301 to its /news/ URL.
 * - /festival-wire/ (and its pagination): 301 to /news/ only once no published
 *   festival_wire posts remain. Until then the archive behaves as before.
 *
 * Requests that still resolve to a published festival_wire post are never
 * touched, so nothing changes until the migration runs.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/post-types.php';

/**
 * Whether any published festival_wire post remains on this site.
 *
 * Reads the posts table directly so the answer is independent of query
 * filters. Cached for the request.
 *
 * @param bool $refresh Drop the request cache first.
 * @return bool
 */
function ec_news_wire_has_published_legacy_posts( $refresh = false ) {
	static $cache = array();

	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	if ( $refresh ) {
		unset( $cache[ $blog_id ] );
	}

	if ( ! isset( $cache[ $blog_id ] ) ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Request-cached existence check.
		$found             = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' LIMIT 1",
				EC_NEWS_WIRE_LEGACY_POST_TYPE
			)
		);
		$cache[ $blog_id ] = null !== $found;
	}

	return $cache[ $blog_id ];
}

/**
 * Canonical News Wire archive URL for links.
 *
 * The festival_wire archive while published festival_wire posts remain, the
 * news_wire archive afterwards, so links never point at a redirect.
 *
 * @return string Archive URL, or '' when none is available.
 */
function ec_news_wire_archive_url() {
	$post_type = ec_news_wire_has_published_legacy_posts() ? EC_NEWS_WIRE_LEGACY_POST_TYPE : EC_NEWS_WIRE_POST_TYPE;
	$url       = get_post_type_archive_link( $post_type );

	return $url ? (string) $url : '';
}

/**
 * Resolve the redirect target for a legacy /festival-wire/ request path.
 *
 * @param string $path Request path relative to the site root, e.g. /festival-wire/foo/.
 * @return string|null Absolute target URL, or null when no redirect applies.
 */
function ec_news_wire_resolve_legacy_redirect( $path ) {
	if ( ! preg_match( '#^/festival-wire(?:/(.*))?$#', $path, $matches ) ) {
		return null;
	}

	$segments = array_values( array_filter(
		explode( '/', $matches[1] ?? '' ),
		static function ( $segment ) {
			return '' !== $segment;
		}
	) );

	// Archive root or archive pagination.
	if ( empty( $segments ) || ( 'page' === $segments[0] && isset( $segments[1] ) && ctype_digit( $segments[1] ) && 2 === count( $segments ) ) ) {
		if ( ec_news_wire_has_published_legacy_posts() ) {
			return null;
		}

		$archive = get_post_type_archive_link( EC_NEWS_WIRE_POST_TYPE );
		if ( ! $archive ) {
			return null;
		}

		return empty( $segments ) ? $archive : trailingslashit( $archive ) . 'page/' . (int) $segments[1] . '/';
	}

	if ( 1 !== count( $segments ) ) {
		return null;
	}

	$slug = sanitize_title( $segments[0] );
	if ( '' === $slug ) {
		return null;
	}

	// Still a published festival_wire post: leave the request alone.
	$legacy = get_page_by_path( $slug, OBJECT, EC_NEWS_WIRE_LEGACY_POST_TYPE );
	if ( $legacy instanceof WP_Post && 'publish' === $legacy->post_status ) {
		return null;
	}

	$migrated = get_page_by_path( $slug, OBJECT, EC_NEWS_WIRE_POST_TYPE );
	if ( ! $migrated instanceof WP_Post || 'publish' !== $migrated->post_status ) {
		return null;
	}

	$permalink = get_permalink( $migrated );

	return $permalink ? $permalink : null;
}

/**
 * Issue the legacy redirect for the current request, if any.
 *
 * Runs before redirect_canonical() so WordPress never guesses a different URL.
 *
 * @return void
 */
function ec_news_wire_legacy_redirect() {
	if ( empty( $_SERVER['REQUEST_URI'] ) || is_singular( EC_NEWS_WIRE_LEGACY_POST_TYPE ) ) {
		return;
	}

	$request_uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
	$path        = wp_parse_url( $request_uri, PHP_URL_PATH );
	if ( ! is_string( $path ) ) {
		return;
	}

	$home_path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
	$home_path = is_string( $home_path ) ? untrailingslashit( $home_path ) : '';
	if ( '' !== $home_path && str_starts_with( $path, $home_path . '/' ) ) {
		$path = substr( $path, strlen( $home_path ) );
	}

	$target = ec_news_wire_resolve_legacy_redirect( $path );
	if ( null === $target ) {
		return;
	}

	$query = wp_parse_url( $request_uri, PHP_URL_QUERY );
	if ( is_string( $query ) && '' !== $query ) {
		$target .= ( str_contains( $target, '?' ) ? '&' : '?' ) . $query;
	} elseif ( is_404() && ! is_user_logged_in() ) {
		// Replace the 404 cache policy so nginx can refresh a stale legacy page.
		// Don't cache a query-specific Location under a normalized cache key.
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		header( 'Cache-Control: public, max-age=600' );
	}

	wp_safe_redirect( $target, 301 );
	exit;
}
add_action( 'template_redirect', 'ec_news_wire_legacy_redirect', 1 );

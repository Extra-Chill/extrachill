<?php
/**
 * Festival Wire → News Wire redirects on the wire site.
 *
 * Permanently redirects the old archive, pagination, and published story URLs.
 *
 * @package ExtraChillNewsWire
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/post-types.php';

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

	$post = get_page_by_path( $slug, OBJECT, array( EC_NEWS_WIRE_POST_TYPE ) );
	if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
		return null;
	}

	$permalink = get_permalink( $post );

	return $permalink ? $permalink : null;
}

/**
 * Headers that replace the 404 cache policy, so nginx can refresh a stale legacy page.
 *
 * A query-specific Location must not be cached under a normalized cache key.
 *
 * @param string $query Request query string.
 * @return array<string,string|null> Header name => value, or null to remove the header.
 */
function ec_news_wire_legacy_redirect_cache_headers( $query ) {
	if ( '' !== $query || ! is_404() || is_user_logged_in() ) {
		return array();
	}

	return array(
		'Expires'       => null,
		'Pragma'        => null,
		'Cache-Control' => 'public, max-age=600',
	);
}

/**
 * Issue the legacy redirect for the current request, if any.
 *
 * Runs before redirect_canonical() so WordPress never guesses a different URL.
 *
 * @return void
 */
function ec_news_wire_legacy_redirect() {
	if ( empty( $_SERVER['REQUEST_URI'] ) ) {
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
	}

	foreach ( ec_news_wire_legacy_redirect_cache_headers( (string) $query ) as $name => $value ) {
		if ( null === $value ) {
			header_remove( $name );
		} else {
			header( $name . ': ' . $value );
		}
	}

	wp_safe_redirect( $target, 301 );
	exit;
}
add_action( 'template_redirect', 'ec_news_wire_legacy_redirect', 1 );

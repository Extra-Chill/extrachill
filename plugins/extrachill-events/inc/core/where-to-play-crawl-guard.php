<?php
/**
 * Keep crawlers out of the "Where should my band play?" lookup (extrachill#2358).
 *
 * Every ?artist=&city= pair on /where-to-play/ is a distinct, uncached PHP
 * lookup, and crawlers fanned out across artist x city URLs. Three signals
 * stop that without touching the lookup itself:
 *
 * - robots.txt disallows /where-to-play (with and without a trailing slash
 *   or query) through the SEO plugin's extra-disallow-paths filter, on the
 *   Events site only.
 * - The page always sends noindex, nofollow: the wp_robots meta tag plus an
 *   X-Robots-Tag header for crawlers that skip the HTML head.
 * - Links to the page from artist surfaces carry rel="nofollow"
 *   (extrachill_events_where_to_play_link()).
 *
 * The nginx edge adds a per-IP rate limit on the path; see
 * deploy/nginx/sites-enabled/extrachill.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/** Robots.txt Disallow patterns for the lookup page. */
const EXTRACHILL_EVENTS_WHERE_TO_PLAY_DISALLOW_PATHS = array(
	'/where-to-play',
	'/where-to-play/',
	'/where-to-play?',
	'/where-to-play/?',
);

/**
 * Add the lookup page to the Events site's robots.txt disallow list.
 *
 * @hook extrachill_seo_robots_extra_disallow_paths
 * @param mixed $paths Disallow path patterns.
 * @return array
 */
function extrachill_events_where_to_play_robots_disallow( $paths ): array {
	$paths = is_array( $paths ) ? $paths : array();
	if ( function_exists( 'ec_is_events_site' ) && ! ec_is_events_site() ) {
		return $paths;
	}
	foreach ( EXTRACHILL_EVENTS_WHERE_TO_PLAY_DISALLOW_PATHS as $path ) {
		if ( ! in_array( $path, $paths, true ) ) {
			$paths[] = $path;
		}
	}
	return $paths;
}
add_filter( 'extrachill_seo_robots_extra_disallow_paths', 'extrachill_events_where_to_play_robots_disallow' );

/**
 * Whether the current request renders the lookup page.
 */
function extrachill_events_where_to_play_crawl_guarded(): bool {
	return function_exists( 'extrachill_events_is_where_to_play_page' ) && extrachill_events_is_where_to_play_page();
}

/**
 * Noindex, nofollow the lookup page whenever it renders.
 *
 * @hook wp_robots
 * @param mixed $robots Robots directives.
 * @return array
 */
function extrachill_events_where_to_play_wp_robots( $robots ): array {
	$robots = is_array( $robots ) ? $robots : array();
	if ( ! extrachill_events_where_to_play_crawl_guarded() ) {
		return $robots;
	}
	unset( $robots['index'], $robots['follow'], $robots['max-image-preview'] );
	$robots['noindex']  = true;
	$robots['nofollow'] = true;
	return $robots;
}
add_filter( 'wp_robots', 'extrachill_events_where_to_play_wp_robots', 100 );

/**
 * Send the same directive as a header for crawlers that skip the HTML head.
 *
 * @hook template_redirect
 */
function extrachill_events_where_to_play_robots_header(): void {
	if ( ! extrachill_events_where_to_play_crawl_guarded() || headers_sent() ) {
		return;
	}
	header( 'X-Robots-Tag: noindex, nofollow', true );
}
add_action( 'template_redirect', 'extrachill_events_where_to_play_robots_header' );

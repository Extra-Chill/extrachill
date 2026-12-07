<?php
/**
 * Artist manager URL, built on the Events site (extrachill#2336).
 *
 * extrachill-artist-platform is active only on the artist site, so its
 * extrachill_artist_platform_manager_url() is not loaded where Events artist
 * pages render. This builds the same URL from the network site map:
 * `{artist site}/manage-artist/?artist_id=<id>&tab=<id>`. The query arg
 * names are the contract in
 * extrachill-artist-platform/inc/artist-manager/manager-links.php
 * (EXTRACHILL_ARTIST_MANAGER_ARTIST_ARG, EXTRACHILL_ARTIST_MANAGER_TAB_ARG);
 * the manager validates both on arrival (management check, known tabs).
 *
 * The bound profile comes from extrachill_events_artist_claim_term_state(),
 * which reads the artist site's claim binding across sites.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/artist-claim-term-state.php';

/** Query arg selecting the artist profile in the manager (manager-links.php contract). */
const EXTRACHILL_EVENTS_ARTIST_MANAGER_ARTIST_ARG = 'artist_id';

/** Query arg selecting the manager tab (manager-links.php contract). */
const EXTRACHILL_EVENTS_ARTIST_MANAGER_TAB_ARG = 'tab';

/**
 * URL of the artist manager on the artist site.
 *
 * Uses the artist platform's builder when it is loaded (the artist site),
 * else builds it from ec_get_site_url( 'artist' ).
 *
 * @param int    $artist_id Artist profile ID, or 0 for the default selection.
 * @param string $tab       Manager tab ID, or ''.
 * @return string '' when the artist site URL cannot be resolved.
 */
function extrachill_events_artist_manager_url( int $artist_id = 0, string $tab = '' ): string {
	if ( function_exists( 'extrachill_artist_platform_manager_url' ) ) {
		return (string) extrachill_artist_platform_manager_url( max( 0, $artist_id ), $tab );
	}

	$base = function_exists( 'ec_get_site_url' ) ? (string) ec_get_site_url( 'artist' ) : '';
	if ( '' === $base ) {
		// The current site has no manager; never link to a wrong host.
		return '';
	}
	$args = array();
	if ( $artist_id > 0 ) {
		$args[ EXTRACHILL_EVENTS_ARTIST_MANAGER_ARTIST_ARG ] = $artist_id;
	}
	$tab = (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $tab ) );
	if ( '' !== $tab ) {
		$args[ EXTRACHILL_EVENTS_ARTIST_MANAGER_TAB_ARG ] = $tab;
	}
	$url = rtrim( $base, '/' ) . '/manage-artist/';
	return empty( $args ) ? $url : $url . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}

/**
 * The artist profile bound to an Events artist term, or 0.
 *
 * Read across sites: 0 when the term is unbound or the state cannot be read.
 *
 * @param int $term_id Events artist term ID.
 */
function extrachill_events_artist_bound_profile_id_for_term( int $term_id ): int {
	if ( $term_id < 1 ) {
		return 0;
	}
	$state = extrachill_events_artist_claim_term_state( $term_id );
	return is_array( $state ) ? max( 0, (int) $state['artist_id'] ) : 0;
}

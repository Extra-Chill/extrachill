<?php
/**
 * Claim state of an Events artist term, resolved across sites (extrachill#2334).
 *
 * The claim binding lives in extrachill-artist-platform, which is active only
 * on the artist site. On the Events site the state is read through the
 * artist site's readonly `extrachill/get-artist-claim-term-state` ability
 * with `ec_cross_site_rest_request()` (extrachill-network), which runs it
 * over an HTTP loopback to the artist host when the ability is not
 * registered here. Where the binding function is loaded (the artist site,
 * tests) it is called directly.
 *
 * Artist pages are crawled hard, so remote results are cached per term:
 * hours for a resolved state, minutes for a failure. Approval on the artist
 * site deletes the cached state (see ec_artist_claim_bind()).
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/** Transient prefix for a cached remote claim state, keyed by Events term ID. */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_CACHE_PREFIX = 'extrachill_events_artist_claim_state_';

/** How long a resolved remote claim state is cached. */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_TTL = 6 * 3600;

/** How long a failed remote lookup is cached, so crawls do not stampede the loopback. */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_FAILURE_TTL = 5 * 60;

/** Loopback timeout in seconds; this runs during a page render. */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_TIMEOUT = 3;

/** The artist-site ability that reports a term's claim state. */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_ABILITY = 'extrachill/get-artist-claim-term-state';

/**
 * Where an Events artist term stands: its canonical term and bound profile.
 *
 * @param int $term_id Events artist term ID.
 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
 */
function extrachill_events_artist_claim_term_state( int $term_id ) {
	if ( $term_id < 1 ) {
		return new WP_Error( 'artist_claim_state_invalid_term', 'Invalid artist term.', array( 'status' => 400 ) );
	}
	if ( function_exists( 'ec_artist_claim_term_state' ) ) {
		$state = ec_artist_claim_term_state( $term_id );
		return is_wp_error( $state ) ? $state : extrachill_events_normalize_artist_claim_term_state( $state );
	}

	$key    = EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_CACHE_PREFIX . $term_id;
	$cached = get_transient( $key );
	if ( is_array( $cached ) ) {
		if ( isset( $cached['error'] ) ) {
			return new WP_Error( (string) $cached['error'], 'The artist claim state is temporarily unavailable.', array( 'status' => 503 ) );
		}
		$state = extrachill_events_normalize_artist_claim_term_state( $cached );
		if ( ! is_wp_error( $state ) ) {
			return $state;
		}
	}

	$state = extrachill_events_fetch_artist_claim_term_state( $term_id );
	if ( is_wp_error( $state ) ) {
		set_transient( $key, array( 'error' => (string) $state->get_error_code() ), EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_FAILURE_TTL );
		return $state;
	}
	set_transient( $key, $state, EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_TTL );
	return $state;
}

/**
 * Read a term's claim state from the artist site, uncached.
 *
 * @param int $term_id Events artist term ID.
 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
 */
function extrachill_events_fetch_artist_claim_term_state( int $term_id ) {
	if ( ! function_exists( 'ec_cross_site_rest_request' ) ) {
		return new WP_Error( 'artist_claim_state_unavailable', 'Cross-site requests are unavailable.', array( 'status' => 503 ) );
	}
	$result = ec_cross_site_rest_request(
		'artist',
		'GET',
		'/wp-abilities/v1/abilities/' . EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_ABILITY . '/run',
		array(
			'query'   => array( 'input' => array( 'artist_term_id' => $term_id ) ),
			'timeout' => EXTRACHILL_EVENTS_ARTIST_CLAIM_STATE_TIMEOUT,
		)
	);
	return is_wp_error( $result ) ? $result : extrachill_events_normalize_artist_claim_term_state( $result );
}

/**
 * Normalize a claim state to `{canonical_term_id:int, artist_id:int}`.
 *
 * @param mixed $state Raw state.
 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
 */
function extrachill_events_normalize_artist_claim_term_state( $state ) {
	if ( ! is_array( $state ) || ! isset( $state['artist_id'] ) || ! is_numeric( $state['artist_id'] ) ) {
		return new WP_Error( 'artist_claim_state_malformed', 'The artist claim state could not be read.', array( 'status' => 502 ) );
	}
	return array(
		'canonical_term_id' => max( 0, (int) ( $state['canonical_term_id'] ?? 0 ) ),
		'artist_id'         => max( 0, (int) $state['artist_id'] ),
	);
}

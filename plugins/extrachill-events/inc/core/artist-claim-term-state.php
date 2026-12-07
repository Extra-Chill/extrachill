<?php
/**
 * Claim state of an Events artist term, resolved in-process (extrachill#2346).
 *
 * The read-only claim resolver `ec_artist_claim_term_state()` lives in
 * extrachill-network (inc/core/artist-claim-state.php), which is loaded on
 * every site. It is a few `switch_to_blog()` DB reads (Events term -> main
 * term mapping -> bound `artist_profile`), so the Events site calls it
 * directly instead of looping back over HTTP to the artist site. The old
 * loopback (extrachill#2334) doubled PHP-FPM load during crawls and timed
 * out under load, which hid the CTA everywhere.
 *
 * extrachill-artist-platform does not need to be active here; it owns only
 * the mutating side of the binding and calls the same resolver.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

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
	if ( ! function_exists( 'ec_artist_claim_term_state' ) ) {
		return new WP_Error( 'artist_claim_state_unavailable', 'The shared artist claim resolver (extrachill-network) is unavailable.', array( 'status' => 503 ) );
	}
	$state = ec_artist_claim_term_state( $term_id );
	return is_wp_error( $state ) ? $state : extrachill_events_normalize_artist_claim_term_state( $state );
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

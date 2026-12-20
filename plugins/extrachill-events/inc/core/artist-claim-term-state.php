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

// extrachill_events_artist_claim_term_state() and its normalizer live in the
// site contract, loaded on every blog (extrachill#2694).
require_once dirname( __DIR__, 2 ) . '/contract.php';

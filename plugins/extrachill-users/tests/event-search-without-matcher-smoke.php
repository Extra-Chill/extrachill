<?php
/**
 * Standalone: event marking search falls back to LIKE without extrachill-search.
 *
 * The managed suite loads extrachill-search, so its absence is proven here.
 * Run with: php tests/event-search-without-matcher-smoke.php
 *
 * @package ExtraChill\Users
 */

// phpcs:ignoreFile -- Standalone, no WordPress.
define( 'ABSPATH', __DIR__ . '/' );

function apply_filters( $hook, $value ) {
	return $value;
}

require_once dirname( __DIR__ ) . '/inc/concert-tracking/service.php';

if ( null !== ec_users_marking_matched_term_ids( 'stoplight observations', 7 ) ) {
	fwrite( STDERR, "FAIL: no matcher means LIKE fallback\n" );
	exit( 1 );
}
echo "PASS: no matcher means LIKE fallback.\n";

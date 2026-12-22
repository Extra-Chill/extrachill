<?php
/**
 * Standalone test for the Events contract's Instagram reader.
 *
 * @package ExtraChillEvents
 */

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO -- Standalone WordPress doubles.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_var_export, WordPress.WP.GlobalVariablesOverride.Prohibited -- Test doubles and terminal output.

define( 'ABSPATH', __DIR__ );

/** Answers the submissions query, or fails it. */
class ArtistInstagramTestWpdb {
	public $base_prefix = 'wp_';
	public $last_error  = '';
	public $urls        = array();
	public $fails       = false;

	public function suppress_errors( $suppress = true ) {
		return false;
	}

	public function prepare( $query, ...$args ) {
		return $args;
	}

	public function get_col( $args ) {
		$this->last_error = $this->fails ? 'no such table' : '';
		return $this->fails || 'wp_artist_url_submissions' !== $args[0] || 'approved' !== $args[2] ? array() : ( $this->urls[ $args[1] ] ?? array() );
	}
}

function get_term_meta( $term_id, $key, $single ) {
	return 42 === $term_id && 'instagram' === $key ? $GLOBALS['artist_instagram_meta'] : '';
}

$GLOBALS['wpdb'] = new ArtistInstagramTestWpdb();
require dirname( __DIR__ ) . '/inc/core/contract-artist-instagram.php';

$expect = static function ( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( $message . ' Actual: ' . var_export( $actual, true ) );
	}
};
$url    = 'https://www.instagram.com/the.band/';

foreach ( array( 'the.band', '@The.Band', 'https://www.instagram.com/The.Band/?igsh=1', 'instagram.com/the.band#x' ) as $stored ) {
	$GLOBALS['artist_instagram_meta'] = $stored;
	$expect( $url, extrachill_events_read_artist_instagram_url( 42, 0 ), 'Handles and profile URLs give one profile URL.' );
}
foreach ( array( '', 'the band', 'https://example.com/the.band' ) as $stored ) {
	$GLOBALS['artist_instagram_meta'] = $stored;
	$expect( '', extrachill_events_read_artist_instagram_url( 42, 0 ), 'Anything else gives no link.' );
}

$GLOBALS['artist_instagram_meta'] = 'the.band';
$GLOBALS['wpdb']->urls            = array(
	7 => array( 'https://example.com/shows', 'https://instagram.com/The.Band?igsh=1' ),
	8 => array( 'https://www.instagram.com/another.band/' ),
);
$expect( '', extrachill_events_read_artist_instagram_url( 42, 7 ), 'An account the claimant submitted is left out.' );
$expect( $url, extrachill_events_read_artist_instagram_url( 42, 8 ), 'Another submitted account does not hide it.' );
$expect( $url, extrachill_events_read_artist_instagram_url( 42, 9 ), 'A claimant without submissions does not hide it.' );
$GLOBALS['wpdb']->fails = true;
$expect( '', extrachill_events_read_artist_instagram_url( 42, 9 ), 'No link when the submissions cannot be read.' );

echo "Artist Instagram contract tests passed.\n";

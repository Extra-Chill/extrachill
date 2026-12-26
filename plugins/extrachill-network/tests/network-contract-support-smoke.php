<?php
/**
 * Contract smoke for the shared network test support (#446).
 *
 * Proves that tests/support/network-contract.php loads the real blog-ids.php on
 * bare host PHP and exposes the production network contract.
 *
 * Run: php tests/network-contract-support-smoke.php
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/network-contract.php';

$failures = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( $condition ) {
		echo "PASS: {$message}\n";
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: {$message}\n" );
};

// The runtime contract comes from the real source.
$assert( function_exists( 'ec_get_blog_id' ), 'ec_get_blog_id() is defined' );
$assert( 1 === ec_get_blog_id( 'main' ), 'main resolves to blog 1' );
$assert( 7 === ec_get_blog_id( 'events' ), 'events resolves to blog 7' );
$assert( 13 === ec_get_blog_id( 'link_pages' ), 'link_pages resolves to blog 13' );
$assert( null === ec_get_blog_id( 'stream' ), 'decommissioned/unknown keys resolve to null' );
$assert( 'https://extrachill.com' === ec_get_site_url( 'main' ), 'main site URL is the production domain' );
$assert( 'https://community.extrachill.com' === ec_get_site_url( 'community' ), 'community site URL is the production domain' );
$assert( 'artist' === ec_get_blog_slug_by_id( 4 ), 'reverse lookup maps blog 4 to artist' );
$assert( 12114 === EC_PLATFORM_ARTIST_ID, 'platform artist ID falls back to production value' );
$assert( 13 === ec_filter_link_page_storage_blog_id( 0 ), 'link pages are stored on blog 13' );

$source_file = dirname( __DIR__ ) . '/inc/core/blog-ids.php';
$included    = array_map( 'realpath', get_included_files() );
$assert( in_array( realpath( $source_file ), $included, true ), 'support loads inc/core/blog-ids.php itself (no copy)' );

if ( $failures > 0 ) {
	fwrite( STDERR, "{$failures} network contract support check(s) failed.\n" );
	exit( 1 );
}

echo "Network contract support checks passed.\n";

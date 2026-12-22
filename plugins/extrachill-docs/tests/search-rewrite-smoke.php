<?php
/**
 * Core's search rewrite rules are removed so child pages of the "search" page
 * resolve, and the stored rules are rebuilt exactly once per rewrite version.
 *
 * Run with: php tests/search-rewrite-smoke.php
 *
 * @package ExtraChillDocs
 */

define( 'ABSPATH', __DIR__ . '/' );

$hooks   = array();
$options = array();
$events  = array();

function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function add_action( $hook, $callback, $priority = 10 ) { add_filter( $hook, $callback, $priority ); }
function __return_empty_array() { return array(); }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['options'][ $key ] = $value;
	$GLOBALS['events'][]        = 'record';
}

function run_hook( $hook, $value = null ) {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}

/** Rebuild stored rules in core's order: search rules before page rules. */
function flush_rewrite_rules( $hard = true ) {
	$search = array(
		'search/(.+)/page/?([0-9]{1,})/?$' => 'index.php?s=$matches[1]&paged=$matches[2]',
		'search/(.+)/?$'                   => 'index.php?s=$matches[1]',
	);
	$pages  = array( '(.?.+?)(?:/([0-9]+))?/?$' => 'index.php?pagename=$matches[1]&page=$matches[2]' );

	$GLOBALS['options']['rewrite_rules'] = array_merge( run_hook( 'search_rewrite_rules', $search ), $pages );
	$GLOBALS['events'][]                 = 'flush';
}

/** First stored rule matching a request path, as WP::parse_request() picks it. */
function matched_query( $path ) {
	foreach ( $GLOBALS['options']['rewrite_rules'] as $regex => $query ) {
		if ( preg_match( "#^$regex#", $path ) ) {
			return $query;
		}
	}
	return '';
}

function check( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $message\n" );
		exit( 1 );
	}
}

// Rules stored before the deploy send the child pages to search results.
flush_rewrite_rules();
check( str_contains( matched_query( 'search/search-faqs' ), '?s=' ), 'fixture reproduces the search hijack' );
$events = array();

require dirname( __DIR__ ) . '/inc/core/rewrite-rules.php';

run_hook( 'wp_loaded' );
check( array( 'flush', 'record' ) === $events, 'first request flushes, then records the version' );
foreach ( array( 'search/search-faqs', 'search/searching-extra-chill' ) as $path ) {
	check( str_contains( matched_query( $path ), '?pagename=' ), "$path resolves to a page" );
}
foreach ( $options['rewrite_rules'] as $regex => $query ) {
	check( ! str_starts_with( $regex, 'search/' ), "search rule $regex is gone" );
}

run_hook( 'wp_loaded' );
check( array( 'flush', 'record' ) === $events, 'later requests do not flush again' );

$options[ EXTRACHILL_DOCS_REWRITE_VERSION_OPTION ] = 'older';
run_hook( 'wp_loaded' );
run_hook( 'wp_loaded' );
check( array( 'flush', 'record', 'flush', 'record' ) === $events, 'a new rewrite version flushes once more' );

echo "Search rewrite smoke passed.\n";

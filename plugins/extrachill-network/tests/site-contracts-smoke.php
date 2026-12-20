<?php
/**
 * Site contract loader + Events contract smoke (Extra-Chill/extrachill#2694).
 *
 * Standalone PHP, no WordPress: file-level doubles for the handful of core
 * functions the loader and the Events contract touch, with a per-blog fake
 * $wpdb, terms, options and transients so blog switching is observable.
 *
 * Guards:
 * - the loader requires the registered contract from WP_PLUGIN_DIR on a blog
 *   where extrachill-events is not active, resolving a symlinked plugin dir
 *   (production layout) through realpath();
 * - loading a contract registers no hooks (contract rule: no render hooks,
 *   admin, assets or cron);
 * - double load is a no-op: the loader again, the owning plugin's own
 *   require_once through the symlinked path, and a copy at another path;
 * - invalid or missing registry entries are ignored;
 * - Events contract helpers return the real Events values from the artist
 *   blog and restore the caller blog;
 * - boot cost: the loader plus the Events contract stay under 1 ms per request
 *   (median of cold child processes, no opcache, so an upper bound).
 *
 * Run: php tests/site-contracts-smoke.php
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable -- Standalone CLI harness with file-level WordPress doubles.

define( 'ABSPATH', __DIR__ . '/' );

$ec_events_dir = realpath( dirname( __DIR__, 2 ) . '/extrachill-events' );
if ( false === $ec_events_dir || ! is_file( $ec_events_dir . '/contract.php' ) ) {
	fwrite( STDERR, "extrachill-events/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

// Production layout: plugin dirs are symlinks into release dirs.
$ec_plugin_dir = sys_get_temp_dir() . '/ec-site-contracts-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $ec_plugin_dir );
symlink( $ec_events_dir, $ec_plugin_dir . '/extrachill-events' );
register_shutdown_function(
	static function () use ( $ec_plugin_dir ) {
		@unlink( $ec_plugin_dir . '/extrachill-events' );
		@array_map( 'unlink', glob( $ec_plugin_dir . '/copy/*' ) ?: array() );
		@rmdir( $ec_plugin_dir . '/copy' );
		@rmdir( $ec_plugin_dir );
	}
);
define( 'WP_PLUGIN_DIR', $ec_plugin_dir );

// ---- Boot-cost child: time loader + contract in a fresh process.
// The hook doubles below are compile-time bound, so they exist here already.
if ( in_array( '--bench', $argv, true ) ) {
	$GLOBALS['ec_sc_did'] = array( 'muplugins_loaded' => 1 );
	$start = hrtime( true );
	require dirname( __DIR__ ) . '/inc/core/site-contracts.php';
	ec_boot_site_contracts();
	$elapsed = hrtime( true ) - $start;
	echo json_encode(
		array(
			'ns'     => $elapsed,
			'loaded' => array_keys( ec_loaded_site_contracts() ),
		)
	);
	exit( 0 );
}

// ---- Hooks.
$GLOBALS['ec_sc_hooks']   = array();
$GLOBALS['ec_sc_filters'] = array();
$GLOBALS['ec_sc_did']     = array();
function add_action( $hook, $callback, $priority = 10 ) {
	$GLOBALS['ec_sc_hooks'][] = array( $hook, $callback, $priority );
	return true;
}
function add_filter( $hook, $callback, $priority = 10 ) {
	$GLOBALS['ec_sc_filters'][ $hook ][] = $callback;
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['ec_sc_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function did_action( $hook ) {
	return $GLOBALS['ec_sc_did'][ $hook ] ?? 0;
}
function get_site_option( $key, $default = false ) {
	return $default;
}

// ---- Blogs.
$GLOBALS['ec_sc_blog_stack'] = array( 4 );
$GLOBALS['ec_sc_switches']   = 0;
function get_current_blog_id() {
	return end( $GLOBALS['ec_sc_blog_stack'] );
}
function switch_to_blog( $blog_id ) {
	$GLOBALS['ec_sc_blog_stack'][] = (int) $blog_id;
	++$GLOBALS['ec_sc_switches'];
	$GLOBALS['wpdb']->prefix = 'wp_' . (int) $blog_id . '_';
	return true;
}
function restore_current_blog() {
	array_pop( $GLOBALS['ec_sc_blog_stack'] );
	$GLOBALS['wpdb']->prefix = 'wp_' . get_current_blog_id() . '_';
	return true;
}

// ---- Core doubles used by the Events contract.
class WP_Term {
	public $term_id;
	public $name;
	public $slug;
	public $parent;
	public $taxonomy;
	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->$key = $value;
		}
	}
}
class WP_Error {
	public function __construct( ...$args ) {}
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
// Per-blog terms: blog => term_id => [name, slug, parent, taxonomy].
$GLOBALS['ec_sc_terms'] = array(
	7 => array(
		10 => array( 'United States', 'united-states', 0, 'location' ),
		11 => array( 'South Carolina', 'south-carolina', 10, 'location' ),
		12 => array( 'Charleston', 'charleston', 11, 'location' ),
		50 => array( 'The Band', 'the-band', 0, 'artist' ),
		55 => array( 'The Room', 'the-room', 0, 'venue' ),
	),
	4 => array(
		12 => array( 'Wrong Blog', 'wrong-blog', 0, 'location' ),
		55 => array( 'Wrong Venue', 'wrong-venue', 0, 'venue' ),
	),
);
$GLOBALS['ec_sc_object_terms'] = array( 7 => array( 900 => array( 11, 12 ) ) );
function ec_sc_term( $term_id ) {
	$row = $GLOBALS['ec_sc_terms'][ get_current_blog_id() ][ (int) $term_id ] ?? null;
	if ( null === $row ) {
		return null;
	}
	return new WP_Term(
		array(
			'term_id'  => (int) $term_id,
			'name'     => $row[0],
			'slug'     => $row[1],
			'parent'   => $row[2],
			'taxonomy' => $row[3],
		)
	);
}
function get_term( $term_id, $taxonomy = '' ) {
	$term = ec_sc_term( $term_id );
	return ( $term && ( '' === $taxonomy || $term->taxonomy === $taxonomy ) ) ? $term : null;
}
function get_the_terms( $post_id, $taxonomy ) {
	$ids = $GLOBALS['ec_sc_object_terms'][ get_current_blog_id() ][ (int) $post_id ] ?? array();
	return $ids ? array_map( 'ec_sc_term', $ids ) : false;
}
function get_ancestors( $term_id, $taxonomy = '', $type = '' ) {
	$out  = array();
	$term = ec_sc_term( $term_id );
	while ( $term && $term->parent > 0 ) {
		$out[] = $term->parent;
		$term  = ec_sc_term( $term->parent );
	}
	return $out;
}
function home_url( $path = '' ) {
	return ( 7 === get_current_blog_id() ? 'https://events.extrachill.com' : 'https://artist.extrachill.com' ) . $path;
}
function add_query_arg( array $args, $url ) {
	return $url . '?' . implode( '&', array_map( static fn( $k, $v ) => $k . '=' . $v, array_keys( $args ), $args ) );
}
$GLOBALS['ec_sc_transients'] = array();
function get_transient( $key ) {
	return $GLOBALS['ec_sc_transients'][ get_current_blog_id() ][ $key ] ?? false;
}
function set_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['ec_sc_transients'][ get_current_blog_id() ][ $key ] = $value;
	return true;
}
function current_time( $type ) {
	return '2026-06-15 12:00:00';
}
$GLOBALS['ec_sc_permalink_structure'] = '/shows/%postname%/';
function get_option( $option ) {
	return 'permalink_structure' === $option && 7 === get_current_blog_id() ? $GLOBALS['ec_sc_permalink_structure'] : false;
}
function extrachill_users_ability_get_user_concert_stats( array $input ) {
	return 7 === get_current_blog_id() && array( 'user_id' => 70 ) === $input ? array( 'total_shows' => 3 ) : new WP_Error();
}

/** Per-blog fake $wpdb: event dates rows and artist location counts. */
class EC_SC_Wpdb {
	public $prefix = 'wp_4_';
	public $posts  = 'wp_posts';
	public $term_relationships = 'wp_term_relationships';
	public $term_taxonomy      = 'wp_term_taxonomy';
	public $queries = array();
	public $dates   = array(
		'wp_7_datamachine_event_dates' => array(
			900 => array( '2026-07-01 20:00:00', null ),
			901 => array( '2026-06-15 10:00:00', '2026-06-15 23:00:00' ),
			902 => array( '2026-06-01 20:00:00', null ),
		),
	);
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $query, 1 );
		}
		return $query;
	}
	public function get_row( $query ) {
		$this->queries[] = $query;
		if ( ! preg_match( '/FROM (\S+) WHERE post_id = (\d+)/', $query, $m ) ) {
			return null;
		}
		$row = $this->dates[ $m[1] ][ (int) $m[2] ] ?? null;
		return $row ? (object) array( 'start_datetime' => $row[0], 'end_datetime' => $row[1] ) : null;
	}
	public function get_results( $query ) {
		$this->queries[] = $query;
		// Location counts exist only in the Events blog's tables.
		if ( 'wp_7_' !== $this->prefix || ! str_contains( $query, 'att.term_id = 50' ) ) {
			return array();
		}
		return array(
			(object) array( 'term_id' => 12, 'shows' => 4 ),
			(object) array( 'term_id' => 11, 'shows' => 9 ),
		);
	}
}
$GLOBALS['wpdb'] = new EC_SC_Wpdb();

$ec_sc_failures = 0;
function ec_sc_check( $condition, string $message ): void {
	global $ec_sc_failures;
	if ( $condition ) {
		echo "PASS: {$message}\n";
		return;
	}
	++$ec_sc_failures;
	echo "FAIL: {$message}\n";
}

require_once dirname( __DIR__ ) . '/inc/core/blog-ids.php';
require_once dirname( __DIR__ ) . '/inc/core/site-contracts.php';

$contract_real = realpath( $ec_events_dir . '/contract.php' );

// ---- Loader: scheduled before muplugins_loaded.
ec_boot_site_contracts();
ec_sc_check( array( array( 'muplugins_loaded', 'ec_load_site_contracts', 0 ) ) === $GLOBALS['ec_sc_hooks'], 'Before muplugins_loaded (network plugin loaded early) the loader waits for that hook.' );
ec_sc_check( array() === ec_loaded_site_contracts(), 'Nothing loads before muplugins_loaded.' );
ec_sc_check( ! function_exists( 'extrachill_events_submit_url' ), 'Events helpers do not exist before the contract loads (artist blog, events inactive).' );

// Invalid and missing entries are ignored, valid ones still load.
add_filter(
	'ec_site_contracts',
	static function ( array $contracts ): array {
		$contracts['traversal'] = array( 'plugin' => '..', 'file' => 'contract.php' );
		$contracts['escape']    = array( 'plugin' => 'extrachill-events', 'file' => '../extrachill-network/extrachill-network.php' );
		$contracts['absent']    = array( 'plugin' => 'not-installed', 'file' => 'contract.php' );
		$contracts['malformed'] = 'contract.php';
		return $contracts;
	}
);

// Simulate WordPress firing muplugins_loaded on the artist blog.
$hooks_before   = count( $GLOBALS['ec_sc_hooks'] );
$filters_before = array_sum( array_map( 'count', $GLOBALS['ec_sc_filters'] ) );
$loaded         = ec_load_site_contracts();
ec_sc_check( array( 'events' => $contract_real ) === $loaded, 'The Events contract loads from WP_PLUGIN_DIR through the symlinked plugin dir, at its real path.' );
ec_sc_check( ec_site_contract_loaded( 'events' ) && ! ec_site_contract_loaded( 'absent' ) && ! ec_site_contract_loaded( 'traversal' ) && ! ec_site_contract_loaded( 'escape' ), 'Only valid, installed contracts are reported loaded.' );
ec_sc_check( 4 === get_current_blog_id(), 'Loading happens on the current blog (artist) without switching.' );
ec_sc_check( ! class_exists( 'ExtraChillEvents', false ) && ! defined( 'EXTRACHILL_EVENTS_VERSION' ), 'extrachill-events itself is not loaded.' );
foreach ( array( 'extrachill_events_get_event_scene_term', 'extrachill_events_event_scene_city', 'extrachill_events_get_event_timing', 'extrachill_events_artist_home_city', 'extrachill_events_artist_home_city_for_term', 'extrachill_events_submit_url', 'extrachill_events_concert_stats', 'extrachill_events_public_venue' ) as $fn ) {
	ec_sc_check( function_exists( $fn ), "Contract defines {$fn}() on a blog without extrachill-events." );
}
ec_sc_check( count( $GLOBALS['ec_sc_hooks'] ) === $hooks_before && array_sum( array_map( 'count', $GLOBALS['ec_sc_filters'] ) ) === $filters_before, 'Loading the Events contract registers no hooks (no render, admin, asset or cron work).' );

// ---- Double load is a no-op.
ec_sc_check( array( 'events' => $contract_real ) === ec_load_site_contracts(), 'Running the loader again is a no-op.' );
ec_sc_check( true === require_once WP_PLUGIN_DIR . '/extrachill-events/contract.php', "The owning plugin's own require_once through the symlinked path is a no-op." );
ec_sc_check( true === require_once $contract_real, 'require_once of the real path is a no-op.' );
mkdir( WP_PLUGIN_DIR . '/copy' );
copy( $contract_real, WP_PLUGIN_DIR . '/copy/contract.php' );
require WP_PLUGIN_DIR . '/copy/contract.php';
ec_sc_check( EXTRACHILL_EVENTS_CONTRACT_FILE === $contract_real, 'A second copy at another path returns early without redeclaring anything.' );
$included = array_filter( get_included_files(), static fn( $file ) => str_ends_with( $file, '/contract.php' ) && str_contains( $file, 'extrachill-events' ) );
ec_sc_check( array( $contract_real ) === array_values( $included ), 'The Events contract is compiled once.' );

// Production: wp-settings.php includes network plugins after muplugins_loaded, so the loader runs at once.
$GLOBALS['ec_sc_did']['muplugins_loaded'] = 1;
$hooks_before                            = count( $GLOBALS['ec_sc_hooks'] );
ec_boot_site_contracts();
ec_sc_check( count( $GLOBALS['ec_sc_hooks'] ) === $hooks_before, 'After muplugins_loaded (production network-plugin include) the loader runs immediately instead of scheduling.' );

// ---- Events contract helpers return real Events values from the artist blog.
$GLOBALS['ec_sc_switches'] = 0;
ec_sc_check( 'upcoming' === extrachill_events_get_event_timing( 900 ), 'Timing: a future start is upcoming.' );
ec_sc_check( 'ongoing' === extrachill_events_get_event_timing( 901 ), 'Timing: started and not yet ended is ongoing.' );
ec_sc_check( 'past' === extrachill_events_get_event_timing( 902 ), 'Timing: started with no end is past.' );
ec_sc_check( 'past' === extrachill_events_get_event_timing( 999 ), 'Timing: a missing dates row defaults to past, like datamachine_get_event_timing().' );
ec_sc_check( 'upcoming' === extrachill_events_get_event_timing( 999, 0, 'upcoming' ), 'Timing: callers can choose the unknown state.' );
ec_sc_check( str_contains( end( $GLOBALS['wpdb']->queries ), 'wp_7_datamachine_event_dates' ), 'Timing reads the Events blog dates table.' );
ec_sc_check( 5 === $GLOBALS['ec_sc_switches'] && 4 === get_current_blog_id(), 'Each timing read switches to Events once and restores the artist blog.' );

ec_sc_check(
	array(
		'term_id' => 12,
		'slug'    => 'charleston',
		'name'    => 'Charleston',
	) === extrachill_events_event_scene_city( 900 ),
	'Scene city: the event city-depth location term from the Events blog, as a plain array.'
);
ec_sc_check( null === extrachill_events_event_scene_city( 902 ), 'Scene city: null without a city-depth term.' );

ec_sc_check( 'https://events.extrachill.com/submit' === extrachill_events_submit_url(), 'Submit URL: the Events site /submit, not the calling blog.' );
ec_sc_check( 'https://events.extrachill.com/submit?submit_venue=The%20Room&submit_city=Charleston' === extrachill_events_submit_url( 'The Room', 'Charleston' ), 'Submit URL: namespaced, encoded prefill.' );

ec_sc_check( 'Charleston, SC' === extrachill_events_artist_home_city_for_term( 50 ), 'Home city: the most frequent city-depth event location, labelled with the state code.' );
ec_sc_check( array( 'city' => 'Charleston, SC' ) === ( $GLOBALS['ec_sc_transients'][7]['ec_artist_home_city_50'] ?? null ) && empty( $GLOBALS['ec_sc_transients'][4] ), 'Home city: cached on the Events blog, not the caller blog.' );
ec_sc_check( '' === extrachill_events_artist_home_city_for_term( 0 ), 'Home city: empty for an invalid term.' );
ec_sc_check( array( 'total_shows' => 3 ) === extrachill_events_concert_stats( 70 ), 'Concert stats delegates to the network-active Users callback on Events.' );
ec_sc_check( null === extrachill_events_concert_stats( 71 ), 'Concert stats returns null instead of exposing a WP_Error.' );
ec_sc_check(
	array( 'id' => 55, 'name' => 'The Room', 'link' => 'https://events.extrachill.com/shows/venue/the-room/', 'avatar_url' => '' ) === extrachill_events_public_venue( 55 ),
	'Public venue uses the Events term and permalink structure, not the caller’s.'
);
$GLOBALS['ec_sc_permalink_structure'] = '';
ec_sc_check( 'https://events.extrachill.com/?venue=the-room' === extrachill_events_public_venue( 55 )['link'], 'Public venue honours plain permalinks.' );
ec_sc_check( null === extrachill_events_public_venue( 50 ), 'Public venue rejects a term from another taxonomy.' );
ec_sc_check( 4 === get_current_blog_id() && array( 4 ) === $GLOBALS['ec_sc_blog_stack'], 'Every helper restores the caller blog.' );

// ---- Boot cost: loader + Events contract, cold, per request.
$samples = array();
for ( $i = 0; $i < 7; $i++ ) {
	$out    = shell_exec( escapeshellarg( PHP_BINARY ) . ' -d opcache.enable_cli=0 ' . escapeshellarg( __FILE__ ) . ' --bench' );
	$result = json_decode( (string) $out, true );
	if ( ! is_array( $result ) || array( 'events' ) !== ( $result['loaded'] ?? null ) ) {
		ec_sc_check( false, 'Boot-cost child loaded the Events contract: ' . trim( (string) $out ) );
		break;
	}
	$samples[] = (int) $result['ns'];
}
if ( $samples ) {
	sort( $samples );
	$median_ms = $samples[ intdiv( count( $samples ), 2 ) ] / 1e6;
	printf( "INFO: loader + expanded events contract boot cost (cold, no opcache): median %.3f ms, min %.3f ms, max %.3f ms over %d runs\n", $median_ms, $samples[0] / 1e6, end( $samples ) / 1e6, count( $samples ) );
	ec_sc_check( $median_ms < 1.0, 'Loader + Events contract add under 1 ms per request.' );
}

if ( $ec_sc_failures > 0 ) {
	echo "{$ec_sc_failures} site contract check(s) failed.\n";
	exit( 1 );
}
echo "Site contract checks passed.\n";

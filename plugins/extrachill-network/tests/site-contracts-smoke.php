<?php
/**
 * Site contract loader and owner contracts smoke (Extra-Chill/extrachill#2694).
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
 * - route affinity matches the production snapshot, with longest prefix first;
 * - boot cost: report CPU time for contracts and publisher registration.
 *
 * Run: php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 tests/site-contracts-smoke.php
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable -- Standalone CLI harness with file-level WordPress doubles.

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$ec_events_dir = realpath( dirname( __DIR__, 2 ) . '/extrachill-events' );
if ( false === $ec_events_dir || ! is_file( $ec_events_dir . '/contract.php' ) ) {
	fwrite( STDERR, "extrachill-events/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

$ec_artist_dir = realpath( dirname( __DIR__, 2 ) . '/extrachill-artist-platform' );
if ( false === $ec_artist_dir || ! is_file( $ec_artist_dir . '/contract.php' ) ) {
	fwrite( STDERR, "extrachill-artist-platform/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

$ec_shop_dir = realpath( dirname( __DIR__, 2 ) . '/extrachill-shop' );
if ( false === $ec_shop_dir || ! is_file( $ec_shop_dir . '/contract.php' ) ) {
	fwrite( STDERR, "extrachill-shop/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

$ec_wire_dir = dirname( __DIR__, 2 ) . '/extrachill-news-wire';
$wire_real   = realpath( $ec_wire_dir . '/contract.php' );
if ( false === $wire_real ) {
	fwrite( STDERR, "extrachill-news-wire/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

$ec_community_dir = dirname( __DIR__, 2 ) . '/extrachill-community';
$community_real   = realpath( $ec_community_dir . '/contract.php' );
if ( false === $community_real ) {
	fwrite( STDERR, "extrachill-community/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

$ec_booking_dir = realpath( dirname( __DIR__, 2 ) . '/extrachill-booking' );
if ( false === $ec_booking_dir || ! is_file( $ec_booking_dir . '/contract.php' ) ) {
	fwrite( STDERR, "Booking contract not found.\n" );
	exit( 1 );
}

$ec_blog_dir = realpath( dirname( __DIR__, 2 ) . '/extrachill-blog' );
if ( false === $ec_blog_dir || ! is_file( $ec_blog_dir . '/contract.php' ) ) {
	fwrite( STDERR, "extrachill-blog/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

$ec_newsletter_dir = realpath( dirname( __DIR__, 2 ) . '/extrachill-newsletter' );
if ( false === $ec_newsletter_dir || ! is_file( $ec_newsletter_dir . '/contract.php' ) ) {
	fwrite( STDERR, "extrachill-newsletter/contract.php not found next to extrachill-network.\n" );
	exit( 1 );
}

// Production layout: plugin dirs are symlinks into release dirs.
$ec_plugin_dir = sys_get_temp_dir() . '/ec-site-contracts-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $ec_plugin_dir );
symlink( $ec_events_dir, $ec_plugin_dir . '/extrachill-events' );
symlink( $ec_artist_dir, $ec_plugin_dir . '/extrachill-artist-platform' );
symlink( $ec_shop_dir, $ec_plugin_dir . '/extrachill-shop' );
symlink( $ec_wire_dir, $ec_plugin_dir . '/extrachill-news-wire' );
symlink( $ec_community_dir, $ec_plugin_dir . '/extrachill-community' );
$ec_link_pages_dir = dirname( __DIR__, 2 ) . '/extrachill-link-pages';
$ec_network_dir = dirname( __DIR__ );
symlink( $ec_network_dir, $ec_plugin_dir . '/extrachill-network' );
symlink( $ec_link_pages_dir, $ec_plugin_dir . '/extrachill-link-pages' );
symlink( $ec_booking_dir, $ec_plugin_dir . '/extrachill-booking' );
symlink( $ec_blog_dir, $ec_plugin_dir . '/extrachill-blog' );
symlink( $ec_newsletter_dir, $ec_plugin_dir . '/extrachill-newsletter' );
register_shutdown_function(
	static function () use ( $ec_plugin_dir ) {
		@unlink( $ec_plugin_dir . '/extrachill-blog' );
		@unlink( $ec_plugin_dir . '/extrachill-booking' );
		@unlink( $ec_plugin_dir . '/extrachill-events' );
		@unlink( $ec_plugin_dir . '/extrachill-artist-platform' );
		@unlink( $ec_plugin_dir . '/extrachill-shop' );
		@unlink( $ec_plugin_dir . '/extrachill-news-wire' );
		@unlink( $ec_plugin_dir . '/extrachill-community' );
		@unlink( $ec_plugin_dir . '/extrachill-network' );
		@unlink( $ec_plugin_dir . '/extrachill-link-pages' );
		@unlink( $ec_plugin_dir . '/extrachill-newsletter' );
		@array_map( 'unlink', glob( $ec_plugin_dir . '/copy/*' ) ?: array() );
		@rmdir( $ec_plugin_dir . '/copy' );
		@rmdir( $ec_plugin_dir );
	}
);
define( 'WP_PLUGIN_DIR', $ec_plugin_dir );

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
function __( $message, $domain ) {
	return $message;
}
function wp_doing_cron() {
	return false;
}

// ---- Blogs.
$GLOBALS['ec_sc_blog_stack'] = array( 1 );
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

function get_site( $id ) {
	return in_array( $id, array( 1, 4, 7 ), true ) ? (object) array( 'blog_id' => $id ) : null;
}
function wp_next_scheduled( $hook, $args ) {
	return $GLOBALS['ec_sc_cron'][ get_current_blog_id() ][ $hook ][ json_encode( $args ) ] ?? false;
}
function wp_schedule_single_event( $time, $hook, $args ) {
	++$GLOBALS['ec_sc_cron_writes'];
	$GLOBALS['ec_sc_cron'][ get_current_blog_id() ][ $hook ][ json_encode( $args ) ] = $time;
	return true;
}

// ---- Core doubles used by the Events contract.
class WP_Term {
	public $term_id;
	public $name;
	public $slug;
	public $parent;
	public $taxonomy;
	public $count;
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
			'count'    => $row[4] ?? 0,
		)
	);
}
function get_term( $term_id, $taxonomy = '' ) {
	$term = ec_sc_term( $term_id );
	return ( $term && ( '' === $taxonomy || $term->taxonomy === $taxonomy ) ) ? $term : null;
}
function get_terms( $args ) {
	$terms = array_map( 'ec_sc_term', array_keys( $GLOBALS['ec_sc_terms'][ get_current_blog_id() ] ?? array() ) );
	return array_values( array_filter( $terms, static fn( $term ) => $args['taxonomy'] === $term->taxonomy && ( ! $args['hide_empty'] || $term->count > 0 ) ) );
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
function delete_transient( $key ) {
	unset( $GLOBALS['ec_sc_transients'][ get_current_blog_id() ][ $key ] );
}
function current_time( $type ) {
	return 'Y-m-d' === $type && 7 === get_current_blog_id() ? '2026-06-15' : '2026-06-15 12:00:00';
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
	public $usermeta = 'wp_usermeta';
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
	public function get_blog_prefix( $blog_id = null ) {
		return 'wp_' . (int) ( $blog_id ?? get_current_blog_id() ) . '_';
	}
	public function esc_like( $value ) {
		return addcslashes( $value, '_%\\' );
	}
	public function get_var( $query ) {
		$this->queries[] = $query;
		if ( str_starts_with( $query, 'SHOW TABLES' ) ) {
			return isset( $this->dates[ $this->prefix . 'datamachine_event_dates' ] ) ? $this->prefix . 'datamachine_event_dates' : null;
		}
		if ( str_contains( $query, 'COUNT(DISTINCT post_id)' ) && str_contains( $query, "'2026-06-15 00:00:00'" ) && 'wp_7_' === $this->prefix ) {
			return count( array_filter( $this->dates['wp_7_datamachine_event_dates'], static fn( $row ) => $row[0] >= '2026-06-15 00:00:00' ) );
		}
		if ( 4 === get_current_blog_id() && preg_match( "/FROM wp_usermeta WHERE meta_key = 'last_active' AND meta_value > (\\d+)/", $query, $matches ) ) {
			return count( array_filter( array( time(), time() - 3600 ), static fn( $time ) => $time > (int) $matches[1] ) );
		}
		throw new RuntimeException( 'Unexpected query: ' . $query );
	}
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%[dsi]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $query, 1 );
		}
		return $query;
	}
	public function get_row( $query ) {
		$this->queries[] = $query;
		if ( ! preg_match( "/CASE WHEN ed\.start_datetime >= '([^']+)' THEN 'upcoming' WHEN \(ed\.start_datetime < '\\1' AND ed\.end_datetime >= '\\1'\) THEN 'ongoing' ELSE 'past' END AS timing FROM (\S+) ed WHERE ed\.post_id = (\d+)/", $query, $m ) ) {
			return null;
		}
		$row = $this->dates[ $m[2] ][ (int) $m[3] ] ?? null;
		return $row ? (object) array(
			'start_datetime' => $row[0],
			'timing'         => $row[0] >= $m[1] ? 'upcoming' : ( null !== $row[1] && $row[1] >= $m[1] ? 'ongoing' : 'past' ),
		) : null;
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
require_once dirname( __DIR__ ) . '/inc/core/site-primitives.php';

$contract_real = realpath( $ec_events_dir . '/contract.php' );

$artist_real = realpath( $ec_artist_dir . '/contract.php' );
$newsletter_real = realpath( $ec_newsletter_dir . '/contract.php' );
$shop_real   = realpath( $ec_shop_dir . '/contract.php' );
$network_real = realpath( $ec_network_dir . '/contract.php' );
$link_pages_real = realpath( $ec_link_pages_dir . '/contract.php' );
$booking_real = realpath( $ec_booking_dir . '/contract.php' );
$blog_real   = realpath( $ec_blog_dir . '/contract.php' );
$expected    = array( 'artist' => $artist_real, 'events' => $contract_real, 'booking' => $booking_real, 'main' => $blog_real, 'network' => $network_real, 'link_pages' => $link_pages_real, 'community' => $community_real, 'newsletter' => $newsletter_real, 'shop' => $shop_real, 'wire' => $wire_real );

// Measure CPU time for the first include and load; runner scheduling is not boot work.
function ec_sc_cpu_us(): int {
	$usage = getrusage();
	return ( $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] ) * 1000000
		+ $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}
$loader_file    = dirname( __DIR__ ) . '/inc/core/site-contracts.php';
$publisher_file = dirname( __DIR__ ) . '/inc/core/ability-site-affinity.php';
// Time request startup with warm bytecode, not the one-time deploy compilation.
$warm = function_exists( 'opcache_compile_file' ) && (bool) ini_get( 'opcache.enable_cli' );
if ( $warm ) {
	foreach ( array_merge( array_values( $expected ), array(
		$ec_artist_dir . '/inc/core/artist-contract-storage.php',
		$ec_network_dir . '/inc/taxonomy/artist-hub-contract.php',
	) ) as $file ) {
		ec_sc_check( opcache_compile_file( $file ) && opcache_is_script_cached( $file ), 'The boot benchmark bytecode is cached.' );
	}
}
$started = ec_sc_cpu_us();
require_once $loader_file;
$loader_us = ec_sc_cpu_us() - $started;

// Measure each added contract individually before exercising loader discovery.
$preload_hooks = $GLOBALS['ec_sc_hooks'];
$preload_filters = $GLOBALS['ec_sc_filters'];
foreach ( array( 'community' => $community_real, 'newsletter' => realpath( $ec_newsletter_dir . '/contract.php' ) ) as $owner => $file ) {
	$before = ec_sc_cpu_us();
	require_once $file;
	$elapsed = ec_sc_cpu_us() - $before;
	$loader_us += $elapsed;
	printf( "INFO: %s contract: %.3f ms CPU\n", $owner, $elapsed / 1000 );
}
ec_sc_check( $preload_hooks === $GLOBALS['ec_sc_hooks'] && $preload_filters === $GLOBALS['ec_sc_filters'], 'Community and Newsletter register no hooks.' );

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

// Simulate WordPress firing muplugins_loaded on the main blog.
$hooks_before   = count( $GLOBALS['ec_sc_hooks'] );
$filters_before = array_sum( array_map( 'count', $GLOBALS['ec_sc_filters'] ) );
$started        = ec_sc_cpu_us();
$loaded         = ec_load_site_contracts();
$contracts_us   = ec_sc_cpu_us() - $started;
ec_sc_check( count( $GLOBALS['ec_sc_hooks'] ) === $hooks_before && array_sum( array_map( 'count', $GLOBALS['ec_sc_filters'] ) ) === $filters_before, 'Loading the contracts registers no hooks (no render, admin, asset or cron work).' );
$started = ec_sc_cpu_us();
require_once $publisher_file;
ec_schedule_site_ability_publication_on_cron(); // Ordinary wp_loaded callback.
$boot_ms = ( $loader_us + $contracts_us + ec_sc_cpu_us() - $started ) / 1000;
printf( "INFO: contracts + ability publisher boot: %.3f ms CPU (%s owner bytecode)\n", $boot_ms, $warm ? 'warm' : 'cold' );
ec_sc_check( $expected === $loaded, 'All contracts load from WP_PLUGIN_DIR through symlinked plugin dirs, at their real paths.' );
ec_sc_check( function_exists( 'ec_blog_article_status' ) && ! defined( 'EXTRACHILL_BLOG_VERSION' ), 'Main publishes article helpers without loading the Blog runtime.' );
printf( "INFO: owner contract loading: %.3f ms CPU\n", $contracts_us / 1000 );
ec_sc_check( ec_site_contract_loaded( 'events' ) && ! ec_site_contract_loaded( 'absent' ) && ! ec_site_contract_loaded( 'traversal' ) && ! ec_site_contract_loaded( 'escape' ), 'Only valid, installed contracts are reported loaded.' );
ec_sc_check( array( 1 ) === $GLOBALS['ec_sc_blog_stack'] && 0 === $GLOBALS['ec_sc_switches'], 'All contracts load on main without switching blogs.' );
ec_sc_check( ! class_exists( 'ExtraChillEvents', false ) && ! defined( 'EXTRACHILL_EVENTS_VERSION' ), 'extrachill-events itself is not loaded.' );
foreach ( array( 'extrachill_events_get_event_scene_term', 'extrachill_events_event_scene_city', 'extrachill_events_get_event_timing', 'extrachill_events_artist_home_city', 'extrachill_events_artist_home_city_for_term', 'extrachill_events_submit_url', 'extrachill_events_concert_stats', 'extrachill_events_public_venue' ) as $fn ) {
	ec_sc_check( function_exists( $fn ), "Contract defines {$fn}() on a blog without extrachill-events." );
}

// Route ownership resolves without loading either owner's main plugin file.
add_filter( 'ec_site_contracts', static function ( array $contracts ): array {
	$contracts['docs']['routes'][] = '/registry-smoke/';
	return $contracts;
} );
ec_sc_check( 'docs' === ec_get_route_site_affinity( '/registry-smoke/test' ), 'The filtered contract declarations supply route prefixes.' );
ec_sc_check( 'shop' === ec_get_route_site_affinity( '/extrachill/v1/events/tickets/checkout/session' ), 'Shop checkout takes precedence over the Events family.' );
ec_sc_check( 'events' === ec_get_route_site_affinity( '/extrachill/v1/events/tickets/42/go' ), 'Non-checkout event ticket routes still belong to Events.' );
$routes = json_decode( file_get_contents( __DIR__ . '/fixtures/route-affinity-snapshot.json' ), true, 512, JSON_THROW_ON_ERROR )['routes'];
$mismatches = array();
foreach ( $routes as $route => $owner ) {
	if ( $owner !== ec_get_route_site_affinity( $route ) ) {
		$mismatches[] = $route;
	}
}
ec_sc_check( 186 === count( $routes ) && ! $mismatches, 'All 186 production routes retain their affinity. Mismatches: ' . implode( ', ', $mismatches ) );

// ---- Double load is a no-op.
ec_sc_check( $expected === ec_load_site_contracts(), 'Running the loader again is a no-op.' );
ec_sc_check( true === require_once WP_PLUGIN_DIR . '/extrachill-events/contract.php', "The owning plugin's own require_once through the symlinked path is a no-op." );
ec_sc_check( true === require_once $contract_real, 'require_once of the real path is a no-op.' );
mkdir( WP_PLUGIN_DIR . '/copy' );
copy( $contract_real, WP_PLUGIN_DIR . '/copy/contract.php' );
require WP_PLUGIN_DIR . '/copy/contract.php';
ec_sc_check( EXTRACHILL_EVENTS_CONTRACT_FILE === $contract_real, 'A second copy at another path returns early without redeclaring anything.' );
ec_sc_check( ! defined( 'EXTRACHILL_ARTIST_PLATFORM_VERSION' ) && function_exists( 'ec_get_linked_members' ), 'The Artist API exists without loading Artist Platform.' );
ec_sc_check( true === require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/contract.php', 'Artist Platform require_once is a no-op.' );
ec_sc_check( true === require_once WP_PLUGIN_DIR . '/extrachill-shop/contract.php', 'Shop require_once is a no-op.' );
copy( $shop_real, WP_PLUGIN_DIR . '/copy/shop.php' );
require WP_PLUGIN_DIR . '/copy/shop.php';
ec_sc_check( EXTRACHILL_SHOP_CONTRACT_FILE === $shop_real, 'A copied Shop contract leaves the original in place.' );
copy( $artist_real, WP_PLUGIN_DIR . '/copy/artist.php' );
require WP_PLUGIN_DIR . '/copy/artist.php';
ec_sc_check( EXTRACHILL_ARTIST_PLATFORM_CONTRACT_FILE === $artist_real, 'A copied Artist contract leaves the original in place.' );
foreach ( array( 'extrachill-community' => 'EXTRACHILL_COMMUNITY_CONTRACT_FILE', 'extrachill-news-wire' => 'EXTRACHILL_NEWS_WIRE_CONTRACT_FILE' ) as $plugin => $sentinel ) {
	$path = WP_PLUGIN_DIR . '/' . $plugin . '/contract.php';
	ec_sc_check( true === require_once $path, "{$plugin} require_once is a no-op." );
	$copy = WP_PLUGIN_DIR . '/copy/' . $plugin . '.php';
	copy( $path, $copy );
	require $copy;
	ec_sc_check( realpath( $path ) === constant( $sentinel ), "A copied {$plugin} contract leaves the original in place." );
}
$included = array_filter( get_included_files(), static fn( $file ) => str_ends_with( $file, '/contract.php' ) && str_contains( $file, 'extrachill-events' ) );
ec_sc_check( array( $contract_real ) === array_values( $included ), 'The Events contract is compiled once.' );

// Production: wp-settings.php includes network plugins after muplugins_loaded, so the loader runs at once.
$GLOBALS['ec_sc_did']['muplugins_loaded'] = 1;
$hooks_before                            = count( $GLOBALS['ec_sc_hooks'] );
ec_boot_site_contracts();
ec_sc_check( count( $GLOBALS['ec_sc_hooks'] ) === $hooks_before, 'After muplugins_loaded (production network-plugin include) the loader runs immediately instead of scheduling.' );

// ---- Community contract uses Community storage, not the current site's posts.
function get_posts( $args ) {
	$GLOBALS['ec_sc_community_query'] = $args;
	return 2 === get_current_blog_id() && 42 === $args['author'] ? array( 11 ) : array();
}

$since = strtotime( '2026-08-01 UTC' );
$until = strtotime( '2026-08-03 UTC' );
ec_sc_check( ec_community_has_published_contribution( 42, $since, $until ), 'Community finds a published contribution from off-site.' );
ec_sc_check( ! ec_community_has_published_contribution( 41, $since, $until ), 'Community does not attribute another author\'s posts.' );
ec_sc_check( ! ec_community_has_published_contribution( 42, $until, $since ), 'Community rejects an inverted observation window.' );
$query = $GLOBALS['ec_sc_community_query'];
ec_sc_check( array( 'topic', 'reply' ) === $query['post_type'] && 'publish' === $query['post_status'] && 'ids' === $query['fields'] && 1 === $query['numberposts'], 'Community scopes the bounded query to published topics and replies.' );
ec_sc_check( array( 'column' => 'post_date_gmt', array( 'after' => '2026-08-01 00:00:00', 'inclusive' => true ), array( 'before' => '2026-08-03 00:00:00' ) ) === $query['date_query'], 'Community preserves the inclusive start and exclusive end in UTC.' );
ec_sc_check( array( 1 ) === $GLOBALS['ec_sc_blog_stack'], 'Community restores the caller context.' );
ec_sc_check( true === require_once WP_PLUGIN_DIR . '/extrachill-community/contract.php', 'Community require_once is a no-op.' );
copy( $community_real, WP_PLUGIN_DIR . '/copy/community.php' );
require WP_PLUGIN_DIR . '/copy/community.php';
ec_sc_check( EXTRACHILL_COMMUNITY_CONTRACT_FILE === $community_real, 'A copied Community contract leaves the original in place.' );

// ---- Events contract helpers return real Events values from the artist blog.
$GLOBALS['ec_sc_blog_stack'] = array( 4 );
$GLOBALS['ec_sc_switches']   = 0;
ec_sc_check( 'upcoming' === extrachill_events_get_event_timing( 900 ), 'Timing: a future start is upcoming.' );
ec_sc_check( 'ongoing' === extrachill_events_get_event_timing( 901 ), 'Timing: started and not yet ended is ongoing.' );
ec_sc_check( 'past' === extrachill_events_get_event_timing( 902 ), 'Timing: started with no end is past.' );
ec_sc_check( 'past' === extrachill_events_get_event_timing( 999 ), 'Timing: a missing dates row defaults to past, like datamachine_get_event_timing().' );
ec_sc_check( 'upcoming' === extrachill_events_get_event_timing( 999, 0, 'upcoming' ), 'Timing: callers can choose the unknown state.' );
ec_sc_check( str_contains( end( $GLOBALS['wpdb']->queries ), 'wp_7_datamachine_event_dates' ), 'Timing reads the Events blog dates table.' );
ec_sc_check( 5 === $GLOBALS['ec_sc_switches'] && 4 === get_current_blog_id(), 'Each timing read switches to Events once and restores the artist blog.' );
ec_sc_check(
	array(
		'dates'              => 'wp_7_datamachine_event_dates',
		'posts'              => 'wp_7_posts',
		'term_relationships' => 'wp_7_term_relationships',
		'term_taxonomy'      => 'wp_7_term_taxonomy',
		'terms'              => 'wp_7_terms',
	) === extrachill_events_table_names(),
	'Table names default to the Events blog.'
);
ec_sc_check( 'wp_1_datamachine_event_dates' === extrachill_events_table_names( 1 )['dates'], 'Table names accept an explicit blog.' );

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
ec_sc_check( 'Charleston, SC' === extrachill_events_artist_top_show_city( 50 ) && '' === extrachill_events_artist_top_show_city( 0 ), 'Top show city: the most played city, empty for an invalid term.' );
ec_sc_check( '' === extrachill_events_artist_home_city_for_term( 0 ), 'Home city: empty for an invalid term.' );
ec_sc_check( array( 'total_shows' => 3 ) === extrachill_events_concert_stats( 70 ), 'Concert stats delegates to the network-active Users callback on Events.' );
ec_sc_check( null === extrachill_events_concert_stats( 71 ), 'Concert stats returns null instead of exposing a WP_Error.' );
ec_sc_check(
	array( 'id' => 55, 'name' => 'The Room', 'link' => 'https://events.extrachill.com/shows/venue/the-room/', 'avatar_url' => '' ) === extrachill_events_public_venue( 55 ),
	'Public venue uses the Events term and permalink structure, not the caller’s.'
);
ec_sc_check( array( 'name' => 'The Room', 'url' => 'https://events.extrachill.com/shows/venue/the-room/' ) === extrachill_events_claim_subject( 'venue', 55 ), 'Claim subject reads the canonical venue, not a colliding caller term.' );
$GLOBALS['ec_sc_permalink_structure'] = '';
ec_sc_check( 'https://events.extrachill.com/?venue=the-room' === extrachill_events_public_venue( 55 )['link'], 'Public venue honours plain permalinks.' );
ec_sc_check( null === extrachill_events_public_venue( 50 ), 'Public venue rejects a term from another taxonomy.' );
ec_sc_check( 4 === get_current_blog_id() && array( 4 ) === $GLOBALS['ec_sc_blog_stack'], 'Every helper restores the caller blog.' );

require __DIR__ . '/support/artist-identity-wp-objects.php';

ec_sc_check( 'published' === extrachill_events_attendance_target_state( 900, 7 ), 'Attendance recognizes a published event on the target site.' );
ec_sc_check( 'event_not_published' === extrachill_events_attendance_target_state( 901, 7 ), 'Attendance rejects a draft event.' );
ec_sc_check( 'invalid_event_post_type' === extrachill_events_attendance_target_state( 902, 7 ), 'Attendance rejects a regular WordPress post.' );
ec_sc_check( 'event_not_found' === extrachill_events_attendance_target_state( 999, 7 ), 'Attendance reports a missing ID.' );
ec_sc_check( 'The Show' === extrachill_events_event_title( 900, 7 ), 'Event title resolves in Events context.' );
ec_sc_check( 'https://events.extrachill.com/shows/900' === extrachill_events_event_permalink( 900, 7 ), 'Event permalink resolves in Events context.' );
ec_sc_check( 'https://events.extrachill.com/shows/venue/the-room/' === extrachill_events_term_archive_url( 'the-room', 'venue', 7 ), 'Venue archive uses the target site and term.' );
ec_sc_check( '' === extrachill_events_term_archive_url( 'the-room', 'unsupported', 7 ), 'Archive rejects unsupported taxonomies.' );
ec_sc_check( array( 4 ) === $GLOBALS['ec_sc_blog_stack'], 'Event projections restore the caller context.' );

// Products exist only on Shop. The query double checks the request shape.
class WP_Query {
	public $posts = array();
	public $found_posts = 0;
	public function __construct( $args ) {
		if ( get_current_blog_id() !== ec_get_blog_id( 'shop' ) || 'publish' !== $args['post_status'] || 'product' !== $args['post_type'] ) {
			return;
		}
		$meta = $args['meta_query'];
		if ( 'artist' !== $meta[0]['value'] || ! in_array( '40', array_map( 'strval', (array) $meta[1]['value'] ), true ) ) {
			return;
		}
		$this->posts = array( 123 );
		$this->found_posts = $args['no_found_rows'] ? 0 : 2;
	}
}
ec_sc_check( 2 === extrachill_shop_published_seller_product_count( 'artist', array( 39, 40 ) ), 'Shop count matches a list of artist sellers.' );
ec_sc_check( 1 === extrachill_shop_published_seller_product_count( 'artist', array( 40 ), true ), 'Shop existence does not rely on found rows.' );
ec_sc_check( 0 === extrachill_shop_published_seller_product_count( 'venue', array( 40 ), true ), 'Shop does not conflate seller types.' );
ec_sc_check( 0 === extrachill_shop_published_seller_product_count( 'unsupported', array( 40 ) ), 'Shop rejects unsupported seller types.' );
ec_sc_check( array( 4 ) === $GLOBALS['ec_sc_blog_stack'], 'Shop restores the caller context.' );
ec_sc_check( 2 === extrachill_events_upcoming_published_count(), 'The upcoming count includes earlier events today and excludes prior days.' );
$GLOBALS['wpdb']->dates['wp_7_datamachine_event_dates'] = array();
ec_sc_check( 0 === extrachill_events_upcoming_published_count(), 'An installed but empty dates table returns zero.' );
unset( $GLOBALS['wpdb']->dates['wp_7_datamachine_event_dates'] );
ec_sc_check( null === extrachill_events_upcoming_published_count(), 'A missing dates table returns null.' );
ec_sc_check( array( 4 ) === $GLOBALS['ec_sc_blog_stack'], 'The upcoming count restores the caller blog on hits and misses.' );

require __DIR__ . '/../inc/NetworkStats/MetricProvider.php';
require __DIR__ . '/../inc/NetworkStats/AbstractMetricProvider.php';
require __DIR__ . '/../inc/NetworkStats/Providers/OnlineUsersProvider.php';
$switches_before = $GLOBALS['ec_sc_switches'];
$online_users = new \ExtraChillNetwork\NetworkStats\Providers\OnlineUsersProvider();
ec_sc_check( 1 === $online_users->value() && $switches_before === $GLOBALS['ec_sc_switches'], 'Online users count recent network-wide activity without switching blogs.' );

// Artist profile and roster fixtures exist only in artist storage. Read them from Events.
function get_user_meta( $id, $key, $single ) {
	return 22 === $id && 'ec_custom_title' === $key ? 'Scene Reporter' : '';
}
function get_post( $id ) {
	if ( 7 === get_current_blog_id() && in_array( $id, array( 900, 901, 902 ), true ) ) {
		return new WP_Post( $id, 902 === $id ? 'post' : 'data_machine_events', 901 === $id ? 'draft' : 'publish', 'the-show', 'The Show' );
	}
	if ( 2 === get_current_blog_id() && in_array( $id, array( 40, 41 ), true ) ) {
		return (object) array( 'post_type' => 'topic', 'post_status' => 40 === $id ? 'publish' : 'closed', 'post_title' => 'Thread', 'post_content' => 'Community content', 'post_excerpt' => '' );
	}
	if ( 4 !== get_current_blog_id() || ! in_array( $id, array( 40, 41, 42 ), true ) ) {
		return null;
	}
	return new WP_Post( $id, 42 === $id ? 'page' : 'artist_profile', 41 === $id ? 'draft' : 'publish', 'the-band', 'The Band' );
}
function get_permalink( $id ) {
	return get_post( $id ) ? home_url( '/shows/' . $id ) : false;
}
function get_the_title( $id ) {
	return get_post( $id )->post_title ?? '';
}
function get_term_by( $field, $value, $taxonomy ) {
	foreach ( array_keys( $GLOBALS['ec_sc_terms'][ get_current_blog_id() ] ?? array() ) as $id ) {
		$term = ec_sc_term( $id );
		if ( $term && $term->taxonomy === $taxonomy && $term->$field === $value ) {
			return $term;
		}
	}
	return false;
}
function get_term_link( $term, $taxonomy = '' ) {
	if ( ! is_object( $term ) ) {
		$term = get_term( $term, $taxonomy );
		if ( ! $term ) {
			return new WP_Error();
		}
	}
	$taxonomy = '' !== $taxonomy ? $taxonomy : $term->taxonomy;
	return 'artist' === $taxonomy ? home_url( '/artist/' . $term->slug ) : home_url( '/shows/' . $taxonomy . '/' . $term->slug . '/' );
}
function get_post_meta( $id, $key, $single ) {
	return 4 === get_current_blog_id() && 40 === $id && '_artist_term_id' === $key ? '12' : '';
}
function get_userdata( $id ) {
	return 22 === $id ? (object) array( 'ID' => $id ) : false;
}
function absint( $value ) {
	return abs( (int) $value );
}
function get_post_thumbnail_id( $post ) { return 0; }
function taxonomy_exists( $taxonomy ) { return 'artist' === $taxonomy; }
function get_term_meta( $id, $key, $single ) { return 1 === get_current_blog_id() && 12 === $id && '_artist_profile_id' === $key ? '40' : ''; }
require __DIR__ . '/support/artist-identity-runtime.php';
require __DIR__ . '/support/artist-contract-memberships.php';
$GLOBALS['ec_sc_terms'][1][12] = array( 'The Band &amp; Co.', 'the-band', 0, 'artist', 3 );
$GLOBALS['ec_sc_terms'][1][13] = array( 'One Post', 'one-post', 0, 'artist', 1 );
switch_to_blog( 7 );
ec_sc_check( array( 'title' => 'The Band', 'term_id' => '12' ) === ec_artist_booking_profile( 40 ), 'Booking profile preserves raw binding metadata from artist storage.' );
ec_sc_check( null === ec_artist_booking_profile( 41 ) && null === ec_artist_booking_profile( 42 ), 'Booking profile rejects drafts and non-profile posts.' );
ec_sc_check( array( 'name' => 'The Band &amp; Co.', 'profile_id' => '40' ) === ec_artist_booking_term( 12 ), 'Booking term reads the canonical artist, not the colliding Events location.' );
ec_sc_check( null === ec_artist_booking_term( 50 ), 'Booking term does not fall back to an Events artist.' );
ec_sc_check( array( 12 => 'The Band & Co.' ) === ec_artist_covered_terms( 2 ), 'Covered artists use the main-site count threshold and decode display names.' );
$identity = ec_get_artist_identity( array( 'profile_id' => 40 ) );
ec_sc_check( ! empty( $identity['binding_valid'] ) && 'https://artist.extrachill.com?artist_profile=the-band' === $identity['permalink'], 'Identity resolves a reciprocal hub binding and the artist URL off-site.' );
ec_sc_check( array( 'id' => 40, 'term_id' => 12, 'slug' => 'the-band', 'title' => 'The Band', 'status' => 'publish' ) === ec_artist_binding_read_profile( 40, 4 ), 'Artist binding reads the profile and hub pointer on the artist blog.' );
ec_sc_check( array( 22 ) === array_column( ec_get_linked_members( 40 ), 'ID' ), 'Roster returns existing active members only.' );
foreach ( array( 41, 42, 99 ) as $invalid ) {
	ec_sc_check( array() === ec_get_linked_members( $invalid ), 'Roster rejects a draft, a different post type, or a missing profile: ' . $invalid );
}
ec_sc_check( array( 40 ) === ec_artist_profile_ids_for_member( 22 ), 'Membership lists published profiles by default.' );
ec_sc_check( array( 40, 41 ) === ec_artist_profile_ids_for_member( 22, false ), 'Moderation membership includes drafts but not other post types.' );
ec_sc_check( array( 4, 7 ) === $GLOBALS['ec_sc_blog_stack'], 'Artist contract restores the Events caller context.' );
restore_current_blog();
require_once dirname( __DIR__ ) . '/inc/core/site-content.php';
ec_sc_check( 'Community content' === ( extrachill_community_published_forum_source( 40 )['content'] ?? null ), 'Community reads a published topic on its owner site, not the colliding artist post.' );
ec_sc_check( null === extrachill_community_published_forum_source( 41 ) && null === extrachill_community_published_forum_source( 0 ), 'Community excludes closed and invalid sources.' );
ec_sc_check( 'Scene Reporter' === extrachill_community_member_title( 22 ) && '' === extrachill_community_member_title( 0 ), 'Community member title is plain network usermeta.' );
ec_sc_check( array( 4 ) === $GLOBALS['ec_sc_blog_stack'], 'Community readers leave the caller context intact.' );

// New-site setup deletes core defaults only on the initialized site.
function get_comment( $id ) {
	return 9 === get_current_blog_id() && 1 === $id ? (object) array( 'comment_ID' => 1 ) : null;
}
function wp_delete_comment( $id, $force ) {
	$GLOBALS['ec_sc_deleted_comments'][] = array( get_current_blog_id(), $id, $force );
}
require __DIR__ . '/../inc/core/new-site-setup.php';
$new_site = (object) array( 'blog_id' => '9' );
ec_remove_default_content_on_new_site( $new_site );
ec_sc_check( array( array( 9, 1, true ) ) === $GLOBALS['ec_sc_deleted_comments'] && 4 === get_current_blog_id(), 'New-site setup deletes the sample comment on the destination and restores the caller.' );
switch_to_blog( 9 );
$switches_before = $GLOBALS['ec_sc_switches'];
ec_remove_default_content_on_new_site( $new_site );
ec_sc_check( $switches_before === $GLOBALS['ec_sc_switches'] && 9 === get_current_blog_id(), 'New-site setup does not switch when the destination is already current.' );
restore_current_blog();
// An identical slug may exist on all three sites with unrelated IDs.
$GLOBALS['ec_sc_terms'][4][92] = array( 'Local Collision', 'the-band', 0, 'artist' );
ec_sc_check( 12 === ec_network_artist_term_id_for_slug( 'the-band', 1 ), 'Artist slug lookup uses the canonical main-site taxonomy.' );
ec_sc_check( array( 'id' => 12, 'created' => false ) === ec_network_artist_ensure_term( 'Canonical Band', 'the-band', 1 ), 'An existing canonical term is reused rather than created again.' );
ec_sc_check( 'https://events.extrachill.com/artist/the-band' === extrachill_events_artist_term_url( 50 ), 'Event archive URL resolves in Events context.' );
$claim_key = 'extrachill_events_artist_claim_state_50';
$GLOBALS['ec_sc_transients'][7][ $claim_key ] = 'stale';
$GLOBALS['ec_sc_transients'][4][ $claim_key ] = 'unrelated';
extrachill_events_invalidate_artist_claim_cache( 50, '' );
ec_sc_check( ! isset( $GLOBALS['ec_sc_transients'][7][ $claim_key ] ) && 'unrelated' === $GLOBALS['ec_sc_transients'][4][ $claim_key ], 'Claim cache invalidation only deletes the Events transient.' );
ec_sc_check( 4 === get_current_blog_id(), 'Owner calls restore the Artist caller context.' );
$stack = $GLOBALS['ec_sc_blog_stack'];
$GLOBALS['ec_sc_cron_writes'] = 0;
ec_sc_check( ec_schedule_site_cron_event( 'artist', 'artist_test_hook', array( 12 ) ), 'Cron handoff writes to the owner site.' );
ec_sc_check( ec_schedule_site_cron_event( 'artist', 'artist_test_hook', array( 12 ) ), 'An identical pending handoff succeeds.' );
ec_sc_check( isset( $GLOBALS['ec_sc_cron'][4]['artist_test_hook'] ) && 1 === $GLOBALS['ec_sc_cron_writes'] && $stack === $GLOBALS['ec_sc_blog_stack'], 'Cron handoff coalesces duplicates and restores context.' );

if ( $ec_sc_failures > 0 ) {
	echo "{$ec_sc_failures} site contract check(s) failed.\n";
	exit( 1 );
}
echo "Site contract checks passed.\n";

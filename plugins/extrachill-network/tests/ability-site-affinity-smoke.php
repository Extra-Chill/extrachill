<?php
/**
 * Ability publication and production ownership parity, without WordPress.
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable -- Standalone smoke with file-level WordPress doubles.

define( 'ABSPATH', __DIR__ . '/' );

function add_action( $hook, $callback, $priority = 10 ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function add_filter( ...$args ) {}
function is_multisite() { return true; }
function ms_is_switched() { return $GLOBALS['switched'] ?? false; }
function get_current_blog_id() { return $GLOBALS['blog_id'] ?? 1; }
function get_sites( $args ) { return $GLOBALS['active_ids']; }
function get_site_option( $key, $default = false ) {
	++$GLOBALS['reads'];
	return $GLOBALS['store'][ $key ] ?? $default;
}
function update_site_option( $key, $value ) {
	++$GLOBALS['writes'];
	$GLOBALS['store'][ $key ] = $value;
}
function wp_has_ability( $name ) { return isset( $GLOBALS['local'][ $name ] ); }
function wp_get_abilities() {
	++$GLOBALS['scans'];
	return array_map( static fn( $visible ) => new class( $visible ) {
		public function __construct( private bool $visible ) {}
		public function get_meta_item( $key ) { return 'show_in_rest' === $key ? $this->visible : null; }
	}, $GLOBALS['local'] );
}
function wp_doing_cron() { return $GLOBALS['doing_cron'] ?? false; }
function wp_doing_ajax() { return $GLOBALS['doing_ajax'] ?? false; }
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['scheduled'][ $hook ] ); }
function wp_schedule_event( $time, $schedule, $hook ) { $GLOBALS['scheduled'][ $hook ] = $schedule; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['scheduled'][ $hook ] = 'once'; }
function wp_remote_request( ...$args ) { throw new LogicException( 'Unexpected HTTP request.' ); }
function wp_remote_get( ...$args ) { throw new LogicException( 'Unexpected HTTP GET.' ); }
function wp_remote_post( ...$args ) { throw new LogicException( 'Unexpected HTTP POST.' ); }
function ec_cross_site_rest_request( ...$args ) { throw new LogicException( 'Unexpected cross-site dispatch.' ); }
function switch_to_blog( ...$args ) { throw new LogicException( 'Unexpected blog switch.' ); }
function check( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$reads = $writes = $scans = 0;
require __DIR__ . '/../inc/core/blog-ids.php';
$reads      = 0;
$active_ids = array_values( ec_get_blog_ids() );
$local      = array( 'external/local' => true, 'external/private' => false );
require __DIR__ . '/../inc/core/ability-site-affinity.php';
$hooks['wp_loaded']();
check( 0 === $scans && 0 === $reads && empty( $scheduled ), 'Normal boot must not scan, read the store or schedule publication.' );
check( array() === ec_get_network_ability_owner_index(), 'An empty store must not trigger discovery.' );
$doing_ajax = true;
$hooks['admin_init']();
check( 0 === $scans, 'Front-end AJAX must not enumerate abilities.' );
$doing_ajax = false;
$hooks['admin_init']();
check( 'daily' === $scheduled['ec_publish_site_abilities'], 'Admin seeds the daily event.' );
check( array( 'external/local' ) === $store['ec_site_abilities_main']['names'], 'Admin seeds only REST-visible local names.' );
$hooks['admin_init']();
check( 1 === $scans && 1 === $writes, 'A routine admin visit does not rescan an already published site.' );

foreach ( array( 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete' ) as $hook ) {
	unset( $scheduled['ec_refresh_site_abilities'] );
	$hooks[ $hook ]();
	check( 'once' === $scheduled['ec_refresh_site_abilities'] && 1 === $scans, "$hook queues a fresh bootstrap instead of publishing stale names." );
}
$hooks['ec_refresh_site_abilities']();
check( 1 === $writes, 'An unchanged list does not write again.' );
$blog_id = 7;
$local   = array( 'external/events' => true, 'external/local' => true );
unset( $scheduled['ec_publish_site_abilities'] );
$doing_cron = true;
$hooks['wp_loaded']();
check( 'daily' === $scheduled['ec_publish_site_abilities'], 'Cron seeds the daily event on an admin-less site.' );
$hooks['ec_publish_site_abilities']();
check( 2 === $writes && isset( $store['ec_site_abilities_main'], $store['ec_site_abilities_events'] ), 'Publishing one site preserves other publications.' );
$switched = true;
$hooks['ec_publish_site_abilities']();
check( 3 === $scans, 'A switched context must not scan or publish.' );
$switched = false;
$blog_id  = 1;
$local    = array( 'external/events' => false );
$reads    = 0;
check( null === ec_get_ability_site_affinity( 'external/events' ) && 0 === $reads, 'Even a private local registration short-circuits store reads.' );
check( array( 'external/events' => 'events' ) === ec_get_network_abilities(), 'Network listing omits ambiguous names and retains sole owners.' );
check( array( 'main' => true, 'events' => true ) === ec_get_network_ability_owner_index()['external/local'], 'Raw index retains both owners.' );
check( null === ec_get_ability_site_affinity( 'external/local' ), 'Ambiguous remote ownership is not guessed.' );
$active_ids = array( 1 );
check( array( 'external/local' => 'main' ) === ec_get_network_abilities(), 'Publications from inactive sites are ignored.' );
$local = array();
$hooks['ec_publish_site_abilities']();
check( array() === ec_get_network_ability_owner_index(), 'An empty publication removes old claims after a plugin is disabled.' );

$snapshot   = json_decode( file_get_contents( __DIR__ . '/fixtures/ability-affinity-snapshot.json' ), true, 512, JSON_THROW_ON_ERROR )['owner'];
$store      = array();
$active_ids = array_values( ec_get_blog_ids() );
check( 990 === count( $snapshot ), 'Production snapshot must contain all 990 names.' );
foreach ( $snapshot as $name => $expected ) {
	if ( null !== $expected ) {
		$store[ 'ec_site_abilities_' . $expected ]['names'][] = $name;
	}
}
// A null in this snapshot doesn't distinguish local from ambiguous ownership.
// Neither claims a remote owner in the seed; both behaviors are exercised above.
foreach ( $snapshot as $name => $expected ) {
	check( $expected === ec_get_ability_site_affinity( $name ), "Snapshot owner mismatch for $name." );
}
check( 4 === $scans, 'Ability resolution never enumerated the local registry.' );
echo "Ability publication and all 990 production affinity cases passed (no HTTP or blog switching).\n";

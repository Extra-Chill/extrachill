<?php
// phpcs:ignoreFile -- Standalone test harness that stubs WordPress functions.
/**
 * Standalone contract test for the calendar router regions, the discovery
 * scope tabs and the Near Me geolocation markup (extrachill#2029):
 * php tests/interactivity-calendar-router.php
 */
define( 'ABSPATH', __DIR__ );
define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
define( 'EXTRACHILL_EVENTS_VERSION', 'test' );

class WP_Term {
	public $term_id = 0;
	public $name    = '';
	public $slug    = '';
}

/**
 * Minimal double of core's WP_HTML_Tag_Processor: walks start tags and
 * sets attributes on them, which is all the region filter uses.
 */
if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
	class WP_HTML_Tag_Processor {
		private $html;
		private $offset = 0;
		private $tag    = null;

		public function __construct( $html ) {
			$this->html = $html;
		}

		public function next_tag() {
			if ( ! preg_match( '/<([a-z][a-z0-9-]*)(\s[^>]*)?>/i', $this->html, $match, PREG_OFFSET_CAPTURE, $this->offset ) ) {
				return false;
			}
			$this->tag    = array( 'start' => $match[0][1], 'length' => strlen( $match[0][0] ) );
			$this->offset = $match[0][1] + strlen( $match[0][0] );
			return true;
		}

		private function markup() {
			return substr( $this->html, $this->tag['start'], $this->tag['length'] );
		}

		public function has_class( $class ) {
			return (bool) preg_match( '/\sclass="([^"]*)"/', $this->markup(), $match ) && in_array( $class, preg_split( '/\s+/', $match[1] ), true );
		}

		public function set_attribute( $name, $value ) {
			$markup  = $this->markup();
			$updated = preg_replace( '/>$/', ' ' . $name . '="' . htmlspecialchars( $value, ENT_QUOTES ) . '">', $markup );
			$this->html           = substr_replace( $this->html, $updated, $this->tag['start'], $this->tag['length'] );
			$this->offset        += strlen( $updated ) - strlen( $markup );
			$this->tag['length']  = strlen( $updated );
		}

		public function get_updated_html() {
			return $this->html;
		}
	}
}

$GLOBALS['filters'] = array();
function add_action( ...$args ) {}
function add_filter( $hook, $callback, ...$args ) { $GLOBALS['filters'][ $hook ][] = $callback; }
function apply_filters( $hook, $value ) { return $value; }
function __( $value, $domain = '' ) { return $value; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
function is_wp_error( $value ) { return false; }
function get_term_link( $term ) { return 'https://events.example/location/' . $term->slug . '/'; }
function add_query_arg( $args, $url = null ) {
	if ( null === $url ) {
		return $GLOBALS['request_uri'];
	}
	return empty( $args ) ? $url : $url . '?' . http_build_query( $args );
}
function wp_register_script_module( $id, $src, $deps = array(), $version = false ) {
	$GLOBALS['modules'][ $id ] = array( $src, $deps, $version );
}
function wp_enqueue_script_module( $id ) { $GLOBALS['enqueued'][] = $id; }
function wp_interactivity_state( $namespace, $state ) {
	$GLOBALS['state'][ $namespace ] = array_replace_recursive( $GLOBALS['state'][ $namespace ] ?? array(), $state );
}
function wp_interactivity_process_directives( $html ) {
	$GLOBALS['processed'][] = $html;
	return $html;
}

$failures = array();
function check( $condition, $message ) {
	global $failures;
	if ( ! $condition ) {
		$failures[] = $message;
	}
}
function reset_globals() {
	$GLOBALS['modules']   = array();
	$GLOBALS['enqueued']  = array();
	$GLOBALS['processed'] = array();
	$GLOBALS['state']     = array();
}

$GLOBALS['request_uri'] = '/location/austin/tonight/';
$GLOBALS['routed']      = true;
function extrachill_events_is_discovery_page() { return $GLOBALS['routed']; }
function extrachill_events_scope_nav_query_args() { return array( 'event_search' => 'jazz' ); }

require dirname( __DIR__ ) . '/inc/core/interactivity-calendar-router.php';

$plugin = dirname( __DIR__ );

// Region ids and keys.
check( 'extrachill-events/calendar' === EXTRACHILL_EVENTS_CALENDAR_REGION, 'Calendar region id is namespaced' );
check( 'extrachill-events/discovery-header' === EXTRACHILL_EVENTS_DISCOVERY_HEADER_REGION, 'Header region id is namespaced' );
check( extrachill_events_calendar_router_key( '/a/' ) === extrachill_events_calendar_router_key( '/a/' ), 'Results key is stable per URL' );
check( extrachill_events_calendar_router_key( '/a/' ) !== extrachill_events_calendar_router_key( '/b/' ), 'Results key differs per URL' );

// Calendar block → router region.
reset_globals();
$calendar = '<div class="wp-block-data-machine-events-calendar data-machine-events-calendar" data-scope="tonight">'
	. '<div class="data-machine-events-content"><p>Show</p></div>'
	. '<div class="data-machine-events-results-counter">1 event</div>'
	. '<nav class="data-machine-events-pagination"></nav>'
	. '<nav class="data-machine-events-past-navigation"></nav>'
	. '</div>';
$key    = extrachill_events_calendar_router_key( '/location/austin/tonight/' );
$region = extrachill_events_calendar_router_render_block( $calendar, array( 'blockName' => 'data-machine-events/calendar' ) );

check( str_starts_with( $region, '<div class="extrachill-events-calendar-region" data-wp-interactive="extrachill/events" data-wp-router-region="extrachill-events/calendar" data-wp-watch="callbacks.syncCalendarRegion">' ), 'Calendar is wrapped in the calendar router region' );
check( str_contains( $region, 'data-machine-events-calendar" data-scope="tonight" data-wp-bind--aria-busy="state.calendarBusy">' ), 'Calendar root is aria-busy while a document loads' );
check( str_contains( $region, 'data-machine-events-content" data-wp-key="' . $key . ':data-machine-events-content" data-wp-class--loading="state.calendarLoading">' ), 'Results are keyed per URL and show the loading state' );
foreach ( array( 'results-counter', 'pagination', 'past-navigation' ) as $part ) {
	check( str_contains( $region, 'data-wp-key="' . $key . ':data-machine-events-' . $part . '"' ), "Calendar {$part} is keyed per URL" );
}
check( 1 === count( $GLOBALS['processed'] ), 'Region markup runs through the directive processor' );
check( array( 'extrachill-events/calendar-router' ) === $GLOBALS['enqueued'], 'Region enqueues the calendar-router piece' );
check(
	array(
		array( 'id' => '@wordpress/interactivity' ),
		array( 'id' => '@wordpress/interactivity-router', 'import' => 'dynamic' ),
	) === ( $GLOBALS['modules']['extrachill-events/calendar-router'][1] ?? null ),
	'Piece imports the interactivity router dynamically'
);
check( array( 'calendarLoading' => false, 'calendarKey' => $key ) === ( $GLOBALS['state']['extrachill/events'] ?? null ), 'Server state seeds loading and results key' );

$second = extrachill_events_calendar_router_render_block( $calendar, array( 'blockName' => 'data-machine-events/calendar' ) );
check( $second === $calendar, 'Only the first calendar on a page becomes the region' );
check( 'x' === extrachill_events_calendar_router_render_block( 'x', array( 'blockName' => 'core/paragraph' ) ), 'Other blocks are untouched' );
check( '<p>No calendar</p>' === extrachill_events_calendar_router_region( '<p>No calendar</p>' ), 'Markup without a calendar is untouched' );
check( in_array( 'extrachill_events_calendar_router_render_block', $GLOBALS['filters']['render_block'] ?? array(), true ), 'Region filter is hooked to render_block' );

// Discovery header region.
reset_globals();
$header = extrachill_events_discovery_header_region( '<h1 class="page-title">Live Music in Austin Tonight</h1>' );
check( str_starts_with( $header, '<div class="extrachill-events-discovery-header" data-wp-interactive="extrachill/events" data-wp-router-region="extrachill-events/discovery-header">' ), 'Header is wrapped in its router region' );
check( array( 'extrachill-events/calendar-router' ) === $GLOBALS['enqueued'], 'Header region enqueues the calendar-router piece' );

// Scope tabs: real links, routed except the cross-template All Shows tab.
$source = (string) file_get_contents( $plugin . '/inc/core/discovery-pages.php' );
$start  = strpos( $source, 'function extrachill_events_render_scope_nav(' );
$end    = strpos( $source, "\n}\n", $start );
eval( substr( $source, $start, $end - $start + 2 ) );
$term          = new WP_Term();
$term->term_id = 7;
$term->slug    = 'austin';
$term->name    = 'Austin';
ob_start();
extrachill_events_render_scope_nav( $term, 'tonight' );
$nav = (string) ob_get_clean();
check( str_contains( $nav, '<li class="active"><a href="https://events.example/location/austin/tonight/?event_search=jazz" data-scope="tonight" aria-current="page" data-wp-on--click="actions.navigateScope">Tonight</a></li>' ), 'Active scope tab is a routed link with aria-current and filters' );
check( str_contains( $nav, '<a href="https://events.example/location/austin/this-weekend/?event_search=jazz" data-scope="this-weekend" data-wp-on--click="actions.navigateScope">' ), 'Scope tabs link to their server-rendered URLs' );
check( str_contains( $nav, '<a href="https://events.example/location/austin/?event_search=jazz" data-scope="">All Shows</a>' ), 'All Shows stays a full page load' );

// Templates and enqueues.
$template = (string) file_get_contents( $plugin . '/inc/templates/discovery.php' );
check( str_contains( $template, 'extrachill_events_discovery_header_region(' ), 'Discovery template renders the header region' );
check( ! str_contains( $source, 'wp_enqueue_script(' ), 'Discovery page enqueues no classic scope script' );

$near_me = (string) file_get_contents( $plugin . '/inc/core/near-me.php' );
check( ! str_contains( $near_me, 'wp_enqueue_script(' ) && ! str_contains( $near_me, 'wp_localize_script(' ), 'Near Me loads no classic script' );
check( str_contains( $near_me, "extrachill_events_interactivity_enqueue(\n\t\t'near-me-location'" ), 'Near Me enqueues its store piece' );
check( str_contains( $near_me, 'data-wp-router-region="extrachill-events/near-me"' ), 'Near Me detect UI is a router region' );
check( str_contains( $near_me, 'data-wp-init="callbacks.initNearMe"' ), 'Near Me geolocates on hydration' );

// Retired classic scripts and handles are covered by
// assets/js/interactivity/allowlist.test.js.
foreach ( array( 'calendar-router.js', 'near-me-location.js' ) as $piece ) {
	check( is_file( $plugin . '/assets/js/interactivity/' . $piece ), "Piece {$piece} exists" );
}

if ( $failures ) {
	fwrite( STDERR, "FAIL\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}

echo "PASS interactivity-calendar-router\n";

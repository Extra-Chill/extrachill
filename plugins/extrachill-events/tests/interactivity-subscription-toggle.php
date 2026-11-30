<?php
// phpcs:ignoreFile -- Standalone test harness that stubs WordPress functions.
/**
 * Standalone contract test for the `extrachill/events` store wiring and the
 * subscription-toggle piece: php tests/interactivity-subscription-toggle.php
 */
define( 'ABSPATH', __DIR__ );
define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
define( 'EXTRACHILL_EVENTS_VERSION', 'test' );

class WP_Term {
	public $term_id = 0;
	public $name    = '';
	public $slug    = '';
}

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $value, $domain = '' ) { return $value; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url_raw( $value ) { return (string) $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function rest_url( $path = '' ) { return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
function wp_create_nonce( $action ) { return 'nonce-' . $action; }
function wp_register_script_module( $id, $src, $deps = array(), $version = false ) {
	$GLOBALS['modules'][ $id ] = array( $src, $deps, $version );
}
function wp_enqueue_script_module( $id ) { $GLOBALS['enqueued'][] = $id; }
function wp_interactivity_data_wp_context( array $context ) {
	return "data-wp-context='" . json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "'";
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
function context_of( string $html ): array {
	return preg_match( "/data-wp-context='([^']+)'/", $html, $match ) ? (array) json_decode( html_entity_decode( $match[1] ), true ) : array();
}

const EXTRACHILL_EVENTS_VENUE_UPDATES_ENTITY   = 'venue_show_updates';
const EXTRACHILL_EVENTS_VENUE_UPDATES_TAXONOMY = 'venue';
require dirname( __DIR__ ) . '/inc/core/venue-show-updates.php';

// Store wiring.
check( 'extrachill/events' === EXTRACHILL_EVENTS_STORE, 'Events store namespace is extrachill/events' );
check( 'extrachill-events/subscription-toggle' === extrachill_events_interactivity_module_id( 'subscription-toggle' ), 'Piece module id is namespaced' );
check( 'extrachill-events/badpiece' === extrachill_events_interactivity_module_id( '../Bad_Piece' ), 'Piece names cannot escape the module directory' );

// Venue show-updates toggle.
$GLOBALS['modules']   = array();
$GLOBALS['enqueued']  = array();
$GLOBALS['processed'] = array();
$venue                = new WP_Term();
$venue->slug          = 'the-royal-american';
$venue->name          = 'The Royal American';

$html    = extrachill_events_render_venue_show_updates_toggle( $venue, 'venue_updates_event' );
$context = context_of( $html );

check( array( 'extrachill-events/subscription-toggle' ) === $GLOBALS['enqueued'], 'Toggle enqueues only its own piece' );
check(
	array( 'https://events.example/wp-content/plugins/extrachill-events/assets/js/interactivity/subscription-toggle.js', array( array( 'id' => '@wordpress/interactivity' ) ) ) === array_slice( $GLOBALS['modules']['extrachill-events/subscription-toggle'] ?? array(), 0, 2 ),
	'Piece registers as a script module importing core @wordpress/interactivity'
);
check( is_file( dirname( __DIR__ ) . '/assets/js/interactivity/subscription-toggle.js' ), 'Piece module file exists' );
check( 1 === count( $GLOBALS['processed'] ), 'Venue toggle markup runs through the directive processor' );
check( str_starts_with( $html, '<div data-local-scene-digest-control data-wp-interactive="extrachill/events" ' ), 'Container is the interactive root' );
check( str_contains( $html, 'data-wp-init="callbacks.initSubscriptionToggle"' ), 'Status check runs on hydration' );
check(
	array(
		'entity_type' => 'venue_show_updates',
		'taxonomy'    => 'venue',
		'slug'        => 'the-royal-american',
	) === ( $context['input'] ?? null ),
	'Venue toggle targets the venue consent identity'
);
check( 'https://events.example/wp-json/wp-abilities/v1/abilities/' === ( $context['endpoint'] ?? '' ), 'Abilities endpoint in context' );
check( 'nonce-wp_rest' === ( $context['nonce'] ?? '' ), 'REST nonce in context' );
check( false === ( $context['subscribed'] ?? null ) && true === ( $context['busy'] ?? null ), 'First paint: not subscribed, busy' );
check( 'Get show updates' === ( $context['label'] ?? '' ), 'First paint label is the off label' );
check( array( 'on' => 'Getting show updates', 'off' => 'Get show updates' ) === ( $context['labels'] ?? null ), 'Venue labels' );
check( 'Weekly show updates from this venue are on.' === ( $context['messages']['on'] ?? '' ), 'Venue on status' );
check( 'One email a week when this venue has shows coming up.' === ( $context['messages']['off'] ?? '' ), 'Venue off status' );
check( 'Subscription status is unavailable. Please try again.' === ( $context['messages']['unavailable'] ?? '' ), 'Status failure copy is translatable server copy' );
check( 'Unable to update your subscription. Please try again.' === ( $context['messages']['failed'] ?? '' ), 'Update failure copy is translatable server copy' );
check( '' === ( $context['status'] ?? null ), 'Venue status starts empty' );

check( 1 === preg_match( '/<button[^>]*>([^<]*)<\/button>/', $html, $button ), 'Toggle renders one button' );
check( str_contains( $button[0], 'class="button-secondary button-small" type="button" disabled aria-pressed="false"' ), 'Button is disabled and unpressed before hydration' );
check( str_contains( $button[0], 'data-ec-track="venue-updates-toggle-venue_updates_event"' ), 'Analytics placement kept' );
check( str_contains( $button[0], 'data-wp-bind--disabled="context.busy"' ), 'Disabled binds busy' );
check( str_contains( $button[0], 'data-wp-bind--aria-pressed="context.subscribed"' ), 'aria-pressed binds subscribed' );
check( str_contains( $button[0], 'data-wp-text="context.label"' ), 'Label binds context' );
check( str_contains( $button[0], 'data-wp-on--click="actions.toggleSubscription"' ), 'Click toggles' );
check( 'Get show updates' === ( $button[1] ?? '' ), 'Button label server-rendered' );
check( str_contains( $html, '<p class="venue-show-updates__status" data-local-scene-digest-status data-wp-text="context.status"></p>' ), 'Status element binds context.status' );
check( ! str_contains( $html, 'data-endpoint=' ) && ! str_contains( $html, 'data-label-on=' ), 'No legacy data-attribute contract' );

// City defaults.
$GLOBALS['enqueued'] = array();
$attributes          = extrachill_events_subscription_toggle_attributes( array( 'slug' => 'charleston' ) );
$city                = context_of( $attributes );
check( array( 'entity_type' => 'local_scene_digest', 'taxonomy' => 'location', 'slug' => 'charleston' ) === ( $city['input'] ?? null ), 'City toggle defaults to the Local Scene digest' );
check( array( 'on' => 'Subscribed to email + updates', 'off' => 'Subscribe to email + updates' ) === ( $city['labels'] ?? null ), 'City default labels' );
check( 'Weekly email and in-app updates are off.' === ( $city['messages']['off'] ?? '' ), 'City default off status' );

if ( $failures ) {
	fwrite( STDERR, "FAIL\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "extrachill/events subscription-toggle contract OK\n";

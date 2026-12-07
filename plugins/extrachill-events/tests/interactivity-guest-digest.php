<?php
// phpcs:ignoreFile -- Standalone test harness that stubs WordPress functions.
/**
 * Standalone contract test for the `extrachill/events` guest-digest piece
 * (logged-out weekly digest signup, extrachill#2031):
 * php tests/interactivity-guest-digest.php
 */
define( 'ABSPATH', __DIR__ );
define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
define( 'EXTRACHILL_EVENTS_VERSION', 'test' );

class WP_Term {
	public $term_id = 0;
	public $name    = '';
	public $slug    = '';
}

$GLOBALS['logged_in'] = false;

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $value, $domain = '' ) { return $value; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_html__( $value, $domain = '' ) { return esc_html( $value ); }
function esc_attr_e( $value, $domain = '' ) { echo esc_attr( $value ); }
function esc_url_raw( $value ) { return (string) $value; }
function wp_kses_post( $value ) { return (string) $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function rest_url( $path = '' ) { return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function wp_enqueue_script( ...$args ) { $GLOBALS['classic'][] = $args[0]; }
function wp_localize_script( ...$args ) { $GLOBALS['classic'][] = $args[0]; }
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
function ec_enqueue_turnstile_script() { $GLOBALS['turnstile'] = ( $GLOBALS['turnstile'] ?? 0 ) + 1; }
function ec_render_turnstile_widget( $args = array() ) {
	return '<div class="cf-turnstile" data-appearance="' . esc_attr( $args['data-appearance'] ?? '' ) . '"></div>';
}
// Lives in inc/core/local-scene-digest.php, which this harness does not load.
function extrachill_events_normalize_digest_scope( $scope ): string { return 'venue' === $scope ? 'venue' : 'location'; }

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
function render( $term, string $placement, string $scope = 'location' ): string {
	ob_start();
	extrachill_events_render_guest_digest_form( $term, $placement, $scope );
	return (string) ob_get_clean();
}

require dirname( __DIR__ ) . '/inc/core/local-scene-digest-guest.php';

$city          = new WP_Term();
$city->term_id = 1618;
$city->slug    = 'charleston';
$city->name    = 'Charleston';

// City form, logged out.
$GLOBALS['modules']   = array();
$GLOBALS['enqueued']  = array();
$GLOBALS['processed'] = array();
$GLOBALS['classic']   = array();
$html                 = render( $city, 'archive_scene' );
$context              = context_of( $html );

check( array( 'extrachill-events/guest-digest' ) === $GLOBALS['enqueued'], 'Form enqueues only the guest-digest piece' );
check(
	array( 'https://events.example/wp-content/plugins/extrachill-events/assets/js/interactivity/guest-digest.js', array( array( 'id' => '@wordpress/interactivity' ) ) ) === array_slice( $GLOBALS['modules']['extrachill-events/guest-digest'] ?? array(), 0, 2 ),
	'Piece registers as a script module importing core @wordpress/interactivity'
);
check( is_file( dirname( __DIR__ ) . '/assets/js/interactivity/guest-digest.js' ), 'Piece module file exists' );
check( array() === $GLOBALS['classic'], 'No classic script or localized config is enqueued' );
check( 1 === ( $GLOBALS['turnstile'] ?? 0 ), 'Turnstile script is still enqueued' );
check( 1 === count( $GLOBALS['processed'] ), 'Form markup runs through the directive processor' );
check( 1 === preg_match( '/<form [^>]*>/', $html, $form ), 'Renders one form' );
check( str_contains( $form[0], 'class="ec-digest-guest" data-ec-digest-guest data-location-slug="charleston" data-digest-scope="location" novalidate' ), 'Form keeps its class, hooks and novalidate' );
check( str_contains( $form[0], 'data-wp-interactive="extrachill/events"' ), 'Form is the interactive root' );
check( str_contains( $form[0], 'data-wp-on--submit="actions.submitGuestDigest"' ), 'Submit runs the store action' );
check( 'https://events.example/wp-json/extrachill/v1/events/local-scene-digest/guest-subscribe' === ( $context['endpoint'] ?? '' ), 'Guest-subscribe route in context' );
check( 'charleston' === ( $context['slug'] ?? '' ) && 'location' === ( $context['scope'] ?? '' ), 'Term slug and scope in context' );
check( false === ( $context['sending'] ?? null ) && false === ( $context['done'] ?? null ), 'First paint: idle' );
check( '' === ( $context['status'] ?? null ) && false === ( $context['success'] ?? null ) && false === ( $context['error'] ?? null ), 'First paint: no status' );
check(
	array(
		'sending' => 'Sending...',
		'success' => "Check your inbox for an email from Extra Chill and tap Confirm. Not there? Check spam or Promotions.",
		'error'   => 'Something went wrong. Check your email address and try again.',
	) === ( $context['messages'] ?? null ),
	'Status copy is translatable server copy'
);
check( str_contains( $html, 'id="ec-digest-guest-email-archive_scene-1618" aria-label="Email" name="email" autocomplete="email"' ), 'Email input keeps id, label and autocomplete' );
check( str_contains( $html, 'required data-wp-bind--disabled="context.done"' ), 'Email input is required and locks after success' );
check( 1 === preg_match( '/<button[^>]*>([^<]*)<\/button>/', $html, $button ), 'Renders one button' );
check( str_contains( $button[0], 'type="submit" class="button-secondary button-small" data-ec-track="digest-guest-archive_scene"' ), 'Submit button keeps analytics hook' );
check( str_contains( $button[0], 'data-wp-bind--disabled="context.sending"' ) && str_contains( $button[0], 'data-wp-bind--hidden="context.done"' ), 'Button disables while sending and hides after success' );
check( "Get this week's shows" === html_entity_decode( $button[1] ?? '', ENT_QUOTES ), 'City button label' );
check( str_contains( $html, '<div class="cf-turnstile" data-appearance="interaction-only"></div>' ), 'Turnstile widget renders inside the form' );
check( 1 === preg_match( '/<div class="notice ec-digest-guest__status"[^>]*>/', $html, $status ), 'Renders the status element' );
check( str_contains( $status[0], 'role="status" hidden data-wp-bind--hidden="!context.status"' ), 'Status is a hidden live region until there is a message' );
check( str_contains( $status[0], 'data-wp-class--notice-success="context.success"' ) && str_contains( $status[0], 'data-wp-class--notice-error="context.error"' ), 'Status notice kind binds context' );
check( str_contains( $status[0], 'data-wp-text="context.status"' ), 'Status text binds context' );

// Venue scope.
$venue          = new WP_Term();
$venue->term_id = 77;
$venue->slug    = 'lofi-brewing';
$GLOBALS['enqueued'] = array();
$venue_html          = render( $venue, 'venue_updates_event', 'venue' );
check( 'venue' === ( context_of( $venue_html )['scope'] ?? '' ), 'Venue scope in context' );
check( str_contains( $venue_html, 'data-digest-scope="venue"' ) && str_contains( $venue_html, '>Get show updates</button>' ), 'Venue form copy' );

// Signed in or not a term: nothing.
$GLOBALS['logged_in'] = true;
check( '' === render( $city, 'archive_scene' ), 'Signed-in visitors get no guest form' );
$GLOBALS['logged_in'] = false;
check( '' === render( null, 'archive_scene' ), 'Non-term renders nothing' );

if ( $failures ) {
	fwrite( STDERR, "FAIL\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "extrachill/events guest-digest contract OK\n";

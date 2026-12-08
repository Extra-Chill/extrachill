<?php
// phpcs:ignoreFile -- Standalone test harness that stubs WordPress functions.
/**
 * Standalone contract test for the `extrachill/events` rsvp-pass and
 * guest-list-management pieces (extrachill#2030):
 * php tests/interactivity-rsvp-pass.php
 */
define( 'ABSPATH', __DIR__ );
define( 'EXTRACHILL_EVENTS_PLUGIN_URL', 'https://events.example/wp-content/plugins/extrachill-events/' );
define( 'EXTRACHILL_EVENTS_VERSION', 'test' );

function __( $value, $domain = '' ) { return $value; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url_raw( $value ) { return (string) $value; }
function rest_url( $path = '' ) { return 'https://events.example/wp-json/' . ltrim( (string) $path, '/' ); }
function wp_create_nonce( $action ) { return 'nonce-' . $action; }
function extrachill_events_rsvp_pass_qr_base_url() { return 'https://events.example/wp-admin/admin-post.php?action=ec_rsvp_pass_qr&code='; }
function wp_register_script_module( $id, $src, $deps = array(), $version = false ) {
	$GLOBALS['modules'][ $id ] = array( $src, $deps, $version );
}
function wp_enqueue_script_module( $id ) { $GLOBALS['enqueued'][] = $id; }
function wp_interactivity_state( $store, $state = array() ) {
	$GLOBALS['istate'][ $store ] = array_replace_recursive( $GLOBALS['istate'][ $store ] ?? array(), $state );
	return $GLOBALS['istate'][ $store ];
}
function wp_interactivity_data_wp_context( array $context ) {
	return "data-wp-context='" . json_encode( $context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "'";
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

$root = dirname( __DIR__ );
require $root . '/inc/core/interactivity-rsvp-pass.php';

// rsvp-pass piece and shared state.
extrachill_events_rsvp_pass_interactivity( array( 'eventId' => 42, 'issued' => true, 'code' => 'ABCD' ) );
extrachill_events_rsvp_pass_interactivity( array( 'eventId' => 42 ) );
$pass = $GLOBALS['istate']['extrachill/events']['rsvpPass'] ?? array();
check( in_array( 'extrachill-events/rsvp-pass', $GLOBALS['enqueued'], true ), 'rsvp-pass piece enqueues' );
check( 'https://events.example/wp-content/plugins/extrachill-events/assets/js/interactivity/rsvp-pass.js' === ( $GLOBALS['modules']['extrachill-events/rsvp-pass'][0] ?? '' ), 'rsvp-pass module path' );
check( 'https://events.example/wp-json/' === ( $pass['restRoot'] ?? '' ) && 'nonce-wp_rest' === ( $pass['nonce'] ?? '' ), 'REST root and nonce in state' );
check( str_contains( (string) ( $pass['qrBaseUrl'] ?? '' ), 'ec_rsvp_pass_qr' ), 'QR base URL in state' );
check( true === ( $pass['issued'] ?? null ) && 'ABCD' === ( $pass['code'] ?? '' ), 'A second renderer does not reset the first one\'s pass' );
check( 'Enter the guest list password.' === ( $pass['text']['needPw'] ?? '' ), 'Copy is server-translated' );

// Door list rows.
$attendee = extrachill_events_door_row_context( array( 'kind' => 'attendee', 'user_id' => 7, 'checked_in' => false ), 3 );
check( 'ec-door-row-3' === $attendee['doorGroup'], 'Rows without a party get their own group' );
check( 7 === $attendee['userId'] && '' === $attendee['passCode'], 'Attendees redeem by user ID' );
check( null === $attendee['redeemDisplay'] && 'none' === $attendee['checkedDisplay'], 'Check in shows before check-in' );
check( false === $attendee['rowError'] && '' === $attendee['rowMessage'], 'No check-in error before a tap' );
$guest = extrachill_events_door_row_context( array( 'kind' => 'guest', 'code' => 'GUEST', 'door_group' => 'party-1', 'checked_in' => true ), 0 );
check( 'party-1' === $guest['doorGroup'] && 'GUEST' === $guest['passCode'] && 0 === $guest['userId'], 'Guests redeem by code within their party' );
check( true === $guest['checkedIn'] && 'none' === $guest['redeemDisplay'], 'Checked in rows hide Check in' );

// Attributes.
$root_attrs = extrachill_events_rsvp_pass_root_attributes( array( 'eventId' => 42 ), 'data-wp-init="callbacks.initGuestListPage"' );
check( str_starts_with( $root_attrs, ' data-wp-interactive="extrachill/events" data-wp-context=' ), 'Root attributes name the store' );
check( array( 'eventId' => 42 ) === context_of( $root_attrs ) && str_ends_with( $root_attrs, ' data-wp-init="callbacks.initGuestListPage"' ), 'Root attributes carry context and extra directives' );
$verify = context_of( extrachill_events_rsvp_verify_result_attributes( 42, 0, 'OWNER' ) );
check( 42 === $verify['eventId'] && 'OWNER' === $verify['passCode'] && false === $verify['redeemed'], 'Verify result context' );

// guest-list-management piece.
extrachill_events_guest_list_management_interactivity( 'Share link copied.' );
extrachill_events_guest_list_management_interactivity( 'Pass link copied.', true );
check( in_array( 'extrachill-events/guest-list-management', $GLOBALS['enqueued'], true ), 'guest-list-management piece enqueues' );
check( 'Share link copied.' === ( $GLOBALS['istate']['extrachill/events']['guestListManagement']['copied'] ?? '' ), '$keep leaves an earlier copy message' );
extrachill_events_guest_list_management_interactivity( 'Pass link copied.' );
check( 'Pass link copied.' === ( $GLOBALS['istate']['extrachill/events']['guestListManagement']['copied'] ?? '' ), 'Latest copy message wins otherwise' );
$share = extrachill_events_guest_list_share_attributes();
check( str_starts_with( $share, ' data-guest-list-share data-wp-interactive="extrachill/events"' ) && array( 'copyStatus' => '' ) === context_of( $share ), 'Share container is a root with copyStatus' );
check( ' data-confirm="Take &quot;Sam&quot; off?" data-wp-interactive="extrachill/events" data-wp-on--submit="actions.confirmSubmit"' === extrachill_events_confirm_form_attributes( 'Take "Sam" off?' ), 'Confirm form attributes' );

// Templates carry directives; no classic script contract left.
$templates = array(
	'templates/rsvp-pass.php'            => array( 'callbacks.watchRsvpPass', 'actions.submitGuestRsvp', 'state.rsvpPass.issued' ),
	'templates/guest-list-door.php'      => array( 'actions.redeemDoorRow', 'actions.filterDoorList', 'state.doorRowDisplay' ),
	'inc/templates/guest-list.php'       => array( 'callbacks.initGuestListPage', 'actions.submitGuestListClaim', 'actions.forgetGuestListPass', 'extrachill_events_interactivity_render(' ),
	'inc/templates/rsvp-verify.php'      => array( 'actions.redeemVerifyResult', 'extrachill_events_interactivity_render(' ),
	'inc/templates/guest-list-invite.php' => array( 'actions.copyShareLink', 'extrachill_events_interactivity_render(' ),
	'templates/guest-list-management.php' => array( 'actions.copyShareLink' ),
	'templates/owner-guest-list.php'     => array( 'actions.copyShareLink' ),
);
foreach ( $templates as $file => $needles ) {
	$source = (string) file_get_contents( $root . '/' . $file );
	foreach ( $needles as $needle ) {
		check( str_contains( $source, $needle ), "{$file} has {$needle}" );
	}
}
foreach ( array( 'inc/core/rsvp-pass-integration.php', 'inc/core/guest-list-management.php', 'inc/core/owner-guest-list-management.php', 'inc/core/guest-list-invite-page.php', 'inc/core/guest-list-door.php', 'inc/core/rsvp-verify-page.php', 'inc/core/guest-list-page.php' ) as $file ) {
	$source = (string) file_get_contents( $root . '/' . $file );
	check( ! str_contains( $source, 'wp_localize_script' ) && ! str_contains( $source, 'wp-api-fetch' ), "{$file} has no classic script plumbing" );
}

if ( $failures ) {
	fwrite( STDERR, "FAIL\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "extrachill/events rsvp-pass contract OK\n";

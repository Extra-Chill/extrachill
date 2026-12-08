<?php
/**
 * RSVP Pass Integration
 *
 * Event-page composition for the RSVP perk pass feature: the attendee-facing
 * pass card (right after the attendance button), and the door list rows the
 * host screen on /guest-list checks in from (extrachill#1246, #1702; the
 * event page itself carries no host panels). Mirrors
 * inc/core/concert-tracking-integration.php's role: this is composition,
 * not domain logic — the domain logic lives in RsvpPassesTable,
 * rsvp-pass-service.php, and event-management-authority.php.
 *
 * @package ExtraChillEvents
 * @since 0.69.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interactivity-rsvp-pass.php';

/**
 * Render the attendee's RSVP pass card right after the attendance button.
 *
 * Fires at priority 6 on data_machine_events_action_buttons — after the
 * attendance button itself (priority 5, concert-tracking-integration.php).
 * Server-renders the pass when the viewer already holds one (reload
 * persistence); the `extrachill/events` rsvp-pass piece
 * (assets/js/interactivity/rsvp-pass.js) fills it in live after a fresh
 * "Going" click without a full page reload.
 *
 * @hook data_machine_events_action_buttons
 * @param int    $post_id Event post ID.
 * @param string $ticket_url Unused here.
 * @param string $timing  Event timing state: 'upcoming' | 'ongoing' | 'past'.
 */
function extrachill_events_render_rsvp_pass_card( $post_id, $ticket_url, $timing = '' ) {
	unset( $ticket_url );

	if ( ! function_exists( 'ec_is_events_site' ) || ! ec_is_events_site() ) {
		return;
	}

	if ( 'past' === $timing ) {
		return;
	}

	$post_id = (int) $post_id;
	if ( ! extrachill_events_perk_enabled( $post_id ) ) {
		return;
	}

	$has_pass = false;
	$code     = '';
	$qr_url   = '';

	if ( is_user_logged_in() && class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) {
		$pass = \ExtraChillEvents\Core\RsvpPassesTable::find_for_user_event( $post_id, get_current_user_id() );
		if ( $pass && \ExtraChillEvents\Core\RsvpPassesTable::STATUS_ACTIVE === $pass['status'] ) {
			$has_pass = true;
			$code     = (string) $pass['code'];
			$qr_url   = function_exists( 'extrachill_events_rsvp_pass_qr_url' ) ? extrachill_events_rsvp_pass_qr_url( $code ) : '';
		}
	}

	// Guest list (extrachill#433, #1246): a curated list (password or
	// host_list mode) lives on its own /guest-list page, so the public event
	// page shows nothing about it — except a member's own pass, when they
	// already hold one.
	$gated = extrachill_events_guest_list_is_gated( $post_id );
	if ( $gated && ! $has_pass ) {
		return;
	}

	$event_id   = $post_id;
	$perk_text  = extrachill_events_get_perk_text( $post_id );
	$guest_form = ! is_user_logged_in() && ! $gated;
	$guest_list = extrachill_events_get_guest_list_counts( $post_id );
	// Read by templates/rsvp-pass.php; only reached here with a pass in hand.
	$password_required = $gated;

	$perk_image_url = function_exists( 'extrachill_events_get_pass_image_url' ) ? extrachill_events_get_pass_image_url( $post_id ) : '';
	$perk_image_alt = '' !== $perk_image_url ? extrachill_events_get_pass_image_alt( $post_id ) : '';
	$pass_card_html = '' === $perk_image_url && function_exists( 'extrachill_events_render_pass_card' ) ? extrachill_events_render_pass_card( $post_id ) : '';

	// First paint: the viewer's pass in `state.rsvpPass`, which the
	// `extrachill/events` rsvp-pass piece refreshes on attendance changes.
	extrachill_events_rsvp_pass_interactivity(
		array(
			'eventId'  => $post_id,
			'issued'   => $has_pass,
			'code'     => $code,
			'perkText' => $perk_text,
			'qrSrc'    => $has_pass && '' !== $qr_url ? $qr_url : null,
			'qrShown'  => $has_pass,
		)
	);
	$guest_form_context = array(
		'route'   => 'extrachill/v1/events/' . $post_id . '/guest-rsvp',
		'busy'    => false,
		'done'    => false,
		'message' => '',
		'success' => false,
		'error'   => false,
	);

	ob_start();
	include EXTRACHILL_EVENTS_PLUGIN_DIR . 'templates/rsvp-pass.php';
	echo extrachill_events_interactivity_render( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the template.
}
add_action( 'data_machine_events_action_buttons', 'extrachill_events_render_rsvp_pass_card', 6, 3 );

/**
 * Everything the door renders for an event: account RSVPs with their pass
 * state, account-less guests (comps, band adds, password claims, tickets),
 * and the venue's and promoter's standing lists, merged A to Z.
 *
 * Read by the /guest-list host screen (extrachill#1246, #1702).
 * Authorization is the caller's job.
 *
 * @param int $event_id Event post ID.
 * @return array{perk_enabled: bool, perk_text: string, guest_list: array, guest_list_url: string, rows: array[], guest_rows: array[], door_rows: array[]}
 */
function extrachill_events_get_door_list_rows( int $event_id ): array {
	$perk_enabled = extrachill_events_perk_enabled( $event_id );

	$attendees = function_exists( 'ec_users_get_event_attendees_full' ) ? (array) ec_users_get_event_attendees_full( $event_id ) : array();
	// Turning the guest list off closes it to new names; everyone already
	// holding a pass stays on the door and checks in (extrachill#2386).
	$passes = class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ? \ExtraChillEvents\Core\RsvpPassesTable::list_for_event( $event_id ) : array();

	$rows = array();
	foreach ( $attendees as $attendee ) {
		$attendee_user_id = (int) $attendee['user_id'];
		$pass             = $passes[ $attendee_user_id ] ?? null;
		$rows[]           = array(
			'user_id'       => $attendee_user_id,
			'pass_id'       => $pass ? (int) $pass['id'] : 0,
			'code'          => $pass ? (string) $pass['code'] : '',
			'display_name'  => (string) $attendee['display_name'],
			'marked_at'     => ! empty( $attendee['marked_at'] )
				? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (string) $attendee['marked_at'] )
				: '',
			'pass_status'   => $pass ? (string) $pass['status'] : '',
			'redeemed_at'   => ( $pass && ! empty( $pass['redeemed_at'] ) )
				? mysql2date( get_option( 'time_format' ) . ' ' . get_option( 'date_format' ), (string) $pass['redeemed_at'] )
				: '',
			'checked_in_at' => $pass ? (string) ( $pass['redeemed_at'] ?? '' ) : '',
			// Who checked them in: lets that staffer undo it (extrachill#2391).
			'checked_in_by' => $pass ? (int) ( $pass['redeemed_by_user_id'] ?? 0 ) : 0,
		);
	}

	$perk_text      = extrachill_events_get_perk_text( $event_id );
	$guest_list     = $perk_enabled ? extrachill_events_get_guest_list_counts( $event_id ) : array();
	$guest_list_url = ( function_exists( 'extrachill_events_has_guest_list_page' ) && extrachill_events_has_guest_list_page( $event_id ) )
		? extrachill_events_guest_list_url( $event_id )
		: '';
	// Each row carries its source: the invited band or management that
	// added it (extrachill#1128), the host who comped it (#1119), or the
	// venue's or promoter's standing list (#1130), which works at every
	// show its owner is tagged on, guest list perk or not. The guest list
	// switch never hides names already on the list (extrachill#2386).
	$guest_rows = function_exists( 'extrachill_events_door_list_guest_rows' )
		? extrachill_events_door_list_guest_rows( $event_id )
		: array();

	// One A to Z list for the door: accounts, guests, and owner's lists
	// interleaved by name, each "+N" right after its primary (extrachill#1142).
	$door_rows = array();
	foreach ( $rows as $row ) {
		$door_rows[] = array( 'kind' => 'attendee' ) + $row;
	}
	foreach ( $guest_rows as $guest_row ) {
		$door_rows[] = array( 'kind' => ! empty( $guest_row['owner_list'] ) ? 'owner_list' : 'guest' ) + $guest_row;
	}
	$door_rows = function_exists( 'extrachill_events_sort_guest_rows' ) ? extrachill_events_sort_guest_rows( $door_rows ) : $door_rows;

	return array(
		'perk_enabled'   => $perk_enabled,
		'perk_text'      => $perk_text,
		'guest_list'     => $guest_list,
		'guest_list_url' => $guest_list_url,
		'rows'           => $rows,
		'guest_rows'     => $guest_rows,
		'door_rows'      => $door_rows,
	);
}

/**
 * Enqueue the `extrachill/events` rsvp-pass piece (pass watcher, guest
 * RSVP and claim forms, verify-page redeem) and Turnstile.
 *
 * Fires on perk-enabled event pages and their /guest-list page (pass card,
 * guest list claims) and on the RSVP verify page (QR-scan redeem, slice 2).
 * The piece calls REST with the REST root and `wp_rest` nonce printed in
 * `state.rsvpPass` (extrachill_events_rsvp_pass_interactivity()).
 */
function extrachill_events_enqueue_rsvp_pass_assets() {
	$is_verify_page = function_exists( 'extrachill_events_is_rsvp_verify_page' ) && extrachill_events_is_rsvp_verify_page();
	$is_guest_list  = function_exists( 'extrachill_events_is_guest_list_request' ) && extrachill_events_is_guest_list_request();
	$post_id        = 0;

	if ( ! $is_verify_page ) {
		if ( ! is_singular( 'data_machine_events' ) ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id || ! extrachill_events_perk_enabled( $post_id ) ) {
			return;
		}
	}

	extrachill_events_rsvp_pass_interactivity( array( 'eventId' => $post_id ) );

	// Logged-out visitors get the email-only guest RSVP form, gated by
	// Turnstile at the extrachill-api route.
	$gated      = $post_id && extrachill_events_guest_list_is_gated( $post_id );
	$guest_form = ! $is_verify_page && ! $gated && ! is_user_logged_in();
	$claim_form = $is_guest_list && $post_id && extrachill_events_guest_list_accepts_claims( $post_id );
	if ( ( $guest_form || $claim_form ) && function_exists( 'ec_enqueue_turnstile_script' ) ) {
		ec_enqueue_turnstile_script();
	}
}
add_action( 'wp_enqueue_scripts', 'extrachill_events_enqueue_rsvp_pass_assets' );

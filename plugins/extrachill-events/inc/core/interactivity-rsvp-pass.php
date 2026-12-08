<?php
/**
 * `extrachill/events` pieces: RSVP pass + host guest-list tools.
 *
 * Server half of assets/js/interactivity/rsvp-pass.js (attendee pass card,
 * guest RSVP form, /guest-list claim page, door list and verify page
 * check-in) and assets/js/interactivity/guest-list-management.js (copy
 * links, confirm removals, find a name), which replaced the classic
 * rsvp-pass.js and guest-list-management.js scripts (extrachill#2030).
 *
 * Renderers call these helpers where they print the markup: each one
 * enqueues its piece and seeds the shared state, prints its own context,
 * and passes its markup through extrachill_events_interactivity_render().
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/interactivity.php';

/**
 * Enqueue the rsvp-pass piece and seed `state.rsvpPass`.
 *
 * The REST root, nonce, QR base URL and copy are set once per request;
 * later calls only merge `$state` (e.g. the viewer's pass on the event
 * page), so a second renderer never resets the first one's values.
 *
 * @param array<string, mixed> $state Values to merge into `state.rsvpPass`.
 */
function extrachill_events_rsvp_pass_interactivity( array $state = array() ): void {
	extrachill_events_interactivity_enqueue( 'rsvp-pass' );

	if ( ! function_exists( 'wp_interactivity_state' ) ) {
		return;
	}

	$current = wp_interactivity_state( EXTRACHILL_EVENTS_STORE );
	if ( empty( $current['rsvpPass']['text'] ) ) {
		$state = array_merge( extrachill_events_rsvp_pass_default_state(), $state );
	}

	wp_interactivity_state( EXTRACHILL_EVENTS_STORE, array( 'rsvpPass' => $state ) );
}

/**
 * Base `state.rsvpPass`: request plumbing, copy, and an empty pass.
 *
 * @return array<string, mixed>
 */
function extrachill_events_rsvp_pass_default_state(): array {
	return array(
		'restRoot'  => function_exists( 'rest_url' ) ? esc_url_raw( rest_url() ) : '/wp-json/',
		'nonce'     => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '',
		'qrBaseUrl' => function_exists( 'extrachill_events_rsvp_pass_qr_base_url' ) ? extrachill_events_rsvp_pass_qr_base_url() : '',
		'eventId'   => 0,
		'issued'    => false,
		'code'      => '',
		'perkText'  => '',
		'qrSrc'     => null,
		'qrShown'   => false,
		'text'      => array(
			'sending'       => __( 'Sending your pass...', 'extrachill-events' ),
			'success'       => __( 'Check your inbox. Your pass is on its way.', 'extrachill-events' ),
			'error'         => __( 'Something went wrong. Check your email address and try again.', 'extrachill-events' ),
			'claimed'       => __( "You're on the list. Show this pass at the door.", 'extrachill-events' ),
			'needPw'        => __( 'Enter the guest list password.', 'extrachill-events' ),
			'needName'      => __( 'Enter your name.', 'extrachill-events' ),
			'badEmail'      => __( 'Check the email address, or leave it blank.', 'extrachill-events' ),
			/* translators: %s: check-in time. */
			'checkedInAt'   => __( 'Checked in %s', 'extrachill-events' ),
			'checkedIn'     => __( 'Checked in', 'extrachill-events' ),
			/* translators: %s: redemption time. */
			'redeemedAt'    => __( 'Redeemed %s', 'extrachill-events' ),
			'redeemed'      => __( 'Redeemed', 'extrachill-events' ),
			/* translators: 1: passes checked in, 2: passes in the group. */
			'groupCount'    => __( '%1$d of %2$d in', 'extrachill-events' ),
			/* translators: %s: guest name. */
			'scanCheckedIn' => __( 'Checked in: %s', 'extrachill-events' ),
			/* translators: 1: guest name, 2: check-in time. */
			'scanAlreadyAt' => __( '%1$s already checked in at %2$s', 'extrachill-events' ),
			/* translators: %s: guest name. */
			'scanAlready'   => __( '%s already checked in', 'extrachill-events' ),
			'scanTicket'    => __( 'Ticket', 'extrachill-events' ),
			'scanMiss'      => __( 'Not on this list. Search by name.', 'extrachill-events' ),
			'scanRetry'     => __( 'Could not check that ticket. Try again.', 'extrachill-events' ),
			// Door row check-in that did not save (extrachill#2390).
			'doorOffline'   => __( "Didn't save, no connection. Tap to try again.", 'extrachill-events' ),
			/* translators: %s: reason the server gave, ending in a full stop. */
			'doorRefused'   => __( "Didn't save: %s Tap to try again.", 'extrachill-events' ),
			'doorRetry'     => __( "Didn't save. Tap to try again.", 'extrachill-events' ),
		),
	);
}

/**
 * Root attributes (store + context) for one interactive element.
 *
 * @param array<string, mixed> $context Context.
 * @param string               $extra   Extra pre-escaped directives.
 * @return string Attribute markup, starting with a space.
 */
function extrachill_events_rsvp_pass_root_attributes( array $context, string $extra = '' ): string {
	return sprintf(
		' data-wp-interactive="%1$s" %2$s%3$s',
		esc_attr( EXTRACHILL_EVENTS_STORE ),
		extrachill_events_interactivity_context( $context ),
		'' !== $extra ? ' ' . trim( $extra ) : ''
	);
}

/**
 * Door list row context: Check in state and the find-a-name group key.
 *
 * `doorSource` is where the row came from (extrachill_events_door_row_source()),
 * so a tap answered "already checked in" by another phone can show
 * ALREADY IN with the time and source (`alreadyIn`, `alreadyInText`,
 * extrachill#2387).
 *
 * @param array<string, mixed> $door_row extrachill_events_guest_list_door_rows() row.
 * @param int                  $index    Row position, keys a row without a party.
 * @param string               $source   extrachill_events_door_row_source() for the row.
 * @return array<string, mixed>
 */
function extrachill_events_door_row_context( array $door_row, int $index, string $source = '' ): array {
	$checked_in  = ! empty( $door_row['checked_in'] );
	$is_attendee = 'attendee' === ( $door_row['kind'] ?? '' );
	// Undo a mis-tapped check-in (extrachill#2391), when this viewer may.
	$can_undo = $checked_in && ! empty( $door_row['can_undo'] );

	return array(
		'doorGroup'      => extrachill_events_door_row_group( $door_row, $index ),
		'userId'         => $is_attendee ? (int) ( $door_row['user_id'] ?? 0 ) : 0,
		'passCode'       => $is_attendee ? '' : (string) ( $door_row['code'] ?? '' ),
		'busy'           => false,
		'checkedIn'      => $checked_in,
		'redeemDisplay'  => $checked_in ? 'none' : null,
		'checkedDisplay' => $checked_in ? null : 'none',
		'checkedTitle'   => null,
		'undoDisplay'    => $can_undo ? null : 'none',
		// Inline "Didn't save" error after a failed tap (extrachill#2390).
		'rowError'       => false,
		'rowMessage'     => '',
		'doorSource'     => $source,
		'alreadyIn'      => false,
		'alreadyInText'  => '',
	);
}

/**
 * Scan a ticket form context (extrachill#2355). The event comes from the
 * door list root context.
 *
 * @return array<string, mixed>
 */
function extrachill_events_door_scan_context(): array {
	return array(
		'scanBusy'       => false,
		'scanMessage'    => '',
		'scanError'      => false,
		'scanSuccess'    => false,
		// The Scan button by Find a name opens the scan panel (extrachill#2409).
		'scanOpen'       => false,
		// Scan with camera (extrachill#2360, door-camera piece).
		'cameraOn'       => false,
		'cameraStarting' => false,
		'cameraError'    => false,
		'cameraMessage'  => '',
	);
}

/**
 * Enqueue the door-camera piece (extrachill#2360) and seed
 * `state.doorCamera`: the bundled QR decoder for browsers without
 * BarcodeDetector (loaded only when the camera starts) and the camera copy.
 */
function extrachill_events_door_camera_interactivity(): void {
	extrachill_events_interactivity_enqueue( 'door-camera' );

	if ( ! function_exists( 'wp_interactivity_state' ) ) {
		return;
	}

	wp_interactivity_state( EXTRACHILL_EVENTS_STORE, array( 'doorCamera' => extrachill_events_door_camera_default_state() ) );
}

/**
 * `state.doorCamera`: decoder URL and copy.
 *
 * @return array<string, mixed>
 */
function extrachill_events_door_camera_default_state(): array {
	$decoder = 'assets/js/lib/jsqr.min.js';
	$path    = dirname( __DIR__, 2 ) . '/' . $decoder;
	$url     = defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) ? EXTRACHILL_EVENTS_PLUGIN_URL . $decoder : '';
	if ( '' !== $url && file_exists( $path ) ) {
		$url .= '?ver=' . (string) filemtime( $path );
	}

	return array(
		'decoderUrl' => $url,
		'text'       => array(
			'unsupported' => __( 'This browser cannot open the camera. Type the code or use a scanner.', 'extrachill-events' ),
			'denied'      => __( 'Camera access was blocked. Allow the camera for this site in your browser settings, or type the code.', 'extrachill-events' ),
			'noCamera'    => __( 'No camera found on this device. Type the code or use a scanner.', 'extrachill-events' ),
			'busy'        => __( 'The camera is in use by another app. Close it and try again.', 'extrachill-events' ),
			'failed'      => __( 'Could not start the camera. Type the code or use a scanner.', 'extrachill-events' ),
		),
	);
}

/**
 * Door list group row context (extrachill#2178): one row for a name that
 * holds several passes ("Mike" with "Mike +1" and so on, or one ticket
 * order), with an "X of N in" counter and Check in one more.
 *
 * `groupQueue` lists the passes still to check in, in list order (the
 * primary first), each `{ userId, passCode }` as Check in sends it to
 * extrachill/redeem-event-pass. Check in one more redeems the head.
 * `groupUndo` lists the checked-in passes this viewer may undo
 * (extrachill#2391), in check-in order; Undo takes back the last.
 *
 * @param array[] $rows  The group's door rows (extrachill_events_guest_list_door_rows() rows), primary first.
 * @param int     $index Group position, keys a group without a party.
 * @return array<string, mixed>
 */
function extrachill_events_door_group_context( array $rows, int $index ): array {
	$rows    = array_values( $rows );
	$total   = count( $rows );
	$checked = 0;
	$queue   = array();
	$undo    = array();
	foreach ( $rows as $row ) {
		$is_attendee = 'attendee' === ( $row['kind'] ?? '' );
		$pass        = array(
			'userId'   => $is_attendee ? (int) ( $row['user_id'] ?? 0 ) : 0,
			'passCode' => $is_attendee ? '' : (string) ( $row['code'] ?? '' ),
		);
		if ( ! empty( $row['checked_in'] ) ) {
			++$checked;
			// Undo takes back the last one in (extrachill#2391).
			if ( ! empty( $row['can_undo'] ) ) {
				$undo[] = $pass;
			}
			continue;
		}
		$queue[] = $pass;
	}
	$all_in = array() === $queue;

	return array(
		'doorGroup'      => extrachill_events_door_row_group( $rows[0] ?? array(), $index ),
		'busy'           => false,
		'groupTotal'     => $total,
		'groupCheckedIn' => $checked,
		'groupQueue'     => $queue,
		'groupStatus'    => extrachill_events_door_group_status( $checked, $total ),
		'checkedIn'      => $all_in,
		'redeemDisplay'  => $all_in ? 'none' : null,
		'checkedDisplay' => $all_in ? null : 'none',
		'groupUndo'      => $undo,
		'undoDisplay'    => $undo ? null : 'none',
		'rowError'       => false,
		'rowMessage'     => '',
	);
}

/**
 * "X of N in" for a door list group row.
 *
 * @param int $checked Passes checked in.
 * @param int $total   Passes in the group.
 * @return string
 */
function extrachill_events_door_group_status( int $checked, int $total ): string {
	/* translators: 1: passes checked in, 2: passes in the group. */
	return sprintf( __( '%1$d of %2$d in', 'extrachill-events' ), $checked, $total );
}

/**
 * The rest of a group the host may name (extrachill#2178): companion
 * passes (every row after the primary) that belong to no account, are not
 * on a standing owner's list, and have not checked in.
 *
 * @param array[] $rows The group's door rows, primary first.
 * @return array[] Rows, in list order.
 */
function extrachill_events_door_group_renamable_rows( array $rows ): array {
	return array_values(
		array_filter(
			array_slice( array_values( $rows ), 1 ),
			static function ( $row ) {
				return 'guest' === ( $row['kind'] ?? '' )
					&& empty( $row['owner_list'] )
					&& empty( $row['checked_in'] )
					&& '' !== (string) ( $row['code'] ?? '' );
			}
		)
	);
}

/**
 * Find-a-name group key: the party's group, or a key unique to the row.
 *
 * @param array<string, mixed> $door_row Door row.
 * @param int                  $index    Row position.
 * @return string
 */
function extrachill_events_door_row_group( array $door_row, int $index ): string {
	$group = (string) ( $door_row['door_group'] ?? '' );
	return '' !== $group ? $group : 'ec-door-row-' . $index;
}

/**
 * Enqueue the guest-list-management piece and set its copy messages.
 *
 * Like the localized script it replaced, the most recent caller's "copied"
 * message wins unless `$keep` asks to leave an earlier one in place.
 *
 * @param string $copied Message after a successful copy.
 * @param bool   $keep   Keep a message an earlier renderer already set.
 */
function extrachill_events_guest_list_management_interactivity( string $copied, bool $keep = false ): void {
	extrachill_events_interactivity_enqueue( 'guest-list-management' );

	if ( ! function_exists( 'wp_interactivity_state' ) ) {
		return;
	}

	$current = wp_interactivity_state( EXTRACHILL_EVENTS_STORE );
	if ( $keep && ! empty( $current['guestListManagement']['copied'] ) ) {
		return;
	}

	wp_interactivity_state(
		EXTRACHILL_EVENTS_STORE,
		array(
			'guestListManagement' => array(
				'copied'      => $copied,
				'copyHint'    => __( 'Select and copy the link above.', 'extrachill-events' ),
				// Door walk-up add (extrachill#2392).
				/* translators: %s: walk-up guest name. */
				'walkUpDone'  => __( 'Checked in: %s (walk-up)', 'extrachill-events' ),
				'walkUpRetry' => __( 'Could not add that name. Try again.', 'extrachill-events' ),
			),
		)
	);
}

/**
 * Attributes for a `[data-guest-list-share]` container (copy a link).
 *
 * @return string Attribute markup, starting with a space.
 */
function extrachill_events_guest_list_share_attributes(): string {
	return ' data-guest-list-share' . extrachill_events_rsvp_pass_root_attributes( array( 'copyStatus' => '' ) );
}

/**
 * Attributes for a form that asks before it submits.
 *
 * @param string $message Confirmation question.
 * @return string Attribute markup, starting with a space.
 */
function extrachill_events_confirm_form_attributes( string $message ): string {
	return sprintf(
		' data-confirm="%1$s" data-wp-interactive="%2$s" data-wp-on--submit="actions.confirmSubmit"',
		esc_attr( $message ),
		esc_attr( EXTRACHILL_EVENTS_STORE )
	);
}

/**
 * Root attributes for one QR verify result (Redeem / Check in).
 *
 * @param int    $event_id Event the pass checks in to.
 * @param int    $user_id  Attendee user ID, 0 for a guest list pass.
 * @param string $code     Pass code for guest list passes (they redeem by code), else ''.
 * @return string Attribute markup, starting with a space.
 */
function extrachill_events_rsvp_verify_result_attributes( int $event_id, int $user_id, string $code ): string {
	return extrachill_events_rsvp_pass_root_attributes(
		array(
			'eventId'       => $event_id,
			'userId'        => $user_id,
			'passCode'      => $code,
			'busy'          => false,
			'redeemed'      => false,
			'status'        => '',
			'redeemDisplay' => null,
		)
	);
}

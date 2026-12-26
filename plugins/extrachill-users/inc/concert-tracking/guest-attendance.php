<?php
/**
 * Guest (logged-out) attendance marking (Extra-Chill/extrachill#2293).
 *
 * A logged-out click on Going / I Was There / Check in opens an inline email
 * step instead of a login wall. Submitting it:
 *
 *   1. Reuses or creates an email-only account through
 *      `extrachill/resolve-account-by-email` (the same primitive guest RSVP and
 *      the guest Local Scene digest use).
 *   2. Records the mark immediately as pending confirmation on that account
 *      (`_ec_pending_attendance_marks` user meta). A pending mark is not a row
 *      in the concert tracking table, so it never reaches verified draw:
 *      public attendee counts and lists, artist/venue proof, rank points and
 *      RSVP passes all read the table (or fire from `ec_users_event_marked`).
 *   3. Sends show details with a signed confirm link (throttled per account
 *      and event), plus at most one scheduled reminder while still pending.
 *      The link lands on a scanner-safe page whose button
 *      POSTs the confirmation; confirming writes the real mark through
 *      `ec_users_mark_event()` and hands the inbox owner a fresh claim
 *      (set-password) link while the account is still unclaimed.
 *   4. Optionally (unchecked by default) asks for the event city's weekly
 *      Local Scene digest through the existing guest digest subscribe path,
 *      which keeps its own double opt-in.
 *
 * The public response is always `{ status: 'check_inbox' }`: it never says
 * whether the address had an account, was throttled or was already going.
 *
 * Door check-in is untouched: it keeps verifying attendance the way it always
 * has, and an unconfirmed guest mark has no row for it to count.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

/** User meta holding pending (unconfirmed) guest attendance marks. */
const EC_USERS_GUEST_ATTENDANCE_META = '_ec_pending_attendance_marks';

/** Pending marks kept per account; the oldest drops first. */
const EC_USERS_GUEST_ATTENDANCE_MAX = 50;

/** Confirm link lifetime: 7 days, a literal so loading never depends on WP time constants. */
const EC_USERS_GUEST_ATTENDANCE_CONFIRM_TTL = 604800;

/** Query var that marks a confirm link request. */
const EC_USERS_GUEST_ATTENDANCE_QUERY_VAR = 'ec_attendance_confirm';

/** Signed-token purpose for confirm links. */
const EC_USERS_GUEST_ATTENDANCE_PURPOSE = 'users.attendance_guest_confirm';

/** Steps a visitor can reach in the open email step (analytics only). */
const EC_USERS_GUEST_ATTENDANCE_STEPS = array( 'viewed', 'started', 'failed' );

/** Registration source recorded on accounts created by this flow. */
const EC_USERS_GUEST_ATTENDANCE_SOURCE = 'event_attendance';

/**
 * Storage key for one pending mark.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return string
 */
function ec_users_pending_attendance_key( int $event_id, int $blog_id ): string {
	return $blog_id . ':' . $event_id;
}

/**
 * Read an account's pending guest attendance marks.
 *
 * @param int $user_id User ID.
 * @return array<string, array{event_id:int,blog_id:int,requested_at:int,reminder_blog_id:int,reminder_attempted:bool}>
 */
function ec_users_get_pending_attendance_marks( int $user_id ): array {
	if ( $user_id <= 0 ) {
		return array();
	}

	$stored = get_user_meta( $user_id, EC_USERS_GUEST_ATTENDANCE_META, true );
	if ( ! is_array( $stored ) ) {
		return array();
	}

	$marks = array();
	foreach ( $stored as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$event_id = (int) ( $entry['event_id'] ?? 0 );
		$blog_id  = (int) ( $entry['blog_id'] ?? 0 );
		if ( $event_id <= 0 || $blog_id <= 0 ) {
			continue;
		}
		$marks[ ec_users_pending_attendance_key( $event_id, $blog_id ) ] = array(
			'event_id'           => $event_id,
			'blog_id'            => $blog_id,
			'requested_at'       => (int) ( $entry['requested_at'] ?? 0 ),
			'reminder_blog_id'   => (int) ( $entry['reminder_blog_id'] ?? $blog_id ),
			'reminder_attempted' => ! empty( $entry['reminder_attempted'] ),
		);
	}

	return $marks;
}

/**
 * Whether an account has an unconfirmed guest mark for an event.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return bool
 */
function ec_users_has_pending_attendance_mark( int $user_id, int $event_id, int $blog_id ): bool {
	return isset( ec_users_get_pending_attendance_marks( $user_id )[ ec_users_pending_attendance_key( $event_id, $blog_id ) ] );
}

/**
 * Persist pending marks, keeping the newest EC_USERS_GUEST_ATTENDANCE_MAX.
 *
 * @param int   $user_id User ID.
 * @param array $marks   Keyed pending marks.
 */
function ec_users_save_pending_attendance_marks( int $user_id, array $marks ): void {
	if ( array() === $marks ) {
		delete_user_meta( $user_id, EC_USERS_GUEST_ATTENDANCE_META );
		return;
	}

	if ( count( $marks ) > EC_USERS_GUEST_ATTENDANCE_MAX ) {
		uasort(
			$marks,
			static function ( array $a, array $b ): int {
				return $b['requested_at'] <=> $a['requested_at'];
			}
		);
		$marks = array_slice( $marks, 0, EC_USERS_GUEST_ATTENDANCE_MAX, true );
	}

	update_user_meta( $user_id, EC_USERS_GUEST_ATTENDANCE_META, $marks );
}

/**
 * Record an unconfirmed guest mark. Idempotent: a repeat keeps the first
 * `requested_at`.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return bool True when newly recorded.
 */
function ec_users_record_pending_attendance_mark( int $user_id, int $event_id, int $blog_id ): bool {
	$marks = ec_users_get_pending_attendance_marks( $user_id );
	$key   = ec_users_pending_attendance_key( $event_id, $blog_id );
	if ( $user_id <= 0 || $event_id <= 0 || $blog_id <= 0 || isset( $marks[ $key ] ) ) {
		return false;
	}

	$marks[ $key ] = array(
		'event_id'         => $event_id,
		'blog_id'          => $blog_id,
		'requested_at'     => time(),
		'reminder_blog_id' => get_current_blog_id(),
	);
	ec_users_save_pending_attendance_marks( $user_id, $marks );
	ec_users_maybe_schedule_guest_show_reminder( $user_id, $event_id, $blog_id, $marks[ $key ]['requested_at'] );

	return true;
}

/**
 * Drop one pending mark.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 */
function ec_users_clear_pending_attendance_mark( int $user_id, int $event_id, int $blog_id ): void {
	$marks = ec_users_get_pending_attendance_marks( $user_id );
	$key   = ec_users_pending_attendance_key( $event_id, $blog_id );
	if ( ! isset( $marks[ $key ] ) ) {
		return;
	}

	$pending = $marks[ $key ];
	unset( $marks[ $key ] );
	ec_users_save_pending_attendance_marks( $user_id, $marks );
	ec_users_cancel_guest_show_reminder( $user_id, $pending );
}

/**
 * Schedule one reminder for a new guest request, using the normal show slot.
 *
 * @param int $user_id      User ID.
 * @param int $event_id     Event post ID.
 * @param int $blog_id      Events blog ID.
 * @param int $requested_at Pending mark generation.
 */
function ec_users_maybe_schedule_guest_show_reminder( int $user_id, int $event_id, int $blog_id, int $requested_at ): void {
	if ( ! function_exists( 'as_schedule_single_action' ) ) {
		return;
	}

	$fire_at = ec_users_show_reminder_fire_at( $event_id, $blog_id );
	if ( null !== $fire_at ) {
		as_schedule_single_action(
			$fire_at,
			EC_USERS_SHOW_REMINDER_GUEST_ACTION,
			ec_users_show_reminder_args( $user_id, $event_id, $blog_id ) + array( 'requested_at' => $requested_at ),
			EC_USERS_SHOW_REMINDER_GROUP,
			true
		);
	}
}

/**
 * Cancel on the site that originally handled the guest request.
 *
 * @param int   $user_id User ID.
 * @param array $pending Pending mark.
 */
function ec_users_cancel_guest_show_reminder( int $user_id, array $pending ): void {
	if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
		return;
	}

	$switched = get_current_blog_id() !== $pending['reminder_blog_id'];
	if ( $switched ) {
		switch_to_blog( $pending['reminder_blog_id'] );
	}
	try {
		as_unschedule_all_actions(
			EC_USERS_SHOW_REMINDER_GUEST_ACTION,
			ec_users_show_reminder_args( $user_id, $pending['event_id'], $pending['blog_id'] ) + array( 'requested_at' => $pending['requested_at'] ),
			EC_USERS_SHOW_REMINDER_GROUP
		);
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * Deliver at most one reminder without turning the pending mark into a verified one.
 *
 * @param int $user_id      User ID.
 * @param int $event_id     Event post ID.
 * @param int $blog_id      Events blog ID.
 * @param int $requested_at Pending mark generation.
 */
function ec_users_deliver_guest_show_reminder( int $user_id, int $event_id, int $blog_id, int $requested_at ): void {
	if ( ! function_exists( 'ec_send_email_queued' ) || ec_users_is_event_marked( $user_id, $event_id, $blog_id ) || ! ec_users_notification_emails_enabled( $user_id ) ) {
		return;
	}

	$stored = get_user_meta( $user_id, EC_USERS_GUEST_ATTENDANCE_META, true );
	$key    = ec_users_pending_attendance_key( $event_id, $blog_id );
	$mark   = is_array( $stored ) ? ( $stored[ $key ] ?? null ) : null;
	if ( ! is_array( $mark ) || (int) ( $mark['requested_at'] ?? 0 ) !== $requested_at || ! empty( $mark['reminder_attempted'] ) ) {
		return;
	}

	$details = ec_users_reminder_event_details( $event_id, $blog_id );
	$user    = get_userdata( $user_id );
	if ( null === $details || $details['start_ts'] <= time() || ! $user instanceof WP_User || ! is_email( $user->user_email ) ) {
		return;
	}

	// Claim the attempt before handing off to the queue. No retry or later email
	// is scheduled for this unproven address, even if this action is replayed.
	$updated                               = $stored;
	$updated[ $key ]['reminder_attempted'] = true;
	if ( ! update_user_meta( $user_id, EC_USERS_GUEST_ATTENDANCE_META, $updated, $stored ) || ec_users_is_event_marked( $user_id, $event_id, $blog_id ) ) {
		return;
	}

	$result = ec_send_email_queued(
		array(
			'to'        => $user->user_email,
			/* translators: %s: Event title. */
			'subject'   => sprintf( __( '%s is tomorrow: still going?', 'extrachill-users' ), $details['title'] ),
			'from_name' => 'Extra Chill',
			'template'  => 'extrachill/branded',
			'context'   => array(
				'body_html' => ec_users_render_show_email_details( $details ) . ec_notifications_email_unsubscribe_footer_html( $user_id ),
				'cta_url'   => ec_users_guest_attendance_confirm_url( $user_id, $event_id, $blog_id ),
				'cta_label' => __( 'Count me in', 'extrachill-users' ),
			),
		)
	);
	if ( empty( $result['success'] ) ) {
		do_action( 'datamachine_log', 'error', 'Guest show reminder was not queued', array( 'user_id' => $user_id ) );
	}
}

/**
 * Resolve the event's digest city (city-depth location term).
 *
 * The event taxonomy belongs to extrachill-events. Its site contract
 * (extrachill-events/contract.php) is loaded on every blog by
 * extrachill-network, so the resolver runs in-process from whichever blog
 * handles the guest mark. The filter lets the composition (and tests) supply
 * the city.
 *
 * The contract call is guarded so a deploy that lands this plugin before the
 * extrachill-events / extrachill-network releases defining the contract cannot
 * fatal (Extra-Chill/extrachill#2713): the resolved city is null and the
 * filter still runs.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return array{slug:string,name:string}|null
 */
function ec_users_guest_attendance_digest_city( int $event_id, int $blog_id ): ?array {
	$scene = function_exists( 'extrachill_events_event_scene_city' )
		? extrachill_events_event_scene_city( $event_id, $blog_id )
		: null;
	$city  = ! is_array( $scene ) ? null : array(
		'slug' => $scene['slug'],
		'name' => $scene['name'],
	);

	/**
	 * Filters the city offered for the weekly digest on a guest attendance step.
	 *
	 * @param array{slug:string,name:string}|null $city     City, or null for none.
	 * @param int                                 $event_id Event post ID.
	 * @param int                                 $blog_id  Events blog ID.
	 */
	$city = apply_filters( 'extrachill_users_guest_attendance_digest_city', $city, $event_id, $blog_id );

	if ( ! is_array( $city ) || '' === $city['slug'] ) {
		return null;
	}

	return array(
		'slug' => sanitize_title( $city['slug'] ),
		'name' => '' !== $city['name'] ? $city['name'] : $city['slug'],
	);
}

/**
 * Seconds before a repeat guest mark for the same account and event re-sends.
 *
 * @return int
 */
function ec_users_guest_attendance_resend_window(): int {
	/**
	 * Filters the guest attendance confirmation re-send window in seconds.
	 *
	 * @param int $window Default 10 minutes.
	 */
	return max( 0, (int) apply_filters( 'extrachill_users_guest_attendance_resend_window', 10 * MINUTE_IN_SECONDS ) );
}

/**
 * Transient key bounding confirmation emails per account and event.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return string
 */
function ec_users_guest_attendance_resend_key( int $user_id, int $event_id, int $blog_id ): string {
	return 'ec_guest_attend_' . $user_id . '_' . $blog_id . '_' . $event_id;
}

/**
 * Record the logged-out attendance prompt (the inline email step opened), or
 * a step the visitor then reached in it.
 *
 * Anonymous by construction: no user, no email, only the event.
 *
 * @param int    $event_id Event post ID.
 * @param int    $blog_id  Requested blog ID, or zero for the canonical site.
 * @param string $context  Optional path attribution.
 * @param string $step     Optional EC_USERS_GUEST_ATTENDANCE_STEPS value; omitted records the prompt itself.
 * @return array{status:string}|WP_Error
 */
function ec_users_record_guest_attendance_prompt( int $event_id, int $blog_id = 0, string $context = '', string $step = '' ) {
	if ( '' !== $step && ! in_array( $step, EC_USERS_GUEST_ATTENDANCE_STEPS, true ) ) {
		return new WP_Error( 'invalid_step', __( 'Unknown guest attendance step.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$blog_id = ec_users_validate_event_target( $event_id, $blog_id );
	if ( is_wp_error( $blog_id ) ) {
		return $blog_id;
	}

	$data = array(
		'event_id' => $event_id,
		'blog_id'  => $blog_id,
		'timing'   => ec_users_get_event_timing( $event_id, $blog_id ),
	);
	if ( in_array( $context, EC_USERS_ATTENDANCE_ANALYTICS_CONTEXTS, true ) ) {
		$data['context'] = $context;
	}
	if ( '' !== $step ) {
		$data['step'] = $step;
		ec_users_emit_attendance_event( 'EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_STEP', $data );
	} else {
		ec_users_emit_attendance_event( 'EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED', $data );
	}

	return array( 'status' => 'recorded' );
}

/**
 * Mark attendance with only an email. Response is deliberately opaque.
 *
 * @param string $email    Email address.
 * @param int    $event_id Event post ID.
 * @param int    $blog_id  Requested blog ID, or zero for the canonical site.
 * @param array  $args     Optional `digest_opt_in` (bool), `referrer` (string),
 *                         `utm` (array), `context` (string) for analytics attribution.
 * @return array{status:string}|WP_Error
 */
function ec_users_guest_mark_event( string $email, int $event_id, int $blog_id = 0, array $args = array() ) {
	$blog_id = ec_users_validate_event_target( $event_id, $blog_id );
	if ( is_wp_error( $blog_id ) ) {
		return $blog_id;
	}

	$email = sanitize_email( $email );
	if ( '' === $email || ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$resolve = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/resolve-account-by-email' ) : null;
	if ( ! $resolve || ! function_exists( 'ec_send_email_queued' ) ) {
		return new WP_Error( 'guest_attendance_unavailable', __( 'Email check-in is temporarily unavailable.', 'extrachill-users' ), array( 'status' => 503 ) );
	}

	$event_url     = ec_users_guest_attendance_event_url( $event_id, $blog_id );
	$resolve_input = array(
		'email'               => $email,
		'registration_source' => EC_USERS_GUEST_ATTENDANCE_SOURCE,
	);
	if ( '' !== $event_url ) {
		$resolve_input['registration_page'] = $event_url;
	}
	if ( ! empty( $args['referrer'] ) ) {
		$resolve_input['referrer'] = (string) $args['referrer'];
	}
	if ( ! empty( $args['utm'] ) && is_array( $args['utm'] ) ) {
		$resolve_input['utm'] = $args['utm'];
	}

	$account = $resolve->execute( $resolve_input );
	if ( is_wp_error( $account ) ) {
		return 'invalid_email' === $account->get_error_code()
			? $account
			: new WP_Error( 'guest_attendance_failed', __( 'Something went wrong. Try again.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	$user_id = (int) ( $account['user_id'] ?? 0 );
	if ( $user_id <= 0 ) {
		return new WP_Error( 'guest_attendance_failed', __( 'Something went wrong. Try again.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	$digest_opt_in = ! empty( $args['digest_opt_in'] );
	$context       = $args['context'] ?? '';

	// Someone who already confirmed this show has nothing to confirm. Never
	// tell the requester; just skip the pending record and the email.
	$already_confirmed = ec_users_is_event_marked( $user_id, $event_id, $blog_id );
	if ( ! $already_confirmed ) {
		ec_users_record_pending_attendance_mark( $user_id, $event_id, $blog_id );

		$pending  = ec_users_get_pending_attendance_marks( $user_id )[ ec_users_pending_attendance_key( $event_id, $blog_id ) ] ?? array();
		$throttle = ec_users_guest_attendance_resend_key( $user_id, $event_id, $blog_id );
		if ( empty( $pending['reminder_attempted'] ) && false === get_transient( $throttle ) ) {
			$sent = ec_users_send_guest_attendance_confirm_email( $user_id, $email, $event_id, $blog_id, (string) ( $account['claim_url'] ?? '' ) );
			if ( $sent && ec_users_guest_attendance_resend_window() > 0 ) {
				set_transient( $throttle, 1, ec_users_guest_attendance_resend_window() );
			}
		}
	}

	$submitted = array(
		'user_id'       => $user_id,
		'event_id'      => $event_id,
		'blog_id'       => $blog_id,
		'timing'        => ec_users_get_event_timing( $event_id, $blog_id ),
		'digest_opt_in' => $digest_opt_in,
	);
	if ( in_array( $context, EC_USERS_ATTENDANCE_ANALYTICS_CONTEXTS, true ) ) {
		$submitted['context'] = $context;
	}
	ec_users_emit_attendance_event( 'EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED', $submitted );

	if ( $digest_opt_in ) {
		ec_users_guest_attendance_request_digest( $email, $event_id, $blog_id, $args );
	}

	return array( 'status' => 'check_inbox' );
}

/**
 * Ask for the event city's weekly digest through the guest digest path.
 *
 * Only called when the visitor ticked the opt-in. Failures never block the
 * attendance step; the digest keeps its own double opt-in email.
 *
 * @param string $email    Email address.
 * @param int    $event_id Event post ID.
 * @param int    $blog_id  Events blog ID.
 * @param array  $args     Attribution passthrough.
 * @return bool Whether the digest request was handed off.
 */
function ec_users_guest_attendance_request_digest( string $email, int $event_id, int $blog_id, array $args = array() ): bool {
	$city    = ec_users_guest_attendance_digest_city( $event_id, $blog_id );
	$ability = ( function_exists( 'wp_has_ability' ) && wp_has_ability( 'extrachill/guest-subscribe-local-scene-digest' ) )
		? wp_get_ability( 'extrachill/guest-subscribe-local-scene-digest' )
		: null;
	if ( null === $city || ! $ability ) {
		return false;
	}

	$input = array(
		'location_slug' => $city['slug'],
		'scope'         => 'location',
		'email'         => $email,
	);
	if ( ! empty( $args['referrer'] ) ) {
		$input['referrer'] = (string) $args['referrer'];
	}
	if ( ! empty( $args['utm'] ) && is_array( $args['utm'] ) ) {
		$input['utm'] = $args['utm'];
	}

	return ! is_wp_error( $ability->execute( $input ) );
}

/**
 * Event permalink on the Events site.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return string
 */
function ec_users_guest_attendance_event_url( int $event_id, int $blog_id ): string {
	return function_exists( 'extrachill_events_event_permalink' ) ? extrachill_events_event_permalink( $event_id, $blog_id ) : '';
}

/**
 * Event title on the Events site.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return string
 */
function ec_users_guest_attendance_event_title( int $event_id, int $blog_id ): string {
	return function_exists( 'extrachill_events_event_title' ) ? wp_strip_all_tags( extrachill_events_event_title( $event_id, $blog_id ) ) : '';
}

/**
 * Mint the signed confirm link, landing on the event page.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return string
 */
function ec_users_guest_attendance_confirm_url( int $user_id, int $event_id, int $blog_id ): string {
	$base = ec_users_guest_attendance_event_url( $event_id, $blog_id );
	if ( '' === $base ) {
		$base = home_url( '/' );
	}

	return add_query_arg(
		array(
			EC_USERS_GUEST_ATTENDANCE_QUERY_VAR => 1,
			'token'                             => extrachill_sign(
				EC_USERS_GUEST_ATTENDANCE_PURPOSE,
				array(
					'user_id'  => $user_id,
					'event_id' => $event_id,
					'blog_id'  => $blog_id,
				),
				EC_USERS_GUEST_ATTENDANCE_CONFIRM_TTL
			),
		),
		$base
	);
}

/**
 * Verify a confirm token. Changes nothing.
 *
 * @param string $token Signed confirm token.
 * @return array{user_id:int,event_id:int,blog_id:int}|WP_Error
 */
function ec_users_verify_guest_attendance_confirm( string $token ) {
	$invalid = new WP_Error( 'invalid_guest_attendance_confirm', __( 'This confirmation link is invalid or expired.', 'extrachill-users' ), array( 'status' => 403 ) );
	$claims  = extrachill_verify( EC_USERS_GUEST_ATTENDANCE_PURPOSE, $token );
	if ( null === $claims ) {
		return $invalid;
	}

	$user_id  = $claims['user_id'] ?? 0;
	$event_id = $claims['event_id'] ?? 0;
	$blog_id  = $claims['blog_id'] ?? 0;
	if ( ! is_int( $user_id ) || ! is_int( $event_id ) || ! is_int( $blog_id ) || $user_id <= 0 || $event_id <= 0 || $blog_id <= 0 || ! get_userdata( $user_id ) ) {
		return $invalid;
	}

	return compact( 'user_id', 'event_id', 'blog_id' );
}

/**
 * Confirm a pending guest mark and finalize any deferred registration.
 *
 * Only a mark still pending on the account is confirmed, so a replayed link
 * cannot re-add a show the member later removed.
 *
 * @param string $token Signed confirm token.
 * @return array{user_id:int,event_id:int,blog_id:int,confirmed:bool,claim_url:string}|WP_Error
 */
function ec_users_confirm_guest_attendance( string $token ) {
	$verified = ec_users_verify_guest_attendance_confirm( $token );
	if ( is_wp_error( $verified ) ) {
		return $verified;
	}

	$user_id  = $verified['user_id'];
	$event_id = $verified['event_id'];
	$blog_id  = $verified['blog_id'];
	$result   = $verified + array(
		'confirmed' => false,
		'claim_url' => '',
	);

	if ( ec_users_has_pending_attendance_mark( $user_id, $event_id, $blog_id ) ) {
		$marked = ec_users_mark_event( $user_id, $event_id, $blog_id );
		if ( is_wp_error( $marked ) ) {
			return new WP_Error( 'guest_attendance_failed', __( 'Your attendance could not be saved. Open the link from your email again to retry.', 'extrachill-users' ), array( 'status' => 500 ) );
		}
		ec_users_clear_pending_attendance_mark( $user_id, $event_id, $blog_id );

		$result['confirmed'] = true;
		ec_users_emit_attendance_event(
			'EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED',
			array(
				'user_id'    => $user_id,
				'event_id'   => $event_id,
				'blog_id'    => $blog_id,
				'timing'     => ec_users_get_event_timing( $event_id, $blog_id ),
				'first_mark' => true === $marked && 1 === ec_users_get_user_event_count( $user_id ),
			)
		);
	} elseif ( ! ec_users_is_event_marked( $user_id, $event_id, $blog_id ) ) {
		return new WP_Error( 'invalid_guest_attendance_confirm', __( 'This confirmation link is invalid or expired.', 'extrachill-users' ), array( 'status' => 403 ) );
	}

	ec_users_complete_email_registration( $user_id );

	// The signed link proves the inbox: offer the separate set-password step.
	if ( ec_users_is_account_unclaimed( $user_id ) ) {
		$user = get_userdata( $user_id );
		if ( $user instanceof WP_User ) {
			$result['claim_url'] = ec_users_build_account_claim_url( $user );
		}
	}

	return $result;
}

/**
 * Build the confirmation email body.
 *
 * @param array  $details   Event details.
 * @param string $claim_url Optional set-password link for an unclaimed account.
 * @return string
 */
function ec_users_render_guest_attendance_email_body( array $details, string $claim_url = '' ): string {
	$html  = ec_users_render_show_email_details( $details, true );
	$html .= '<p>' . esc_html__( 'Count yourself in to save the show. If this wasn’t you, you can ignore this email.', 'extrachill-users' ) . '</p>';

	if ( '' !== $claim_url ) {
		$html .= '<hr><p>' . esc_html__( 'We made you an Extra Chill account with this email. Set a password any time to keep track of your shows:', 'extrachill-users' ) . '</p>';
		$html .= '<p><a href="' . esc_url( $claim_url ) . '">' . esc_html__( 'Set your password', 'extrachill-users' ) . '</a></p>';
	}

	return $html;
}

/**
 * Queue the one confirmation email.
 *
 * @param int    $user_id   User ID.
 * @param string $email     Recipient.
 * @param int    $event_id  Event post ID.
 * @param int    $blog_id   Events blog ID.
 * @param string $claim_url Optional set-password link.
 * @return bool Whether the send was queued.
 */
function ec_users_send_guest_attendance_confirm_email( int $user_id, string $email, int $event_id, int $blog_id, string $claim_url = '' ): bool {
	$details     = ec_users_reminder_event_details( $event_id, $blog_id ) ?? array();
	$title       = $details['title'] ?? ec_users_guest_attendance_event_title( $event_id, $blog_id );
	$confirm_url = ec_users_guest_attendance_confirm_url( $user_id, $event_id, $blog_id );
	$result      = ec_send_email_queued(
		array(
			'to'        => $email,
			/* translators: %s: Event title. */
			'subject'   => sprintf( __( 'You\'re going to %s', 'extrachill-users' ), $title ),
			'from_name' => 'Extra Chill',
			'template'  => 'extrachill/branded',
			'context'   => array(
				'body_html' => ec_users_render_guest_attendance_email_body( $details, $claim_url ),
				'cta_url'   => $confirm_url,
				'cta_label' => __( 'Count me in', 'extrachill-users' ),
			),
		)
	);

	$queued = true === ( $result['success'] ?? false );
	if ( ! $queued ) {
		do_action(
			'datamachine_log',
			'error',
			'Guest attendance confirmation email was not queued',
			array(
				'user_id'    => $user_id,
				'error_code' => (string) ( $result['error_code'] ?? '' ),
			)
		);
	}

	return $queued;
}

/**
 * Decide what a confirm link request shows, confirming only on POST.
 *
 * @param string $token   Signed confirm token.
 * @param bool   $is_post Whether the request is the button's POST.
 * @return array{title:string,message:string,action_html:string}
 */
function ec_users_guest_attendance_confirm_page( string $token, bool $is_post ): array {
	$page = array(
		'title'       => __( 'Confirmation link invalid', 'extrachill-users' ),
		'message'     => __( 'This link is invalid or has expired. Tap Going on the show page to get a new one.', 'extrachill-users' ),
		'action_html' => '',
	);

	$verified = ec_users_verify_guest_attendance_confirm( $token );
	if ( is_wp_error( $verified ) ) {
		return $page;
	}

	$title = ec_users_guest_attendance_event_title( $verified['event_id'], $verified['blog_id'] );
	if ( ! $is_post ) {
		$form  = '<form method="post" action="">';
		$form .= '<input type="hidden" name="' . esc_attr( EC_USERS_GUEST_ATTENDANCE_QUERY_VAR ) . '" value="1">';
		$form .= '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
		$form .= '<button type="submit" class="button-1">' . esc_html__( 'Yes, confirm', 'extrachill-users' ) . '</button></form>';

		return array(
			/* translators: %s: Event title. */
			'title'       => sprintf( __( 'Confirm you\'re going to %s?', 'extrachill-users' ), $title ),
			'message'     => __( 'This saves the show to your Extra Chill account.', 'extrachill-users' ),
			'action_html' => $form,
		);
	}

	$result = ec_users_confirm_guest_attendance( $token );
	if ( is_wp_error( $result ) ) {
		return array(
			'title'       => __( 'Something went wrong', 'extrachill-users' ),
			'message'     => $result->get_error_message(),
			'action_html' => '',
		);
	}

	$event_url = ec_users_guest_attendance_event_url( $result['event_id'], $result['blog_id'] );
	$actions   = '';
	if ( '' !== $result['claim_url'] ) {
		$actions .= '<a class="button-1" href="' . esc_url( $result['claim_url'] ) . '">' . esc_html__( 'Set your password', 'extrachill-users' ) . '</a> ';
	}
	if ( '' !== $event_url ) {
		$actions .= '<a class="button-2" href="' . esc_url( $event_url ) . '">' . esc_html__( 'Back to the show', 'extrachill-users' ) . '</a>';
	}

	return array(
		'title'       => __( 'You\'re confirmed', 'extrachill-users' ),
		'message'     => '' !== $result['claim_url']
			? __( 'The show is saved. Set a password to finish claiming your account.', 'extrachill-users' )
			: __( 'The show is saved to your account.', 'extrachill-users' ),
		'action_html' => $actions,
	);
}

/**
 * Handle a confirm link: GET shows one button (link scanners never confirm
 * anything), POST confirms.
 *
 * @hook template_redirect
 */
function ec_users_handle_guest_attendance_confirm(): void {
	// phpcs:disable WordPress.Security.NonceVerification -- The signed token is the authorization; there is no session to bind a nonce to.
	$is_post = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' );
	$source  = $is_post ? $_POST : $_GET;
	if ( empty( $source[ EC_USERS_GUEST_ATTENDANCE_QUERY_VAR ] ) ) {
		return;
	}
	$token = isset( $source['token'] ) && is_string( $source['token'] ) ? sanitize_text_field( wp_unslash( $source['token'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification

	$page = ec_users_guest_attendance_confirm_page( $token, $is_post );
	ec_notifications_render_unsubscribe_page( $page['title'], $page['message'], $page['action_html'] );
}
add_action( 'template_redirect', 'ec_users_handle_guest_attendance_confirm', 1 );

<?php
/**
 * RSVP Pass Service
 *
 * Reacts to extrachill-users' attendance hooks to issue, reactivate, and
 * revoke RSVP perk passes. Attendance itself (the mark/unmark) stays owned
 * by extrachill-users (ec_users_mark_event() / ec_users_unmark_event(),
 * inc/concert-tracking/service.php); this file only listens.
 *
 * @package ExtraChillEvents
 * @since 0.69.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Issue (or idempotently return, or reactivate) a pass when a user newly
 * marks Going on a perk-enabled event.
 *
 * Fires only on the genuine unmarked -> marked transition — see
 * ec_users_mark_event()'s own docblock ("not on no-op re-marks") — so a
 * double-click that the attendance table already treats as a no-op never
 * reaches this listener at all. What remains idempotent here is the reverse
 * direction: unmark -> mark -> unmark -> mark, which reactivates the same
 * row with a fresh code rather than creating a duplicate.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Blog ID the event lives on.
 */
function extrachill_events_rsvp_pass_on_marked( int $user_id, int $event_id, int $blog_id ): void {
	// extrachill-users fires this network-wide for any Events-blog target;
	// the pass table only exists on this site, so only act when the event
	// actually lives here.
	if ( (int) get_current_blog_id() !== $blog_id ) {
		return;
	}

	if ( ! function_exists( 'extrachill_events_perk_enabled' ) || ! extrachill_events_perk_enabled( $event_id ) ) {
		return;
	}

	if ( ! extrachill_events_rsvp_pass_may_issue( $event_id, $user_id ) ) {
		return;
	}

	$pass = extrachill_events_issue_rsvp_pass( $event_id, $user_id );
	if ( ! $pass ) {
		return;
	}

	extrachill_events_send_rsvp_pass_email( $event_id, $user_id, $pass );
}
add_action( 'ec_users_event_marked', 'extrachill_events_rsvp_pass_on_marked', 10, 3 );

/**
 * Request-scoped guest list authorization (extrachill#433).
 *
 * A password-gated event issues passes only to a claim that carried the
 * right password. The claim path (guest RSVP or the logged-in claim) checks
 * the password, then flags the (event, user) pair here before marking Going,
 * so the ec_users_event_marked listener, which only receives IDs, knows
 * this mark is allowed to issue. A bare Going click never sets it.
 *
 * @param int       $event_id   Event post ID.
 * @param int       $user_id    User ID.
 * @param bool|null $authorized True to grant, false to clear, null to read.
 * @return bool Whether the pair is currently authorized.
 */
function extrachill_events_rsvp_guest_list_authorization( int $event_id, int $user_id, ?bool $authorized = null ): bool {
	static $granted = array();

	$key = $event_id . ':' . $user_id;
	if ( true === $authorized ) {
		$granted[ $key ] = true;
	} elseif ( false === $authorized ) {
		unset( $granted[ $key ] );
	}

	return isset( $granted[ $key ] );
}

/**
 * Whether a pass may be issued to this user right now.
 *
 * Open (going mode) perks always may. Curated lists (password and host_list
 * modes) only may inside an authorized claim (see extrachill_events_rsvp_guest_list_authorization()).
 * Capacity is enforced separately, atomically, by the table.
 *
 * @param int $event_id Event post ID.
 * @param int $user_id  User ID.
 * @return bool
 */
function extrachill_events_rsvp_pass_may_issue( int $event_id, int $user_id ): bool {
	if ( ! class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) {
		return false;
	}

	// Curated lists (password or host_list mode, extrachill#1246): Going
	// alone grants nothing; only an authorized claim issues.
	if ( function_exists( 'extrachill_events_guest_list_is_gated' ) && extrachill_events_guest_list_is_gated( $event_id ) ) {
		return extrachill_events_rsvp_guest_list_authorization( $event_id, $user_id );
	}

	return true;
}

/**
 * Issue (or return) a pass, honoring the event's guest list capacity.
 *
 * The single issuance entry point for every path (mark listener, backfill,
 * guest re-send, logged-in claim). Purges the event page cache after a new
 * pass on a capped list so logged-out visitors see current spots left.
 *
 * @param int $event_id Event post ID.
 * @param int $user_id  User ID.
 * @return array|null Active pass row, or null when the list is full.
 */
function extrachill_events_issue_rsvp_pass( int $event_id, int $user_id ): ?array {
	if ( ! class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) {
		return null;
	}

	$capacity = function_exists( 'extrachill_events_get_perk_capacity' ) ? extrachill_events_get_perk_capacity( $event_id ) : 0;
	$before   = \ExtraChillEvents\Core\RsvpPassesTable::find_for_user_event( $event_id, $user_id );
	$pass     = \ExtraChillEvents\Core\RsvpPassesTable::issue_or_reactivate( $event_id, $user_id, $capacity );

	$newly_issued = $pass && ( ! $before || \ExtraChillEvents\Core\RsvpPassesTable::STATUS_ACTIVE !== $before['status'] );
	if ( $newly_issued && $capacity > 0 && function_exists( 'extrachill_cache_purge_post' ) ) {
		extrachill_cache_purge_post( $event_id );
	}

	return $pass;
}

/**
 * Issue passes to everyone already marked Going when a perk is turned on.
 *
 * Passes were only issued on the unmarked -> marked transition, so turning
 * a perk on after people had RSVP'd left every existing attendee without a
 * pass, email, or door-list entry (#920). This fills that gap using the same
 * issue + email path as a fresh mark.
 *
 * Idempotent: attendees who already hold an active or redeemed pass are
 * skipped, so they get no second email and their code is never touched.
 * A revoked pass for someone who is Going again is reactivated with a fresh
 * code, the same as re-marking.
 *
 * @param int $event_id Event post ID on the current blog.
 * @return int Number of passes issued or reactivated.
 */
function extrachill_events_backfill_rsvp_passes( int $event_id ): int {
	if ( ! function_exists( 'extrachill_events_perk_enabled' ) || ! extrachill_events_perk_enabled( $event_id ) ) {
		return 0;
	}

	if ( ! function_exists( 'ec_users_get_event_attendees_full' ) || ! class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) {
		return 0;
	}

	// A curated guest list (password or host_list mode) is filled one
	// person at a time; being marked Going beforehand doesn't grant a spot.
	if ( function_exists( 'extrachill_events_guest_list_is_gated' ) && extrachill_events_guest_list_is_gated( $event_id ) ) {
		return 0;
	}

	$limit     = defined( 'EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MAX' ) ? (int) EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MAX : 1000;
	$attendees = ec_users_get_event_attendees_full( $event_id, (int) get_current_blog_id(), $limit );

	$issued = 0;
	foreach ( (array) $attendees as $attendee ) {
		$user_id = (int) $attendee['user_id'];
		if ( $user_id <= 0 ) {
			continue;
		}

		$existing = \ExtraChillEvents\Core\RsvpPassesTable::find_for_user_event( $event_id, $user_id );
		if ( $existing && \ExtraChillEvents\Core\RsvpPassesTable::STATUS_REVOKED !== $existing['status'] ) {
			continue;
		}

		$pass = extrachill_events_issue_rsvp_pass( $event_id, $user_id );
		if ( ! $pass ) {
			continue;
		}

		extrachill_events_send_rsvp_pass_email( $event_id, $user_id, $pass );
		++$issued;
	}

	return $issued;
}

/**
 * Backfill passes when the perk-enabled meta is written with a truthy value.
 *
 * Both write paths (the extrachill/set-event-perk ability and the admin meta
 * box) go through update_post_meta(), so this one meta hook covers both. A
 * disabled perk has no meta row, so enabling it fires `added_post_meta`.
 * Re-saving an enabled perk writes the same value, which core treats as a
 * no-op that fires no hook. `updated_post_meta` is handled too for any other
 * truthy write, and the backfill is idempotent either way.
 *
 * @param int    $meta_id    Meta ID.
 * @param int    $object_id  Post ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value Meta value.
 */
function extrachill_events_rsvp_perk_meta_written( $meta_id, $object_id, $meta_key, $meta_value ): void {
	unset( $meta_id );

	if ( ! defined( 'EXTRACHILL_EVENTS_PERK_ENABLED_META' ) || EXTRACHILL_EVENTS_PERK_ENABLED_META !== $meta_key || ! $meta_value ) {
		return;
	}

	extrachill_events_backfill_rsvp_passes( (int) $object_id );
}
add_action( 'added_post_meta', 'extrachill_events_rsvp_perk_meta_written', 10, 4 );
add_action( 'updated_post_meta', 'extrachill_events_rsvp_perk_meta_written', 10, 4 );

/**
 * Revoke a pass when a user unmarks Going.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Blog ID the event lives on.
 */
function extrachill_events_rsvp_pass_on_unmarked( int $user_id, int $event_id, int $blog_id ): void {
	if ( (int) get_current_blog_id() !== $blog_id ) {
		return;
	}

	if ( ! class_exists( '\\ExtraChillEvents\\Core\\RsvpPassesTable' ) ) {
		return;
	}

	\ExtraChillEvents\Core\RsvpPassesTable::revoke( $event_id, $user_id );
}
add_action( 'ec_users_event_unmarked', 'extrachill_events_rsvp_pass_on_unmarked', 10, 3 );

/**
 * Email the attendee their pass.
 *
 * Queued (`ec_send_email_queued()`), not synchronous: this listener runs
 * inline inside the `extrachill/toggle-event-mark` REST request, and a
 * blocking mail send would slow down the attendee's click. Failures are
 * non-fatal — the on-screen pass (inc/core/rsvp-pass-integration.php) and
 * the door list are always the authoritative displays; email is a
 * convenience delivery channel.
 *
 * @param int   $event_id Event post ID.
 * @param int   $user_id  Attendee user ID.
 * @param array $pass     Pass row from RsvpPassesTable.
 */
function extrachill_events_send_rsvp_pass_email( int $event_id, int $user_id, array $pass ): void {
	if ( ! function_exists( 'ec_send_email_queued' ) ) {
		return;
	}

	$user = get_userdata( $user_id );
	if ( ! $user || ! is_email( $user->user_email ) ) {
		return;
	}

	$post = get_post( $event_id );
	if ( ! $post ) {
		return;
	}

	$perk_text = function_exists( 'extrachill_events_get_perk_text' ) ? extrachill_events_get_perk_text( $event_id ) : '';
	$claim_url = function_exists( 'extrachill_events_rsvp_claim_url_handoff' ) ? extrachill_events_rsvp_claim_url_handoff( $user_id ) : '';
	$body      = extrachill_events_render_rsvp_pass_email_body( $post, $perk_text, (string) $pass['code'], $claim_url );

	// ec_send_email_queued() already sends as the system (extrachill-network#318);
	// callers must not wrap it in their own PermissionHelper context.
	$result = ec_send_email_queued(
		array(
			'to'        => $user->user_email,
			/* translators: %s: Event title. */
			'subject'   => sprintf( __( 'Your RSVP pass for %s', 'extrachill-events' ), extrachill_events_rsvp_pass_event_title( $post ) ),
			'from_name' => 'Extra Chill Events',
			'template'  => 'extrachill/branded',
			'context'   => array(
				'recipient_name' => $user->display_name,
				'body_html'      => $body,
				'cta_url'        => (string) get_permalink( $post ),
				'cta_label'      => __( 'View Event', 'extrachill-events' ),
			),
		)
	);

	if ( ! extrachill_events_rsvp_pass_email_queued( $result ) ) {
		// A refused send used to vanish silently (#897). The pass itself is
		// still issued and shown on screen and at the door, so this stays
		// non-fatal, but it must be visible. No recipient address in the log.
		do_action(
			'datamachine_log',
			'error',
			'RSVP pass email was not queued',
			array(
				'event_id'   => $event_id,
				'user_id'    => $user_id,
				'error_code' => (string) ( $result['error_code'] ?? '' ),
				'error'      => (string) ( $result['error'] ?? '' ),
			)
		);
	}
}

/**
 * Queue branded mail for one guest-list pass or a recovered set of passes.
 *
 * @param string $email Recipient.
 * @param string $subject Message subject.
 * @param array  $context Branded template context.
 * @return array Mail queue result.
 */
function extrachill_events_queue_guest_pass_email( string $email, string $subject, array $context ): array {
	return ec_send_email_queued(
		array(
			'to'        => $email,
			'subject'   => $subject,
			'from_name' => 'Extra Chill Events',
			'template'  => 'extrachill/branded',
			'context'   => $context,
		)
	);
}

/**
 * Whether a queued-send result reports success.
 *
 * `ec_send_email_queued()` normalizes to `[ 'success' => bool, ... ]`; anything
 * else (a WP_Error from an older wrapper, null, a non-array) is a failure.
 *
 * @param mixed $result Result from ec_send_email_queued().
 * @return bool
 */
function extrachill_events_rsvp_pass_email_queued( $result ): bool {
	return is_array( $result ) && true === ( $result['success'] ?? false );
}

/**
 * Event title as plain text for the pass email.
 *
 * `post_title` is stored with HTML entities (e.g. `Extra Chill &amp; WordPress`).
 * Used raw, the subject line showed a literal `&amp;` and the body, which
 * escapes again, showed `&amp;amp;`. Decode once here; callers escape for
 * their own output context.
 *
 * @param WP_Post $post Event post.
 * @return string
 */
function extrachill_events_rsvp_pass_event_title( $post ): string {
	return html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

/**
 * Build the pass email body HTML.
 *
 * The QR (slice 2) is a normal remote `<img>` pointing at this plugin's own
 * QR endpoint (inc/core/rsvp-pass-qr.php), not a base64 data URI — Gmail's
 * webmail strips `data:` image sources, so a normal hosted URL is the
 * reliable choice for a transactional email. Rendering degrades cleanly if
 * the endpoint is unavailable (see extrachill_events_rsvp_pass_qr_url()'s
 * own guards): the image simply fails to load and the plaintext code below
 * it remains fully usable on its own.
 *
 * @param WP_Post $post      Event post.
 * @param string  $perk_text Attendee-facing perk description.
 * @param string  $code      Pass code, as issued.
 * @param string  $claim_url Optional set-password link for an unclaimed
 *                           account created by a guest RSVP.
 * @return string
 */
function extrachill_events_render_rsvp_pass_email_body( $post, string $perk_text, string $code, string $claim_url = '' ): string {
	/* translators: %s: Event title. */
	$html = '<p>' . sprintf( esc_html__( "You're going to %s.", 'extrachill-events' ), esc_html( extrachill_events_rsvp_pass_event_title( $post ) ) ) . '</p>';

	if ( '' !== $perk_text ) {
		$html .= '<p><strong>' . esc_html( $perk_text ) . '</strong></p>';
	}

	// Same artwork the on-screen pass shows (custom pass image, else poster),
	// so the emailed pass matches what the guest sees on the event page.
	$art_url = function_exists( 'extrachill_events_get_pass_image_url' ) ? extrachill_events_get_pass_image_url( (int) $post->ID, 'medium_large' ) : '';
	if ( '' !== $art_url ) {
		$art_alt = function_exists( 'extrachill_events_get_pass_image_alt' ) ? extrachill_events_get_pass_image_alt( (int) $post->ID ) : '';
		$html   .= '<p><img src="' . esc_url( $art_url ) . '" width="320" style="max-width:100%;height:auto;" alt="' . esc_attr( $art_alt ) . '"></p>';
	}

	$html .= '<p>' . esc_html__( 'Show this pass at check-in:', 'extrachill-events' ) . '</p>';
	$html .= '<p style="font-size:20px;font-weight:bold;letter-spacing:2px;">' . esc_html( $code ) . '</p>';

	if ( function_exists( 'extrachill_events_rsvp_pass_qr_url' ) ) {
		$qr_url = extrachill_events_rsvp_pass_qr_url( $code );
		$html  .= '<p><img src="' . esc_url( $qr_url ) . '" width="200" height="200" alt="' . esc_attr__( 'QR code for this pass', 'extrachill-events' ) . '"></p>';
	}

	if ( '' !== $claim_url ) {
		$html .= '<hr><p>' . esc_html__( 'We made you an Extra Chill account with this email so your RSVP is saved.', 'extrachill-events' ) . '</p>';
		$html .= '<p>' . sprintf(
			/* translators: %s: set-password link. */
			esc_html__( 'Set your password to manage your RSVP and join the community: %s', 'extrachill-events' ),
			'<a href="' . esc_url( $claim_url ) . '">' . esc_html__( 'Set my password', 'extrachill-events' ) . '</a>'
		) . '</p>';
		$html .= '<p>' . esc_html__( "Didn't RSVP? You can ignore this email.", 'extrachill-events' ) . '</p>';
	}

	return $html;
}

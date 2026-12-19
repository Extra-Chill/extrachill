<?php
/**
 * Post-show "How was it?" email with a one-tap private rating
 * (Extra-Chill/extrachill#2705).
 *
 * When a confirmed attendance mark is made while the show is still upcoming
 * or ongoing, one Action Scheduler action is queued for ~10:00 (events-site
 * time) the morning after the show ends. The callback sends a producer-owned
 * email with five star links. Each link carries a signed, expiring token for
 * user + event + rating and lands on a scanner-safe page: GET only shows the
 * chosen stars and a "Save rating" button; the button's POST saves through
 * ec_users_set_show_rating(). The page stands on its own (stars, a private
 * saved line, the set-password link for unclaimed accounts) and only links to
 * My Shows as a small secondary link.
 *
 * Nobody else gets the email: pending guest marks have no tracking row and
 * fire no `ec_users_event_marked`, marks made after the show are past at mark
 * time, and the concert-history importer turns scheduling off for its batch.
 * Unmarking cancels the pending action.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

/** Action Scheduler hook for a queued post-show rating email. */
const EC_USERS_SHOW_RATING_PROMPT_ACTION = 'ec_users_send_show_rating_prompt';

/** Action Scheduler group for post-show rating emails. */
const EC_USERS_SHOW_RATING_PROMPT_GROUP = 'ec-users-show-rating-prompts';

/** Notification type for the post-show rating prompt. */
const EC_USERS_SHOW_RATING_PROMPT_TYPE = 'show_rating_prompt';

/** Stable notification producer for post-show rating prompts. */
const EC_USERS_SHOW_RATING_PROMPT_PRODUCER = 'extrachill-users.concert.show-rating-prompt';

/** Local hour (events-site timezone) the email goes out. */
const EC_USERS_SHOW_RATING_PROMPT_HOUR = 10;

/**
 * Minimum gap between the show ending and the email, in seconds. A show that
 * ends after midnight still gets that same morning's 10:00 slot; anything
 * closer than this rolls to the next day.
 */
const EC_USERS_SHOW_RATING_PROMPT_MIN_GAP = 14400;

/** Bounded retries for email admission. */
const EC_USERS_SHOW_RATING_PROMPT_MAX_RETRIES = 3;
const EC_USERS_SHOW_RATING_PROMPT_RETRY_DELAY = 600;

/** Rating link lifetime: 14 days, as a literal. */
const EC_USERS_SHOW_RATING_TOKEN_TTL = 1209600;

/** Signed-token purpose for rating links. */
const EC_USERS_SHOW_RATING_PURPOSE = 'users.show_rating';

/** Query var that marks a rating link request. */
const EC_USERS_SHOW_RATING_QUERY_VAR = 'ec_show_rating';

add_action( 'ec_users_event_marked', 'ec_users_maybe_schedule_show_rating_prompt', 20, 3 );
add_action( 'ec_users_event_unmarked', 'ec_users_cancel_show_rating_prompt', 20, 3 );
add_action( EC_USERS_SHOW_RATING_PROMPT_ACTION, 'ec_users_deliver_show_rating_prompt', 10, 4 );
add_action( 'template_redirect', 'ec_users_handle_show_rating_page', 1 );

/**
 * Stable scheduler identity shared by deliveries and cancellations.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return array
 */
function ec_users_show_rating_prompt_args( int $user_id, int $event_id, int $blog_id ): array {
	return array(
		'user_id'  => $user_id,
		'event_id' => $event_id,
		'blog_id'  => $blog_id,
	);
}

/**
 * Read the event's start/end window as Unix timestamps.
 *
 * Dates are stored in the events site's local time, so they are parsed in
 * that site's timezone.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return array{end:int,timezone:DateTimeZone}|null
 */
function ec_users_show_rating_event_end( int $event_id, int $blog_id ): ?array {
	global $wpdb;

	$prefix = $wpdb->get_blog_prefix( $blog_id ? $blog_id : get_current_blog_id() );
	$row    = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT start_datetime, end_datetime FROM {$prefix}datamachine_event_dates WHERE post_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->get_blog_prefix.
			$event_id
		)
	);
	if ( ! $row || empty( $row->start_datetime ) || '0000-00-00 00:00:00' === $row->start_datetime ) {
		return null;
	}

	$end      = ! empty( $row->end_datetime ) && '0000-00-00 00:00:00' !== $row->end_datetime ? (string) $row->end_datetime : (string) $row->start_datetime;
	$switched = $blog_id && get_current_blog_id() !== $blog_id;
	if ( $switched ) {
		switch_to_blog( $blog_id );
	}
	try {
		$timezone = wp_timezone();
		return array(
			'end'      => ( new DateTimeImmutable( $end, $timezone ) )->getTimestamp(),
			'timezone' => $timezone,
		);
	} catch ( Exception $e ) {
		return null;
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * When the rating email should go out: 10:00 local the morning after the show.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return int|null Unix timestamp, or null when the show has no usable date.
 */
function ec_users_show_rating_prompt_fire_at( int $event_id, int $blog_id ): ?int {
	$window = ec_users_show_rating_event_end( $event_id, $blog_id );
	if ( null === $window ) {
		return null;
	}

	$end     = $window['end'];
	$morning = ( new DateTimeImmutable( '@' . $end ) )
		->setTimezone( $window['timezone'] )
		->setTime( EC_USERS_SHOW_RATING_PROMPT_HOUR, 0 );
	if ( $morning->getTimestamp() < $end + EC_USERS_SHOW_RATING_PROMPT_MIN_GAP ) {
		$morning = $morning->modify( '+1 day' );
	}

	return $morning->getTimestamp();
}

/**
 * Queue the post-show rating email for a fresh, confirmed mark.
 *
 * Only marks made while the show is upcoming or ongoing qualify. Imports
 * switch this off through `extrachill_users_schedule_show_rating_prompt`.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return int|null Scheduled action ID, or null when not scheduled.
 */
function ec_users_maybe_schedule_show_rating_prompt( int $user_id, int $event_id, int $blog_id ): ?int {
	if ( ! function_exists( 'as_schedule_single_action' ) || $user_id <= 0 || $event_id <= 0 ) {
		return null;
	}

	/**
	 * Filters whether a new mark may queue the post-show rating email.
	 *
	 * @param bool $schedule Default true.
	 * @param int  $user_id  User ID.
	 * @param int  $event_id Event post ID.
	 * @param int  $blog_id  Events blog ID.
	 */
	if ( ! apply_filters( 'extrachill_users_schedule_show_rating_prompt', true, $user_id, $event_id, $blog_id ) ) {
		return null;
	}

	if ( ! ec_users_notification_emails_enabled( $user_id ) || 'past' === ec_users_reminder_event_timing( $event_id, $blog_id ) ) {
		return null;
	}

	$fire_at = ec_users_show_rating_prompt_fire_at( $event_id, $blog_id );
	if ( null === $fire_at || $fire_at <= time() ) {
		return null;
	}

	ec_users_cancel_show_rating_prompt( $user_id, $event_id, $blog_id );

	$action_id = as_schedule_single_action(
		$fire_at,
		EC_USERS_SHOW_RATING_PROMPT_ACTION,
		ec_users_show_rating_prompt_args( $user_id, $event_id, $blog_id ),
		EC_USERS_SHOW_RATING_PROMPT_GROUP,
		true
	);

	return $action_id ? (int) $action_id : null;
}

/**
 * Cancel any pending rating email (and its retries) for a user + event.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 */
function ec_users_cancel_show_rating_prompt( int $user_id, int $event_id, int $blog_id ): void {
	if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
		return;
	}

	$args = ec_users_show_rating_prompt_args( $user_id, $event_id, $blog_id );
	for ( $attempt = 0; $attempt <= EC_USERS_SHOW_RATING_PROMPT_MAX_RETRIES; ++$attempt ) {
		as_unschedule_all_actions(
			EC_USERS_SHOW_RATING_PROMPT_ACTION,
			$attempt ? $args + array( 'attempt' => $attempt ) : $args,
			EC_USERS_SHOW_RATING_PROMPT_GROUP
		);
	}
}

/**
 * The tracking row behind a mark: when it was made and any rating.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @return array{created_ts:int,rating:int}|null
 */
function ec_users_show_rating_mark_row( int $user_id, int $event_id, int $blog_id ): ?array {
	global $wpdb;

	$table = extrachill_users_concert_tracking_table_name();
	$row   = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT created_at, rating FROM {$table} WHERE user_id = %d AND event_id = %d AND blog_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
			$user_id,
			$event_id,
			$blog_id
		)
	);
	if ( ! $row ) {
		return null;
	}

	$created = strtotime( (string) $row->created_at . ' UTC' );

	return array(
		'created_ts' => false === $created ? 0 : $created,
		'rating'     => (int) $row->rating,
	);
}

/**
 * The events-site My Shows page.
 *
 * @return string
 */
function ec_users_show_rating_my_shows_url(): string {
	$events_blog_id = ec_users_get_events_blog_id();

	return $events_blog_id > 0 ? (string) get_home_url( $events_blog_id, '/my-shows/' ) : home_url( '/my-shows/' );
}

/**
 * Deliver one post-show rating email.
 *
 * Action Scheduler callback. Re-checks that the mark still exists, was made
 * before the show ended, is unrated, and that the user still wants email.
 * The notification receipt makes it at most one per user per event.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @param int $attempt  Retry attempt, zero for first delivery.
 */
function ec_users_deliver_show_rating_prompt( $user_id, $event_id, $blog_id, $attempt = 0 ): void {
	$user_id  = (int) $user_id;
	$event_id = (int) $event_id;
	$blog_id  = (int) $blog_id;
	$attempt  = (int) $attempt;
	if ( $user_id <= 0 || $event_id <= 0 || $blog_id <= 0 || ! function_exists( 'ec_send_email_queued' ) ) {
		return;
	}

	$mark   = ec_users_show_rating_mark_row( $user_id, $event_id, $blog_id );
	$window = ec_users_show_rating_event_end( $event_id, $blog_id );
	if ( null === $mark || null === $window || $mark['rating'] > 0 || $mark['created_ts'] > $window['end'] ) {
		return;
	}

	if ( 'past' !== ec_users_reminder_event_timing( $event_id, $blog_id ) || ! ec_users_notification_emails_enabled( $user_id ) ) {
		return;
	}

	$user    = get_userdata( $user_id );
	$details = ec_users_reminder_event_details( $event_id, $blog_id );
	if ( ! $user instanceof WP_User || ! is_email( $user->user_email ) || null === $details || '' === $details['permalink'] ) {
		return;
	}

	/* translators: %s: Event title. */
	$subject  = sprintf( __( 'How was %s?', 'extrachill-users' ), $details['title'] );
	$key      = sprintf( 'user:%d:event:%d:blog:%d', $user_id, $event_id, $blog_id );
	$delivery = ec_users_notify_with_receipts(
		$user_id,
		array(
			'actor_id'            => $user_id,
			'type'                => EC_USERS_SHOW_RATING_PROMPT_TYPE,
			'title'               => $subject,
			'link'                => ec_users_show_rating_my_shows_url(),
			'item_id'             => $event_id,
			'producer'            => EC_USERS_SHOW_RATING_PROMPT_PRODUCER,
			'idempotency_key'     => $key,
			'producer_owns_email' => true,
		)
	);

	$receipt         = $delivery['recipients'][ $user_id ] ?? array();
	$notification_id = (int) ( $receipt['notification_id'] ?? 0 );
	if ( 'inserted' !== ( $receipt['status'] ?? '' ) || $notification_id <= 0 ) {
		return;
	}

	try {
		$result = ec_send_email_queued(
			array(
				'to'        => $user->user_email,
				'subject'   => $subject,
				'from_name' => 'Extra Chill',
				'template'  => 'extrachill/branded',
				'context'   => array(
					'subject_html' => esc_html( $subject ),
					'preheader'    => __( 'Tap a star. Only you see it.', 'extrachill-users' ),
					'body_html'    => ec_users_render_show_rating_email_body( $user, $event_id, $blog_id ) . ec_notifications_email_unsubscribe_footer_html( $user_id ),
				),
			)
		);
	} catch ( Throwable $exception ) {
		$result = array();
	}

	if ( ! empty( $result['success'] ) ) {
		ec_users_emit_attendance_event(
			'EC_ANALYTICS_EVENT_SHOW_RATING_PROMPTED',
			ec_users_show_rating_prompt_args( $user_id, $event_id, $blog_id )
		);
		return;
	}

	do_action( 'datamachine_log', 'error', 'Show rating email was not queued', array( 'event_id' => $event_id ) );
	$can_retry = $attempt < EC_USERS_SHOW_RATING_PROMPT_MAX_RETRIES && function_exists( 'as_schedule_single_action' );
	if ( ! $can_retry || ! ec_users_release_notification_receipt( $notification_id, $user_id, EC_USERS_SHOW_RATING_PROMPT_PRODUCER, $key ) ) {
		return;
	}

	as_schedule_single_action(
		time() + EC_USERS_SHOW_RATING_PROMPT_RETRY_DELAY,
		EC_USERS_SHOW_RATING_PROMPT_ACTION,
		ec_users_show_rating_prompt_args( $user_id, $event_id, $blog_id ) + array( 'attempt' => $attempt + 1 ),
		EC_USERS_SHOW_RATING_PROMPT_GROUP,
		true
	);
}

/**
 * Render "★★★☆☆" for a rating.
 *
 * @param int $rating 1-5.
 * @return string
 */
function ec_users_show_rating_stars( int $rating ): string {
	$rating = max( 0, min( 5, $rating ) );

	return str_repeat( '★', $rating ) . str_repeat( '☆', 5 - $rating );
}

/**
 * Build the rating email body: five star links and the private note.
 *
 * @param WP_User $user     Recipient.
 * @param int     $event_id Event post ID.
 * @param int     $blog_id  Events blog ID.
 * @return string Escaped HTML.
 */
function ec_users_render_show_rating_email_body( WP_User $user, int $event_id, int $blog_id ): string {
	$html = '<p>' . esc_html__( 'Hope it was a good one. Tap the stars to rate it.', 'extrachill-users' ) . '</p>';

	for ( $rating = 5; $rating >= 1; --$rating ) {
		$html .= '<p><a href="' . esc_url( ec_users_show_rating_url( (int) $user->ID, $event_id, $blog_id, $rating ) ) . '">' . esc_html( ec_users_show_rating_stars( $rating ) ) . '</a></p>';
	}

	$html .= '<p>' . esc_html__( 'Your rating is private. Only you can see it.', 'extrachill-users' ) . '</p>';

	if ( ec_users_is_account_unclaimed( (int) $user->ID ) ) {
		$claim_url = ec_users_build_account_claim_url( $user );
		if ( $claim_url ) {
			$html .= '<p><a href="' . esc_url( $claim_url ) . '">' . esc_html__( 'Set your password', 'extrachill-users' ) . '</a></p>';
		}
	}

	return $html;
}

/**
 * Mint the signed rating link, landing on the event page.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @param int $rating   1-5.
 * @return string
 */
function ec_users_show_rating_url( int $user_id, int $event_id, int $blog_id, int $rating ): string {
	$base = ec_users_guest_attendance_event_url( $event_id, $blog_id );
	if ( '' === $base ) {
		$base = home_url( '/' );
	}

	return add_query_arg(
		array(
			EC_USERS_SHOW_RATING_QUERY_VAR => 1,
			'token'                        => ec_users_show_rating_token( $user_id, $event_id, $blog_id, $rating ),
		),
		$base
	);
}

/**
 * Sign user + event + rating for one star link.
 *
 * @param int $user_id  User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events blog ID.
 * @param int $rating   1-5.
 * @return string
 */
function ec_users_show_rating_token( int $user_id, int $event_id, int $blog_id, int $rating ): string {
	return extrachill_sign(
		EC_USERS_SHOW_RATING_PURPOSE,
		array(
			'user_id'  => $user_id,
			'event_id' => $event_id,
			'blog_id'  => $blog_id,
			'rating'   => $rating,
		),
		EC_USERS_SHOW_RATING_TOKEN_TTL
	);
}

/**
 * Verify a rating token. Changes nothing.
 *
 * @param string   $token Signed rating token.
 * @param int|null $now   Optional current time, for expiry checks.
 * @return array{user_id:int,event_id:int,blog_id:int,rating:int}|WP_Error
 */
function ec_users_verify_show_rating_token( string $token, ?int $now = null ) {
	$invalid = new WP_Error( 'invalid_show_rating_link', __( 'This rating link is invalid or expired.', 'extrachill-users' ), array( 'status' => 403 ) );
	$claims  = extrachill_verify( EC_USERS_SHOW_RATING_PURPOSE, $token, $now );
	if ( null === $claims ) {
		return $invalid;
	}

	$user_id  = $claims['user_id'] ?? 0;
	$event_id = $claims['event_id'] ?? 0;
	$blog_id  = $claims['blog_id'] ?? 0;
	$rating   = $claims['rating'] ?? 0;
	if ( ! is_int( $user_id ) || ! is_int( $event_id ) || ! is_int( $blog_id ) || ! is_int( $rating ) ) {
		return $invalid;
	}
	if ( $user_id <= 0 || $event_id <= 0 || $blog_id <= 0 || $rating < 1 || $rating > 5 || ! get_userdata( $user_id ) ) {
		return $invalid;
	}

	return compact( 'user_id', 'event_id', 'blog_id', 'rating' );
}

/**
 * Decide what a rating link request shows, saving only on POST.
 *
 * @param string $token   Signed rating token.
 * @param bool   $is_post Whether the request is the button's POST.
 * @return array{title:string,message:string,action_html:string}
 */
function ec_users_show_rating_page( string $token, bool $is_post ): array {
	$verified = ec_users_verify_show_rating_token( $token );
	if ( is_wp_error( $verified ) ) {
		return array(
			'title'       => __( 'Rating link expired', 'extrachill-users' ),
			'message'     => __( 'This link is invalid or has expired. You can still rate the show from My Shows.', 'extrachill-users' ),
			'action_html' => '<a class="button-2" href="' . esc_url( ec_users_show_rating_my_shows_url() ) . '">' . esc_html__( 'My Shows', 'extrachill-users' ) . '</a>',
		);
	}

	$title = ec_users_guest_attendance_event_title( $verified['event_id'], $verified['blog_id'] );
	$stars = ec_users_show_rating_stars( $verified['rating'] );

	if ( ! $is_post ) {
		$form  = '<form method="post" action="">';
		$form .= '<input type="hidden" name="' . esc_attr( EC_USERS_SHOW_RATING_QUERY_VAR ) . '" value="1">';
		$form .= '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
		$form .= '<button type="submit" class="button-1">' . esc_html__( 'Save rating', 'extrachill-users' ) . '</button></form>';

		return array(
			/* translators: %s: Event title. */
			'title'       => sprintf( __( 'How was %s?', 'extrachill-users' ), $title ),
			/* translators: 1: Star rating, e.g. ★★★★☆. 2: Number of stars. */
			'message'     => sprintf( __( '%1$s (%2$d out of 5). Your rating is private. Only you can see it.', 'extrachill-users' ), $stars, $verified['rating'] ),
			'action_html' => $form,
		);
	}

	$saved = ec_users_set_show_rating( $verified['user_id'], $verified['event_id'], $verified['blog_id'], $verified['rating'], 'email' );
	if ( is_wp_error( $saved ) ) {
		return array(
			'title'       => __( 'Rating not saved', 'extrachill-users' ),
			'message'     => $saved->get_error_message(),
			'action_html' => '',
		);
	}

	$actions = '';
	$user    = get_userdata( $verified['user_id'] );
	$claim   = $user instanceof WP_User && ec_users_is_account_unclaimed( $user->ID ) ? ec_users_build_account_claim_url( $user ) : '';
	if ( '' !== $claim ) {
		$actions .= '<a class="button-1" href="' . esc_url( $claim ) . '">' . esc_html__( 'Set your password', 'extrachill-users' ) . '</a> ';
	}
	$actions .= '<a class="button-small" href="' . esc_url( ec_users_show_rating_my_shows_url() ) . '">' . esc_html__( 'See your shows', 'extrachill-users' ) . '</a>';

	/* translators: 1: Star rating. 2: Event title. */
	$message = sprintf( __( '%1$s for %2$s. It\'s private, only you can see it.', 'extrachill-users' ), $stars, $title );
	if ( '' !== $claim ) {
		$message .= ' ' . __( 'Set a password to keep your shows in one place.', 'extrachill-users' );
	}

	return array(
		'title'       => __( 'Rating saved', 'extrachill-users' ),
		'message'     => $message,
		'action_html' => $actions,
	);
}

/**
 * Handle a rating link: GET shows the save button (link scanners never write
 * anything), POST saves.
 *
 * @hook template_redirect
 */
function ec_users_handle_show_rating_page(): void {
	// phpcs:disable WordPress.Security.NonceVerification -- The signed token is the authorization; there is no session to bind a nonce to.
	$is_post = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' );
	$source  = $is_post ? $_POST : $_GET;
	if ( empty( $source[ EC_USERS_SHOW_RATING_QUERY_VAR ] ) ) {
		return;
	}
	$token = isset( $source['token'] ) && is_string( $source['token'] ) ? sanitize_text_field( wp_unslash( $source['token'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification

	$page = ec_users_show_rating_page( $token, $is_post );
	ec_notifications_render_unsubscribe_page( $page['title'], $page['message'], $page['action_html'] );
}

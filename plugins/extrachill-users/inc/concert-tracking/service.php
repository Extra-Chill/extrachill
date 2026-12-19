<?php
/**
 * Concert tracking service functions.
 *
 * CRUD operations and stat queries for the concert tracking table.
 * All functions use $wpdb->prepare() for safe queries.
 *
 * Design: one record per user+event = "marked". The label (Going / Check In /
 * I Was There) is derived at render time from event timing, not stored.
 *
 * @package ExtraChill\Users
 * @since 0.8.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/db.php';

const EC_USERS_CONCERT_HISTORY_PER_PAGE_MIN      = 1;
const EC_USERS_CONCERT_HISTORY_PER_PAGE_DEFAULT  = 20;
const EC_USERS_CONCERT_HISTORY_PER_PAGE_MAX      = 100;
const EC_USERS_EVENT_ATTENDEE_LIMIT_MIN          = 1;
const EC_USERS_EVENT_ATTENDEE_LIMIT_DEFAULT      = 10;
const EC_USERS_EVENT_ATTENDEE_LIMIT_MAX          = 100;
const EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MIN     = 1;
const EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_DEFAULT = 200;
const EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MAX     = 1000;

// ─── Core CRUD ───────────────────────────────────────────────────────────────

/**
 * Validate an attendance target against the canonical Events site.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id Requested blog ID, or zero to use the canonical site.
 * @return int|WP_Error Canonical Events blog ID, or a validation error.
 */
function ec_users_validate_event_target( int $event_id, int $blog_id = 0 ) {
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	$events_blog_id = (int) apply_filters( 'extrachill_users_events_blog_id', $events_blog_id );

	if ( $events_blog_id <= 0 || ( is_multisite() && ! get_site( $events_blog_id ) ) ) {
		return new WP_Error( 'events_site_unavailable', __( 'The canonical Events site is unavailable.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	if ( $blog_id > 0 && is_multisite() && ! get_site( $blog_id ) ) {
		return new WP_Error( 'event_site_not_found', __( 'The requested event site does not exist.', 'extrachill-users' ), array( 'status' => 404 ) );
	}

	if ( $blog_id > 0 && $blog_id !== $events_blog_id ) {
		return new WP_Error( 'noncanonical_event_site', __( 'Attendance can only be recorded for events on the canonical Events site.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$switched = get_current_blog_id() !== $events_blog_id;
	if ( $switched && ! switch_to_blog( $events_blog_id ) ) {
		return new WP_Error( 'events_site_unavailable', __( 'The canonical Events site is unavailable.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	try {
		$post = get_post( $event_id );
		if ( ! $post ) {
			return new WP_Error( 'event_not_found', __( 'The requested event does not exist.', 'extrachill-users' ), array( 'status' => 404 ) );
		}

		if ( 'data_machine_events' !== $post->post_type ) {
			return new WP_Error( 'invalid_event_post_type', __( 'The requested post is not an event.', 'extrachill-users' ), array( 'status' => 400 ) );
		}

		if ( 'publish' !== $post->post_status ) {
			return new WP_Error( 'event_not_published', __( 'Attendance can only be recorded for published events.', 'extrachill-users' ), array( 'status' => 400 ) );
		}
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	return $events_blog_id;
}

/**
 * Mark an event for a user.
 *
 * Inserts a record if it doesn't exist. No-op if already marked.
 *
 * @param int $user_id User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id Blog ID (default: canonical Events site).
 * @return bool|WP_Error True if newly marked, false if already existed, or a validation error.
 */
function ec_users_mark_event( int $user_id, int $event_id, int $blog_id = 0 ) {
	global $wpdb;

	$validated_blog_id = ec_users_validate_event_target( $event_id, $blog_id );
	if ( is_wp_error( $validated_blog_id ) ) {
		return $validated_blog_id;
	}
	$blog_id = $validated_blog_id;

	$table    = extrachill_users_concert_tracking_table_name();
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$table} (user_id, event_id, blog_id, created_at) VALUES (%d, %d, %d, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper; the unique key is the idempotence primitive.
			$user_id,
			$event_id,
			$blog_id,
			current_time( 'mysql', true )
		)
	);

	if ( false === $inserted ) {
		return new WP_Error( 'event_mark_database_error', __( 'Attendance could not be marked.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	if ( 1 === $inserted ) {
		/**
		 * Fires when a user newly marks an event (not on no-op re-marks).
		 *
		 * Consumed by the concert engagement layer to schedule show reminders
		 * and fire milestone notifications. Idempotent: only fires on the
		 * transition from unmarked → marked.
		 *
		 * @param int $user_id  User ID.
		 * @param int $event_id Event post ID.
		 * @param int $blog_id  Blog ID the event lives on.
		 */
		do_action( 'ec_users_event_marked', $user_id, $event_id, $blog_id );
	}

	return 1 === $inserted;
}

/**
 * Unmark an event for a user.
 *
 * @param int $user_id User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id Blog ID (default: canonical Events site).
 * @return bool|WP_Error True if removed, false if it did not exist, or a validation error.
 */
function ec_users_unmark_event( int $user_id, int $event_id, int $blog_id = 0 ) {
	global $wpdb;

	$validated_blog_id = ec_users_validate_event_target( $event_id, $blog_id );
	if ( is_wp_error( $validated_blog_id ) ) {
		return $validated_blog_id;
	}
	$blog_id = $validated_blog_id;

	$table   = extrachill_users_concert_tracking_table_name();
	$deleted = $wpdb->delete(
		$table,
		array(
			'user_id'  => $user_id,
			'event_id' => $event_id,
			'blog_id'  => $blog_id,
		),
		array( '%d', '%d', '%d' )
	);
	if ( false === $deleted ) {
		return new WP_Error( 'event_unmark_database_error', __( 'Attendance could not be unmarked.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	$removed = $deleted > 0;

	if ( $removed ) {
		/**
		 * Fires when a user unmarks an event they had previously marked.
		 *
		 * Consumed by the concert engagement layer to cancel any pending
		 * show-reminder scheduled action for this user+event.
		 *
		 * @param int $user_id  User ID.
		 * @param int $event_id Event post ID.
		 * @param int $blog_id  Blog ID the event lives on.
		 */
		do_action( 'ec_users_event_unmarked', $user_id, $event_id, $blog_id );
	}

	return $removed;
}

/**
 * Toggle an event mark for a user.
 *
 * Marks if unmarked, unmarks if marked.
 *
 * @param int $user_id User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id Blog ID (default: canonical Events site).
 * @return array{ marked: bool }|WP_Error New state or a validation error.
 */
function ec_users_toggle_event( int $user_id, int $event_id, int $blog_id = 0 ) {
	global $wpdb;

	$validated_blog_id = ec_users_validate_event_target( $event_id, $blog_id );
	if ( is_wp_error( $validated_blog_id ) ) {
		return $validated_blog_id;
	}
	$blog_id = $validated_blog_id;

	$lock_name = 'ec_attendance_' . md5( $user_id . ':' . $event_id . ':' . $blog_id );
	$acquired  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
	if ( null === $acquired && '' !== $wpdb->last_error ) {
		return new WP_Error( 'event_toggle_lock_database_error', __( 'Attendance could not be updated.', 'extrachill-users' ), array( 'status' => 500 ) );
	}
	if ( 1 !== (int) $acquired ) {
		return new WP_Error( 'event_toggle_lock_timeout', __( 'Attendance is busy. Please try again.', 'extrachill-users' ), array( 'status' => 409 ) );
	}

	try {
		if ( ec_users_is_event_marked( $user_id, $event_id, $blog_id ) ) {
			$result = ec_users_unmark_event( $user_id, $event_id, $blog_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( $result || ! ec_users_is_event_marked( $user_id, $event_id, $blog_id ) ) {
				return array( 'marked' => false );
			}

			return new WP_Error( 'event_toggle_state_error', __( 'Attendance could not be updated.', 'extrachill-users' ), array( 'status' => 500 ) );
		}

		$result = ec_users_mark_event( $user_id, $event_id, $blog_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result || ec_users_is_event_marked( $user_id, $event_id, $blog_id ) ) {
			return array( 'marked' => true );
		}

		return new WP_Error( 'event_toggle_state_error', __( 'Attendance could not be updated.', 'extrachill-users' ), array( 'status' => 500 ) );
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}
}

/**
 * Check if a user has marked an event.
 *
 * Reads the database, so two calls with identical arguments can legitimately
 * differ. Annotated at the source rather than in a stub file: PHPStan
 * otherwise treats it as pure, folds a repeated call into the first, and
 * reports the guard around it as always-true.
 *
 * @phpstan-impure
 *
 * @param int $user_id User ID.
 * @param int $event_id Event post ID.
 * @param int $blog_id Blog ID (default: current blog).
 * @return bool
 */
function ec_users_is_event_marked( int $user_id, int $event_id, int $blog_id = 0 ): bool {
	global $wpdb;

	if ( ! $blog_id ) {
		$blog_id = get_current_blog_id();
	}

	$table = extrachill_users_concert_tracking_table_name();

	return (bool) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT 1 FROM {$table} WHERE user_id = %d AND event_id = %d AND blog_id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
			$user_id,
			$event_id,
			$blog_id
		)
	);
}

// ─── Counting ────────────────────────────────────────────────────────────────

/**
 * Count how many users have marked an event.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id Blog ID (default: current blog).
 * @return int
 */
function ec_users_get_event_mark_count( int $event_id, int $blog_id = 0 ): int {
	global $wpdb;

	if ( ! $blog_id ) {
		$blog_id = get_current_blog_id();
	}

	$table = extrachill_users_concert_tracking_table_name();

	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND blog_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
			$event_id,
			$blog_id
		)
	);
}

/**
 * Get the IDs of every user who marked an event as going.
 *
 * A private recipient lookup for notifications about the event (e.g. a new
 * comment on it). It ignores attendee visibility because the result is never
 * shown to anyone; it only addresses each user's own notification. Not an
 * attendee list: use ec_users_get_event_attendees() for public display.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Blog ID (default: current blog).
 * @return int[] User IDs, oldest mark first.
 */
function ec_users_get_event_marked_user_ids( int $event_id, int $blog_id = 0 ): array {
	global $wpdb;

	if ( $event_id <= 0 ) {
		return array();
	}

	if ( ! $blog_id ) {
		$blog_id = get_current_blog_id();
	}

	$table = extrachill_users_concert_tracking_table_name();

	$user_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT user_id FROM {$table} WHERE event_id = %d AND blog_id = %d ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
			$event_id,
			$blog_id
		)
	);

	return array_values( array_unique( array_filter( array_map( 'intval', (array) $user_ids ) ) ) );
}

/**
 * Count total events a user has marked.
 *
 * @param int $user_id User ID.
 * @param int $blog_id Blog ID (default: 0 for all sites).
 * @return int
 */
function ec_users_get_user_event_count( int $user_id, int $blog_id = 0 ): int {
	global $wpdb;

	$table = extrachill_users_concert_tracking_table_name();

	if ( $blog_id ) {
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND blog_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
				$user_id,
				$blog_id
			)
		);
	}

	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
			$user_id
		)
	);
}

/**
 * Count a user's tracked past shows on the Events site for rank points.
 *
 * Uses the canonical Events-site timing condition: upcoming and ongoing shows
 * do not count. Ratings are not consulted.
 *
 * @param int $user_id User ID.
 * @return int Number of tracked past shows.
 */
function ec_users_get_user_past_event_count( int $user_id ): int {
	global $wpdb;

	$table         = extrachill_users_concert_tracking_table_name();
	$blog_id       = ec_users_get_events_blog_id();
	$events_prefix = $wpdb->get_blog_prefix( $blog_id );
	$dates_table   = $events_prefix . 'datamachine_event_dates';
	$timing        = ec_users_build_event_timing_condition( 'past', ec_users_get_events_now( $blog_id ), 'ed' );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Trusted table names and canonical prepared timing fragment.
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} ct
			INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
			WHERE ct.user_id = %d AND ct.blog_id = %d AND {$timing['where']}",
			...array_merge( array( $user_id, $blog_id ), $timing['prepare'] )
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
}

// ─── Dated Contributions ─────────────────────────────────────────────────────

/**
 * Get a user's concert check-in timestamps (raw UTC).
 *
 * Supplies the DATED concert-attendance data for the contribution-events seam
 * (ec_contribution_events). Returns the raw `created_at` column (UTC); day
 * computation + timezone normalization is handled centrally by
 * ec_bucket_utc_events_by_local_day() in the rank-system seam, so this getter
 * stays a thin data fetch with no timezone logic.
 *
 * Sibling to ec_users_get_user_event_count() (the scalar total).
 *
 * @param int $user_id User ID.
 * @return string[] MySQL 'Y-m-d H:i:s' strings in UTC.
 */
function ec_users_get_user_dated_event_checks( int $user_id ): array {
	global $wpdb;

	$table = extrachill_users_concert_tracking_table_name();

	$raw = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT created_at FROM {$table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
			$user_id
		)
	);

	return is_array( $raw ) ? $raw : array();
}

// ─── Event Timing ────────────────────────────────────────────────────────────

/**
 * Resolve the Events site blog ID.
 *
 * @return int Events site blog ID.
 */
function ec_users_get_events_blog_id(): int {
	$blog_id = ec_get_blog_id( 'events' );

	return (int) apply_filters( 'extrachill_users_events_blog_id', $blog_id );
}

/**
 * Capture the current time in the Events site's local timezone.
 *
 * @param int $blog_id Events site blog ID.
 * @return string MySQL datetime in the Events site's timezone.
 */
function ec_users_get_events_now( int $blog_id ): string {
	$switched = false;
	if ( get_current_blog_id() !== $blog_id ) {
		switch_to_blog( $blog_id );
		$switched = true;
	}

	try {
		$now = current_time( 'mysql' );
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * Filters the captured Events-site time used for timing comparisons.
	 *
	 * @param string $now     MySQL datetime in the Events site's timezone.
	 * @param int    $blog_id Events site blog ID.
	 */
	return (string) apply_filters( 'extrachill_users_event_timing_now', $now, $blog_id );
}

/**
 * Build a canonical event timing SQL condition.
 *
 * The two history tabs map states explicitly: Past contains only `past`, while
 * Upcoming uses `active` and therefore contains both `upcoming` and `ongoing`.
 * Past leads with the indexed start range and uses COALESCE only for the
 * residual end check, avoiding an OR that prevents index condition pushdown.
 *
 * @param string $timing `upcoming`, `ongoing`, `past`, or `active`.
 * @param string $now    MySQL datetime in the Events site's timezone.
 * @param string $alias  Trusted event dates table alias.
 * @return array{where: string, prepare: array}
 */
function ec_users_build_event_timing_condition( string $timing, string $now, string $alias = 'ed' ): array {
	$start = $alias . '.start_datetime';
	$end   = $alias . '.end_datetime';

	switch ( $timing ) {
		case 'upcoming':
			return array(
				'where'   => "{$start} >= %s",
				'prepare' => array( $now ),
			);
		case 'ongoing':
			return array(
				'where'   => "({$start} < %s AND {$end} >= %s)",
				'prepare' => array( $now, $now ),
			);
		case 'past':
			return array(
				'where'   => "({$start} < %s AND COALESCE({$end}, {$start}) < %s)",
				'prepare' => array( $now, $now ),
			);
		case 'active':
		default:
			return array(
				'where'   => "({$start} >= %s OR {$end} >= %s)",
				'prepare' => array( $now, $now ),
			);
	}
}

/**
 * Build a CASE expression that returns canonical event timing.
 *
 * @param string $now   MySQL datetime in the Events site's timezone.
 * @param string $alias Trusted event dates table alias.
 * @return array{sql: string, prepare: array}
 */
function ec_users_build_event_timing_case( string $now, string $alias = 'ed' ): array {
	$upcoming = ec_users_build_event_timing_condition( 'upcoming', $now, $alias );
	$ongoing  = ec_users_build_event_timing_condition( 'ongoing', $now, $alias );

	return array(
		'sql'     => "CASE WHEN {$upcoming['where']} THEN 'upcoming' WHEN {$ongoing['where']} THEN 'ongoing' ELSE 'past' END",
		'prepare' => array_merge( $upcoming['prepare'], $ongoing['prepare'] ),
	);
}

/**
 * Determine the timing state of an event.
 *
 * Extra Chill Users is network-activated and runs on every site, but the
 * data-machine-events plugin that owns datamachine_get_event_timing() is
 * Network: false and only active on the events site. Delegating to that
 * function therefore fails (or silently returns 'past') on every other site.
 *
 * Instead we read the per-site datamachine_event_dates table directly using
 * the events-blog prefix — mirroring ec_users_get_user_events() — so timing is
 * computed correctly from any site in the network. The timing rules match the
 * datamachine_get_event_timing() primitive:
 *   upcoming = start >= now
 *   ongoing  = start < now AND end >= now
 *   past     = start < now AND (end < now OR end IS NULL), or no start date.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Events site blog ID. Defaults to the canonical Events site.
 * @return string 'upcoming' | 'ongoing' | 'past'
 */
function ec_users_get_event_timing( int $event_id, int $blog_id = 0 ): string {
	global $wpdb;

	$blog_id       = $blog_id ? $blog_id : ec_users_get_events_blog_id();
	$events_prefix = $wpdb->get_blog_prefix( $blog_id );
	$dates_table   = $events_prefix . 'datamachine_event_dates';
	$timing_case   = ec_users_build_event_timing_case( ec_users_get_events_now( $blog_id ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Trusted table name and shared prepared CASE fragment.
	$timing = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT {$timing_case['sql']} FROM {$dates_table} ed WHERE ed.post_id = %d",
			...array_merge( $timing_case['prepare'], array( $event_id ) )
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

	return in_array( $timing, array( 'upcoming', 'ongoing', 'past' ), true ) ? $timing : 'past';
}

/**
 * Format a count label based on event timing.
 *
 * @param int    $count Number of users.
 * @param string $timing Event timing state.
 * @return string Human-readable label.
 */
function ec_users_format_count_label( int $count, string $timing ): string {
	switch ( $timing ) {
		case 'upcoming':
			/* translators: %d: number of users going */
			return sprintf( _n( '%d going', '%d going', $count, 'extrachill-users' ), $count );
		case 'ongoing':
			/* translators: %d: number of users checked in */
			return sprintf( _n( '%d checked in', '%d checked in', $count, 'extrachill-users' ), $count );
		case 'past':
		default:
			/* translators: %d: number of users who attended */
			return sprintf( _n( '%d was there', '%d were there', $count, 'extrachill-users' ), $count );
	}
}

// ─── User Event Queries ──────────────────────────────────────────────────────

/**
 * Get a user's marked events with full event details.
 *
 * Switches to the events blog to query post meta and taxonomy data.
 *
 * @param int   $user_id User ID.
 * @param array $args {
 *     Optional query arguments.
 *     @type string $period    'upcoming' | 'past' | 'all'. Default 'all'.
 *     @type int    $year      Filter by year.
 *     @type string $date_from Start date (Y-m-d).
 *     @type string $date_to   End date (Y-m-d).
 *     @type int    $page      Page number. Default 1.
 *     @type int    $per_page  Results per page (1-100). Default 20.
 *     @type string $order     'ASC' | 'DESC'. Default depends on period.
 * }
 * @return array{ shows: array, total: int, pages: int, page: int }
 */
function ec_users_get_user_events( int $user_id, array $args = array() ): array {
	global $wpdb;

	$defaults = array(
		'period'    => 'all',
		'year'      => 0,
		'date_from' => '',
		'date_to'   => '',
		'page'      => 1,
		'per_page'  => EC_USERS_CONCERT_HISTORY_PER_PAGE_DEFAULT,
		'order'     => '',
		'blog_id'   => 0,
	);

	$args     = wp_parse_args( $args, $defaults );
	$per_page = max(
		EC_USERS_CONCERT_HISTORY_PER_PAGE_MIN,
		min( EC_USERS_CONCERT_HISTORY_PER_PAGE_MAX, (int) $args['per_page'] )
	);

	// Default sort: upcoming ASC (soonest first), past DESC (most recent first).
	if ( ! $args['order'] ) {
		$args['order'] = ( 'upcoming' === $args['period'] ) ? 'ASC' : 'DESC';
	}

	$args['order'] = strtoupper( $args['order'] );
	if ( ! in_array( $args['order'], array( 'ASC', 'DESC' ), true ) ) {
		$args['order'] = 'DESC';
	}

	$table         = extrachill_users_concert_tracking_table_name();
	$blog_id       = $args['blog_id'] ? (int) $args['blog_id'] : ec_users_get_events_blog_id();
	$events_prefix = $wpdb->get_blog_prefix( $blog_id );
	$posts_table   = $events_prefix . 'posts';

	// Build WHERE clauses.
	$where   = array( 'ct.user_id = %d', 'ct.blog_id = %d', 'p.post_type = %s', 'p.post_status = %s' );
	$prepare = array( $user_id, $blog_id, 'data_machine_events', 'publish' );

	$dates_table = $events_prefix . 'datamachine_event_dates';

	// Timing uses one Events-site snapshot for filtering, totals, and row labels.
	$now         = ec_users_get_events_now( $blog_id );
	$timing_case = ec_users_build_event_timing_case( $now );

	if ( 'upcoming' === $args['period'] ) {
		$timing  = ec_users_build_event_timing_condition( 'active', $now );
		$where[] = $timing['where'];
		$prepare = array_merge( $prepare, $timing['prepare'] );
	} elseif ( 'past' === $args['period'] ) {
		$timing  = ec_users_build_event_timing_condition( 'past', $now );
		$where[] = $timing['where'];
		$prepare = array_merge( $prepare, $timing['prepare'] );
	}

	if ( $args['year'] ) {
		$where[]   = 'YEAR(ed.start_datetime) = %d';
		$prepare[] = (int) $args['year'];
	}

	if ( $args['date_from'] ) {
		$where[]   = 'DATE(ed.start_datetime) >= %s';
		$prepare[] = sanitize_text_field( $args['date_from'] );
	}

	if ( $args['date_to'] ) {
		$where[]   = 'DATE(ed.start_datetime) <= %s';
		$prepare[] = sanitize_text_field( $args['date_to'] );
	}

	$where_sql = implode( ' AND ', $where );
	$order_sql = $args['order'];

	// Count total matching records.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from trusted helpers, placeholders live inside $where_sql fragments which are interpolated.
	$count_sql = $wpdb->prepare(
		"SELECT COUNT(*)
		FROM {$table} ct
		INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
		INNER JOIN {$posts_table} p ON ct.event_id = p.ID
		WHERE {$where_sql}",
		...$prepare
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	$total = (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	$pages = (int) ceil( $total / $per_page );
	$page  = max( 1, min( (int) $args['page'], $pages ? $pages : 1 ) );

	$offset = ( $page - 1 ) * $per_page;

	// Fetch event IDs with date ordering.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names from trusted helpers, $where_sql carries additional placeholders matched by $prepare; $order_sql validated to ASC/DESC above.
	$query = $wpdb->prepare(
		"SELECT ct.event_id, ct.created_at AS marked_at, DATE(ed.start_datetime) AS event_date, {$timing_case['sql']} AS timing
		FROM {$table} ct
		INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
		INNER JOIN {$posts_table} p ON ct.event_id = p.ID
		WHERE {$where_sql}
		ORDER BY ed.start_datetime {$order_sql}
		LIMIT %d OFFSET %d",
		...array_merge( $timing_case['prepare'], $prepare, array( $per_page, $offset ) )
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

	$rows = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.

	if ( empty( $rows ) ) {
		return array(
			'shows' => array(),
			'total' => $total,
			'pages' => $pages,
			'page'  => $page,
		);
	}

	// Enrich with event details (switch to events blog for taxonomy queries).
	$shows        = array();
	$switched     = false;
	$current_blog = get_current_blog_id();

	if ( $current_blog !== $blog_id ) {
		switch_to_blog( $blog_id );
		$switched = true;
	}

	try {
		_prime_post_caches( array_map( 'intval', wp_list_pluck( $rows, 'event_id' ) ), true, true );

		foreach ( $rows as $row ) {
			$event_id = (int) $row['event_id'];
			$post     = get_post( $event_id );

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$shows[] = ec_users_build_show_data( $post, $row );
		}
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	return array(
		'shows' => $shows,
		'total' => $total,
		'pages' => $pages,
		'page'  => $page,
	);
}

/**
 * Build enriched show data from a post and tracking row.
 *
 * Must be called within the events blog context (switch_to_blog).
 *
 * @param WP_Post $post Event post.
 * @param array   $row  Tracking table row with marked_at, event_date.
 * @return array Enriched show data.
 */
function ec_users_build_show_data( WP_Post $post, array $row ): array {
	$event_id = $post->ID;
	$blog_id  = get_current_blog_id();

	// Venue (first term).
	$venue       = null;
	$venue_terms = wp_get_post_terms( $event_id, 'venue', array( 'number' => 1 ) );
	if ( ! is_wp_error( $venue_terms ) && ! empty( $venue_terms ) ) {
		$venue = array(
			'name' => $venue_terms[0]->name,
			'slug' => $venue_terms[0]->slug,
			'url'  => ec_users_events_term_archive_url( $venue_terms[0]->slug, 'venue', $blog_id ),
		);
	}

	// Location (city — deepest term).
	$city           = null;
	$location_terms = wp_get_post_terms( $event_id, 'location' );
	if ( ! is_wp_error( $location_terms ) && ! empty( $location_terms ) ) {
		// Use the deepest (most specific) location term.
		$deepest   = null;
		$max_depth = -1;
		foreach ( $location_terms as $term ) {
			$depth  = 0;
			$parent = $term->parent;
			while ( $parent ) {
				++$depth;
				$parent_term = get_term( $parent, 'location' );
				$parent      = $parent_term && ! is_wp_error( $parent_term ) ? $parent_term->parent : 0;
			}
			if ( $depth > $max_depth ) {
				$max_depth = $depth;
				$deepest   = $term;
			}
		}
		if ( null !== $deepest ) {
			$city = array(
				'name' => $deepest->name,
				'slug' => $deepest->slug,
				'url'  => ec_users_events_term_archive_url( $deepest->slug, 'location', $blog_id ),
			);
		}
	}

	// Artists. Enrich each with a cross-site `url` (canonical artist profile
	// on the artist site, falling back to the events artist archive) via the
	// same linker primitive that powers the leaderboard, so a show card
	// becomes multiple on-ramps into the network rather than a single link.
	$artists      = array();
	$artist_terms = wp_get_post_terms( $event_id, 'artist' );
	if ( ! is_wp_error( $artist_terms ) ) {
		foreach ( $artist_terms as $term ) {
			$artists[] = array(
				'name' => $term->name,
				'slug' => $term->slug,
			);
		}
		$artists = ec_users_link_top_terms( $artists, 'artist', $blog_id );
	}

	return array(
		'event_id'   => $event_id,
		'title'      => $post->post_title,
		'event_date' => $row['event_date'] ?? '',
		'event_time' => $row['event_time'] ?? '',
		'venue'      => $venue,
		'city'       => $city,
		'artists'    => $artists,
		'timing'     => isset( $row['timing'] ) ? (string) $row['timing'] : ec_users_get_event_timing( $event_id, $blog_id ),
		'marked_at'  => $row['marked_at'] ?? '',
		'permalink'  => get_permalink( $event_id ),
		'thumbnail'  => get_the_post_thumbnail_url( $event_id, 'medium' ),
	);
}

// ─── Stats Queries ───────────────────────────────────────────────────────────

/**
 * Get aggregate concert stats for a user.
 *
 * @param int   $user_id User ID.
 * @param array $args {
 *     Optional filter arguments.
 *     @type int    $year      Filter by year.
 *     @type string $date_from Start date (Y-m-d).
 *     @type string $date_to   End date (Y-m-d).
 *     @type int    $blog_id   Blog ID (default: events blog).
 * }
 * @return array Stats data.
 */
function ec_users_get_user_concert_stats( int $user_id, array $args = array() ): array {
	global $wpdb;

	$blog_id       = ! empty( $args['blog_id'] ) ? (int) $args['blog_id'] : ec_users_get_events_blog_id();
	$table         = extrachill_users_concert_tracking_table_name();
	$events_prefix = $wpdb->get_blog_prefix( $blog_id );
	$posts_table   = $events_prefix . 'posts';

	$dates_table = $events_prefix . 'datamachine_event_dates';

	// Base WHERE for this user + blog.
	$where   = array( 'ct.user_id = %d', 'ct.blog_id = %d', 'p.post_type = %s', 'p.post_status = %s' );
	$prepare = array( $user_id, $blog_id, 'data_machine_events', 'publish' );

	if ( ! empty( $args['year'] ) ) {
		$where[]   = 'YEAR(ed.start_datetime) = %d';
		$prepare[] = (int) $args['year'];
	}
	if ( ! empty( $args['date_from'] ) ) {
		$where[]   = 'DATE(ed.start_datetime) >= %s';
		$prepare[] = sanitize_text_field( $args['date_from'] );
	}
	if ( ! empty( $args['past_only'] ) ) {
		$past    = ec_users_build_event_timing_condition( 'past', ec_users_get_events_now( $blog_id ) );
		$where[] = $past['where'];
		$prepare = array_merge( $prepare, $past['prepare'] );
	}
	if ( ! empty( $args['date_to'] ) ) {
		$where[]   = 'DATE(ed.start_datetime) <= %s';
		$prepare[] = sanitize_text_field( $args['date_to'] );
	}

	$where_sql = implode( ' AND ', $where );

	// Total shows.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from trusted helpers, placeholders live inside $where_sql fragments which are interpolated.
	$total_shows = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*)
			FROM {$table} ct
			INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
			INNER JOIN {$posts_table} p ON ct.event_id = p.ID
			WHERE {$where_sql}",
			...$prepare
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	if ( 0 === $total_shows ) {
		return array(
			'total_shows'    => 0,
			'unique_venues'  => 0,
			'unique_artists' => 0,
			'unique_cities'  => 0,
			'first_show'     => null,
			'latest_show'    => null,
			'top_artists'    => array(),
			'top_venues'     => array(),
			'top_cities'     => array(),
			'shows_by_year'  => array(),
		);
	}

	// Get all matching event IDs for taxonomy queries.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from trusted helpers, placeholders live inside $where_sql fragments which are interpolated.
	$event_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ct.event_id
			FROM {$table} ct
			INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
			INNER JOIN {$posts_table} p ON ct.event_id = p.ID
			WHERE {$where_sql}",
			...$prepare
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	$event_ids     = array_map( 'intval', $event_ids );
	$event_ids_csv = implode( ',', $event_ids );

	// Switch to events blog for taxonomy queries.
	$switched     = false;
	$current_blog = get_current_blog_id();
	if ( $current_blog !== $blog_id ) {
		switch_to_blog( $blog_id );
		$switched = true;
	}

	try {
		$term_relationships = $events_prefix . 'term_relationships';
		$term_taxonomy      = $events_prefix . 'term_taxonomy';
		$terms_table        = $events_prefix . 'terms';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table names from trusted prefix, event_ids_csv is integer-cast list.

		// Unique venues.
		$unique_venues = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT tt.term_id)
			FROM {$term_relationships} tr
			INNER JOIN {$term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			WHERE tr.object_id IN ({$event_ids_csv}) AND tt.taxonomy = 'venue'"
		);

		// Unique artists.
		$unique_artists = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT tt.term_id)
			FROM {$term_relationships} tr
			INNER JOIN {$term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			WHERE tr.object_id IN ({$event_ids_csv}) AND tt.taxonomy = 'artist'"
		);

		// Unique cities (location taxonomy).
		$unique_cities = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT tt.term_id)
			FROM {$term_relationships} tr
			INNER JOIN {$term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			WHERE tr.object_id IN ({$event_ids_csv}) AND tt.taxonomy = 'location' AND tt.parent != 0"
		);

		// Top artists (top 10).
		$top_artists = $wpdb->get_results(
			"SELECT t.name, t.slug, COUNT(DISTINCT tr.object_id) AS count
			FROM {$term_relationships} tr
			INNER JOIN {$term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			INNER JOIN {$terms_table} t ON tt.term_id = t.term_id
			WHERE tr.object_id IN ({$event_ids_csv}) AND tt.taxonomy = 'artist'
			GROUP BY tt.term_id
			ORDER BY count DESC
			LIMIT 10",
			ARRAY_A
		);

		// Top venues (top 10).
		$top_venues = $wpdb->get_results(
			"SELECT t.name, t.slug, COUNT(DISTINCT tr.object_id) AS count
			FROM {$term_relationships} tr
			INNER JOIN {$term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			INNER JOIN {$terms_table} t ON tt.term_id = t.term_id
			WHERE tr.object_id IN ({$event_ids_csv}) AND tt.taxonomy = 'venue'
			GROUP BY tt.term_id
			ORDER BY count DESC
			LIMIT 10",
			ARRAY_A
		);

		// Top cities (top 10, only leaf-level location terms).
		$top_cities = $wpdb->get_results(
			"SELECT t.name, t.slug, COUNT(DISTINCT tr.object_id) AS count
			FROM {$term_relationships} tr
			INNER JOIN {$term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
			INNER JOIN {$terms_table} t ON tt.term_id = t.term_id
			WHERE tr.object_id IN ({$event_ids_csv}) AND tt.taxonomy = 'location' AND tt.parent != 0
			GROUP BY tt.term_id
			ORDER BY count DESC
			LIMIT 10",
			ARRAY_A
		);

		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	// Shows by year.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from trusted helpers, placeholders live inside $where_sql fragments which are interpolated.
	$shows_by_year_raw = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT YEAR(ed.start_datetime) AS yr, COUNT(*) AS count
			FROM {$table} ct
			INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
			INNER JOIN {$posts_table} p ON ct.event_id = p.ID
			WHERE {$where_sql}
			GROUP BY yr
			ORDER BY yr DESC",
			...$prepare
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	$shows_by_year = array();
	foreach ( $shows_by_year_raw as $row ) {
		$shows_by_year[ $row['yr'] ] = (int) $row['count'];
	}

	// First and latest show.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from trusted helpers, placeholders live inside $where_sql fragments which are interpolated.
	$first_show_row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT ct.event_id, DATE(ed.start_datetime) AS event_date
			FROM {$table} ct
			INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
			INNER JOIN {$posts_table} p ON ct.event_id = p.ID
			WHERE {$where_sql}
			ORDER BY ed.start_datetime ASC
			LIMIT 1",
			...$prepare
		),
		ARRAY_A
	);

	$latest_show_row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT ct.event_id, DATE(ed.start_datetime) AS event_date
			FROM {$table} ct
			INNER JOIN {$dates_table} ed ON ct.event_id = ed.post_id
			INNER JOIN {$posts_table} p ON ct.event_id = p.ID
			WHERE {$where_sql}
			ORDER BY ed.start_datetime DESC
			LIMIT 1",
			...$prepare
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	$first_show  = null;
	$latest_show = null;

	$switched = false;
	if ( get_current_blog_id() !== $blog_id ) {
		switch_to_blog( $blog_id );
		$switched = true;
	}

	try {
		$summary_ids = array_filter(
			array(
				$first_show_row ? (int) $first_show_row['event_id'] : 0,
				$latest_show_row ? (int) $latest_show_row['event_id'] : 0,
			)
		);
		_prime_post_caches( array_values( array_unique( $summary_ids ) ), true, true );

		if ( $first_show_row ) {
			$post = get_post( (int) $first_show_row['event_id'] );
			if ( $post instanceof WP_Post ) {
				$first_show = array(
					'event_id' => $post->ID,
					'title'    => $post->post_title,
					'date'     => $first_show_row['event_date'],
				);
			}
		}

		if ( $latest_show_row ) {
			$post = get_post( (int) $latest_show_row['event_id'] );
			if ( $post instanceof WP_Post ) {
				$latest_show = array(
					'event_id' => $post->ID,
					'title'    => $post->post_title,
					'date'     => $latest_show_row['event_date'],
				);
			}
		}
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	// Cast counts to int in top arrays.
	$cast_counts = function ( $items ) {
		return array_map(
			function ( $item ) {
				$item['count'] = (int) $item['count'];
				return $item;
			},
			$items ? $items : array()
		);
	};

	return array(
		'total_shows'    => $total_shows,
		'unique_venues'  => $unique_venues,
		'unique_artists' => $unique_artists,
		'unique_cities'  => $unique_cities,
		'first_show'     => $first_show,
		'latest_show'    => $latest_show,
		'top_artists'    => ec_users_link_top_terms( $cast_counts( $top_artists ), 'artist', $blog_id ),
		'top_venues'     => ec_users_link_top_terms( $cast_counts( $top_venues ), 'venue', $blog_id ),
		'top_cities'     => ec_users_link_top_terms( $cast_counts( $top_cities ), 'location', $blog_id ),
		'shows_by_year'  => $shows_by_year,
	);
}

/**
 * Enrich top-term stat items with a `url` for cross-site navigation.
 *
 * Turns the My Shows leaderboards (top artists / venues / cities) from a
 * dead-end list into a launchpad into the network — the platform's
 * network-density / interconnectedness goal. Each item gains a `url`:
 *
 * - artist → the artist's profile on the artist site (canonical entity link
 *   via extrachill_get_artist_profile_by_slug), falling back to the events
 *   artist archive.
 * - venue  → the events-site venue archive.
 * - location (city) → the events-site location archive.
 *
 * Uses the network's canonical linker primitives (extrachill-network) rather
 * than hand-building URLs, so caching + content-awareness are inherited. Items
 * with no resolvable target keep `url => ''` (the UI renders plain text).
 *
 * @param array  $items    Top-term items, each { name, slug, count }.
 * @param string $taxonomy 'artist' | 'venue' | 'location'.
 * @param int    $blog_id  Events blog ID (for venue/location archive URLs).
 * @return array Items with an added `url` key.
 */
function ec_users_link_top_terms( array $items, string $taxonomy, int $blog_id ): array {
	if ( empty( $items ) ) {
		return $items;
	}

	foreach ( $items as &$item ) {
		$slug        = isset( $item['slug'] ) ? (string) $item['slug'] : '';
		$item['url'] = '';

		if ( '' === $slug ) {
			continue;
		}

		if ( 'artist' === $taxonomy && function_exists( 'extrachill_get_artist_profile_by_slug' ) ) {
			$profile = extrachill_get_artist_profile_by_slug( $slug );
			if ( is_array( $profile ) && ! empty( $profile['permalink'] ) ) {
				$item['url'] = (string) $profile['permalink'];
				continue;
			}
		}

		// Venue / location (and artist fallback): the events-site term archive.
		$item['url'] = ec_users_events_term_archive_url( $slug, $taxonomy, $blog_id );
	}
	unset( $item );

	return $items;
}

/**
 * Build the events-site archive URL for a taxonomy term slug.
 *
 * @param string $slug     Term slug.
 * @param string $taxonomy Taxonomy slug.
 * @param int    $blog_id  Events blog ID.
 * @return string Archive URL, or '' when unresolvable.
 */
function ec_users_events_term_archive_url( string $slug, string $taxonomy, int $blog_id ): string {
	if ( '' === $slug || ! $blog_id ) {
		return '';
	}

	$switched     = false;
	$current_blog = get_current_blog_id();
	if ( $current_blog !== $blog_id ) {
		switch_to_blog( $blog_id );
		$switched = true;
	}

	try {
		$term = get_term_by( 'slug', $slug, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			return '';
		}
		$link = get_term_link( $term, $taxonomy );
		return is_wp_error( $link ) ? '' : (string) $link;
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

// ─── Event Attendees ─────────────────────────────────────────────────────────

/**
 * Get users who marked an event.
 *
 * Only users with an explicit 'public' event-attendance visibility value are
 * listed. Absent meta resolves private — the same rule as
 * extrachill_users_get_event_attendance_visibility() — so legacy users who
 * never chose are excluded from public attendee lists.
 *
 * @param int   $event_id Event post ID.
 * @param int   $blog_id Blog ID (default: current blog).
 * @param mixed $limit Max users to return (1-100). Default 10.
 * @return array<int, array{user_id: int, display_name: string, avatar_url: string, profile_url: string}> Attendee data, newest mark first.
 */
function ec_users_get_event_attendees( int $event_id, int $blog_id = 0, $limit = EC_USERS_EVENT_ATTENDEE_LIMIT_DEFAULT ): array {
	global $wpdb;
	$limit = max(
		EC_USERS_EVENT_ATTENDEE_LIMIT_MIN,
		min( EC_USERS_EVENT_ATTENDEE_LIMIT_MAX, (int) $limit )
	);

	if ( ! $blog_id ) {
		$blog_id = get_current_blog_id();
	}

	$table = extrachill_users_concert_tracking_table_name();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifiers are trusted WordPress table names.
	$user_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT user_id FROM {$table} ct
			WHERE event_id = %d AND blog_id = %d
			AND EXISTS (
				SELECT 1 FROM {$wpdb->usermeta} um
				WHERE um.user_id = ct.user_id
				AND um.meta_key = %s
				AND um.meta_value = 'public'
			)
			ORDER BY created_at DESC, id DESC LIMIT %d",
			$event_id,
			$blog_id,
			EXTRACHILL_USERS_EVENT_ATTENDANCE_VISIBILITY_META_KEY,
			$limit
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	$attendees = array();
	foreach ( $user_ids as $uid ) {
		$user = get_user_by( 'id', (int) $uid );
		if ( ! $user ) {
			continue;
		}

		$profile_url = function_exists( 'extrachill_get_user_community_profile_url' )
			? (string) extrachill_get_user_community_profile_url( (int) $user->ID )
			: '';

		$attendees[] = array(
			'user_id'      => (int) $user->ID,
			'display_name' => (string) $user->display_name,
			'avatar_url'   => (string) get_avatar_url( $user->ID, array( 'size' => 48 ) ),
			'profile_url'  => $profile_url,
		);
	}

	return $attendees;
}

/**
 * Get EVERY user who marked an event, ignoring public/private visibility.
 *
 * Unlike ec_users_get_event_attendees(), this is not the public attendee
 * strip — it is the primitive behind the extrachill-events RSVP-perk door
 * list (extrachill-events#877), the resolution to the
 * extrachill-users#414/#415 privacy tension: attendance stays private to
 * the public, but the host of an event they run may see who is coming.
 *
 * This function itself performs NO authorization check; it is a plain data
 * accessor, same as ec_users_get_event_attendees(). Authorization lives at
 * the call boundary — see extrachill_users_can_manage_event_attendance_full()
 * below, which is the permission_callback for the
 * extrachill/get-event-attendees-full ability this function backs. Direct
 * PHP callers (e.g. an in-process call from extrachill-events after it has
 * already authorized the caller via its own promoter/venue authority) are
 * responsible for authorizing before calling, exactly as with the existing
 * public-strip function.
 *
 * @param int $event_id Event post ID.
 * @param int $blog_id  Blog ID (default: current blog).
 * @param int $limit    Max users to return (1-1000). Default 200.
 * @return array<int, array{user_id: int, display_name: string, avatar_url: string, profile_url: string, marked_at: string}> Attendee data, newest mark first.
 */
function ec_users_get_event_attendees_full( int $event_id, int $blog_id = 0, int $limit = EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_DEFAULT ): array {
	global $wpdb;
	$limit = max(
		EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MIN,
		min( EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MAX, $limit )
	);

	if ( ! $blog_id ) {
		$blog_id = get_current_blog_id();
	}

	$table = extrachill_users_concert_tracking_table_name();

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT user_id, created_at FROM {$table} " // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted helper.
			. 'WHERE event_id = %d AND blog_id = %d ORDER BY created_at DESC, id DESC LIMIT %d',
			$event_id,
			$blog_id,
			$limit
		),
		ARRAY_A
	);

	$attendees = array();
	foreach ( (array) $rows as $row ) {
		$user = get_user_by( 'id', (int) $row['user_id'] );
		if ( ! $user ) {
			continue;
		}

		$profile_url = function_exists( 'extrachill_get_user_community_profile_url' )
			? (string) extrachill_get_user_community_profile_url( (int) $user->ID )
			: '';

		$attendees[] = array(
			'user_id'      => (int) $user->ID,
			'display_name' => (string) $user->display_name,
			'avatar_url'   => (string) get_avatar_url( $user->ID, array( 'size' => 48 ) ),
			'profile_url'  => $profile_url,
			'marked_at'    => (string) $row['created_at'],
		);
	}

	return $attendees;
}

// ─── Search Events for Marking ───────────────────────────────────────────────

/**
 * Build a FULLTEXT boolean prefilter for event title search.
 *
 * Returns a MATCH() AGAINST() clause over the `ft` alias requiring every
 * usable word of the query as a word prefix (`+word*`), or '' when the
 * table has no matching FULLTEXT index or the query has no word of at
 * least three characters (InnoDB's minimum token size) outside the default
 * stopwords. Callers still apply the exact title LIKE to the candidates.
 *
 * @param string $query       Raw search query.
 * @param string $posts_table Trusted posts table name.
 * @return string SQL clause or ''.
 */
function ec_users_build_title_prefilter( string $query, string $posts_table ): string {
	$words = ec_users_fulltext_prefix_words( $query );
	if ( empty( $words ) || ! ec_users_posts_table_has_fulltext( $posts_table ) ) {
		return '';
	}

	$boolean = implode(
		' ',
		array_map(
			static function ( $word ) {
				return '+' . $word . '*';
			},
			$words
		)
	);

	return "MATCH(ft.post_title, ft.post_excerpt, ft.post_content) AGAINST('" . esc_sql( $boolean ) . "' IN BOOLEAN MODE)";
}

/**
 * Split a query into FULLTEXT-safe words for a prefix prefilter.
 *
 * Tokenizes like InnoDB (letters, digits, underscore), drops tokens shorter
 * than three characters and InnoDB default stopwords, and strips every
 * boolean operator by construction.
 *
 * @param string $query Raw search query.
 * @return string[] Lowercase words.
 */
function ec_users_fulltext_prefix_words( string $query ): array {
	$stopwords = array( 'about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www' );
	$tokens    = preg_split( '/[^\p{L}\p{N}_]+/u', strtolower( $query ), -1, PREG_SPLIT_NO_EMPTY );
	$words     = array();
	foreach ( (array) $tokens as $token ) {
		if ( strlen( $token ) >= 3 && ! in_array( $token, $stopwords, true ) ) {
			$words[ $token ] = true;
		}
	}

	return array_keys( $words );
}

/**
 * Whether a posts table has the (post_title, post_excerpt, post_content)
 * FULLTEXT index the prefilter needs. Cached per table.
 *
 * @param string $posts_table Trusted posts table name.
 * @return bool
 */
function ec_users_posts_table_has_fulltext( string $posts_table ): bool {
	$cache_key = 'posts_fulltext_' . $posts_table;
	$cached    = wp_cache_get( $cache_key, 'extrachill-users' );
	if ( false !== $cached ) {
		return 'yes' === $cached;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table name; cached.
	$columns = $wpdb->get_col( "SHOW INDEX FROM {$posts_table} WHERE Index_type = 'FULLTEXT'", 4 );
	$columns = array_map( 'strtolower', (array) $columns );
	sort( $columns );
	$has = array( 'post_content', 'post_excerpt', 'post_title' ) === array_values( array_unique( $columns ) );

	wp_cache_set( $cache_key, $has ? 'yes' : 'no', 'extrachill-users', HOUR_IN_SECONDS );

	return $has;
}

/**
 * Most artist/venue terms the canonical matcher may contribute to one search.
 */
const EC_USERS_MARKING_TERM_MATCH_LIMIT = 10;

/**
 * Lowercase ASCII letters and digits of a query, everything else removed.
 *
 * "Stop Light", "stop-light" and "stoplight" all compact to "stoplight".
 *
 * @param string $text Raw text.
 * @return string
 */
function ec_users_compact_search_text( string $text ): string {
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	if ( function_exists( 'remove_accents' ) ) {
		$text = remove_accents( $text );
	}

	return (string) preg_replace( '/[^a-z0-9]+/', '', strtolower( $text ) );
}

/**
 * Space/punctuation-insensitive title match for event marking search.
 *
 * Returns a clause (with %s placeholders and their values) matching titles
 * whose letters and digits, ignoring spaces and punctuation between them,
 * contain the compacted query, so "stoplight" hits "Stop Light" titles and
 * "stop light" hits "Stoplight". A REGEXP over every title would scan all
 * events, so the clause only runs on candidates from the FULLTEXT index: a
 * word starting with the query's first three letters (that word starts the
 * match, whatever spacing follows). Without the index it returns no clause.
 *
 * @param string $query       Raw search query.
 * @param string $posts_table Trusted posts table name.
 * @return array{sql: string, prepare: string[]}|null Null when not applicable.
 */
function ec_users_build_compact_title_match( string $query, string $posts_table ): ?array {
	$compact = ec_users_compact_search_text( $query );
	if ( strlen( $compact ) < 4 ) {
		return null;
	}

	$compact = substr( $compact, 0, 64 );
	$anchor  = substr( $compact, 0, 3 );
	if ( array( $anchor ) !== ec_users_fulltext_prefix_words( $anchor ) || ! ec_users_posts_table_has_fulltext( $posts_table ) ) {
		return null;
	}

	// $compact is [a-z0-9] only, so no character needs regex escaping.
	$pattern = implode( '[^a-z0-9]*', str_split( $compact ) );

	return array(
		'sql'     => 'p.ID IN ( SELECT fc.ID FROM ' . $posts_table . ' fc WHERE MATCH(fc.post_title, fc.post_excerpt, fc.post_content) AGAINST(%s IN BOOLEAN MODE) AND LOWER(fc.post_title) REGEXP %s )',
		'prepare' => array( '+' . $anchor . '*', $pattern ),
	);
}

/**
 * Artist/venue term_taxonomy_ids matching a query, via extrachill-search.
 *
 * Uses the canonical matcher (extrachill_search_term_suggestions(), or the
 * extrachill/search-term-suggestions ability when the function is not loaded):
 * exact, normalized, prefix, collapsed and fuzzy tiers. Fuzzy matches are only
 * kept when nothing closer matched, so a typo resolves to its artist without
 * diluting real name matches.
 *
 * A multi-word query beyond the matcher's edit budget ("stop lite
 * observations" is three edits from "Stop Light Observations") falls back to
 * matching its words one by one and keeps terms that all words but one
 * reached. That costs a few extra (cached) matcher calls, only on queries
 * whose full form matched no term.
 *
 * @param string $query   Raw search query.
 * @param int    $blog_id Events blog ID.
 * @return int[]|null term_taxonomy_ids, or null when the matcher is
 *                    unavailable or cannot judge the query (callers fall back
 *                    to a term name LIKE).
 */
function ec_users_marking_matched_term_ids( string $query, int $blog_id ): ?array {
	/**
	 * Whether My Shows search resolves terms through extrachill-search.
	 *
	 * @param bool $enabled Default true.
	 */
	if ( ! apply_filters( 'extrachill_users_marking_use_term_matcher', true ) ) {
		return null;
	}

	// Too short for the matcher (see TermMatcher::MIN_QUERY_LENGTH): keep LIKE.
	if ( strlen( ec_users_compact_search_text( $query ) ) < 3 ) {
		return null;
	}

	$suggestions = ec_users_marking_term_suggestions( $query, $blog_id, EC_USERS_MARKING_TERM_MATCH_LIMIT );
	if ( null === $suggestions ) {
		return null;
	}

	$close = array();
	$fuzzy = array();
	foreach ( $suggestions as $tt_id => $tier ) {
		if ( 'fuzzy' === $tier ) {
			$fuzzy[] = $tt_id;
		} else {
			$close[] = $tt_id;
		}
	}
	if ( ! empty( $close ) || ! empty( $fuzzy ) ) {
		return empty( $close ) ? $fuzzy : $close;
	}

	// Word-by-word fallback for multi-word queries.
	$words = array_values(
		array_unique(
			array_filter(
				preg_split( '/\s+/', strtolower( $query ), -1, PREG_SPLIT_NO_EMPTY ),
				static fn( string $word ): bool => strlen( ec_users_compact_search_text( $word ) ) >= 4
			)
		)
	);
	if ( count( $words ) < 2 ) {
		return array();
	}
	$words = array_slice( $words, 0, 4 );

	$hits = array();
	foreach ( $words as $word ) {
		foreach ( array_keys( (array) ec_users_marking_term_suggestions( $word, $blog_id, 25 ) ) as $tt_id ) {
			$hits[ $tt_id ] = ( $hits[ $tt_id ] ?? 0 ) + 1;
		}
	}

	$needed = count( $words ) - 1;
	$ids    = array_keys( array_filter( $hits, static fn( int $count ): bool => $count >= $needed ) );

	return array_slice( array_map( 'intval', $ids ), 0, EC_USERS_MARKING_TERM_MATCH_LIMIT );
}

/**
 * Artist/venue suggestions from extrachill-search, keyed by term_taxonomy_id.
 *
 * @param string $query   Raw query.
 * @param int    $blog_id Events blog ID.
 * @param int    $limit   Maximum suggestions.
 * @return array<int,string>|null term_taxonomy_id => match tier, in rank
 *                                order; null when the matcher is unavailable.
 */
function ec_users_marking_term_suggestions( string $query, int $blog_id, int $limit ): ?array {
	$args = array(
		'taxonomies' => array( 'artist', 'venue' ),
		'blog_id'    => $blog_id,
		'limit'      => $limit,
	);

	if ( function_exists( 'extrachill_search_term_suggestions' ) ) {
		$suggestions = extrachill_search_term_suggestions( $query, $args );
	} else {
		// wp_get_ability() emits a _doing_it_wrong notice for unregistered
		// abilities, so check registration first and degrade silently.
		if ( ! function_exists( 'wp_has_ability' ) || ! function_exists( 'wp_get_ability' )
			|| ! wp_has_ability( 'extrachill/search-term-suggestions' ) ) {
			return null;
		}
		$ability = wp_get_ability( 'extrachill/search-term-suggestions' );
		if ( ! $ability ) {
			return null;
		}
		$suggestions = $ability->execute( array_merge( $args, array( 'query' => $query ) ) );
	}

	if ( ! is_array( $suggestions ) ) {
		return null;
	}

	$tiers = array();
	foreach ( $suggestions as $suggestion ) {
		if ( ! is_array( $suggestion ) || ! in_array( $suggestion['taxonomy'] ?? '', array( 'artist', 'venue' ), true ) ) {
			continue;
		}
		$tt_id = (int) ( $suggestion['term_taxonomy_id'] ?? 0 );
		if ( $tt_id > 0 && ! isset( $tiers[ $tt_id ] ) ) {
			$tiers[ $tt_id ] = (string) ( $suggestion['match'] ?? '' );
		}
	}

	return $tiers;
}

/**
 * Search events for the My Shows quick-add search feature.
 *
 * Returns published events matching the query against:
 *   - event post title (word prefixes, plus a space/punctuation-insensitive
 *     form so "stoplight" finds "Stop Light")
 *   - artist and venue terms resolved by extrachill-search's canonical
 *     matcher (typo tolerant), or a term name LIKE when it is not active
 *
 * scoped to a period: `past` (default), `upcoming`, or `all`. The `upcoming`
 * condition reuses the canonical `active` fragment (anything not yet ended,
 * including ongoing events) to stay consistent with the Upcoming history tab.
 * `all` omits the timing clause. Results are ordered start ASC for
 * `upcoming`/`all` (soonest first) and DESC for `past` (most recent first).
 *
 * Empty query returns no results. The frontend should render a prompt
 * encouraging the user to type a query. See extrachill-events#130 — the
 * previous default of "most recent past events" pretended to be relevant
 * suggestions but was just the global event firehose with zero relation
 * to the user.
 *
 * Each returned event includes `is_marked` and `timing` for the given user so
 * the UI can render a "+ Mark Attended" / "✓ Tracked" (or "I'm going" /
 * "✓ Going") state immediately.
 *
 * @param int   $user_id User ID (for is_marked computation).
 * @param array $args {
 *     Search arguments.
 *     @type string $query     Search query. Empty returns no results.
 *     @type string $period    `past`, `upcoming`, or `all`. Default `past`.
 *     @type int    $page      1-indexed page number. Default 1.
 *     @type int    $per_page  Results per page. Default 20.
 *     @type int    $blog_id   Blog ID. Defaults to events blog.
 * }
 * @return array{ events: array, total: int, pages: int, page: int }
 */
function ec_users_search_events_for_marking( int $user_id, array $args = array() ): array {
	global $wpdb;

	$defaults = array(
		'query'    => '',
		'period'   => 'past',
		'page'     => 1,
		'per_page' => 20,
		'blog_id'  => 0,
	);

	$args = wp_parse_args( $args, $defaults );

	$query  = trim( (string) $args['query'] );
	$period = in_array( $args['period'], array( 'past', 'upcoming', 'all' ), true ) ? $args['period'] : 'past';
	$page   = max( 1, (int) $args['page'] );

	// When the query is empty, return no results. The 'most recent past events'
	// the old default returned had zero relation to the user — it pretended to be
	// 'suggestions' but was just the global event firehose. The frontend renders
	// an InlineStatus prompt instead. See extrachill-events#130.
	if ( '' === $query ) {
		return array(
			'events' => array(),
			'total'  => 0,
			'pages'  => 0,
			'page'   => $page,
		);
	}

	$per_page = max( 1, min( 100, (int) $args['per_page'] ) );
	$blog_id  = $args['blog_id'] ? (int) $args['blog_id'] : ec_users_get_events_blog_id();

	$events_prefix = $wpdb->get_blog_prefix( $blog_id );
	$posts_table   = $events_prefix . 'posts';
	$dates_table   = $events_prefix . 'datamachine_event_dates';
	$tr_table      = $events_prefix . 'term_relationships';
	$tt_table      = $events_prefix . 'term_taxonomy';
	$terms_table   = $events_prefix . 'terms';

	$now_mysql   = ec_users_get_events_now( $blog_id );
	$timing_case = ec_users_build_event_timing_case( $now_mysql );

	$where   = array(
		"p.post_type = 'data_machine_events'",
		"p.post_status = 'publish'",
	);
	$prepare = array();

	if ( 'all' !== $period ) {
		// `upcoming` reuses the canonical `active` fragment so ongoing events
		// remain findable, matching the Upcoming history tab in
		// ec_users_get_user_events().
		$timing_condition = ec_users_build_event_timing_condition( 'upcoming' === $period ? 'active' : 'past', $now_mysql );
		$where[]          = $timing_condition['where'];
		$prepare          = array_merge( $prepare, $timing_condition['prepare'] );
	}

	$like = '%' . $wpdb->esc_like( $query ) . '%';

	/*
	 * Title matches: a bare `post_title LIKE '%q%'` scans every event row
	 * (7s+ on 329k events). When the posts table has its FULLTEXT index,
	 * narrow candidates with a boolean word-prefix match first, then apply
	 * the same LIKE to that small set. Term matches resolve the matching
	 * artist/venue terms once (uncorrelated IN) instead of a correlated subquery per row.
	 */
	$title_prefilter = ec_users_build_title_prefilter( $query, $posts_table );
	if ( '' !== $title_prefilter ) {
		$title_sql = 'p.ID IN ( SELECT ft.ID FROM ' . $posts_table . ' ft WHERE ' . $title_prefilter . ' AND ft.post_title LIKE %s )';
	} else {
		$title_sql = 'p.post_title LIKE %s';
	}

	$match_sql = array( $title_sql );
	$prepare[] = $like;

	$compact_title = ec_users_build_compact_title_match( $query, $posts_table );
	if ( null !== $compact_title ) {
		$match_sql[] = $compact_title['sql'];
		$prepare     = array_merge( $prepare, $compact_title['prepare'] );
	}

	// Terms: extrachill-search owns matching; LIKE only when it is unavailable.
	$term_tt_ids = ec_users_marking_matched_term_ids( $query, $blog_id );
	if ( null === $term_tt_ids ) {
		$match_sql[] = 'p.ID IN (
			SELECT tr2.object_id
			FROM ' . $tr_table . ' tr2
			INNER JOIN ' . $tt_table . ' tt2 ON tr2.term_taxonomy_id = tt2.term_taxonomy_id
			INNER JOIN ' . $terms_table . ' t2 ON tt2.term_id = t2.term_id
			WHERE tt2.taxonomy IN (\'artist\', \'venue\')
			  AND t2.name LIKE %s
		)';
		$prepare[]   = $like;
	} elseif ( ! empty( $term_tt_ids ) ) {
		$match_sql[] = 'p.ID IN ( SELECT tr2.object_id FROM ' . $tr_table . ' tr2 WHERE tr2.term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $term_tt_ids ), '%d' ) ) . ') )';
		$prepare     = array_merge( $prepare, $term_tt_ids );
	}

	$where[] = '(' . implode( ' OR ', $match_sql ) . ')';

	$where_sql = implode( ' AND ', $where );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from trusted prefix; placeholders inside $where_sql matched in $prepare.
	$count_sql = $wpdb->prepare(
		"SELECT COUNT(DISTINCT p.ID)
		FROM {$posts_table} p
		INNER JOIN {$dates_table} ed ON p.ID = ed.post_id
		WHERE {$where_sql}",
		...$prepare
	);
	$total     = (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	// phpcs:enable

	$pages  = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;
	$page   = $pages > 0 ? min( $page, $pages ) : 1;
	$offset = ( $page - 1 ) * $per_page;

	if ( 0 === $total ) {
		return array(
			'events' => array(),
			'total'  => 0,
			'pages'  => 0,
			'page'   => $page,
		);
	}

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names from trusted prefix; placeholders inside $where_sql matched in $prepare.
	$order_sql = 'past' === $period ? 'DESC' : 'ASC';
	$rows_sql  = $wpdb->prepare(
		"SELECT p.ID AS post_id, p.post_title, DATE(ed.start_datetime) AS event_date, {$timing_case['sql']} AS timing
		FROM {$posts_table} p
		INNER JOIN {$dates_table} ed ON p.ID = ed.post_id
		WHERE {$where_sql}
		GROUP BY p.ID
		ORDER BY ed.start_datetime {$order_sql}
		LIMIT %d OFFSET %d",
		...array_merge( $timing_case['prepare'], $prepare, array( $per_page, $offset ) )
	);
	$rows      = $wpdb->get_results( $rows_sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	// phpcs:enable

	if ( empty( $rows ) ) {
		return array(
			'events' => array(),
			'total'  => $total,
			'pages'  => $pages,
			'page'   => $page,
		);
	}

	// Switch to events blog for taxonomy queries and is_marked checks (blog_id scoped).
	$switched     = false;
	$current_blog = get_current_blog_id();
	if ( $current_blog !== $blog_id ) {
		switch_to_blog( $blog_id );
		$switched = true;
	}

	$events = array();
	try {
		foreach ( $rows as $row ) {
			$post_id = (int) $row['post_id'];
			$post    = get_post( $post_id );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$enriched              = ec_users_build_show_data( $post, $row );
			$enriched['post_id']   = $post_id;
			$enriched['is_marked'] = $user_id > 0
				? ec_users_is_event_marked( $user_id, $post_id, $blog_id )
				: false;

			$events[] = $enriched;
		}
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}

	return array(
		'events' => $events,
		'total'  => $total,
		'pages'  => $pages,
		'page'   => $page,
	);
}

/**
 * Set or clear a user's private rating of a show they attended.
 *
 * Ratings are personal: they live on the user's own attendance record and
 * are read back only by that user (ec_users_get_show_ratings()). A show can
 * be rated once it is past and the user has marked it. Unmarking the show
 * deletes the record, and the rating with it.
 *
 * A stored 1–5 rating emits `show_rating_saved` with its source so the My
 * Shows UI and the post-show email are counted the same way. The rating value
 * stays out of analytics.
 *
 * @param int    $user_id  User ID.
 * @param int    $event_id Event post ID.
 * @param int    $blog_id  Blog ID (default: canonical Events site).
 * @param int    $rating   1–5 to set, 0 to clear.
 * @param string $source   Where the rating came from: my_shows|email.
 * @return int|WP_Error The stored rating (0 when cleared), or an error.
 */
function ec_users_set_show_rating( int $user_id, int $event_id, int $blog_id, int $rating, string $source = 'my_shows' ) {
	global $wpdb;

	if ( $rating < 0 || $rating > 5 ) {
		return new WP_Error( 'invalid_rating', __( 'Ratings go from 1 to 5 stars.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$validated_blog_id = ec_users_validate_event_target( $event_id, $blog_id );
	if ( is_wp_error( $validated_blog_id ) ) {
		return $validated_blog_id;
	}
	$blog_id = $validated_blog_id;

	if ( ! ec_users_is_event_marked( $user_id, $event_id, $blog_id ) ) {
		return new WP_Error( 'show_not_attended', __( 'Add this show to your shows before rating it.', 'extrachill-users' ), array( 'status' => 403 ) );
	}

	if ( 'past' !== ec_users_get_event_timing( $event_id, $blog_id ) ) {
		return new WP_Error( 'show_not_past', __( 'You can rate a show once it has happened.', 'extrachill-users' ), array( 'status' => 400 ) );
	}

	$table = extrachill_users_concert_tracking_table_name();
	$where = array(
		'user_id'  => $user_id,
		'event_id' => $event_id,
		'blog_id'  => $blog_id,
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table owned by this plugin.
	$updated = $rating > 0
		? $wpdb->update( $table, array( 'rating' => $rating ), $where, array( '%d' ), array( '%d', '%d', '%d' ) )
		: $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET rating = NULL WHERE user_id = %d AND event_id = %d AND blog_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
				$user_id,
				$event_id,
				$blog_id
			)
		);

	if ( false === $updated ) {
		return new WP_Error( 'rating_database_error', __( 'Your rating could not be saved.', 'extrachill-users' ), array( 'status' => 500 ) );
	}

	if ( $rating > 0 && function_exists( 'ec_users_emit_attendance_event' ) ) {
		ec_users_emit_attendance_event(
			'EC_ANALYTICS_EVENT_SHOW_RATING_SAVED',
			array(
				'user_id'  => $user_id,
				'event_id' => $event_id,
				'blog_id'  => $blog_id,
				'source'   => 'email' === $source ? 'email' : 'my_shows',
			)
		);
	}

	return $rating;
}

/**
 * A user's own private ratings for a set of shows.
 *
 * @param int   $user_id   User ID.
 * @param int[] $event_ids Event post IDs.
 * @param int   $blog_id   Blog ID (default: canonical Events site).
 * @return array<int,int> event_id => rating, rated shows only.
 */
function ec_users_get_show_ratings( int $user_id, array $event_ids, int $blog_id = 0 ): array {
	global $wpdb;

	$event_ids = array_values( array_unique( array_filter( array_map( 'intval', $event_ids ) ) ) );
	if ( $user_id <= 0 || empty( $event_ids ) ) {
		return array();
	}

	$blog_id      = $blog_id ? $blog_id : ec_users_get_events_blog_id();
	$table        = extrachill_users_concert_tracking_table_name();
	$placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Trusted table name and generated %d placeholders.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT event_id, rating FROM {$table} WHERE user_id = %d AND blog_id = %d AND rating IS NOT NULL AND event_id IN ({$placeholders})",
			...array_merge( array( $user_id, $blog_id ), $event_ids )
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

	$ratings = array();
	foreach ( (array) $rows as $row ) {
		$ratings[ (int) $row->event_id ] = (int) $row->rating;
	}

	return $ratings;
}

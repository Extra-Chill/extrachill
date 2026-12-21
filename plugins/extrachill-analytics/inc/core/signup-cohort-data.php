<?php
/**
 * Identity and observation reads for signup cohorts.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collect signup events, with a user_registered fallback for attributed accounts
 * whose email-only registration event has not yet fired.
 *
 * @param string $start Inclusive UTC start.
 * @param string $end Exclusive UTC end.
 * @return array|WP_Error
 */
function extrachill_analytics_signup_registrations( string $start, string $end ) {
	global $wpdb;
	$human = extrachill_analytics_human_events_sql();
	// Read bot registrations too, solely to prevent a usermeta fallback from re-admitting them.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Shared fixed human predicate.
			"SELECT id, user_id, visitor_id, blog_id, event_data, source_url, created_at, {$human} AS human
			 FROM %i WHERE event_type = %s AND created_at >= %s AND created_at < %s ORDER BY created_at, id",
			extrachill_analytics_events_table(),
			EC_ANALYTICS_EVENT_USER_REGISTRATION,
			$start,
			$end
		)
	);
	if ( $wpdb->last_error ) {
		return extrachill_analytics_signup_read_error();
	}

	$accounts = get_users(
		array(
			'blog_id'    => 0,
			'date_query' => array(
				array(
					'after'     => $start,
					'before'    => $end,
					'inclusive' => true,
				),
			),
			'meta_key'   => 'registration_source', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded by registration date.
		)
	);
	$events   = array();
	$visitors = array();
	foreach ( $rows as $row ) {
		$data = json_decode( (string) $row->event_data, true );
		$user = (int) ( $data['user_id'] ?? $row->user_id );
		$key  = $user > 0 ? "user:{$user}" : "event:{$row->id}";
		// Use the original event for attribution, never a later claim or duplicate.
		$events[ $key ] ??= $row;
		if ( '' !== (string) $row->visitor_id ) {
			$visitors[ $row->visitor_id ][ $key ] = true;
		}
	}
	foreach ( $accounts as $account ) {
		$events[ 'user:' . $account->ID ] ??= null;
	}

	$signups = array();
	foreach ( $events as $key => $row ) {
		if ( null !== $row && ! (bool) $row->human ) {
			continue;
		}
		$user_id = str_starts_with( $key, 'user:' ) ? (int) substr( $key, 5 ) : 0;
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		$date    = $user && ! empty( $user->user_registered ) && '0000-00-00 00:00:00' !== $user->user_registered ? $user->user_registered : ( $row->created_at ?? '' );
		if ( $date < $start || $date >= $end ) {
			continue;
		}
		$data   = json_decode( (string) ( $row->event_data ?? '' ), true );
		$source = sanitize_key( (string) ( $data['source'] ?? ( $user ? get_user_meta( $user_id, 'registration_source', true ) : '' ) ) );
		$method = sanitize_key( (string) ( $data['method'] ?? ( $user ? get_user_meta( $user_id, 'registration_method', true ) : '' ) ) );
		$source = '' === $source ? 'unknown' : $source;
		$url    = (string) ( $row->source_url ?? ( $user ? get_user_meta( $user_id, 'registration_page', true ) : '' ) );
		$paths  = extrachill_analytics_signup_paths( $source, $method, $url, (int) ( $row->blog_id ?? 0 ), $user_id );
		$vid    = (string) ( $row->visitor_id ?? '' );
		if ( count( $visitors[ $vid ] ?? array() ) > 1 ) {
			$vid = '';
		}

		$signups[] = array(
			'user_id'    => $user_id,
			'visitor_id' => $vid,
			'time'       => (int) strtotime( $date . ' UTC' ),
			'source'     => $source,
			'url'        => $url,
			'event_id'   => ( $row->created_at ?? '' ) === $date ? (int) $row->id : 0,
			'spam_shape' => $user && extrachill_analytics_signup_has_spam_shape( $user ),
		) + $paths;
	}
	return $signups;
}

/**
 * Fetch activity by indexed user and visitor IDs in separate reads. Only
 * spam-shaped signups need the extra, indexed check for pre-signup history.
 *
 * @param array  $batch Signup contexts.
 * @param string $end Exclusive UTC end.
 * @return array|WP_Error
 */
function extrachill_analytics_signup_activity( array $batch, string $end ) {
	global $wpdb;
	$times = array_column( $batch, 'time' );
	if ( ! $times ) {
		return array();
	}
	$human = extrachill_analytics_human_events_sql();
	$start = gmdate( 'Y-m-d H:i:s', min( $times ) );
	$index = array();
	foreach ( array(
		'user_id'    => '%d',
		'visitor_id' => '%s',
	) as $column => $format ) {
		$ids = array_values( array_unique( array_filter( array_column( $batch, $column ) ) ) );
		if ( ! $ids ) {
			continue;
		}
		$slots = implode( ', ', array_fill( 0, count( $ids ), $format ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Fixed identity columns, shared fixed predicate and generated placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, event_type, event_data, user_id, visitor_id, created_at FROM %i
				 WHERE {$column} IN ({$slots}) AND created_at >= %s AND created_at < %s AND {$human}
				 AND event_type NOT IN (%s, %s, %s)",
				array_merge( array( extrachill_analytics_events_table() ), $ids, array( $start, $end, EC_ANALYTICS_EVENT_USER_REGISTRATION, EC_ANALYTICS_EVENT_EMAIL_SENT, EC_ANALYTICS_EVENT_EMAIL_FAILED ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		if ( $wpdb->last_error ) {
			return extrachill_analytics_signup_read_error();
		}
		foreach ( $rows as $row ) {
			$index[ $column ][ $row->$column ][ $row->id ] = $row;
		}
	}

	foreach ( $batch as $signup ) {
		$vid = $signup['visitor_id'];
		if ( ! $signup['spam_shape'] || '' === $vid ) {
			continue;
		}
		$index['history'][ $vid ] = (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i WHERE visitor_id = %s AND created_at < %s AND event_type = %s AND {$human} LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Shared fixed human predicate.
				extrachill_analytics_events_table(),
				$vid,
				gmdate( 'Y-m-d H:i:s', $signup['time'] ),
				EC_ANALYTICS_EVENT_PAGEVIEW
			)
		);
		if ( $wpdb->last_error ) {
			return extrachill_analytics_signup_read_error();
		}
	}

	return $index;
}

/**
 * Compute activity once per signup. Intentional milestones can happen within
 * signup; a return (including email-UTM) cannot.
 *
 * @param array $signup Signup context.
 * @param array $index Batch event index.
 * @param int   $as_of Exclusive UTC cutoff.
 * @return array
 */
function extrachill_analytics_signup_observations( array $signup, array $index, int $as_of ): array {
	$user_id = $signup['user_id'];
	$vid     = $signup['visitor_id'];
	$rows    = $index['user_id'][ $user_id ] ?? array();
	foreach ( $index['visitor_id'][ $vid ] ?? array() as $id => $row ) {
		if ( ! $row->user_id || $user_id === (int) $row->user_id ) {
			$rows[ $id ] = $row;
		}
	}
	usort( $rows, static fn( $a, $b ) => array( $a->created_at, (int) $a->id ) <=> array( $b->created_at, (int) $b->id ) );
	$signup['has_history'] = $index['history'][ $vid ] ?? false;
	return extrachill_analytics_observe_signup_events( $signup, $rows, $as_of );
}

/**
 * Normalize chronological events for the shared milestone predicates.
 *
 * @param array $signup Signup context.
 * @param array $rows Ordered event rows.
 * @param int   $as_of Exclusive UTC cutoff.
 * @return array Signup observations.
 */
function extrachill_analytics_observe_signup_events( array $signup, array $rows, int $as_of ): array {
	$user_id = $signup['user_id'];
	$last    = $user_id > 0 ? (int) get_user_meta( $user_id, 'last_active', true ) : 0;
	$cutoff  = $signup['time'] + 30 * MINUTE_IN_SECONDS;
	$signup += array(
		'last_return'     => $last > $cutoff && $last < $as_of ? $last : 0,
		'first_return_at' => null,
		'email_return_at' => null,
		'events'          => array(),
		'as_of'           => $as_of,
	);
	foreach ( $rows as $row ) {
		$time = (int) strtotime( $row->created_at . ' UTC' );
		if ( $time >= $as_of || $time < $signup['time'] || ( $time === $signup['time'] && (int) $row->id < $signup['event_id'] ) ) {
			continue;
		}
		$data = json_decode( (string) $row->event_data, true );
		if ( in_array( $row->event_type, array( EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED, EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED ), true ) && (int) ( $data['user_id'] ?? $user_id ) !== $user_id ) {
			continue;
		}
		$signup['events'][] = array(
			'type' => $row->event_type,
			'data' => is_array( $data ) ? $data : array(),
			'time' => $time,
		);
		if ( $time > $cutoff ) {
			$signup['last_return']       = max( $signup['last_return'], $time );
			$signup['first_return_at'] ??= $time;
			if ( EC_ANALYTICS_EVENT_PAGEVIEW === $row->event_type && 'email' === ( $data['utm_medium'] ?? '' ) ) {
				$signup['email_return_at'] ??= $time;
			}
		}
	}
	$signup['returned']     = $signup['last_return'] > 0;
	$signup['email_return'] = null !== $signup['email_return_at'];
	return $signup;
}

/** @return WP_Error Generic read error without leaking SQL or account details. */
function extrachill_analytics_signup_read_error(): WP_Error {
	return new WP_Error( 'signup_cohort_read_failed', __( 'Could not read signup cohort data.', 'extrachill-analytics' ), array( 'status' => 500 ) );
}

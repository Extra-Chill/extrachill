<?php
/**
 * Path-specific signup milestone predicates.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Check whether every event in a milestone prefix appeared in order.
 *
 * @param array    $signup Signup observations.
 * @param string[] $types Ordered event types.
 * @return int|false Completion timestamp or false.
 */
function extrachill_analytics_signup_ordered_events( array $signup, array $types ): int|false {
	$next = 0;
	foreach ( $signup['events'] as $event ) {
		if ( $event['type'] === $types[ $next ] && count( $types ) === ++$next ) {
			return $event['time'];
		}
	}
	return false;
}

/**
 * Count accepted submissions, ignoring validation errors and blocked attempts.
 *
 * @param array $signup Signup observations.
 * @return int|false Completion timestamp or false.
 */
function extrachill_analytics_signup_repeat_submission( array $signup ): int|false {
	$count = 0;
	foreach ( $signup['events'] as $event ) {
		if ( EC_ANALYTICS_EVENT_SUBMISSION_RESULT === $event['type'] && 'ok' === ( $event['data']['outcome'] ?? '' ) && ++$count >= 2 ) {
			return $event['time'];
		}
	}
	return false;
}

/**
 * Check for a second-day return or a published bbPress topic/reply.
 *
 * @param array $signup Signup observations.
 * @return int|bool Completion timestamp, true if undated, or false.
 */
function extrachill_analytics_signup_community_reached( array $signup ): int|bool {
	foreach ( $signup['events'] as $event ) {
		if ( $event['time'] >= $signup['time'] + DAY_IN_SECONDS || in_array( $event['type'], array( EC_ANALYTICS_EVENT_COMMUNITY_TOPIC_CREATED, EC_ANALYTICS_EVENT_COMMUNITY_REPLY_CREATED ), true ) ) {
			return $event['time'];
		}
	}
	if ( $signup['last_return'] >= $signup['time'] + DAY_IN_SECONDS ) {
		return $signup['last_return'];
	}
	$community = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'community' ) : 0;
	if ( ! $community || ! $signup['user_id'] ) {
		return false;
	}
	$switched = get_current_blog_id() !== $community;
	if ( $switched ) {
		switch_to_blog( $community );
	}
	try {
		return (bool) get_posts(
			array(
				'post_type'   => array( 'topic', 'reply' ),
				'post_status' => 'publish',
				'author'      => $signup['user_id'],
				'fields'      => 'ids',
				'numberposts' => 1,
				'date_query'  => array(
					'column' => 'post_date_gmt',
					array(
						'after'     => gmdate( 'Y-m-d H:i:s', $signup['time'] ),
						'inclusive' => true,
					),
					array( 'before' => gmdate( 'Y-m-d H:i:s', $signup['as_of'] ) ),
				),
			)
		);
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * Check for confirmation or a pageview before the signup show's start.
 *
 * @param array $signup Signup observations.
 * @return int|bool Completion timestamp, true if undated, or false.
 */
function extrachill_analytics_signup_attendance_reached( array $signup ): int|bool {
	$event_id = 0;
	$blog_id  = 0;
	foreach ( $signup['events'] as $event ) {
		if ( EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED === $event['type'] && ! $event_id && $event['time'] <= $signup['time'] + 30 * MINUTE_IN_SECONDS ) {
			$event_id = (int) ( $event['data']['event_id'] ?? 0 );
			$blog_id  = (int) ( $event['data']['blog_id'] ?? 0 );
		}
	}

	if ( ! $blog_id && function_exists( 'ec_users_get_events_blog_id' ) ) {
		$blog_id = ec_users_get_events_blog_id();
	}
	$start = null;
	$mark  = false;
	if ( $blog_id ) {
		$switched = get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		try {
			$event_id = $event_id ? $event_id : (int) url_to_postid( $signup['url'] );
			if ( $event_id || 'event_rsvp' === $signup['source'] ) {
				$mark = extrachill_analytics_signup_has_rsvp_mark( $signup, $blog_id, $event_id );
			}
			$start = $event_id && function_exists( 'ec_users_reminder_event_start_timestamp' ) ? ec_users_reminder_event_start_timestamp( $event_id, $blog_id ) : null;
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}
	foreach ( $signup['events'] as $event ) {
		$confirmed = in_array( $event['type'], array( EC_ANALYTICS_EVENT_ATTENDANCE_MARKED, EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED ), true );
		if ( $confirmed && ( ! $event_id || ( (int) ( $event['data']['event_id'] ?? 0 ) === $event_id && (int) ( $event['data']['blog_id'] ?? 0 ) === $blog_id ) ) ) {
			return $event['time'];
		}
		if ( $start && EC_ANALYTICS_EVENT_PAGEVIEW === $event['type'] && $event['time'] > $signup['time'] + 30 * MINUTE_IN_SECONDS && $event['time'] < $start ) {
			return $event['time'];
		}
	}
	return $mark;
}

/**
 * Guest RSVP and email confirmation persist the mark even without an
 * attributable analytics event. For RSVP without a show ID, only look in the
 * signup session.
 *
 * @param array $signup Signup observations.
 * @param int   $blog_id Events site.
 * @param int   $event_id Signup show if known.
 * @return bool
 */
function extrachill_analytics_signup_has_rsvp_mark( array $signup, int $blog_id, int $event_id ): bool {
	global $wpdb;
	if ( ! $signup['user_id'] || ! function_exists( 'extrachill_users_concert_tracking_table_name' ) ) {
		return false;
	}
	$until = $event_id ? $signup['as_of'] : min( $signup['as_of'], $signup['time'] + 30 * MINUTE_IN_SECONDS + 1 );
	return (bool) $wpdb->get_var(
		$wpdb->prepare(
			'SELECT 1 FROM %i WHERE user_id = %d AND blog_id = %d AND (%d = 0 OR event_id = %d) AND created_at >= %s AND created_at < %s LIMIT 1',
			extrachill_users_concert_tracking_table_name(),
			$signup['user_id'],
			$blog_id,
			$event_id,
			$event_id,
			gmdate( 'Y-m-d H:i:s', $signup['time'] ),
			gmdate( 'Y-m-d H:i:s', $until )
		)
	);
}

/**
 * The contest records votes before resolving an account. Match the original
 * vote near registration, not an entrant-only signup or a later vote.
 *
 * @param array $signup Signup observations.
 * @return int|false Completion timestamp or false.
 */
function extrachill_analytics_signup_contest_reached( array $signup ): int|false {
	if ( ! $signup['returned'] || ! $signup['user_id'] ) {
		return false;
	}
	$user = get_userdata( $signup['user_id'] );
	if ( ! $user || ! $user->user_email ) {
		return false;
	}
	$main     = (int) get_main_site_id();
	$switched = $main > 0 && get_current_blog_id() !== $main;
	if ( $switched ) {
		switch_to_blog( $main );
	}
	try {
		$votes = get_comments(
			array(
				'author_email' => $user->user_email,
				'type'         => 'image_vote',
				'status'       => 'approve',
				'date_query'   => array(
					'column' => 'comment_date_gmt',
					array(
						'after'     => gmdate( 'Y-m-d H:i:s', $signup['time'] - 30 * MINUTE_IN_SECONDS ),
						'inclusive' => true,
					),
					array( 'before' => gmdate( 'Y-m-d H:i:s', min( $signup['time'] + 1, $signup['as_of'] ) ) ),
				),
			)
		);
		if ( ! is_array( $votes ) ) {
			return false;
		}
		foreach ( $votes as $vote ) {
			if ( ! $vote instanceof WP_Comment ) {
				continue;
			}
			$instance = (string) get_comment_meta( (int) $vote->comment_ID, 'instance_id', true );
			if ( preg_match( '/^(.+):entry-\d+$/D', $instance, $matches )
				&& function_exists( 'extrachill_content_blocks_photo_contest_get_settings' )
				&& extrachill_content_blocks_photo_contest_get_settings( (int) $vote->comment_post_ID, $matches[1] ) ) {
				return $signup['first_return_at'] ?? $signup['last_return'];
			}
		}
		return false;
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

<?php
/**
 * Aggregate network-wide, post-registration engagement.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Map entry paths to ordered milestone predicates. Exact paths override sources.
 * Predicates receive the signup context and return whether the step was reached.
 *
 * @return array<string,array<string,callable>>
 */
function extrachill_analytics_signup_next_steps(): array {
	$attend = array( 'attendance_confirmed_or_pre_show_return' => 'extrachill_analytics_signup_attendance_reached' );
	$email  = array( 'email_utm_return' => static fn( $signup ) => $signup['email_return'] );
	$forum  = array( 'topic_reply_or_second_day_return' => 'extrachill_analytics_signup_community_reached' );
	$steps  = array(
		'event_attendance'   => $attend,
		'event_rsvp'         => $attend,
		'local_scene_digest' => $email,
		'venue_show_updates' => $email,
		'web/artist'         => array(
			'artist_profile_created'       => static fn( $signup ) => extrachill_analytics_signup_ordered_events( $signup, array( EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED ) ),
			'artist_profile_first_publish' => static fn( $signup ) => extrachill_analytics_signup_ordered_events( $signup, array( EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED, EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH ) ),
			'artist_link_page_saved'       => static fn( $signup ) => extrachill_analytics_signup_ordered_events( $signup, array( EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED, EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH, EC_ANALYTICS_EVENT_ARTIST_LINK_PAGE_SAVED ) ),
		),
		'event_submission'   => array( 'second_submission' => 'extrachill_analytics_signup_repeat_submission' ),
		'community'          => $forum,
		'web'                => $forum,
		'photo_contest'      => array( 'post_contest_vote_return' => 'extrachill_analytics_signup_contest_reached' ),
	);

	return apply_filters( 'extrachill_analytics_signup_next_steps', $steps );
}

/**
 * Read a signup report as of a UTC timestamp (the ability uses the current time).
 *
 * @param array    $input Weeks and optional source or exact entry path.
 * @param int|null $as_of Observation cutoff.
 * @return array|WP_Error
 */
function extrachill_analytics_compute_signup_cohorts( $input, ?int $as_of = null ) {
	$as_of  = $as_of ?? time();
	$weeks  = min( 52, max( 1, (int) ( $input['weeks'] ?? 8 ) ) );
	$source = strtolower( trim( (string) ( $input['source'] ?? '' ) ) );
	$since  = (int) strtotime( 'monday this week 00:00:00 UTC', $as_of ) - ( $weeks - 1 ) * WEEK_IN_SECONDS;
	$end    = gmdate( 'Y-m-d H:i:s', $as_of );
	$start  = gmdate( 'Y-m-d H:i:s', $since );
	$days   = array( 1, 7, 14, 28 );
	$steps  = extrachill_analytics_signup_next_steps();
	$groups = array();

	$signups = extrachill_analytics_signup_registrations( $start, $end );
	if ( is_wp_error( $signups ) ) {
		return $signups;
	}

	if ( '' !== $source ) {
		$signups = array_filter( $signups, static fn( $signup ) => in_array( $source, array( $signup['source'], $signup['entry_path'], $signup['funnel'] ), true ) );
	}

	foreach ( array_chunk( $signups, 100 ) as $batch ) {
		$events = extrachill_analytics_signup_activity( $batch, $end );
		if ( is_wp_error( $events ) ) {
			return $events;
		}

		foreach ( $batch as $signup ) {
			$signup  = extrachill_analytics_signup_observations( $signup, $events, $as_of );
			$path    = $signup['entry_path'];
			$suspect = extrachill_analytics_signup_is_suspect( $signup['spam_shape'], $signup['has_history'], $signup['returned'] );
			$week    = (int) strtotime( 'monday this week 00:00:00 UTC', $signup['time'] );
			$key     = gmdate( 'Y-m-d', $week ) . '|' . $path . '|' . $signup['funnel'] . '|' . (int) $suspect;
			$rules   = $steps[ $path ] ?? $steps[ $signup['funnel'] ] ?? $steps[ $signup['source'] ] ?? array();
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'cohort_week_start' => gmdate( 'Y-m-d', $week ),
					'entry_path'        => $path,
					'funnel'            => $signup['funnel'],
					'cohort_size'       => 0,
					'suspect'           => $suspect,
					'email_utm_returns' => 0,
					'next_steps'        => array(),
				);
				foreach ( $days as $day ) {
					$groups[ $key ][ "d{$day}" ] = extrachill_analytics_weekly_cohort_is_mature( $week, $as_of, $day ) ? 0 : null;
				}
			}

			++$groups[ $key ]['cohort_size'];
			$groups[ $key ]['email_utm_returns'] += (int) $signup['email_return'];
			foreach ( $days as $day ) {
				if ( isset( $groups[ $key ][ "d{$day}" ] ) && $signup['last_return'] >= $signup['time'] + $day * DAY_IN_SECONDS ) {
					++$groups[ $key ][ "d{$day}" ];
				}
			}
			$progressing = true;
			foreach ( $rules as $step => $reached ) {
				$groups[ $key ]['next_steps'][ $step ] ??= array(
					'reached'      => 0,
					'not_reached'  => 0,
					'dropped_here' => 0,
				);
				if ( $progressing && $reached( $signup ) ) {
					++$groups[ $key ]['next_steps'][ $step ]['reached'];
					continue;
				}
				++$groups[ $key ]['next_steps'][ $step ]['not_reached'];
				$groups[ $key ]['next_steps'][ $step ]['dropped_here'] += (int) $progressing;
				$progressing = false;
			}
		}
	}

	return extrachill_analytics_signup_report( $groups, $days, $start, $end, $weeks, $source );
}

/**
 * Finalize rates, isolate suspects, and rank absolute first-missed steps.
 *
 * @param array  $groups Raw aggregate rows.
 * @param int[]  $days Retention horizons.
 * @param string $start UTC window start.
 * @param string $end UTC window end.
 * @param int    $weeks Number of weeks.
 * @param string $source Source filter.
 * @return array
 */
function extrachill_analytics_signup_report( array $groups, array $days, string $start, string $end, int $weeks, string $source ): array {
	ksort( $groups );
	$report = array(
		'weeks'            => $weeks,
		'source'           => $source,
		'since'            => $start,
		'as_of'            => $end,
		'cohorts'          => array(),
		'suspect'          => array(
			'cohort_size' => 0,
			'cohorts'     => array(),
		),
		'biggest_drop_off' => null,
	);
	$losses = array();
	foreach ( $groups as $group ) {
		foreach ( $days as $day ) {
			$key = "d{$day}";
			if ( null !== $group[ $key ] ) {
				$group[ $key ] = round( $group[ $key ] / $group['cohort_size'], 4 );
			}
		}
		if ( $group['suspect'] ) {
			$report['suspect']['cohort_size'] += $group['cohort_size'];
			$report['suspect']['cohorts'][]    = $group;
			continue;
		}
		$report['cohorts'][] = $group;
		foreach ( $group['next_steps'] as $step => $counts ) {
			$key = $group['entry_path'] . '|' . $step;
			if ( ! isset( $losses[ $key ] ) ) {
				$losses[ $key ] = array(
					'entry_path'   => $group['entry_path'],
					'step'         => $step,
					'reached'      => 0,
					'not_reached'  => 0,
					'dropped_here' => 0,
				);
			}
			$losses[ $key ]['reached']      += $counts['reached'];
			$losses[ $key ]['not_reached']  += $counts['not_reached'];
			$losses[ $key ]['dropped_here'] += $counts['dropped_here'];
		}
	}
	ksort( $losses );
	foreach ( $losses as $loss ) {
		if ( $loss['dropped_here'] > ( $report['biggest_drop_off']['dropped_here'] ?? 0 ) ) {
			$report['biggest_drop_off'] = $loss;
		}
	}

	return $report;
}

<?php
/**
 * Shared next steps for signup cohorts and account journeys.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Map entry paths to ordered milestone predicates.
 *
 * Predicates receive signup observations and return the UTC Unix timestamp
 * of completion, or false. Boolean predicates are also supported; true
 * means reached without a known timestamp.
 *
 * @return array<string, array<string, callable>> Next-step map.
 */
function extrachill_analytics_signup_next_steps(): array {
	$attendance = array( 'attendance_confirmed_or_pre_show_return' => 'extrachill_analytics_signup_attendance_reached' );
	$email      = array( 'email_utm_return' => static fn( $signup ) => $signup['email_return_at'] ?? false );
	$community  = array( 'topic_reply_or_second_day_return' => 'extrachill_analytics_signup_community_reached' );
	$artist     = array();
	$prefix     = array();
	foreach ( array( EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED, EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH, EC_ANALYTICS_EVENT_ARTIST_LINK_PAGE_SAVED ) as $type ) {
		$prefix[]        = $type;
		$artist[ $type ] = static fn( $signup ) => extrachill_analytics_signup_ordered_events( $signup, $prefix );
	}

	return apply_filters(
		'extrachill_analytics_signup_next_steps',
		array(
			'event_attendance'   => $attendance,
			'event_rsvp'         => $attendance,
			'local_scene_digest' => $email,
			'venue_show_updates' => $email,
			'web/artist'         => $artist,
			'event_submission'   => array( 'second_submission' => 'extrachill_analytics_signup_repeat_submission' ),
			'community'          => $community,
			'web'                => $community,
			'photo_contest'      => array( 'post_contest_vote_return' => 'extrachill_analytics_signup_contest_reached' ),
		)
	);
}

/**
 * Resolve the exact entry path, then its funnel, then the source.
 * Stop evaluating on the first miss, but report all configured steps.
 *
 * @param array $steps Next-step map.
 * @param array $signup Signup observations.
 * @return array<string, int|bool> Ordered milestone results.
 */
function extrachill_analytics_evaluate_signup_steps( array $steps, array $signup ): array {
	$rules       = $steps[ $signup['entry_path'] ] ?? $steps[ $signup['funnel'] ] ?? $steps[ $signup['source'] ] ?? array();
	$results     = array();
	$progressing = true;
	foreach ( $rules as $step => $predicate ) {
		$results[ $step ] = $progressing ? $predicate( $signup ) : false;
		$progressing      = false !== $results[ $step ];
	}
	return $results;
}

/**
 * Resolve web entry paths and identify artist-origin signups for both readers.
 *
 * @param string $source Registration source.
 * @param string $method Registration method.
 * @param string $url Registration URL.
 * @param int    $blog_id Registration site.
 * @param int    $user_id Account ID.
 * @return array{entry_path: string, funnel: string}
 */
function extrachill_analytics_signup_paths( string $source, string $method, string $url, int $blog_id, int $user_id ): array {
	$path   = 'web' === $source ? 'web/' . ( '' === $method ? 'unknown' : $method ) : $source;
	$funnel = $path;
	if ( 'web' === $source ) {
		$artist = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'artist' ) : 0;
		if ( 'artist' === $method || 'artist.extrachill.com' === wp_parse_url( $url, PHP_URL_HOST ) || ( $artist > 0 && $blog_id === $artist ) || ( $user_id && '1' === get_user_meta( $user_id, 'onboarding_from_join', true ) ) ) {
			$funnel = 'web/artist';
		}
	}
	return array(
		'entry_path' => $path,
		'funnel'     => $funnel,
	);
}

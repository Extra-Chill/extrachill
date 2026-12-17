<?php
/**
 * Entry-path milestones (event signals) for the account journey report.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return the ordered milestones for each instrumented signup path.
 *
 * Each milestone maps to a set of alternative signals; a signal advances at
 * most one milestone. Return signals are derived by the reporting reader.
 *
 * @return array<string, array<string, string[]>> Next-step map.
 */
function extrachill_analytics_account_journey_next_steps(): array {
	$attendance = array( 'confirm_attendance' => array( EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED, EC_ANALYTICS_EVENT_ATTENDANCE_MARKED ) );
	$digest     = array( 'email_return' => array( 'email_return' ) );
	$community  = array( 'community_post_or_return' => array( EC_ANALYTICS_EVENT_COMMUNITY_TOPIC_CREATED, EC_ANALYTICS_EVENT_COMMUNITY_REPLY_CREATED, 'later_day_visit' ) );

	return apply_filters(
		'extrachill_analytics_account_journey_next_steps',
		array(
			'event_attendance'   => $attendance,
			'event_rsvp'         => $attendance,
			'local_scene_digest' => $digest,
			'venue_show_updates' => $digest,
			'artist'             => array(
				'create_artist_profile' => array( EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED ),
				'publish_link_page'     => array( EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH ),
				'save_link_page'        => array( EC_ANALYTICS_EVENT_ARTIST_LINK_PAGE_SAVED ),
			),
			'event_submission'   => array( 'submit_another_event' => array( 'repeat_submission' ) ),
			'community'          => $community,
			'web'                => $community,
			'photo_contest'      => array( 'return_after_vote' => array( 'return_visit' ) ),
		)
	);
}

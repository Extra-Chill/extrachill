<?php
/**
 * Build readable lifecycle summaries from account events.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Summarize the retained anonymous landing history.
 *
 * @param array $rows     Pageviews, in chronological order.
 * @param bool  $linked   Whether the registration had a usable cookie.
 * @param array $surfaces Blog IDs mapped to surface names.
 * @return array First touch and activity counts.
 */
function extrachill_analytics_summarize_journey_entry( array $rows, bool $linked, array $surfaces ): array {
	$first = $rows[0] ?? null;
	$days  = array();
	foreach ( $rows as $row ) {
		$days[ substr( $row->created_at, 0, 10 ) ] = true;
	}
	$data = $first ? (array) json_decode( $first->event_data, true ) : array();

	return array(
		'status'         => $first ? 'attributed' : ( $linked ? 'no_history' : 'unattributed' ),
		'first_touch'    => $first->created_at ?? null,
		'landing'        => $first ? extrachill_analytics_canonicalize_tracked_url( $first->source_url ) : null,
		'surface'        => $first ? ( $surfaces[ $first->blog_id ] ?? 'blog-' . $first->blog_id ) : null,
		'referrer_class' => $first ? extrachill_analytics_journey_referrer_class( $data ) : null,
		'visits'         => count( $days ),
		'pageviews'      => count( $rows ),
	);
}

/**
 * Classify known landing sources without exposing raw referrers.
 *
 * @param array $data Pageview payload.
 * @return string Referrer class.
 */
function extrachill_analytics_journey_referrer_class( array $data ): string {
	if ( 'email' === strtolower( $data['utm_medium'] ?? '' ) ) {
		return 'email-utm';
	}
	$host = strtolower( $data['referrer_host'] ?? '' );
	if ( '' === $host ) {
		return 'direct';
	}
	if ( 'extrachill.com' === $host || str_ends_with( $host, '.extrachill.com' ) ) {
		return 'internal';
	}
	if ( preg_match( '/(^|\.)(chatgpt\.com|perplexity\.ai|claude\.ai|copilot\.microsoft\.com|gemini\.google\.com)$/', $host ) ) {
		return 'ai';
	}
	if ( preg_match( '/(^|\.)(google\.[a-z.]+|bing\.com|duckduckgo\.com|search\.yahoo\.com)$/', $host ) ) {
		return 'search';
	}
	if ( preg_match( '/(^|\.)(facebook\.com|instagram\.com|reddit\.com|threads\.net|tiktok\.com|x\.com|t\.co|bsky\.app)$/', $host ) ) {
		return 'social';
	}
	return 'other';
}

/**
 * Collapse ordered events into network-wide inactivity sessions.
 *
 * @param array  $rows     Ordered post-signup human events.
 * @param string $signup   Registration date in UTC.
 * @param array  $surfaces Blog IDs mapped to surface names.
 * @return array Timeline and totals.
 */
function extrachill_analytics_summarize_journey_activity( array $rows, string $signup, array $surfaces ): array {
	$timeline     = array();
	$totals       = array(
		'events'          => count( $rows ),
		'pageviews'       => 0,
		'sessions'        => 0,
		'return_sessions' => 0,
	);
	$previous     = strtotime( $signup . ' UTC' );
	$last_active  = null;
	$first_action = null;
	$index        = -1;

	foreach ( $rows as $row ) {
		$timestamp = strtotime( $row->created_at . ' UTC' );
		$is_return = $timestamp - $previous > 30 * MINUTE_IN_SECONDS;
		if ( $index < 0 || $is_return ) {
			++$index;
			$timeline[ $index ]         = array(
				'date'           => $row->created_at,
				'end'            => $row->created_at,
				'return'         => $is_return,
				'surfaces'       => array(),
				'blog_ids'       => array(),
				'pageviews'      => 0,
				'notable_events' => array(),
			);
			$totals['return_sessions'] += (int) $is_return;
		}
		$previous                  = $timestamp;
		$last_active               = $row->created_at;
		$timeline[ $index ]['end'] = $row->created_at;
		$data                      = (array) json_decode( $row->event_data, true );
		$blog_id                   = (int) $row->blog_id;
		$surface                   = $surfaces[ $blog_id ] ?? 'blog-' . $blog_id;
		if ( ! in_array( $blog_id, $timeline[ $index ]['blog_ids'], true ) ) {
			$timeline[ $index ]['blog_ids'][] = $blog_id;
			$timeline[ $index ]['surfaces'][] = $surface;
		}

		if ( EC_ANALYTICS_EVENT_PAGEVIEW === $row->event_type ) {
			++$timeline[ $index ]['pageviews'];
			++$totals['pageviews'];
		}

		$action = extrachill_analytics_journey_notable_event( $row->event_type, $data );
		if ( '' !== $action ) {
			$actions            = &$timeline[ $index ]['notable_events'];
			$actions[ $action ] = ( $actions[ $action ] ?? 0 ) + 1;
			unset( $actions );
			$first_action = $first_action ?? array(
				'event'   => $action,
				'date'    => $row->created_at,
				'surface' => $surface,
			);
		}
	}
	$totals['sessions'] = count( $timeline );
	return array(
		'timeline'     => $timeline,
		'first_action' => $first_action,
		'last_active'  => $last_active,
		'totals'       => $totals,
	);
}

/**
 * Format the shared signup milestone results for an account journey.
 *
 * @param array $signup Signup observations.
 * @return array Milestone status, first pending step, and UTC dates.
 */
function extrachill_analytics_summarize_journey_steps( array $signup ): array {
	$results    = extrachill_analytics_evaluate_signup_steps( extrachill_analytics_signup_next_steps(), $signup );
	$milestones = array();
	$pending    = null;
	foreach ( $results as $step => $reached ) {
		$milestones[ $step ] = is_int( $reached ) ? gmdate( 'Y-m-d H:i:s', $reached ) : null;
		if ( false === $reached ) {
			$pending ??= $step;
		}
	}
	return array(
		'entry_path' => $signup['entry_path'],
		'status'     => ! $results ? 'not_mapped' : ( null !== $pending ? 'not_reached' : 'reached' ),
		'pending'    => $pending,
		'milestones' => $milestones,
	);
}

/**
 * Project notable actions to names only, never raw event payloads.
 *
 * @param string $type Event type.
 * @param array  $data Event payload.
 * @return string Notable action name, or empty for ordinary events.
 */
function extrachill_analytics_journey_notable_event( string $type, array $data ): string {
	if ( EC_ANALYTICS_EVENT_SUBMISSION_RESULT === $type ) {
		return 'ok' === ( $data['outcome'] ?? '' ) ? $type : '';
	}
	return in_array(
		$type,
		array(
			EC_ANALYTICS_EVENT_ATTENDANCE_MARKED,
			EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED,
			EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED,
			EC_ANALYTICS_EVENT_ARTIST_CLAIM_SUBMITTED,
			EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH,
			EC_ANALYTICS_EVENT_ARTIST_LINK_PAGE_SAVED,
			EC_ANALYTICS_EVENT_COMMUNITY_TOPIC_CREATED,
			EC_ANALYTICS_EVENT_COMMUNITY_REPLY_CREATED,
			EC_ANALYTICS_EVENT_NETWORK_CLICK,
			EC_ANALYTICS_EVENT_CONTENT_LINK,
			EC_ANALYTICS_EVENT_ONBOARDING_COMPLETED,
		),
		true
	) ? $type : '';
}

<?php
/**
 * Shared account identity rules for analytics journeys and privacy requests.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Build the prepared values and SQL for an identified event's account.
 *
 * Older server workflows wrote the subject of an event in the payload before
 * the account was current (or while an operator was current). Prefer that
 * subject to the request actor, as conversion reports do.
 *
 * @param int $user_id Account ID.
 * @return string Prepared predicate.
 */
function extrachill_analytics_account_owner_sql( int $user_id ): string {
	global $wpdb;

	return $wpdb->prepare(
		"(JSON_EXTRACT(event_data, '$.user_id') IN (JSON_EXTRACT(%s, '$'), JSON_EXTRACT(%s, '$')) OR (JSON_EXTRACT(event_data, '$.user_id') IS NULL AND user_id = %d))",
		(string) $user_id,
		wp_json_encode( (string) $user_id ),
		$user_id
	);
}

/**
 * Find the registration anchor and verify whether its cookie can be stitched.
 *
 * Never assume that another account's events, or anonymous activity on a
 * cookie known to belong to multiple signups, belong to this account.
 *
 * @param int $user_id Account ID.
 * @return array|WP_Error Registration row and an unambiguous visitor ID.
 */
function extrachill_analytics_account_event_scope( int $user_id ) {
	global $wpdb;

	$table = extrachill_analytics_events_table();
	$owner = extrachill_analytics_account_owner_sql( $user_id );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Live account data; the ownership predicate is prepared above.
	$registration = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT id, created_at, blog_id, event_data, source_url, visitor_id FROM %i WHERE event_type = %s AND {$owner} ORDER BY created_at, id LIMIT 1",
			$table,
			EC_ANALYTICS_EVENT_USER_REGISTRATION
		)
	);
	if ( '' !== $wpdb->last_error ) {
		return extrachill_analytics_account_events_unavailable();
	}

	$visitor = $registration->visitor_id ?? '';
	if ( extrachill_analytics_is_valid_visitor_id( $visitor ) ) {
		$shared = $wpdb->query(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE visitor_id = %s AND event_type = %s AND NOT COALESCE({$owner}, 0) LIMIT 1",
				$table,
				$visitor,
				EC_ANALYTICS_EVENT_USER_REGISTRATION
			)
		);
		if ( false === $shared ) {
			return extrachill_analytics_account_events_unavailable();
		}
		if ( $shared > 0 ) {
			$visitor = '';
		}
	} else {
		$visitor = '';
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	return array(
		'registration' => $registration,
		'visitor_id'   => $visitor,
	);
}

/**
 * Match only anonymous events on a verified registration cookie.
 *
 * @param string $visitor_id Verified cookie, or empty when unavailable.
 * @return string Prepared predicate.
 */
function extrachill_analytics_account_visitor_sql( string $visitor_id ): string {
	global $wpdb;

	if ( '' === $visitor_id ) {
		return '1 = 0';
	}

	return $wpdb->prepare( "(visitor_id = %s AND user_id IS NULL AND JSON_EXTRACT(event_data, '$.user_id') IS NULL)", $visitor_id );
}

/**
 * Report an unavailable account-events query without exposing database details.
 *
 * @return WP_Error Query error.
 */
function extrachill_analytics_account_events_unavailable(): WP_Error {
	return new WP_Error( 'account_events_unavailable', __( 'Account analytics could not be read.', 'extrachill-analytics' ), array( 'status' => 503 ) );
}

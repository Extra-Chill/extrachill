<?php
/**
 * Private diagnostics for one account's recorded signup and engagement.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Register the operator-only journey ability. */
function extrachill_analytics_register_account_journey_ability(): void {
	wp_register_ability(
		'extrachill/get-account-journey',
		array(
			'label'               => __( 'Get Account Journey', 'extrachill-analytics' ),
			'description'         => __( 'Trace one account from first touch through signup and subsequent sessions across the network.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'user_id'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'user_login' => array(
						'type'      => 'string',
						'minLength' => 1,
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => 'extrachill_analytics_get_account_journey',
			'permission_callback' => 'extrachill_analytics_can_read_account_journey',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);
}

/**
 * Require a network administrator (site administrator on single-site) or local CLI access.
 *
 * @return bool Whether private account analytics may be read.
 */
function extrachill_analytics_can_read_account_journey(): bool {
	return ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
}

/**
 * Read one journey, never stitching a different logged-in account's activity.
 *
 * @param array $input Exactly one account selector.
 * @return array|WP_Error Journey or failure.
 */
function extrachill_analytics_get_account_journey( array $input ) {
	global $wpdb;

	if ( isset( $input['user_id'] ) === isset( $input['user_login'] ) ) {
		return new WP_Error( 'invalid_account_selector', __( 'Provide either user_id or user_login.', 'extrachill-analytics' ), array( 'status' => 400 ) );
	}

	$user = isset( $input['user_id'] ) ? get_user_by( 'id', (int) $input['user_id'] ) : get_user_by( 'login', $input['user_login'] );
	if ( ! $user ) {
		return new WP_Error( 'account_not_found', __( 'Account not found.', 'extrachill-analytics' ), array( 'status' => 404 ) );
	}

	$scope = extrachill_analytics_account_event_scope( $user->ID );
	if ( is_wp_error( $scope ) ) {
		return $scope;
	}

	$anchor       = $scope['registration'];
	$registration = $anchor ? (array) json_decode( $anchor->event_data, true ) : array();
	$date         = $anchor->created_at ?? $user->user_registered;
	$owner        = extrachill_analytics_account_owner_sql( $user->ID );
	$visitor      = extrachill_analytics_account_visitor_sql( $scope['visitor_id'] );
	$human        = extrachill_analytics_human_events_sql();
	$table        = extrachill_analytics_events_table();
	$before       = array();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Live single-account diagnostics; interpolated predicates are prepared or code-defined.
	if ( $anchor && '' !== $scope['visitor_id'] ) {
		$before = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT blog_id, created_at, source_url, event_data FROM %i WHERE {$visitor} AND {$human} AND event_type = %s
				AND (created_at < %s OR (created_at = %s AND id < %d)) ORDER BY created_at, id",
				$table,
				EC_ANALYTICS_EVENT_PAGEVIEW,
				$date,
				$date,
				$anchor->id
			)
		);
		if ( '' !== $wpdb->last_error ) {
			return extrachill_analytics_account_events_unavailable();
		}
	}

	$after = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, blog_id, created_at, event_type, event_data FROM %i WHERE ({$owner} OR {$visitor}) AND {$human}
			AND event_type NOT IN (%s, %s, %s, %s, %s)
			AND (created_at > %s OR (created_at = %s AND id > %d)) ORDER BY created_at, id",
			$table,
			EC_ANALYTICS_EVENT_USER_REGISTRATION,
			EC_ANALYTICS_EVENT_EMAIL_SENT,
			EC_ANALYTICS_EVENT_EMAIL_FAILED,
			EC_ANALYTICS_EVENT_ONBOARDING_REMINDER_SENT,
			EC_ANALYTICS_EVENT_SUBMISSION_REVIEW,
			$date,
			$date,
			$anchor->id ?? 0
		)
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( '' !== $wpdb->last_error ) {
		return extrachill_analytics_account_events_unavailable();
	}

	$source   = sanitize_key( $registration['source'] ?? get_user_meta( $user->ID, 'registration_source', true ) );
	$method   = sanitize_key( $registration['method'] ?? get_user_meta( $user->ID, 'registration_method', true ) );
	$url      = (string) ( $anchor->source_url ?? get_user_meta( $user->ID, 'registration_page', true ) );
	$surfaces = function_exists( 'ec_get_blog_ids' ) ? array_flip( ec_get_blog_ids() ) : array();
	$entry    = '' === $source ? 'unknown' : $source;
	$paths    = extrachill_analytics_signup_paths( $entry, $method, $url, (int) ( $anchor->blog_id ?? 0 ), $user->ID );
	$signup   = extrachill_analytics_observe_signup_events(
		array(
			'user_id'  => $user->ID,
			'source'   => $entry,
			'time'     => (int) strtotime( $date . ' UTC' ),
			'event_id' => (int) ( $anchor->id ?? 0 ),
			'url'      => $url,
		) + $paths,
		$after,
		time() + 1
	);

	$activity              = extrachill_analytics_summarize_journey_activity( $after, $date, $surfaces );
	$activity['next_step'] = extrachill_analytics_summarize_journey_steps( $signup );
	$last                  = (int) get_user_meta( $user->ID, 'last_active', true );
	if ( $last > strtotime( $date . ' UTC' ) ) {
		$activity['last_active'] = max( $activity['last_active'] ?? '', gmdate( 'Y-m-d H:i:s', $last ) );
	}

	return array_merge(
		array(
			'user_id'      => $user->ID,
			'registration' => array(
				'date'           => $date,
				'event_recorded' => null !== $anchor,
				'source'         => $source,
				'method'         => $method,
				'referrer'       => extrachill_analytics_normalize_referrer_host( $registration['referrer'] ?? get_user_meta( $user->ID, 'registration_referrer', true ), '' ),
				'page'           => extrachill_analytics_canonicalize_tracked_url( $url ),
				'trust'          => $anchor ? extrachill_analytics_conversion_outcome_trust_class( array(
					'user_id'    => $user->ID,
					'event_data' => $registration,
				) ) : 'unclassified',
			),
			'pre_signup'   => extrachill_analytics_summarize_journey_entry( $before, '' !== $scope['visitor_id'], $surfaces ),
		),
		$activity
	);
}

<?php
/**
 * WordPress personal-data coverage for network analytics account events.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_ANALYTICS_ACCOUNT_PRIVACY_BATCH = 100;

/**
 * Register the account exporter on the main site, where network privacy requests run.
 *
 * @param array $exporters Core exporters.
 * @return array Core exporters.
 */
function extrachill_analytics_register_account_exporter( array $exporters ): array {
	if ( is_main_site() ) {
		$exporters['extrachill-account-analytics'] = array(
			'exporter_friendly_name' => __( 'Extra Chill Account Analytics', 'extrachill-analytics' ),
			'callback'               => 'extrachill_analytics_account_exporter',
		);
	}
	return $exporters;
}
add_filter( 'wp_privacy_personal_data_exporters', 'extrachill_analytics_register_account_exporter' );

/**
 * Register the account eraser on the main site.
 *
 * @param array $erasers Core erasers.
 * @return array Core erasers.
 */
function extrachill_analytics_register_account_eraser( array $erasers ): array {
	if ( is_main_site() ) {
		$erasers['extrachill-account-analytics'] = array(
			'eraser_friendly_name' => __( 'Extra Chill Account Analytics', 'extrachill-analytics' ),
			'callback'             => 'extrachill_analytics_account_eraser',
		);
	}
	return $erasers;
}
add_filter( 'wp_privacy_personal_data_erasers', 'extrachill_analytics_register_account_eraser' );

/**
 * Resolve a privacy request's network event scope. Email recipient hashes are
 * handled by the existing dedicated email exporter and eraser.
 *
 * @param string $email_address Requested address.
 * @return string|WP_Error Prepared predicate, empty if no account, or an error.
 */
function extrachill_analytics_account_privacy_scope( string $email_address ) {
	global $wpdb;

	$user = is_main_site() ? get_user_by( 'email', $email_address ) : false;
	if ( ! $user ) {
		return '';
	}
	$scope = extrachill_analytics_account_event_scope( $user->ID );
	if ( is_wp_error( $scope ) ) {
		return $scope;
	}
	$owner   = extrachill_analytics_account_owner_sql( $user->ID );
	$visitor = extrachill_analytics_account_visitor_sql( $scope['visitor_id'] );

	$not_email = $wpdb->prepare( 'event_type NOT IN (%s, %s)', EC_ANALYTICS_EVENT_EMAIL_SENT, EC_ANALYTICS_EVENT_EMAIL_FAILED );

	// The email handler covers account-owned rows and matches recipient hashes,
	// but cannot find otherwise anonymous rows via the registration cookie.
	return "(({$owner} AND {$not_email}) OR {$visitor})";
}

/**
 * Export the activity history and safe attribution fields, not raw payloads
 * which can contain third-party data or operational diagnostics.
 *
 * @param string $email_address Requested address.
 * @param int    $page          Core export page.
 * @return array|WP_Error Export response or read failure.
 */
function extrachill_analytics_account_exporter( $email_address, $page = 1 ) {
	global $wpdb;

	$scope = extrachill_analytics_account_privacy_scope( $email_address );
	if ( is_wp_error( $scope ) ) {
		return $scope;
	}
	if ( '' === $scope ) {
		return array(
			'data' => array(),
			'done' => true,
		);
	}

	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Personal data export reads live rows.
		$wpdb->prepare(
			"SELECT id, event_type, blog_id, created_at, source_url, visitor_id, event_data FROM %i WHERE {$scope} ORDER BY id LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Scope is already prepared.
			extrachill_analytics_events_table(),
			EXTRACHILL_ANALYTICS_ACCOUNT_PRIVACY_BATCH,
			( max( 1, (int) $page ) - 1 ) * EXTRACHILL_ANALYTICS_ACCOUNT_PRIVACY_BATCH
		)
	);
	if ( '' !== $wpdb->last_error ) {
		return extrachill_analytics_account_events_unavailable();
	}

	$items = array();
	foreach ( $rows as $row ) {
		$fields = array(
			__( 'Event', 'extrachill-analytics' )      => $row->event_type,
			__( 'Recorded at (UTC)', 'extrachill-analytics' ) => $row->created_at,
			__( 'Site ID', 'extrachill-analytics' )    => $row->blog_id,
			__( 'Page', 'extrachill-analytics' )       => extrachill_analytics_canonicalize_tracked_url( $row->source_url ),
			__( 'Visitor ID', 'extrachill-analytics' ) => $row->visitor_id,
		);
		if ( EC_ANALYTICS_EVENT_USER_REGISTRATION === $row->event_type ) {
			$payload = (array) json_decode( $row->event_data, true );
			$fields[ __( 'Registration source', 'extrachill-analytics' ) ] = sanitize_key( $payload['source'] ?? '' );
			$fields[ __( 'Registration method', 'extrachill-analytics' ) ] = sanitize_key( $payload['method'] ?? '' );
			$fields[ __( 'Referrer host', 'extrachill-analytics' ) ]       = extrachill_analytics_normalize_referrer_host( $payload['referrer'] ?? '', '' );
		}
		$data = array();
		foreach ( $fields as $name => $value ) {
			if ( '' !== (string) $value ) {
				$data[] = array(
					'name'  => $name,
					'value' => (string) $value,
				);
			}
		}
		$items[] = array(
			'group_id'    => 'extrachill-account-analytics',
			'group_label' => __( 'Extra Chill Account Analytics', 'extrachill-analytics' ),
			'item_id'     => 'analytics-event-' . $row->id,
			'data'        => $data,
		);
	}
	return array(
		'data' => $items,
		'done' => count( $rows ) < EXTRACHILL_ANALYTICS_ACCOUNT_PRIVACY_BATCH,
	);
}

/**
 * Delete a batch. Preserve registration anchors until all other linked rows
 * are gone so Core's next call can still resolve the visitor ID.
 *
 * @param string $email_address Requested address.
 * @return array Core erasure response.
 */
function extrachill_analytics_account_eraser( $email_address ): array {
	global $wpdb;

	$scope  = extrachill_analytics_account_privacy_scope( $email_address );
	$result = array(
		'items_removed'  => false,
		'items_retained' => false,
		'messages'       => array(),
		'done'           => true,
	);
	if ( '' === $scope ) {
		return $result;
	}

	$table   = extrachill_analytics_events_table();
	$deleted = false;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core erasure of plugin-owned rows; scope is prepared above.
	if ( ! is_wp_error( $scope ) ) {
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE {$scope} AND event_type <> %s ORDER BY id LIMIT %d",
				$table,
				EC_ANALYTICS_EVENT_USER_REGISTRATION,
				EXTRACHILL_ANALYTICS_ACCOUNT_PRIVACY_BATCH
			)
		);
		if ( 0 === $deleted ) {
			$deleted                 = $wpdb->query(
				$wpdb->prepare( "DELETE FROM %i WHERE {$scope} AND event_type = %s", $table, EC_ANALYTICS_EVENT_USER_REGISTRATION )
			);
			$result['items_removed'] = $deleted > 0;
			if ( false !== $deleted ) {
				return $result;
			}
		}
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	if ( false === $deleted ) {
		$result['items_retained'] = true;
		$result['messages'][]     = __( 'Account analytics rows could not be erased.', 'extrachill-analytics' );
	} else {
		$result['items_removed'] = true;
		$result['done']          = false;
	}
	return $result;
}

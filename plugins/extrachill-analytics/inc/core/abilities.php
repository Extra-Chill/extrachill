<?php
/**
 * Abilities API Integration
 *
 * Registers analytics tracking capabilities via the WordPress Abilities API.
 *
 * @package ExtraChill\Analytics
 * @since 0.4.0
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_categories_init', 'extrachill_analytics_register_category' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_abilities' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_summary_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_meta_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_404_summary_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_404_top_urls_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_404_patterns_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_drill_404_category_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_list_404_events_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_purge_404_events_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_cleanup_link_page_tables_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_404_top_ips_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_page_view_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_cta_click_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_calendar_query_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_network_click_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_content_link_click_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_form_submit_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_event_submission_step_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_track_attendance_login_prompted_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_cta_funnel_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_get_link_page_analytics_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_get_event_stats_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_bridge_ctr_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_outbound_clicks_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_retention_stats_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_signup_cohorts_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_signup_attribution_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_display_preferences_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_surface_growth_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_demand_drill_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_conversion_map_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_conversion_sources_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_route_transitions_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_geo_bridge_experiment_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_experiment_summary_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_crosslink_targets_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_crosslink_clicks_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_surface_stickiness_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_activation_funnel_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_account_journey_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_content_revenue_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_content_revenue_pages_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_content_revenue_diagnostics_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_ingest_revenue_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_bot_filter_impact_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_delivery_coverage_ability' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_email_delivery_abilities' );
add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_ses_ingest_ability' );

/**
 * Register analytics ability category.
 */
function extrachill_analytics_register_category(): void {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( 'extrachill-analytics' ) ) {
		return;
	}

	wp_register_ability_category(
		'extrachill-analytics',
		array(
			'label'       => __( 'Extra Chill Analytics', 'extrachill-analytics' ),
			'description' => __( 'Analytics tracking capabilities', 'extrachill-analytics' ),
		)
	);
}

/**
 * Register analytics abilities.
 */
function extrachill_analytics_register_abilities(): void {
	wp_register_ability(
		'extrachill/track-analytics-event',
		array(
			'label'               => __( 'Track Analytics Event', 'extrachill-analytics' ),
			'description'         => __( 'Record an analytics event to the network-wide events table.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'event_type' => array(
						'type'        => 'string',
						'description' => __( 'Event type identifier (e.g., newsletter_signup, user_registration, search).', 'extrachill-analytics' ),
					),
					'event_data' => array(
						'type'        => 'object',
						'description' => __( 'Flexible payload data stored as JSON.', 'extrachill-analytics' ),
						'default'     => array(),
					),
					'source_url' => array(
						'type'        => 'string',
						'description' => __( 'URL of the page where the event occurred.', 'extrachill-analytics' ),
						'default'     => '',
					),
					'visitor_id' => array(
						'type'        => 'string',
						'description' => __( 'Optional anonymous first-party visitor UUID v4. Stored only if well-formed; never PII. Empty when the visitor opted out (GPC/DNT).', 'extrachill-analytics' ),
						'default'     => '',
					),
				),
				'required'   => array( 'event_type' ),
			),
			'output_schema'       => array(
				'type'        => 'integer',
				'description' => __( 'Event ID on success, 0 on failure.', 'extrachill-analytics' ),
			),
			'execute_callback'    => 'extrachill_analytics_ability_track_event',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => false,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		)
	);
}

/**
 * Execute callback for track-analytics-event ability.
 *
 * @param array $input Input parameters.
 * @return int|WP_Error Event ID on success, 0 on failure, or an admission error.
 */
function extrachill_analytics_ability_track_event( $input ) {
	if ( empty( $input['event_type'] ) ) {
		return 0;
	}

	$raw_event_type = (string) $input['event_type'];
	$event_type     = sanitize_key( $raw_event_type );
	if ( $raw_event_type !== $event_type ) {
		return new WP_Error(
			'invalid_event_type',
			__( 'Event type must use its canonical lowercase identifier.', 'extrachill-analytics' ),
			array( 'status' => 400 )
		);
	}
	if ( in_array( $event_type, array( EC_ANALYTICS_EVENT_EXPERIMENT_ASSIGNMENT, EC_ANALYTICS_EVENT_EXPERIMENT_EXPOSURE ), true ) ) {
		return new WP_Error(
			'protected_event_type',
			__( 'Experiment events are accepted only from trusted server hooks.', 'extrachill-analytics' ),
			array( 'status' => 403 )
		);
	}
	if ( EC_ANALYTICS_EVENT_SUBMISSION_RESULT === $event_type ) {
		return new WP_Error(
			'protected_event_type',
			__( 'Event submission results are accepted only from the submission workflow.', 'extrachill-analytics' ),
			array( 'status' => 403 )
		);
	}
	if ( EC_ANALYTICS_EVENT_EMAIL_OUTCOME === $event_type ) {
		return new WP_Error(
			'protected_event_type',
			__( 'Email outcomes require a verified SNS envelope.', 'extrachill-analytics' ),
			array( 'status' => 403 )
		);
	}
	$event_data = isset( $input['event_data'] ) ? $input['event_data'] : array();
	$source_url = isset( $input['source_url'] ) ? $input['source_url'] : '';
	$visitor_id = isset( $input['visitor_id'] ) ? (string) $input['visitor_id'] : '';

	$admission = extrachill_analytics_validate_public_event_write( $event_type, $event_data, $source_url );
	if ( is_wp_error( $admission ) ) {
		return $admission;
	}
	$event_data = $admission['event_data'];
	$source_url = $admission['source_url'];
	if ( in_array( $event_type, extrachill_analytics_public_browser_event_types(), true ) ) {
		$visitor_id = function_exists( 'extrachill_analytics_read_visitor_id' ) ? extrachill_analytics_read_visitor_id() : '';
		if ( function_exists( 'extrachill_analytics_classify_request' ) ) {
			$verdict              = extrachill_analytics_classify_request(
				array(
					'has_visitor_cookie' => '' !== $visitor_id,
					'request_origin'     => 'web',
					'allow_cookieless'   => function_exists( 'extrachill_analytics_visitor_opted_out' )
						&& extrachill_analytics_visitor_opted_out(),
				)
			);
			$event_data['is_bot'] = (bool) $verdict['is_bot'];
			if ( 'datacenter' === $verdict['bot_reason'] ) {
				$event_data['bot_reason'] = $verdict['bot_reason'];
			}
		}
	}

	if ( EC_ANALYTICS_EVENT_CALENDAR_QUERY === $event_type ) {
		$event_data = extrachill_analytics_resolve_calendar_terms( $event_data );
	}

	// Classify before text sanitization or truncation can erase probe signatures.
	if ( in_array( $event_type, array( EC_ANALYTICS_EVENT_SEARCH, EC_ANALYTICS_EVENT_CALENDAR_QUERY ), true )
		&& isset( $event_data['search_term'] ) && is_string( $event_data['search_term'] )
	) {
		$classification            = extrachill_analytics_classify_search_payload( $event_data['search_term'] );
		$event_data['search_term'] = mb_substr( sanitize_text_field( $event_data['search_term'] ), 0, 200, 'UTF-8' );
		// Normalize benign calendar terms only; attack rows keep the sanitized original.
		if ( null === $classification && EC_ANALYTICS_EVENT_CALENDAR_QUERY === $event_type ) {
			$event_data['search_term'] = extrachill_analytics_normalize_calendar_search_term( $event_data['search_term'] );
			if ( '' === $event_data['search_term'] ) {
				unset( $event_data['search_term'] );
			}
		}
		if ( null !== $classification ) {
			$event_type = EC_ANALYTICS_EVENT_SEARCH_ATTACK;
			$event_data = array_merge(
				$event_data,
				array(
					'classification' => $classification['pattern_name'],
					'pattern_family' => $classification['pattern_family'],
					'matched_token'  => $classification['matched_token'],
					'ip'             => extrachill_analytics_get_client_ip(),
					'user_agent'     => extrachill_analytics_get_user_agent(),
				)
			);
		}
	}

	/**
	 * Filter whether to track an analytics event.
	 *
	 * Allows event types/contexts to opt-out of tracking. For example,
	 * auto-subscriptions during registration aren't explicit user actions.
	 *
	 * @param bool   $should_track Whether to track this event. Default true.
	 * @param string $event_type   Event type identifier.
	 * @param array  $event_data   Event payload data.
	 * @param string $source_url   URL where event occurred.
	 */
	$should_track = apply_filters( 'extrachill_should_track_analytics_event', true, $event_type, $event_data, $source_url );

	if ( ! $should_track ) {
		return 0;
	}

	$result = extrachill_track_analytics_event(
		$event_type,
		$event_data,
		$source_url,
		$visitor_id
	);

	return $result ? $result : 0;
}

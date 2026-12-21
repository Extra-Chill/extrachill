<?php
/**
 * First-party signup attribution report.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Register the signup attribution report. */
function extrachill_analytics_register_signup_attribution_ability() {
	wp_register_ability(
		'extrachill/get-signup-attribution',
		array(
			'label'               => __( 'Get Signup Attribution', 'extrachill-analytics' ),
			'description'         => __( 'Summarize the browsing that preceded registration, with optional account-level detail.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'days'         => array(
						'type'    => 'integer',
						'default' => 28,
						'minimum' => 1,
						'maximum' => EXTRACHILL_ANALYTICS_MAX_DATE_RANGE_DAYS,
					),
					'end_days_ago' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'source'       => array( 'type' => 'string' ),
					'detail'       => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => 'extrachill_analytics_ability_get_signup_attribution',
			'permission_callback' => 'extrachill_analytics_can_read_reports',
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
 * Return an aggregate-first report over a rolling UTC registration window.
 *
 * @param array $input Report scope.
 * @return array|WP_Error Report or read/validation error.
 */
function extrachill_analytics_ability_get_signup_attribution( $input ) {
	$days         = (int) ( $input['days'] ?? 28 );
	$end_days_ago = (int) ( $input['end_days_ago'] ?? 0 );
	$source       = trim( $input['source'] ?? '' );
	$now          = time();
	if ( $days < 1 || $days > EXTRACHILL_ANALYTICS_MAX_DATE_RANGE_DAYS || $end_days_ago < 0 || $end_days_ago > intdiv( $now, DAY_IN_SECONDS ) ) {
		return new WP_Error( 'invalid_signup_attribution_window', __( 'Invalid signup attribution window.', 'extrachill-analytics' ), array( 'status' => 400 ) );
	}

	$end    = $now - $end_days_ago * DAY_IN_SECONDS;
	$window = array(
		'days'          => $days,
		'end_days_ago'  => $end_days_ago,
		'start_at'      => gmdate( 'Y-m-d H:i:s', $end - $days * DAY_IN_SECONDS ),
		'end_exclusive' => gmdate( 'Y-m-d H:i:s', $end ),
		'as_of'         => gmdate( 'Y-m-d H:i:s', $now ),
	);
	$rows   = extrachill_analytics_signup_attribution_query( $window, $source );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}

	return array(
		'window' => $window,
		'source' => $source,
	) + extrachill_analytics_signup_attribution_rollup( $rows, ! empty( $input['detail'] ) );
}

/**
 * Read one row per registration, including those without a visitor ID.
 *
 * The registration window uses event_type_created. History probes only the
 * selected visitor/account through visitor_created and user_id_idx; no lower
 * date bound on browsing so first touches can predate the registration window.
 * Timestamp then ID separates pre/post events recorded in the same second.
 *
 * @param array  $window UTC report boundaries.
 * @param string $source Registration source, or empty for all.
 * @return array|WP_Error Registration rows or read error.
 */
function extrachill_analytics_signup_attribution_query( array $window, $source ) {
	global $wpdb;

	$table          = extrachill_analytics_events_table();
	$signup_human   = extrachill_analytics_human_events_sql( 'signup' );
	$view_human     = extrachill_analytics_human_events_sql( 'views' );
	$activity_human = extrachill_analytics_human_events_sql( 'activity' );
	$source_sql     = '' === $source ? '' : "AND JSON_EXTRACT(signup.event_data, '$.source') = JSON_EXTRACT(%s, '$')";
	$args           = array( EC_ANALYTICS_EVENT_USER_REGISTRATION, $window['start_at'], $window['end_exclusive'] );
	if ( '' !== $source ) {
		$args[] = wp_json_encode( $source );
	}

	// Activity can be logged in on a different browser, or logged out with the
	// signup visitor ID. Keep the two indexable probes separate. Automated
	// email, registration and reminder rows are not evidence of engagement.
	$activity_sql  = "activity.created_at >= cohort.created_at AND activity.created_at <= %s
		AND (activity.created_at > cohort.created_at OR activity.id > cohort.id)
		AND activity.event_type NOT IN (%s, %s, %s, %s)
		AND NOT (activity.event_type = %s AND COALESCE(JSON_EXTRACT(activity.event_data, '$.context') = JSON_EXTRACT('\"registration\"', '$'), 0))
		AND {$activity_human}";
	$activity_args = array(
		$window['as_of'],
		EC_ANALYTICS_EVENT_USER_REGISTRATION,
		EC_ANALYTICS_EVENT_EMAIL_SENT,
		EC_ANALYTICS_EVENT_EMAIL_FAILED,
		EC_ANALYTICS_EVENT_ONBOARDING_REMINDER_SENT,
		EC_ANALYTICS_EVENT_NEWSLETTER_SIGNUP,
	);

	// Opposite dense ranks sum to distinct UTC dates + 1. This lets us count
	// days and views and keep the earliest view ID in the same history join.
	// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery -- Code-defined query fragments and table; all inputs are bound via prepare().
	$sql  = "WITH cohort AS (
		SELECT signup.id, signup.created_at, signup.source_url, signup.event_data, NULLIF(signup.visitor_id, '') AS visitor_id,
			COALESCE(NULLIF(CAST(REPLACE(JSON_EXTRACT(signup.event_data, '$.user_id'), '\"', '') AS UNSIGNED), 0), NULLIF(signup.user_id, 0)) AS account_id
		FROM {$table} AS signup
		WHERE signup.event_type = %s AND signup.created_at >= %s AND signup.created_at < %s
			AND {$signup_human} {$source_sql}
	), ranked AS (
		SELECT cohort.id AS signup_id, views.id AS first_view_id,
			COUNT(views.id) OVER (PARTITION BY cohort.id) AS pageviews,
			DENSE_RANK() OVER (PARTITION BY cohort.id ORDER BY DATE(views.created_at) ASC)
				+ DENSE_RANK() OVER (PARTITION BY cohort.id ORDER BY DATE(views.created_at) DESC) - 1 AS active_days,
			ROW_NUMBER() OVER (PARTITION BY cohort.id ORDER BY views.created_at, views.id) AS first_rank
		FROM cohort
		LEFT JOIN {$table} AS views ON views.visitor_id = cohort.visitor_id AND views.event_type = %s
			AND views.created_at <= cohort.created_at
			AND (views.created_at < cohort.created_at OR views.id < cohort.id)
			AND {$view_human}
	)
	SELECT cohort.id, cohort.created_at, cohort.account_id, cohort.source_url, cohort.event_data,
		cohort.visitor_id IS NOT NULL AS has_visitor, ranked.pageviews, ranked.active_days,
		landing.created_at AS landing_at, landing.source_url AS landing_url,
		landing.event_data AS landing_data, landing.blog_id AS landing_blog_id,
		CASE WHEN ranked.pageviews > 0 THEN 0 ELSE (
			EXISTS (SELECT 1 FROM {$table} AS activity WHERE activity.user_id = cohort.account_id AND {$activity_sql})
			OR EXISTS (SELECT 1 FROM {$table} AS activity WHERE activity.visitor_id = cohort.visitor_id AND {$activity_sql})
		) END AS has_post_activity
	FROM cohort
	JOIN ranked ON ranked.signup_id = cohort.id AND ranked.first_rank = 1
	LEFT JOIN {$table} AS landing ON landing.id = ranked.first_view_id
	ORDER BY cohort.created_at, cohort.id";
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( EC_ANALYTICS_EVENT_PAGEVIEW ), $activity_args, $activity_args ) ), ARRAY_A );
	// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery

	if ( '' !== $wpdb->last_error ) {
		return new WP_Error( 'signup_attribution_query_failed', __( 'Could not read signup attribution.', 'extrachill-analytics' ), array( 'status' => 500 ) );
	}

	return $rows;
}

/**
 * Build headline source/method groups and keep suspects out of their metrics.
 *
 * @param array $rows Stored registration and first touch rows.
 * @param bool  $detail Whether to return account-level rows.
 * @return array Report totals, groups, and optional details.
 */
function extrachill_analytics_signup_attribution_rollup( array $rows, $detail ) {
	$totals        = array_fill_keys( array( 'registrations', 'headline', 'attributed', 'unattributed', 'no_history', 'suspect' ), 0 );
	$groups        = array(
		'headline' => array(),
		'suspect'  => array(),
	);
	$detail_rows   = array();
	$network_hosts = array( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
	if ( function_exists( 'ec_get_domain_map' ) ) {
		$network_hosts = array_merge( $network_hosts, array_keys( ec_get_domain_map() ) );
	}
	if ( function_exists( 'ec_get_blog_ids' ) && function_exists( 'ec_get_site_url' ) ) {
		foreach ( array_keys( ec_get_blog_ids() ) as $site ) {
			$network_hosts[] = (string) wp_parse_url( ec_get_site_url( $site ), PHP_URL_HOST );
		}
	}

	foreach ( $rows as $row ) {
		$data      = (array) json_decode( (string) $row['event_data'], true );
		$source    = extrachill_analytics_normalize_campaign_value( $data['source'] ?? '' );
		$method    = extrachill_analytics_normalize_campaign_value( $data['method'] ?? '' );
		$source    = '' === $source ? 'unknown' : $source;
		$method    = '' === $method ? 'unknown' : $method;
		$pageviews = (int) $row['pageviews'];
		$visits    = $pageviews > 0 ? (int) $row['active_days'] : 0;
		$account   = (int) $row['account_id'];
		$status    = ! $row['has_visitor'] ? 'unattributed' : ( $pageviews > 0 ? 'attributed' : 'no_history' );
		$suspect   = false;
		if ( $account > 0 && 0 === $pageviews && ! $row['has_post_activity'] ) {
			$user    = get_userdata( $account );
			$suspect = $user && extrachill_analytics_is_suspect_signup( $user->user_login, false, false );
		}
		$bucket = $suspect ? 'suspect' : 'headline';
		++$totals['registrations'];
		++$totals[ $status ];
		++$totals[ $bucket ];

		$signup_page  = extrachill_analytics_canonicalize_tracked_url( (string) $row['source_url'] );
		$landing_url  = extrachill_analytics_canonicalize_tracked_url( (string) $row['landing_url'] );
		$landing_host = (string) wp_parse_url( $landing_url, PHP_URL_HOST );
		$landing_blog = (int) $row['landing_blog_id'];
		$surface      = '';
		$referrer     = null;
		$elapsed      = null;
		if ( $pageviews > 0 ) {
			$site     = function_exists( 'ec_get_blog_slug_by_id' ) ? (string) ec_get_blog_slug_by_id( $landing_blog ) : '';
			$surface  = '' !== $site ? $site : ( '' !== $landing_host ? $landing_host : 'blog-' . $landing_blog );
			$referrer = extrachill_analytics_signup_referrer_class( (array) json_decode( (string) $row['landing_data'], true ), $landing_host, $network_hosts );
			$elapsed  = (int) strtotime( $row['created_at'] . ' UTC' ) - (int) strtotime( $row['landing_at'] . ' UTC' );
		}

		$key = $source . ':' . $method;
		if ( ! isset( $groups[ $bucket ][ $key ] ) ) {
			$groups[ $bucket ][ $key ] = array(
				'source'                   => $source,
				'method'                   => $method,
				'count'                    => 0,
				'unattributed'             => 0,
				'visits'                   => array(),
				'days'                     => array(),
				'top_first_touch_surfaces' => array(),
				'top_referrer_classes'     => array(),
				'top_signup_pages'         => array(),
			);
		}
		$group = $groups[ $bucket ][ $key ];
		++$group['count'];
		if ( 'unattributed' === $status ) {
			++$group['unattributed'];
		} else {
			$group['visits'][] = $visits;
		}
		if ( null !== $elapsed ) {
			$group['days'][]                               = $elapsed / DAY_IN_SECONDS;
			$group['top_first_touch_surfaces'][ $surface ] = ( $group['top_first_touch_surfaces'][ $surface ] ?? 0 ) + 1;
			$group['top_referrer_classes'][ $referrer ]    = ( $group['top_referrer_classes'][ $referrer ] ?? 0 ) + 1;
		}
		if ( '' !== $signup_page ) {
			$group['top_signup_pages'][ $signup_page ] = ( $group['top_signup_pages'][ $signup_page ] ?? 0 ) + 1;
		}
		$groups[ $bucket ][ $key ] = $group;

		if ( $detail ) {
			$detail_rows[] = array(
				'registration_event_id' => (int) $row['id'],
				'user_id'               => $account > 0 ? $account : null,
				'source'                => $source,
				'method'                => $method,
				'attribution'           => $status,
				'suspect'               => $suspect,
				'signed_up_at'          => $row['created_at'],
				'signup_page'           => $signup_page,
				'first_touch_at'        => $row['landing_at'],
				'first_landing_url'     => $landing_url,
				'first_landing_host'    => $landing_host,
				'first_touch_surface'   => $surface,
				'first_referrer_class'  => $referrer,
				'pre_signup_visits'     => $row['has_visitor'] ? $visits : null,
				'pre_signup_pageviews'  => $row['has_visitor'] ? $pageviews : null,
				'seconds_to_signup'     => $elapsed,
			);
		}
	}

	$report = array(
		'totals'         => $totals,
		'groups'         => extrachill_analytics_signup_attribution_groups( $groups['headline'] ),
		'suspect_groups' => extrachill_analytics_signup_attribution_groups( $groups['suspect'] ),
	);
	if ( $detail ) {
		$report['details'] = $detail_rows;
	}
	return $report;
}

/**
 * Finish group metrics with exact medians and bounded top lists.
 *
 * @param array $groups Intermediate groups, keyed by source and method.
 * @return array Ordered group list.
 */
function extrachill_analytics_signup_attribution_groups( array $groups ) {
	ksort( $groups, SORT_STRING );
	uasort( $groups, static fn( $a, $b ) => $b['count'] <=> $a['count'] );
	foreach ( $groups as &$group ) {
		$group['median_days_to_signup']    = extrachill_analytics_signup_attribution_median( $group['days'] );
		$group['median_pre_signup_visits'] = extrachill_analytics_signup_attribution_median( $group['visits'] );
		unset( $group['days'], $group['visits'] );
		foreach ( array( 'top_first_touch_surfaces', 'top_referrer_classes', 'top_signup_pages' ) as $key ) {
			ksort( $group[ $key ], SORT_STRING );
			arsort( $group[ $key ], SORT_NUMERIC );
			$group[ $key ] = array_slice( $group[ $key ], 0, 10, true );
		}
	}
	return array_values( $groups );
}

/**
 * Compute a median without treating missing observations as zero.
 *
 * @param array $values Numeric observations.
 * @return float|null Median, or null for an empty sample.
 */
function extrachill_analytics_signup_attribution_median( array $values ) {
	$count = count( $values );
	if ( 0 === $count ) {
		return null;
	}
	sort( $values, SORT_NUMERIC );
	return ( $values[ intdiv( $count - 1, 2 ) ] + $values[ intdiv( $count, 2 ) ] ) / 2.0;
}

/**
 * Classify acquisition using only the first pageview's stored signals.
 *
 * @param array  $data Landing pageview payload.
 * @param string $landing_host Landing URL host.
 * @param array  $network_hosts Known network hosts.
 * @return string First referrer class.
 */
function extrachill_analytics_signup_referrer_class( array $data, $landing_host, array $network_hosts ) {
	$medium = extrachill_analytics_normalize_campaign_value( $data['utm_medium'] ?? '' );
	$source = extrachill_analytics_normalize_campaign_value( $data['utm_source'] ?? '' );
	if ( in_array( $medium, array( 'email', 'e-mail', 'newsletter' ), true ) || in_array( $source, array( 'email', 'newsletter' ), true ) ) {
		return 'email-utm';
	}

	$referrer_host = $data['referrer_host'] ?? '';
	$host          = is_string( $referrer_host ) ? extrachill_analytics_normalize_referrer_host( '//' . $referrer_host, '' ) : '';
	if ( '' === $host ) {
		return 'direct';
	}
	foreach ( array_merge( $network_hosts, array( $landing_host ) ) as $internal ) {
		$internal_host = extrachill_analytics_normalize_referrer_host( '//' . $internal, '' );
		if ( $host === $internal_host ) {
			return 'internal';
		}
	}

	$domains = array(
		'ai'     => array( 'chatgpt.com', 'openai.com', 'perplexity.ai', 'claude.ai', 'gemini.google.com', 'copilot.microsoft.com', 'grok.com' ),
		'search' => array( 'bing.com', 'duckduckgo.com', 'search.yahoo.com', 'search.brave.com', 'ecosia.org', 'yandex.com' ),
		'social' => extrachill_analytics_outbound_category_patterns()['social'] ?? array(),
	);
	foreach ( $domains as $class => $hosts ) {
		foreach ( $hosts as $domain ) {
			if ( $domain === $host || str_ends_with( $host, '.' . $domain ) ) {
				return $class;
			}
		}
	}
	return preg_match( '/^(?:[a-z0-9-]+\.)?google\.(?:com|[a-z]{2}|co\.[a-z]{2}|com\.[a-z]{2})$/D', $host ) ? 'search' : 'other';
}

<?php
/**
 * First-touch acquisition for converting visitors.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Conversion event types supported by the acquisition report. */
const EC_ANALYTICS_CONVERSION_SOURCE_EVENTS = array(
	EC_ANALYTICS_EVENT_FORM_SUBMIT,
	EC_ANALYTICS_EVENT_USER_REGISTRATION,
	EC_ANALYTICS_EVENT_NEWSLETTER_SIGNUP,
	EC_ANALYTICS_EVENT_ARTIST_SIGNUP_STARTED,
	EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED,
	EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH,
);

/**
 * Register the conversion sources report.
 */
function extrachill_analytics_register_conversion_sources_ability() {
	wp_register_ability(
		'extrachill/get-conversion-sources',
		array(
			'label'               => __( 'Get Conversion Sources', 'extrachill-analytics' ),
			'description'         => __( 'Rank first-touch sources and their landing paths by distinct converting visitors. Report recorded attempts separately.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'conversion' ),
				'properties' => array(
					'conversion' => array(
						'type' => 'string',
						'enum' => EC_ANALYTICS_CONVERSION_SOURCE_EVENTS,
					),
					'form'       => array(
						'type'        => 'string',
						'description' => __( 'Exact form identifier, only for form_submit.', 'extrachill-analytics' ),
					),
					'days'       => array(
						'type'        => 'integer',
						'description' => __( 'Rolling UTC lookback in days. An explicit date pair takes precedence.', 'extrachill-analytics' ),
						'default'     => 28,
						'minimum'     => 1,
						'maximum'     => EXTRACHILL_ANALYTICS_MAX_DATE_RANGE_DAYS,
					),
					'start_date' => array(
						'type'        => 'string',
						'description' => __( 'Inclusive UTC start date (Y-m-d). Supply with end_date.', 'extrachill-analytics' ),
					),
					'end_date'   => array(
						'type'        => 'string',
						'description' => __( 'Inclusive UTC end date (Y-m-d). Supply with start_date.', 'extrachill-analytics' ),
					),
					'blog_id'    => array(
						'type'        => 'integer',
						'description' => __( 'Limit conversions to this blog ID. Zero reports the network. First touch is always network-wide.', 'extrachill-analytics' ),
						'default'     => 0,
						'minimum'     => 0,
					),
					'top_paths'  => array(
						'type'        => 'integer',
						'description' => __( 'Maximum landing paths to return per source.', 'extrachill-analytics' ),
						'default'     => 10,
						'minimum'     => 1,
						'maximum'     => 100,
					),
				),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Aggregate totals, ranked sources with landing paths, and UTC conversion window.', 'extrachill-analytics' ),
			),
			'execute_callback'    => 'extrachill_analytics_ability_get_conversion_sources',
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
 * Return ranked acquisition sources and their landing paths.
 *
 * @param array $input Report scope.
 * @return array|WP_Error Report or validation/read error.
 */
function extrachill_analytics_ability_get_conversion_sources( $input ) {
	$conversion = $input['conversion'] ?? '';
	$form       = trim( $input['form'] ?? '' );
	$blog_id    = (int) ( $input['blog_id'] ?? 0 );
	$days       = (int) ( $input['days'] ?? 28 );
	$top_paths  = (int) ( $input['top_paths'] ?? 10 );
	$window     = extrachill_analytics_resolve_date_range( $input );
	if ( is_wp_error( $window ) ) {
		return $window;
	}
	if ( ! in_array( $conversion, EC_ANALYTICS_CONVERSION_SOURCE_EVENTS, true )
		|| ( '' !== $form && EC_ANALYTICS_EVENT_FORM_SUBMIT !== $conversion )
		|| $blog_id < 0 || $days < 1 || $days > EXTRACHILL_ANALYTICS_MAX_DATE_RANGE_DAYS
		|| $top_paths < 1 || $top_paths > 100
	) {
		return new WP_Error( 'invalid_conversion_sources_scope', __( 'Invalid conversion, form filter, or report bounds.', 'extrachill-analytics' ), array( 'status' => 400 ) );
	}

	$now    = time();
	$window = $window ?? array(
		'start_at'      => gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS ),
		'end_exclusive' => gmdate( 'Y-m-d H:i:s', $now + 1 ),
		'days'          => $days,
	);
	$rows   = extrachill_analytics_conversion_sources_query( $conversion, $form, $blog_id, $window );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}

	return array(
		'conversion' => $conversion,
		'form'       => $form,
		'blog_id'    => $blog_id,
		'window'     => $window,
		'top_paths'  => $top_paths,
	) + extrachill_analytics_conversion_sources_rollup( $rows, $top_paths );
}

/**
 * Group the bounded conversion cohort first, then join its pageview history.
 *
 * The derived cohort uses event_type_created. The left join can probe
 * visitor_created only for cohort members, at or before their earliest
 * matching conversion. Rank narrow pageview IDs before reading the payload.
 * No pageview lower date bound or blog filter: that would erase first touches
 * from before the conversion window or on another network site.
 *
 * @param string $conversion Conversion event type.
 * @param string $form Exact form identifier, or empty for all forms.
 * @param int    $blog_id Conversion blog ID, or zero for network-wide.
 * @param array  $window UTC boundaries.
 * @return array|WP_Error One record per identified converter, plus any anonymous attempts.
 */
function extrachill_analytics_conversion_sources_query( $conversion, $form, $blog_id, array $window ) {
	global $wpdb;

	$table = extrachill_analytics_events_table();
	$where = array( 'event_type = %s', 'created_at >= %s', 'created_at < %s', extrachill_analytics_human_events_sql() );
	$args  = array( $conversion, $window['start_at'], $window['end_exclusive'] );
	if ( $blog_id > 0 ) {
		$where[] = 'blog_id = %d';
		$args[]  = $blog_id;
	}
	if ( '' !== $form ) {
		$where[] = "JSON_EXTRACT(event_data, '$.form') = %s";
		$args[]  = $form;
	}
	$where_sql  = implode( ' AND ', $where );
	$view_human = extrachill_analytics_human_events_sql( 'views' );
	$args[]     = EC_ANALYTICS_EVENT_PAGEVIEW;

	// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery -- Code-defined SQL and table name; all report values are prepared.
	$sql  = "SELECT ranked.attempts, ranked.identified, landing.id AS landing_id, landing.source_url, landing.event_data
		FROM (
			SELECT cohort.attempts, cohort.visitor_id IS NOT NULL AS identified, views.id AS landing_id,
				ROW_NUMBER() OVER (PARTITION BY cohort.visitor_id ORDER BY views.created_at ASC, views.id ASC) AS touch_rank
			FROM (
				SELECT NULLIF(visitor_id, '') AS visitor_id, MIN(created_at) AS converted_at, COUNT(*) AS attempts
				FROM {$table}
				WHERE {$where_sql}
				GROUP BY NULLIF(visitor_id, '')
			) AS cohort
			LEFT JOIN {$table} AS views ON views.visitor_id = cohort.visitor_id
				AND views.event_type = %s AND views.created_at <= cohort.converted_at AND {$view_human}
		) AS ranked
		LEFT JOIN {$table} AS landing ON landing.id = ranked.landing_id
		WHERE ranked.touch_rank = 1";
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery

	if ( '' !== $wpdb->last_error ) {
		return new WP_Error( 'conversion_sources_query_failed', __( 'Could not read conversion sources.', 'extrachill-analytics' ), array( 'status' => 500 ) );
	}

	return $rows;
}

/**
 * Aggregate the cohort without returning visitor identifiers.
 *
 * @param array $rows First touches and conversion row counts.
 * @param int   $top_paths Number of paths to keep per source.
 * @return array Totals and ranked sources.
 */
function extrachill_analytics_conversion_sources_rollup( array $rows, $top_paths ) {
	$totals = array(
		'attempts'                     => 0,
		'attempts_without_identity'    => 0,
		'distinct_visitors'            => 0,
		'visitors_without_first_touch' => 0,
	);
	$counts = array();
	$paths  = array();
	foreach ( $rows as $row ) {
		$totals['attempts'] += (int) $row['attempts'];
		if ( ! $row['identified'] ) {
			$totals['attempts_without_identity'] += (int) $row['attempts'];
			continue;
		}
		++$totals['distinct_visitors'];
		if ( null === $row['landing_id'] ) {
			++$totals['visitors_without_first_touch'];
		}

		$data   = (array) json_decode( (string) $row['event_data'], true );
		$source = trim( (string) ( $data['utm_source'] ?? '' ) );
		if ( '' === $source && ! empty( $data['referrer_host'] ) ) {
			// The writer stores a host, never a raw referrer URL. Do not use the report request's host.
			$source = extrachill_analytics_normalize_referrer_host( '//' . $data['referrer_host'], '' );
		}
		$source            = '' === $source ? 'direct' : $source;
		$counts[ $source ] = ( $counts[ $source ] ?? 0 ) + 1;

		$url  = extrachill_analytics_canonicalize_tracked_url( (string) $row['source_url'] );
		$path = extrachill_analytics_normalize_route_path( $url );
		if ( '' !== $path ) {
			$paths[ $source ][ $path ] = ( $paths[ $source ][ $path ] ?? 0 ) + 1;
		}
	}

	$sources = array();
	ksort( $counts, SORT_STRING );
	arsort( $counts, SORT_NUMERIC );
	foreach ( $counts as $source => $visitors ) {
		$landing_paths = $paths[ $source ] ?? array();
		ksort( $landing_paths, SORT_STRING );
		arsort( $landing_paths, SORT_NUMERIC );
		$top = array();
		foreach ( array_slice( $landing_paths, 0, $top_paths, true ) as $path => $count ) {
			$top[] = array(
				'path'              => $path,
				'distinct_visitors' => $count,
			);
		}
		$sources[] = array(
			'source'            => (string) $source,
			'distinct_visitors' => $visitors,
			'landing_paths'     => $top,
		);
	}

	return array(
		'totals'  => $totals,
		'sources' => $sources,
	);
}

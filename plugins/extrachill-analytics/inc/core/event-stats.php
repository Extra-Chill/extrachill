<?php
/**
 * Aggregate-only analytics reads for authorized event pages.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read a set of authorized event pages in one analytics statement.
 *
 * @param int   $blog_id Events blog.
 * @param array $pages   Authorized event IDs and their current canonical URLs/paths.
 * @param array $window  UTC boundaries from the date-range resolver.
 * @param bool  $group   Include per-event rows and cumulative counts through end_date.
 * @return array|WP_Error
 */
function extrachill_analytics_query_event_stats( int $blog_id, array $pages, array $window, bool $group ) {
	global $wpdb;

	$empty = array(
		'page_views'      => 0,
		'unique_visitors' => 0,
		'cta_clicks'      => array_fill_keys( array( 'get_tickets', 'going', 'add_to_calendar', 'event_link' ), 0 ),
		'share_clicks'    => array(),
		'top_referrers'   => array(),
		'top_utm_sources' => array(),
	);
	/** @var array<int, array<string, mixed>> $stats */
	$stats    = array( 0 => $empty );
	$lifetime = array(
		'page_views'   => 0,
		'cta_clicks'   => 0,
		'share_clicks' => 0,
	);
	if ( ! $pages ) {
		return array(
			'totals'   => $empty,
			'events'   => array(),
			'all_time' => $lifetime,
		);
	}

	$values   = array();
	$page_sql = implode( ' UNION ALL ', array_fill( 0, count( $pages ), 'SELECT %d AS event_id, %s AS url, %s AS path, %s AS published_at' ) );
	foreach ( $pages as $page ) {
		array_push( $values, $page['id'], $page['url'], $page['path'], $page['published_at'] );
		if ( $group ) {
			$stats[ $page['id'] ] = $empty;
		}
	}
	$table    = extrachill_analytics_events_table();
	$human    = extrachill_analytics_human_events_sql( 'a' );
	$start_at = $group ? min( $window['start_at'], min( array_column( $pages, 'published_at' ) ) ) : $window['start_at'];
	$values   = array_merge( $values, array( $blog_id, $start_at, $window['end_exclusive'], (int) $group, $window['start_at'], (int) $group ) );

	// Page views have a stable post ID; clicks only identify their source page.
	// Match the exact canonical absolute URL and path-only forms used by the writers.
	// Keep type/date comparisons sargable against event_type_created. The
	// cumulative branch reads from the earliest in-scope publication date.
	// The literal check covers MariaDB versions that return JSON true as text.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Code-defined CTE and predicates; all scope values are bound.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"WITH pages AS ({$page_sql}),
			matched AS (
				SELECT p.event_id, a.event_type, a.created_at, a.visitor_id,
					CASE a.event_type
						WHEN 'cta_click' THEN CASE LOWER(REPLACE(JSON_EXTRACT(a.event_data, '$.label'), CHAR(34), ''))
							WHEN 'get tickets' THEN 'get_tickets'
							WHEN 'going' THEN 'going'
							WHEN 'add to calendar' THEN 'add_to_calendar'
							WHEN 'event link' THEN 'event_link'
							WHEN 'more info' THEN 'event_link'
						END
						WHEN 'share_click' THEN LOWER(REPLACE(JSON_EXTRACT(a.event_data, '$.destination'), CHAR(34), ''))
					END AS action_name,
					JSON_EXTRACT(a.event_data, '$.referrer_host') AS referrer,
					JSON_EXTRACT(a.event_data, '$.utm_source') AS utm
				FROM {$table} a JOIN pages p ON (
					(a.event_type = 'pageview' AND CAST(JSON_EXTRACT(a.event_data, '$.post_id') AS UNSIGNED) = p.event_id)
					OR (a.event_type IN ('cta_click', 'share_click') AND p.path NOT IN ('', '/') AND a.source_url IN (p.url, p.path) AND a.created_at >= p.published_at)
				)
				WHERE a.blog_id = %d AND a.event_type IN ('pageview', 'cta_click', 'share_click')
					AND a.created_at >= %s AND a.created_at < %s AND {$human}
					AND COALESCE(JSON_EXTRACT(a.event_data, '$.is_bot'), '') <> 'true'
			),
			counted AS (
				SELECT * FROM matched
				WHERE event_type = 'pageview' OR (event_type = 'cta_click' AND action_name IS NOT NULL)
					OR (event_type = 'share_click' AND action_name IN ('native', 'facebook', 'twitter', 'reddit', 'bluesky', 'email', 'copy_link', 'copy_markdown'))
			),
			levels AS (SELECT 0 AS per_event UNION ALL SELECT 1 WHERE %d = 1),
			windowed AS (
				SELECT CASE WHEN l.per_event = 1 THEN c.event_id ELSE 0 END AS row_id, c.*
				FROM counted c CROSS JOIN levels l WHERE c.created_at >= %s
			)
			SELECT row_id, 'page_views' AS metric, '' AS bucket, COUNT(*) AS total,
				COUNT(DISTINCT NULLIF(visitor_id, '')) AS visitors
			FROM windowed WHERE event_type = 'pageview' GROUP BY row_id
			UNION ALL
			SELECT row_id, event_type, action_name, COUNT(*), 0
			FROM windowed WHERE event_type IN ('cta_click', 'share_click') GROUP BY row_id, event_type, action_name
			UNION ALL
			SELECT row_id, 'top_referrers', referrer, COUNT(*), 0
			FROM windowed WHERE event_type = 'pageview' AND referrer NOT IN ('', 'null') GROUP BY row_id, referrer
			UNION ALL
			SELECT row_id, 'top_utm_sources', utm, COUNT(*), 0
			FROM windowed WHERE event_type = 'pageview' AND utm NOT IN ('', 'null') GROUP BY row_id, utm
			UNION ALL
			SELECT 0, 'all_time', event_type, COUNT(*), 0 FROM counted WHERE %d = 1 GROUP BY event_type",
			$values
		),
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
		return new WP_Error( 'event_stats_query_failed', __( 'Event stats could not be read.', 'extrachill-analytics' ), array( 'status' => 503 ) );
	}

	foreach ( $rows as $row ) {
		$id     = (int) $row['row_id'];
		$count  = (int) $row['total'];
		$bucket = $row['bucket'];
		switch ( $row['metric'] ) {
			case 'page_views':
				$stats[ $id ]['page_views']      = $count;
				$stats[ $id ]['unique_visitors'] = (int) $row['visitors'];
				break;
			case 'cta_click':
			case 'share_click':
				$stats[ $id ][ $row['metric'] . 's' ][ $bucket ] = $count;
				break;
			case 'top_referrers':
				$bucket = trim( $bucket, '"' );
				// Do not expose IP-literal referrers or any malformed historical paths.
				if ( preg_match( '/^[a-z0-9-]+(?:\.[a-z0-9-]+)+\.?$/iD', $bucket ) && preg_match( '/[a-z]/i', $bucket ) && ! filter_var( $bucket, FILTER_VALIDATE_IP ) ) {
					$stats[ $id ]['top_referrers'][ $bucket ] = $count;
				}
				break;
			case 'top_utm_sources':
				$bucket = trim( $bucket, '"' );
				if ( extrachill_analytics_normalize_campaign_value( $bucket ) === $bucket && ! filter_var( $bucket, FILTER_VALIDATE_IP ) && preg_match( '/[a-z]/i', $bucket ) ) {
					$stats[ $id ]['top_utm_sources'][ $bucket ] = $count;
				}
				break;
			case 'all_time':
				$lifetime[ 'pageview' === $bucket ? 'page_views' : $bucket . 's' ] = $count;
				break;
		}
	}

	foreach ( $stats as &$row ) {
		foreach ( array( 'top_referrers', 'top_utm_sources' ) as $metric ) {
			ksort( $row[ $metric ], SORT_STRING );
			arsort( $row[ $metric ], SORT_NUMERIC );
			$row[ $metric ] = array_slice( $row[ $metric ], 0, 10, true );
		}
	}
	unset( $row );

	$totals = $stats[0];
	unset( $stats[0] );
	return $group ? array(
		'totals'   => $totals,
		'events'   => $stats,
		'all_time' => $lifetime,
	) : array( 'totals' => $totals );
}

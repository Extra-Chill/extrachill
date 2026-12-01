<?php
/**
 * Link Page Analytics — Provider, Write Path, and Prune
 *
 * ECA is the sole owner of artist link-page analytics (extrachill-analytics#94):
 * the store (see inc/database/link-page-analytics-db.php), the write path, the
 * read provider, and the daily prune.
 *
 *   - WRITE PATH: listeners on `extrachill_link_page_view_recorded` (fired by
 *     ECA's own track-page-view ability) and `extrachill_link_click_recorded`
 *     (fired by the extrachill-api click route) that INSERT ... ON DUPLICATE
 *     KEY UPDATE into the daily-aggregate tables.
 *   - READ PROVIDER: `extrachill_analytics_provide_link_page_analytics()`
 *     registered on the `extrachill_get_link_page_analytics` filter, returning the unchanged
 *     frontend contract (summary / chart_data{labels,datasets} / top_links).
 *   - TAB VIEWS (#2076): `extrachill_link_page_tab_view_recorded` (fired by
 *     the click route for `link_page_tab_view`) writes the per-tab daily
 *     table; the read provider adds `tab_views` for pages with tabs.
 *   - PRUNE: a daily cron that drops rows older than 90 days.
 *
 * Ownership history: this logic was lifted from extrachill-artist-platform (AP)
 * and the ownership flip completed in AP#89 / ECA#94 (both shipped 2026-06-27;
 * first AP release without the duplicate callbacks was v1.13.1). A temporary
 * coexistence shim detached AP's duplicate callbacks during the cutover; it was
 * removed in extrachill-analytics#132 once AP stopped registering them. ECA
 * declares no dependency on AP and the Extra Chill network upgrades atomically,
 * so no minimum-version gap requires retaining any of that shim.
 *
 * AP now only CONSUMES the read primitive (the artist-analytics React block UI,
 * the beacon JS, and the ownership/resolution helpers ec_get_link_page_for_artist
 * / ec_can_manage_artist / ec_get_artist_id).
 *
 * @package ExtraChill\Analytics
 * @since 0.23.0
 */

defined( 'ABSPATH' ) || exit;

/*
 * ECA write-path listeners. Attached at load time on the action hooks the write
 * routes fire; ECA is the sole writer, so exactly one increment happens per beacon.
 */
add_action( 'extrachill_link_page_view_recorded', 'extrachill_analytics_handle_link_page_view_db_write', 10, 1 );
add_action( 'extrachill_link_click_recorded', 'extrachill_analytics_handle_link_click_db_write', 10, 3 );
add_action( 'extrachill_link_page_tab_view_recorded', 'extrachill_analytics_handle_link_page_tab_view_db_write', 10, 2 );

/*
 * ECA read provider for the extrachill_get_link_page_analytics filter.
 */
add_filter( 'extrachill_get_link_page_analytics', 'extrachill_analytics_provide_link_page_analytics', 20, 5 );

/**
 * Supplies link-page analytics data for the extrachill_get_link_page_analytics
 * filter (consumed by the extrachill-api REST route, ECA's
 * get-link-page-analytics ability, and AP's artist-get-analytics ability).
 *
 * Frontend contract is UNCHANGED from AP's prior provider:
 *   summary{total_views,total_clicks}
 *   chart_data{labels[],datasets[{label,data[]}]}
 *   top_links[{text,identifier,clicks}]
 *
 * Pages with tabs also get `tab_views[{id,slug,label,views}]`, one entry
 * per current tab in tab order (#2076). Pages without tabs are unchanged.
 *
 * The optional exact-window arguments preserve the numeric third argument used
 * by existing consumers. The Analytics ability passes a canonical window as
 * argument four; external consumers may pass raw start/end strings as arguments
 * four and five for validation by this owning provider.
 *
 * @param mixed             $data         Prior filter value (unused).
 * @param int               $link_page_id Link page post ID.
 * @param int               $date_range   Number of days to include (1-90).
 * @param array|string|null $date_window Canonical window or raw start date.
 * @param string|null       $end_date_input Raw inclusive end date.
 * @return array|WP_Error
 */
function extrachill_analytics_provide_link_page_analytics( $data, $link_page_id, $date_range, $date_window = null, $end_date_input = null ) {
	global $wpdb;

	$link_page_id = absint( $link_page_id );
	if ( ! $link_page_id ) {
		return new WP_Error( 'invalid_link_page', 'Invalid or missing link page ID.', array( 'status' => 400 ) );
	}

	if ( is_array( $date_window ) ) {
		$range      = (int) $date_window['days'];
		$start_date = $date_window['start_date'];
		$end_date   = $date_window['end_date'];
	} elseif (
		( is_string( $date_window ) && '' !== trim( $date_window ) )
		|| ( is_string( $end_date_input ) && '' !== trim( $end_date_input ) )
	) {
		$resolved_window = extrachill_analytics_resolve_date_range(
			array(
				'start_date' => is_string( $date_window ) ? $date_window : '',
				'end_date'   => is_string( $end_date_input ) ? $end_date_input : '',
			),
			90
		);
		if ( is_wp_error( $resolved_window ) ) {
			return $resolved_window;
		}
		$range      = (int) $resolved_window['days'];
		$start_date = $resolved_window['start_date'];
		$end_date   = $resolved_window['end_date'];
	} else {
		$range       = absint( $date_range );
		$range       = $range ? $range : 30;
		$range       = max( 1, min( 90, $range ) );
		$end_date    = current_time( 'Y-m-d' );
		$start_stamp = strtotime( $end_date . ' -' . ( $range - 1 ) . ' days' );
		$start_date  = gmdate( 'Y-m-d', (int) $start_stamp );
	}

	$views_table  = extrachill_analytics_link_page_storage_views_table();
	$clicks_table = extrachill_analytics_link_page_storage_clicks_table();

	$views = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT stat_date, view_count FROM {$views_table} WHERE link_page_id = %d AND stat_date BETWEEN %s AND %s ORDER BY stat_date ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $views_table is a code-defined table name; all values bound via prepare().
			$link_page_id,
			$start_date,
			$end_date
		)
	);

	$clicks = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT stat_date, SUM(click_count) AS click_count FROM {$clicks_table} WHERE link_page_id = %d AND stat_date BETWEEN %s AND %s GROUP BY stat_date ORDER BY stat_date ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $clicks_table is a code-defined table name; all values bound via prepare().
			$link_page_id,
			$start_date,
			$end_date
		)
	);

	$top_links = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT link_url, link_text, SUM(click_count) AS total_clicks FROM {$clicks_table} WHERE link_page_id = %d AND stat_date BETWEEN %s AND %s GROUP BY link_url, link_text ORDER BY total_clicks DESC LIMIT 20", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $clicks_table is a code-defined table name; all values bound via prepare().
			$link_page_id,
			$start_date,
			$end_date
		)
	);

	$view_map  = array();
	$click_map = array();

	foreach ( $views as $row ) {
		$view_map[ $row->stat_date ] = (int) $row->view_count;
	}

	foreach ( $clicks as $row ) {
		$click_map[ $row->stat_date ] = (int) $row->click_count;
	}

	$labels       = array();
	$view_series  = array();
	$click_series = array();

	for ( $i = 0; $i < $range; $i++ ) {
		$date           = gmdate( 'Y-m-d', (int) strtotime( $start_date . ' +' . $i . ' days' ) );
		$labels[]       = $date;
		$view_series[]  = isset( $view_map[ $date ] ) ? $view_map[ $date ] : 0;
		$click_series[] = isset( $click_map[ $date ] ) ? $click_map[ $date ] : 0;
	}

	$total_views  = array_sum( $view_series );
	$total_clicks = array_sum( $click_series );

	$formatted_top_links = array_map(
		static function ( $row ) {
			return array(
				'text'       => $row->link_text,
				'identifier' => $row->link_url,
				'clicks'     => (int) $row->total_clicks,
			);
		},
		$top_links
	);

	$result = array(
		'start_date' => $start_date,
		'end_date'   => $end_date,
		'days'       => $range,
		'summary'    => array(
			'total_views'  => $total_views,
			'total_clicks' => $total_clicks,
		),
		'chart_data' => array(
			'labels'   => $labels,
			'datasets' => array(
				array(
					'label' => 'Page Views',
					'data'  => $view_series,
				),
				array(
					'label' => 'Link Clicks',
					'data'  => $click_series,
				),
			),
		),
		'top_links'  => $formatted_top_links,
	);

	$tabs = extrachill_analytics_link_page_tabs( $link_page_id );
	if ( $tabs ) {
		$result['tab_views'] = extrachill_analytics_link_page_tab_view_counts( $link_page_id, $tabs, $start_date, $end_date );
	}

	return $result;
}

/**
 * Current tabs of a Link Page, as `{id, slug, label}` rows in tab order.
 *
 * Reads the Link Pages runtime when it is loaded; the
 * `extrachill_analytics_link_page_tabs` filter lets other runtimes (and
 * tests) supply them.
 *
 * @param int $link_page_id Link Page post ID.
 * @return array<int,array{id:string,slug:string,label:string}>
 */
function extrachill_analytics_link_page_tabs( $link_page_id ) {
	$tabs = function_exists( 'ec_read_link_page_tabs' ) ? ec_read_link_page_tabs( (int) $link_page_id ) : array();

	/**
	 * Tabs of a Link Page.
	 *
	 * @param array $tabs         Tab rows with `id`, `slug` and `label`.
	 * @param int   $link_page_id Link Page post ID.
	 */
	$tabs  = apply_filters( 'extrachill_analytics_link_page_tabs', $tabs, (int) $link_page_id );
	$clean = array();
	foreach ( is_array( $tabs ) ? $tabs : array() as $tab ) {
		if ( ! is_array( $tab ) || ! isset( $tab['id'] ) || ! is_string( $tab['id'] ) || '' === $tab['id'] ) {
			continue;
		}
		$clean[] = array(
			'id'    => $tab['id'],
			'slug'  => isset( $tab['slug'] ) ? (string) $tab['slug'] : '',
			'label' => isset( $tab['label'] ) ? (string) $tab['label'] : '',
		);
	}
	return $clean;
}

/**
 * Public URLs of a Link Page's tabs.
 *
 * @param int $link_page_id Link Page post ID.
 * @return string[]
 */
function extrachill_analytics_link_page_tab_urls( $link_page_id ) {
	$urls = array();
	if ( function_exists( 'ec_get_link_page_tab_url' ) ) {
		foreach ( extrachill_analytics_link_page_tabs( $link_page_id ) as $tab ) {
			$url = (string) ec_get_link_page_tab_url( (int) $link_page_id, $tab );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}
	}

	/**
	 * Public URLs of a Link Page's tabs.
	 *
	 * @param string[] $urls         Tab URLs.
	 * @param int      $link_page_id Link Page post ID.
	 */
	return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'extrachill_analytics_link_page_tab_urls', $urls, (int) $link_page_id ) ) ) );
}

/**
 * Whether a clicked URL is one of the page's own tab URLs.
 *
 * Ignores the query string and fragment (tab links carry none of their own;
 * stored rows may carry `_gl`) and a missing trailing slash.
 *
 * @param string   $url      Clicked URL.
 * @param string[] $tab_urls Tab URLs.
 * @return bool
 */
function extrachill_analytics_link_page_url_is_tab_url( $url, array $tab_urls ) {
	$strip = static function ( $value ) {
		$value = preg_replace( '/[?#].*$/s', '', (string) $value );
		return strtolower( untrailingslashit( (string) $value ) );
	};

	$url = $strip( $url );
	if ( '' === $url ) {
		return false;
	}
	foreach ( $tab_urls as $tab_url ) {
		if ( $strip( $tab_url ) === $url ) {
			return true;
		}
	}
	return false;
}

/**
 * Per-tab view counts for a window, one entry per current tab in tab order.
 *
 * Rows for deleted tabs are not reported.
 *
 * @param int    $link_page_id Link Page post ID.
 * @param array  $tabs         Rows from `extrachill_analytics_link_page_tabs()`.
 * @param string $start_date   Inclusive start date (Y-m-d).
 * @param string $end_date     Inclusive end date (Y-m-d).
 * @return array<int,array{id:string,slug:string,label:string,views:int}>
 */
function extrachill_analytics_link_page_tab_view_counts( $link_page_id, array $tabs, $start_date, $end_date ) {
	global $wpdb;

	$table = extrachill_analytics_link_page_storage_tab_views_table();
	$rows  = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT tab_id, SUM(view_count) AS total_views FROM {$table} WHERE link_page_id = %d AND stat_date BETWEEN %s AND %s GROUP BY tab_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is a code-defined table name; all values bound via prepare().
			(int) $link_page_id,
			$start_date,
			$end_date
		)
	);

	$counts = array();
	foreach ( (array) $rows as $row ) {
		$counts[ (string) $row->tab_id ] = (int) $row->total_views;
	}

	$out = array();
	foreach ( $tabs as $tab ) {
		$out[] = array(
			'id'    => $tab['id'],
			'slug'  => $tab['slug'],
			'label' => $tab['label'],
			'views' => $counts[ $tab['id'] ] ?? 0,
		);
	}
	return $out;
}

/**
 * Writes one tab view to the daily tab-views table.
 *
 * The tab must be one of the page's current tabs, so the beacon cannot fill
 * the table with arbitrary IDs.
 *
 * @param int    $link_page_id The link page post ID.
 * @param string $tab_id       Stable tab ID.
 */
function extrachill_analytics_handle_link_page_tab_view_db_write( $link_page_id, $tab_id ) {
	global $wpdb;

	$link_page_id = absint( $link_page_id );
	$tab_id       = (string) $tab_id;
	if ( ! $link_page_id || '' === $tab_id || ! in_array( $tab_id, array_column( extrachill_analytics_link_page_tabs( $link_page_id ), 'id' ), true ) ) {
		return;
	}

	extrachill_analytics_link_page_schema_ensure_ready();

	$table_name = extrachill_analytics_link_page_storage_tab_views_table();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_name is a code-defined table name; all values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_name}
				(link_page_id, stat_date, tab_id, view_count)
			VALUES
				(%d, %s, %s, 1)
			ON DUPLICATE KEY UPDATE
				view_count = view_count + 1",
			$link_page_id,
			current_time( 'Y-m-d' ),
			$tab_id
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Writes page-view data to the daily views table.
 *
 * @param int $link_page_id The link page post ID.
 */
function extrachill_analytics_handle_link_page_view_db_write( $link_page_id ) {
	global $wpdb;

	extrachill_analytics_link_page_schema_ensure_ready();

	$today      = current_time( 'Y-m-d' );
	$table_name = extrachill_analytics_link_page_storage_views_table();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_name is a code-defined table name; all values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_name}
				(link_page_id, stat_date, view_count)
			VALUES
				(%d, %s, 1)
			ON DUPLICATE KEY UPDATE
				view_count = view_count + 1",
			$link_page_id,
			$today
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Writes link-click data to the daily aggregation table.
 *
 * @param int    $link_page_id The link page post ID.
 * @param string $link_url     The clicked URL (already normalized by the API).
 * @param string $link_text    The link text at time of click.
 */
function extrachill_analytics_handle_link_click_db_write( $link_page_id, $link_url, $link_text = '' ) {
	global $wpdb;

	// Tab navigation is a tab view, never a link click (#2076). Guards
	// against cached copies of the old tracker.
	if ( extrachill_analytics_link_page_url_is_tab_url( $link_url, extrachill_analytics_link_page_tab_urls( (int) $link_page_id ) ) ) {
		return;
	}

	extrachill_analytics_link_page_schema_ensure_ready();

	$today      = current_time( 'Y-m-d' );
	$table_name = extrachill_analytics_link_page_storage_clicks_table();

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_name is a code-defined table name; all values bound via prepare().
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$table_name}
				(link_page_id, stat_date, link_url, link_text, click_count)
			VALUES
				(%d, %s, %s, %s, 1)
			ON DUPLICATE KEY UPDATE
				click_count = click_count + 1",
			$link_page_id,
			$today,
			$link_url,
			$link_text
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Prunes link-page analytics data older than 90 days from both daily tables.
 */
function extrachill_analytics_prune_link_page_data() {
	global $wpdb;

	$ninety_days_ago = gmdate( 'Y-m-d', strtotime( '-90 days', time() ) );

	$table_views  = extrachill_analytics_link_page_storage_views_table();
	$result_views = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table_views} WHERE stat_date < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_views is a code-defined table name; value bound via prepare().
			$ninety_days_ago
		)
	);

	if ( false === $result_views ) {
		error_log( '[ECA Link Page Analytics Pruning] Error pruning daily views: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional prune-failure log surfacing $wpdb->last_error.
	}

	$table_clicks  = extrachill_analytics_link_page_storage_clicks_table();
	$result_clicks = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table_clicks} WHERE stat_date < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_clicks is a code-defined table name; value bound via prepare().
			$ninety_days_ago
		)
	);

	if ( false === $result_clicks ) {
		error_log( '[ECA Link Page Analytics Pruning] Error pruning daily link clicks: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional prune-failure log surfacing $wpdb->last_error.
	}

	$table_tab_views  = extrachill_analytics_link_page_storage_tab_views_table();
	$result_tab_views = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table_tab_views} WHERE stat_date < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_tab_views is a code-defined table name; value bound via prepare().
			$ninety_days_ago
		)
	);

	if ( false === $result_tab_views ) {
		error_log( '[ECA Link Page Analytics Pruning] Error pruning daily tab views: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional prune-failure log surfacing $wpdb->last_error.
	}
}
add_action( 'extrachill_analytics_link_page_prune_event', 'extrachill_analytics_prune_link_page_data' );

/**
 * Schedules the ECA-owned daily prune cron if not already scheduled.
 */
function extrachill_analytics_schedule_link_page_prune_cron() {
	if ( ! wp_next_scheduled( 'extrachill_analytics_link_page_prune_event' ) ) {
		wp_schedule_event( time(), 'daily', 'extrachill_analytics_link_page_prune_event' );
	}
}
add_action( 'init', 'extrachill_analytics_schedule_link_page_prune_cron' );

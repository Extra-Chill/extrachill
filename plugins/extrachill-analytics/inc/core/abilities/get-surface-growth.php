<?php
/**
 * Get Surface Growth Ability
 *
 * Cross-surface growth-RATE instrument. Answers the recurring, previously
 * un-measured question: *which Extra Chill surface is growing fastest?*
 *
 * The Agent Ping can only read per-surface LEVELS (89k events, 3,202 sessions,
 * 3,935 wire posts, 622 users) and we have historically eyeballed growth from
 * two noisy points ("+474 vs last session"). Worse, each surface uses
 * incompatible units (events vs posts vs profiles vs users vs sessions), so the
 * deltas are un-rankable. This ability turns "the calendar is our fastest-
 * growing surface" from a vibe into a measured, ranked fact.
 *
 * TWO DISTINCT DIMENSIONS, kept separate on purpose:
 *
 *   SUPPLY (inventory growth) — how fast the surface is producing new content:
 *   new events / posts / profiles per week. Deterministic: a plain COUNT(*) of
 *   each surface's published post type over the window, derived directly from
 *   that blog's posts table (no new time-series table — the post_date column IS
 *   the time series). This is "are WE making more?".
 *
 *   DEMAND (audience growth) — how fast real human traffic to the surface is
 *   growing: the organic-sessions slope per host over the window, sourced from
 *   the data-machine `datamachine/google-analytics` ability. We deliberately
 *   lean on ORGANIC sessions (current vs previous equal-length period) rather
 *   than the bot-heavy Direct floor. This is "are MORE PEOPLE coming?".
 *
 * Growing inventory != growing audience. A surface can pump out posts while its
 * audience flatlines, or hold steady inventory while traffic climbs. Collapsing
 * the two would hide exactly the signal we are trying to surface, so they are
 * reported as separate, separately-ranked figures.
 *
 * NORMALIZATION (so different base units become comparable on one axis):
 *   - SUPPLY is normalized to BOTH new-items-per-week AND a percent-growth over
 *     the window (new_in_window / prior_total). The percent figure is the
 *     unit-free axis that lets events, posts, and profiles be ranked together.
 *   - DEMAND is normalized to a percent change in organic sessions (current
 *     period vs previous equal-length period), already unit-free.
 *   Each normalized figure carries its raw numbers so a caller can reproduce it.
 *
 * COVERAGE GAPS, not zeros: where a dimension cannot be measured (GA ability
 * absent / unconfigured, host has no data, a surface has no countable post
 * type), the figure is returned as a `not_instrumented` marker, NEVER a 0. A 0
 * means "measured and flat"; not_instrumented means "we cannot see this yet".
 * Conflating the two would let a blind spot masquerade as stagnation.
 *
 * SCOPE: this is the ability only. The thin `wp extrachill analytics growth`
 * CLI wrapper belongs in extrachill-cli per the canonical-home rule and is a
 * follow-up, not part of this file.
 *
 * @package ExtraChill\Analytics
 * @since 0.12.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the get-surface-growth ability.
 */
function extrachill_analytics_register_surface_growth_ability() {
	wp_register_ability(
		'extrachill/get-surface-growth',
		array(
			'label'               => __( 'Get Surface Growth', 'extrachill-analytics' ),
			'description'         => __( 'Returns a normalized, cross-surface growth-rate read (supply: inventory growth per week; demand: organic-sessions slope) for each live Extra Chill surface, plus a ranked fastest-growing surface. Supply and demand are reported separately. DEMAND BASIS: GA4 organic SESSIONS, expressed as a weekly-trend slope (current window vs the immediately-preceding equal-length window). This is a DIFFERENT lens from the get-demand-drill ability, which attributes demand using GSC CLICKS (~2-3 day lagged) netted across two 4-week windows — so the two can legitimately disagree in sign without either being wrong (GA sessions vs GSC clicks, slope vs net-delta, different windows). For per-page/per-query GSC click attribution, see extrachill/get-demand-drill. Unmeasurable dimensions return a not_instrumented coverage marker, never a zero.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'start_date' => array(
						'type'        => 'string',
						'description' => __( 'Inclusive UTC window start in Y-m-d format. Must be paired with end_date and takes precedence over weeks.', 'extrachill-analytics' ),
					),
					'end_date'   => array(
						'type'        => 'string',
						'description' => __( 'Inclusive UTC window end in Y-m-d format. The comparison is the immediately preceding equal-length window.', 'extrachill-analytics' ),
					),
					'weeks'      => array(
						'type'        => 'integer',
						'description' => __( 'Number of weeks the growth window spans. Default 4. The demand slope compares this window against the immediately-preceding window of equal length.', 'extrachill-analytics' ),
						'default'     => 4,
					),
				),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Object with per-surface supply + demand growth, a normalized comparable figure per surface, and a ranked fastest-growing surface, plus the exact UTC window.', 'extrachill-analytics' ),
			),
			'execute_callback'    => 'extrachill_analytics_ability_get_surface_growth',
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
 * Live-surface definition map.
 *
 * Each surface declares the blog it lives on, the published post type whose
 * COUNT(*) over post_date is its supply signal, and the GA host whose organic
 * sessions are its demand signal. Blog IDs resolve from the
 * canonical extrachill-network map (single source of truth).
 *
 * @return array<string,array{label:string,blog_id:int,post_type:string|string[],host:string,supply_unit:string}>
 */
function extrachill_analytics_surface_growth_map() {
	$blog = function ( $key ) {
		return (int) ec_get_blog_id( $key );
	};

	return array(
		'events'    => array(
			'label'       => 'Events Calendar',
			'blog_id'     => $blog( 'events' ),
			'post_type'   => 'data_machine_events',
			'host'        => 'events.extrachill.com',
			'supply_unit' => 'events',
		),
		'wire'      => array(
			'label'       => 'Festival Wire',
			'blog_id'     => $blog( 'wire' ),
			// Both types count during the festival_wire → news_wire migration.
			'post_type'   => array( 'festival_wire', 'news_wire' ),
			'host'        => 'wire.extrachill.com',
			'supply_unit' => 'posts',
		),
		'community' => array(
			// UGC growth is the community's supply: new topics per week is the
			// closest deterministic proxy for "the forum is producing more".
			'label'       => 'Community',
			'blog_id'     => $blog( 'community' ),
			'post_type'   => 'topic',
			'host'        => 'community.extrachill.com',
			'supply_unit' => 'topics',
		),
		'artist'    => array(
			'label'       => 'Artist Platform',
			'blog_id'     => $blog( 'artist' ),
			'post_type'   => 'artist_profile',
			'host'        => 'artist.extrachill.com',
			'supply_unit' => 'profiles',
		),
		'blog'      => array(
			'label'       => 'Main Blog',
			'blog_id'     => $blog( 'main' ),
			'post_type'   => 'post',
			'host'        => 'extrachill.com',
			'supply_unit' => 'posts',
		),
	);
}

/**
 * Execute callback for get-surface-growth ability.
 *
 * @param array $input Input parameters.
 * @return array|WP_Error Cross-surface growth read or date validation error.
 */
function extrachill_analytics_ability_get_surface_growth( $input ) {
	$date_range = extrachill_analytics_resolve_date_range( $input );
	if ( is_wp_error( $date_range ) ) {
		return $date_range;
	}

	$weeks      = isset( $input['weeks'] ) ? max( 1, (int) $input['weeks'] ) : 4;
	$normalized = $date_range
		? array(
			'start_date' => $date_range['start_date'],
			'end_date'   => $date_range['end_date'],
		)
		: array( 'weeks' => $weeks );

	return extrachill_analytics_report_cache_remember(
		'surface_growth',
		$normalized,
		static function () use ( $normalized ) {
			return extrachill_analytics_compute_surface_growth( $normalized );
		}
	);
}

/**
 * Compute an uncached surface-growth report.
 *
 * @param array $input Normalized input parameters.
 * @return array|WP_Error Cross-surface growth read or date validation error.
 */
function extrachill_analytics_compute_surface_growth( $input ) {
	$date_range = extrachill_analytics_resolve_date_range( $input );
	if ( is_wp_error( $date_range ) ) {
		return $date_range;
	}
	$weeks = isset( $input['weeks'] ) ? max( 1, (int) $input['weeks'] ) : 4;
	$days  = $date_range ? $date_range['days'] : $weeks * 7;
	$weeks = $days / 7;

	$now_utc      = gmdate( 'Y-m-d H:i:s' );
	$window_start = $date_range ? $date_range['start_at'] : gmdate( 'Y-m-d H:i:s', (int) strtotime( "-{$days} days" ) );
	$window_end   = $date_range ? $date_range['end_exclusive'] : $now_utc;
	// Prior equal-length window, used for both the supply % (prior_total is
	// everything before the window) and the demand slope (previous period).
	$prior_window = $date_range ? extrachill_analytics_previous_date_range( $date_range ) : null;
	$prior_start  = $prior_window ? $prior_window['start_at'] : gmdate( 'Y-m-d H:i:s', (int) strtotime( "-{$days} days", (int) strtotime( $window_start ) ) );

	// Resolve the GA ability once. Its absence is a demand coverage gap, not a
	// fatal: every surface's demand figure degrades to not_instrumented.
	$ga_ability   = ( function_exists( 'wp_get_ability' ) )
		? wp_get_ability( 'datamachine/google-analytics' )
		: null;
	$ga_available = ( $ga_ability instanceof WP_Ability );

	$surfaces = array();

	foreach ( extrachill_analytics_surface_growth_map() as $key => $surface ) {
		$supply = extrachill_analytics_surface_supply_growth( $surface, $window_start, $days, $window_end );
		$demand = extrachill_analytics_surface_demand_growth( $surface, $ga_ability, $ga_available, $days, $date_range, $prior_window );

		$surfaces[ $key ] = array(
			'surface'             => $key,
			'label'               => $surface['label'],
			'blog_id'             => $surface['blog_id'],
			'host'                => $surface['host'],
			'supply'              => $supply,
			'demand'              => $demand,
			// Single normalized, unit-free comparison figure per surface. We use
			// the supply percent-per-week growth as the cross-surface axis
			// because every live surface can produce it deterministically, while
			// demand depends on GA being configured. Demand is reported and
			// ranked separately below so it is never silently dropped.
			'growth_pct_per_week' => isset( $supply['pct_per_week'] ) ? $supply['pct_per_week'] : null,
		);
	}

	return array(
		'surfaces'        => array_values( $surfaces ),
		'supply_ranking'  => extrachill_analytics_rank_surfaces( $surfaces, 'supply' ),
		'demand_ranking'  => extrachill_analytics_rank_surfaces( $surfaces, 'demand' ),
		'fastest_growing' => extrachill_analytics_fastest_growing( $surfaces ),
		'weeks'           => $weeks,
		'days'            => $days,
		'start_date'      => $date_range ? $date_range['start_date'] : gmdate( 'Y-m-d', strtotime( $window_start ) ),
		'end_date'        => $date_range ? $date_range['end_date'] : gmdate( 'Y-m-d', strtotime( $window_end ) ),
		'window'          => array(
			'start' => $window_start,
			'end'   => $window_end,
		),
		'prior_window'    => array(
			'start' => $prior_start,
			'end'   => $window_start,
		),
		'ga_available'    => $ga_available,
		'as_of'           => $now_utc,
		'note'            => 'SUPPLY = inventory growth (new published items per week + % over prior total), deterministic COUNT(*) per surface post type. DEMAND = GA4 organic-SESSIONS slope per host (current window vs previous equal window) from datamachine/google-analytics. The two are distinct: growing inventory != growing audience. Unmeasurable dimensions return a not_instrumented marker (coverage gap), never a zero. The cross-surface axis (growth_pct_per_week / fastest_growing) is supply-based because every live surface can produce it; demand is ranked separately and degrades gracefully when GA is unavailable. NOTE ON "DEMAND" vs the demand-drill instrument: this demand figure is a GA4 organic-SESSIONS weekly slope; the extrachill/get-demand-drill ability measures demand from GSC CLICKS (~2-3 day lagged) netted across two windows. They are different lenses (sessions vs clicks, slope vs net-delta, possibly different windows) and can disagree in sign without either being wrong — do not read a sign mismatch between them as a regression. For per-page/per-query GSC click attribution, see extrachill/get-demand-drill.',
	);
}

/**
 * Compute a surface's SUPPLY growth: new published items in the window.
 *
 * Deterministic COUNT(*) of the surface's post type over post_date, plus the
 * prior total (everything published before the window) to express a unit-free
 * percent-over-window and a per-week rate. The blog's posts table is read
 * directly via the canonical per-blog prefix — post_date is the time series, so
 * no new tracking table is needed.
 *
 * @param array  $surface      Surface definition.
 * @param string $window_start UTC lower bound of the window (Y-m-d H:i:s).
 * @param int    $days         Window length in days.
 * @param string $window_end   Exclusive UTC upper bound.
 * @return array Supply growth figure, or a not_instrumented marker.
 */
function extrachill_analytics_surface_supply_growth( $surface, $window_start, $days, $window_end = '' ) {
	global $wpdb;

	$blog_id    = (int) $surface['blog_id'];
	$post_types = array_values( array_filter( array_map( 'strval', (array) $surface['post_type'] ) ) );

	if ( $blog_id <= 0 || empty( $post_types ) ) {
		return extrachill_analytics_not_instrumented( 'Surface has no countable blog/post type.' );
	}

	// Published posts carry post_date_gmt, so compare directly against the UTC
	// report bounds. This avoids applying today's numeric site offset to a
	// historical window that may cross a daylight-saving transition.
	$prefix = $wpdb->get_blog_prefix( $blog_id );
	$table  = $prefix . 'posts';

	// Guard: the posts table must exist (a decommissioned/absent blog is a
	// coverage gap, not a zero).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( $exists !== $table ) {
		return extrachill_analytics_not_instrumented( 'Posts table for this surface is not available.' );
	}

	// $table is an internal, trusted blog-prefix table name from
	// $wpdb->get_blog_prefix() — never user input — and cannot be passed as a
	// prepare() placeholder. Values are placeholdered. Direct aggregate reads
	// are intentional (no cache layer for these cross-surface counts).
	// $type_in is a list of %s placeholders, one per post type.
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$type_in = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

	// New items inside the window.
	if ( '' !== $window_end ) {
		$new_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE post_type IN ({$type_in}) AND post_status = 'publish' AND post_date_gmt >= %s AND post_date_gmt < %s",
				array_merge( $post_types, array( $window_start, $window_end ) )
			)
		);
	} else {
		$new_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE post_type IN ({$type_in}) AND post_status = 'publish' AND post_date_gmt >= %s",
				array_merge( $post_types, array( $window_start ) )
			)
		);
	}

	// Prior total: everything published before the window. Basis for the
	// percent-growth figure (new_in_window / prior_total).
	$prior_total = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE post_type IN ({$type_in}) AND post_status = 'publish' AND post_date_gmt < %s",
			array_merge( $post_types, array( $window_start ) )
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	$weeks    = $days / 7;
	$per_week = $weeks > 0 ? round( $new_count / $weeks, 2 ) : (float) $new_count;
	// Unit-free axis: percent of the prior catalog added per week. When the
	// surface had no prior catalog (brand-new surface) the percent is undefined
	// rather than infinite — we report the raw per-week rate and flag the basis.
	$pct_per_week = null;
	if ( $prior_total > 0 && $weeks > 0 ) {
		$pct_per_week = round( ( $new_count / $prior_total ) / $weeks * 100, 3 );
	}

	return array(
		'measured'      => true,
		'new_in_window' => $new_count,
		'prior_total'   => $prior_total,
		'per_week'      => $per_week,
		'pct_per_week'  => $pct_per_week,
		'unit'          => $surface['supply_unit'],
		'definition'    => 'New published ' . $surface['supply_unit'] . ' in the window; pct_per_week = (new / prior_total) / weeks * 100. Null pct_per_week means no prior catalog to grow against (raw per_week still given).',
	);
}

/**
 * Compute a surface's DEMAND growth: organic-sessions slope per host.
 *
 * Calls datamachine/google-analytics action=date_stats twice — current window
 * and the immediately-preceding equal-length window — scoped to the surface's
 * host, then sums organic sessions per window from action=traffic_sources so
 * the reported demand leans on real organic sessions rather than the bot-heavy
 * Direct floor. The slope is the percent change in organic sessions between the
 * two windows. If organic sessions cannot be derived for either window, both
 * windows fall back to total sessions and basis is set to 'all_sessions'. Any
 * failure (ability absent, unconfigured, no data) returns a not_instrumented
 * marker — never a zero.
 *
 * @param array           $surface      Surface definition.
 * @param WP_Ability|null $ga_ability   Resolved GA ability (or null).
 * @param bool            $ga_available Whether the GA ability resolved.
 * @param int             $days         Window length in days.
 * @param array|null      $date_range   Exact current window, or null for relative mode.
 * @param array|null      $prior_window Exact previous window, or null for relative mode.
 * @return array Demand growth figure, or a not_instrumented marker.
 */
function extrachill_analytics_surface_demand_growth( $surface, $ga_ability, $ga_available, $days, $date_range = null, $prior_window = null ) {
	if ( ! $ga_available ) {
		return extrachill_analytics_not_instrumented( 'Google Analytics ability (datamachine/google-analytics) is not available on this install.' );
	}

	$host = $surface['host'];

	// Window boundaries as GA-style YYYY-MM-DD dates. GA date_stats excludes
	// "today" (defaults to yesterday) so we mirror that: the current window ends
	// yesterday; the previous window is the equal-length span before it.
	$cur_end    = $date_range ? $date_range['end_date'] : gmdate( 'Y-m-d', (int) strtotime( '-1 day' ) );
	$cur_start  = $date_range ? $date_range['start_date'] : gmdate( 'Y-m-d', (int) strtotime( "-{$days} days" ) );
	$prev_end   = $prior_window ? $prior_window['end_date'] : gmdate( 'Y-m-d', (int) strtotime( '-' . ( $days + 1 ) . ' days' ) );
	$prev_start = $prior_window ? $prior_window['start_date'] : gmdate( 'Y-m-d', (int) strtotime( '-' . ( $days * 2 ) . ' days' ) );

	// The window is $days long; date_stats returns one row per day, so the
	// expected series length is $days. Pass it through so the helper can both
	// request a high-enough row limit AND detect a silently-truncated series.
	$cur_total = extrachill_analytics_ga_sessions_for_window( $ga_ability, $host, $cur_start, $cur_end, $days );
	if ( is_wp_error( $cur_total ) ) {
		return extrachill_analytics_not_instrumented( 'GA date_stats failed for current window: ' . $cur_total->get_error_message() );
	}

	$prev_total = extrachill_analytics_ga_sessions_for_window( $ga_ability, $host, $prev_start, $prev_end, $days );
	if ( is_wp_error( $prev_total ) ) {
		return extrachill_analytics_not_instrumented( 'GA date_stats failed for previous window: ' . $prev_total->get_error_message() );
	}

	// Sum organic sessions per window from traffic_sources so the slope is
	// computed from true organic demand, not a single-window share applied to
	// both periods (which algebraically cancels back to the total-sessions slope).
	$cur_traffic  = extrachill_analytics_ga_traffic_source_stats( $ga_ability, $host, $cur_start, $cur_end );
	$prev_traffic = extrachill_analytics_ga_traffic_source_stats( $ga_ability, $host, $prev_start, $prev_end );

	$organic_basis = 'organic';
	// If organic data can't be derived for EITHER window, fall back to total
	// sessions for BOTH windows. Mixing organic-basis for one window with
	// total-basis for the other would manufacture a misleading slope.
	if ( is_wp_error( $cur_traffic ) || is_wp_error( $prev_traffic ) ) {
		$cur_organic   = $cur_total;
		$prev_organic  = $prev_total;
		$organic_basis = 'all_sessions';
		$organic_share = null;
	} else {
		$cur_organic   = (int) $cur_traffic['organic_sessions'];
		$prev_organic  = (int) $prev_traffic['organic_sessions'];
		$organic_share = $cur_traffic['organic_share'];
	}

	$cur_organic  = (int) $cur_organic;
	$prev_organic = (int) $prev_organic;

	// Percent slope of (organic) sessions, current vs previous equal window.
	$slope_pct = null;
	if ( $prev_organic > 0 ) {
		$slope_pct = round( ( ( $cur_organic - $prev_organic ) / $prev_organic ) * 100, 2 );
	} elseif ( $cur_organic > 0 ) {
		// No prior traffic but current traffic exists: growth is real but the
		// percent base is zero, so we mark it "new" rather than divide by zero.
		$slope_pct = null;
	}

	$weeks        = $days / 7;
	$per_week_pct = ( null !== $slope_pct && $weeks > 0 ) ? round( $slope_pct / $weeks, 3 ) : null;

	return array(
		'measured'          => true,
		'basis'             => $organic_basis,
		'organic_share'     => null !== $organic_share ? round( (float) $organic_share, 4 ) : null,
		'current_sessions'  => $cur_total,
		'previous_sessions' => $prev_total,
		'current_organic'   => $cur_organic,
		'previous_organic'  => $prev_organic,
		'slope_pct'         => $slope_pct,
		'pct_per_week'      => $per_week_pct,
		'is_new_traffic'    => ( null === $slope_pct && $cur_organic > 0 ),
		'definition'        => 'Percent change in organic sessions (current window vs previous equal-length window) for the host, computed from true per-window organic-session sums from traffic_sources. basis=all_sessions means organic data was unavailable for at least one window and total sessions were used for both windows. slope_pct is the full-window percent change; pct_per_week divides that by the number of weeks. slope_pct null with is_new_traffic=true means traffic appeared this window with no prior base.',
	);
}

/**
 * Sum sessions for a host over a GA date window via action=date_stats.
 *
 * The date_stats action returns one row per DAY, so a window of N days is an
 * N-row series. The datamachine/google-analytics ability applies a DEFAULT_LIMIT
 * of 25 rows when no explicit limit is given (returning oldest-first and dropping
 * the NEWEST days past the cap). Summing that truncated series silently
 * understates the current window and manufactures a downward demand slope
 * (analytics#50).
 *
 * To avoid that we (1) request an explicit limit large enough to cover the whole
 * window, and (2) treat a series that still comes back shorter than the expected
 * day-count as a coverage gap (WP_Error) rather than trusting a partial sum — a
 * known-truncated series must never produce a confident slope. The caller maps
 * the WP_Error to a not_instrumented marker, so the figure degrades honestly.
 *
 * @param WP_Ability $ga_ability    GA ability instance.
 * @param string     $host          Hostname filter.
 * @param string     $start         Start date (YYYY-MM-DD).
 * @param string     $end           End date (YYYY-MM-DD).
 * @param int        $expected_days Expected number of daily rows for the window.
 * @return int|WP_Error Total sessions, or error (incl. truncated-series guard).
 */
function extrachill_analytics_ga_sessions_for_window( $ga_ability, $host, $start, $end, $expected_days = 0 ) {
	$expected_days = max( 0, (int) $expected_days );

	// Request enough rows to cover the whole window plus a small buffer. A
	// one-row-per-day series can never exceed the window length, so this stays
	// well under the ability's MAX_LIMIT (10000). Keep a sane floor for callers
	// that don't pass an expected day-count.
	$limit = max( $expected_days + 5, 60 );

	$result = $ga_ability->execute(
		array(
			'action'     => 'date_stats',
			'hostname'   => $host,
			'start_date' => $start,
			'end_date'   => $end,
			'limit'      => $limit,
		)
	);

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	if ( ! is_array( $result ) || empty( $result['success'] ) ) {
		$msg = is_array( $result ) && ! empty( $result['error'] ) ? $result['error'] : 'GA returned no successful result.';
		return new WP_Error( 'ga_demand_failed', $msg );
	}

	$rows      = (array) ( $result['results'] ?? array() );
	$row_count = count( $rows );

	// Truncation guard: if the daily series came back shorter than the window it
	// is supposed to cover, we are summing partial data — which biases the slope.
	// Degrade to a coverage gap rather than report a wrong, confident figure.
	if ( $expected_days > 0 && $row_count < $expected_days ) {
		return new WP_Error(
			'ga_demand_truncated',
			sprintf(
				/* translators: 1: rows returned, 2: expected day count, 3: window start, 4: window end. */
				'date_stats returned a truncated daily series (%1$d of %2$d expected days) for %3$s..%4$s; refusing to report a slope from partial data.',
				$row_count,
				$expected_days,
				$start,
				$end
			)
		);
	}

	$total = 0;
	foreach ( $rows as $row ) {
		$total += (int) ( $row['sessions'] ?? 0 );
	}

	return $total;
}

/**
 * Derive the organic share of sessions for a host over a window.
 *
 * Uses action=traffic_sources (grouped by sessionSource / sessionMedium) and
 * counts the share of sessions whose medium is organic. Returns a float 0..1,
 * or null/WP_Error when it can't be derived (caller falls back to all sessions).
 *
 * @param WP_Ability $ga_ability GA ability instance.
 * @param string     $host       Hostname filter.
 * @param string     $start      Start date (YYYY-MM-DD).
 * @param string     $end        End date (YYYY-MM-DD).
 * @return float|null|WP_Error Organic share (0..1), null if no sessions, or error.
 */
function extrachill_analytics_ga_organic_share( $ga_ability, $host, $start, $end ) {
	$stats = extrachill_analytics_ga_traffic_source_stats( $ga_ability, $host, $start, $end );
	return is_wp_error( $stats ) ? $stats : $stats['organic_share'];
}

/**
 * Read organic sessions and share from one traffic_sources response.
 *
 * @param WP_Ability $ga_ability GA ability instance.
 * @param string     $host       Hostname filter.
 * @param string     $start      Start date (YYYY-MM-DD).
 * @param string     $end        End date (YYYY-MM-DD).
 * @return array|WP_Error Traffic-source totals, or error.
 */
function extrachill_analytics_ga_traffic_source_stats( $ga_ability, $host, $start, $end ) {
	$result = $ga_ability->execute(
		array(
			'action'     => 'traffic_sources',
			'hostname'   => $host,
			'start_date' => $start,
			'end_date'   => $end,
			'limit'      => 1000,
		)
	);

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	if ( ! is_array( $result ) || empty( $result['success'] ) ) {
		return new WP_Error( 'ga_organic_failed', is_array( $result ) && ! empty( $result['error'] ) ? $result['error'] : 'GA traffic_sources returned no result.' );
	}

	$total   = 0;
	$organic = 0;
	foreach ( (array) ( $result['results'] ?? array() ) as $row ) {
		$sessions = (int) ( $row['sessions'] ?? 0 );
		$total   += $sessions;
		$medium   = strtolower( (string) ( $row['sessionMedium'] ?? '' ) );
		// GA4 organic mediums: "organic" (search) and "organic_social". We count
		// search organic as the audience-growth signal; treat anything literally
		// containing "organic" as organic to stay robust to GA naming.
		if ( false !== strpos( $medium, 'organic' ) ) {
			$organic += $sessions;
		}
	}

	if ( $total <= 0 ) {
		return array(
			'total_sessions'   => 0,
			'organic_sessions' => 0,
			'organic_share'    => null,
		);
	}

	return array(
		'total_sessions'   => $total,
		'organic_sessions' => $organic,
		'organic_share'    => $organic / $total,
	);
}

/**
 * Sum organic sessions for a host over a GA date window.
 *
 * Uses action=traffic_sources (grouped by sessionSource / sessionMedium) and
 * sums sessions whose medium contains 'organic'. This is the true per-window
 * organic-session count; using it for both windows avoids the algebraic
 * cancellation that happens when one window's organic share is applied to both
 * windows' totals.
 *
 * @param WP_Ability $ga_ability GA ability instance.
 * @param string     $host       Hostname filter.
 * @param string     $start      Start date (YYYY-MM-DD).
 * @param string     $end        End date (YYYY-MM-DD).
 * @return int|WP_Error Organic sessions count, or error.
 */
function extrachill_analytics_ga_organic_sessions( $ga_ability, $host, $start, $end ) {
	$stats = extrachill_analytics_ga_traffic_source_stats( $ga_ability, $host, $start, $end );
	return is_wp_error( $stats ) ? $stats : $stats['organic_sessions'];
}

/**
 * Build a standard "not instrumented" coverage-gap marker.
 *
 * Distinct from a measured zero: signals that a dimension cannot currently be
 * read, so a caller never mistakes a blind spot for stagnation.
 *
 * @param string $reason Human-readable reason.
 * @return array Coverage-gap marker.
 */
function extrachill_analytics_not_instrumented( $reason ) {
	return array(
		'measured'         => false,
		'not_instrumented' => true,
		'reason'           => $reason,
	);
}

/**
 * Rank surfaces by a dimension's normalized per-week percent growth.
 *
 * Only measured surfaces with a non-null pct_per_week participate; coverage
 * gaps are listed separately so they remain visible without polluting the rank.
 *
 * @param array  $surfaces  Per-surface results keyed by surface key.
 * @param string $dimension 'supply' or 'demand'.
 * @return array Ranking with ranked[] and unranked[] (coverage gaps).
 */
function extrachill_analytics_rank_surfaces( $surfaces, $dimension ) {
	$ranked   = array();
	$unranked = array();

	foreach ( $surfaces as $key => $surface ) {
		$dim = $surface[ $dimension ];
		if ( empty( $dim['measured'] ) || ! isset( $dim['pct_per_week'] ) ) {
			$unranked[] = array(
				'surface' => $key,
				'reason'  => ! empty( $dim['reason'] ) ? $dim['reason'] : 'No comparable per-week growth figure for this surface.',
			);
			continue;
		}

		$ranked[] = array(
			'surface'      => $key,
			'label'        => $surface['label'],
			'pct_per_week' => (float) $dim['pct_per_week'],
		);
	}

	usort(
		$ranked,
		static function ( $a, $b ) {
			return $b['pct_per_week'] <=> $a['pct_per_week'];
		}
	);

	return array(
		'ranked'   => $ranked,
		'unranked' => $unranked,
	);
}

/**
 * Determine the single fastest-growing surface on the cross-surface axis.
 *
 * The axis is supply pct_per_week (every live surface can produce it). Returns
 * the top-ranked surface plus its demand figure for context, or a clear marker
 * when nothing is rankable.
 *
 * @param array $surfaces Per-surface results keyed by surface key.
 * @return array Fastest-growing descriptor.
 */
function extrachill_analytics_fastest_growing( $surfaces ) {
	$supply_rank = extrachill_analytics_rank_surfaces( $surfaces, 'supply' );

	if ( empty( $supply_rank['ranked'] ) ) {
		return array(
			'surface' => null,
			'reason'  => 'No surface produced a comparable supply growth figure.',
		);
	}

	$top = $supply_rank['ranked'][0];
	$key = $top['surface'];

	return array(
		'surface'      => $key,
		'label'        => $top['label'],
		'axis'         => 'supply_pct_per_week',
		'pct_per_week' => $top['pct_per_week'],
		'demand'       => isset( $surfaces[ $key ]['demand'] ) ? $surfaces[ $key ]['demand'] : null,
		'note'         => 'Ranked by supply (inventory) growth — the one axis every live surface can produce. Cross-check the demand block to confirm audience is growing too, not just inventory.',
	);
}

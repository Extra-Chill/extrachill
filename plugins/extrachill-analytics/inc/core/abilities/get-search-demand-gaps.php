<?php
/**
 * Get Search Demand Gaps Ability
 *
 * Turns zero-result searches and empty calendar landings into expansion
 * worklists. Zero-result terms from every logged search surface are merged
 * and classified:
 *
 * - site:     network site search (`search` events, see get-search-gaps.php).
 * - calendar: events calendar search box (`calendar_query` events with a
 *             search_term, see calendar-query-report.php).
 * - my_shows: My Shows quick-add search (`my_shows_search` events emitted by
 *             extrachill-users' `extrachill/search-events-for-marking`).
 *
 * Each normalized term is then classified with the canonical typo matcher
 * (extrachill-search `extrachill_search_term_suggestions()` + TermMatcher):
 *
 * - known_place: a matched location with few upcoming events.
 * - known_no_events: an exact or normalized name that returned no results
 *                    at search time. Check coverage and search routing.
 * - typo: a confident fuzzy, prefix, or collapsed match.
 * - gap: no confident match.
 *
 * Bot traffic is excluded the same way the existing reports exclude it: rows
 * whose server-stamped `is_bot` is true are dropped (get-search-gaps uses
 * `is_bot IS NOT TRUE`; calendar rows go through the calendar human-row
 * filter), and terms the shared security classifier flags as payloads are
 * dropped via extrachill_analytics_search_gap_is_bot_term().
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_analytics_register_search_demand_gaps_ability' );

/** Upcoming-event ceiling at or below which a matched location is a known_place. */
if ( ! defined( 'EXTRACHILL_ANALYTICS_SEARCH_DEMAND_FEW_EVENTS' ) ) {
	define( 'EXTRACHILL_ANALYTICS_SEARCH_DEMAND_FEW_EVENTS', 5 );
}

/**
 * Register the get-search-demand-gaps ability.
 */
function extrachill_analytics_register_search_demand_gaps_ability() {
	wp_register_ability(
		'extrachill/get-search-demand-gaps',
		array(
			'label'               => __( 'Get Search Demand Gaps', 'extrachill-analytics' ),
			'description'         => __( 'Classifies zero-result search terms or ranks empty calendar landings for coverage expansion.', 'extrachill-analytics' ),
			'category'            => 'extrachill-analytics',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'report'     => array(
						'type'        => 'string',
						'enum'        => array( 'gaps', 'empty-landings' ),
						'description' => __( 'Choose classified search gaps or empty calendar landings.', 'extrachill-analytics' ),
						'default'     => 'gaps',
					),
					'days'       => array(
						'type'        => 'integer',
						'description' => __( 'UTC days to look back, including today (1-90).', 'extrachill-analytics' ),
						'default'     => 30,
					),
					'limit'      => array(
						'type'        => 'integer',
						'description' => __( 'Maximum rows to return. 0 for unlimited.', 'extrachill-analytics' ),
						'default'     => 0,
					),
					'few_events' => array(
						'type'        => 'integer',
						'description' => __( 'A matched location with at most this many upcoming events is a known_place.', 'extrachill-analytics' ),
						'default'     => EXTRACHILL_ANALYTICS_SEARCH_DEMAND_FEW_EVENTS,
					),
				),
			),
			'output_schema'       => array(
				'type'        => 'object',
				'description' => __( 'Classified zero-result terms or ranked empty landing contexts, with counts and unique visitors.', 'extrachill-analytics' ),
			),
			'execute_callback'    => 'extrachill_analytics_ability_get_search_demand_gaps',
			'permission_callback' => function () {
				return current_user_can( 'manage_options' ) || ( defined( 'WP_CLI' ) && WP_CLI );
			},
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
 * Execute callback for get-search-demand-gaps.
 *
 * @param array $input Ability input.
 * @return array Report.
 */
function extrachill_analytics_ability_get_search_demand_gaps( $input ) {
	$days   = max( 1, min( 90, (int) ( $input['days'] ?? 30 ) ) );
	$limit  = max( 0, (int) ( $input['limit'] ?? 0 ) );
	$period = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ) . ' to ' . gmdate( 'Y-m-d' );

	if ( 'empty-landings' === ( $input['report'] ?? '' ) ) {
		return array(
			'empty_landings' => extrachill_analytics_calendar_empty_landings( $days, $limit ),
			'days'           => $days,
			'period'         => $period,
			'as_of'          => gmdate( 'Y-m-d H:i:s' ),
		);
	}

	$few_events = max( 0, (int) ( $input['few_events'] ?? EXTRACHILL_ANALYTICS_SEARCH_DEMAND_FEW_EVENTS ) );

	$rows = array();
	foreach ( extrachill_analytics_search_demand_rows( $days ) as $row ) {
		$rows[] = $row;
	}

	$report = extrachill_analytics_search_demand_report(
		$rows,
		array(
			'few_events' => $few_events,
			'limit'      => $limit,
		)
	);

	$report['days']   = $days;
	$report['period'] = $period;
	$report['as_of']  = gmdate( 'Y-m-d H:i:s' );

	return $report;
}

/**
 * Yield zero-result search rows from every logged search surface.
 *
 * @param int $days Days to look back (1-90, including today, UTC).
 * @return Generator<int, array{term:string,result_count:mixed,source:string,visitor:string}>
 */
function extrachill_analytics_search_demand_rows( int $days ): Generator {
	$days = max( 1, min( 90, $days ) );

	$sources = array(
		'site'     => EC_ANALYTICS_EVENT_SEARCH,
		'my_shows' => EC_ANALYTICS_EVENT_MY_SHOWS_SEARCH,
	);
	foreach ( $sources as $source => $event_type ) {
		foreach ( extrachill_analytics_search_demand_event_rows( $event_type, $days ) as $row ) {
			$data = $row['data'];
			yield array(
				'term'         => is_string( $data['search_term'] ?? null ) ? $data['search_term'] : '',
				'result_count' => $data['result_count'] ?? null,
				'source'       => $source,
				'visitor'      => $row['visitor'],
			);
		}
	}

	foreach ( extrachill_analytics_calendar_query_human_rows( $days, 0 ) as $row ) {
		$data = $row['data'];
		if ( ! is_string( $data['search_term'] ?? null ) || 0 !== ( $data['result_count'] ?? null ) ) {
			continue;
		}
		yield array(
			'term'         => $data['search_term'],
			'result_count' => 0,
			'source'       => 'calendar',
			'visitor'      => $row['visitor_id'],
		);
	}
}

/**
 * Yield human zero-result rows of one search event type, paging by ID.
 *
 * Mirrors get-search-gaps' human filter: rows stamped is_bot:true are dropped,
 * NULL/no-flag legacy rows are kept, and the optional visitor_id gate filter
 * applies here too.
 *
 * @param string $event_type Event type.
 * @param int    $days       Days to look back.
 * @return Generator<int, array{data: array<string, mixed>, visitor: string}>
 */
function extrachill_analytics_search_demand_event_rows( string $event_type, int $days ): Generator {
	$require_visitor_id = (bool) apply_filters( 'extrachill_analytics_search_gaps_require_visitor_id', false );
	$args               = array(
		'event_type' => $event_type,
		'date_from'  => gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ),
		// Narrow in SQL; result_count is re-checked strictly below.
		'search'     => '"result_count":0',
		'orderby'    => 'id',
		'limit'      => 1000,
	);

	do {
		$rows = extrachill_get_analytics_events( $args );
		foreach ( $rows as $row ) {
			$args['before_id'] = (int) $row->id;
			$data              = is_array( $row->event_data ) ? $row->event_data : array();
			if ( true === ( $data['is_bot'] ?? null ) || 0 !== ( $data['result_count'] ?? null ) ) {
				continue;
			}
			$visitor = (string) ( $row->visitor_id ?? '' );
			if ( $require_visitor_id && '' === $visitor ) {
				continue;
			}
			if ( '' === $visitor && ! empty( $row->user_id ) ) {
				$visitor = 'user:' . (int) $row->user_id;
			}
			yield array(
				'data'    => $data,
				'visitor' => $visitor,
			);
		}
		$page_count = count( $rows );
	} while ( $page_count === $args['limit'] );
}

/**
 * Merge zero-result rows into per-term demand buckets.
 *
 * Pure: rows in, buckets out. Rows with a non-zero result count, empty terms
 * and payload-shaped terms are ignored. Terms are normalized like calendar
 * terms (trim, collapse whitespace, lowercase) so surfaces group together.
 *
 * @param array<int, mixed> $rows Rows with term, result_count, source, visitor.
 * @return array<int, array{term:string,count:int,unique_visitors:int,sources:string[],source_counts:array<string,int>}> Sorted by count desc, then term.
 */
function extrachill_analytics_aggregate_search_demand( array $rows ): array {
	$buckets = array();
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || 0 !== ( $row['result_count'] ?? null ) || ! is_string( $row['term'] ?? null ) ) {
			continue;
		}
		$term = extrachill_analytics_normalize_calendar_search_term( $row['term'] );
		if ( '' === $term || extrachill_analytics_search_gap_is_bot_term( $term ) ) {
			continue;
		}
		$source = (string) ( $row['source'] ?? 'site' );
		if ( ! isset( $buckets[ $term ] ) ) {
			$buckets[ $term ] = array(
				'term'          => $term,
				'count'         => 0,
				'visitors'      => array(),
				'source_counts' => array(),
			);
		}
		++$buckets[ $term ]['count'];
		$buckets[ $term ]['source_counts'][ $source ] = ( $buckets[ $term ]['source_counts'][ $source ] ?? 0 ) + 1;
		$visitor                                      = (string) ( $row['visitor'] ?? '' );
		if ( '' !== $visitor ) {
			$buckets[ $term ]['visitors'][ $visitor ] = true;
		}
	}

	$result = array();
	foreach ( $buckets as $bucket ) {
		ksort( $bucket['source_counts'], SORT_STRING );
		$result[] = array(
			'term'            => $bucket['term'],
			'count'           => $bucket['count'],
			'unique_visitors' => count( $bucket['visitors'] ),
			'sources'         => array_keys( $bucket['source_counts'] ),
			'source_counts'   => $bucket['source_counts'],
		);
	}
	usort(
		$result,
		static function ( array $a, array $b ): int {
			return array( $b['count'], $a['term'] ) <=> array( $a['count'], $b['term'] );
		}
	);

	return $result;
}

/**
 * The one suggestion confident enough to classify as a match, if any.
 *
 * Delegates to TermMatcher::confident() when extrachill-search is loaded. The
 * fallback keeps only unambiguous matches (exact/normalized name, or a single
 * suggestion) so the report degrades to "more gaps", never to false typos.
 *
 * @param array $suggestions Ranked suggestions from extrachill_search_term_suggestions().
 * @return array|null
 */
function extrachill_analytics_search_demand_confident_match( array $suggestions ): ?array {
	$suggestions = array_values( array_filter( $suggestions, 'is_array' ) );
	if ( empty( $suggestions ) ) {
		return null;
	}
	if ( class_exists( '\ExtraChill\Search\TermMatcher' ) ) {
		return \ExtraChill\Search\TermMatcher::confident( $suggestions );
	}
	$top = $suggestions[0];
	if ( in_array( $top['match'] ?? '', array( 'exact', 'normalized' ), true ) || 1 === count( $suggestions ) ) {
		return $top;
	}
	return null;
}

/**
 * Classify one zero-result term.
 *
 * @param string   $term           Normalized term.
 * @param array    $suggestions    Ranked TermMatcher suggestions for the term.
 * @param callable $upcoming_count Receives the matched location suggestion, returns its upcoming event count or null if unavailable.
 * @param int      $few_events     known_place ceiling.
 * @return array{classification:string,matched:array|null,event_count:int|null,suggested_action:string}
 */
function extrachill_analytics_classify_search_demand_term( string $term, array $suggestions, callable $upcoming_count, int $few_events ): array {
	$match = extrachill_analytics_search_demand_confident_match( $suggestions );
	if ( null === $match ) {
		return array(
			'classification'   => 'gap',
			'matched'          => null,
			'event_count'      => null,
			'suggested_action' => extrachill_analytics_search_demand_gap_action( $term ),
		);
	}

	$matched = array(
		'name'     => (string) ( $match['name'] ?? '' ),
		'taxonomy' => (string) ( $match['taxonomy'] ?? '' ),
		'match'    => (string) ( $match['match'] ?? '' ),
	);

	$exact  = in_array( $matched['match'], array( 'exact', 'normalized' ), true );
	$events = null;
	if ( 'location' === $matched['taxonomy'] ) {
		$events = $upcoming_count( $match );
		$events = null === $events ? null : max( 0, (int) $events );
		if ( null !== $events && $events <= $few_events ) {
			return array(
				'classification'   => 'known_place',
				'matched'          => $matched,
				'event_count'      => $events,
				/* translators: %s: location name. */
				'suggested_action' => sprintf( __( 'add venues in %s', 'extrachill-analytics' ), $matched['name'] ),
			);
		}
	}

	if ( $exact ) {
		// Zero results at search time do not establish that there are no events today.
		return array(
			'classification'   => 'known_no_events',
			'matched'          => $matched,
			'event_count'      => $events,
			/* translators: 1: matched taxonomy, 2: matched name. */
			'suggested_action' => sprintf( __( 'check upcoming event coverage and search routing for %1$s %2$s', 'extrachill-analytics' ), $matched['taxonomy'], $matched['name'] ),
		);
	}

	return array(
		'classification'   => 'typo',
		'matched'          => $matched,
		'event_count'      => $events,
		/* translators: 1: matched taxonomy, 2: matched name. */
		'suggested_action' => sprintf( __( 'search should resolve to %1$s %2$s', 'extrachill-analytics' ), $matched['taxonomy'], $matched['name'] ),
	);
}

/**
 * Suggested action for an unmatched term.
 *
 * Place-looking terms (a US state name, or a state abbreviation as one of
 * several words: "appleton wi pac") point at venue coverage; festival-looking
 * terms at a festival import; everything else at an artist/festival import.
 *
 * @param string $term Normalized term.
 * @return string
 */
function extrachill_analytics_search_demand_gap_action( string $term ): string {
	if ( preg_match( '/\b(fest|festival|fair)\b/u', $term ) ) {
		/* translators: %s: search term. */
		return sprintf( __( 'import festival "%s"', 'extrachill-analytics' ), $term );
	}
	if ( extrachill_analytics_search_demand_looks_like_place( $term ) ) {
		/* translators: %s: search term. */
		return sprintf( __( 'add venues in %s', 'extrachill-analytics' ), $term );
	}
	/* translators: %s: search term. */
	return sprintf( __( 'import artist/festival "%s"', 'extrachill-analytics' ), $term );
}

/**
 * Whether an unmatched term names a US place.
 *
 * @param string $term Normalized term.
 * @return bool
 */
function extrachill_analytics_search_demand_looks_like_place( string $term ): bool {
	$states = array( 'alabama', 'alaska', 'arizona', 'arkansas', 'california', 'colorado', 'connecticut', 'delaware', 'florida', 'georgia', 'hawaii', 'idaho', 'illinois', 'indiana', 'iowa', 'kansas', 'kentucky', 'louisiana', 'maine', 'maryland', 'massachusetts', 'michigan', 'minnesota', 'mississippi', 'missouri', 'montana', 'nebraska', 'nevada', 'new hampshire', 'new jersey', 'new mexico', 'new york', 'north carolina', 'north dakota', 'ohio', 'oklahoma', 'oregon', 'pennsylvania', 'rhode island', 'south carolina', 'south dakota', 'tennessee', 'texas', 'utah', 'vermont', 'virginia', 'washington', 'west virginia', 'wisconsin', 'wyoming' );
	$abbrs  = array( 'al', 'ak', 'az', 'ar', 'ca', 'co', 'ct', 'de', 'fl', 'ga', 'hi', 'id', 'il', 'ia', 'ks', 'ky', 'la', 'md', 'ma', 'mi', 'mn', 'ms', 'mo', 'mt', 'ne', 'nv', 'nh', 'nj', 'nm', 'ny', 'nc', 'nd', 'oh', 'ok', 'pa', 'ri', 'sc', 'sd', 'tn', 'tx', 'ut', 'vt', 'va', 'wa', 'wv', 'wi', 'wy' );

	$padded = ' ' . preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $term ) . ' ';
	foreach ( $states as $state ) {
		if ( false !== strpos( $padded, ' ' . $state . ' ' ) ) {
			return true;
		}
	}
	$words = preg_split( '/\s+/', trim( $padded ) );
	if ( is_array( $words ) && count( $words ) > 1 && array_intersect( array_slice( $words, 1 ), $abbrs ) ) {
		return true;
	}

	/**
	 * Filter whether an unmatched search-demand term names a place.
	 *
	 * @param bool   $is_place Default verdict (false here).
	 * @param string $term     Normalized term.
	 */
	return (bool) apply_filters( 'extrachill_analytics_search_demand_is_place', false, $term );
}

/**
 * Build the classified report from zero-result rows.
 *
 * @param array<int, mixed> $rows Rows for extrachill_analytics_aggregate_search_demand().
 * @param array             $deps {
 *     @type callable $suggest        Term => ranked TermMatcher suggestions.
 *     @type callable $upcoming_count Location suggestion => upcoming event count or null if unavailable.
 *     @type int      $few_events     known_place ceiling.
 *     @type int      $limit          Maximum terms returned, 0 for all.
 * }
 * @return array{terms: array<int, array<string, mixed>>, totals: array<string, int>}
 */
function extrachill_analytics_search_demand_report( array $rows, array $deps ): array {
	$suggest        = $deps['suggest'] ?? 'extrachill_analytics_search_demand_suggestions';
	$upcoming_count = $deps['upcoming_count'] ?? extrachill_analytics_search_demand_count_resolver();
	$few_events     = (int) ( $deps['few_events'] ?? EXTRACHILL_ANALYTICS_SEARCH_DEMAND_FEW_EVENTS );
	$limit          = max( 0, (int) ( $deps['limit'] ?? 0 ) );

	$totals = array(
		'terms'           => 0,
		'searches'        => 0,
		'typo'            => 0,
		'known_place'     => 0,
		'known_no_events' => 0,
		'gap'             => 0,
	);
	$terms  = array();
	foreach ( extrachill_analytics_aggregate_search_demand( $rows ) as $bucket ) {
		$suggestions = $suggest( $bucket['term'] );
		$verdict     = extrachill_analytics_classify_search_demand_term( $bucket['term'], is_array( $suggestions ) ? $suggestions : array(), $upcoming_count, $few_events );

		++$totals['terms'];
		$totals['searches']                   += $bucket['count'];
		$totals[ $verdict['classification'] ] += 1;

		$terms[] = array_merge( $bucket, $verdict );
	}

	if ( $limit > 0 ) {
		$terms = array_slice( $terms, 0, $limit );
	}

	return array(
		'terms'  => $terms,
		'totals' => $totals,
	);
}

/**
 * Default suggestion source: the canonical extrachill-search matcher.
 *
 * @param string $term Normalized term.
 * @return array Ranked suggestions, empty when extrachill-search is unavailable.
 */
function extrachill_analytics_search_demand_suggestions( string $term ): array {
	if ( ! function_exists( 'extrachill_search_term_suggestions' ) ) {
		return array();
	}
	$suggestions = extrachill_search_term_suggestions( $term );
	return is_array( $suggestions ) ? $suggestions : array();
}

/**
 * Lazily resolve counts once per report, using events-site term IDs.
 *
 * A successful bulk result omits locations with zero upcoming events. A
 * failed lookup is unknown, not zero or the term's all-time tagged count.
 *
 * @return Closure(array): ?int
 */
function extrachill_analytics_search_demand_count_resolver(): Closure {
	$loaded = false;
	$counts = null;

	return static function ( array $suggestion ) use ( &$loaded, &$counts ): ?int {
		$term_id = (int) ( $suggestion['term_id'] ?? 0 );
		if ( $term_id <= 0 ) {
			return null;
		}

		if ( ! $loaded ) {
			$loaded = true;
			$rows   = extrachill_analytics_search_demand_upcoming_locations();
			if ( null !== $rows ) {
				foreach ( $rows as $row ) {
					if ( ! is_array( $row ) || ! isset( $row['term_id'], $row['count'] ) ) {
						return null;
					}
				}
				$counts = array_column( $rows, 'count', 'term_id' );
			}
		}

		return null === $counts ? null : (int) ( $counts[ $term_id ] ?? 0 );
	};
}

/**
 * Fetch the canonical bulk upcoming location counts from the events runtime.
 *
 * @return array|null Count rows, or null if unavailable.
 */
function extrachill_analytics_search_demand_upcoming_locations(): ?array {
	$ability_name = 'extrachill/events-upcoming-counts';
	$query        = array(
		'taxonomy' => 'location',
		// State and region searches include events tagged only with a child city.
		'rollup'   => true,
	);
	$events_id    = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'events' ) : 0;
	$is_local     = ! is_multisite() || get_current_blog_id() === $events_id;

	if ( $is_local && function_exists( 'wp_has_ability' ) && wp_has_ability( $ability_name ) ) {
		$result = wp_get_ability( $ability_name )->execute( $query );
	} elseif ( $events_id > 0 && function_exists( 'ec_cross_site_rest_request' ) ) {
		// Switching DB context alone does not load per-site plugins. The
		// Network dispatcher retries missing-runtime errors on the events host.
		$result = ec_cross_site_rest_request( 'events', 'GET', '/events/upcoming-counts', array( 'query' => $query ) );
	} else {
		return null;
	}

	return is_array( $result ) ? $result : null;
}

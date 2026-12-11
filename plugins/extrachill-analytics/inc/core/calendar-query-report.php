<?php
/**
 * Human calendar usage breakdown for WP-CLI.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Aggregate calendar interactions in a bounded date window, paging by ID.
 *
 * @param int $days    Days to look back (1–90, including today, UTC).
 * @param int $blog_id Site ID, or zero for the network.
 * @param int $limit   Maximum entries per top-N breakdown.
 * @return array Report buckets.
 */
function extrachill_analytics_calendar_query_report( int $days, int $blog_id, int $limit ): array {
	$triggers  = array();
	$visitors  = array();
	$top       = array(
		'scopes'                   => array(),
		'taxonomies'               => array(),
		'search_terms'             => array(),
		'zero_result_search_terms' => array(),
	);
	$zeros     = 0;
	$total     = 0;
	$fallbacks = 0;

	foreach ( extrachill_analytics_calendar_query_human_rows( $days, $blog_id ) as $row ) {
		$data    = $row['data'];
		$trigger = $data['trigger'];

		$triggers[ $trigger ] = ( $triggers[ $trigger ] ?? 0 ) + 1;
		if ( '' !== $row['visitor_id'] ) {
			$visitors[ $trigger ][ $row['visitor_id'] ] = true;
		}
		++$total;
		if ( 0 === ( $data['result_count'] ?? null ) ) {
			++$zeros;
		}
		if ( true === ( $data['fallback_shown'] ?? null ) ) {
			++$fallbacks;
		}

		// Search terms are re-normalized here so pre-normalization rows group too.
		$scope                   = empty( $data['scope'] ) ? 'all' : $data['scope'];
		$top['scopes'][ $scope ] = ( $top['scopes'][ $scope ] ?? 0 ) + 1;
		$raw_search              = $data['search_term'] ?? null;
		$search                  = is_string( $raw_search ) ? extrachill_analytics_normalize_calendar_search_term( $raw_search ) : '';
		if ( '' !== $search ) {
			$top['search_terms'][ $search ] = ( $top['search_terms'][ $search ] ?? 0 ) + 1;
			if ( 0 === ( $data['result_count'] ?? null ) ) {
				$top['zero_result_search_terms'][ $search ] = ( $top['zero_result_search_terms'][ $search ] ?? 0 ) + 1;
			}
		}
		foreach ( $data['taxonomies'] ?? array() as $taxonomy => $terms ) {
			foreach ( array_unique( $terms ) as $term ) {
				$key                       = $taxonomy . ':' . $term;
				$top['taxonomies'][ $key ] = ( $top['taxonomies'][ $key ] ?? 0 ) + 1;
			}
		}
	}

	$result = array(
		'triggers'                      => array(),
		'zero_results'                  => $zeros,
		'fallback_shown'                => $fallbacks,
		'fallback_rate'                 => $total > 0 ? round( $fallbacks / $total, 4 ) : 0.0,
		'fallback_rate_of_zero_results' => $zeros > 0 ? round( $fallbacks / $zeros, 4 ) : 0.0,
	);
	foreach ( $triggers as $trigger => $count ) {
		$result['triggers'][] = array(
			'trigger'               => $trigger,
			'queries'               => $count,
			'unique_human_visitors' => count( $visitors[ $trigger ] ?? array() ),
		);
	}
	foreach ( $top as $bucket => $counts ) {
		ksort( $counts, SORT_STRING );
		arsort( $counts );
		$result[ $bucket ] = array();
		foreach ( array_slice( $counts, 0, max( 1, $limit ), true ) as $value => $count ) {
			$result[ $bucket ][] = array(
				'value'   => (string) $value,
				'queries' => $count,
			);
		}
	}
	return $result;
}

/**
 * Yield human calendar query rows in a bounded date window, paging by ID.
 *
 * Rows with unknown triggers or a bot verdict are skipped. Shared by every
 * calendar_query report so the paging contract lives in one place.
 *
 * @param int $days    Days to look back (1–90, including today, UTC).
 * @param int $blog_id Site ID, or zero for the network.
 * @return Generator<int, array{data: array<string, mixed>, visitor_id: string, blog_id: int, source_url: string}> Human rows and their source.
 */
function extrachill_analytics_calendar_query_human_rows( int $days, int $blog_id ): Generator {
	$days = max( 1, min( 90, $days ) );
	$args = array(
		'event_type' => EC_ANALYTICS_EVENT_CALENDAR_QUERY,
		'blog_id'    => $blog_id,
		'date_from'  => gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ),
		'orderby'    => 'id',
		'limit'      => 1000,
	);

	do {
		$rows = extrachill_get_analytics_events( $args );
		foreach ( $rows as $row ) {
			$args['before_id'] = (int) $row->id;
			$data              = is_array( $row->event_data ) ? $row->event_data : array();
			if ( ! extrachill_analytics_is_human_calendar_query( $data ) ) {
				continue;
			}
			yield array(
				'data'       => $data,
				'visitor_id' => (string) ( $row->visitor_id ?? '' ),
				'blog_id'    => (int) $row->blog_id,
				'source_url' => (string) $row->source_url,
			);
		}
		$page_count = count( $rows );
	} while ( $page_count === $args['limit'] );
}

/**
 * Rank empty calendar landings per site and landing context.
 *
 * Use recorded archive slugs rather than attributing an initial landing to
 * its selected filters. Otherwise use the query-free source path. A missing
 * path is kept in an unattributed page bucket, not merged with the homepage.
 *
 * @param int $days  UTC days to look back, including today.
 * @param int $limit Maximum groups to return, or 0 for all.
 * @return array<int, array{blog_id:int,context_type:string,context:string,visits:int,unique_visitors:int,fallback_shown:int,fallback_not_shown:int,fallback_unknown:int}> Ranked groups.
 */
function extrachill_analytics_calendar_empty_landings( int $days, int $limit ): array {
	$buckets = array();
	foreach ( extrachill_analytics_calendar_query_human_rows( $days, 0 ) as $row ) {
		$data = $row['data'];
		if ( 'initial' !== $data['trigger'] || 0 !== ( $data['result_count'] ?? null ) ) {
			continue;
		}

		$type    = $data['archive_taxonomy'] ?? '';
		$context = $data['archive_term'] ?? '';
		if ( ! in_array( $type, array( 'venue', 'artist', 'location' ), true ) || ! is_string( $context ) || '' === $context ) {
			$type    = 'page';
			$path    = extrachill_analytics_normalize_route_path( $row['source_url'] );
			$trimmed = rtrim( $path, '/' );
			$context = '' !== $path && '' === $trimmed ? '/' : $trimmed;
		}

		$key = $row['blog_id'] . ':' . $type . ':' . $context;
		if ( ! isset( $buckets[ $key ] ) ) {
			$buckets[ $key ] = array(
				'blog_id'            => $row['blog_id'],
				'context_type'       => $type,
				'context'            => $context,
				'visits'             => 0,
				'fallback_shown'     => 0,
				'fallback_not_shown' => 0,
				'fallback_unknown'   => 0,
				'visitors'           => array(),
			);
		}
		++$buckets[ $key ]['visits'];
		if ( '' !== $row['visitor_id'] ) {
			$buckets[ $key ]['visitors'][ $row['visitor_id'] ] = true;
		}
		$fallback = $data['fallback_shown'] ?? null;
		if ( true === $fallback ) {
			++$buckets[ $key ]['fallback_shown'];
		} elseif ( false === $fallback ) {
			++$buckets[ $key ]['fallback_not_shown'];
		} else {
			++$buckets[ $key ]['fallback_unknown'];
		}
	}

	$result = array();
	foreach ( $buckets as $bucket ) {
		$bucket['unique_visitors'] = count( $bucket['visitors'] );
		unset( $bucket['visitors'] );
		$result[] = $bucket;
	}
	usort(
		$result,
		static function ( array $a, array $b ): int {
			$visits = $b['visits'] <=> $a['visits'];
			if ( 0 !== $visits ) {
				return $visits;
			}
			$site = $a['blog_id'] <=> $b['blog_id'];
			if ( 0 !== $site ) {
				return $site;
			}
			$type = strcmp( $a['context_type'], $b['context_type'] );
			return 0 !== $type ? $type : strcmp( $a['context'], $b['context'] );
		}
	);

	return $limit > 0 ? array_slice( $result, 0, $limit ) : $result;
}

/**
 * Whether calendar query event data is a known trigger from a human visitor.
 *
 * @param array $data Calendar query event_data.
 * @return bool
 */
function extrachill_analytics_is_human_calendar_query( array $data ): bool {
	return in_array( $data['trigger'] ?? '', EC_ANALYTICS_CALENDAR_TRIGGERS, true ) && empty( $data['is_bot'] );
}

/**
 * Aggregate human calendar demand per location/venue archive term.
 *
 * @param int $days    Days to look back (1–90, including today, UTC).
 * @param int $blog_id Events site ID.
 * @return array<string, array{taxonomy:string,slug:string,landings:int,zero_result_landings:int,zero_result_events:int,zero_result_scope_queries:int}> Keyed "{taxonomy}:{slug}".
 */
function extrachill_analytics_calendar_archive_demand( int $days, int $blog_id ): array {
	$data = array();
	foreach ( extrachill_analytics_calendar_query_human_rows( $days, $blog_id ) as $row ) {
		$data[] = $row['data'];
	}

	return extrachill_analytics_aggregate_calendar_archive_demand( $data );
}

/**
 * Reduce calendar query event_data rows to per-archive demand buckets.
 *
 * Pure: rows in, buckets out. Bot and unknown-trigger rows are ignored.
 * - landings: initial archive-route loads of the archive.
 * - zero_result_landings: those landings that returned no events.
 * - zero_result_events: every row on the archive (any trigger) with no results.
 * - zero_result_scope_queries: empty near-term scope picks (today, tonight,
 *   this week, this weekend), attributed to the archive term, or to each
 *   filtered location/venue slug when not on a location/venue archive.
 *
 * @param array<int, mixed> $rows Calendar query event_data arrays; non-array rows are skipped.
 * @return array<string, array{taxonomy:string,slug:string,landings:int,zero_result_landings:int,zero_result_events:int,zero_result_scope_queries:int}> Keyed "{taxonomy}:{slug}", key-sorted.
 */
function extrachill_analytics_aggregate_calendar_archive_demand( array $rows ): array {
	$taxonomies  = array( 'location', 'venue' );
	$near_scopes = array( 'tonight', 'today', 'this-week', 'this-weekend' );
	$buckets     = array();
	$bump        = static function ( string $taxonomy, string $slug, string $field ) use ( &$buckets ): void {
		$key = $taxonomy . ':' . $slug;
		if ( ! isset( $buckets[ $key ] ) ) {
			$buckets[ $key ] = array(
				'taxonomy'                  => $taxonomy,
				'slug'                      => $slug,
				'landings'                  => 0,
				'zero_result_landings'      => 0,
				'zero_result_events'        => 0,
				'zero_result_scope_queries' => 0,
			);
		}
		++$buckets[ $key ][ $field ];
	};

	foreach ( $rows as $data ) {
		if ( ! is_array( $data ) || ! extrachill_analytics_is_human_calendar_query( $data ) ) {
			continue;
		}

		$taxonomy   = (string) ( $data['archive_taxonomy'] ?? '' );
		$slug       = is_string( $data['archive_term'] ?? null ) ? $data['archive_term'] : '';
		$on_archive = '' !== $slug && in_array( $taxonomy, $taxonomies, true );
		$zero       = 0 === ( $data['result_count'] ?? null );

		if ( $on_archive ) {
			if ( 'initial' === $data['trigger'] && 'archive' === ( $data['route'] ?? '' ) ) {
				$bump( $taxonomy, $slug, 'landings' );
				if ( $zero ) {
					$bump( $taxonomy, $slug, 'zero_result_landings' );
				}
			}
			if ( $zero ) {
				$bump( $taxonomy, $slug, 'zero_result_events' );
			}
		}

		if ( ! $zero || 'scope' !== $data['trigger'] || ! in_array( $data['scope'] ?? '', $near_scopes, true ) ) {
			continue;
		}
		if ( $on_archive ) {
			$bump( $taxonomy, $slug, 'zero_result_scope_queries' );
			continue;
		}
		$filters = is_array( $data['taxonomies'] ?? null ) || is_object( $data['taxonomies'] ?? null ) ? (array) $data['taxonomies'] : array();
		foreach ( $taxonomies as $filter_taxonomy ) {
			$slugs = is_array( $filters[ $filter_taxonomy ] ?? null ) ? $filters[ $filter_taxonomy ] : array();
			foreach ( array_unique( array_filter( $slugs, 'is_string' ) ) as $filter_slug ) {
				if ( '' !== $filter_slug ) {
					$bump( $filter_taxonomy, $filter_slug, 'zero_result_scope_queries' );
				}
			}
		}
	}
	ksort( $buckets, SORT_STRING );

	/** @var array<string, array{taxonomy:string,slug:string,landings:int,zero_result_landings:int,zero_result_events:int,zero_result_scope_queries:int}> $buckets Counters are only ever incremented ints. */
	return $buckets;
}

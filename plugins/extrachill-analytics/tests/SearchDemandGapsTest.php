<?php
/**
 * Search demand gap classification tests.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';
require_once __DIR__ . '/class-platform-contract-fixture.php';

/** Verify zero-result terms merge across surfaces and classify with coverage signals. */
final class SearchDemandGapsTest extends Extrachill_Analytics_TestCase {

	/**
	 * Fixture suggestions keyed by normalized term.
	 *
	 * @return array<string, array>
	 */
	private function suggestions(): array {
		return array(
			'phill collins' => array(
				array(
					'term_id'  => 11,
					'name'     => 'Phil Collins',
					'taxonomy' => 'artist',
					'count'    => 12,
					'match'    => 'fuzzy',
					'distance' => 1,
				),
			),
			'las cruces'    => array(
				array(
					'term_id'  => 22,
					'name'     => 'Las Cruces',
					'taxonomy' => 'location',
					'count'    => 40,
					'match'    => 'exact',
					'distance' => 0,
				),
			),
			'horatio gould' => array(
				array( 'name' => 'Horatio Gould', 'taxonomy' => 'artist', 'match' => 'exact' ),
			),
			'arthur'        => array(
				array( 'name' => 'Árthur', 'taxonomy' => 'artist', 'match' => 'normalized' ),
			),
			'austin'        => array(
				array(
					'term_id'  => 33,
					'name'     => 'Austin',
					'taxonomy' => 'location',
					'count'    => 900,
					'match'    => 'exact',
					'distance' => 0,
				),
			),
		);
	}

	/**
	 * Build the report from rows with fixture matcher and upcoming counts.
	 *
	 * @param array $rows Rows.
	 * @return array Report.
	 */
	private function report( array $rows ): array {
		$suggestions = $this->suggestions();
		return extrachill_analytics_search_demand_report(
			$rows,
			array(
				'few_events'     => 5,
				'suggest'        => static fn( string $term ): array => $suggestions[ $term ] ?? array(),
				'upcoming_count' => static fn( array $match ): int => 22 === $match['term_id'] ? 2 : 150,
			)
		);
	}

	/**
	 * One zero-result row.
	 *
	 * @param string $term    Term.
	 * @param string $source  Source.
	 * @param string $visitor Visitor key.
	 * @param int    $results Result count.
	 * @return array
	 */
	private function row( string $term, string $source, string $visitor, int $results = 0 ): array {
		return array(
			'term'         => $term,
			'result_count' => $results,
			'source'       => $source,
			'visitor'      => $visitor,
		);
	}

	/**
	 * Index report terms by term.
	 *
	 * @param array $report Report.
	 * @return array<string, array>
	 */
	private function by_term( array $report ): array {
		return array_column( $report['terms'], null, 'term' );
	}

	/** Fixture rows classify with counts, visitors, sources and actions. */
	public function test_classifies_zero_result_terms(): void {
		$report = $this->report(
			array(
				$this->row( 'Phill  Collins', 'site', 'v1' ),
				$this->row( 'phill collins', 'calendar', 'v2' ),
				$this->row( 'Las Cruces', 'calendar', 'v1' ),
				$this->row( 'las cruces', 'my_shows', 'user:7' ),
				$this->row( 'las cruces', 'site', 'v1' ),
				$this->row( 'magic carpet sessions', 'site', '' ),
				$this->row( 'good times fest', 'calendar', 'v3' ),
				$this->row( 'appleton wi pac', 'site', 'v4' ),
				$this->row( 'austin', 'calendar', 'v5' ),
				$this->row( 'horatio gould', 'site', 'v1' ),
				$this->row( 'arthur', 'calendar', 'v2' ),
			)
		);
		$terms  = $this->by_term( $report );

		$typo = $terms['phill collins'];
		$this->assertSame( 'typo', $typo['classification'] );
		$this->assertSame( 2, $typo['count'] );
		$this->assertSame( 2, $typo['unique_visitors'] );
		$this->assertSame( array( 'calendar', 'site' ), $typo['sources'] );
		$this->assertSame( 'Phil Collins', $typo['matched']['name'] );
		$this->assertNull( $typo['event_count'] );

		$place = $terms['las cruces'];
		$this->assertSame( 'known_place', $place['classification'] );
		$this->assertSame( 3, $place['count'] );
		$this->assertSame( 2, $place['unique_visitors'] );
		$this->assertSame( array( 'calendar', 'my_shows', 'site' ), $place['sources'] );
		$this->assertSame( 2, $place['event_count'] );
		$this->assertSame( 'add venues in Las Cruces', $place['suggested_action'] );

		$gap = $terms['magic carpet sessions'];
		$this->assertSame( 'gap', $gap['classification'] );
		$this->assertNull( $gap['matched'] );
		$this->assertSame( 0, $gap['unique_visitors'] );
		$this->assertSame( 'import artist/festival "magic carpet sessions"', $gap['suggested_action'] );
		$this->assertSame( 'import festival "good times fest"', $terms['good times fest']['suggested_action'] );
		$this->assertSame( 'add venues in appleton wi pac', $terms['appleton wi pac']['suggested_action'] );

		// A well-covered location that returned nothing is search's job, not a gap.
		$this->assertSame( 'known_no_events', $terms['austin']['classification'] );
		$this->assertSame( 150, $terms['austin']['event_count'] );
		foreach ( array( 'horatio gould' => 'exact', 'arthur' => 'normalized' ) as $term => $match ) {
			$row = $terms[ $term ];
			$this->assertSame( 'known_no_events', $row['classification'] );
			$this->assertSame( $match, $row['matched']['match'] );
			$this->assertNull( $row['event_count'] );
			$this->assertSame( 'check upcoming event coverage and search routing for artist ' . $row['matched']['name'], $row['suggested_action'] );
		}

		$this->assertSame( 'las cruces', $report['terms'][0]['term'], 'Highest-volume term first.' );
		$this->assertSame(
			array(
				'terms'           => 8,
				'searches'        => 11,
				'typo'            => 1,
				'known_place'     => 1,
				'known_no_events' => 3,
				'gap'             => 3,
			),
			$report['totals']
		);
	}

	/** Main-site reports use the remote runtime without looking up its unregistered ability. */
	public function test_resolves_location_counts_from_main_site(): void {
		$main    = get_current_blog_id();
		$events  = $main + 1;
		$suggest = static fn( string $term ): array => array(
			array(
				'term_id'  => 'florida' === $term ? 42 : 43,
				'name'     => ucfirst( $term ),
				'taxonomy' => 'location',
				'match'    => 'exact',
				'count'    => 99,
			),
		);
		$rows    = array( $this->row( 'florida', 'site', 'v1' ), $this->row( 'alabama', 'site', 'v2' ) );

		$GLOBALS['extrachill_analytics_test_blog_slugs']          = array( $main => 'main', $events => 'events' );
		$GLOBALS['extrachill_analytics_test_cross_site_response'] = array( array( 'term_id' => 42, 'count' => 3 ) );
		$GLOBALS['extrachill_analytics_test_cross_site_calls']    = array();
		try {
			$this->assertFalse( wp_has_ability( 'extrachill/events-upcoming-counts' ) );
			$terms = $this->by_term( extrachill_analytics_search_demand_report( $rows, array( 'suggest' => $suggest ) ) );
			$this->assertSame( 'known_place', $terms['florida']['classification'] );
			$this->assertSame( 3, $terms['florida']['event_count'] );
			$this->assertSame( 0, $terms['alabama']['event_count'] );
			$this->assertSame(
				array( array( $main, 'events', 'GET', '/events/upcoming-counts', array( 'query' => array( 'taxonomy' => 'location', 'rollup' => true ) ) ) ),
				$GLOBALS['extrachill_analytics_test_cross_site_calls']
			);
			$this->assertSame( $main, get_current_blog_id() );

			$GLOBALS['extrachill_analytics_test_cross_site_response'] = new WP_Error( 'unavailable' );
			$terms                                                    = $this->by_term( extrachill_analytics_search_demand_report( $rows, array( 'suggest' => $suggest ) ) );
			$this->assertSame( 'known_no_events', $terms['florida']['classification'] );
			$this->assertNull( $terms['florida']['event_count'] );
			$this->assertCount( 2, $GLOBALS['extrachill_analytics_test_cross_site_calls'] );
		} finally {
			unset( $GLOBALS['extrachill_analytics_test_blog_slugs'], $GLOBALS['extrachill_analytics_test_cross_site_response'], $GLOBALS['extrachill_analytics_test_cross_site_calls'] );
		}
	}

	/** The events site uses its local ability rather than crossing sites. */
	public function test_resolves_location_counts_on_events_site(): void {
		$blog_id  = get_current_blog_id();
		$registry = WP_Abilities_Registry::get_instance();
		$name     = 'extrachill/events-upcoming-counts';
		$registry->register(
			$name,
			array(
				'label'               => 'Fixture event counts',
				'description'         => 'Fixture counts for the report.',
				'category'            => 'extrachill-analytics',
				'input_schema'        => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => function ( $query ): array {
					$this->assertSame( array( 'taxonomy' => 'location', 'rollup' => true ), $query );
					return array( array( 'term_id' => 42, 'count' => 3 ) );
				},
			)
		);
		$GLOBALS['extrachill_analytics_test_blog_slugs'] = array( $blog_id => 'events' );
		try {
			$count = extrachill_analytics_search_demand_count_resolver();
			$this->assertSame( 3, $count( array( 'term_id' => 42 ) ) );
			$this->assertSame( 0, $count( array( 'term_id' => 43 ) ) );
		} finally {
			$registry->unregister( $name );
			unset( $GLOBALS['extrachill_analytics_test_blog_slugs'] );
		}
	}

	/** Non-zero results, empty terms and payload terms never reach the worklist. */
	public function test_ignores_non_zero_empty_and_payload_terms(): void {
		$report = $this->report(
			array(
				$this->row( 'phill collins', 'site', 'v1', 3 ),
				$this->row( '   ', 'site', 'v1' ),
				$this->row( '/etc/shells', 'site', 'v1' ),
				array(
					'term'         => 'harario',
					'result_count' => '0',
					'source'       => 'site',
				),
			)
		);

		$this->assertSame( array(), $report['terms'] );
		$this->assertSame( 0, $report['totals']['searches'] );
	}

	/** Site, calendar and My Shows rows are read from the events table with bots excluded. */
	public function test_collects_rows_from_every_surface_and_excludes_bots(): void {
		$this->insert_event( EC_ANALYTICS_EVENT_SEARCH, array( 'search_term' => 'Florida', 'result_count' => 0 ), 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' );
		$this->insert_event( EC_ANALYTICS_EVENT_SEARCH, array( 'search_term' => 'Florida', 'result_count' => 0, 'is_bot' => true ) );
		$this->insert_event( EC_ANALYTICS_EVENT_SEARCH, array( 'search_term' => 'Florida', 'result_count' => 4 ) );
		$this->insert_event(
			EC_ANALYTICS_EVENT_CALENDAR_QUERY,
			array(
				'trigger'      => 'search',
				'search_term'  => 'florida',
				'result_count' => 0,
				'is_bot'       => false,
			)
		);
		$this->insert_event( EC_ANALYTICS_EVENT_MY_SHOWS_SEARCH, array( 'search_term' => 'Florida', 'result_count' => 0, 'period' => 'upcoming', 'is_bot' => false ), '', 7 );

		$rows = iterator_to_array( extrachill_analytics_search_demand_rows( 30 ), false );
		$report = $this->report( $rows );

		$this->assertCount( 1, $report['terms'] );
		$florida = $report['terms'][0];
		$this->assertSame( 'florida', $florida['term'] );
		$this->assertSame( 3, $florida['count'] );
		$this->assertSame(
			array(
				'calendar' => 1,
				'my_shows' => 1,
				'site'     => 1,
			),
			$florida['source_counts']
		);
		$this->assertSame( 2, $florida['unique_visitors'] );
		$this->assertSame( 'gap', $florida['classification'] );
		$this->assertSame( 'add venues in florida', $florida['suggested_action'] );
	}

	/** Empty landings reuse archive slugs, source paths, and the calendar human filter. */
	public function test_reports_empty_landings_by_context(): void {
		$initial = array( 'trigger' => 'initial', 'result_count' => 0 );
		$venue   = $initial + array( 'archive_taxonomy' => 'venue', 'archive_term' => 'the-hall' );
		$visitor = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$type    = EC_ANALYTICS_EVENT_CALENDAR_QUERY;
		$this->insert_event( $type, $venue + array( 'fallback_shown' => true ), $visitor, 0, 'https://example.org/venue/the-hall/' );
		$this->insert_event( $type, $venue + array( 'fallback_shown' => false ), $visitor, 0, 'https://example.org/venue/the-hall/page/2/' );
		$this->insert_event( $type, $venue );
		$this->insert_event( $type, $venue + array( 'is_bot' => true ) );
		$this->insert_event( $type, array( 'trigger' => 'scope' ) + $venue );
		$this->insert_event( $type, array( 'result_count' => 1 ) + $venue );
		$this->insert_event( $type, array( 'result_count' => '0' ) + $venue );
		$this->insert_event( $type, $initial + array( 'archive_taxonomy' => 'artist', 'archive_term' => 'the-hall' ), $visitor );
		$this->insert_event( $type, $initial + array( 'archive_taxonomy' => 'location', 'archive_term' => 'austin' ) );
		$this->insert_event( $type, $initial + array( 'taxonomies' => array( 'location' => array( 'austin' ) ) ), $visitor, 0, 'https://example.org/calendar/?location=austin' );
		$this->insert_event( $type, $initial, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 0, 'https://example.org/calendar#calendar' );
		$this->insert_event( $type, $initial, '', 0, 'https://example.org/calendar', 2 );
		$this->insert_event( $type, $initial, '', 0, 'https://example.org/' );
		$this->insert_event( $type, $initial );

		$input  = array( 'report' => 'empty-landings', 'days' => 7 );
		$report = extrachill_analytics_ability_get_search_demand_gaps( $input );
		$rows   = $report['empty_landings'];
		$this->assertSame( 7, $report['days'] );
		$this->assertSame( array( 'venue', 'page', 'artist', 'location', 'page', 'page', 'page' ), array_column( $rows, 'context_type' ) );
		$this->assertSame( array( 'the-hall', '/calendar', 'the-hall', 'austin', '', '/', '/calendar' ), array_column( $rows, 'context' ) );
		$this->assertSame( array( 3, 2, 1, 1, 1, 1, 1 ), array_column( $rows, 'visits' ) );
		$this->assertSame( array( 1, 2, 1, 0, 0, 0, 0 ), array_column( $rows, 'unique_visitors' ) );
		$this->assertSame( 2, $rows[6]['blog_id'] );
		$this->assertSame( 1, $rows[0]['fallback_shown'] );
		$this->assertSame( 1, $rows[0]['fallback_not_shown'] );
		$this->assertSame( 1, $rows[0]['fallback_unknown'] );
		$this->assertSame( 0, $rows[1]['fallback_shown'] );
		$this->assertSame( 2, $rows[1]['fallback_unknown'] );
		$this->assertSame( array_slice( $rows, 0, 2 ), extrachill_analytics_ability_get_search_demand_gaps( $input + array( 'limit' => 2 ) )['empty_landings'] );
		$this->assertArrayNotHasKey( 'empty_landings', extrachill_analytics_ability_get_search_demand_gaps( array() ) );
	}

	/**
	 * Insert one raw analytics event.
	 *
	 * @param string $type       Event type.
	 * @param array  $data       Event data.
	 * @param string $visitor_id Visitor ID.
	 * @param int    $user_id    User ID.
	 * @param string $source_url Landing source URL.
	 * @param int    $blog_id    Site ID.
	 */
	private function insert_event( string $type, array $data, string $visitor_id = '', int $user_id = 0, string $source_url = '', int $blog_id = 1 ): void {
		global $wpdb;
		$row = array(
			'event_type' => $type,
			'event_data' => wp_json_encode( $data ),
			'source_url' => $source_url,
			'blog_id'    => $blog_id,
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( '' !== $visitor_id ) {
			$row['visitor_id'] = $visitor_id;
		}
		if ( $user_id > 0 ) {
			$row['user_id'] = $user_id;
		}
		$wpdb->insert( extrachill_analytics_events_table(), $row );
	}
}

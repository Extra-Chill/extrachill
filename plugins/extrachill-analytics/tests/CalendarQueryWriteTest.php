<?php
/**
 * Calendar query browser admission and reporting tests.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/** Verify the calendar query event contract through the public adapter. */
final class CalendarQueryWriteTest extends Extrachill_Analytics_TestCase {

	/** Set up a same-origin browser request with a first-party visitor ID. */
	public function set_up(): void {
		parent::set_up();
		$this->set_ext_object_cache( true );
		$this->set_request( 'example.org', 'POST' );
		$_SERVER['HTTP_ORIGIN']     = 'http://localhost';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.20';
		$_COOKIE['ec_vid']          = '123e4567-e89b-42d3-a456-426614174000';
	}

	/**
	 * Build a valid calendar query with optional dimension overrides.
	 *
	 * @param array $overrides Event dimension overrides.
	 * @return array Ability input.
	 */
	private function input( array $overrides = array() ): array {
		return array(
			'source_url' => 'http://localhost/calendar/',
			'event_data' => array_merge(
				array(
					'trigger'        => 'search',
					'scope'          => 'tonight',
					'has_date_range' => false,
					'search_term'    => 'Jazz',
					'result_count'   => 0,
					'route'          => 'other',
				),
				$overrides
			),
		);
	}

	/** Only the fixed calendar event is exposed by this REST ability. */
	public function test_registration(): void {
		$this->assertSame( 'calendar_query', EC_ANALYTICS_EVENT_CALENDAR_QUERY );
		$this->assertContains( EC_ANALYTICS_EVENT_CALENDAR_QUERY, extrachill_analytics_public_browser_event_types() );
		$ability = wp_get_ability( 'extrachill/track-calendar-query' );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertFalse( $ability->get_input_schema()['additionalProperties'] );
		$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/extrachill/track-calendar-query/run' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'input' => $this->input() ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 1, $this->event_count( EC_ANALYTICS_EVENT_CALENDAR_QUERY ) );
	}

	/** Accepted writes sanitize terms, resolve taxonomy IDs, and stamp identity. */
	public function test_admits_and_normalizes_calendar_query(): void {
		register_taxonomy( 'calendar_test_location', 'data_machine_events' );
		try {
			$term = self::factory()->term->create( array(
				'taxonomy' => 'calendar_test_location',
				'slug'     => 'charleston',
			) );
			$id   = extrachill_analytics_ability_track_calendar_query(
				$this->input(
					array(
						'search_term'      => '<em>Jazz</em> ' . str_repeat( 'x', 250 ),
						'taxonomies'       => array( 'calendar_test_location' => array( $term ) ),
						'archive_taxonomy' => 'calendar_test_location',
						'archive_term'     => $term,
						'is_bot'           => true,
					)
				)
			);
			$this->assertGreaterThan( 0, $id );
			$row  = $this->event_rows( EC_ANALYTICS_EVENT_CALENDAR_QUERY )[0];
			$data = $this->event_data( $row );
			$this->assertSame( 'jazz ' . str_repeat( 'x', 95 ), $data['search_term'] );
			$this->assertSame( array( 'calendar_test_location' => array( 'charleston' ) ), $data['taxonomies'] );
			$this->assertSame( 'charleston', $data['archive_term'] );
			$this->assertFalse( $data['is_bot'] );
			$this->assertSame( $_COOKIE['ec_vid'], get_object_vars( $row )['visitor_id'] ?? null );
		} finally {
			unregister_taxonomy( 'calendar_test_location' );
		}
	}

	/** Off-site writes and unsupported dimensions fail public admission. */
	public function test_rejects_invalid_origin_and_data(): void {
		$_SERVER['HTTP_ORIGIN'] = 'https://other.example';
		$error                  = extrachill_analytics_ability_track_calendar_query( $this->input() );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_event_origin', $error->get_error_code() );

		$_SERVER['HTTP_ORIGIN'] = 'http://localhost';
		$error                  = extrachill_analytics_ability_track_calendar_query( $this->input( array( 'result_count' => -1 ) ) );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_calendar_query', $error->get_error_code() );
		$error = extrachill_analytics_ability_track_calendar_query( $this->input( array( 'latitude' => 32.8 ) ) );
		$this->assertWPError( $error );
		$this->assertSame( 'invalid_calendar_query', $error->get_error_code() );
		$this->assertSame( 0, $this->event_count() );
	}

	/** Optional fallback dimensions are admitted and stored as typed values. */
	public function test_admits_optional_fallback_dimensions(): void {
		$id = extrachill_analytics_ability_track_calendar_query(
			$this->input(
				array(
					'fallback_shown' => true,
					'fallback_count' => 4,
				)
			)
		);
		$this->assertGreaterThan( 0, $id );
		$data = $this->event_data( $this->event_rows( EC_ANALYTICS_EVENT_CALENDAR_QUERY )[0] );
		$this->assertTrue( $data['fallback_shown'] );
		$this->assertSame( 4, $data['fallback_count'] );
		$this->assertSame( 0, $data['result_count'] );

		$id = extrachill_analytics_ability_track_calendar_query(
			$this->input(
				array(
					'fallback_shown' => false,
					'fallback_count' => 0,
				)
			)
		);
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 2, $this->event_count( EC_ANALYTICS_EVENT_CALENDAR_QUERY ) );
	}

	/** Malformed fallback dimensions fail closed. */
	public function test_rejects_invalid_fallback_dimensions(): void {
		foreach ( array(
			array( 'fallback_shown' => 'yes' ),
			array( 'fallback_shown' => 1 ),
			array( 'fallback_count' => -1 ),
			array( 'fallback_count' => '3' ),
			array( 'fallback_count' => 1.5 ),
		) as $overrides ) {
			$error = extrachill_analytics_ability_track_calendar_query( $this->input( $overrides ) );
			$this->assertWPError( $error, wp_json_encode( $overrides ) );
			$this->assertSame( 'invalid_calendar_query', $error->get_error_code() );
		}
		$this->assertSame( 0, $this->event_count() );
	}

	/** Encoded probes are classified before text sanitization. */
	public function test_calendar_search_payload_is_routed_to_search_attack(): void {
		$id = extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => '%252Fetc%252Fshells' ) ) );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 0, $this->event_count( EC_ANALYTICS_EVENT_CALENDAR_QUERY ) );
		$this->assertSame( 1, $this->event_count( EC_ANALYTICS_EVENT_SEARCH_ATTACK ) );
	}

	/** Fallback renders keep result_count zero and surface a fallback rate. */
	public function test_report_fallback_rate(): void {
		extrachill_analytics_ability_track_calendar_query(
			$this->input(
				array(
					'fallback_shown' => true,
					'fallback_count' => 3,
				)
			)
		);
		extrachill_analytics_ability_track_calendar_query( $this->input() );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'result_count' => 5 ) ) );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'result_count' => 2 ) ) );

		$report = extrachill_analytics_calendar_query_report( 30, get_current_blog_id(), 15 );
		$this->assertSame( 2, $report['zero_results'] );
		$this->assertSame( 1, $report['fallback_shown'] );
		$this->assertSame( 0.25, $report['fallback_rate'] );
		$this->assertSame( 0.5, $report['fallback_rate_of_zero_results'] );
	}

	/** The report counts distinct visitors and excludes bot queries. */
	public function test_report_breakdown(): void {
		extrachill_analytics_ability_track_calendar_query( $this->input() );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'result_count' => 9 ) ) );
		$_SERVER['HTTP_USER_AGENT'] = 'Googlebot';
		extrachill_analytics_ability_track_calendar_query( $this->input() );

		$report = extrachill_analytics_calendar_query_report( 30, get_current_blog_id(), 15 );
		$this->assertSame( array(
			array(
				'trigger'               => 'search',
				'queries'               => 2,
				'unique_human_visitors' => 1,
			),
		), $report['triggers'] );
		$this->assertSame( 1, $report['zero_results'] );
		$this->assertSame( 0, $report['fallback_shown'] );
		$this->assertSame( 0.0, $report['fallback_rate'] );
		$this->assertSame( array(
			array(
				'value'   => 'tonight',
				'queries' => 2,
			),
		), $report['scopes'] );
		$this->assertSame( array(
			array(
				'value'   => 'jazz',
				'queries' => 2,
			),
		), $report['search_terms'] );
		$this->assertSame( array(
			array(
				'value'   => 'jazz',
				'queries' => 1,
			),
		), $report['zero_result_search_terms'] );
	}

	/**
	 * Normalization trims, collapses whitespace, lowercases, and caps multibyte-safely.
	 *
	 * @dataProvider search_term_cases
	 *
	 * @param string $raw      Raw term.
	 * @param string $expected Normalized term.
	 */
	public function test_normalizes_search_term( string $raw, string $expected ): void {
		$this->assertSame( $expected, extrachill_analytics_normalize_calendar_search_term( $raw ) );
	}

	/**
	 * Normalization cases.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function search_term_cases(): array {
		return array(
			'casing'          => array( 'HED HI', 'hed hi' ),
			'trailing space'  => array( 'hed hi ', 'hed hi' ),
			'internal spaces' => array( "  Hed \t\n  Hi  ", 'hed hi' ),
			'unicode space'   => array( "Hed\u{00A0}Hi", 'hed hi' ),
			'multibyte case'  => array( 'ÉLAN Ünder', 'élan ünder' ),
			'multibyte cap'   => array( str_repeat( 'é', 150 ), str_repeat( 'é', 100 ) ),
			'cap then trim'   => array( str_repeat( 'a', 99 ) . ' b', str_repeat( 'a', 99 ) ),
			'empty'           => array( "   \t ", '' ),
		);
	}

	/** Variants are stored under one key; empty terms drop the key entirely. */
	public function test_stores_normalized_term_and_drops_empty(): void {
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => '  Hed   HI ' ) ) );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => '   ' ) ) );
		$rows = $this->event_rows( EC_ANALYTICS_EVENT_CALENDAR_QUERY );
		$this->assertCount( 2, $rows );
		$terms = array_map(
			function ( $row ) {
				return $this->event_data( $row )['search_term'] ?? null;
			},
			$rows
		);
		sort( $terms );
		$this->assertSame( array( null, 'hed hi' ), $terms );
	}

	/** Report groups variant spellings and lists zero-result terms separately. */
	public function test_report_groups_normalized_and_zero_result_terms(): void {
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => 'Hed Hi' ) ) );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => 'hed hi ' ) ) );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => 'HED HI', 'result_count' => 4 ) ) );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => 'Molchat', 'result_count' => 2 ) ) );
		extrachill_analytics_ability_track_calendar_query( $this->input( array( 'search_term' => '' ) ) );

		$report = extrachill_analytics_calendar_query_report( 30, get_current_blog_id(), 15 );
		$this->assertSame( 3, $report['zero_results'] );
		$this->assertSame( array(
			array(
				'value'   => 'hed hi',
				'queries' => 3,
			),
			array(
				'value'   => 'molchat',
				'queries' => 1,
			),
		), $report['search_terms'] );
		$this->assertSame( array(
			array(
				'value'   => 'hed hi',
				'queries' => 2,
			),
		), $report['zero_result_search_terms'] );
	}
}

<?php
/**
 * Calendar archive demand aggregation tests.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/** Verify per-archive calendar demand buckets for the market report. */
final class CalendarArchiveDemandTest extends Extrachill_Analytics_TestCase {

	/**
	 * Build calendar query event_data with overrides.
	 *
	 * @param array $overrides Event data overrides.
	 * @return array Event data.
	 */
	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'trigger'          => 'initial',
				'route'            => 'archive',
				'archive_taxonomy' => 'location',
				'archive_term'     => 'portland-me',
				'result_count'     => 0,
				'scope'            => '',
				'taxonomies'       => array(),
				'is_bot'           => false,
			),
			$overrides
		);
	}

	/** Landings, zero-result landings, and zero-result events per archive. */
	public function test_aggregates_landings_and_zero_results_per_archive(): void {
		$buckets = extrachill_analytics_aggregate_calendar_archive_demand(
			array(
				$this->row(),
				$this->row( array( 'result_count' => 4 ) ),
				$this->row( array( 'trigger' => 'pagination' ) ),
				$this->row( array( 'is_bot' => true ) ),
				$this->row( array( 'trigger' => 'bogus' ) ),
				$this->row( array( 'route' => 'singular' ) ),
				$this->row(
					array(
						'archive_taxonomy' => 'venue',
						'archive_term'     => 'elbo-room',
					)
				),
				$this->row(
					array(
						'archive_taxonomy' => 'artist',
						'archive_term'     => 'someone',
					)
				),
				$this->row(
					array(
						'archive_taxonomy' => '',
						'archive_term'     => '',
					)
				),
				'not-a-row',
			)
		);

		$this->assertSame( array( 'location:portland-me', 'venue:elbo-room' ), array_keys( $buckets ) );
		$this->assertSame(
			array(
				'taxonomy'                  => 'location',
				'slug'                      => 'portland-me',
				'landings'                  => 2,
				'zero_result_landings'      => 1,
				'zero_result_events'        => 3,
				'zero_result_scope_queries' => 0,
			),
			$buckets['location:portland-me']
		);
		$this->assertSame( 1, $buckets['venue:elbo-room']['landings'] );
		$this->assertSame( 1, $buckets['venue:elbo-room']['zero_result_events'] );
		$this->assertSame( array(), extrachill_analytics_aggregate_calendar_archive_demand( array() ) );
	}

	/** Empty near-term scope picks attribute to the archive or the filtered terms. */
	public function test_zero_result_scope_queries_attribution(): void {
		$buckets = extrachill_analytics_aggregate_calendar_archive_demand(
			array(
				$this->row(
					array(
						'trigger' => 'scope',
						'scope'   => 'tonight',
					)
				),
				$this->row(
					array(
						'trigger' => 'scope',
						'scope'   => 'current',
					)
				),
				$this->row(
					array(
						'trigger'      => 'scope',
						'scope'        => 'today',
						'result_count' => 2,
					)
				),
				$this->row(
					array(
						'trigger'          => 'scope',
						'scope'            => 'this-weekend',
						'route'            => 'other',
						'archive_taxonomy' => '',
						'archive_term'     => '',
						'taxonomies'       => array(
							'location' => array( 'london', 'london' ),
							'venue'    => array( 'art-bar' ),
							'artist'   => array( 'ignored' ),
						),
					)
				),
				$this->row(
					array(
						'trigger'          => 'scope',
						'scope'            => 'this-week',
						'archive_taxonomy' => 'artist',
						'archive_term'     => 'someone',
						'taxonomies'       => (object) array( 'location' => array( 'london' ) ),
					)
				),
			)
		);

		$this->assertSame( array( 'location:london', 'location:portland-me', 'venue:art-bar' ), array_keys( $buckets ) );
		$this->assertSame( 1, $buckets['location:portland-me']['zero_result_scope_queries'] );
		$this->assertSame( 2, $buckets['location:portland-me']['zero_result_events'] );
		$this->assertSame( 0, $buckets['location:portland-me']['landings'] );
		$this->assertSame( 2, $buckets['location:london']['zero_result_scope_queries'] );
		$this->assertSame( 0, $buckets['location:london']['zero_result_events'] );
		$this->assertSame( 1, $buckets['venue:art-bar']['zero_result_scope_queries'] );
	}

	/** The stored reader pages human calendar rows for the site. */
	public function test_reader_aggregates_stored_human_rows(): void {
		$this->set_ext_object_cache( true );
		$this->set_request( 'example.org', 'POST' );
		$_SERVER['HTTP_ORIGIN']     = 'http://localhost';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.21';
		$_COOKIE['ec_vid']          = '123e4567-e89b-42d3-a456-426614174001';

		$registered = ! taxonomy_exists( 'location' );
		if ( $registered ) {
			register_taxonomy( 'location', 'data_machine_events' );
		}
		register_taxonomy_for_object_type( 'location', 'data_machine_events' );
		try {
			$term  = self::factory()->term->create(
				array(
					'taxonomy' => 'location',
					'slug'     => 'cedar-rapids',
				)
			);
			$input = array(
				'source_url' => 'http://localhost/location/cedar-rapids/',
				'event_data' => array(
					'trigger'          => 'initial',
					'scope'            => '',
					'has_date_range'   => false,
					'result_count'     => 0,
					'route'            => 'archive',
					'archive_taxonomy' => 'location',
					'archive_term'     => $term,
				),
			);
			$this->assertGreaterThan( 0, extrachill_analytics_ability_track_calendar_query( $input ) );
			$_SERVER['HTTP_USER_AGENT'] = 'Googlebot';
			extrachill_analytics_ability_track_calendar_query( $input );

			$buckets = extrachill_analytics_calendar_archive_demand( 30, get_current_blog_id() );
			$this->assertSame( 1, $buckets['location:cedar-rapids']['landings'] ?? null, wp_json_encode( $buckets ) );
			$this->assertSame( 1, $buckets['location:cedar-rapids']['zero_result_landings'] );
			$this->assertSame( 1, $buckets['location:cedar-rapids']['zero_result_events'] );
		} finally {
			if ( $registered ) {
				unregister_taxonomy( 'location' );
			} else {
				unregister_taxonomy_for_object_type( 'location', 'data_machine_events' );
			}
		}
	}
}

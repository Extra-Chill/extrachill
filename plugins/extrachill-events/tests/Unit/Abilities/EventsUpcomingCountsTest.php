<?php
/**
 * Events upcoming-count tests.
 *
 * @package ExtraChillEvents\Tests
 */

declare( strict_types=1 );

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Verifies public upcoming counts always reflect the current event inventory. */
final class EventsUpcomingCountsTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** Count artists even when the sandbox loads this plugin before Data Machine Events. */
	public function set_up(): void {
		$this->enter_events_site();
		extrachill_events_init_music_ingestion();
	}

	/**
	 * Every supported bulk request must read through to current inventory.
	 *
	 * @param array  $input         Extra Chill ability input.
	 * @param array  $expected_args Expected owning ability input. The city term ID is filled in here.
	 * @param string $counted       Fixture term the request counts.
	 *
	 * @dataProvider bulkRequestProvider
	 */
	public function test_bulk_requests_do_not_reuse_stale_results( array $input, array $expected_args, string $counted ): void {
		$state     = $this->create_term( 'location', 'Counts State', $this->create_term( 'location', 'Counts Country' ) );
		$city      = $this->create_term( 'location', 'Counts City', $state );
		$elsewhere = $this->create_term( 'location', 'Counts Elsewhere', $state );
		$terms     = array(
			'location' => $city,
			'venue'    => $this->create_term( 'venue', 'Counts Venue' ),
			'artist'   => $this->create_term( 'artist', 'Counts Artist' ),
			'festival' => $this->create_term( 'festival', 'Counts Festival' ),
		);
		$expected  = array_merge( $terms, array( 'state' => $state ) );
		if ( isset( $expected_args['filter_term_id'] ) ) {
			$expected_args['filter_term_id'] = $city;
			$this->create_event( array(), '+2 days', array_merge( $terms, array( 'location' => $elsewhere ) ) );
		}
		$executions = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $args ) use ( &$executions ): void {
				if ( 'data-machine-events/get-upcoming-counts' === $name ) {
					$executions[] = $args;
				}
			},
			10,
			2
		);

		$this->create_event( array(), '+3 days', $terms );
		$first = $this->count_for( $expected[ $counted ], $input );
		$this->create_event( array(), '+4 days', $terms );
		$second = $this->count_for( $expected[ $counted ], $input );

		$this->assertSame( 1, $first );
		$this->assertSame( 2, $second );
		$this->assertSame( array( $expected_args, $expected_args ), $executions );
	}

	/** Read one term's count from the public ability. */
	private function count_for( int $term_id, array $input ): int {
		$rows = wp_get_ability( 'extrachill/events-upcoming-counts' )->execute( $input );
		$this->assertIsArray( $rows );
		return array_column( $rows, 'count', 'term_id' )[ $term_id ] ?? 0;
	}

	/** Provide every supported bulk result shape. */
	public static function bulkRequestProvider(): array {
		return array(
			'location'              => array(
				array( 'taxonomy' => 'location' ),
				array( 'taxonomy' => 'location' ),
				'location',
			),
			'venue'                 => array(
				array( 'taxonomy' => 'venue' ),
				array( 'taxonomy' => 'venue' ),
				'venue',
			),
			'artist'                => array(
				array( 'taxonomy' => 'artist' ),
				array( 'taxonomy' => 'artist' ),
				'artist',
			),
			'festival'              => array(
				array( 'taxonomy' => 'festival' ),
				array( 'taxonomy' => 'festival' ),
				'festival',
			),
			'location rollup'       => array(
				array(
					'taxonomy' => 'location',
					'rollup'   => true,
				),
				array(
					'taxonomy' => 'location',
					'rollup'   => true,
				),
				'state',
			),
			'location-scoped venue' => array(
				array(
					'taxonomy'      => 'venue',
					'location_slug' => 'counts-city',
				),
				array(
					'taxonomy'        => 'venue',
					'filter_taxonomy' => 'location',
					'filter_term_id'  => 0,
				),
				'venue',
			),
		);
	}
}

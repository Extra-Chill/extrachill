<?php
/**
 * Near Me city grid row tests.
 *
 * @package ExtraChillEvents\Tests
 */

declare( strict_types=1 );

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Verifies the Near Me city grid consumes canonical upcoming-count rows. */
final class NearMeCityRowsTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/**
	 * Create a location term.
	 *
	 * @param string $name        Term name.
	 * @param string $coordinates City-center coordinates, or empty for a region.
	 * @return int
	 */
	private function create_location( string $name, string $coordinates = '' ): int {
		$term_id = $this->create_term( 'location', $name );
		if ( '' !== $coordinates ) {
			update_term_meta( $term_id, '_location_coordinates', $coordinates );
		}
		return $term_id;
	}

	/**
	 * Build an upcoming-count row whose stored URL is stale.
	 *
	 * @param int    $term_id Term ID.
	 * @param string $name    Term name.
	 * @param string $slug    Term slug.
	 * @param int    $count   Upcoming event count.
	 * @return array
	 */
	private function make_row( int $term_id, string $name, string $slug, int $count ): array {
		return array(
			'term_id' => $term_id,
			'name'    => $name,
			'slug'    => $slug,
			'count'   => $count,
			'url'     => 'https://stale.example/location/' . $slug . '/',
		);
	}

	/** City rows keep the source's upcoming-count ordering and re-resolve links. */
	public function test_preserves_source_ordering_and_resolves_links(): void {
		$chicago    = $this->create_location( 'Chicago', '41.8781,-87.6298' );
		$austin     = $this->create_location( 'Austin', '30.2672,-97.7431' );
		$charleston = $this->create_location( 'Charleston', '32.7765,-79.9311' );

		$rows = array(
			$this->make_row( $austin, 'Austin', 'austin', 1168 ),
			$this->make_row( $chicago, 'Chicago', 'chicago', 1254 ),
			$this->make_row( $charleston, 'Charleston', 'charleston', 686 ),
		);

		$cities = extrachill_events_near_me_city_rows( $rows );

		$this->assertSame( array( 'austin', 'chicago', 'charleston' ), array_column( $cities, 'slug' ) );
		$this->assertSame( array( 1168, 1254, 686 ), array_column( $cities, 'count' ) );
		$this->assertSame( get_term_link( $charleston, 'location' ), $cities[2]['url'] );
	}

	/** Terms without coordinates (states, regions) never reach the grid. */
	public function test_skips_terms_without_coordinates(): void {
		$rows = array(
			$this->make_row( $this->create_location( 'South Carolina' ), 'South Carolina', 'south-carolina', 900 ),
			$this->make_row( $this->create_location( 'Chicago', '41.8781,-87.6298' ), 'Chicago', 'chicago', 1254 ),
		);

		$cities = extrachill_events_near_me_city_rows( $rows );

		$this->assertCount( 1, $cities );
		$this->assertSame( 'chicago', $cities[0]['slug'] );
	}

	/** The grid is capped at the configured number of city cards. */
	public function test_limits_to_twenty_city_cards(): void {
		$rows = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$rows[] = $this->make_row( $this->create_location( 'City ' . $i, '10.0000,-20.0000' ), 'City ' . $i, 'city-' . $i, 1000 - $i );
		}

		$cities = extrachill_events_near_me_city_rows( $rows );

		$this->assertCount( 20, $cities );
		$this->assertSame( 'city-1', $cities[0]['slug'] );
		$this->assertSame( 'city-20', $cities[19]['slug'] );
	}

	/** Malformed and empty rows are dropped without breaking the walk. */
	public function test_skips_malformed_and_zero_count_rows(): void {
		$rows = array(
			'not-a-row',
			$this->make_row( $this->create_location( 'Ghost town', '10.0000,-20.0000' ), 'Ghost town', 'ghost-town', 0 ),
			$this->make_row( $this->create_location( 'Austin', '30.2672,-97.7431' ), 'Austin', 'austin', 1168 ),
		);

		$cities = extrachill_events_near_me_city_rows( $rows );

		$this->assertCount( 1, $cities );
		$this->assertSame( 'austin', $cities[0]['slug'] );
	}

	/** Terms deleted after the counts were cached are dropped, even with leftover coordinates. */
	public function test_skips_rows_whose_term_no_longer_exists(): void {
		$chicago = $this->create_location( 'Chicago', '41.8781,-87.6298' );
		wp_delete_term( $chicago, 'location' );
		add_term_meta( $chicago, '_location_coordinates', '41.8781,-87.6298' );

		$this->assertSame( array(), extrachill_events_near_me_city_rows( array( $this->make_row( $chicago, 'Chicago', 'chicago', 1254 ) ) ) );
	}
}

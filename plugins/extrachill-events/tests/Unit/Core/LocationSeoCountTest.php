<?php
/**
 * Location SEO count cache regression tests.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Blocks\Calendar\Cache\CalendarCache;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * Counts are also remembered per term for the length of one PHP request, which a
 * test process cannot restart. A count left by an earlier request is therefore
 * stored for a city this process has not counted yet.
 */
final class LocationSeoCountTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** @var array[] Count transients written, as key, value and lifetime. */
	private array $writes = array();

	/** @var string[] Event count queries sent to the database. */
	private array $queries = array();

	/** @var bool Whether the sandbox reported an installation in progress. */
	private bool $was_installing = false;

	public function set_up(): void {
		$this->enter_events_site();
		// While installing, transients skip the database and every new request would lose them.
		$this->was_installing = wp_installing( false );
		add_action(
			'set_transient',
			function ( $key, $value, $ttl ): void {
				if ( str_starts_with( $key, 'ec_location_upcoming_count_' ) ) {
					$this->writes[] = array( $key, $value, $ttl );
				}
			},
			10,
			3
		);
		add_filter(
			'query',
			function ( $query ) {
				if ( preg_match( '/^\s*SELECT\s+COUNT\(.*datamachine_event_dates/is', $query ) ) {
					$this->queries[] = $query;
				}
				return $query;
			}
		);
	}

	public function tear_down(): void {
		wp_installing( $this->was_installing );
		$this->leave_events_site();
	}

	/** Create a city with two mapped venues and some upcoming shows. */
	private function city( int $shows, string $name = 'Charleston' ): int {
		$city = $this->create_term( 'location', $name );
		foreach ( array( 'One', 'Two' ) as $number ) {
			$venue = $this->create_term( 'venue', "$name Venue $number" );
			update_term_meta( $venue, '_venue_city', $name );
			update_term_meta( $venue, '_venue_coordinates', '32.8007,-79.9362' );
		}
		for ( $i = 0; $i < $shows; $i++ ) {
			$this->create_event( array(), '+' . ( $i + 2 ) . ' days', array( 'location' => $city ) );
		}
		return $city;
	}

	/** The transient that holds a city's count for the current calendar generation. */
	private function count_key( int $city ): string {
		return 'ec_location_upcoming_count_' . $city . '_' . md5( CalendarCache::get_generation() );
	}

	/** Leave a count behind as an earlier request would. */
	private function cache_count( int $city, int $count ): void {
		set_transient( $this->count_key( $city ), $count, HOUR_IN_SECONDS );
		$this->writes = array();
	}

	/** Open the city archive and count its shows four times, then read its description. */
	private function visit( int $city ): array {
		$this->visit_term( 'location', $city );
		$this->queries = array();
		$counts        = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$counts[] = extrachill_events_get_upcoming_event_count( $city );
		}
		return array( $counts, apply_filters( 'extrachill_seo_meta_description', 'Default' ) );
	}

	public function test_miss_queries_once_and_stores_for_one_hour(): void {
		$city = $this->city( 3 );
		$this->create_event( array(), '-3 days', array( 'location' => $city ) );
		$this->create_event( array(), '+3 days', array( 'location' => $this->create_term( 'location', 'Denver' ) ) );

		list( $counts, $description ) = $this->visit( $city );
		$this->assertSame( array( 3, 3, 3, 3 ), $counts, 'Only upcoming shows in this city count.' );
		$this->assertCount( 1, $this->queries );
		$this->assertSame( array( array( $this->count_key( $city ), 3, HOUR_IN_SECONDS ) ), $this->writes );
		$this->assertSame(
			'Find live music in Charleston tonight and this week. 3 upcoming shows across 2 venues including Charleston Venue One, Charleston Venue Two, and more.',
			$description
		);
	}

	public function test_cached_count_survives_request_memo_reset(): void {
		$city = $this->city( 1 );
		$this->cache_count( $city, 45 );

		list( $counts, $description ) = $this->visit( $city );
		$this->assertSame( array( 45, 45, 45, 45 ), $counts );
		$this->assertSame( array(), $this->queries );
		$this->assertSame( array(), $this->writes );
		$this->assertStringContainsString( ' 45 upcoming shows across 2 venues ', $description );
	}

	public function test_zero_is_a_cache_hit(): void {
		$empty = $this->city( 0 );
		$this->assertSame( array( 0, 0, 0, 0 ), $this->visit( $empty )[0] );
		$this->assertCount( 1, $this->queries );
		$this->assertSame( array( array( $this->count_key( $empty ), 0, HOUR_IN_SECONDS ) ), $this->writes );

		$city = $this->city( 1, 'Savannah' );
		$this->cache_count( $city, 0 );
		$this->assertSame( array( 0, 0, 0, 0 ), $this->visit( $city )[0] );
		$this->assertSame( array(), $this->queries );
	}

	public function test_terms_have_independent_counts(): void {
		$first  = $this->city( 2 );
		$second = $this->city( 1, 'Savannah' );

		$this->queries = array();
		$counts        = array_map( 'extrachill_events_get_upcoming_event_count', array( $first, $second, $first, $second ) );
		$this->assertSame( array( 2, 1, 2, 1 ), $counts );
		$this->assertCount( 2, $this->queries );
		$this->assertCount( 2, $this->writes );
	}

	public function test_generation_change_invalidates_cached_count(): void {
		$city = $this->city( 1 );
		$this->cache_count( $city, 45 );
		$old_key = $this->count_key( $city );

		$this->create_event( array(), '+9 days', array( 'location' => $city ) );
		$this->assertNotSame( $old_key, $this->count_key( $city ), 'A new show starts a new calendar generation.' );
		$this->assertSame( 45, (int) get_transient( $old_key ) );

		$this->assertSame( array( 2, 2, 2, 2 ), $this->visit( $city )[0] );
		$this->assertCount( 1, $this->queries );
	}
}

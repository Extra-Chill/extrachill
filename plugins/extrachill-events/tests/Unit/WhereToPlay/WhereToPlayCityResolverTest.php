<?php
/**
 * City resolution for the lookup (#2306): slugs, bare names, "City, ST" and
 * "City, State", with the state picking between same-name cities and the
 * exact-slug lookup as the fallback.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\WhereToPlay\WhereToPlayGraph;
use ExtraChillEvents\Core\WhereToPlay\WhereToPlayService;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** City input forms resolve to the right location term. */
final class WhereToPlayCityResolverTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var array<string,int> City term IDs by slug. */
	private array $cities = array();

	/** Store same-name cities the way production has them: one keeps the bare slug. */
	public function set_up(): void {
		$this->enter_events_site();
		foreach ( array(
			'charleston'    => array( 'Charleston', 'South Carolina' ),
			'charleston-wv' => array( 'Charleston', 'West Virginia' ),
			'portland'      => array( 'Portland', 'Oregon' ),
			'portland-me'   => array( 'Portland', 'Maine' ),
			'austin'        => array( 'Austin', 'Texas' ),
		) as $slug => list( $city, $state ) ) {
			$this->cities[ $slug ] = $this->create_city( $city, $state );
			wp_update_term( $this->cities[ $slug ], 'location', array( 'slug' => $slug ) );
		}
		$this->cities['mount-pleasant'] = $this->create_term( 'location', 'Mount Pleasant', $this->cities['charleston'] );
	}

	private function city_id( string $input ): ?int {
		$city = ( new WhereToPlayGraph() )->resolve_city( $input );
		return null === $city ? null : $city['term_id'];
	}

	public function test_parse_city_input_splits_city_and_state(): void {
		$cases = array(
			'Charleston, SC'             => array( 'Charleston', 'SC' ),
			'Charleston, sc'             => array( 'Charleston', 'SC' ),
			'Portland, Oregon'           => array( 'Portland', 'OR' ),
			'Portland, maine'            => array( 'Portland', 'ME' ),
			'Charleston,  West Virginia' => array( 'Charleston', 'WV' ),
			'Portland OR'                => array( 'Portland', 'OR' ),
			' Mount  Pleasant , SC '     => array( 'Mount Pleasant', 'SC' ),
			'Charleston'                 => array( 'Charleston', '' ),
			'charleston-wv'              => array( 'charleston-wv', '' ),
			'Charleston, Atlantis'       => array( 'Charleston', '' ),
			'New York'                   => array( 'New York', '' ),
		);
		foreach ( $cases as $input => $expected ) {
			$parsed = WhereToPlayGraph::parse_city_input( $input );
			$this->assertSame(
				array(
					'city'  => $expected[0],
					'state' => $expected[1],
				),
				$parsed,
				'Input: ' . $input
			);
		}
	}

	public function test_slug_input_resolves(): void {
		$this->assertSame( $this->cities['charleston'], $this->city_id( 'charleston' ) );
		$this->assertSame( $this->cities['charleston-wv'], $this->city_id( 'charleston-wv' ) );
		$this->assertSame( $this->cities['portland-me'], $this->city_id( 'portland-me' ) );
	}

	public function test_bare_name_resolves(): void {
		$this->assertSame( $this->cities['austin'], $this->city_id( 'Austin' ) );
		$this->assertSame( $this->cities['mount-pleasant'], $this->city_id( 'Mount Pleasant' ) );
	}

	public function test_city_comma_state_abbreviation_resolves(): void {
		$this->assertSame( $this->cities['charleston'], $this->city_id( 'Charleston, SC' ) );
		$this->assertSame( $this->cities['charleston-wv'], $this->city_id( 'Charleston, WV' ) );
	}

	public function test_state_disambiguates_same_name_cities(): void {
		$this->assertSame( $this->cities['portland'], $this->city_id( 'Portland, OR' ) );
		$this->assertSame( $this->cities['portland-me'], $this->city_id( 'Portland, ME' ) );
		$this->assertSame( $this->cities['portland-me'], $this->city_id( 'Portland, Maine' ) );
		$this->assertSame( $this->cities['portland'], $this->city_id( 'Portland, Oregon' ) );
		$this->assertSame( $this->cities['portland'], $this->city_id( 'Portland OR' ) );
	}

	public function test_bare_ambiguous_name_keeps_the_slug_term(): void {
		$this->assertSame( $this->cities['portland'], $this->city_id( 'portland' ) );
		$this->assertSame( $this->cities['portland'], $this->city_id( 'Portland' ) );
		$this->assertSame( $this->cities['charleston'], $this->city_id( 'Charleston' ) );
	}

	public function test_unknown_city_is_null(): void {
		$this->assertNull( $this->city_id( 'Atlantis' ) );
		$this->assertNull( $this->city_id( 'Atlantis, SC' ) );
		$this->assertNull( $this->city_id( '' ) );
		$this->assertNull( $this->city_id( '   ' ) );
	}

	public function test_resolved_city_carries_descendants(): void {
		$city = ( new WhereToPlayGraph() )->resolve_city( 'Charleston, SC' );
		$this->assertSame(
			array(
				'term_id'  => $this->cities['charleston'],
				'name'     => 'Charleston',
				'slug'     => 'charleston',
				'term_ids' => array( $this->cities['charleston'], $this->cities['mount-pleasant'] ),
			),
			$city
		);
	}

	/** Look up a trusted caller's artist and city. */
	private function lookup( string $artist, string $city ) {
		return ( new WhereToPlayService() )->query( compact( 'artist', 'city' ), array( 'trusted' => true ) );
	}

	public function test_every_spelling_of_a_city_shares_one_cache_entry(): void {
		$this->create_term( 'artist', 'Susto' );

		$first = $this->lookup( 'susto', ' Charleston, SC ' );
		$this->assertIsArray( $first );
		$this->assertSame( $this->cities['charleston'], $first['city']['term_id'] );
		$this->assertFalse( $first['cached'] );
		$this->assertTrue( $this->lookup( 'susto', 'charleston' )['cached'] );

		$wv = $this->lookup( 'susto', 'Charleston, WV' );
		$this->assertSame( $this->cities['charleston-wv'], $wv['city']['term_id'], 'The state survives to the resolver.' );
		$this->assertFalse( $wv['cached'] );
	}

	public function test_unknown_city_returns_clear_error(): void {
		$this->create_term( 'artist', 'Susto' );
		$result = $this->lookup( 'susto', 'Atlantis, SC' );

		$this->assertWPError( $result );
		$this->assertSame( 'where_to_play_unknown_city', $result->get_error_code() );
		$this->assertSame( 'We could not find that city on the calendar.', $result->get_error_message() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_unknown_artist_returns_clear_error(): void {
		$result = $this->lookup( 'nobody-at-all', 'Charleston, SC' );

		$this->assertWPError( $result );
		$this->assertSame( 'where_to_play_unknown_artist', $result->get_error_code() );
		$this->assertSame( 'We could not find that artist on the calendar.', $result->get_error_message() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}
}

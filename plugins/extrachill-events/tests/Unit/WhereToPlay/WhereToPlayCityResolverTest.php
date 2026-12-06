<?php
/**
 * City resolution for the lookup (#2306): slugs, bare names, "City, ST" and
 * "City, State", with the state picking between same-name cities and the
 * exact-slug lookup as the fallback.
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Core\WhereToPlay;

// phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile

/**
 * In-memory location taxonomy mirroring production:
 * United States > State (full name) > City.
 *
 * @return object[]
 */
function wtp_location_fixture(): array {
	$rows = array(
		array( 1569, 'United States', 'united-states', 0 ),
		array( 30, 'South Carolina', 'south-carolina', 1569 ),
		array( 31, 'West Virginia', 'west-virginia', 1569 ),
		array( 32, 'Oregon', 'oregon', 1569 ),
		array( 33, 'Maine', 'maine', 1569 ),
		array( 34, 'Texas', 'texas', 1569 ),
		array( 1618, 'Charleston', 'charleston', 30 ),
		array( 1619, 'Mount Pleasant', 'mount-pleasant', 1618 ),
		array( 25614, 'Charleston', 'charleston-wv', 31 ),
		array( 1613, 'Portland', 'portland', 32 ),
		array( 25612, 'Portland', 'portland-me', 33 ),
		array( 1500, 'Austin', 'austin', 34 ),
	);
	$out  = array();
	foreach ( $rows as $row ) {
		$out[ $row[0] ] = (object) array(
			'term_id' => $row[0],
			'name'    => $row[1],
			'slug'    => $row[2],
			'parent'  => $row[3],
		);
	}
	return $out;
}

if ( ! function_exists( __NAMESPACE__ . '\\get_terms' ) ) {
	/** Namespaced double: name lookup is case-insensitive, like MySQL. */
	function get_terms( $args ) {
		$GLOBALS['ec_wtp_term_queries'][] = $args;
		if ( 'location' !== ( $args['taxonomy'] ?? '' ) || ! isset( $args['name'] ) ) {
			return array();
		}
		return array_values( array_filter( wtp_location_fixture(), static fn( $t ) => 0 === strcasecmp( $t->name, (string) $args['name'] ) ) );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_term' ) ) {
	/** Namespaced double. */
	function get_term( $id, $taxonomy = '' ) {
		return wtp_location_fixture()[ (int) $id ] ?? null;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_term_by' ) ) {
	/** Namespaced double: exact slug lookup. */
	function get_term_by( $field, $value, $taxonomy ) {
		foreach ( wtp_location_fixture() as $term ) {
			if ( 'location' === $taxonomy && 'slug' === $field && $term->slug === $value ) {
				return $term;
			}
		}
		return false;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_term_children' ) ) {
	/** Namespaced double: direct and nested descendants. */
	function get_term_children( $id, $taxonomy ) {
		$out = array();
		foreach ( wtp_location_fixture() as $term ) {
			if ( (int) $term->parent === (int) $id ) {
				$out[] = $term->term_id;
				$out   = array_merge( $out, get_term_children( $term->term_id, $taxonomy ) );
			}
		}
		return $out;
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayRanker.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayGraph.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayService.php';

/** Graph whose city reads run through the real resolver; other reads are empty. */
final class WhereToPlayResolverGraph extends WhereToPlayGraph {

	/** @var string[] City inputs the service handed over. */
	public array $city_inputs = array();

	public function resolve_artist( string $slug ): ?array {
		return 'susto' === $slug ? array(
			'term_id' => 7,
			'name'    => 'Susto',
			'slug'    => 'susto',
		) : null;
	}

	public function resolve_city( string $input ): ?array {
		$this->city_inputs[] = $input;
		return parent::resolve_city( $input );
	}

	public function reference_events( int $artist_id, string $since, string $until, int $limit ): array {
		return array();
	}

	public function event_terms( array $event_ids, string $taxonomy ): array {
		return array();
	}

	public function shared_venue_artists( array $venue_ids, string $since, string $until, array $exclude, int $limit ): array {
		return array();
	}

	public function city_events( array $location_ids, string $since, string $until, array $artist_ids, array $genre_ids, int $limit ): array {
		return array();
	}
}

/** City input forms resolve to the right location term. */
final class WhereToPlayCityResolverTest extends \BookingTestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['ec_wtp_term_queries'] = array();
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
		$this->assertSame( 1618, $this->city_id( 'charleston' ) );
		$this->assertSame( 25614, $this->city_id( 'charleston-wv' ) );
		$this->assertSame( 25612, $this->city_id( 'portland-me' ) );
	}

	public function test_bare_name_resolves(): void {
		$this->assertSame( 1500, $this->city_id( 'Austin' ) );
		$this->assertSame( 1619, $this->city_id( 'Mount Pleasant' ) );
	}

	public function test_city_comma_state_abbreviation_resolves(): void {
		$this->assertSame( 1618, $this->city_id( 'Charleston, SC' ) );
		$this->assertSame( 25614, $this->city_id( 'Charleston, WV' ) );
	}

	public function test_state_disambiguates_same_name_cities(): void {
		$this->assertSame( 1613, $this->city_id( 'Portland, OR' ) );
		$this->assertSame( 25612, $this->city_id( 'Portland, ME' ) );
		$this->assertSame( 25612, $this->city_id( 'Portland, Maine' ) );
		$this->assertSame( 1613, $this->city_id( 'Portland, Oregon' ) );
		$this->assertSame( 1613, $this->city_id( 'Portland OR' ) );
	}

	public function test_bare_ambiguous_name_keeps_the_slug_term(): void {
		$this->assertSame( 1613, $this->city_id( 'portland' ) );
		$this->assertSame( 1613, $this->city_id( 'Portland' ) );
		$this->assertSame( 1618, $this->city_id( 'Charleston' ) );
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
				'term_id'  => 1618,
				'name'     => 'Charleston',
				'slug'     => 'charleston',
				'term_ids' => array( 1618, 1619 ),
			),
			$city
		);
	}

	public function test_name_lookup_is_bounded(): void {
		( new WhereToPlayGraph() )->resolve_city( 'Portland, OR' );
		$query = $GLOBALS['ec_wtp_term_queries'][0];
		$this->assertSame( 'location', $query['taxonomy'] );
		$this->assertSame( 'Portland', $query['name'] );
		$this->assertGreaterThan( 0, $query['number'] );
	}

	private function service( WhereToPlayResolverGraph $graph, array &$cache ): WhereToPlayService {
		return new WhereToPlayService(
			array(
				'graph'         => $graph,
				'cache_get'     => static function ( string $key ) use ( &$cache ) {
					return $cache[ $key ] ?? false;
				},
				'cache_set'     => static function ( string $key, array $value, int $ttl ) use ( &$cache ): void {
					$cache[ $key ] = $value;
				},
				'limiter'       => static fn() => true,
				'tracker'       => static function (): void {},
				'local_support' => static fn() => array(),
				'venue_action'  => static fn( int $venue_id, array $fallback ) => $fallback,
				'now'           => static fn(): int => strtotime( '2030-06-01 00:00:00 UTC' ),
			)
		);
	}

	public function test_service_passes_the_city_label_and_keys_cache_on_the_term(): void {
		$graph = new WhereToPlayResolverGraph();
		$cache = array();
		$svc   = $this->service( $graph, $cache );

		$first = $svc->query(
			array(
				'artist' => 'susto',
				'city'   => ' Charleston, SC ',
			)
		);
		$this->assertIsArray( $first );
		$this->assertSame( 1618, $first['city']['term_id'] );
		$this->assertSame( 'Charleston, SC', $graph->city_inputs[0], 'The state survives to the resolver.' );
		$this->assertFalse( $first['cached'] );
		$this->assertArrayHasKey( WhereToPlayService::cache_key( 7, 1618, WhereToPlayService::DEFAULT_VENUES, WhereToPlayService::DEFAULT_ACTS ), $cache );

		$second = $svc->query(
			array(
				'artist' => 'susto',
				'city'   => 'charleston',
			)
		);
		$this->assertTrue( $second['cached'], 'Every spelling of one city shares one cache entry.' );

		$wv = $svc->query(
			array(
				'artist' => 'susto',
				'city'   => 'Charleston, WV',
			)
		);
		$this->assertSame( 25614, $wv['city']['term_id'] );
		$this->assertFalse( $wv['cached'] );
	}

	public function test_unknown_city_returns_clear_error(): void {
		$cache  = array();
		$result = $this->service( new WhereToPlayResolverGraph(), $cache )->query(
			array(
				'artist' => 'susto',
				'city'   => 'Atlantis, SC',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'where_to_play_unknown_city', $result->get_error_code() );
		$this->assertSame( 'We could not find that city on the calendar.', $result->get_error_message() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertSame( array(), $cache );
	}

	public function test_unknown_artist_returns_clear_error(): void {
		$cache  = array();
		$result = $this->service( new WhereToPlayResolverGraph(), $cache )->query(
			array(
				'artist' => 'nobody-at-all',
				'city'   => 'Charleston, SC',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'where_to_play_unknown_artist', $result->get_error_code() );
		$this->assertSame( 'We could not find that artist on the calendar.', $result->get_error_message() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertSame( array(), $cache );
	}
}

<?php
/**
 * Venue discovery location matching and Places pagination (Extra-Chill/extrachill#1997).
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile -- Test double lives beside its test.

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Abilities\VenueDiscoveryAbilities;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueDiscoveryAbilities.php';

/**
 * Discovery double with mocked Places HTTP, token, and venue taxonomy.
 */
class VenueDiscoveryPlacesDouble extends VenueDiscoveryAbilities {
	/** @var array<int, array> Queued Places responses ({status, body}); last one repeats. */
	public array $responses = array();

	/** @var array<int, array> Decoded request bodies sent to Places. */
	public array $requests = array();

	/** @var array<string, int> Known venue map. */
	public array $known = array();

	protected function postPlacesRequest( array $args ) {
		$this->requests[] = json_decode( (string) $args['body'], true );
		$index            = min( count( $this->requests ) - 1, count( $this->responses ) - 1 );

		return $this->responses[ $index ];
	}

	protected function accessToken() {
		return 'test-token';
	}

	protected function getExistingVenueNames(): array {
		return $this->known;
	}
}

class VenueDiscoveryPlacesTest extends TestCase {

	/**
	 * Build a Places result with address components.
	 *
	 * @param string $id         Place ID.
	 * @param string $name       Display name.
	 * @param array  $components List of [types[], longText, shortText].
	 */
	private function place( string $id, string $name, array $components ): array {
		return array(
			'id'                => $id,
			'displayName'       => array( 'text' => $name ),
			'addressComponents' => array_map(
				static fn( array $c ): array => array(
					'types'     => $c[0],
					'longText'  => $c[1],
					'shortText' => $c[2] ?? $c[1],
				),
				$components
			),
		);
	}

	private function london( string $id, string $name ): array {
		return $this->place(
			$id,
			$name,
			array(
				array( array( 'postal_town' ), 'London' ),
				array( array( 'administrative_area_level_2', 'political' ), 'Greater London' ),
				array( array( 'administrative_area_level_1', 'political' ), 'England' ),
				array( array( 'country', 'political' ), 'United Kingdom', 'GB' ),
			)
		);
	}

	private function nyc( string $id, string $name, string $borough ): array {
		return $this->place(
			$id,
			$name,
			array(
				array( array( 'sublocality_level_1', 'sublocality', 'political' ), $borough ),
				array( array( 'locality', 'political' ), 'New York' ),
				array( array( 'administrative_area_level_1', 'political' ), 'New York', 'NY' ),
				array( array( 'country', 'political' ), 'United States', 'US' ),
			)
		);
	}

	private function manchester( string $id, string $name, bool $uk = true ): array {
		return $uk
			? $this->place(
				$id,
				$name,
				array(
					array( array( 'locality', 'political' ), 'Manchester' ),
					array( array( 'postal_town' ), 'Manchester' ),
					array( array( 'administrative_area_level_1', 'political' ), 'England' ),
					array( array( 'country', 'political' ), 'United Kingdom', 'GB' ),
				)
			)
			: $this->place(
				$id,
				$name,
				array(
					array( array( 'locality', 'political' ), 'Manchester' ),
					array( array( 'administrative_area_level_1', 'political' ), 'New Hampshire', 'NH' ),
					array( array( 'country', 'political' ), 'United States', 'US' ),
				)
			);
	}

	private function ok( array $places, string $next = '' ): array {
		$body = array( 'places' => $places );
		if ( '' !== $next ) {
			$body['nextPageToken'] = $next;
		}

		return array(
			'status' => 200,
			'body'   => $body,
		);
	}

	private function input( string $city ): array {
		return array(
			'city'         => $city,
			'max_requests' => 1,
		);
	}

	private function names( array $result ): array {
		return array_column( $result['venues'], 'name' );
	}

	public function test_london_united_kingdom_accepts_england_results(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			$this->ok(
				array(
					$this->london( 'a', 'The Windmill Brixton' ),
					$this->london( 'b', 'Cafe OTO' ),
				)
			),
		);

		$result = $ability->executeDiscoverVenues(
			array(
				'city'         => 'London, United Kingdom',
				'max_requests' => 1,
			)
		);

		$this->assertSame( 2, $result['total_found'] );
		$this->assertSame( array( 'The Windmill Brixton', 'Cafe OTO' ), $this->names( $result ) );
		$this->assertSame( 'London', $result['venues'][0]['city'] );
		$this->assertSame( 'England', $result['venues'][0]['state'] );

		foreach ( array( 'London, UK', 'London, England', 'London, GB', 'London, England, United Kingdom', 'London' ) as $requested ) {
			$ability->requests = array();
			$this->assertSame( 2, $ability->executeDiscoverVenues( $this->input( $requested ) )['total_found'], $requested );
		}
	}

	public function test_brooklyn_matches_new_york_sublocality_and_rejects_other_boroughs(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			$this->ok(
				array(
					$this->nyc( 'a', 'Union Pool', 'Brooklyn' ),
					$this->nyc( 'b', 'Mercury Lounge', 'Manhattan' ),
					$this->nyc( 'c', 'Trans-Pecos', 'Queens' ),
				)
			),
		);

		$result = $ability->executeDiscoverVenues(
			array(
				'city'         => 'Brooklyn, NY',
				'max_requests' => 1,
			)
		);

		$this->assertSame( array( 'Union Pool' ), $this->names( $result ) );
		$this->assertSame( 'Brooklyn', $result['venues'][0]['sublocality'] );

		$ability->requests = array();
		$nyc               = $ability->executeDiscoverVenues(
			array(
				'city'         => 'New York, NY',
				'max_requests' => 1,
			)
		);
		$this->assertSame( 3, $nyc['total_found'] );
	}

	public function test_manchester_matches_by_country_and_rejects_the_wrong_manchester(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			$this->ok(
				array(
					$this->manchester( 'a', 'YES' ),
					$this->manchester( 'b', 'Jewel Music Venue', false ),
				)
			),
		);

		$uk = $ability->executeDiscoverVenues( $this->input( 'Manchester, United Kingdom' ) );
		$this->assertSame( array( 'YES' ), $this->names( $uk ) );

		$nh = $ability->executeDiscoverVenues( $this->input( 'Manchester, NH' ) );
		$this->assertSame( array( 'Jewel Music Venue' ), $this->names( $nh ) );
	}

	public function test_wrong_city_is_still_rejected(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			$this->ok(
				array(
					$this->london( 'a', 'The Lexington' ),
					$this->manchester( 'b', 'Band on the Wall' ),
					$this->nyc( 'c', 'Baby\'s All Right', 'Brooklyn' ),
				)
			),
		);

		$result = $ability->executeDiscoverVenues( $this->input( 'London, United Kingdom' ) );
		$this->assertSame( array( 'The Lexington' ), $this->names( $result ) );

		$canada = $ability->executeDiscoverVenues( $this->input( 'London, Canada' ) );
		$this->assertSame( 0, $canada['total_found'] );
	}

	public function test_pagination_follows_next_page_token_and_stops_at_budget(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			$this->ok( array( $this->london( 'p1', 'One' ) ), 'token-1' ),
			$this->ok( array( $this->london( 'p2', 'Two' ), $this->london( 'p1', 'One' ) ), 'token-2' ),
			$this->ok( array( $this->london( 'p3', 'Three' ) ), 'token-3' ),
			$this->ok( array( $this->london( 'p4', 'Four' ) ), 'token-4' ),
		);

		$result = $ability->executeDiscoverVenues(
			array(
				'city'         => 'London, United Kingdom',
				'max_requests' => 2,
			)
		);

		$this->assertCount( 2, $ability->requests );
		$this->assertSame( 2, $result['requests'] );
		$this->assertArrayNotHasKey( 'pageToken', $ability->requests[0] );
		$this->assertSame( 'token-1', $ability->requests[1]['pageToken'] );
		$this->assertSame( 20, $ability->requests[0]['pageSize'] );
		$this->assertSame( array( 'One', 'Two' ), $this->names( $result ), 'Duplicate place IDs are collapsed.' );
	}

	public function test_query_variants_run_after_a_query_exhausts_its_pages(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			$this->ok( array( $this->london( 'p1', 'One' ) ) ),
			$this->ok( array( $this->london( 'p1', 'One' ), $this->london( 'p2', 'Two' ) ) ),
			$this->ok( array( $this->london( 'p3', 'Three' ) ) ),
		);

		$result = $ability->executeDiscoverVenues(
			array(
				'city'         => 'London, United Kingdom',
				'max_requests' => 3,
			)
		);

		$queries = array_column( $ability->requests, 'textQuery' );
		$this->assertSame(
			array(
				'music venues in London, United Kingdom',
				'live music venue in London, United Kingdom',
				'live music bar in London, United Kingdom',
			),
			$queries
		);
		$this->assertSame( $queries, $result['queries'] );
		$this->assertSame( array( 'One', 'Two', 'Three' ), $this->names( $result ) );
	}

	public function test_custom_query_runs_alone_with_pagination_for_expansion(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			$this->ok( array( $this->london( 'p1', 'One' ) ), 'next' ),
			$this->ok( array( $this->london( 'p2', 'Two' ) ), 'next' ),
			$this->ok( array( $this->london( 'p3', 'Three' ) ), 'next' ),
		);

		$result = $ability->executeDiscoverVenues(
			array(
				'city'          => 'London',
				'query'         => 'music venues in London, United Kingdom',
				'include_known' => true,
			)
		);

		$this->assertCount( 3, $ability->requests, 'Places serves at most three pages per query.' );
		$this->assertSame( array( 'music venues in London, United Kingdom' ), array_values( array_unique( array_column( $ability->requests, 'textQuery' ) ) ) );
		$this->assertSame( 'music venues in London, United Kingdom', $result['query'] );
		$this->assertSame( 3, $result['total_found'] );
	}

	public function test_first_request_failure_is_returned_as_error(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			array(
				'status' => 403,
				'body'   => array( 'error' => array( 'message' => 'Denied' ) ),
			),
		);

		$result = $ability->executeDiscoverVenues( array( 'city' => 'London' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'Denied', $result->get_error_message() );
	}
}

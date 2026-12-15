<?php
/**
 * Venue discovery location matching and Places pagination (Extra-Chill/extrachill#1997).
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile -- Test double lives beside its test.

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Abilities\VenueDiscoveryAbilities;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Core\VenueExpansionRunner;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueDiscoveryAbilities.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/VenueExpansionRunner.php';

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

	public ?object $web_search = null;

	protected function getWebSearchAbility(): ?object {
		return $this->web_search;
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

	public function test_small_room_preset_expands_to_default_plus_small_room_queries(): void {
		$queries = VenueDiscoveryAbilities::discoveryQueries( 'Austin, TX', 'music venues in Austin, TX', VenueDiscoveryAbilities::PRESET_SMALL_ROOM );

		$this->assertSame(
			array(
				'music venues in Austin, TX',
				'live music bar in Austin, TX',
				'dive bar live music in Austin, TX',
				'small concert venue in Austin, TX',
				'listening room in Austin, TX',
			),
			$queries
		);
		$this->assertSame( array( 'music venues in Austin, TX' ), VenueDiscoveryAbilities::discoveryQueries( 'Austin, TX', 'music venues in Austin, TX' ), 'No preset keeps the single query.' );
		$this->assertSame( 15, VenueDiscoveryAbilities::requestBudgetForQueries( count( $queries ) ) );
		$this->assertSame( 30, VenueDiscoveryAbilities::requestBudgetForQueries( 50 ), 'Budget is capped at the hard ceiling.' );
	}

	public function test_small_room_preset_without_query_keeps_every_default_variant(): void {
		$default = VenueDiscoveryAbilities::discoveryQueries( 'Austin, TX' );
		$preset  = VenueDiscoveryAbilities::discoveryQueries( 'Austin, TX', '', VenueDiscoveryAbilities::PRESET_SMALL_ROOM );

		$this->assertSame( $default, array_slice( $preset, 0, count( $default ) ), 'Preset is purely additive.' );
		$this->assertContains( 'listening room in Austin, TX', $preset );
		$this->assertSame( count( $preset ), count( array_unique( $preset ) ), 'Overlapping terms collapse ("live music bar").' );
	}

	public function test_small_room_preset_merges_and_dedupes_results_by_place_id(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array(
			// Pass one: first page of each query.
			$this->ok( array( $this->london( 'arena', 'The O2 Arena' ), $this->london( 'big', 'Roundhouse' ) ), 'more' ),
			$this->ok( array( $this->london( 'big', 'Roundhouse' ), $this->london( 'pub', 'The Old Blue Last' ) ) ),
			$this->ok( array( $this->london( 'pub', 'The Old Blue Last' ), $this->london( 'dive', 'The Windmill' ) ) ),
			$this->ok( array( $this->london( 'small', 'The Lexington' ) ) ),
			$this->ok( array( $this->london( 'listen', 'Cafe OTO' ), $this->london( 'arena', 'The O2 Arena' ) ) ),
			// Pass two: only the first query still has a page.
			$this->ok( array( $this->london( 'deep', 'Electric Ballroom' ) ) ),
		);

		$result = $ability->executeDiscoverVenues(
			array(
				'city'          => 'London',
				'query'         => 'music venues in London, United Kingdom',
				'location'      => 'London, United Kingdom',
				'preset'        => 'small-room',
				'include_known' => true,
			)
		);

		$this->assertSame(
			array(
				'music venues in London, United Kingdom',
				'live music bar in London, United Kingdom',
				'dive bar live music in London, United Kingdom',
				'small concert venue in London, United Kingdom',
				'listening room in London, United Kingdom',
				'music venues in London, United Kingdom',
			),
			array_column( $ability->requests, 'textQuery' ),
			'Every preset query gets a first page before deeper pages.'
		);
		$this->assertSame( 'more', $ability->requests[5]['pageToken'] );
		$this->assertSame( 6, $result['requests'] );
		$this->assertSame( 'small-room', $result['preset'] );
		$this->assertSame(
			array( 'The O2 Arena', 'Roundhouse', 'The Old Blue Last', 'The Windmill', 'The Lexington', 'Cafe OTO', 'Electric Ballroom' ),
			$this->names( $result ),
			'Default results are kept (arenas included) and duplicates collapse by place ID.'
		);
		$this->assertSame( 7, $result['total_found'] );
	}

	public function test_preset_budget_still_gives_each_query_a_first_page(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array( $this->ok( array( $this->london( 'p1', 'One' ) ), 'next' ) );

		$result = $ability->executeDiscoverVenues(
			array(
				'city'         => 'London',
				'query'        => 'music venues in London',
				'preset'       => 'small-room',
				'max_requests' => 5,
			)
		);

		$this->assertCount( 5, array_unique( array_column( $ability->requests, 'textQuery' ) ) );
		$this->assertSame( 5, $result['requests'] );
	}

	private function webSearch( array $rows ): object {
		return new class( $rows ) {
			public array $inputs = array();

			public function __construct( private array $rows ) {}

			public function execute( array $input ): array {
				$this->inputs[] = $input;
				return array( 'success' => true, 'results' => $this->rows );
			}
		};
	}

	private function southCarolinaPlace( string $id, string $name, float $latitude = 34.2, string $city = 'Florence', string $type = 'establishment' ): array {
		return $this->place( $id, $name, array( array( array( 'locality' ), $city ), array( array( 'administrative_area_level_1' ), 'South Carolina', 'SC' ) ) ) + array(
			'types'            => array( $type ),
			'location'         => array( 'latitude' => $latitude, 'longitude' => -79.78 ),
			'formattedAddress' => "100 Main Street, {$city}, SC",
			'websiteUri'       => 'https://example.org/?utm_source=places',
		);
	}

	public function test_web_titles_and_snippets_resolve_merge_and_dedupe_by_place_id(): void {
		$ability             = new VenueDiscoveryPlacesDouble();
		$ability->web_search = $this->webSearch(
			array(
				array( 'title' => 'Apple Annie&#039;s | Florence', 'snippet' => 'Catch live music at Wild Heart Brewing every Friday.' ),
				array( 'title' => 'The Civic Auditorium' ),
				array( 'title' => 'Missing Venue' ),
				array( 'title' => 'Distant Tavern' ),
			)
		);
		$ability->responses = array(
			$this->ok( array( $this->southCarolinaPlace( 'base', 'Civic Auditorium' ), $this->southCarolinaPlace( 'second', 'Second Auditorium' ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'city', 'Florence', type: 'locality' ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'bar', "Apple Annie's" ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'base', 'The Civic Auditorium' ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'unrelated', 'Another Venue' ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'far', 'Distant Tavern', 35.0 ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'brewery', 'Wild Heart Brewing', 34.3, 'Hartsville' ) ) ),
		);

		$result = $ability->executeDiscoverVenues( array( 'city' => 'Florence, SC', 'query' => 'music venues', 'preset' => 'small-town', 'radius' => 10 ) );

		$this->assertSame( array( "Apple Annie's", 'The Civic Auditorium', 'Wild Heart Brewing', 'Second Auditorium' ), $this->names( $result ) );
		$this->assertSame( 'Hartsville', $result['venues'][2]['city'] );
		$this->assertSame( '100 Main Street, Hartsville, SC', $result['venues'][2]['address'] );
		$this->assertSame( 'https://example.org', $result['venues'][0]['website'] );
		$this->assertSame( 7, $result['requests'] );
		$this->assertSame( 3, $result['web_search_requests'] );
		$this->assertSame( 'live music in Florence, SC', $ability->web_search->inputs[0]['query'] );
		$this->assertSame( "Apple Annie's, Florence, SC", $ability->requests[2]['textQuery'] );
	}

	public function test_rock_hill_web_leads_are_cleaned_before_places_resolution(): void {
		$ability             = new VenueDiscoveryPlacesDouble();
		$ability->web_search = $this->webSearch(
			array(
				array( 'title' => 'Concerts & Events in Rock Hill, SC' ),
				array( 'title' => 'York County Events Calendar - Visit York County' ),
				array( 'title' => 'Rock Hill nightlife: Sweat It Fest in Rock Hill', 'snippet' => 'Visit Rock Hill or catch music at the Pour Market in Rock Hill.' ),
				array( 'title' => 'Born Local at Lake Wylie Brewing' ),
				array( 'title' => 'The Pour Market Rock Hill, SC Cold Beer…' ),
			)
		);
		$pour_market         = 'The Pour Market - American Gastropub & Southern Cuisine';
		$lake_wylie          = 'Lake Wylie Brewing Co.- ROCK HILL';
		$ability->responses  = array(
			$this->ok( array() ),
			$this->ok( array( $this->southCarolinaPlace( 'city', 'Rock Hill', city: 'Rock Hill', type: 'locality' ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'pour', $pour_market, city: 'Rock Hill' ) ) ),
			$this->ok( array( $this->southCarolinaPlace( 'lake', $lake_wylie, city: 'Rock Hill' ) ) ),
		);

		$result = $ability->executeDiscoverVenues( array( 'city' => 'Rock Hill, SC', 'query' => 'music venues', 'preset' => 'small-town' ) );

		$this->assertSame( array( $pour_market, $lake_wylie ), $this->names( $result ) );
		$this->assertSame( array( 'music venues in Rock Hill, SC', 'Rock Hill, SC', 'The Pour Market, Rock Hill, SC', 'Lake Wylie Brewing, Rock Hill, SC' ), array_column( $ability->requests, 'textQuery' ) );
		$this->assertSame( 4, $result['requests'] );
	}

	public function test_web_token_matching_requires_a_nearby_establishment_and_full_shorter_name(): void {
		$ability             = new VenueDiscoveryPlacesDouble();
		$ability->web_search = $this->webSearch( array( array( 'title' => 'Wild Heart Brewing SC' ) ) );
		$ability->responses  = array(
			$this->ok( array() ),
			$this->ok( array( $this->southCarolinaPlace( 'city', 'Florence', type: 'locality' ) ) ),
			$this->ok(
				array(
					$this->southCarolinaPlace( 'locality', 'Wild Heart Brewing', type: 'locality' ),
					$this->southCarolinaPlace( 'far', 'Wild Heart Brewing', 35.0 ),
					$this->southCarolinaPlace( 'partial', 'Wild Heart Tavern' ),
					$this->southCarolinaPlace( 'match', 'Brewing at Wild Heart' ),
				)
			),
		);

		$result = $ability->executeDiscoverVenues( array( 'city' => 'Florence, SC', 'query' => 'music venues', 'preset' => 'small-town', 'radius' => 10 ) );

		$this->assertSame( array( 'Brewing at Wild Heart' ), $this->names( $result ) );
		$this->assertSame( 'Wild Heart Brewing, Florence, SC', $ability->requests[2]['textQuery'] );
	}

	public function test_small_town_web_leads_reach_qualification_under_city_cap(): void {
		$discovery = new VenueDiscoveryPlacesDouble();
		$base      = array();
		foreach ( range( 1, 40 ) as $i ) {
			$base[] = array( 'websiteUri' => "https://places-{$i}.test" ) + $this->southCarolinaPlace( "places-{$i}", "Places Venue {$i}" );
		}
		$discovery->responses = array(
			$this->ok( array_slice( $base, 0, 20 ), 'next' ),
			$this->ok( array_slice( $base, 20 ) ),
			$this->ok( array( $this->southCarolinaPlace( 'city', 'Florence', type: 'locality' ) ) ),
		);
		$web_rows  = array();
		$web_names = array();
		foreach ( range( 'A', 'D' ) as $letter ) {
			$web_rows[] = array( 'title' => "Tavern {$letter}", 'snippet' => "Music at Bar {$letter} on Friday." );
		}
		foreach ( array( 'Tavern', 'Bar' ) as $type ) {
			foreach ( range( 'A', 'D' ) as $letter ) {
				$name                   = "{$type} {$letter}";
				$web_names[]            = $name;
				$slug                   = strtolower( "{$type}-{$letter}" );
				$discovery->responses[] = $this->ok( array( array( 'websiteUri' => "https://{$slug}.test" ) + $this->southCarolinaPlace( $slug, $name ) ) );
			}
		}
		$discovery->web_search = $this->webSearch( $web_rows );
		$callbacks             = array(
			'extrachill/add-city'        => static fn(): array => array( 'pipeline_id' => 9 ),
			'extrachill/discover-venues' => \Closure::fromCallable( array( $discovery, 'executeDiscoverVenues' ) ),
			'extrachill/qualify-venue'   => static fn( array $input ): array => array(
				'verdict'    => QualifyVerdict::QUALIFIED_STRUCTURED,
				'events_url' => $input['url'] . '/events',
			),
			'extrachill/add-venue'       => static fn(): array => array( 'flow_id' => 42 ),
		);
		$runner                = new VenueExpansionRunner(
			static function ( string $name ) use ( $callbacks ) {
				return new class( $callbacks[ $name ] ) {
					public function __construct( private \Closure $callback ) {}

					public function execute( array $input ): array|\WP_Error {
						return ( $this->callback )( $input );
					}
				};
			},
			static fn(): ?array => null,
			static fn(): ?array => null
		);
		$report                = $runner->runCity( array( 'city' => 'Florence, SC', 'preset' => 'small-town', 'max_venues' => 15 ) );

		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( 3, $report['rate']['web_search_requests'] );
		$this->assertSame( 15, $report['counts']['qualified'] );
		$this->assertSame( 15, $report['rate']['qualification_used'] );
		$this->assertSame( $web_names, array_slice( array_column( $report['venues'], 'name' ), 0, 8 ) );
	}

	public function test_small_town_quota_error_warns_in_city_report_and_preserves_places(): void {
		$discovery             = new VenueDiscoveryPlacesDouble();
		$discovery->responses  = array( $this->ok( array( $this->southCarolinaPlace( 'base', 'Places Venue' ) ) ) );
		$discovery->web_search = $this->webSearchResponses(
			new \WP_Error( 'web_search_quota_exceeded', 'Credits exhausted.', array( 'status' => 502, 'upstream_status' => 402 ) )
		);
		$runner                = new VenueExpansionRunner(
			static function ( string $name ) use ( $discovery ) {
				return new class( $name, $discovery ) {
					public function __construct( private string $name, private VenueDiscoveryPlacesDouble $discovery ) {}

					public function execute( array $input ): array|\WP_Error {
						return match ( $this->name ) {
							'extrachill/add-city'        => array( 'pipeline_id' => 9 ),
							'extrachill/discover-venues' => $this->discovery->executeDiscoverVenues( $input ),
							default                     => throw new \LogicException( 'Unexpected ability call.' ),
						};
					}
				};
			},
			static fn(): ?array => null,
			static fn(): ?array => null
		);
		$report                = $runner->runCity( array( 'city' => 'Florence, SC', 'preset' => 'small-town', 'qualification_budget' => 0 ) );

		$this->assertCount( 1, $discovery->web_search->inputs );
		$this->assertSame( 1, $report['rate']['web_search_requests'] );
		$this->assertSame( array( array( 'code' => 'web_search_quota_exceeded', 'message' => 'Credits exhausted.', 'upstream_status' => 402 ) ), $report['web_search_errors'] );
		$this->assertSame( array( 'web_search_unavailable' ), $report['warnings'] );
		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( array( 'Places Venue' ), array_column( $report['venues'], 'name' ) );
	}

	public function test_small_town_web_search_stops_on_legacy_quota_and_non_retryable_errors(): void {
		foreach ( array( 'Exceeded your credits limit.', 'Provider returned status 402.', 'Provider refused the request.' ) as $index => $message ) {
			$discovery             = new VenueDiscoveryPlacesDouble();
			$discovery->responses  = array( $this->ok( array() ) );
			$data                  = 2 === $index ? array( 'retryable' => false ) : array( 'status' => 502 );
			$discovery->web_search = $this->webSearchResponses( new \WP_Error( 'web_search_failed', $message, $data ) );
			$result                = $discovery->executeDiscoverVenues( array( 'city' => 'Florence, SC', 'preset' => 'small-town' ) );

			$this->assertSame( 1, $result['web_search_requests'] );
			$this->assertSame( array( array( 'code' => 'web_search_failed', 'message' => $message ) ), $result['web_search_errors'] );
			$this->assertTrue( $result['web_search_unavailable'] );
		}
	}

	public function test_small_town_web_search_deduplicates_retryable_errors_and_can_recover(): void {
		$discovery             = new VenueDiscoveryPlacesDouble();
		$discovery->responses  = array( $this->ok( array() ) );
		$discovery->web_search = $this->webSearchResponses(
			new \WP_Error( 'web_search_failed', 'First failure.', array( 'upstream_status' => 503 ) ),
			new \WP_Error( 'web_search_failed', 'Another failure.' ),
			array( 'results' => array() )
		);
		$result                = $discovery->executeDiscoverVenues( array( 'city' => 'Florence, SC', 'preset' => 'small-town' ) );

		$this->assertSame( 3, $result['web_search_requests'] );
		$this->assertSame( array( array( 'code' => 'web_search_failed', 'message' => 'First failure.', 'upstream_status' => 503 ) ), $result['web_search_errors'] );
		$this->assertFalse( $result['web_search_unavailable'], 'A successful empty response is not a provider failure.' );
	}

	private function webSearchResponses( array|\WP_Error ...$responses ): object {
		return new class( $responses ) {
			public array $inputs = array();

			public function __construct( private array $responses ) {}

			public function execute( array $input ): array|\WP_Error {
				$this->inputs[] = $input;
				return $this->responses[ count( $this->inputs ) - 1 ];
			}
		};
	}

	public function test_web_and_places_budgets_bound_searches_and_resolution(): void {
		$ability             = new VenueDiscoveryPlacesDouble();
		$ability->web_search = $this->webSearch( array( array( 'title' => 'Apple Annie\'s' ), array( 'title' => 'Wild Heart Brewing' ) ) );
		$ability->responses  = array(
			$this->ok( array() ),
			$this->ok( array( $this->southCarolinaPlace( 'city', 'Florence', type: 'locality' ) ) ),
			$this->ok( array(), 'never-page-web-leads' ),
		);
		$input               = array( 'city' => 'Florence, SC', 'query' => 'music venues', 'preset' => 'small-town' );
		$result              = $ability->executeDiscoverVenues( $input + array( 'max_requests' => 3 ) );

		$this->assertCount( 3, $ability->web_search->inputs );
		$this->assertSame( 5, $ability->web_search->inputs[0]['num_results'] );
		$this->assertCount( 3, $ability->requests );
		$this->assertSame( 3, $result['requests'] );
		$this->assertSame( array(), $result['venues'] );

		$ability->requests           = array();
		$ability->web_search->inputs = array();
		$result                      = $ability->executeDiscoverVenues( $input + array( 'max_requests' => 2 ) );
		$this->assertSame( 1, $result['requests'] );
		$this->assertSame( array(), $ability->web_search->inputs, 'Do not query the web without room for both center and resolution lookups.' );
		$this->assertFalse( $result['web_search_unavailable'] );
	}

	public function test_web_resolution_has_its_own_lookup_ceiling(): void {
		$ability             = new VenueDiscoveryPlacesDouble();
		$ability->web_search = $this->webSearch(
			array_map(
				static fn( string $letter ): array => array( 'title' => "Tavern {$letter}", 'snippet' => "Music at Bar {$letter} on Friday." ),
				range( 'A', 'E' )
			)
		);
		$ability->responses  = array(
			$this->ok( array() ),
			$this->ok( array( $this->southCarolinaPlace( 'city', 'Florence', type: 'locality' ) ) ),
			$this->ok( array() ),
		);

		$result = $ability->executeDiscoverVenues( array( 'city' => 'Florence, SC', 'query' => 'music venues', 'preset' => 'small-town', 'max_requests' => 100 ) );
		$this->assertCount( 10, $ability->requests, 'One base request, one center lookup and at most eight lead lookups.' );
		$this->assertSame(
			array( 'Tavern A', 'Tavern B', 'Tavern C', 'Tavern D', 'Tavern E', 'Bar A', 'Bar B', 'Bar C' ),
			array_map( static fn( string $query ): string => explode( ',', $query, 2 )[0], array_slice( array_column( $ability->requests, 'textQuery' ), 2 ) )
		);
		$this->assertSame( 10, $result['requests'] );
		$this->assertCount( 3, $ability->web_search->inputs );
	}

	public function test_web_discovery_is_opt_in_and_unavailable_ability_keeps_base_results(): void {
		$ability             = new VenueDiscoveryPlacesDouble();
		$ability->responses  = array( $this->ok( array( $this->southCarolinaPlace( 'base', 'Civic Auditorium' ) ) ) );
		$ability->web_search = $this->webSearch( array( array( 'title' => 'Apple Annie\'s' ) ) );
		$input               = array( 'city' => 'Florence, SC', 'query' => 'music venues' );
		$default             = $ability->executeDiscoverVenues( $input );
		$this->assertSame( array(), $ability->web_search->inputs );

		$ability->web_search = null;
		$result              = $ability->executeDiscoverVenues( $input + array( 'preset' => 'small-town' ) );
		$this->assertSame( $default['venues'], $result['venues'] );
		$this->assertSame( 1, $result['requests'] );
		$this->assertSame( 0, $result['web_search_requests'] );
		$this->assertSame( array( 'web_search_ability_unavailable' ), array_column( $result['web_search_errors'], 'code' ) );
		$this->assertTrue( $result['web_search_unavailable'] );
	}

	public function test_unknown_preset_is_rejected(): void {
		$ability            = new VenueDiscoveryPlacesDouble();
		$ability->responses = array( $this->ok( array() ) );

		$result = $ability->executeDiscoverVenues(
			array(
				'city'   => 'London',
				'preset' => 'arena-only',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_preset', $result->get_error_code() );
		$this->assertSame( array(), $ability->requests );
	}

	public function test_room_size_signal_is_informational_and_never_filters(): void {
		$this->assertSame( 'large', VenueDiscoveryAbilities::roomSizeSignal( 'Bridgestone Arena', array() ) );
		$this->assertSame( 'large', VenueDiscoveryAbilities::roomSizeSignal( 'Ascend', array( 'amphitheatre', 'point_of_interest' ) ) );
		$this->assertSame( 'small', VenueDiscoveryAbilities::roomSizeSignal( 'The Basement East', array() ) );
		$this->assertSame( 'small', VenueDiscoveryAbilities::roomSizeSignal( 'Exit/In', array( 'night_club' ) ) );
		$this->assertSame( 'large', VenueDiscoveryAbilities::roomSizeSignal( 'Ryman Auditorium', array() ) );
		$this->assertSame( 'small', VenueDiscoveryAbilities::roomSizeSignal( 'Mercy Lounge', array() ) );
		$this->assertSame( 'unknown', VenueDiscoveryAbilities::roomSizeSignal( 'Brooklyn Steel', array( 'event_venue' ) ) );

		$ability            = new VenueDiscoveryPlacesDouble();
		$arena              = $this->london( 'a', 'The O2 Arena' );
		$arena['types']     = array( 'stadium' );
		$pub                = $this->london( 'b', 'The Old Blue Last' );
		$pub['types']       = array( 'bar' );
		$ability->responses = array( $this->ok( array( $arena, $pub, $this->london( 'c', 'Roundhouse' ) ) ) );

		$result = $ability->executeDiscoverVenues( $this->input( 'London' ) );

		$this->assertSame( array( 'large', 'small', 'unknown' ), array_column( $result['venues'], 'room_size' ) );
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

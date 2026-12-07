<?php
/**
 * Market demand attribution tests.
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Abilities;

// Isolated namespaced doubles avoid changing shared WordPress test helpers.
// phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile

/** Return the hierarchy used by the attribution fixture. */
function get_terms( $args ) {
	return $GLOBALS['market_test_terms'];
}

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/MarketReportAbilities.php';

/** Verifies bulk attribution, breakdowns, and combined scoring. */
final class MarketReportAbilitiesTest extends \BookingTestCase {
	/** Invoke a pure report helper without registering WordPress hooks. */
	private function invoke( string $name, ...$args ) {
		$class  = new \ReflectionClass( MarketReportAbilities::class );
		$method = $class->getMethod( $name );
		$method->setAccessible( true );
		return $method->invokeArgs( $class->newInstanceWithoutConstructor(), $args );
	}

	/** Child and directly assigned city terms must not double count an event. */
	public function test_bulk_slug_rollup_and_event_only_demand(): void {
		$GLOBALS['market_test_terms'] = array(
			(object) array(
				'term_id' => 1,
				'parent'  => 0,
				'slug'    => 'ohio',
			),
			(object) array(
				'term_id' => 2,
				'parent'  => 1,
				'slug'    => 'columbus',
			),
			(object) array(
				'term_id' => 3,
				'parent'  => 2,
				'slug'    => 'downtown',
			),
		);
		$previous                     = $GLOBALS['wpdb'] ?? null;
		$db                           = new class() {
			public $posts              = 'wp_posts';
			public $term_relationships = 'wp_term_relationships';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $queries            = 0;
			public $slugs              = array();
			public function prepare( $sql, ...$slugs ) {
				$this->slugs = $slugs;
				return $sql;
			}
			public function get_results( $sql ) {
				++$this->queries;
				return array(
					(object) array(
						'post_name' => 'live-show',
						'term_id'   => 3,
					),
					(object) array(
						'post_name' => 'live-show',
						'term_id'   => 2,
					),
				);
			}
		};
		$GLOBALS['wpdb']              = $db;
		try {
			$row     = array(
				'path'        => '/events/live-show/',
				'clicks'      => 114,
				'impressions' => 4906,
				'position'    => 8,
			);
			$markets = $this->invoke( 'getEventMarkets', array( $row, $row, array( 'path' => '/events/missing/' ) ), array( $GLOBALS['market_test_terms'][1] ) );
			$this->assertSame( 1, $db->queries );
			$this->assertSame( array( 'live-show', 'missing' ), $db->slugs );
			$this->assertSame( array( 'live-show' => array( 'columbus' => true ) ), $markets );
			$data = $this->invoke(
				'aggregateDemand',
				array(
					'archive' => array(),
					'events'  => array(
						$row,
						array(
							'path'        => '/events/missing/',
							'impressions' => 999,
						),
					),
				),
				$markets,
				true
			);
			$this->assertSame( 4906, $data['columbus']['impressions'] );
			$this->assertSame( 114, $data['columbus']['events']['clicks'] );
			$this->assertSame( 0, $data['columbus']['archive']['impressions'] );
		} finally {
			$GLOBALS['wpdb'] = $previous;
			unset( $GLOBALS['market_test_terms'] );
		}
	}

	/** Both sources contribute to totals and impression-weighted positions. */
	public function test_archive_and_events_combine_for_search_traffic_and_score(): void {
		$markets = array( 'show' => array( 'columbus' => true ) );
		$rows    = array(
			'archive' => array(
				array(
					'path'            => '/location/columbus/',
					'clicks'          => 2,
					'impressions'     => 100,
					'position'        => 10,
					'sessions'        => 3,
					'screenPageViews' => 4,
				),
			),
			'events'  => array(
				array(
					'path'            => '/events/show/',
					'clicks'          => 8,
					'impressions'     => 300,
					'position'        => 2,
					'sessions'        => 7,
					'screenPageViews' => 9,
				),
			),
		);
		$gsc     = $this->invoke( 'aggregateDemand', $rows, $markets, true )['columbus'];
		$ga      = $this->invoke( 'aggregateDemand', $rows, $markets, false )['columbus'];
		$this->assertSame( 400, $gsc['impressions'] );
		$this->assertSame( 10, $gsc['clicks'] );
		$this->assertSame( 4.0, $gsc['position'] );
		$this->assertSame( 300, $gsc['events']['impressions'] );
		$this->assertSame( 100, $gsc['archive']['impressions'] );
		$this->assertSame( 10, $ga['sessions'] );
		$this->assertSame( 13, $ga['pageviews'] );
		$this->assertSame( 7, $ga['events']['sessions'] );
		$this->assertSame( 1255.0, $this->invoke( 'calculateOpportunityScore', 10, 0, array( 'venue_scrapers' => 1 ), $ga, $gsc ) );
	}

	/** Empty regional parents are excluded, but empty leaf cities remain. */
	public function test_excludes_zero_event_regions_even_with_slug_filter(): void {
		$GLOBALS['market_test_terms'] = array(
			(object) array( 'term_id' => 1, 'parent' => 0, 'slug' => 'world', 'count' => 0 ),
			(object) array( 'term_id' => 2, 'parent' => 1, 'slug' => 'usa', 'count' => 0 ),
			(object) array( 'term_id' => 3, 'parent' => 2, 'slug' => 'california', 'count' => 0 ),
			(object) array( 'term_id' => 4, 'parent' => 3, 'slug' => 'los-angeles', 'count' => 10 ),
			(object) array( 'term_id' => 5, 'parent' => 3, 'slug' => 'empty-city', 'count' => 0 ),
		);
		try {
			$this->assertSame( array( 'los-angeles', 'empty-city' ), array_values( array_map( fn( $t ) => $t->slug, $this->invoke( 'getLocations', null ) ) ) );
			$this->assertSame( array(), $this->invoke( 'getLocations', 'california' ) );
		} finally {
			unset( $GLOBALS['market_test_terms'] );
		}
	}

	/** Failed sub-calls expose coverage and unknown metrics, not zeroes. */
	public function test_failed_request_is_unavailable(): void {
		$ability = new class() {
			public function get_input_schema() {
				return array( 'properties' => array( 'limit' => array( 'maximum' => 500 ) ) );
			}
			public function execute( $args ) {
				return '/location/' === $args['page_filter']
					? new \WP_Error( 'ga_failed', 'GA unavailable.' )
					: array( 'success' => true, 'results' => array() );
			}
		};
		$GLOBALS['ec_test_ability_resolver'] = static fn() => $ability;
		$rows = $this->invoke( 'getDemandRows', 28, false );
		$this->assertSame( 'unavailable', $rows['coverage']['archive']['status'] );
		$this->assertSame( 'GA unavailable.', $rows['coverage']['archive']['message'] );
		$this->assertSame( 'available', $rows['coverage']['events']['status'] );
		$data = $this->invoke( 'applyCoverage', $this->invoke( 'emptyDemand', false ), $rows['coverage'] );
		$this->assertNull( $data['sessions'] );
		$this->assertNull( $data['archive']['sessions'] );
		$this->assertSame( 0, $data['events']['sessions'] );
	}

	/** A venue's subscribers count toward every location it hosts events in. */
	public function test_venue_subscribers_sum_onto_each_hosting_location(): void {
		$totals = MarketReportAbilities::sumVenueSubscribersByLocation(
			array(
				'basement-east' => 3,
				'the-earl'      => 2,
				'unmapped'      => 9,
			),
			array(
				'basement-east' => array( 'nashville', 'east-nashville', 'nashville' ),
				'the-earl'      => array( 'atlanta', 'nashville' ),
			)
		);
		$this->assertSame(
			array(
				'atlanta'        => 2,
				'east-nashville' => 3,
				'nashville'      => 5,
			),
			$totals
		);
		$this->assertSame( array(), MarketReportAbilities::sumVenueSubscribersByLocation( array(), array( 'x' => array( 'nashville' ) ) ) );
	}

	/** Each location reads confirmed, pending, windowed, and venue counts by slug. */
	public function test_location_subscriptions_and_summary_totals(): void {
		$digest  = array(
			'total' => array(
				'austin'    => 4,
				'nashville' => 2,
			),
			'new'   => array( 'austin' => 1 ),
		);
		$pending = array(
			'austin'  => 3,
			'chicago' => 1,
		);
		$austin  = MarketReportAbilities::buildLocationSubscriptions( 'austin', $digest, $pending, array( 'austin' => 6 ) );
		$chicago = MarketReportAbilities::buildLocationSubscriptions( 'chicago', $digest, $pending, array() );
		$this->assertSame(
			array(
				'digest_subscribers'       => 4,
				'pending_guest_requests'   => 3,
				'new_digest_subscribers'   => 1,
				'venue_update_subscribers' => 6,
			),
			$austin
		);
		$this->assertSame(
			array(
				'digest_subscribers'       => 0,
				'pending_guest_requests'   => 1,
				'new_digest_subscribers'   => 0,
				'venue_update_subscribers' => 0,
			),
			$chicago
		);
		$this->assertSame(
			array(
				'total_digest_subscribers'       => 4,
				'total_pending_guest_requests'   => 4,
				'total_new_digest_subscribers'   => 1,
				'total_venue_update_subscribers' => 6,
			),
			MarketReportAbilities::subscriptionTotals( array( $austin, $chicago ) )
		);
		$this->assertSame( array_fill_keys( array( 'total_digest_subscribers', 'total_pending_guest_requests', 'total_new_digest_subscribers', 'total_venue_update_subscribers' ), 0 ), MarketReportAbilities::subscriptionTotals( array() ) );
	}

	/** Without the digest and users readers every location reads zero. */
	public function test_subscriptions_degrade_to_zero_without_readers(): void {
		$this->assertFalse( function_exists( 'extrachill_events_digest_subscriber_counts' ) );
		$this->assertFalse( function_exists( 'extrachill_events_count_pending_guest_digest_requests' ) );
		$locations = array(
			(object) array(
				'term_id' => 4,
				'slug'    => 'austin',
			),
		);
		$this->assertSame( array( 'austin' => MarketReportAbilities::emptySubscriptions() ), $this->invoke( 'getSubscriptionsByLocation', $locations, 7 ) );
		$this->assertSame(
			array(
				'total_subscribers'      => 0,
				'cities'                 => 0,
				'pending_guest_requests' => 0,
			),
			$this->invoke( 'executeSubscriberSummary' )
		);
	}

	/**
	 * Build an analytics demand bucket.
	 *
	 * @param string $taxonomy Archive taxonomy.
	 * @param string $slug     Archive slug.
	 * @param int    $landings Landings.
	 * @param int    $zero_landings Zero-result landings.
	 * @param int    $zero_events   Zero-result events.
	 * @param int    $zero_scope    Zero-result scope queries.
	 */
	private function bucket( string $taxonomy, string $slug, int $landings, int $zero_landings, int $zero_events, int $zero_scope = 0 ): array {
		return array(
			'taxonomy'                  => $taxonomy,
			'slug'                      => $slug,
			'landings'                  => $landings,
			'zero_result_landings'      => $zero_landings,
			'zero_result_events'        => $zero_events,
			'zero_result_scope_queries' => $zero_scope,
		);
	}

	/** Venue archive demand rolls onto every location the venue serves. */
	public function test_calendar_demand_maps_venue_archives_to_locations(): void {
		$buckets         = array(
			'location:nashville'  => $this->bucket( 'location', 'nashville', 10, 2, 3, 1 ),
			'venue:basement-east' => $this->bucket( 'venue', 'basement-east', 4, 1, 5, 2 ),
			'venue:unmapped'      => $this->bucket( 'venue', 'unmapped', 7, 7, 7, 7 ),
			'artist:someone'      => $this->bucket( 'artist', 'someone', 9, 9, 9, 9 ),
		);
		$venue_locations = array(
			'basement-east' => array( 'nashville', 'east-nashville', 'nashville' ),
		);

		$this->assertSame( array( 'basement-east', 'unmapped' ), MarketReportAbilities::venueSlugsFromDemand( $buckets ) );
		$demand = MarketReportAbilities::buildCalendarDemandByLocation( $buckets, $venue_locations );
		$this->assertSame(
			array(
				'east-nashville' => array(
					'archive_landings'          => 4,
					'zero_result_landings'      => 1,
					'zero_result_scope_queries' => 2,
				),
				'nashville'      => array(
					'archive_landings'          => 14,
					'zero_result_landings'      => 3,
					'zero_result_scope_queries' => 3,
				),
			),
			$demand
		);
		$this->assertSame(
			array(
				'total_archive_landings'          => 18,
				'total_zero_result_landings'      => 4,
				'total_zero_result_scope_queries' => 5,
			),
			MarketReportAbilities::calendarDemandTotals( array_values( $demand ) )
		);
		$this->assertSame( array(), MarketReportAbilities::buildCalendarDemandByLocation( array(), $venue_locations ) );
	}

	/** Uncovered demand sorts by zero-result events then slug, caps, and filters by location. */
	public function test_uncovered_demand_sort_cap_and_location_filter(): void {
		$buckets         = array(
			'location:cedar-rapids' => $this->bucket( 'location', 'cedar-rapids', 3, 3, 4 ),
			'location:covered'      => $this->bucket( 'location', 'covered', 9, 0, 0 ),
			'venue:art-bar'         => $this->bucket( 'venue', 'art-bar', 2, 2, 6 ),
			'venue:bar-harmony'     => $this->bucket( 'venue', 'bar-harmony', 1, 1, 8 ),
			'venue:elbo-room'       => $this->bucket( 'venue', 'elbo-room', 5, 5, 8 ),
			'artist:someone'        => $this->bucket( 'artist', 'someone', 50, 50, 50 ),
		);
		$venue_locations = array(
			'elbo-room' => array( 'san-francisco' ),
			'art-bar'   => array( 'san-francisco', 'oakland' ),
		);

		$all = MarketReportAbilities::buildUncoveredDemand( $buckets, $venue_locations );
		$this->assertSame( array( 'bar-harmony', 'elbo-room', 'art-bar', 'cedar-rapids' ), array_column( $all, 'slug' ) );
		$this->assertSame(
			array(
				'taxonomy'             => 'venue',
				'slug'                 => 'bar-harmony',
				'location'             => null,
				'zero_result_events'   => 8,
				'zero_result_landings' => 1,
			),
			$all[0]
		);
		$this->assertSame( 'oakland', $all[2]['location'] );
		$this->assertSame( 'cedar-rapids', $all[3]['location'] );

		$filtered = MarketReportAbilities::buildUncoveredDemand( $buckets, $venue_locations, 'san-francisco' );
		$this->assertSame( array( 'elbo-room', 'art-bar' ), array_column( $filtered, 'slug' ) );
		$this->assertSame( array( 'san-francisco', 'san-francisco' ), array_column( $filtered, 'location' ) );

		$many = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$slug                        = sprintf( 'city-%02d', $i );
			$many[ 'location:' . $slug ] = $this->bucket( 'location', $slug, 1, 1, 1 + ( $i % 3 ) );
		}
		$capped = MarketReportAbilities::buildUncoveredDemand( $many, array() );
		$this->assertCount( 50, $capped );
		$this->assertSame( 'city-02', $capped[0]['slug'] );
		$this->assertSame( 3, $capped[0]['zero_result_events'] );
		$this->assertCount( 2, MarketReportAbilities::buildUncoveredDemand( $buckets, $venue_locations, null, 2 ) );
	}

	/** Without analytics the calendar demand reader degrades to nothing. */
	public function test_calendar_demand_degrades_without_analytics(): void {
		$this->assertFalse( function_exists( 'extrachill_analytics_calendar_archive_demand' ) );
		$this->assertSame( array(), $this->invoke( 'getCalendarDemandBuckets', 7 ) );
		$this->assertSame( array(), MarketReportAbilities::buildUncoveredDemand( array(), array() ) );
	}

	/** Queries request both sources at the declared limit. */
	public function test_fetches_archive_and_event_pages(): void {
		$calls                               = array();
		$ability                             = new class( $calls ) {
			private $calls;
			public function __construct( &$calls ) {
				$this->calls =& $calls;
			}
			public function get_input_schema() {
				return array( 'properties' => array( 'limit' => array( 'maximum' => 10000 ) ) );
			}
			public function execute( $args ) {
				if ( $args['limit'] > 10000 ) {
					return new \WP_Error( 'invalid_limit', 'Limit exceeds maximum.' );
				}
				$this->calls[] = $args;
				return array(
					'success' => true,
					'results' => array( array( 'keys' => array( 'https://events.extrachill.com/events/show/?ref=test' ) ) ),
				);
			}
		};
		$GLOBALS['ec_test_ability_resolver'] = static fn() => $ability;
		$rows                                = $this->invoke( 'getDemandRows', 28, true );
		$this->invoke( 'getDemandRows', 28, false );
		$this->assertCount( 4, $calls );
		$this->assertSame( 'events.extrachill.com/events/', $calls[1]['url_filter'] );
		$this->assertSame( '/events/', $calls[3]['page_filter'] );
		$this->assertSame( array( 10000, 10000, 10000, 10000 ), array_column( $calls, 'limit' ) );
		$this->assertSame( '/events/show/', $rows['events'][0]['path'] );
	}
}

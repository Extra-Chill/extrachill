<?php
/**
 * Market report: demand attribution, coverage, subscriptions and scoring.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\MarketReportAbilities;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/**
 * Runs the registered report against real locations, events, flows and subscriptions.
 *
 * Google Analytics and Search Console belong to a plugin this sandbox does not run, so
 * each test registers those two abilities and answers with the rows it needs.
 *
 * @covers \ExtraChillEvents\Abilities\MarketReportAbilities
 */
final class MarketReportAbilitiesTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const GA  = 'datamachine/google-analytics';
	private const GSC = 'datamachine/google-search-console';

	/** Install the analytics table outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		// The sandbox mounts extrachill-analytics without activating it; load only what this suite calls.
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/event-types.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/database/events-db.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/events.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/calendar-query-report.php';
		extrachill_analytics_events_create_table();
	}

	/** Run as an Events administrator. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
	}

	/** Remove the analytics abilities a test registered. */
	public function tear_down(): void {
		foreach ( array( self::GA, self::GSC ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->leave_events_site();
	}

	/**
	 * Register one analytics ability.
	 *
	 * @param string   $name    Ability name.
	 * @param callable $answer  Receives the request and returns rows or a WP_Error.
	 * @param int      $maximum Largest `limit` the ability accepts.
	 */
	private function register_analytics( string $name, callable $answer, int $maximum = 500 ): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		wp_register_ability(
			$name,
			array(
				'label'               => $name,
				'description'         => 'Answers page stats for a test.',
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'limit' => array(
							'type'    => 'integer',
							'maximum' => $maximum,
						),
					),
				),
				'execute_callback'    => static function ( array $input ) use ( $answer ) {
					$rows = $answer( $input );
					return is_wp_error( $rows ) ? $rows : array(
						'success' => true,
						'results' => $rows,
					);
				},
				'permission_callback' => '__return_true',
			)
		);
		array_pop( $wp_current_filter );
	}

	/** Run the report. */
	private function report( array $input = array() ): array {
		$report = wp_get_ability( 'extrachill/market-report' )->execute( $input );
		$this->assertIsArray( $report );
		$this->assertTrue( $report['success'] );
		return $report;
	}

	/** Report the single market with this slug. */
	private function market( string $slug, array $input = array() ): array {
		$report = $this->report( array( 'location' => $slug ) + $input );
		$this->assertSame( array( $slug ), array_column( $report['locations'], 'slug' ) );
		return $report['locations'][0];
	}

	/** Only administrators can read the report. */
	public function test_report_is_admin_only(): void {
		wp_set_current_user( $this->create_user( 'editor' ) );
		$this->assertWPError( wp_get_ability( 'extrachill/market-report' )->execute( array() ) );
	}

	/** Child and directly assigned city terms must not double count an event. */
	public function test_bulk_slug_rollup_and_event_only_demand(): void {
		$columbus = $this->create_city( 'Columbus', 'Ohio' );
		$downtown = $this->create_term( 'location', 'Downtown Columbus', $columbus );
		$this->create_event( array( 'post_name' => 'live-show' ), '', array( 'location' => array( $columbus, $downtown ) ) );
		$this->create_event( array( 'post_name' => 'child-show' ), '', array( 'location' => $downtown ) );
		$this->create_event(
			array(
				'post_name'   => 'draft-show',
				'post_status' => 'draft',
			),
			'',
			array( 'location' => $columbus )
		);
		$this->register_analytics(
			self::GSC,
			static fn( array $input ): array => 'events.extrachill.com/events/' !== $input['url_filter'] ? array() : array(
				array(
					'keys'        => array( 'https://events.extrachill.com/events/live-show/' ),
					'clicks'      => 114,
					'impressions' => 4906,
					'position'    => 8,
				),
				array(
					'keys'        => array( 'https://events.extrachill.com/events/child-show/' ),
					'clicks'      => 1,
					'impressions' => 94,
					'position'    => 8,
				),
				array(
					'keys'        => array( 'https://events.extrachill.com/events/draft-show/' ),
					'impressions' => 500,
				),
				array(
					'keys'        => array( 'https://events.extrachill.com/events/missing/' ),
					'impressions' => 999,
				),
			)
		);
		$this->register_analytics(
			self::GA,
			static fn( array $input ): array => '/events/' !== $input['page_filter'] ? array() : array(
				array(
					'pagePath' => '/events/live-show/',
					'sessions' => 6,
				),
			)
		);
		$lookups = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$lookups ) {
				$lookups += (int) str_contains( $query, 'p.post_name IN' );
				return $query;
			}
		);

		$market = $this->market( 'columbus' );

		$this->assertSame( 1, $lookups, 'Both providers must share one event lookup.' );
		$this->assertSame( 5000, $market['gsc']['impressions'] );
		$this->assertSame( 115, $market['gsc']['events']['clicks'] );
		$this->assertSame( 0, $market['gsc']['archive']['impressions'] );
		$this->assertSame( 6, $market['ga']['events']['sessions'] );
	}

	/** Both sources contribute to totals, impression-weighted positions and the score. */
	public function test_archive_and_events_combine_for_search_traffic_and_score(): void {
		$columbus = $this->create_city( 'Columbus', 'Ohio' );
		$this->create_event( array( 'post_name' => 'show' ), '', array( 'location' => $columbus ) );
		$this->create_flow(
			$this->create_pipeline( 'Columbus Events' ),
			array(
				'import' => array(
					'step_type'    => 'event_import',
					'handler_slug' => 'universal_web_scraper',
				),
				'upsert' => array(
					'step_type'       => 'upsert',
					'handler_slugs'   => array( 'upsert_event' ),
					'handler_configs' => array( 'upsert_event' => array( 'taxonomy_location_selection' => $columbus ) ),
				),
			)
		);
		$this->register_analytics(
			self::GSC,
			static fn( array $input ): array => array(
				str_ends_with( $input['url_filter'], '/location/' )
					? array(
						'keys'        => 'https://events.extrachill.com/location/usa/ohio/columbus/',
						'clicks'      => 2,
						'impressions' => 100,
						'position'    => 10,
					)
					: array(
						'keys'        => 'https://events.extrachill.com/events/show/',
						'clicks'      => 8,
						'impressions' => 300,
						'position'    => 2,
					),
			)
		);
		$this->register_analytics(
			self::GA,
			static fn( array $input ): array => array(
				'/location/' === $input['page_filter']
					? array(
						'pagePath'        => '/location/columbus/',
						'sessions'        => 3,
						'screenPageViews' => 4,
					)
					: array(
						'pagePath'        => '/events/show/',
						'sessions'        => 7,
						'screenPageViews' => 9,
					),
			)
		);

		$market = $this->market( 'columbus' );

		$this->assertSame( 400, $market['gsc']['impressions'] );
		$this->assertSame( 10, $market['gsc']['clicks'] );
		$this->assertSame( 4.0, $market['gsc']['position'] );
		$this->assertSame( 300, $market['gsc']['events']['impressions'] );
		$this->assertSame( 100, $market['gsc']['archive']['impressions'] );
		$this->assertSame( 10, $market['ga']['sessions'] );
		$this->assertSame( 13, $market['ga']['pageviews'] );
		$this->assertSame( 7, $market['ga']['events']['sessions'] );
		$this->assertSame( 1, $market['flows']['venue_scrapers'] );
		// (5 * 10 sessions + 0.5 * 400 impressions + 0.1 * 1 event) * 10 / 2.
		$this->assertSame( 1250.5, $market['opportunity_score'] );
	}

	/** Empty regional parents are excluded, but empty leaf cities remain. */
	public function test_excludes_zero_event_regions_even_with_slug_filter(): void {
		$los_angeles = $this->create_city( 'Los Angeles', 'California' );
		$this->create_city( 'Empty City', 'California' );
		$this->create_event( array(), '', array( 'location' => $los_angeles ) );

		$slugs = array_column( $this->report( array( 'limit' => 1000 ) )['locations'], 'slug' );

		$this->assertContains( 'los-angeles', $slugs );
		$this->assertContains( 'empty-city', $slugs );
		$this->assertNotContains( 'california', $slugs );
		$this->assertNotContains( 'united-states', $slugs );
		$this->assertSame( array(), $this->report( array( 'location' => 'california' ) )['locations'] );
	}

	/** Failed sub-calls expose coverage and unknown metrics, not zeroes. */
	public function test_failed_request_is_unavailable(): void {
		$this->create_city( 'Columbus', 'Ohio' );
		$this->register_analytics(
			self::GA,
			static fn( array $input ) => '/location/' === $input['page_filter'] ? new WP_Error( 'ga_failed', 'GA unavailable.' ) : array()
		);

		$report = $this->report( array( 'location' => 'columbus' ) );

		$this->assertSame( 'unavailable', $report['coverage']['ga']['archive']['status'] );
		$this->assertSame( 'GA unavailable.', $report['coverage']['ga']['archive']['message'] );
		$this->assertSame( 'available', $report['coverage']['ga']['events']['status'] );
		$this->assertSame( 'unavailable', $report['coverage']['gsc']['events']['status'], 'An unregistered provider is unavailable.' );
		$ga = $report['locations'][0]['ga'];
		$this->assertNull( $ga['sessions'] );
		$this->assertNull( $ga['archive']['sessions'] );
		$this->assertSame( 0, $ga['events']['sessions'] );
	}

	/** Queries request both sources at the limit each provider declares. */
	public function test_fetches_archive_and_event_pages(): void {
		$this->create_city( 'Columbus', 'Ohio' );
		$calls  = array();
		$answer = static function ( array $input ) use ( &$calls ): array {
			$calls[] = $input;
			return array();
		};
		$this->register_analytics( self::GA, $answer, 10000 );
		$this->register_analytics( self::GSC, $answer, 25000 );

		$this->report( array( 'days' => 28 ) );

		$this->assertSame( array( '/location/', '/events/' ), array_column( $calls, 'page_filter' ) );
		$this->assertSame( array( 'events.extrachill.com/location/', 'events.extrachill.com/events/' ), array_column( $calls, 'url_filter' ) );
		$this->assertSame( array( 10000, 10000, 25000, 25000 ), array_column( $calls, 'limit' ) );
		$this->assertSame( array( gmdate( 'Y-m-d', strtotime( '-28 days' ) ) ), array_values( array_unique( array_column( $calls, 'start_date' ) ) ) );
	}

	/** Digest, windowed, pending and venue-update counts come from real subscriptions. */
	public function test_subscriptions_are_read_per_location(): void {
		global $wpdb;
		extrachill_users_install_entity_subscriptions_table();
		$austin = $this->create_city( 'Austin', 'Texas' );
		$this->create_city( 'Waco', 'Texas' );
		$venue = $this->create_term( 'venue', 'Mohawk' );
		$this->create_event(
			array(),
			'',
			array(
				'location' => $austin,
				'venue'    => $venue,
			)
		);
		$this->assertSame( MarketReportAbilities::emptySubscriptions(), $this->market( 'austin' )['subscriptions'] );

		$old = $this->create_user();
		foreach ( array( $old, $this->create_user() ) as $user_id ) {
			$this->assertNotWPError( extrachill_users_subscribe_to_entity( $user_id, EXTRACHILL_EVENTS_LOCAL_SCENE_DIGEST_ENTITY, 'location', 'austin' ) );
		}
		$this->assertNotWPError( extrachill_users_subscribe_to_entity( $old, EXTRACHILL_EVENTS_VENUE_UPDATES_ENTITY, 'venue', 'mohawk' ) );
		$wpdb->update( extrachill_users_entity_subscriptions_table_name(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ), array( 'user_id' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Backdate one consent.
		extrachill_events_record_guest_digest_request( $this->create_user(), 'waco' );

		$this->assertSame(
			array(
				'digest_subscribers'       => 2,
				'pending_guest_requests'   => 0,
				'new_digest_subscribers'   => 1,
				'venue_update_subscribers' => 1,
			),
			$this->market( 'austin' )['subscriptions']
		);
		$this->assertSame( 1, $this->market( 'waco' )['subscriptions']['pending_guest_requests'] );
		$this->assertSame(
			array(
				'total_subscribers'      => 2,
				'cities'                 => 1,
				'pending_guest_requests' => 1,
			),
			wp_get_ability( 'extrachill/local-scene-digest-subscriber-summary' )->execute( array() )
		);
	}

	/** Without the analytics reader, calendar demand reads as nothing. */
	public function test_calendar_demand_degrades_without_analytics(): void {
		$this->create_city( 'Austin', 'Texas' );

		$report = $this->report( array( 'location' => 'austin' ) );

		$this->assertSame( MarketReportAbilities::emptyCalendarDemand(), $report['locations'][0]['calendar_demand'] );
		$this->assertSame( array(), $report['uncovered_demand'] );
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
}

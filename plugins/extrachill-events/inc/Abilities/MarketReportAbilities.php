<?php
/**
 * Market Report Abilities
 *
 * Generates a unified market report for event calendar locations, combining:
 * - Event and venue counts per location
 * - Flow breakdown (venue scrapers / Ticketmaster / Dice.fm)
 * - GA4 traffic data (sessions, pageviews)
 * - GSC search data (impressions, clicks, position)
 * - Local Scene digest demand (confirmed, pending, new, venue-update subscribers)
 * - Calendar demand (archive landings and zero-result queries from extrachill-analytics)
 *
 * @package ExtraChillEvents\Abilities
 */

namespace ExtraChillEvents\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MarketReportAbilities {

	private static bool $registered = false;

	public function __construct() {
		if ( ! self::$registered ) {
			add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
			self::$registered = true;
		}
	}

	public function register(): void {
		wp_register_ability(
			'extrachill/market-report',
			array(
				'label'               => __( 'Market Report', 'extrachill-events' ),
				'description'         => __( 'Generate a market overview for event calendar locations with traffic, events, venues, and flow data.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'location' => array(
							'type'        => 'string',
							'description' => __( 'Optional location slug to filter to a single city. Omit for all cities.', 'extrachill-events' ),
						),
						'days'     => array(
							'type'        => 'integer',
							'description' => __( 'Number of days of analytics data to include. Default 7.', 'extrachill-events' ),
						),
						'limit'    => array(
							'type'        => 'integer',
							'description' => __( 'Max number of locations to return. Default 30.', 'extrachill-events' ),
						),
						'sort'     => array(
							'type'        => 'string',
							'description' => __( 'Sort field: events, venues, sessions, impressions, scrapers, subscribers, demand, opportunity. Default: opportunity.', 'extrachill-events' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'          => array( 'type' => 'boolean' ),
						'coverage'         => array( 'type' => 'object' ),
						'locations'        => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'name'              => array( 'type' => 'string' ),
									'slug'              => array( 'type' => 'string' ),
									'term_id'           => array( 'type' => 'integer' ),
									'events'            => array( 'type' => 'integer' ),
									'upcoming_events'   => array( 'type' => 'integer' ),
									'venues'            => array( 'type' => 'integer' ),
									'flows'             => array(
										'type'       => 'object',
										'properties' => array(
											'venue_scrapers' => array( 'type' => 'integer' ),
											'ticketmaster' => array( 'type' => 'integer' ),
											'dice'         => array( 'type' => 'integer' ),
											'total'        => array( 'type' => 'integer' ),
										),
									),
									'ga'                => array(
										'type'       => 'object',
										'properties' => array(
											'sessions'  => array( 'type' => array( 'integer', 'null' ) ),
											'pageviews' => array( 'type' => array( 'integer', 'null' ) ),
											'archive'   => $this->demandSchema( false ),
											'events'    => $this->demandSchema( false ),
										),
									),
									'gsc'               => array(
										'type'       => 'object',
										'properties' => array(
											'clicks'      => array( 'type' => array( 'integer', 'null' ) ),
											'impressions' => array( 'type' => array( 'integer', 'null' ) ),
											'position'    => array( 'type' => array( 'number', 'null' ) ),
											'archive'     => $this->demandSchema( true ),
											'events'      => $this->demandSchema( true ),
										),
									),
									'subscriptions'     => array(
										'type'       => 'object',
										'properties' => array(
											'digest_subscribers'     => array( 'type' => 'integer' ),
											'pending_guest_requests' => array( 'type' => 'integer' ),
											'new_digest_subscribers' => array( 'type' => 'integer' ),
											'venue_update_subscribers' => array( 'type' => 'integer' ),
										),
									),
									'calendar_demand'   => array(
										'type'       => 'object',
										'properties' => array(
											'archive_landings'          => array( 'type' => 'integer' ),
											'zero_result_landings'      => array( 'type' => 'integer' ),
											'zero_result_scope_queries' => array( 'type' => 'integer' ),
										),
									),
									'opportunity_score' => array( 'type' => 'number' ),
								),
							),
						),
						'summary'          => array(
							'type'       => 'object',
							'properties' => array(
								'total_locations'          => array( 'type' => 'integer' ),
								'total_events'             => array( 'type' => 'integer' ),
								'total_venues'             => array( 'type' => 'integer' ),
								'total_flows'              => array( 'type' => 'integer' ),
								'total_digest_subscribers' => array( 'type' => 'integer' ),
								'total_pending_guest_requests' => array( 'type' => 'integer' ),
								'total_new_digest_subscribers' => array( 'type' => 'integer' ),
								'total_venue_update_subscribers' => array( 'type' => 'integer' ),
								'total_archive_landings'   => array( 'type' => 'integer' ),
								'total_zero_result_landings' => array( 'type' => 'integer' ),
								'total_zero_result_scope_queries' => array( 'type' => 'integer' ),
							),
						),
						'uncovered_demand' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'taxonomy'             => array( 'type' => 'string' ),
									'slug'                 => array( 'type' => 'string' ),
									'location'             => array( 'type' => array( 'string', 'null' ) ),
									'zero_result_events'   => array( 'type' => 'integer' ),
									'zero_result_landings' => array( 'type' => 'integer' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'show_in_rest' => true,
				),
			)
		);

		wp_register_ability(
			'extrachill/local-scene-digest-subscriber-summary',
			array(
				'label'               => __( 'Local Scene Digest Subscriber Summary', 'extrachill-events' ),
				'description'         => __( 'Network-wide Local Scene digest demand: confirmed subscribers summed across cities, the number of cities with a subscriber, and pending guest requests. Counts only; never returns an audience.', 'extrachill-events' ),
				'category'            => 'extrachill-events',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(),
					'default'    => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total_subscribers'      => array( 'type' => 'integer' ),
						'cities'                 => array( 'type' => 'integer' ),
						'pending_guest_requests' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'total_subscribers', 'cities', 'pending_guest_requests' ),
				),
				'execute_callback'    => array( $this, 'executeSubscriberSummary' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					// Exposed so `platform health` on other sites can read it
					// from the events bootstrap via ec_cross_site_rest_request().
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'idempotent'  => true,
						'destructive' => false,
					),
				),
			)
		);
	}

	/**
	 * Execute the Local Scene digest subscriber summary.
	 *
	 * Degrades to zeroes when the events-owned helper is not loaded.
	 *
	 * @return array{total_subscribers:int,cities:int,pending_guest_requests:int}
	 */
	public function executeSubscriberSummary(): array {
		if ( ! function_exists( 'extrachill_events_local_scene_digest_subscriber_summary' ) ) {
			return array(
				'total_subscribers'      => 0,
				'cities'                 => 0,
				'pending_guest_requests' => 0,
			);
		}

		return extrachill_events_local_scene_digest_subscriber_summary();
	}

	/**
	 * Execute the market report.
	 *
	 * @param array $input Ability input.
	 * @return array Report data.
	 */
	public function execute( array $input ): array {
		$location_filter = $input['location'] ?? null;
		$days            = (int) ( $input['days'] ?? 7 );
		$limit           = (int) ( $input['limit'] ?? 30 );
		$sort            = $input['sort'] ?? 'opportunity';

		// 1. Get all city-level location terms.
		$locations = $this->getLocations( $location_filter );

		if ( empty( $locations ) ) {
			return array(
				'success'          => true,
				'locations'        => array(),
				'summary'          => array_merge(
					array(
						'total_locations' => 0,
						'total_events'    => 0,
						'total_venues'    => 0,
						'total_flows'     => 0,
					),
					self::subscriptionTotals( array() ),
					self::calendarDemandTotals( array() )
				),
				'uncovered_demand' => array(),
			);
		}

		// 2. Get venue counts per location.
		$venue_counts = $this->getVenueCountsByLocation( $locations );

		// 3. Get upcoming event counts per location.
		$upcoming_counts = $this->getUpcomingEventCountsByLocation( $locations );

		// 4. Get flow breakdown per location (pipeline → city mapping).
		$flow_data = $this->getFlowBreakdownByCity();

		// 5. Fetch both page types, resolving all analytics event slugs in one query.
		$ga_rows  = $this->getDemandRows( $days, false );
		$gsc_rows = $this->getDemandRows( $days, true );
		$markets  = $this->getEventMarkets( array_merge( $ga_rows['events'], $gsc_rows['events'] ), $locations );
		$ga_data  = $this->aggregateDemand( $ga_rows, $markets, false );
		$gsc_data = $this->aggregateDemand( $gsc_rows, $markets, true );

		// 6. Local Scene digest and calendar demand per location (counts only).
		// One venue -> location map serves venue subscribers and venue archives.
		$demand_buckets  = $this->getCalendarDemandBuckets( max( 1, $days ) );
		$venue_subs      = $this->getVenueSubscriberCounts();
		$venue_slugs     = array_values( array_unique( array_merge( array_keys( $venue_subs ), self::venueSlugsFromDemand( $demand_buckets ) ) ) );
		$venue_locations = empty( $venue_slugs ) ? array() : $this->getVenueLocationSlugs( $locations, $venue_slugs );
		$subscriptions   = $this->getSubscriptionsByLocation( $locations, max( 1, $days ), $venue_subs, $venue_locations );
		$calendar_demand = self::buildCalendarDemandByLocation( $demand_buckets, $venue_locations );
		$uncovered       = self::buildUncoveredDemand( $demand_buckets, $venue_locations, $location_filter ? (string) $location_filter : null );

		// 7. Build results.
		$results      = array();
		$total_events = 0;
		$total_venues = 0;
		$total_flows  = 0;

		foreach ( $locations as $term ) {
			$name     = $term->name;
			$slug     = $term->slug;
			$events   = (int) $term->count;
			$upcoming = $upcoming_counts[ $term->term_id ] ?? 0;
			$venues   = $venue_counts[ $term->term_id ] ?? 0;

			$flows = $flow_data[ $name ] ?? array(
				'venue_scrapers' => 0,
				'ticketmaster'   => 0,
				'dice'           => 0,
				'total'          => 0,
			);

			$ga = $this->applyCoverage( $ga_data[ $slug ] ?? $this->emptyDemand( false ), $ga_rows['coverage'] );

			$gsc = $this->applyCoverage( $gsc_data[ $slug ] ?? $this->emptyDemand( true ), $gsc_rows['coverage'] );

			// Opportunity score: markets with high impressions/traffic but few venue scrapers.
			$opportunity = $this->calculateOpportunityScore( $events, $venues, $flows, $ga, $gsc );

			$results[] = array(
				'name'              => $name,
				'slug'              => $slug,
				'term_id'           => (int) $term->term_id,
				'events'            => $events,
				'upcoming_events'   => $upcoming,
				'venues'            => $venues,
				'flows'             => $flows,
				'ga'                => $ga,
				'gsc'               => $gsc,
				'subscriptions'     => $subscriptions[ $slug ] ?? self::emptySubscriptions(),
				'calendar_demand'   => $calendar_demand[ $slug ] ?? self::emptyCalendarDemand(),
				'opportunity_score' => round( $opportunity, 1 ),
			);

			$total_events += $events;
			$total_venues += $venues;
			$total_flows  += $flows['total'];
		}

		// Sort.
		$sort_map = array(
			'events'      => fn( $a, $b ) => $b['events'] <=> $a['events'],
			'venues'      => fn( $a, $b ) => $b['venues'] <=> $a['venues'],
			'sessions'    => fn( $a, $b ) => $b['ga']['sessions'] <=> $a['ga']['sessions'],
			'impressions' => fn( $a, $b ) => $b['gsc']['impressions'] <=> $a['gsc']['impressions'],
			'scrapers'    => fn( $a, $b ) => $b['flows']['venue_scrapers'] <=> $a['flows']['venue_scrapers'],
			'subscribers' => fn( $a, $b ) => array( $b['subscriptions']['digest_subscribers'], $b['subscriptions']['pending_guest_requests'] ) <=> array( $a['subscriptions']['digest_subscribers'], $a['subscriptions']['pending_guest_requests'] ),
			'demand'      => fn( $a, $b ) => $b['calendar_demand']['zero_result_landings'] <=> $a['calendar_demand']['zero_result_landings'],
			'opportunity' => fn( $a, $b ) => $b['opportunity_score'] <=> $a['opportunity_score'],
		);

		$sort_fn = $sort_map[ $sort ] ?? $sort_map['opportunity'];
		usort( $results, $sort_fn );

		// Totals cover every location, not just the returned page.
		$subscription_totals = self::subscriptionTotals( array_column( $results, 'subscriptions' ) );
		$demand_totals       = self::calendarDemandTotals( array_column( $results, 'calendar_demand' ) );

		// Limit.
		$results = array_slice( $results, 0, $limit );

		return array(
			'success'          => true,
			'locations'        => $results,
			'coverage'         => array(
				'ga'  => $ga_rows['coverage'],
				'gsc' => $gsc_rows['coverage'],
			),
			'summary'          => array_merge(
				array(
					'total_locations' => count( $locations ),
					'total_events'    => $total_events,
					'total_venues'    => $total_venues,
					'total_flows'     => $total_flows,
				),
				$subscription_totals,
				$demand_totals
			),
			'uncovered_demand' => $uncovered,
		);
	}

	/**
	 * Zero-valued per-location subscription counts.
	 *
	 * @return array{digest_subscribers:int,pending_guest_requests:int,new_digest_subscribers:int,venue_update_subscribers:int}
	 */
	public static function emptySubscriptions(): array {
		return array(
			'digest_subscribers'       => 0,
			'pending_guest_requests'   => 0,
			'new_digest_subscribers'   => 0,
			'venue_update_subscribers' => 0,
		);
	}

	/**
	 * Read Local Scene digest demand for each reported location.
	 *
	 * Confirmed and windowed counts come from the extrachill-users aggregate
	 * through the events-owned digest reader; pending guest requests come from
	 * the events-owned request ledger; venue show-update subscribers are
	 * summed onto every location their venue hosts events in. Each reader
	 * degrades to zero when its owner is absent or fails.
	 *
	 * @param array                       $locations       Location terms.
	 * @param int                         $days            Window for new subscriptions.
	 * @param array<string,int>|null      $venues          Venue slug => subscribers; read when null.
	 * @param array<string,string[]>|null $venue_locations Venue slug => location slugs; resolved when null.
	 * @return array<string, array<string,int>> Location slug => subscription counts.
	 */
	private function getSubscriptionsByLocation( array $locations, int $days, ?array $venues = null, ?array $venue_locations = null ): array {
		$since  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$digest = function_exists( 'extrachill_events_digest_subscriber_counts' )
			? extrachill_events_digest_subscriber_counts( 'location', $since )
			: array(
				'total' => array(),
				'new'   => array(),
			);
		$venues = $venues ?? $this->getVenueSubscriberCounts();

		$pending = function_exists( 'extrachill_events_count_pending_guest_digest_requests' )
			? extrachill_events_count_pending_guest_digest_requests()
			: array();

		$venue_locations   = $venue_locations ?? ( empty( $venues ) ? array() : $this->getVenueLocationSlugs( $locations, array_keys( $venues ) ) );
		$venue_by_location = self::sumVenueSubscribersByLocation( $venues, $venue_locations );

		$subscriptions = array();
		foreach ( $locations as $term ) {
			$subscriptions[ $term->slug ] = self::buildLocationSubscriptions( (string) $term->slug, $digest, $pending, $venue_by_location );
		}

		return $subscriptions;
	}

	/**
	 * Compose one location's subscription counts from slug-keyed reader maps.
	 *
	 * @param string            $slug              Location slug.
	 * @param array             $digest            `total`/`new` slug => count maps.
	 * @param array<string,int> $pending           Slug => pending guest requests.
	 * @param array<string,int> $venue_by_location Slug => venue update subscribers.
	 * @return array{digest_subscribers:int,pending_guest_requests:int,new_digest_subscribers:int,venue_update_subscribers:int}
	 */
	public static function buildLocationSubscriptions( string $slug, array $digest, array $pending, array $venue_by_location ): array {
		return array(
			'digest_subscribers'       => (int) ( $digest['total'][ $slug ] ?? 0 ),
			'pending_guest_requests'   => (int) ( $pending[ $slug ] ?? 0 ),
			'new_digest_subscribers'   => (int) ( $digest['new'][ $slug ] ?? 0 ),
			'venue_update_subscribers' => (int) ( $venue_by_location[ $slug ] ?? 0 ),
		);
	}

	/**
	 * Sum venue show-update subscribers onto the locations each venue serves.
	 *
	 * A venue co-assigned with several locations counts toward each.
	 *
	 * @param array<string,int>      $venue_counts    Venue slug => subscribers.
	 * @param array<string,string[]> $venue_locations Venue slug => location slugs.
	 * @return array<string,int> Location slug => venue update subscribers.
	 */
	public static function sumVenueSubscribersByLocation( array $venue_counts, array $venue_locations ): array {
		$totals = array();
		foreach ( $venue_counts as $venue => $count ) {
			foreach ( array_unique( $venue_locations[ $venue ] ?? array() ) as $location ) {
				$totals[ $location ] = ( $totals[ $location ] ?? 0 ) + (int) $count;
			}
		}
		ksort( $totals, SORT_STRING );

		return $totals;
	}

	/**
	 * Sum per-location subscription counts into report summary totals.
	 *
	 * @param array<int, array<string,int>> $subscriptions Per-location counts.
	 * @return array{total_digest_subscribers:int,total_pending_guest_requests:int,total_new_digest_subscribers:int,total_venue_update_subscribers:int}
	 */
	public static function subscriptionTotals( array $subscriptions ): array {
		return array(
			'total_digest_subscribers'       => (int) array_sum( array_column( $subscriptions, 'digest_subscribers' ) ),
			'total_pending_guest_requests'   => (int) array_sum( array_column( $subscriptions, 'pending_guest_requests' ) ),
			'total_new_digest_subscribers'   => (int) array_sum( array_column( $subscriptions, 'new_digest_subscribers' ) ),
			'total_venue_update_subscribers' => (int) array_sum( array_column( $subscriptions, 'venue_update_subscribers' ) ),
		);
	}

	/**
	 * Read venue show-update subscriber counts (zero map when the reader is absent).
	 *
	 * @return array<string,int> Venue slug => subscribers.
	 */
	private function getVenueSubscriberCounts(): array {
		return function_exists( 'extrachill_events_digest_subscriber_counts' )
			? extrachill_events_digest_subscriber_counts( 'venue' )['total']
			: array();
	}

	/**
	 * Read per-archive calendar demand from extrachill-analytics for this site.
	 *
	 * @param int $days Report window.
	 * @return array<string, array<string,mixed>> "{taxonomy}:{slug}" => demand bucket; empty when analytics is absent.
	 */
	private function getCalendarDemandBuckets( int $days ): array {
		if ( ! function_exists( 'extrachill_analytics_calendar_archive_demand' ) ) {
			return array();
		}

		return extrachill_analytics_calendar_archive_demand( $days, (int) get_current_blog_id() );
	}

	/**
	 * Zero-valued per-location calendar demand.
	 *
	 * @return array{archive_landings:int,zero_result_landings:int,zero_result_scope_queries:int}
	 */
	public static function emptyCalendarDemand(): array {
		return array(
			'archive_landings'          => 0,
			'zero_result_landings'      => 0,
			'zero_result_scope_queries' => 0,
		);
	}

	/**
	 * Venue slugs present in calendar demand buckets.
	 *
	 * @param array<string, array<string,mixed>> $buckets Demand buckets.
	 * @return string[]
	 */
	public static function venueSlugsFromDemand( array $buckets ): array {
		$slugs = array();
		foreach ( $buckets as $bucket ) {
			if ( 'venue' === ( $bucket['taxonomy'] ?? '' ) && '' !== (string) ( $bucket['slug'] ?? '' ) ) {
				$slugs[] = (string) $bucket['slug'];
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Roll per-archive calendar demand up to location slugs.
	 *
	 * Location archives count directly; venue archives count toward every
	 * location the venue hosts events in.
	 *
	 * @param array<string, array<string,mixed>> $buckets         Demand buckets.
	 * @param array<string,string[]>             $venue_locations Venue slug => location slugs.
	 * @return array<string, array{archive_landings:int,zero_result_landings:int,zero_result_scope_queries:int}> Slug-sorted.
	 */
	public static function buildCalendarDemandByLocation( array $buckets, array $venue_locations ): array {
		$demand = array();
		foreach ( $buckets as $bucket ) {
			$taxonomy = (string) ( $bucket['taxonomy'] ?? '' );
			$slug     = (string) ( $bucket['slug'] ?? '' );
			if ( 'location' === $taxonomy ) {
				$targets = array( $slug );
			} elseif ( 'venue' === $taxonomy ) {
				$targets = array_unique( $venue_locations[ $slug ] ?? array() );
			} else {
				continue;
			}

			foreach ( $targets as $location ) {
				if ( '' === $location ) {
					continue;
				}
				$demand[ $location ]                               = $demand[ $location ] ?? self::emptyCalendarDemand();
				$demand[ $location ]['archive_landings']          += (int) ( $bucket['landings'] ?? 0 );
				$demand[ $location ]['zero_result_landings']      += (int) ( $bucket['zero_result_landings'] ?? 0 );
				$demand[ $location ]['zero_result_scope_queries'] += (int) ( $bucket['zero_result_scope_queries'] ?? 0 );
			}
		}
		ksort( $demand, SORT_STRING );

		return $demand;
	}

	/**
	 * Sum per-location calendar demand into report summary totals.
	 *
	 * @param array<int, array<string,int>> $demand Per-location demand.
	 * @return array{total_archive_landings:int,total_zero_result_landings:int,total_zero_result_scope_queries:int}
	 */
	public static function calendarDemandTotals( array $demand ): array {
		return array(
			'total_archive_landings'          => (int) array_sum( array_column( $demand, 'archive_landings' ) ),
			'total_zero_result_landings'      => (int) array_sum( array_column( $demand, 'zero_result_landings' ) ),
			'total_zero_result_scope_queries' => (int) array_sum( array_column( $demand, 'zero_result_scope_queries' ) ),
		);
	}

	/**
	 * List location/venue archives where visitors found no events.
	 *
	 * Sorted by zero-result events (desc) then slug, capped. A location filter
	 * keeps that location's archive and venues mapped to it.
	 *
	 * @param array<string, array<string,mixed>> $buckets         Demand buckets.
	 * @param array<string,string[]>             $venue_locations Venue slug => location slugs.
	 * @param string|null                        $location_filter Optional location slug.
	 * @param int                                $cap             Maximum entries.
	 * @return array<int, array{taxonomy:string,slug:string,location:string|null,zero_result_events:int,zero_result_landings:int}>
	 */
	public static function buildUncoveredDemand( array $buckets, array $venue_locations, ?string $location_filter = null, int $cap = 50 ): array {
		$entries = array();
		foreach ( $buckets as $bucket ) {
			$taxonomy = (string) ( $bucket['taxonomy'] ?? '' );
			$slug     = (string) ( $bucket['slug'] ?? '' );
			$zero     = (int) ( $bucket['zero_result_events'] ?? 0 );
			if ( $zero <= 0 || '' === $slug || ! in_array( $taxonomy, array( 'location', 'venue' ), true ) ) {
				continue;
			}

			if ( 'location' === $taxonomy ) {
				$locations = array( $slug );
			} else {
				$locations = array_values( array_unique( $venue_locations[ $slug ] ?? array() ) );
				sort( $locations, SORT_STRING );
			}
			if ( null !== $location_filter && '' !== $location_filter && ! in_array( $location_filter, $locations, true ) ) {
				continue;
			}

			$entries[] = array(
				'taxonomy'             => $taxonomy,
				'slug'                 => $slug,
				'location'             => null !== $location_filter && '' !== $location_filter ? $location_filter : ( $locations[0] ?? null ),
				'zero_result_events'   => $zero,
				'zero_result_landings' => (int) ( $bucket['zero_result_landings'] ?? 0 ),
			);
		}

		usort(
			$entries,
			fn( $a, $b ) => array( $b['zero_result_events'], $a['slug'], $a['taxonomy'] ) <=> array( $a['zero_result_events'], $b['slug'], $b['taxonomy'] )
		);

		return array_slice( $entries, 0, max( 0, $cap ) );
	}

	/**
	 * Get market terms, excluding empty regional parents.
	 *
	 * @param string|null $slug_filter Optional slug to filter to.
	 * @return array Array of WP_Term objects.
	 */
	private function getLocations( ?string $slug_filter ): array {
		$args = array(
			'taxonomy'   => 'location',
			'hide_empty' => false,
			'fields'     => 'all',
		);

		$terms = get_terms( $args );

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		// Inspect the full hierarchy even when filtering to one slug. Empty
		// parent terms are regional roll-ups, not city opportunities.
		$parents = array_fill_keys( array_map( fn( $term ) => (int) $term->parent, $terms ), true );
		return array_filter(
			$terms,
			fn( $t ) => (int) $t->parent > 0
				&& ( ! $slug_filter || $t->slug === $slug_filter )
				&& ( (int) $t->count > 0 || ! isset( $parents[ (int) $t->term_id ] ) )
		);
	}

	/**
	 * Get venue counts per location term.
	 *
	 * @param array $locations Location terms.
	 * @return array Map of term_id => venue count.
	 */
	private function getVenueCountsByLocation( array $locations ): array {
		global $wpdb;

		$counts   = array();
		$term_ids = wp_list_pluck( $locations, 'term_id' );

		if ( empty( $term_ids ) ) {
			return $counts;
		}

		$placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );

		// Core table names come from $wpdb; $placeholders is a generated list of %d placeholders (no user input) bound via spread.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT loc_tt.term_id AS location_id, COUNT(DISTINCT venue_t.term_id) AS venue_count
				FROM {$wpdb->term_relationships} loc_tr
				JOIN {$wpdb->term_taxonomy} loc_tt ON loc_tr.term_taxonomy_id = loc_tt.term_taxonomy_id
				JOIN {$wpdb->term_relationships} venue_tr ON loc_tr.object_id = venue_tr.object_id
				JOIN {$wpdb->term_taxonomy} venue_tt ON venue_tr.term_taxonomy_id = venue_tt.term_taxonomy_id
				JOIN {$wpdb->terms} venue_t ON venue_tt.term_id = venue_t.term_id
				WHERE loc_tt.taxonomy = 'location'
				AND loc_tt.term_id IN ($placeholders)
				AND venue_tt.taxonomy = 'venue'
				GROUP BY loc_tt.term_id",
				...$term_ids
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		foreach ( $rows as $row ) {
			$counts[ (int) $row->location_id ] = (int) $row->venue_count;
		}

		return $counts;
	}

	/**
	 * Map subscribed venues to the reported locations they host events in.
	 *
	 * Uses the same relationship as getVenueCountsByLocation(): venue and
	 * location terms co-assigned on an event.
	 *
	 * @param array    $locations   Location terms.
	 * @param string[] $venue_slugs Venue slugs to resolve.
	 * @return array<string,string[]> Venue slug => location slugs.
	 */
	private function getVenueLocationSlugs( array $locations, array $venue_slugs ): array {
		global $wpdb;

		$term_ids = wp_list_pluck( $locations, 'term_id' );
		if ( empty( $term_ids ) || empty( $venue_slugs ) ) {
			return array();
		}

		$location_placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$venue_placeholders    = implode( ',', array_fill( 0, count( $venue_slugs ), '%s' ) );

		// Core table names come from $wpdb; placeholders are generated lists bound via spread.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT loc_t.slug AS location_slug, venue_t.slug AS venue_slug
				FROM {$wpdb->term_relationships} loc_tr
				JOIN {$wpdb->term_taxonomy} loc_tt ON loc_tr.term_taxonomy_id = loc_tt.term_taxonomy_id
				JOIN {$wpdb->terms} loc_t ON loc_tt.term_id = loc_t.term_id
				JOIN {$wpdb->term_relationships} venue_tr ON loc_tr.object_id = venue_tr.object_id
				JOIN {$wpdb->term_taxonomy} venue_tt ON venue_tr.term_taxonomy_id = venue_tt.term_taxonomy_id
				JOIN {$wpdb->terms} venue_t ON venue_tt.term_id = venue_t.term_id
				WHERE loc_tt.taxonomy = 'location'
				AND loc_tt.term_id IN ($location_placeholders)
				AND venue_tt.taxonomy = 'venue'
				AND venue_t.slug IN ($venue_placeholders)",
				...array_merge( array_map( 'intval', $term_ids ), array_values( $venue_slugs ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (string) $row->venue_slug ][] = (string) $row->location_slug;
		}

		return $map;
	}

	/**
	 * Get upcoming event counts per location.
	 *
	 * @param array $locations Location terms.
	 * @return array Map of term_id => upcoming event count.
	 */
	private function getUpcomingEventCountsByLocation( array $locations ): array {
		global $wpdb;

		$counts   = array();
		$term_ids = wp_list_pluck( $locations, 'term_id' );

		if ( empty( $term_ids ) ) {
			return $counts;
		}

		$placeholders      = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		$now               = current_time( 'mysql' );
		$event_dates_table = $wpdb->prefix . 'datamachine_event_dates';

		// Core + custom table names come from $wpdb/$wpdb->prefix; $placeholders is a generated list of %d placeholders (no user input) bound via spread alongside $now.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_id AS location_id, COUNT(DISTINCT p.ID) AS upcoming_count
				FROM {$wpdb->posts} p
				JOIN {$event_dates_table} ed ON p.ID = ed.post_id
				JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
				JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
				WHERE p.post_type = 'data_machine_events'
				AND p.post_status = 'publish'
				AND ed.end_datetime IS NOT NULL
				AND ed.end_datetime >= %s
				AND tt.taxonomy = 'location'
				AND tt.term_id IN ($placeholders)
				GROUP BY tt.term_id",
				$now,
				...$term_ids
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		foreach ( $rows as $row ) {
			$counts[ (int) $row->location_id ] = (int) $row->upcoming_count;
		}

		return $counts;
	}

	/**
	 * Get flow breakdown per location term ID from flow configs.
	 *
	 * Reads the `taxonomy_location_selection` from each flow's upsert step
	 * to determine the location. Falls back to pipeline name matching if
	 * no location term is found in the config.
	 *
	 * @return array Map of term_id => { venue_scrapers, ticketmaster, dice, total }.
	 */
	private function getFlowBreakdownByCity(): array {
		global $wpdb;

		$table_flows     = $wpdb->prefix . 'datamachine_flows';
		$table_pipelines = $wpdb->prefix . 'datamachine_pipelines';

		// Table names are trusted internal identifiers built from $wpdb->prefix; query has no user-supplied values.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$flows = $wpdb->get_results(
			"SELECT f.flow_config, p.pipeline_name
			FROM {$table_flows} f
			JOIN {$table_pipelines} p ON f.pipeline_id = p.pipeline_id"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Build a name-to-term-id lookup for fallback matching.
		$all_locations = get_terms(
			array(
				'taxonomy'   => 'location',
				'hide_empty' => false,
			)
		);
		$name_to_id    = array();
		foreach ( is_wp_error( $all_locations ) ? array() : $all_locations as $term ) {
			$name_to_id[ $term->name ] = $term->term_id;
		}

		$city_data = array();

		foreach ( $flows as $f ) {
			$pipeline_city = str_replace( ' Events', '', $f->pipeline_name );

			if ( 'Frontend' === $pipeline_city || 'Event Roundup' === $pipeline_city ) {
				continue;
			}

			$config      = json_decode( $f->flow_config, true );
			$handler     = 'other';
			$location_id = 0;

			if ( is_array( $config ) ) {
				foreach ( $config as $step ) {
					// Normalize handler slugs across schema variants.
					// event_import / publish steps use 'handler_slug' (singular string) + 'handler_config'.
					// upsert steps use 'handler_slugs' (plural array) + 'handler_configs'.
					$slugs = $step['handler_slugs'] ?? array();
					if ( ! empty( $step['handler_slug'] ) ) {
						$slugs[] = (string) $step['handler_slug'];
					}

					// Determine handler type.
					if ( in_array( 'universal_web_scraper', $slugs, true ) ) {
						$handler = 'venue_scrapers';
					} elseif ( in_array( 'ticketmaster', $slugs, true ) ) {
						$handler = 'ticketmaster';
					} elseif ( in_array( 'dice_fm', $slugs, true ) ) {
						$handler = 'dice';
					}

					// Extract location term ID from upsert step config.
					if ( in_array( 'upsert_event', $slugs, true ) && ! $location_id ) {
						$upsert_config = $step['handler_configs']['upsert_event'] ?? array();
						$loc_val       = $upsert_config['taxonomy_location_selection'] ?? '';
						if ( is_numeric( $loc_val ) && (int) $loc_val > 0 ) {
							$location_id = (int) $loc_val;
						} elseif ( is_string( $loc_val ) && ! empty( $loc_val ) ) {
							// Location selection might be a term name/slug.
							$location_id = $name_to_id[ $loc_val ] ?? 0;
						}
					}
				}
			}

			// Fallback: match pipeline name to location term name.
			if ( ! $location_id ) {
				$location_id = $name_to_id[ $pipeline_city ] ?? 0;
			}

			if ( ! $location_id ) {
				continue;
			}

			// Resolve term name for the key (used in execute() matching).
			$term = get_term( $location_id, 'location' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}

			$key = $term->name;

			if ( ! isset( $city_data[ $key ] ) ) {
				$city_data[ $key ] = array(
					'venue_scrapers' => 0,
					'ticketmaster'   => 0,
					'dice'           => 0,
					'total'          => 0,
				);
			}

			if ( isset( $city_data[ $key ][ $handler ] ) ) {
				++$city_data[ $key ][ $handler ];
			}
			++$city_data[ $key ]['total'];
		}

		return $city_data;
	}

	/**
	 * Schema shared by archive and event demand breakdowns.
	 *
	 * @param bool $search Whether to describe GSC metrics.
	 * @return array Metric schema.
	 */
	private function demandSchema( bool $search ): array {
		$properties = array();
		foreach ( $this->emptyDemand( $search, false ) as $key => $value ) {
			$properties[ $key ] = array( 'type' => array( 'position' === $key ? 'number' : 'integer', 'null' ) );
		}
		return array(
			'type'       => 'object',
			'properties' => $properties,
		);
	}

	/**
	 * Fetch archive and event page rows, including the analytics long tail.
	 *
	 * @param int  $days Reporting period.
	 * @param bool $search Whether to fetch GSC rather than GA.
	 * @return array Rows grouped by source.
	 */
	private function getDemandRows( int $days, bool $search ): array {
		$rows             = array(
			'archive' => array(),
			'events'  => array(),
		);
		$name             = $search ? 'datamachine/google-search-console' : 'datamachine/google-analytics';
		$ability          = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		$rows['coverage'] = array_fill_keys(
			array( 'archive', 'events' ),
			array(
				'status'  => 'unavailable',
				'message' => 'Analytics ability not registered.',
			)
		);
		if ( ! $ability ) {
			return $rows;
		}
		$schema = $ability->get_input_schema();
		$limit  = (int) ( $schema['properties']['limit']['maximum'] ?? $schema['properties']['limit']['default'] ?? 1000 );
		$start  = strtotime( "-{$days} days" );
		foreach ( array(
			'archive' => '/location/',
			'events'  => '/events/',
		) as $source => $path ) {
			$args = array(
				'action'     => 'page_stats',
				'start_date' => gmdate( 'Y-m-d', false === $start ? null : $start ),
				'end_date'   => gmdate( 'Y-m-d' ),
				'limit'      => $limit,
			);
			if ( $search ) {
				$args['url_filter'] = 'events.extrachill.com' . $path;
			} else {
				$args['hostname']    = 'events.extrachill.com';
				$args['page_filter'] = $path;
			}
			$result = $ability->execute( $args );
			if ( is_wp_error( $result ) || empty( $result['success'] ) ) {
				$rows['coverage'][ $source ] = array(
					'status'  => 'unavailable',
					'message' => is_wp_error( $result ) ? $result->get_error_message() : ( $result['message'] ?? 'Analytics request failed.' ),
				);
			} else {
				$rows['coverage'][ $source ] = array(
					'status' => count( $result['results'] ?? array() ) >= $limit ? 'limited' : 'available',
					'limit'  => $limit,
				);
				foreach ( $result['results'] ?? array() as $row ) {
					$keys              = $row['keys'] ?? '';
					$path              = wp_parse_url( $row['pagePath'] ?? ( is_array( $keys ) ? ( $keys[0] ?? '' ) : $keys ), PHP_URL_PATH );
					$row['path']       = is_string( $path ) ? $path : '';
					$rows[ $source ][] = $row;
				}
			}
		}
		return $rows;
	}

	/**
	 * Extract only single-event slugs; ignore index and pagination pages.
	 *
	 * @param string $path URL path.
	 * @return string|null Event slug.
	 */
	private function eventSlug( string $path ): ?string {
		return preg_match( '#^/events/([^/]+)/?$#', $path, $matches ) ? rawurldecode( $matches[1] ) : null;
	}

	/**
	 * Resolve the union of GA/GSC slugs in one query, then roll up child terms.
	 *
	 * @param array $rows Event analytics rows.
	 * @param array $locations Reported location terms.
	 * @return array Event slug to unique market slugs.
	 */
	private function getEventMarkets( array $rows, array $locations ): array {
		global $wpdb;

		$slugs = array();
		foreach ( $rows as $row ) {
			$slug = $this->eventSlug( $row['path'] );
			if ( $slug ) {
				$slugs[ $slug ] = $slug;
			}
		}
		if ( ! $slugs ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'location',
				'hide_empty' => false,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$by_id = array();
		foreach ( $terms as $term ) {
			$by_id[ (int) $term->term_id ] = $term;
		}
		$reported = array();
		foreach ( $locations as $term ) {
			$reported[ (int) $term->term_id ] = $term->slug;
		}
		$placeholders = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
		// Internal table identifiers and generated placeholders; all slugs are bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$matches = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.post_name, tt.term_id FROM {$wpdb->posts} p
				JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
				JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
				WHERE p.post_type = 'data_machine_events' AND p.post_status = 'publish'
				AND tt.taxonomy = 'location' AND p.post_name IN ($placeholders)",
				...array_values( $slugs )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$markets = array();
		foreach ( $matches as $match ) {
			$id   = (int) $match->term_id;
			$seen = array();
			while ( isset( $by_id[ $id ] ) && ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				if ( isset( $reported[ $id ] ) ) {
					$markets[ $match->post_name ][ $reported[ $id ] ] = true;
				}
				$id = (int) $by_id[ $id ]->parent;
			}
		}
		return $markets;
	}

	/**
	 * Zero-valued metrics, with optional source breakdowns.
	 *
	 * @param bool $search Whether to use GSC metrics.
	 * @param bool $breakdown Whether to include source breakdowns.
	 * @return array Empty demand metrics.
	 */
	private function emptyDemand( bool $search, bool $breakdown = true ): array {
		$empty = $search ? array(
			'clicks'      => 0,
			'impressions' => 0,
			'position'    => 0.0,
		) : array(
			'sessions'  => 0,
			'pageviews' => 0,
		);
		return $breakdown ? array_merge(
			$empty,
			array(
				'archive' => $empty,
				'events'  => $empty,
			)
		) : $empty;
	}

	/**
	 * Combine source metrics; positions are impression-weighted, never summed.
	 *
	 * @param array $rows Analytics rows grouped by source.
	 * @param array $markets Event slug to market slugs.
	 * @param bool  $search Whether to aggregate GSC metrics.
	 * @return array Demand by location slug.
	 */
	private function aggregateDemand( array $rows, array $markets, bool $search ): array {
		$data = array();
		foreach ( array( 'archive', 'events' ) as $source ) {
			$source_rows = $rows[ $source ];
			foreach ( $source_rows as $row ) {
				$slugs = 'events' === $source
					? array_keys( $markets[ $this->eventSlug( $row['path'] ) ?? '' ] ?? array() )
					: array_filter( array( $this->extractCitySlugFromPath( $row['path'] ) ) );
				foreach ( $slugs as $slug ) {
					$data[ $slug ] ??= $this->emptyDemand( $search );
					foreach ( array( 'total', $source ) as $target ) {
						$metrics =& $data[ $slug ];
						if ( 'total' !== $target ) {
							$metrics =& $data[ $slug ][ $target ];
						}
						if ( $search ) {
							$impressions            = (int) ( $row['impressions'] ?? 0 );
							$total                  = $metrics['impressions'] + $impressions;
							$metrics['position']    = $total > 0 ? ( $metrics['position'] * $metrics['impressions'] + (float) ( $row['position'] ?? 0 ) * $impressions ) / $total : 0.0;
							$metrics['impressions'] = $total;
							$metrics['clicks']     += (int) ( $row['clicks'] ?? 0 );
						} else {
							$metrics['sessions']  += (int) ( $row['sessions'] ?? 0 );
							$metrics['pageviews'] += (int) ( $row['screenPageViews'] ?? 0 );
						}
						unset( $metrics );
					}
				}
			}
		}
		return $data;
	}

	/**
	 * Preserve measured zeroes, but never represent a failed request as zero.
	 *
	 * @param array $data Aggregated metrics.
	 * @param array $coverage Coverage by source.
	 * @return array Metrics with unavailable sources and totals set to null.
	 */
	private function applyCoverage( array $data, array $coverage ): array {
		foreach ( $coverage as $source => $details ) {
			if ( 'unavailable' !== $details['status'] ) {
				continue;
			}
			foreach ( $data[ $source ] as $metric => $value ) {
				$data[ $source ][ $metric ] = null;
				$data[ $metric ]            = null;
			}
		}
		return $data;
	}

	/**
	 * Extract city slug from a GA page path like /location/usa/texas/austin or /location/austin.
	 *
	 * @param string $path Page path.
	 * @return string|null City slug or null.
	 */
	private function extractCitySlugFromPath( string $path ): ?string {
		$path = rtrim( $path, '/' );

		// Skip discovery pages (tonight, this-weekend, this-week).
		if ( preg_match( '/(tonight|this-weekend|this-week)$/', $path ) ) {
			return null;
		}

		// /location/usa/state/city or /location/city.
		if ( preg_match( '#/location/(?:usa/[^/]+/)?([^/]+)$#', $path, $m ) ) {
			return $m[1];
		}

		return null;
	}

	/**
	 * Calculate opportunity score for a location.
	 *
	 * High score = market with strong signals (traffic, impressions, events)
	 * but few venue scrapers. This identifies where adding scrapers would
	 * have the biggest impact.
	 *
	 * @param int   $events Total events.
	 * @param int   $venues Total venues.
	 * @param array $flows  Flow breakdown.
	 * @param array $ga     GA data.
	 * @param array $gsc    GSC data.
	 * @return float Opportunity score.
	 */
	private function calculateOpportunityScore( int $events, int $venues, array $flows, array $ga, array $gsc ): float {
		$scrapers = $flows['venue_scrapers'];
		// Rank on the available signals; coverage identifies missing analytics.
		$sessions    = $ga['sessions'] ?? 0;
		$impressions = $gsc['impressions'] ?? 0;

		// Demand signal: weighted combination of traffic + search interest + existing events.
		$demand = ( $sessions * 5 ) + ( $impressions * 0.5 ) + ( $events * 0.1 );

		// Supply gap: inverse of venue scraper count (diminishing returns).
		// 0 scrapers = multiplier 10, 1 = 5, 2 = 3.3, 5 = 1.7, 10 = 1, 20+ = baseline.
		$supply_gap = 10 / max( 1, $scrapers + 1 );

		return $demand * $supply_gap;
	}
}

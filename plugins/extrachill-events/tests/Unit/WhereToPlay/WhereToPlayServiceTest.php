<?php
/**
 * "Where should my band play?" service: ranking, caps, rate limit, cache,
 * Local Support reuse, analytics and the inquiry handoff (#2251).
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\WhereToPlay\VenueContactDiscovery;
use ExtraChillEvents\Core\WhereToPlay\WhereToPlayService;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Lookups over real artists, rooms and shows, with the service's default collaborators. */
final class WhereToPlayServiceTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const LOCAL_SUPPORT = 'extrachill/artist-query-local-support-candidates';
	private const TRACKER       = 'extrachill/track-analytics-event';
	private const CLIENT        = '203.0.113.5';

	/** @var array<string,int> Artist, city and genre term IDs by slug. */
	private array $terms = array();

	/** @var array<string,int> Venue term IDs by slug. */
	private array $venues = array();

	/** @var array<string,int> Rate-limit counts by window key. */
	private array $counts = array();

	/** @var int[] Venues queued for contact discovery. */
	private array $queued = array();

	/** @var ArrayObject Recorded analytics events. */
	private ArrayObject $tracked;

	/** @var array[] Artists who opted in to Local Support. */
	private array $candidates = array();

	/**
	 * Store the reference act's out-of-town bills and Austin's rooms.
	 *
	 * Ref Band shared bills with Cobill Band and Other Band, and a room with Shared Band.
	 */
	public function set_up(): void {
		$this->enter_events_site();
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/event-types.php';
		foreach ( array( 'Ref Band', 'Cobill Band', 'Other Band', 'Shared Band', 'Local Opener', 'Genre Band', 'Genre Band Two' ) as $name ) {
			$this->terms[ sanitize_title( $name ) ] = $this->create_term( 'artist', $name );
		}
		$this->terms['austin'] = $this->create_city( 'Austin', 'Texas' );
		$this->terms['dallas'] = $this->create_city( 'Dallas', 'Texas' );
		$this->terms['indie']  = $this->create_term( 'genre', 'Indie' );
		$promoter              = $this->create_term( 'promoter', 'Good Promo' );
		foreach ( array(
			'Far Room'           => 'club',
			'Far Club'           => 'club',
			'The Club'           => 'club',
			'The Bar'            => 'bar_gig',
			'The Listening Room' => 'listening_room',
			'The Amphitheater'   => 'amphitheater',
		) as $name => $tier ) {
			$venue_id = $this->create_term( 'venue', $name );
			update_term_meta( $venue_id, '_venue_tier', $tier );
			update_term_meta( $venue_id, VenueContactDiscovery::META_CHECKED_AT, time() );
			$this->venues[ sanitize_title( $name ) ] = $venue_id;
		}

		$this->show( 'far-room', '-60 days', array( 'ref-band', 'cobill-band' ), '', array( 'genre' => $this->terms['indie'] ) );
		$this->show( 'far-club', '-50 days', array( 'ref-band', 'other-band' ), '' );
		$this->show( 'far-club', '-40 days', array( 'shared-band' ), '' );

		$this->show( 'the-club', '-10 days', array( 'local-opener', 'cobill-band' ), 'austin', array( 'promoter' => $promoter ) );
		$this->show( 'the-bar', '-9 days', array( 'shared-band' ) );
		$this->show( 'the-listening-room', '-8 days', array( 'genre-band' ), 'austin', array( 'genre' => $this->terms['indie'] ) );
		$this->show( 'the-listening-room', '-7 days', array( 'genre-band-two' ), 'austin', array( 'genre' => $this->terms['indie'] ) );
		$this->show( 'the-amphitheater', '-6 days', array( 'cobill-band' ) );
		// Shows that do not match the reference act dilute each room's fit, most of all the big room's.
		foreach ( array(
			'the-club'           => 2,
			'the-bar'            => 2,
			'the-listening-room' => 1,
			'the-amphitheater'   => 9,
		) as $slug => $count ) {
			for ( $i = 0; $i < $count; $i++ ) {
				$this->show( $slug, '-20 days', array() );
			}
		}

		$this->tracked = $this->record_ability( self::TRACKER );
		add_filter( 'extrachill_rate_limit_store', array( $this, 'rate_limit_store' ) );
		add_filter( 'pre_as_enqueue_async_action', array( $this, 'record_queued' ), 10, 3 );
	}

	/** Remove the abilities a test registered. */
	public function tear_down(): void {
		foreach ( array( self::TRACKER, self::LOCAL_SUPPORT ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->leave_events_site();
	}

	/** Supply an atomic counter store; production uses the persistent object cache. */
	public function rate_limit_store(): callable {
		return function ( string $key, int $ttl, string $operation ): int {
			$this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + ( 'increment' === $operation ? 1 : 0 );
			return $this->counts[ $key ];
		};
	}

	/**
	 * Record a queued discovery instead of storing it.
	 *
	 * @param mixed  $action Short-circuit value.
	 * @param string $hook   Action hook.
	 * @param array  $args   Action arguments.
	 */
	public function record_queued( $action, string $hook, array $args ) {
		if ( VenueContactDiscovery::HOOK !== $hook ) {
			return $action;
		}
		$this->queued[] = $args[0];
		return 1;
	}

	/** Store one show; `$city` is empty for shows outside the searched cities. */
	private function show( string $venue, string $start, array $artists, string $city = 'austin', array $terms = array() ): int {
		$terms['venue']  = $this->venues[ $venue ];
		$terms['artist'] = array_map( fn( string $slug ): int => $this->terms[ $slug ], $artists );
		if ( '' !== $city ) {
			$terms['location'] = $this->terms[ $city ];
		}
		return $this->create_event( array(), $start, $terms );
	}

	/** Answer Local Support lookups, which belong to a plugin this sandbox does not run. */
	private function register_local_support(): void {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		wp_register_ability(
			self::LOCAL_SUPPORT,
			array(
				'label'               => 'Local Support',
				'description'         => 'Answers candidates for a test.',
				'category'            => 'extrachill-events',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => fn( array $input ): array => array(
					'candidates' => 'booking_intel' === $input['producer'] && 'austin' === $input['scene_slug'] && array( 'indie' ) === $input['genres'] ? $this->candidates : array(),
				),
				'permission_callback' => '__return_true',
			)
		);
		array_pop( $wp_current_filter );
	}

	/** Let one venue take booking inquiries, the way extrachill-booking does. */
	private function enable_booking( string $slug ): void {
		add_filter(
			WhereToPlayService::VENUE_ACTION_FILTER,
			fn( $action, $venue_id ) => $this->venues[ $slug ] === $venue_id ? array(
				'type'  => 'inquiry',
				'label' => 'Send booking inquiry',
				'url'   => 'https://events.example/venue/' . $slug . '/#booking-inquiry',
			) : $action,
			10,
			2
		);
	}

	/** Look up Ref Band in Austin as an anonymous visitor. */
	private function lookup( array $input = array(), array $context = array() ) {
		return ( new WhereToPlayService() )->query(
			$input + array(
				'artist' => 'ref-band',
				'city'   => 'austin',
			),
			$context + array( 'client' => self::CLIENT )
		);
	}

	/** Venue actions by slug. */
	private function actions( array $result ): array {
		return array_column( $result['venues'], 'action', 'slug' );
	}

	public function test_rooms_rank_by_fit_cobill_then_shared_venue_then_genre(): void {
		$result = $this->lookup();

		$this->assertIsArray( $result );
		$this->assertSame( array( 'the-club', 'the-bar', 'the-listening-room', 'the-amphitheater' ), array_column( $result['venues'], 'slug' ) );
		$this->assertSame( 'Ref Band', $result['reference']['name'] );
		$this->assertSame( 'Austin', $result['city']['name'] );

		$club = $result['venues'][0];
		$this->assertSame( 1, $club['comparable_bills'] );
		$this->assertSame( array( 'Good Promo' ), $club['promoters'] );
		$this->assertSame( 'Cobill Band', $club['recent_bills'][0]['artists'][0], 'Similar artists lead the bill line.' );
	}

	public function test_output_carries_no_follower_or_popularity_fields(): void {
		$json = (string) wp_json_encode( $this->lookup() );
		foreach ( array( 'follower', 'popularity', 'listeners', 'fans' ) as $fame ) {
			$this->assertStringNotContainsString( $fame, $json );
		}
	}

	public function test_city_reads_are_bounded_by_window_and_city(): void {
		$this->terms['east-austin'] = $this->create_term( 'location', 'East Austin', $this->terms['austin'] );
		foreach ( array( 'Neighborhood Room', 'Upcoming Room', 'Last Year Room', 'Next Year Room', 'Dallas Room' ) as $name ) {
			$this->venues[ sanitize_title( $name ) ] = $this->create_term( 'venue', $name );
		}
		$this->show( 'neighborhood-room', '-5 days', array( 'cobill-band' ), 'east-austin' );
		$this->show( 'upcoming-room', '+80 days', array( 'cobill-band' ) );
		$this->show( 'last-year-room', '-370 days', array( 'cobill-band' ) );
		$this->show( 'next-year-room', '+95 days', array( 'cobill-band' ) );
		$this->show( 'dallas-room', '-5 days', array( 'cobill-band' ), 'dallas' );

		$slugs = array_column( $this->lookup()['venues'], 'slug' );

		$this->assertContains( 'neighborhood-room', $slugs, 'Neighborhoods count toward their city.' );
		$this->assertContains( 'upcoming-room', $slugs );
		$this->assertSame( array(), array_intersect( array( 'last-year-room', 'next-year-room', 'dallas-room' ), $slugs ) );
	}

	public function test_server_caps_venues_and_acts(): void {
		$this->assertSame( WhereToPlayService::MAX_VENUES, WhereToPlayService::clamp( 500, 8, WhereToPlayService::MAX_VENUES ) );
		$this->assertSame( 1, WhereToPlayService::clamp( -3, 8, WhereToPlayService::MAX_VENUES ) );
		$this->assertSame( 8, WhereToPlayService::clamp( 'lots', 8, WhereToPlayService::MAX_VENUES ) );

		$result = $this->lookup(
			array(
				'venue_limit' => 2,
				'act_limit'   => 1,
			)
		);
		$this->assertCount( 2, $result['venues'] );
		$this->assertCount( 1, $result['acts'] );

		$this->register_local_support();
		for ( $i = 0; $i < 30; $i++ ) {
			$this->candidates[] = array(
				'slug' => 'local-' . $i,
				'name' => 'Local ' . $i,
			);
		}
		$this->assertCount( WhereToPlayService::MAX_ACTS, $this->lookup( array( 'act_limit' => 999 ) )['acts'] );
	}

	public function test_cached_rows_are_recapped(): void {
		$this->lookup( array( 'venue_limit' => 2 ) );
		$key    = WhereToPlayService::cache_key( $this->terms['ref-band'], $this->terms['austin'], 2, 8 );
		$cached = get_transient( $key );
		$this->assertIsArray( $cached );
		$cached['venues'] = array_merge( $cached['venues'], $cached['venues'], $cached['venues'] );
		set_transient( $key, $cached );

		$result = $this->lookup( array( 'venue_limit' => 2 ) );
		$this->assertCount( 2, $result['venues'] );
		$this->assertTrue( $result['cached'] );
	}

	public function test_results_are_cached_per_reference_and_city(): void {
		$first = $this->lookup();
		$this->show( 'the-club', '-3 days', array( 'cobill-band' ) );
		$second = $this->lookup();

		$this->assertFalse( $first['cached'] );
		$this->assertTrue( $second['cached'] );
		$this->assertSame( $first['venues'], $second['venues'], 'A cache hit does not reread the calendar.' );

		$other = $this->lookup( array( 'city' => 'dallas' ) );
		$this->assertFalse( $other['cached'] );
		$this->assertSame( array(), $other['venues'] );
	}

	public function test_errors_are_not_cached(): void {
		$result = $this->lookup( array( 'artist' => 'nobody' ) );
		$this->assertWPError( $result );
		$this->assertSame( 404, $result->get_error_data()['status'] );

		$this->create_term( 'artist', 'Nobody' );
		$this->assertFalse( $this->lookup( array( 'artist' => 'nobody' ) )['cached'], 'The artist resolves as soon as it exists.' );

		$this->assertSame( 'where_to_play_missing_input', $this->lookup( array( 'city' => '' ) )->get_error_code() );
	}

	public function test_lookups_are_counted_per_visitor_or_member(): void {
		$this->lookup();
		$this->lookup( array(), array( 'client' => '198.51.100.9' ) );
		$this->lookup( array(), array( 'user_id' => 42 ) );

		$this->assertSame( array( 1, 1, 1 ), array_values( $this->counts ), 'Each visitor and member has their own bucket.' );
		$this->assertStringNotContainsString( self::CLIENT, (string) wp_json_encode( $this->counts ), 'IPs are hashed in limiter keys.' );
	}

	public function test_over_limit_returns_429_before_any_read(): void {
		global $wpdb;
		add_filter( 'extrachill_rate_limit_store', static fn(): callable => static fn(): int => WhereToPlayService::ANON_LIMIT + 1, 20 );
		$queries = $wpdb->num_queries;
		$result  = $this->lookup();

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertWPError( $result );
		$this->assertSame( 'where_to_play_rate_limited', $result->get_error_code() );
		$this->assertSame( 429, $result->get_error_data()['status'] );
		$this->assertGreaterThan( 0, $result->get_error_data()['retry_after'] );
		$this->assertLessThanOrEqual( WhereToPlayService::RATE_WINDOW, $result->get_error_data()['retry_after'] );
		$this->assertCount( 0, $this->tracked );
	}

	public function test_limiter_outage_fails_closed(): void {
		global $wpdb;
		add_filter( 'extrachill_rate_limit_store', static fn(): callable => static fn(): WP_Error => new WP_Error( 'rate_limit_store_unavailable', 'down' ), 20 );
		$queries = $wpdb->num_queries;
		$result  = $this->lookup();

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	public function test_default_limiter_counts_per_ip_window(): void {
		$service = new WhereToPlayService();
		for ( $i = 0; $i < WhereToPlayService::ANON_LIMIT; $i++ ) {
			$this->assertTrue( $service->admit( array( 'client' => self::CLIENT ) ) );
		}
		$blocked = $service->admit( array( 'client' => self::CLIENT ) );
		$this->assertWPError( $blocked );
		$this->assertSame( 429, $blocked->get_error_data()['status'] );
		$this->assertTrue( $service->admit( array( 'client' => '198.51.100.9' ) ), 'Another IP has its own bucket.' );
		$this->assertTrue( $service->admit( array( 'trusted' => true ) ), 'WP-CLI skips the limiter.' );

		for ( $i = 0; $i <= WhereToPlayService::ANON_LIMIT; $i++ ) {
			$this->assertTrue( $service->admit( array( 'user_id' => 42 ) ), 'Members get a higher limit.' );
		}
	}

	public function test_booking_enabled_venue_gets_inquiry_handoff(): void {
		$this->enable_booking( 'the-bar' );

		$actions = $this->actions( $this->lookup() );

		$this->assertCount( 4, $actions );
		$this->assertSame( 'inquiry', $actions['the-bar']['type'] );
		$this->assertSame( 'Send booking inquiry', $actions['the-bar']['label'] );
		$this->assertStringContainsString( '#booking-inquiry', $actions['the-bar']['url'] );
		$this->assertSame( 'claim', $actions['the-club']['type'] );
		$this->assertSame( 'Tell this venue about Extra Chill', $actions['the-club']['label'] );
		$this->assertSame( get_term_link( $this->venues['the-club'] ), $actions['the-club']['url'] );
		$this->assertSame( 1, $this->tracked[0]['event_data']['inquiry_ready'] );
	}

	public function test_actions_resolve_after_the_cache(): void {
		$this->lookup();
		$this->enable_booking( 'the-club' );

		$result = $this->lookup();
		$this->assertTrue( $result['cached'] );
		$this->assertSame( 'inquiry', $result['venues'][0]['action']['type'], 'Turning booking on is visible without a cache flush.' );
	}

	public function test_malformed_handoff_falls_back_to_claim_path(): void {
		$redirect = array(
			'type' => 'redirect',
			'url'  => 'https://evil.example',
		);
		foreach ( array( null, 'inquiry', array( 'type' => 'inquiry' ), $redirect ) as $bad ) {
			$filter = static fn() => $bad;
			add_filter( WhereToPlayService::VENUE_ACTION_FILTER, $filter );
			$this->assertSame( 'claim', $this->lookup()['venues'][0]['action']['type'] );
			remove_filter( WhereToPlayService::VENUE_ACTION_FILTER, $filter );
		}
	}

	public function test_local_support_candidates_join_and_are_flagged(): void {
		$this->register_local_support();
		$this->candidates = array(
			array(
				'slug'      => 'local-opener',
				'name'      => 'Local Opener',
				'permalink' => 'https://artist.example/local-opener/',
			),
			array(
				'slug' => 'new-local',
				'name' => 'New Local',
			),
		);

		$acts = array_column( $this->lookup()['acts'], null, 'slug' );

		$this->assertTrue( $acts['local-opener']['local_support'] );
		$this->assertSame( 1, $acts['local-opener']['shared_rooms'] );
		$this->assertSame( 'https://artist.example/local-opener/', $acts['local-opener']['url'] );
		$this->assertTrue( $acts['new-local']['local_support'] );
		$this->assertFalse( $acts['shared-band']['local_support'] );
		$this->assertArrayNotHasKey( 'ref-band', $acts, 'The reference artist is never suggested.' );
		$this->assertSame( 'cobill-band', array_key_first( $acts ), 'Co-billed acts lead.' );
	}

	public function test_lookup_is_tracked_without_personal_data(): void {
		$this->lookup( array(), array( 'surface' => 'page' ) );
		$this->lookup( array(), array( 'surface' => 'page' ) );

		$this->assertCount( 2, $this->tracked );
		$this->assertSame( 'booking_intel_lookup', $this->tracked[0]['event_type'] );
		$data = $this->tracked[0]['event_data'];
		$this->assertSame(
			array( 'reference_type', 'artist_term_id', 'city_term_id', 'venue_count', 'act_count', 'inquiry_ready', 'contact_ready', 'cached', 'surface' ),
			array_keys( $data )
		);
		$this->assertSame( $this->terms['ref-band'], $data['artist_term_id'] );
		$this->assertSame( $this->terms['austin'], $data['city_term_id'] );
		$this->assertSame( 4, $data['venue_count'] );
		$this->assertSame( 'page', $data['surface'] );
		$this->assertFalse( $data['cached'] );
		$this->assertTrue( $this->tracked[1]['event_data']['cached'] );
		$this->assertStringNotContainsString( self::CLIENT, (string) wp_json_encode( $this->tracked->getArrayCopy() ) );
	}

	public function test_action_precedence_is_inquiry_then_contact_then_claim(): void {
		update_term_meta( $this->venues['the-club'], VenueContactDiscovery::META_EMAIL, 'booking@theclub.example' );
		update_term_meta( $this->venues['the-club'], VenueContactDiscovery::META_URL, 'https://theclub.example/booking' );
		update_term_meta( $this->venues['the-bar'], VenueContactDiscovery::META_EMAIL, 'booking@thebar.example' );
		update_term_meta( $this->venues['the-listening-room'], VenueContactDiscovery::META_URL, 'https://listening.example/book-a-show' );
		$this->enable_booking( 'the-bar' );

		$actions = $this->actions( $this->lookup() );

		$this->assertSame( 'inquiry', $actions['the-bar']['type'], 'Booking inquiry beats a discovered contact.' );
		$this->assertArrayNotHasKey( 'contact_type', $actions['the-bar'] );

		$this->assertSame( 'contact', $actions['the-club']['type'] );
		$this->assertSame( 'Contact for booking', $actions['the-club']['label'] );
		$this->assertSame( 'mailto:booking@theclub.example', $actions['the-club']['url'], 'Email is preferred over the booking page.' );
		$this->assertSame( 'email', $actions['the-club']['contact_type'] );

		$this->assertSame( 'contact', $actions['the-listening-room']['type'] );
		$this->assertSame( 'https://listening.example/book-a-show', $actions['the-listening-room']['url'] );
		$this->assertSame( 'url', $actions['the-listening-room']['contact_type'] );

		$claim = $actions['the-amphitheater'];
		$this->assertSame( array( 'type', 'label', 'url', 'claim_url' ), array_keys( $claim ), 'Venues with neither keep the fallback exactly.' );
		$this->assertSame( 'claim', $claim['type'] );
		$this->assertSame( get_term_link( $this->venues['the-amphitheater'] ), $claim['url'] );

		$this->assertSame( 1, $this->tracked[0]['event_data']['inquiry_ready'] );
		$this->assertSame( 2, $this->tracked[0]['event_data']['contact_ready'] );
	}

	public function test_contact_keeps_the_claim_link_and_rejects_bad_values(): void {
		$fallback = array(
			'type'      => 'claim',
			'label'     => 'Tell this venue about Extra Chill',
			'url'       => 'https://events.example/venue/x/',
			'claim_url' => 'https://docs.example/managing-a-venue/',
		);
		$action   = WhereToPlayService::contact_action( array( 'email' => 'Booking@Venue.com' ), $fallback );
		$this->assertSame( 'mailto:booking@venue.com', $action['url'] );
		$this->assertSame( 'https://docs.example/managing-a-venue/', $action['claim_url'] );

		$this->assertNull( WhereToPlayService::contact_action( array( 'email' => 'not-an-email' ), $fallback ) );
		$this->assertNull( WhereToPlayService::contact_action( array( 'url' => 'javascript:alert(1)' ), $fallback ) );
		$this->assertNull( WhereToPlayService::contact_action( array(), $fallback ) );
	}

	public function test_unchecked_and_stale_venues_are_queued_and_capped(): void {
		$this->lookup();
		$this->assertSame( array(), $this->queued, 'Fresh checks queue nothing.' );

		delete_term_meta( $this->venues['the-club'], VenueContactDiscovery::META_CHECKED_AT );
		update_term_meta( $this->venues['the-bar'], VenueContactDiscovery::META_CHECKED_AT, time() - 91 * DAY_IN_SECONDS );
		update_term_meta( $this->venues['the-listening-room'], VenueContactDiscovery::META_CHECKED_AT, time() - 10 * DAY_IN_SECONDS );
		delete_term_meta( $this->venues['the-amphitheater'], VenueContactDiscovery::META_CHECKED_AT );
		$this->lookup();
		$this->assertSame( array( $this->venues['the-club'], $this->venues['the-bar'], $this->venues['the-amphitheater'] ), $this->queued );

		$this->queued = array();
		$this->enable_booking( 'the-club' );
		$this->lookup();
		$this->assertSame( array( $this->venues['the-bar'], $this->venues['the-amphitheater'] ), $this->queued, 'Booking-enabled venues never need discovery.' );

		$contacts = array_fill( 1, 10, array( 'checked_at' => 0 ) );
		$this->assertCount( VenueContactDiscovery::SCHEDULE_CAP, VenueContactDiscovery::due( $contacts, time() ) );
	}
}

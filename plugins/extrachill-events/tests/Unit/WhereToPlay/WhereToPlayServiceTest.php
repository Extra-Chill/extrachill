<?php
/**
 * "Where should my band play?" service: ranking, caps, rate limit, cache,
 * Local Support reuse, analytics and the inquiry handoff (#2251).
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Core\WhereToPlay;

// phpcs:disable WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile

if ( ! function_exists( __NAMESPACE__ . '\\sanitize_key' ) ) {
	/** Namespaced double: lowercase key. */
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayRanker.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayGraph.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayService.php';

/** In-memory events graph for one artist + city fixture. */
final class WhereToPlayFakeGraph implements WhereToPlayGraphInterface {

	/** @var array<string,int> Call counts by method. */
	public array $calls = array();

	/** @var array<int,array<string,array>> event_id => taxonomy => terms. */
	public array $terms = array();

	/** @var array<int,array> City events. */
	public array $city_events = array();

	/** @var array<int,int> Venue show counts. */
	public array $counts = array();

	/** @var array<int,array> Venue details. */
	public array $details = array();

	/** @var array Last city_events() arguments. */
	public array $city_args = array();

	public function __construct() {
		$t = static fn( int $id, string $slug ) => array(
			$id => array(
				'term_id' => $id,
				'name'    => ucwords( str_replace( '-', ' ', $slug ) ),
				'slug'    => $slug,
			),
		);

		// Reference artist 1 played out of town with artist 2 (co-bill) and 3.
		$this->terms[500] = array(
			'artist' => $t( 1, 'ref-band' ) + $t( 2, 'cobill-band' ),
			'venue'  => $t( 900, 'far-room' ),
			'genre'  => $t( 50, 'indie' ),
		);
		$this->terms[501] = array(
			'artist' => $t( 1, 'ref-band' ) + $t( 3, 'other-band' ),
			'venue'  => $t( 901, 'far-club' ),
		);

		// City bills: co-bill at 10, shared-venue act at 20, genre at 30, co-bill at a big room 40.
		$this->terms[600] = array(
			'artist'   => $t( 2, 'cobill-band' ) + $t( 7, 'local-opener' ),
			'venue'    => $t( 10, 'the-club' ),
			'promoter' => $t( 70, 'good-promo' ),
		);
		$this->terms[601] = array(
			'artist' => $t( 4, 'shared-band' ),
			'venue'  => $t( 20, 'the-bar' ),
		);
		$this->terms[602] = array(
			'artist' => $t( 8, 'genre-band' ),
			'venue'  => $t( 30, 'the-listening-room' ),
			'genre'  => $t( 50, 'indie' ),
		);
		$this->terms[604] = array(
			'artist' => $t( 9, 'genre-band-two' ),
			'venue'  => $t( 30, 'the-listening-room' ),
			'genre'  => $t( 50, 'indie' ),
		);
		$this->terms[603] = array(
			'artist' => $t( 2, 'cobill-band' ),
			'venue'  => $t( 40, 'the-amphitheater' ),
		);

		foreach ( array( 600, 601, 602, 603, 604 ) as $id ) {
			$this->city_events[ $id ] = array(
				'event_id' => $id,
				'title'    => 'Show ' . $id,
				'start'    => '2030-01-01 20:00:00',
				'url'      => 'https://events.example/event-' . $id . '/',
			);
		}

		$this->counts  = array(
			10 => 3,
			20 => 3,
			30 => 3,
			40 => 300,
		);
		$this->details = array(
			10 => $this->detail( 'The Club', 'the-club', 'club' ),
			20 => $this->detail( 'The Bar', 'the-bar', 'bar_gig' ),
			30 => $this->detail( 'The Listening Room', 'the-listening-room', 'listening_room' ),
			40 => $this->detail( 'The Amphitheater', 'the-amphitheater', 'amphitheater' ),
		);
	}

	private function detail( string $name, string $slug, string $tier ): array {
		return array(
			'name' => $name,
			'slug' => $slug,
			'url'  => 'https://events.example/venue/' . $slug . '/',
			'tier' => $tier,
		);
	}

	private function hit( string $method ): void {
		$this->calls[ $method ] = ( $this->calls[ $method ] ?? 0 ) + 1;
	}

	public function resolve_artist( string $slug ): ?array {
		$this->hit( __FUNCTION__ );
		return 'ref-band' === $slug ? array(
			'term_id' => 1,
			'name'    => 'Ref Band',
			'slug'    => 'ref-band',
		) : null;
	}

	public function resolve_city( string $slug ): ?array {
		$this->hit( __FUNCTION__ );
		$cities = array(
			'austin' => 100,
			'dallas' => 200,
		);
		return isset( $cities[ $slug ] ) ? array(
			'term_id'  => $cities[ $slug ],
			'name'     => ucfirst( $slug ),
			'slug'     => $slug,
			'term_ids' => array( $cities[ $slug ], $cities[ $slug ] + 1 ),
		) : null;
	}

	public function reference_events( int $artist_id, string $since, string $until, int $limit ): array {
		$this->hit( __FUNCTION__ );
		return array( 500, 501 );
	}

	public function event_terms( array $event_ids, string $taxonomy ): array {
		$this->hit( __FUNCTION__ );
		$out = array();
		foreach ( $event_ids as $id ) {
			if ( isset( $this->terms[ $id ][ $taxonomy ] ) ) {
				$out[ $id ] = $this->terms[ $id ][ $taxonomy ];
			}
		}
		return $out;
	}

	public function shared_venue_artists( array $venue_ids, string $since, string $until, array $exclude, int $limit ): array {
		$this->hit( __FUNCTION__ );
		return array( 4 );
	}

	public function city_events( array $location_ids, string $since, string $until, array $artist_ids, array $genre_ids, int $limit ): array {
		$this->hit( __FUNCTION__ );
		$this->city_args = compact( 'location_ids', 'since', 'until', 'artist_ids', 'genre_ids', 'limit' );
		return 100 === $location_ids[0] ? $this->city_events : array();
	}

	public function venue_show_counts( array $venue_ids, string $since, string $until ): array {
		$this->hit( __FUNCTION__ );
		return array_intersect_key( $this->counts, array_flip( $venue_ids ) );
	}

	public function venue_details( array $venue_ids ): array {
		$this->hit( __FUNCTION__ );
		return array_intersect_key( $this->details, array_flip( $venue_ids ) );
	}

	public function artist_urls( array $artist_ids ): array {
		$this->hit( __FUNCTION__ );
		$out = array();
		foreach ( $artist_ids as $id ) {
			$out[ $id ] = 'https://events.example/artist/' . $id . '/';
		}
		return $out;
	}
}

/** Service behavior over the fake graph. */
final class WhereToPlayServiceTest extends \BookingTestCase {

	private WhereToPlayFakeGraph $graph;

	/** @var array<string,array> */
	private array $cache = array();

	/** @var array[] */
	private array $tracked = array();

	/** @var array[] */
	private array $limiter_calls = array();

	/** @var mixed */
	private $limiter_result = true;

	/** @var array[] */
	private array $local_support = array();

	/** @var callable|null */
	private $venue_action = null;

	/** @var array<int,array> Discovered contacts by venue ID. */
	private array $contacts = array();

	/** @var array[] Discovery scheduling calls. */
	private array $scheduled = array();

	protected function setUp(): void {
		parent::setUp();
		$this->graph                                  = new WhereToPlayFakeGraph();
		$GLOBALS['extrachill_rate_limit_test_counts'] = array();
	}

	private function service( array $overrides = array() ): WhereToPlayService {
		return new WhereToPlayService(
			$overrides + array(
				'graph'         => $this->graph,
				'cache_get'     => fn( string $key ) => $this->cache[ $key ] ?? false,
				'cache_set'     => function ( string $key, array $value, int $ttl ): void {
					$this->cache[ $key ] = $value;
				},
				'limiter'       => function ( string $key, int $limit, int $window ) {
					$this->limiter_calls[] = compact( 'key', 'limit', 'window' );
					return $this->limiter_result;
				},
				'tracker'       => function ( array $data ): void {
					$this->tracked[] = $data;
				},
				'local_support' => fn( string $city, array $genres ) => $this->local_support,
				'venue_action'  => fn( int $venue_id, array $fallback ) => $this->venue_action ? ( $this->venue_action )( $venue_id, $fallback ) : $fallback,
				'venue_contact' => fn( int $venue_id ) => $this->contacts[ $venue_id ] ?? array( 'checked_at' => strtotime( '2030-05-01 00:00:00 UTC' ) ),
				'schedule_contacts' => function ( array $venue_ids ): void {
					$this->scheduled[] = $venue_ids;
				},
				'now'           => static fn(): int => strtotime( '2030-06-01 00:00:00 UTC' ),
			)
		);
	}

	private function lookup( array $input = array(), array $context = array() ) {
		return $this->service()->query(
			$input + array(
				'artist' => 'ref-band',
				'city'   => 'austin',
			),
			$context + array( 'client' => '203.0.113.5' )
		);
	}

	public function test_rooms_rank_by_fit_cobill_then_shared_venue_then_genre(): void {
		$result = $this->lookup();

		$this->assertIsArray( $result );
		$this->assertSame( array( 'the-club', 'the-bar', 'the-listening-room', 'the-amphitheater' ), array_column( $result['venues'], 'slug' ) );
		$this->assertSame( 'Ref Band', $result['reference']['name'] );
		$this->assertSame( 'Austin', $result['city']['name'] );

		$club = $result['venues'][0];
		$this->assertSame( 1, $club['comparable_bills'] );
		$this->assertSame( array( 'good-promo' ), array_map( 'strtolower', str_replace( ' ', '-', $club['promoters'] ) ) );
		$this->assertSame( 'Cobill Band', $club['recent_bills'][0]['artists'][0], 'Similar artists lead the bill line.' );
	}

	public function test_output_carries_no_follower_or_popularity_fields(): void {
		$json = (string) wp_json_encode( $this->lookup() );
		foreach ( array( 'follower', 'popularity', 'listeners', 'fans' ) as $fame ) {
			$this->assertStringNotContainsString( $fame, $json );
		}
	}

	public function test_city_reads_are_bounded_by_window_city_and_cap(): void {
		$this->lookup();
		$args = $this->graph->city_args;

		$this->assertSame( array( 100, 101 ), $args['location_ids'] );
		$this->assertSame( '2029-06-01 00:00:00', $args['since'] );
		$this->assertSame( '2030-08-30 00:00:00', $args['until'] );
		$this->assertSame( WhereToPlayService::CITY_EVENT_CAP, $args['limit'] );
		$this->assertEqualsCanonicalizing( array( 1, 2, 3, 4 ), $args['artist_ids'] );
		$this->assertSame( array( 50 ), $args['genre_ids'] );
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

		$this->local_support = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$this->local_support[] = array(
				'slug' => 'local-' . $i,
				'name' => 'Local ' . $i,
			);
		}
		$this->cache = array();
		$result      = $this->lookup( array( 'act_limit' => 999 ) );
		$this->assertCount( WhereToPlayService::MAX_ACTS, $result['acts'] );
	}

	public function test_cached_rows_are_recapped(): void {
		$full = $this->lookup( array( 'venue_limit' => 2 ) );
		$key  = WhereToPlayService::cache_key( 1, 100, 2, 8 );

		$this->assertArrayHasKey( $key, $this->cache );
		$this->cache[ $key ]['venues'] = array_merge( $full['venues'], $full['venues'], $full['venues'] );

		$result = $this->lookup( array( 'venue_limit' => 2 ) );
		$this->assertCount( 2, $result['venues'] );
		$this->assertTrue( $result['cached'] );
	}

	public function test_results_are_cached_per_reference_and_city(): void {
		$first = $this->lookup();
		$calls = $this->graph->calls['city_events'];

		$second = $this->lookup();
		$this->assertFalse( $first['cached'] );
		$this->assertTrue( $second['cached'] );
		$this->assertSame( $calls, $this->graph->calls['city_events'], 'A cache hit runs no graph reads.' );

		$other = $this->lookup( array( 'city' => 'dallas' ) );
		$this->assertFalse( $other['cached'] );
		$this->assertNotSame( WhereToPlayService::cache_key( 1, 100, 8, 8 ), WhereToPlayService::cache_key( 1, 200, 8, 8 ) );
	}

	public function test_errors_are_not_cached(): void {
		$result = $this->lookup( array( 'artist' => 'nobody' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->cache );

		$missing = $this->lookup( array( 'city' => '' ) );
		$this->assertSame( 'where_to_play_missing_input', $missing->get_error_code() );
	}

	public function test_anonymous_lookups_are_rate_limited_per_ip(): void {
		$this->lookup();
		$this->assertSame( WhereToPlayService::ANON_LIMIT, $this->limiter_calls[0]['limit'] );
		$this->assertSame( WhereToPlayService::RATE_WINDOW, $this->limiter_calls[0]['window'] );
		$this->assertStringStartsWith( 'ec_wtp_ip:', $this->limiter_calls[0]['key'] );
		$this->assertStringNotContainsString( '203.0.113.5', $this->limiter_calls[0]['key'], 'IPs are hashed in limiter keys.' );

		$this->lookup( array(), array( 'client' => '198.51.100.9' ) );
		$this->assertNotSame( $this->limiter_calls[0]['key'], $this->limiter_calls[1]['key'] );

		$this->lookup( array(), array( 'user_id' => 42 ) );
		$this->assertSame( 'ec_wtp_user:42', $this->limiter_calls[2]['key'] );
		$this->assertSame( WhereToPlayService::USER_LIMIT, $this->limiter_calls[2]['limit'] );
	}

	public function test_over_limit_returns_429_before_any_read(): void {
		$this->limiter_result = 120;
		$result               = $this->lookup();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'where_to_play_rate_limited', $result->get_error_code() );
		$this->assertSame( 429, $result->get_error_data()['status'] );
		$this->assertSame( 120, $result->get_error_data()['retry_after'] );
		$this->assertSame( array(), $this->graph->calls );
		$this->assertSame( array(), $this->tracked );
	}

	public function test_limiter_outage_fails_closed(): void {
		$this->limiter_result = new \WP_Error( 'rate_limit_store_unavailable', 'down' );
		$result               = $this->lookup();
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->graph->calls );
	}

	public function test_default_limiter_counts_per_ip_window(): void {
		$service = $this->service( array( 'limiter' => array( WhereToPlayService::class, 'default_limiter' ) ) );
		for ( $i = 0; $i < WhereToPlayService::ANON_LIMIT; $i++ ) {
			$this->assertTrue( $service->admit( array( 'client' => '203.0.113.5' ) ) );
		}
		$blocked = $service->admit( array( 'client' => '203.0.113.5' ) );
		$this->assertInstanceOf( \WP_Error::class, $blocked );
		$this->assertSame( 429, $blocked->get_error_data()['status'] );
		$this->assertTrue( $service->admit( array( 'client' => '198.51.100.9' ) ), 'Another IP has its own bucket.' );
		$this->assertTrue( $service->admit( array( 'trusted' => true ) ), 'WP-CLI skips the limiter.' );
	}

	public function test_booking_enabled_venue_gets_inquiry_handoff(): void {
		$this->venue_action = static function ( int $venue_id, array $fallback ) {
			return 20 === $venue_id ? array(
				'type'  => 'inquiry',
				'label' => 'Send booking inquiry',
				'url'   => 'https://events.example/venue/the-bar/?ec_from=where-to-play#booking-inquiry',
			) : $fallback;
		};

		$result  = $this->lookup();
		$by_slug = array_column( $result['venues'], 'action', 'slug' );

		$this->assertSame( 'inquiry', $by_slug['the-bar']['type'] );
		$this->assertSame( 'Send booking inquiry', $by_slug['the-bar']['label'] );
		$this->assertStringContainsString( '#booking-inquiry', $by_slug['the-bar']['url'] );
		$this->assertSame( 'claim', $by_slug['the-club']['type'] );
		$this->assertSame( 'Tell this venue about Extra Chill', $by_slug['the-club']['label'] );
		$this->assertSame( 'https://events.example/venue/the-club/', $by_slug['the-club']['url'] );
		$this->assertCount( 4, $by_slug );
		$this->assertSame( 1, $this->tracked[0]['inquiry_ready'] );
	}

	public function test_actions_resolve_after_the_cache(): void {
		$this->lookup();
		$this->venue_action = static fn( int $venue_id, array $fallback ) => array(
			'type' => 'inquiry',
			'url'  => 'https://events.example/inquiry/' . $venue_id,
		);

		$result = $this->lookup();
		$this->assertTrue( $result['cached'] );
		$this->assertSame( 'inquiry', $result['venues'][0]['action']['type'], 'Turning booking on is visible without a cache flush.' );
	}

	public function test_malformed_handoff_falls_back_to_claim_path(): void {
		foreach ( array( null, 'inquiry', array( 'type' => 'inquiry' ), array( 'type' => 'redirect', 'url' => 'https://evil.example' ) ) as $bad ) {
			$this->venue_action = static fn() => $bad;
			$this->cache        = array();
			$result             = $this->lookup();
			$this->assertSame( 'claim', $result['venues'][0]['action']['type'] );
		}
	}

	public function test_default_venue_action_uses_the_booking_filter(): void {
		add_filter(
			WhereToPlayService::VENUE_ACTION_FILTER,
			static fn( $action, $venue_id ) => 10 === $venue_id ? array(
				'type' => 'inquiry',
				'url'  => 'https://events.example/x#booking-inquiry',
			) : $action,
			10,
			2
		);
		$service = $this->service( array( 'venue_action' => array( WhereToPlayService::class, 'default_venue_action' ) ) );

		$this->assertSame( 'inquiry', $service->resolve_action( array( 'venue_id' => 10, 'url' => 'u' ) )['type'] );
		$this->assertSame( 'claim', $service->resolve_action( array( 'venue_id' => 11, 'url' => 'u' ) )['type'] );
	}

	public function test_local_support_candidates_join_and_are_flagged(): void {
		$this->local_support = array(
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
		$this->assertSame(
			array( 'reference_type', 'artist_term_id', 'city_term_id', 'venue_count', 'act_count', 'inquiry_ready', 'contact_ready', 'cached', 'surface' ),
			array_keys( $this->tracked[0] )
		);
		$this->assertSame( 'page', $this->tracked[0]['surface'] );
		$this->assertFalse( $this->tracked[0]['cached'] );
		$this->assertTrue( $this->tracked[1]['cached'] );
		$this->assertStringNotContainsString( '203.0.113.5', (string) wp_json_encode( $this->tracked ) );
	}

	public function test_action_precedence_is_inquiry_then_contact_then_claim(): void {
		$checked              = strtotime( '2030-05-01 00:00:00 UTC' );
		$this->contacts[10]   = array(
			'email'      => 'booking@theclub.example',
			'url'        => 'https://theclub.example/booking',
			'checked_at' => $checked,
		);
		$this->contacts[20]   = array(
			'email'      => 'booking@thebar.example',
			'checked_at' => $checked,
		);
		$this->contacts[30]   = array(
			'url'        => 'https://listening.example/book-a-show',
			'checked_at' => $checked,
		);
		$this->venue_action = static fn( int $venue_id, array $fallback ) => 20 === $venue_id ? array(
			'type'  => 'inquiry',
			'label' => 'Send booking inquiry',
			'url'   => 'https://events.example/venue/the-bar/#booking-inquiry',
		) : $fallback;

		$by_slug = array_column( $this->lookup()['venues'], 'action', 'slug' );

		$this->assertSame( 'inquiry', $by_slug['the-bar']['type'], 'Booking inquiry beats a discovered contact.' );
		$this->assertArrayNotHasKey( 'contact_type', $by_slug['the-bar'] );

		$this->assertSame( 'contact', $by_slug['the-club']['type'] );
		$this->assertSame( 'Contact for booking', $by_slug['the-club']['label'] );
		$this->assertSame( 'mailto:booking@theclub.example', $by_slug['the-club']['url'], 'Email is preferred over the booking page.' );
		$this->assertSame( 'email', $by_slug['the-club']['contact_type'] );

		$this->assertSame( 'contact', $by_slug['the-listening-room']['type'] );
		$this->assertSame( 'https://listening.example/book-a-show', $by_slug['the-listening-room']['url'] );
		$this->assertSame( 'url', $by_slug['the-listening-room']['contact_type'] );

		$this->assertSame(
			array(
				'type'      => 'claim',
				'label'     => 'Tell this venue about Extra Chill',
				'url'       => 'https://events.example/venue/the-amphitheater/',
				'claim_url' => '',
			),
			$by_slug['the-amphitheater'],
			'Venues with neither keep the fallback exactly.'
		);

		$this->assertSame( 1, $this->tracked[0]['inquiry_ready'] );
		$this->assertSame( 2, $this->tracked[0]['contact_ready'] );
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

	public function test_unchecked_and_stale_venues_are_scheduled_once_per_lookup_and_capped(): void {
		$now                = strtotime( '2030-06-01 00:00:00 UTC' );
		$this->contacts[10] = array( 'checked_at' => 0 );
		$this->contacts[20] = array( 'checked_at' => $now - 91 * 86400 );
		$this->contacts[30] = array( 'checked_at' => $now - 10 * 86400 );
		$this->contacts[40] = array();

		$this->lookup();
		$this->assertSame( array( array( 10, 20, 40 ) ), $this->scheduled );

		$this->scheduled    = array();
		$this->venue_action = static fn( int $venue_id, array $fallback ) => 10 === $venue_id ? array(
			'type' => 'inquiry',
			'url'  => 'https://events.example/inquiry/10',
		) : $fallback;
		$this->lookup();
		$this->assertSame( array( array( 20, 40 ) ), $this->scheduled, 'Booking-enabled venues never need discovery.' );

		$this->contacts  = array();
		$this->scheduled = array();
		$this->lookup();
		$this->assertSame( array(), $this->scheduled, 'Fresh checks schedule nothing.' );

		for ( $id = 1; $id <= 10; $id++ ) {
			$contacts[ $id ] = array( 'checked_at' => 0 );
		}
		$this->assertCount( VenueContactDiscovery::SCHEDULE_CAP, VenueContactDiscovery::due( $contacts, $now ) );
	}
}

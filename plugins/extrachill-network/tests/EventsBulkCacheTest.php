<?php
/**
 * Events upcoming counts and Community stats served from their warm caches.
 *
 * @package ExtraChillNetwork
 */

use ExtraChillNetwork\NetworkStats\Providers\CommunityStatsProvider;

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class EventsBulkCacheTest extends WP_UnitTestCase {
	use NetworkSiteFixtures;

	private const ROWS = array(
		array(
			'slug'    => 'first',
			'term_id' => 10,
			'count'   => 3,
			'url'     => 'https://events.test/first',
		),
		array(
			'slug'    => 'second',
			'term_id' => 11,
			'count'   => 5,
			'url'     => 'https://events.test/second',
		),
	);

	/**
	 * Query params of each bulk request.
	 *
	 * @var array[]
	 */
	private array $bulk_queries = array();

	protected static function network_site_keys(): array {
		return array( 'events' );
	}

	/** Answer the Events-owned bulk route, which this site forwards to the Events site. */
	private function answer_bulk_route( $answer ): void {
		add_filter(
			'rest_pre_dispatch',
			function ( $result, $server, $request ) use ( $answer ) {
				if ( '/extrachill/v1/events/upcoming-counts' !== $request->get_route() ) {
					return $result;
				}
				$this->bulk_queries[] = $request->get_query_params();
				return is_wp_error( $answer ) ? $answer : new WP_REST_Response( $answer );
			},
			10,
			3
		);
	}

	/** Assert the lifetime of a transient on the current blog. */
	private function assert_transient_ttl( int $ttl, string $key ): void {
		$this->assertSame( $ttl, $this->transient_lifetimes[ $key ] ?? null, $key );
	}

	public function test_one_bulk_fetch_answers_every_term_of_a_taxonomy(): void {
		$this->answer_bulk_route( self::ROWS );

		$this->assertSame( 3, extrachill_get_events_upcoming_count_via_api( 'first', 'artist' )['count'], 'Cold first term resolved.' );
		$this->assertSame( 5, extrachill_get_events_upcoming_count_via_api( 'second', 'artist' )['count'], 'Second term resolved from bulk.' );
		$this->assertNull( extrachill_get_events_upcoming_count_via_api( 'missing', 'artist' ), 'Missing term is a warm negative.' );
		$this->assertSame( array( array( 'taxonomy' => 'artist' ) ), $this->bulk_queries, 'One bulk fetch per taxonomy, without slug or limit.' );
		$this->assert_blog_context( 1, 0, 'Origin blog restored.' );

		$this->on_site(
			'events',
			function (): void {
				$this->assertSame( self::ROWS, get_transient( 'ec_upcoming_counts_artist' ), 'Warmer shape and Events namespace retained.' );
				$this->assert_transient_ttl( 6 * HOUR_IN_SECONDS, 'ec_upcoming_counts_artist' );
			}
		);
		$this->assertFalse( get_transient( 'ec_upcoming_counts_artist' ), 'The cache is not written on the origin site.' );
	}

	public function test_an_empty_taxonomy_stays_warm(): void {
		$this->answer_bulk_route( array() );

		$this->assertNull( extrachill_get_events_upcoming_count_via_api( 'missing', 'venue' ) );
		$this->assertNull( extrachill_get_events_upcoming_count_via_api( 'other', 'venue' ) );
		$this->assertCount( 1, $this->bulk_queries );
	}

	public function test_a_throttled_fetch_backs_off(): void {
		$this->answer_bulk_route( new WP_Error( 'throttled', 'Too many requests.', array( 'status' => 429 ) ) );

		$this->assertNull( extrachill_get_events_upcoming_count_via_api( 'first', 'festival' ) );
		$this->assertNull( extrachill_get_events_upcoming_count_via_api( 'second', 'festival' ) );
		$this->assertCount( 1, $this->bulk_queries, 'Throttle backoff prevents another fetch.' );
		$this->assert_transient_ttl( 2 * MINUTE_IN_SECONDS, 'ec_events_loopback_backoff' );
	}

	public function test_community_stats_survive_the_request_memo(): void {
		$requests = array();
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests ) {
				$requests[] = array( $args['headers']['Host'], $url );
				return array(
					'headers'  => array(),
					'body'     => '{"users":42}',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
		$provider = new class( 'members', 'Members', 600 ) extends CommunityStatsProvider {
			protected function field(): string {
				return 'users';
			}
		};
		CommunityStatsProvider::reset_payload();

		$this->assertSame( 42, $provider->value(), 'Community stats resolve.' );
		CommunityStatsProvider::reset_payload();
		$this->assertSame( 42, $provider->value(), 'Community stats survive a per-request memo reset.' );
		CommunityStatsProvider::reset_payload();

		$this->assertSame(
			array( array( 'community.extrachill.com', 'https://127.0.0.1/wp-json/extrachill/v1/community/stats' ) ),
			$requests,
			'The transient skips a second cross-site request.'
		);
		$this->assert_transient_ttl( 10 * MINUTE_IN_SECONDS, 'ec_community_stats_2' );
	}
}

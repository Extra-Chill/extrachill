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
		return array( 'events', 'community' );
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

	/** A provider for one Community total, without a payload left by another test. */
	private function community_provider( string $field ): CommunityStatsProvider {
		CommunityStatsProvider::reset_payload();
		return new class( $field ) extends CommunityStatsProvider {
			private string $field;

			public function __construct( string $field ) {
				$this->field = $field;
				parent::__construct( $field, $field, 600 );
			}

			protected function field(): string {
				return $this->field;
			}
		};
	}

	/** Refuse HTTP and return the list of attempted URLs. */
	private function refuse_http(): ArrayObject {
		$requests = new ArrayObject();
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( $requests ) {
				$requests->append( $url );
				return new WP_Error( 'unexpected_http', 'No HTTP.' );
			},
			10,
			3
		);
		return $requests;
	}

	public function test_community_stats_are_read_in_process_and_cached(): void {
		$requests = $this->refuse_http();
		$before   = extrachill_community_stats();
		$this->on_site(
			'community',
			static function (): void {
				foreach ( array( 'publish', 'draft' ) as $status ) {
					self::factory()->post->create(
						array(
							'post_type'   => 'topic',
							'post_status' => $status,
						)
					);
				}
			}
		);
		$topics = $before['topics'] + 1;

		$this->assertSame( $topics, $this->community_provider( 'topics' )->value() );
		$this->assert_transient_ttl( 10 * MINUTE_IN_SECONDS, 'ec_community_stats_2' );
		$this->assert_blog_context( 1, 0, 'Origin blog restored.' );

		$this->on_site( 'community', static fn() => self::factory()->post->create( array( 'post_type' => 'topic' ) ) );
		$this->assertSame( $topics, $this->community_provider( 'topics' )->value(), 'The transient outlives the request memo.' );
		$this->assertSame( array(), $requests->getArrayCopy() );
		CommunityStatsProvider::reset_payload();
	}

	public function test_failed_community_stats_are_unavailable_and_not_cached(): void {
		global $wpdb;
		$requests   = $this->refuse_http();
		$failing    = true;
		$suppressed = $wpdb->suppress_errors( true );
		add_filter(
			'query',
			static function ( $query ) use ( &$failing, $wpdb ) {
				return $failing && str_starts_with( $query, 'SELECT COUNT(DISTINCT user_id)' ) && str_contains( $query, 'extrachill_total_points' ) ? 'SELECT unavailable FROM ' . $wpdb->users : $query;
			}
		);
		$this->assertNull( $this->community_provider( 'topics' )->value() );
		$this->assertFalse( get_transient( 'ec_community_stats_2' ) );
		$failing = false;
		$this->assertIsInt( $this->community_provider( 'topics' )->value() );
		$wpdb->suppress_errors( $suppressed );
		$this->assertSame( array(), $requests->getArrayCopy() );
		CommunityStatsProvider::reset_payload();
	}
}

<?php
/**
 * Public cross-site reads: caching, failures, and the homepage Wire card.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class CrossSiteReadsTest extends WP_UnitTestCase {

	use BlogSiteFixtures;

	private const WIRE_ABILITY = 'extrachill-news-wire/get-recent-activity';
	private const EMPTY_RESULT = array(
		'schema_version' => '1',
		'items'          => array(),
	);

	private function read_wire( int $limit ) {
		return extrachill_blog_request_cross_site_ability( 'wire', self::WIRE_ABILITY, array( 'limit' => $limit ) );
	}

	/** Lifetimes given to cached reads. */
	private function read_lifetimes(): array {
		return array_filter(
			$this->transient_lifetimes,
			static fn ( string $name ): bool => str_starts_with( $name, 'ec_blog_public_read_' ),
			ARRAY_FILTER_USE_KEY
		);
	}

	public function test_successful_reads_are_cached_per_input_for_ten_minutes(): void {
		$this->http_response = self::EMPTY_RESULT;
		foreach ( array( 4, 6, 8, 10 ) as $index => $limit ) {
			$first = $this->read_wire( $limit );
			$this->assertSame( self::EMPTY_RESULT, $first );
			$this->assertSame( $first, $this->read_wire( $limit ) );
			$this->assertCount( $index + 1, $this->requests, 'Each input is fetched once.' );
		}

		$args = array( 'query' => array( 'per_page' => 1 ) );
		add_filter( 'ec_cross_site_use_http_loopback', '__return_true' );
		extrachill_blog_cached_cross_site_request( 'wire', 'GET', '/wp/v2/festival_wire', $args );
		extrachill_blog_cached_cross_site_request( 'wire', 'GET', '/wp/v2/festival_wire', $args );
		$this->assertCount( 5, $this->requests, 'Direct REST reads are cached too.' );
		$this->assertEquals( 3, $this->requests[4][1]['timeout'], 'Public reads fail fast.' );
		$this->assertCount( 5, $this->read_lifetimes() );
		$this->assertSame( array( 600 ), array_values( array_unique( $this->read_lifetimes() ) ) );

		$args = array(
			'query'   => array( 'per_page' => 2 ),
			'timeout' => 9,
		);
		extrachill_blog_cached_cross_site_request( 'wire', 'GET', '/wp/v2/festival_wire', $args );
		$this->assertCount( 6, $this->requests );
		$this->assertEquals( 9, $this->requests[5][1]['timeout'], 'An explicit timeout is kept.' );
	}

	public function test_failures_are_cached_for_a_minute_and_replayed(): void {
		$this->http_response = new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		$first               = $this->read_wire( 5 );
		$second              = $this->read_wire( 5 );

		$this->assertCount( 1, $this->requests, 'The second call skips transport.' );
		$this->assertWPError( $first );
		$this->assertWPError( $second );
		$this->assertSame( 'cross_site_timeout', $first->get_error_code() );
		$this->assertSame( $first->get_error_code(), $second->get_error_code() );
		$this->assertSame( $first->get_error_message(), $second->get_error_message() );
		$this->assertFalse( extrachill_blog_is_activity_projection( $second ) );
		$this->assertSame( array( 60 ), array_values( $this->read_lifetimes() ) );

		delete_transient( (string) array_key_first( $this->read_lifetimes() ) );
		$this->http_response = self::EMPTY_RESULT;
		$this->assertTrue( extrachill_blog_is_activity_projection( $this->read_wire( 5 ) ) );
		$this->assertCount( 2, $this->requests, 'An expired failure is fetched again.' );
	}

	public function test_a_thrown_transport_error_propagates_and_drops_the_loopback_override(): void {
		$this->http_response = new RuntimeException( 'Transport failed.' );
		$thrown              = null;
		try {
			extrachill_blog_request_cross_site_ability( 'wire', 'test/throw' );
		} catch ( RuntimeException $error ) {
			$thrown = $error;
		}
		$this->assertSame( $this->http_response, $thrown );
		$this->assertCount( 1, $this->requests );
		$this->assertFalse( apply_filters( 'ec_cross_site_use_http_loopback', false, 'wire', 'GET', '/test/throw', array() ) );
	}

	public function test_wire_card_maps_the_owner_projection(): void {
		$this->load_homepage_queries();
		$this->http_response = array(
			'schema_version' => '1',
			'items'          => array(
				array(
					'canonical_url' => 'https://wire.extrachill.com/festival-wire/test/',
					'title'         => 'Test dispatch',
					'timestamp'     => gmdate( 'c', time() - 3 * HOUR_IN_SECONDS - 60 ),
					'image'         => null,
					'summary'       => null,
					'source'        => 'extra-chill-news-wire',
					'type'          => 'festival-wire',
				),
			),
		);
		$switches            = did_action( 'switch_blog' );

		$this->assertSame(
			array(
				array(
					'title'     => 'Test dispatch',
					'url'       => 'https://wire.extrachill.com/festival-wire/test/',
					'time_diff' => '3 hours',
				),
			),
			extrachill_blog_get_wire_latest( 4 )
		);
		$this->assertSame( $switches, did_action( 'switch_blog' ), 'Wire storage is never read directly.' );
		list( $url, $args ) = $this->requests[0];
		$this->assertSame( 'wire.extrachill.com', $args['headers']['Host'] );
		$this->assertSame( '/wp-json/wp-abilities/v1/abilities/' . self::WIRE_ABILITY . '/run', wp_parse_url( $url, PHP_URL_PATH ) );
	}

	public function test_wire_card_fails_closed(): void {
		$this->load_homepage_queries();
		$responses = array(
			'empty'       => self::EMPTY_RESULT,
			'unavailable' => new WP_Error( 'projection_failed' ),
			'unsupported' => array( 'schema_version' => '2' ) + self::EMPTY_RESULT,
			'malformed'   => array(
				'schema_version' => '1',
				'items'          => array( array( 'title' => 'Incomplete' ) ),
			),
		);
		foreach ( array_values( $responses ) as $index => $response ) {
			$this->http_response = $response;
			// Another limit is another cache key.
			$this->assertSame( array(), extrachill_blog_get_wire_latest( $index + 1 ), array_keys( $responses )[ $index ] );
			$this->assertCount( $index + 1, $this->requests );
		}
	}
}

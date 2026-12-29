<?php
/**
 * Tests for the public telemetry adapter trust boundary.
 *
 * @package ExtraChill\API\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 4 ) . '/inc/routes/analytics/telemetry-validation.php';
if ( ! function_exists( 'extrachill_api_click_handler' ) ) {
	require_once dirname( __DIR__, 4 ) . '/inc/routes/analytics/click.php';
}

/**
 * Exercises sanitized request fixtures without asserting Analytics semantics.
 */
class TelemetryValidationTest extends TestCase {
	/** @var int */
	private $rate_count = 0;

	/**
	 * Disable IP admission state for deterministic validation fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();
		$_SERVER['HTTP_HOST']   = wp_parse_url( home_url(), PHP_URL_HOST );
		$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
		$this->rate_count       = 0;
		add_filter( 'extrachill_rate_limit_store', array( $this, 'use_rate_limit_store' ) );
	}

	/** Remove the deterministic admission store. */
	protected function tearDown(): void {
		remove_filter( 'extrachill_rate_limit_store', array( $this, 'use_rate_limit_store' ) );
		parent::tearDown();
	}

	/** Return the deterministic admission callable. */
	public function use_rate_limit_store() {
		return array( $this, 'increment_rate_limit' );
	}

	/** Deterministic in-process rate-limit increment. */
	public function increment_rate_limit( $key, $ttl ) {
		unset( $key, $ttl );
		return ++$this->rate_count;
	}

	/**
	 * First-party beacon sources become query-free paths.
	 */
	public function test_valid_beacon_normalizes_source_to_path() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/analytics/click' );
		$request->set_param( 'source_url', home_url( '/features/story/?utm_source=bridge&email=reader%40example.test' ) );
		$request->set_header( 'origin', home_url() );

		$source = extrachill_api_validate_telemetry_request( $request );

		$this->assertIsArray( $source );
		$this->assertSame( '/features/story/', $source['path'] );
	}

	/** Placement is optional and accepts only a bounded key. */
	public function test_bridge_placement_is_optional_and_bounded(): void {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/analytics/impression' );
		$this->assertSame( array(), extrachill_api_bridge_placement( $request ) );
		$request->set_param( 'placement', 'event_lineup' );
		$this->assertSame( array( 'placement' => 'event_lineup' ), extrachill_api_bridge_placement( $request ) );
		$request->set_param( 'placement', str_repeat( 'a', 41 ) );
		$this->assertSame( array(), extrachill_api_bridge_placement( $request ) );
	}

	/**
	 * A supplied browser origin cannot contradict the claimed source.
	 */
	public function test_cross_origin_spoofing_is_rejected() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/analytics/impression' );
		$request->set_param( 'source_url', home_url( '/story/' ) );
		$request->set_header( 'origin', 'https://attacker.example' );

		$result = extrachill_api_validate_telemetry_request( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_telemetry_origin', $result->get_error_code() );
	}

	/**
	 * Sensitive query fields are removed while benign affiliate data remains.
	 */
	public function test_destination_query_pii_is_removed() {
		$result = extrachill_api_normalize_telemetry_destination(
			'https://tickets.example/show?affiliate=extrachill&email=reader%40example.test&access_token=secret'
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'https://tickets.example/show?affiliate=extrachill', $result['url'] );
	}

	/**
	 * Google Analytics linker fields never survive, including the encoded `_gl`
	 * value seen on stored Link Page click rows (#2076).
	 *
	 * @dataProvider analytics_linker_provider
	 * @param string $url      Destination fixture.
	 * @param string $expected Normalized destination.
	 */
	public function test_analytics_linker_fields_are_removed( $url, $expected ) {
		$result = extrachill_api_normalize_telemetry_destination( $url );

		$this->assertIsArray( $result );
		$this->assertSame( $expected, $result['url'] );
		$query = array();
		wp_parse_str( (string) wp_parse_url( $result['url'], PHP_URL_QUERY ), $query );
		foreach ( array_keys( $query ) as $key ) {
			$this->assertFalse( extrachill_api_is_analytics_linker_field( (string) $key ), $key );
		}
	}

	/**
	 * Linker fixtures.
	 *
	 * @return array
	 */
	public function analytics_linker_provider() {
		return array(
			'encoded _gl only'         => array(
				'https://extrachill.link/chubes/writing/?_gl=1%2A1x2y3z%2A_ga%2AMTIzNDU2Nzg5MC4xNzMyODQ4MDAw%2A_ga_K6XXXXXX%2AczE3MzI4NDgwMDAkbzEkZzEkdDE3MzI4NDgwMDAkajAkbDAkaDA.',
				'https://extrachill.link/chubes/writing/',
			),
			'_gl with affiliate'       => array(
				'https://tickets.example/show?affiliate=extrachill&_gl=1%2Aabc%2A_ga%2AMTIz',
				'https://tickets.example/show?affiliate=extrachill',
			),
			'_ga and _ga_<id>'         => array(
				'https://artist.example/listen?_ga=2.1234.5678&campaign=summer&_ga_K6XXXXXX=GS1.1',
				'https://artist.example/listen?campaign=summer',
			),
			'uppercase linker key'     => array(
				'https://artist.example/listen?_GL=1%2Aabc',
				'https://artist.example/listen',
			),
			'look-alike key preserved' => array(
				'https://artist.example/listen?_gallery=1',
				'https://artist.example/listen?_gallery=1',
			),
		);
	}

	/**
	 * The URL the click route hands to `extrachill_link_click_recorded` is the
	 * normalized one, so the stored `link_url` never carries `_gl`.
	 */
	public function test_link_page_click_action_receives_url_without_linker_fields() {
		$recorded = array();
		$listener = static function ( $link_page_id, $url, $text ) use ( &$recorded ) {
			$recorded[] = array( $link_page_id, $url, $text );
		};
		add_action( 'extrachill_link_click_recorded', $listener, 10, 3 );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/analytics/click' );
		$request->set_param( 'click_type', 'link_page_link' );
		$request->set_param( 'source_url', home_url( '/chubes/' ) );
		$request->set_param( 'link_page_id', 13758 );
		$request->set_param( 'destination_url', 'https://open.spotify.com/artist/abc?si=share&_gl=1%2A1x2y3z%2A_ga%2AMTIz%2A_ga_K6XXXXXX%2AczE3' );
		$request->set_param( 'element_text', 'Spotify' );

		$response = extrachill_api_click_handler( $request );
		remove_action( 'extrachill_link_click_recorded', $listener, 10 );

		$this->assertNotInstanceOf( WP_Error::class, $response );
		$this->assertSame( array( array( 13758, 'https://open.spotify.com/artist/abc?si=share', 'Spotify' ) ), $recorded );
	}

	/**
	 * A tab view reaches Analytics as page ID plus stable tab ID, and needs both.
	 */
	public function test_link_page_tab_view_fires_tab_action() {
		$recorded = array();
		$listener = static function ( $link_page_id, $tab_id ) use ( &$recorded ) {
			$recorded[] = array( $link_page_id, $tab_id );
		};
		add_action( 'extrachill_link_page_tab_view_recorded', $listener, 10, 2 );

		$request = new WP_REST_Request( 'POST', '/extrachill/v1/analytics/click' );
		$request->set_param( 'click_type', 'link_page_tab_view' );
		$request->set_param( 'source_url', home_url( '/chubes/writing/' ) );
		$request->set_param( 'link_page_id', 13758 );
		$request->set_param( 'tab_id', 'tab-writing' );
		$response = extrachill_api_click_handler( $request );

		$missing = new WP_REST_Request( 'POST', '/extrachill/v1/analytics/click' );
		$missing->set_param( 'click_type', 'link_page_tab_view' );
		$missing->set_param( 'source_url', home_url( '/chubes/writing/' ) );
		$missing->set_param( 'link_page_id', 13758 );
		$error = extrachill_api_click_handler( $missing );
		remove_action( 'extrachill_link_page_tab_view_recorded', $listener, 10 );

		$this->assertNotInstanceOf( WP_Error::class, $response );
		$this->assertSame( array( array( 13758, 'tab-writing' ) ), $recorded );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'missing_link_page_tab', $error->get_error_code() );
	}

	/**
	 * Encoded credential-shaped values do not survive under generic field names.
	 */
	public function test_encoded_payload_query_is_removed() {
		$result = extrachill_api_normalize_telemetry_destination(
			'https://artist.example/listen?payload=%257B%2522password%2522%253A%2522redacted%2522%257D&campaign=summer'
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'https://artist.example/listen?campaign=summer', $result['url'] );
	}

	/**
	 * Scanner destinations are rejected rather than retained as click evidence.
	 *
	 * @dataProvider scanner_destination_provider
	 * @param string $url Scanner URL fixture.
	 */
	public function test_scanner_destinations_are_rejected( $url ) {
		$result = extrachill_api_normalize_telemetry_destination( $url );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unsafe_destination_url', $result->get_error_code() );
	}

	/**
	 * Scanner URL fixtures.
	 *
	 * @return array
	 */
	public function scanner_destination_provider() {
		return array(
			'login probe'   => array( 'https://scanner.example/wp-login.php' ),
			'env probe'     => array( 'https://scanner.example/%252eenv' ),
			'encoded form'  => array( 'https://scanner.example/collect%253Fpassword%253Dredacted' ),
			'phpunit probe' => array( 'https://scanner.example/vendor/phpunit/' ),
		);
	}

	/**
	 * Older same-site clients that send a relative source remain valid.
	 */
	public function test_relative_source_remains_compatible() {
		$result = extrachill_api_normalize_telemetry_source( '/archive/page/2/?ref=legacy' );

		$this->assertIsArray( $result );
		$this->assertSame( '/archive/page/2/', $result['path'] );
	}

	/**
	 * Outbound compatibility derives a host when legacy clients omit dest_host.
	 */
	public function test_outbound_route_keeps_dest_host_optional() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source contract fixture.
		$source = file_get_contents( dirname( __DIR__, 4 ) . '/inc/routes/analytics/click.php' );

		$this->assertNotFalse( $source );
		$this->assertStringContainsString( '$dest_host = $destination[\'host\'];', $source );
		$this->assertStringNotContainsString( 'dest_host or destination_url is required', $source );
	}

	/**
	 * Internal subdomains cannot be relabeled as outbound destinations.
	 */
	public function test_network_subdomain_is_not_outbound() {
		$this->assertTrue( extrachill_api_is_network_telemetry_host( 'media.extrachill.com', array( 'extrachill.com' ) ) );
		$this->assertFalse( extrachill_api_is_network_telemetry_host( 'extrachill.example', array( 'extrachill.com' ) ) );
	}
}

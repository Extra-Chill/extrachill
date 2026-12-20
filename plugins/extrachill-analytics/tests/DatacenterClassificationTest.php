<?php
/**
 * Provider refresh and anonymous datacenter analytics regression tests.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/** Exercise the browser, event-write and report paths with deterministic feeds. */
final class DatacenterClassificationTest extends Extrachill_Analytics_TestCase {
	private const AZURE_DOWNLOAD = 'https://download.microsoft.com/download/7/1/d/71d86715-5596-4529-9b13-da13a5de5b63/ServiceTags_Public_20261214.json';

	/** Set up a Chrome browser with a real visitor cookie and mocked provider HTTP. */
	public function set_up(): void {
		parent::set_up();
		$this->set_ext_object_cache( true );
		wp_set_current_user( 0 );
		$this->set_request( 'localhost', 'POST' );
		$_SERVER['HTTP_ORIGIN']                         = 'http://localhost';
		$_SERVER['HTTP_USER_AGENT']                     = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/149.0.0.0 Safari/537.36';
		$_SERVER['REMOTE_ADDR']                         = '54.245.1.2';
		$_COOKIE[ EXTRACHILL_ANALYTICS_VISITOR_COOKIE ] = '3b12f1df-5232-4804-897e-917bf397618a';

		add_filter( 'pre_http_request', array( $this, 'mock_feeds' ), 10, 3 );
		extrachill_analytics_refresh_datacenter_ranges();
	}

	/** Remove the network cache and request-specific hooks. */
	public function tear_down(): void {
		foreach ( array_keys( EXTRACHILL_ANALYTICS_DATACENTER_FEEDS ) as $provider ) {
			delete_site_transient( 'extrachill_analytics_datacenter_' . $provider );
		}
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
		parent::tear_down();
	}

	/**
	 * Respond with an AWS CIDR, a non-byte-aligned GCP IPv6 prefix and Azure public tags.
	 *
	 * @param mixed  $pre  Preempted response, if any.
	 * @param array  $args HTTP request arguments.
	 * @param string $url  Requested feed URL.
	 * @return array|WP_Error
	 */
	public function mock_feeds( $pre, $args, $url ) {
		$body = match ( $url ) {
			EXTRACHILL_ANALYTICS_DATACENTER_FEEDS['aws']   => '{"prefixes":[{"ip_prefix":"54.245.0.0/16"},{"ip_prefix":"0.0.0.0/0"}]}',
			EXTRACHILL_ANALYTICS_DATACENTER_FEEDS['gcp']   => '{"prefixes":[{"ipv6Prefix":"2600:1900::/35"},{"ipv6Prefix":"2600::/129"}]}',
			EXTRACHILL_ANALYTICS_DATACENTER_FEEDS['azure'] => '<a href="' . self::AZURE_DOWNLOAD . '">Download</a>',
			self::AZURE_DOWNLOAD => '{"values":[{"name":"OtherTag","properties":{"addressPrefixes":["203.0.113.0/24"]}},{"name":"AzureCloud","properties":{"addressPrefixes":["20.64.0.0/10"]}}]}',
			default => '',
		};
		return $body ? array(
			'response' => array( 'code' => 200 ),
			'body'     => $body,
		) : new WP_Error( 'unexpected_http_request' );
	}

	/** Lookups use cached dual-stack ranges, not live HTTP or forwarding headers. */
	public function test_cloud_ranges_override_browser_signals(): void {
		add_filter( 'pre_http_request', array( $this, 'fail_http_request' ), 20 );
		extrachill_analytics_refresh_datacenter_ranges();
		remove_filter( 'pre_http_request', array( $this, 'fail_http_request' ), 20 );
		add_filter( 'pre_http_request', array( $this, 'unexpected_live_lookup' ), 20 );

		$context = array(
			'request_origin'   => 'rest',
			'is_browser_fetch' => true,
		);
		$verdict = extrachill_analytics_classify_request( $context );
		$this->assertTrue( $verdict['is_bot'] );
		$this->assertSame( 'datacenter', $verdict['bot_reason'] );
		$this->assertTrue( $verdict['signals']['has_visitor_cookie'] );

		foreach ( array( '::ffff:54.245.1.2', '2600:1900:1fff::1', '20.127.255.255' ) as $ip ) {
			$this->assertTrue( extrachill_analytics_is_datacenter_ip( $ip ), $ip );
		}
		foreach ( array( '54.246.0.0', '2600:1900:2000::1', '20.128.0.0', 'invalid' ) as $ip ) {
			$this->assertFalse( extrachill_analytics_is_datacenter_ip( $ip ), $ip );
		}

		$_SERVER['REMOTE_ADDR']           = '203.0.113.12';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '54.245.1.2';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '54.245.1.2';
		$this->assertTrue( extrachill_analytics_classify_request( $context )['is_human'] );
	}

	/** Simulate provider outage. */
	public function fail_http_request(): WP_Error {
		return new WP_Error( 'offline' );
	}

	/** A visitor lookup must never attempt to refresh the cache. */
	public function unexpected_live_lookup(): void {
		$this->fail( 'Classification attempted a live feed request.' );
	}

	/** Report the stored prompt, CTA and pageview, not authenticated events. */
	public function test_datacenter_events_are_written_and_reported_separately(): void {
		$prompt = array(
			'event_type' => EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED,
			'event_data' => array(
				'event_id' => 1,
				'blog_id'  => get_current_blog_id(),
				'timing'   => 'upcoming',
			),
		);
		$this->assertGreaterThan( 0, extrachill_analytics_ability_track_event( $prompt ) );
		$this->assertGreaterThan(
			0,
			extrachill_analytics_ability_track_cta_click(
				array(
					'label'      => 'Going',
					'dest'       => 'localhost/event/',
					'placement'  => 'main',
					'route'      => 'singular',
					'source_url' => 'https://localhost/event/',
				)
			)
		);
		$this->assertSame(
			array( 'recorded' => true ),
			extrachill_analytics_ability_track_page_view(
				array(
					'source_path'  => '/',
					'route_family' => 'home',
					'proof'        => extrachill_analytics_pageview_proof( 0, '/', 'home', 'localhost' ),
				)
			)
		);

		$user_id = self::factory()->user->create();
		$this->assertGreaterThan( 0, extrachill_track_analytics_event( EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED, array( 'user_id' => $user_id ) ) );
		wp_set_current_user( $user_id );
		$this->assertTrue( extrachill_analytics_classify_request( array( 'request_origin' => 'rest' ) )['is_human'] );
		// The existing logged-in guardrail remains a separate count.
		$this->assertGreaterThan( 0, extrachill_track_analytics_event( 'form_submit', array( 'is_bot' => true ) ) );

		$report = extrachill_analytics_ability_get_bot_filter_impact( array(
			'days'     => 1,
			'blog_id'  => get_current_blog_id(),
			'examples' => 0,
		) );
		$this->assertSame( 1, $report['total_events'] );
		$this->assertSame( 1, $report['distinct_users'] );
		$this->assertSame( 3, $report['datacenter']['total_events'] );
		$this->assertSame(
			array( EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED, EC_ANALYTICS_EVENT_CTA_CLICK, EC_ANALYTICS_EVENT_PAGEVIEW ),
			array_column( $report['datacenter']['by_event_type'], 'event_type' )
		);
		foreach ( array_column( $report['datacenter']['by_event_type'], 'event_type' ) as $type ) {
			$data = $this->event_data( $this->event_rows( $type )[0] );
			$this->assertTrue( $data['is_bot'] );
			$this->assertSame( 'datacenter', $data['bot_reason'] );
		}
		$data = $this->event_data( $this->event_rows( EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED )[0] );
		$this->assertFalse( $data['is_bot'] );
		$this->assertArrayNotHasKey( 'bot_reason', $data );
	}
}

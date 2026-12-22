<?php
/**
 * SweatpantsRenderer (extrachill#2272): the Data Machine Events headless tier
 * delegated to the Sweatpants web-render module.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Core\Fetch\HeadlessRenderer;
use ExtraChillEvents\Core\SweatpantsRenderer;

/** Behavior of the Sweatpants web-render headless renderer. */
final class SweatpantsRendererTest extends WP_UnitTestCase {

	private const URL = 'https://rickshawstop.com/';

	/**
	 * Fake responses keyed by mode ('fetch', 'browser') or 'health'.
	 *
	 * @var array<string, array|WP_Error>
	 */
	private array $responses = array();

	/**
	 * Requests sent to Sweatpants.
	 *
	 * @var array<int, array>
	 */
	private array $requests = array();

	/** Seconds the last health result was cached for. */
	private int $health_ttl = 0;

	/** Store the signing secret and answer Sweatpants at the HTTP edge. */
	public function set_up(): void {
		parent::set_up();
		// The plugin loads the renderer class when it first supplies one.
		$this->assertInstanceOf( SweatpantsRenderer::class, $this->renderer() );
		update_site_option( SweatpantsRenderer::SECRET_OPTION, 'test-secret' );
		delete_site_transient( SweatpantsRenderer::HEALTH_TRANSIENT );
		add_action(
			'set_site_transient_' . SweatpantsRenderer::HEALTH_TRANSIENT,
			function ( $value, int $expiration ): void {
				$this->health_ttl = $expiration;
			},
			10,
			2
		);
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				$body             = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null;
				$this->requests[] = array(
					'method' => $args['method'],
					'url'    => $url,
					'args'   => $args,
					'body'   => $body,
				);

				$key = 'GET' === $args['method'] ? 'health' : (string) ( $body['inputs']['mode'] ?? '' );
				return $this->responses[ $key ] ?? new WP_Error( 'http_request_failed', 'unexpected request ' . $key );
			},
			10,
			3
		);
	}

	/** The renderer the plugin supplies to Data Machine Events. */
	private function renderer(): HeadlessRenderer {
		return extrachill_events_filter_headless_renderer( null );
	}

	/** Claims of the signed token one request carried. */
	private function claims( int $request ): array {
		$header = $this->requests[ $request ]['args']['headers']['Authorization'];
		$this->assertStringStartsWith( 'Bearer ', $header );
		$claims = wp_native_auth_verify_external_token( substr( $header, 7 ), 'test-secret' );
		$this->assertIsArray( $claims, 'The token must verify against the shared secret.' );
		return $claims;
	}

	/**
	 * @param int    $http_status Sweatpants HTTP status.
	 * @param array  $payload     Sweatpants JSON payload.
	 * @return array
	 */
	private static function http( int $http_status, array $payload = array() ): array {
		return array(
			'response' => array( 'code' => $http_status ),
			'body'     => wp_json_encode( $payload ),
		);
	}

	/**
	 * @param int    $status_code Upstream status.
	 * @param string $html        Upstream HTML.
	 * @param string $mode        fetch|browser.
	 * @return array
	 */
	private static function completed( int $status_code, string $html, string $mode ): array {
		return self::http(
			200,
			array(
				'id'      => 'job-' . $mode,
				'status'  => 'completed',
				'results' => array(
					array(
						'status_code' => $status_code,
						'final_url'   => self::URL,
						'html'        => $html,
						'mode'        => $mode,
						'elapsed_ms'  => 120,
					),
				),
				'error'   => null,
			)
		);
	}

	/** @return array<int, string> */
	private function modes(): array {
		return array_map(
			static fn( $request ) => (string) ( $request['body']['inputs']['mode'] ?? '' ),
			array_values( array_filter( $this->requests, static fn( $request ) => 'POST' === $request['method'] ) )
		);
	}

	public function test_fetch_success_returns_html_without_browser_call(): void {
		$this->responses['fetch'] = self::completed( 200, '<html><body>Shows</body></html>', 'fetch' );

		$result = $this->renderer()->render( self::URL, array( 'timeout' => 20 ) );

		$this->assertSame(
			array(
				'success' => true,
				'data'    => '<html><body>Shows</body></html>',
			),
			$result
		);
		$this->assertSame( array( 'fetch' ), $this->modes() );

		$request = $this->requests[0];
		$this->assertSame( 'https://sweatpants.chubes.net/modules/web-render/run', $request['url'] );
		$this->assertSame( self::URL, $request['body']['inputs']['url'] );
		$this->assertSame( 20, $request['body']['inputs']['timeout'] );
		$this->assertSame( 'rickshawstop.com', $request['body']['inputs']['profile_key'] );
		$this->assertArrayHasKey( 'max_duration', $request['body'] );
		$this->assertGreaterThan( 20, $request['args']['timeout'] );
		$this->assertLessThanOrEqual( SweatpantsRenderer::MAX_HTTP_TIMEOUT, $request['args']['timeout'] );
	}

	public function test_fetch_403_escalates_to_browser(): void {
		$this->responses['fetch']   = self::completed( 403, 'Forbidden', 'fetch' );
		$this->responses['browser'] = self::completed( 200, '<html>Rendered</html>', 'browser' );

		$result = $this->renderer()->render( self::URL, array( 'profile_key' => 'rickshawstop.com' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( '<html>Rendered</html>', $result['data'] );
		$this->assertSame( array( 'fetch', 'browser' ), $this->modes() );

		$browser = $this->requests[1]['body'];
		$this->assertSame( 'rickshawstop.com', $browser['inputs']['profile_key'] );
		$this->assertSame( SweatpantsRenderer::DEFAULT_TIMEOUT, $browser['inputs']['timeout'] );
	}

	public function test_fetch_challenge_page_escalates_to_browser(): void {
		$this->responses['fetch']   = self::completed( 200, '<html><title>Just a moment...</title></html>', 'fetch' );
		$this->responses['browser'] = self::completed( 200, '<html>Real calendar</html>', 'browser' );

		$result = $this->renderer()->render( self::URL );

		$this->assertTrue( $result['success'] );
		$this->assertSame( '<html>Real calendar</html>', $result['data'] );
		$this->assertSame( array( 'fetch', 'browser' ), $this->modes() );
	}

	public function test_sweatpants_error_on_fetch_escalates_to_browser_success(): void {
		$this->responses['fetch']   = self::http( 504, array( 'status' => 'timeout', 'error' => 'timed out' ) );
		$this->responses['browser'] = self::completed( 200, '<html>Browser ok</html>', 'browser' );

		$result = $this->renderer()->render( self::URL );

		$this->assertSame(
			array(
				'success' => true,
				'data'    => '<html>Browser ok</html>',
			),
			$result
		);
	}

	public function test_both_modes_failing_returns_error_with_statuses(): void {
		$this->responses['fetch']   = self::completed( 403, 'Forbidden', 'fetch' );
		$this->responses['browser'] = self::completed( 429, 'Too many', 'browser' );

		$result = $this->renderer()->render( self::URL );

		$this->assertFalse( $result['success'] );
		$this->assertArrayNotHasKey( 'data', $result );
		$this->assertStringContainsString( 'fetch: HTTP 403', $result['error'] );
		$this->assertStringContainsString( 'browser: HTTP 429', $result['error'] );
	}

	public function test_failed_job_status_is_reported(): void {
		$this->responses['fetch']   = self::http( 200, array( 'status' => 'failed', 'error' => 'navigation failed' ) );
		$this->responses['browser'] = new WP_Error( 'http_request_failed', 'connection refused' );

		$result = $this->renderer()->render( self::URL );

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'job failed navigation failed', $result['error'] );
		$this->assertStringContainsString( 'connection refused', $result['error'] );
	}

	public function test_token_scope_is_exactly_run_web_render_and_bearer_header_sent(): void {
		$this->responses['fetch'] = self::completed( 200, '<html>ok</html>', 'fetch' );

		$this->renderer()->render( self::URL );

		$this->assertCount( 1, $this->requests );
		$payload = $this->claims( 0 );
		$this->assertSame( 'run:web-render', $payload['scope'] );
		$this->assertSame( 'extrachill-events', $payload['iss'] );
		// Sweatpants rejects a signed token whose sub is not a positive int.
		$this->assertSame( SweatpantsRenderer::DEFAULT_SUBJECT, $payload['sub'] );
		$this->assertGreaterThan( time(), $payload['exp'] );
		$this->assertLessThanOrEqual( time() + 600, $payload['exp'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16,}$/', $payload['jti'] );
	}

	public function test_token_subject_filter_is_honored_and_kept_positive(): void {
		$this->responses['fetch'] = self::completed( 200, '<html>ok</html>', 'fetch' );

		add_filter( 'extrachill_events_sweatpants_token_subject', static fn() => 32 );
		$this->renderer()->render( self::URL );
		$this->assertSame( 32, $this->claims( 0 )['sub'] );

		add_filter( 'extrachill_events_sweatpants_token_subject', static fn() => 0, 20 );
		$this->renderer()->render( self::URL );
		$this->assertSame( SweatpantsRenderer::DEFAULT_SUBJECT, $this->claims( 1 )['sub'] );
	}

	public function test_render_js_goes_straight_to_browser_mode(): void {
		$this->responses['fetch']   = self::completed( 200, '<html><div id="root"></div></html>', 'fetch' );
		$this->responses['browser'] = self::completed( 200, '<html><a href="/shows">Shows</a></html>', 'browser' );

		$result = $this->renderer()->render(
			self::URL,
			array(
				'render_js' => true,
				'timeout'   => 12,
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( '<html><a href="/shows">Shows</a></html>', $result['data'] );
		$this->assertSame( array( 'browser' ), $this->modes() );
		$this->assertSame( 12, $this->requests[0]['body']['inputs']['timeout'] );
	}

	public function test_is_available_is_cached(): void {
		$this->responses['health'] = self::http( 200, array( 'id' => 'web-render' ) );
		$renderer                  = $this->renderer();

		$this->assertTrue( $renderer->isAvailable() );
		$this->assertTrue( $renderer->isAvailable() );
		$this->assertTrue( $this->renderer()->isAvailable() );

		$requests = $this->requests;
		$this->assertCount( 1, $requests );
		$this->assertSame( 'GET', $requests[0]['method'] );
		$this->assertSame( 'https://sweatpants.chubes.net/modules/web-render', $requests[0]['url'] );
		$this->assertSame( 'run:web-render', $this->claims( 0 )['scope'] );

		$this->assertSame( 'ok', get_site_transient( SweatpantsRenderer::HEALTH_TRANSIENT ) );
		$this->assertSame( SweatpantsRenderer::HEALTH_OK_TTL, $this->health_ttl );
	}

	public function test_failed_health_check_is_cached_briefly(): void {
		$this->responses['health'] = self::http( 404, array( 'error' => 'unknown module' ) );
		$renderer                  = $this->renderer();

		$this->assertFalse( $renderer->isAvailable() );
		$this->assertFalse( $renderer->isAvailable() );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'fail', get_site_transient( SweatpantsRenderer::HEALTH_TRANSIENT ) );
		$this->assertLessThan( SweatpantsRenderer::HEALTH_OK_TTL, $this->health_ttl );
	}

	public function test_is_available_false_without_secret(): void {
		delete_site_option( SweatpantsRenderer::SECRET_OPTION );
		$this->responses['health'] = self::http( 200 );

		$this->assertFalse( $this->renderer()->isAvailable() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_base_url_filter_overrides_default(): void {
		add_filter( 'extrachill_events_sweatpants_base_url', static fn() => 'https://sweatpants.example.test/' );
		$this->responses['fetch'] = self::completed( 200, '<html>ok</html>', 'fetch' );

		$this->renderer()->render( self::URL );

		$this->assertSame( 'https://sweatpants.example.test/modules/web-render/run', $this->requests[0]['url'] );
	}

	public function test_filter_provides_sweatpants_renderer_by_default(): void {
		extrachill_events_init_headless_renderer();

		$renderer = apply_filters( 'data_machine_events_headless_renderer', null, array() );

		$this->assertInstanceOf( SweatpantsRenderer::class, $renderer );
	}

	public function test_filter_respects_existing_renderer(): void {
		$existing = new class() implements HeadlessRenderer {
			public function isAvailable(): bool {
				return true;
			}

			public function render( string $url, array $options = array() ): array {
				return array(
					'success' => true,
					'data'    => 'existing',
				);
			}
		};

		add_filter( 'data_machine_events_headless_renderer', static fn() => $existing, 5 );
		extrachill_events_init_headless_renderer();

		$this->assertSame( $existing, apply_filters( 'data_machine_events_headless_renderer', null, array() ) );
	}
}

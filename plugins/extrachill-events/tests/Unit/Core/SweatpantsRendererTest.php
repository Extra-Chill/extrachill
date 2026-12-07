<?php
/**
 * SweatpantsRenderer (extrachill#2272): the Data Machine Events headless tier
 * delegated to the Sweatpants web-render module.
 *
 * Pure PHP with file-level WP doubles; runs in its own host suite
 * (phpunit-sweatpants-renderer-unit.xml.dist) so the doubles never meet real
 * WordPress or another suite's doubles. HTTP is faked through the
 * `pre_http_request` filter, exactly as in WordPress.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable Universal.Namespaces.DisallowCurlyBraceSyntax,Universal.Namespaces.OneDeclarationPerFile,Universal.Namespaces.DisallowDeclarationWithoutName,Universal.Files.SeparateFunctionsFromOO,Generic.Files.OneObjectStructurePerFile,WordPress.Files.FileName -- Test doubles and their consuming test share this fixture.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- WP doubles keep production signatures.

namespace DataMachineEvents\Core\Fetch {
	if ( ! interface_exists( HeadlessRenderer::class, false ) ) {
		/** Mirror of the data-machine-events renderer contract. */
		interface HeadlessRenderer {
			/** @return bool */
			public function isAvailable(): bool;

			/**
			 * @param string $url     URL.
			 * @param array  $options Options.
			 * @return array
			 */
			public function render( string $url, array $options = array() ): array;
		}
	}
}

namespace {
	if ( ! function_exists( 'get_site_option' ) ) {
		function get_site_option( $name, $default_value = false ) {
			return $GLOBALS['sweatpants_test']['site_options'][ $name ] ?? $default_value;
		}
	}

	if ( ! function_exists( 'get_site_transient' ) ) {
		function get_site_transient( $name ) {
			return $GLOBALS['sweatpants_test']['transients'][ $name ]['value'] ?? false;
		}
	}

	if ( ! function_exists( 'set_site_transient' ) ) {
		function set_site_transient( $name, $value, $expiration = 0 ) {
			$GLOBALS['sweatpants_test']['transients'][ $name ] = array(
				'value'      => $value,
				'expiration' => $expiration,
			);
			return true;
		}
	}

	if ( ! function_exists( 'wp_native_auth_sign_external_token' ) ) {
		function wp_native_auth_sign_external_token( array $payload, string $secret ) {
			$GLOBALS['sweatpants_test']['signed'][] = array(
				'payload' => $payload,
				'secret'  => $secret,
			);
			return 'signed-token-' . count( $GLOBALS['sweatpants_test']['signed'] );
		}
	}

	if ( ! function_exists( 'wp_remote_request_double' ) ) {
		function wp_remote_request_double( string $method, string $url, array $args ) {
			$args['method'] = $method;
			$response       = apply_filters( 'pre_http_request', false, $args, $url );
			if ( false === $response ) {
				return new WP_Error( 'http_request_failed', 'No fake response registered.' );
			}
			return $response;
		}
	}

	if ( ! function_exists( 'wp_remote_post' ) ) {
		function wp_remote_post( $url, $args = array() ) {
			return wp_remote_request_double( 'POST', $url, $args );
		}
	}

	if ( ! function_exists( 'wp_remote_get' ) ) {
		function wp_remote_get( $url, $args = array() ) {
			return wp_remote_request_double( 'GET', $url, $args );
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
		function wp_remote_retrieve_response_code( $response ) {
			return is_array( $response ) && isset( $response['response']['code'] ) ? $response['response']['code'] : '';
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
		function wp_remote_retrieve_body( $response ) {
			return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
		}
	}

	require_once dirname( __DIR__, 3 ) . '/inc/core/data-machine-events/headless-renderer.php';
	require_once dirname( __DIR__, 3 ) . '/inc/core/SweatpantsRenderer.php';

	use ExtraChillEvents\Core\SweatpantsRenderer;

	/** Behavior of the Sweatpants web-render headless renderer. */
	final class SweatpantsRendererTest extends BookingTestCase {

		private const URL = 'https://rickshawstop.com/';

		/**
		 * Fake responses keyed by mode ('fetch', 'browser') or 'health'.
		 *
		 * @var array<string, array|WP_Error>
		 */
		private array $responses = array();

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['sweatpants_test'] = array(
				'site_options' => array( 'sweatpants_signed_token_secret' => 'test-secret' ),
				'transients'   => array(),
				'signed'       => array(),
				'requests'     => array(),
			);
			$GLOBALS['ec_test_filters'] = array();
			$this->responses            = array();

			add_filter(
				'pre_http_request',
				function ( $preempt, $args, $url ) {
					$body = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null;

					$GLOBALS['sweatpants_test']['requests'][] = array(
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

		protected function tearDown(): void {
			unset( $GLOBALS['sweatpants_test'] );
			parent::tearDown();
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
		private static function modes(): array {
			return array_map(
				static fn( $request ) => (string) ( $request['body']['inputs']['mode'] ?? '' ),
				array_values( array_filter( $GLOBALS['sweatpants_test']['requests'], static fn( $request ) => 'POST' === $request['method'] ) )
			);
		}

		public function test_fetch_success_returns_html_without_browser_call(): void {
			$this->responses['fetch'] = self::completed( 200, '<html><body>Shows</body></html>', 'fetch' );

			$result = ( new SweatpantsRenderer() )->render( self::URL, array( 'timeout' => 20 ) );

			$this->assertSame(
				array(
					'success' => true,
					'data'    => '<html><body>Shows</body></html>',
				),
				$result
			);
			$this->assertSame( array( 'fetch' ), self::modes() );

			$request = $GLOBALS['sweatpants_test']['requests'][0];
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

			$result = ( new SweatpantsRenderer() )->render( self::URL, array( 'profile_key' => 'rickshawstop.com' ) );

			$this->assertTrue( $result['success'] );
			$this->assertSame( '<html>Rendered</html>', $result['data'] );
			$this->assertSame( array( 'fetch', 'browser' ), self::modes() );

			$browser = $GLOBALS['sweatpants_test']['requests'][1]['body'];
			$this->assertSame( 'rickshawstop.com', $browser['inputs']['profile_key'] );
			$this->assertSame( SweatpantsRenderer::DEFAULT_TIMEOUT, $browser['inputs']['timeout'] );
		}

		public function test_fetch_challenge_page_escalates_to_browser(): void {
			$this->responses['fetch']   = self::completed( 200, '<html><title>Just a moment...</title></html>', 'fetch' );
			$this->responses['browser'] = self::completed( 200, '<html>Real calendar</html>', 'browser' );

			$result = ( new SweatpantsRenderer() )->render( self::URL );

			$this->assertTrue( $result['success'] );
			$this->assertSame( '<html>Real calendar</html>', $result['data'] );
			$this->assertSame( array( 'fetch', 'browser' ), self::modes() );
		}

		public function test_sweatpants_error_on_fetch_escalates_to_browser_success(): void {
			$this->responses['fetch']   = self::http( 504, array( 'status' => 'timeout', 'error' => 'timed out' ) );
			$this->responses['browser'] = self::completed( 200, '<html>Browser ok</html>', 'browser' );

			$result = ( new SweatpantsRenderer() )->render( self::URL );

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

			$result = ( new SweatpantsRenderer() )->render( self::URL );

			$this->assertFalse( $result['success'] );
			$this->assertArrayNotHasKey( 'data', $result );
			$this->assertStringContainsString( 'fetch: HTTP 403', $result['error'] );
			$this->assertStringContainsString( 'browser: HTTP 429', $result['error'] );
		}

		public function test_failed_job_status_is_reported(): void {
			$this->responses['fetch']   = self::http( 200, array( 'status' => 'failed', 'error' => 'navigation failed' ) );
			$this->responses['browser'] = new WP_Error( 'http_request_failed', 'connection refused' );

			$result = ( new SweatpantsRenderer() )->render( self::URL );

			$this->assertFalse( $result['success'] );
			$this->assertStringContainsString( 'job failed navigation failed', $result['error'] );
			$this->assertStringContainsString( 'connection refused', $result['error'] );
		}

		public function test_token_scope_is_exactly_run_web_render_and_bearer_header_sent(): void {
			$this->responses['fetch'] = self::completed( 200, '<html>ok</html>', 'fetch' );

			( new SweatpantsRenderer() )->render( self::URL );

			$this->assertCount( 1, $GLOBALS['sweatpants_test']['signed'] );
			$signed  = $GLOBALS['sweatpants_test']['signed'][0];
			$payload = $signed['payload'];
			$this->assertSame( 'test-secret', $signed['secret'] );
			$this->assertSame( 'run:web-render', $payload['scope'] );
			$this->assertSame( 'extrachill-events', $payload['iss'] );
			// Sweatpants rejects a signed token whose sub is not a positive int.
			$this->assertSame( SweatpantsRenderer::DEFAULT_SUBJECT, $payload['sub'] );
			$this->assertGreaterThan( time(), $payload['exp'] );
			$this->assertLessThanOrEqual( time() + 600, $payload['exp'] );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{16,}$/', $payload['jti'] );

			$headers = $GLOBALS['sweatpants_test']['requests'][0]['args']['headers'];
			$this->assertSame( 'Bearer signed-token-1', $headers['Authorization'] );
		}

		public function test_token_subject_filter_is_honored_and_kept_positive(): void {
			$this->responses['fetch'] = self::completed( 200, '<html>ok</html>', 'fetch' );

			add_filter( 'extrachill_events_sweatpants_token_subject', static fn() => 32 );
			( new SweatpantsRenderer() )->render( self::URL );
			$this->assertSame( 32, $GLOBALS['sweatpants_test']['signed'][0]['payload']['sub'] );

			add_filter( 'extrachill_events_sweatpants_token_subject', static fn() => 0, 20 );
			( new SweatpantsRenderer() )->render( self::URL );
			$this->assertSame( SweatpantsRenderer::DEFAULT_SUBJECT, $GLOBALS['sweatpants_test']['signed'][1]['payload']['sub'] );
		}

		public function test_render_js_goes_straight_to_browser_mode(): void {
			$this->responses['fetch']   = self::completed( 200, '<html><div id="root"></div></html>', 'fetch' );
			$this->responses['browser'] = self::completed( 200, '<html><a href="/shows">Shows</a></html>', 'browser' );

			$result = ( new SweatpantsRenderer() )->render(
				self::URL,
				array(
					'render_js' => true,
					'timeout'   => 12,
				)
			);

			$this->assertTrue( $result['success'] );
			$this->assertSame( '<html><a href="/shows">Shows</a></html>', $result['data'] );
			$this->assertSame( array( 'browser' ), self::modes() );
			$this->assertSame( 12, $GLOBALS['sweatpants_test']['requests'][0]['body']['inputs']['timeout'] );
		}

		public function test_is_available_is_cached(): void {
			$this->responses['health'] = self::http( 200, array( 'id' => 'web-render' ) );
			$renderer                  = new SweatpantsRenderer();

			$this->assertTrue( $renderer->isAvailable() );
			$this->assertTrue( $renderer->isAvailable() );
			$this->assertTrue( ( new SweatpantsRenderer() )->isAvailable() );

			$requests = $GLOBALS['sweatpants_test']['requests'];
			$this->assertCount( 1, $requests );
			$this->assertSame( 'GET', $requests[0]['method'] );
			$this->assertSame( 'https://sweatpants.chubes.net/modules/web-render', $requests[0]['url'] );
			$this->assertSame( 'Bearer signed-token-1', $requests[0]['args']['headers']['Authorization'] );

			$transient = $GLOBALS['sweatpants_test']['transients'][ SweatpantsRenderer::HEALTH_TRANSIENT ];
			$this->assertSame( 'ok', $transient['value'] );
			$this->assertSame( SweatpantsRenderer::HEALTH_OK_TTL, $transient['expiration'] );
		}

		public function test_failed_health_check_is_cached_briefly(): void {
			$this->responses['health'] = self::http( 404, array( 'error' => 'unknown module' ) );
			$renderer                  = new SweatpantsRenderer();

			$this->assertFalse( $renderer->isAvailable() );
			$this->assertFalse( $renderer->isAvailable() );

			$this->assertCount( 1, $GLOBALS['sweatpants_test']['requests'] );
			$transient = $GLOBALS['sweatpants_test']['transients'][ SweatpantsRenderer::HEALTH_TRANSIENT ];
			$this->assertSame( 'fail', $transient['value'] );
			$this->assertLessThan( SweatpantsRenderer::HEALTH_OK_TTL, $transient['expiration'] );
		}

		public function test_is_available_false_without_secret(): void {
			$GLOBALS['sweatpants_test']['site_options'] = array();
			$this->responses['health']                  = self::http( 200 );

			$this->assertFalse( ( new SweatpantsRenderer() )->isAvailable() );
			$this->assertSame( array(), $GLOBALS['sweatpants_test']['requests'] );
			$this->assertSame( array(), $GLOBALS['sweatpants_test']['signed'] );
		}

		public function test_base_url_filter_overrides_default(): void {
			add_filter( 'extrachill_events_sweatpants_base_url', static fn() => 'https://sweatpants.example.test/' );
			$this->responses['fetch'] = self::completed( 200, '<html>ok</html>', 'fetch' );

			( new SweatpantsRenderer() )->render( self::URL );

			$this->assertSame( 'https://sweatpants.example.test/modules/web-render/run', $GLOBALS['sweatpants_test']['requests'][0]['url'] );
		}

		public function test_filter_provides_sweatpants_renderer_by_default(): void {
			extrachill_events_init_headless_renderer();

			$renderer = apply_filters( 'data_machine_events_headless_renderer', null, array() );

			$this->assertInstanceOf( SweatpantsRenderer::class, $renderer );
		}

		public function test_filter_respects_existing_renderer(): void {
			$existing = new class() implements \DataMachineEvents\Core\Fetch\HeadlessRenderer {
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
}

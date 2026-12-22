<?php
/**
 * Cross-site REST dispatch: in process when this runtime can answer, over HTTP when only the target can.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/CrossSiteHttpFixtures.php';
require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * @group cross-site
 */
final class CrossSiteRestDispatchTest extends WP_UnitTestCase {
	use CrossSiteHttpFixtures;
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private int $caller;
	private int $target;

	/**
	 * Requests dispatched in this process.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $in_process = array();

	protected static function network_site_keys(): array {
		return array( 'community', 'wire' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->intercept_http();
		$this->target = (int) ec_get_blog_id( 'wire' );
		$this->caller = self::factory()->user->create();
		wp_set_current_user( $this->caller );
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );

		add_action(
			'rest_api_init',
			static function (): void {
				$routes = array(
					'/shared'  => static fn () => array( 'blog_id' => get_current_blog_id() ),
					// A network-wide adapter whose ability only the target's plugins register.
					'/adapter' => static fn () => new WP_Error( 'ability_not_found', 'Target plugin is required.', array( 'status' => 500 ) ),
				);
				foreach ( $routes as $route => $callback ) {
					register_rest_route(
						'example/v1',
						$route,
						array(
							'callback'            => $callback,
							'permission_callback' => '__return_true',
						)
					);
				}
			}
		);
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();

		$this->in_process = array();
		add_filter(
			'rest_pre_dispatch',
			function ( $result, $server, $request ) {
				$this->in_process[] = array(
					'route'   => $request->get_route(),
					'blog_id' => get_current_blog_id(),
					'user_id' => get_current_user_id(),
				);
				return $result;
			},
			10,
			3
		);
	}

	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		$this->unregister_test_abilities();
		$this->tear_down_network_sites();
	}

	/** The caller must get back its own site and user, with no dispatch still marked as running. */
	private function assert_caller_context(): void {
		$this->assert_blog_context( (int) ec_get_blog_id( 'community' ), 1 );
		$this->assertSame( $this->caller, get_current_user_id() );
		$this->assertArrayNotHasKey( 'ec_in_cross_site_dispatch', $GLOBALS );
	}

	public function test_shared_route_runs_in_process_on_the_target_site(): void {
		$result = ec_cross_site_rest_request( 'wire', 'GET', '/example/v1/shared' );

		$this->assertSame( array( 'blog_id' => $this->target ), $result );
		$this->assertSame( array(), $this->http_requests );
		$this->assert_caller_context();
	}

	public function test_shared_ability_runs_in_process(): void {
		$this->register_test_ability( 'example/shared-ability', array( 'meta' => array( 'annotations' => array( 'readonly' => true ) ) ) );

		$result = ec_cross_site_rest_request( 'wire', 'GET', '/wp-abilities/v1/abilities/example/shared-ability/run' );

		$this->assertSame( array( 'runtime' => 'shared' ), $result );
		$this->assertCount( 1, $this->in_process );
		$this->assertSame( array(), $this->http_requests );
	}

	public function test_ability_missing_here_goes_straight_to_the_target(): void {
		$path                        = '/wp-abilities/v1/abilities/example/target-only-ability/run';
		$this->http_answers[ $path ] = $this->http_answer( 200, array( 'runtime' => 'target' ) );

		// Core reports a registry lookup miss as incorrect usage, which would fail this test.
		$this->assertSame( array( 'runtime' => 'target' ), ec_cross_site_rest_request( 'wire', 'GET', $path ) );

		$this->assertSame( array(), $this->in_process );
		$this->assertCount( 1, $this->http_requests );
		$this->assertSame( 'wire.extrachill.com', $this->last_http_request()['headers']['Host'] );
	}

	public function test_route_missing_here_retries_through_the_target_bootstrap(): void {
		$this->http_answers['/example/v1/target-only'] = $this->http_answer( 200, array( 'owner' => 'site-activated-plugin' ) );
		$user_id                                       = self::factory()->user->create();

		$result = ec_cross_site_rest_request( 'wire', 'GET', '/example/v1/target-only', array( 'user_id' => $user_id ) );

		$this->assertSame( array( 'owner' => 'site-activated-plugin' ), $result );
		$this->assertSame(
			array(
				array(
					'route'   => '/example/v1/target-only',
					'blog_id' => $this->target,
					'user_id' => $user_id,
				),
			),
			$this->in_process
		);
		$this->assertCount( 1, $this->http_requests );
		$this->assert_signed_fallback( $user_id );
	}

	public function test_adapter_missing_its_ability_retries_once_with_query_and_user(): void {
		$this->http_answers['/example/v1/adapter'] = $this->http_answer( 200, array( 'owner' => 'target-ability' ) );
		$user_id                                   = self::factory()->user->create();

		$result = ec_cross_site_rest_request(
			'wire',
			'GET',
			'/example/v1/adapter',
			array(
				'user_id' => $user_id,
				'query'   => array(
					'seller_type' => 'venue',
					'seller_id'   => 4,
				),
			)
		);

		$this->assertSame( array( 'owner' => 'target-ability' ), $result );
		$this->assertCount( 1, $this->in_process );
		$this->assertCount( 1, $this->http_requests );
		$this->assertSame( 'seller_type=venue&seller_id=4', $this->last_http_request()['query'] );
		$this->assert_signed_fallback( $user_id );
	}

	/** The fallback leaves from the caller's context and carries an assertion the target accepts. */
	private function assert_signed_fallback( int $user_id ): void {
		$request = $this->last_http_request();
		$headers = $request['headers'];

		$this->assertSame( (int) ec_get_blog_id( 'community' ), $request['blog_id'] );
		$this->assertSame( $this->caller, $request['user_id'] );
		$this->assertSame( (string) $user_id, $headers['X-EC-Internal-User'] );
		$this->assertTrue( ec_cross_site_verify_signature( $user_id, (int) $headers['X-EC-Internal-Timestamp'], $headers['X-EC-Internal-Signature'], $headers['X-EC-Internal-Nonce'] ) );
		$this->assert_caller_context();
	}

	public function test_target_runtime_skips_in_process_dispatch_of_a_shared_route(): void {
		$this->http_answers['/example/v1/shared'] = $this->http_answer( 200, array( 'owner' => 'target' ) );

		$this->assertSame( array( 'owner' => 'target' ), ec_cross_site_rest_request( 'wire', 'GET', '/example/v1/shared', array( 'target_runtime' => true ) ) );
		$this->assertSame( array(), $this->in_process );
	}

	public function test_binary_upload_and_response_envelope(): void {
		$this->http_answers['/wp/v2/media'] = $this->http_answer(
			201,
			array( 'id' => 22 ),
			array(
				'X-WP-Total'      => '30',
				'X-WP-TotalPages' => '3',
				'Set-Cookie'      => 'private',
			)
		);
		$bytes                              = "\x00\xFFimage";

		$upload = ec_cross_site_rest_request(
			'wire',
			'POST',
			'/wp/v2/media',
			array(
				'target_runtime' => true,
				'rest_response'  => true,
				'raw_body'       => $bytes,
				'query'          => array( 'alt_text' => 'Cover shot' ),
				'headers'        => array(
					'Content-Type'        => 'image/png',
					'Content-Disposition' => 'attachment; filename="cover.png"',
				),
			)
		);

		$request = $this->last_http_request();
		$this->assertSame( array(), $this->in_process, 'Even a core route runs on the target.' );
		$this->assertSame( $bytes, $request['args']['body'], 'Uploads are not JSON encoded.' );
		$this->assertSame( 'image/png', $request['headers']['Content-Type'] );
		$this->assertSame( 'alt_text=Cover+shot', $request['query'] );
		$this->assertSame(
			array(
				'data'    => array( 'id' => 22 ),
				'status'  => 201,
				'headers' => array(
					'X-WP-Total'      => '30',
					'X-WP-TotalPages' => '3',
				),
			),
			$upload,
			'The envelope relays pagination, not cookies.'
		);
	}

	public function test_numeric_site_dispatch_is_public_and_uses_the_site_path(): void {
		wp_update_site( $this->target, array( 'path' => '/subsite/' ) );
		$this->http_answers['/extrachill/v1/tools/markdown-export'] = $this->http_answer( 200, array( 'markdown' => '# Target' ) );
		$_SERVER['HTTP_COOKIE']                                     = 'source_session=test';
		try {
			$result = ec_cross_site_rest_request(
				'',
				'GET',
				'/tools/markdown-export',
				array(
					'target_blog_id' => $this->target,
					'user_id'        => 0,
					'query'          => array( 'post_id' => 42 ),
				)
			);
		} finally {
			unset( $_SERVER['HTTP_COOKIE'] );
		}

		$request = $this->last_http_request();
		$this->assertSame( array( 'markdown' => '# Target' ), $result );
		$this->assertSame( 'https://127.0.0.1/subsite/wp-json/extrachill/v1/tools/markdown-export?post_id=42', $request['url'] );
		$this->assertSame( 'wire.extrachill.com', $request['headers']['Host'] );
		$this->assertArrayNotHasKey( 'X-EC-Internal-Signature', $request['headers'] );
		$this->assertArrayNotHasKey( 'Cookie', $request['headers'] );
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assert_caller_context();
	}

	public function test_unknown_numeric_site_is_refused_without_a_request(): void {
		$error = ec_cross_site_rest_request( '', 'GET', '/tools/markdown-export', array( 'target_blog_id' => 999 ) );

		$this->assertSame( 'invalid_blog_id', $error->get_error_code() );
		$this->assertSame( array(), $this->http_requests );
	}
}

<?php
/**
 * Security boundary of bounded cross-site service assertions.
 *
 * The source is the Community site and the target is the Wire site. Each side
 * runs on its own blog, with its own options table for replay markers.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/CrossSiteHttpFixtures.php';
require_once __DIR__ . '/support/NetworkSiteFixtures.php';
require_once __DIR__ . '/support/ReplayStoreFaults.php';

/**
 * @group cross-site
 * @group security
 */
final class ServiceAssertionTest extends WP_UnitTestCase {
	use CrossSiteHttpFixtures;
	use ReplayStoreFaults;
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const SERVICE = 'worker.alpha';
	private const SCOPE   = 'records:write';
	private const ROUTE   = '/example/v1/records/commit';
	private const HOST    = 'wire.extrachill.com';
	private const BODY    = array(
		'z' => 2,
		'a' => array(
			'b' => 1,
			'a' => 0,
		),
	);
	private const QUERY   = array(
		'page'  => 1,
		'flags' => array(
			'b' => false,
			'a' => true,
		),
	);

	private array $server_backup;
	private array $source_grants;
	private array $target_grants;

	/**
	 * Route callbacks still to run, one per dispatched request.
	 *
	 * @var callable[]
	 */
	private array $callbacks = array();

	protected static function network_site_keys(): array {
		return array( 'community', 'docs', 'wire' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->intercept_http();
		$this->watch_replay_store();
		$this->server_backup    = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$_SERVER['HTTP_HOST']   = self::HOST;
		wp_set_current_user( 0 );
		unset( $GLOBALS['ec_cross_site_active_rest_requests'] );

		$this->source_grants = array( $this->grant() );
		$this->target_grants = array( $this->grant() );
		add_filter( 'ec_cross_site_service_assertion_source_grants', fn () => $this->source_grants, PHP_INT_MAX );
		add_filter( 'ec_cross_site_service_assertion_target_grants', fn () => $this->target_grants, PHP_INT_MAX );

		$this->callbacks = array();
		add_action(
			'rest_api_init',
			function (): void {
				register_rest_route(
					'example/v1',
					'/records/commit',
					array(
						'methods'             => 'POST',
						'permission_callback' => '__return_true',
						'args'                => array( 'page' => array( 'type' => 'integer' ) ),
						'callback'            => fn ( WP_REST_Request $request ) => array_shift( $this->callbacks )( $request ),
					)
				);
			}
		);
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	public function tear_down() {
		$_SERVER = $this->server_backup;
		unset( $GLOBALS['ec_cross_site_active_rest_requests'] );
		$GLOBALS['wp_rest_server'] = null;
		$this->on_site( 'wire', fn () => $this->forget_replay_markers() );
		$this->tear_down_network_sites();
	}

	private function grant( array $changes = array() ): array {
		return array_merge(
			array(
				'service_id'     => self::SERVICE,
				'scope'          => self::SCOPE,
				'source_site_id' => (int) ec_get_blog_id( 'community' ),
				'target_site_id' => (int) ec_get_blog_id( 'wire' ),
				'target_host'    => self::HOST,
				'method'         => 'POST',
				'route'          => self::ROUTE,
				'active_key_id'  => 'key-current',
				'keys'           => array(
					'key-current' => str_repeat( 'c', 64 ),
					'key-old'     => str_repeat( 'o', 64 ),
				),
			),
			$changes
		);
	}

	/** Mint the standard assertion as one service on one site. */
	private function mint( string $service_id = self::SERVICE, string $source = 'community' ) {
		return $this->on_site(
			$source,
			static fn () => ec_cross_site_build_service_assertion_headers(
				'wire',
				'POST',
				self::ROUTE,
				array(
					'body'  => self::BODY,
					'query' => self::QUERY,
				),
				$service_id,
				self::SCOPE
			)
		);
	}

	/** Build the request as the target receives it: a JSON body and string query values. */
	private function request( array $headers, string $method = 'POST', string $route = self::ROUTE, array $body = self::BODY, array $query = self::QUERY ): WP_REST_Request {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_headers( $headers );
		$request->set_body( wp_json_encode( $body ) );
		parse_str( http_build_query( $query ), $received );
		$request->set_query_params( $received );
		return $request;
	}

	/** Change claims and sign them again, so only the claim itself can be refused. */
	private function resign( array $headers, array $changes, string $secret ): WP_REST_Request {
		$headers = array_merge( $headers, $changes );
		$request = $this->request( $headers );
		$claims  = array();
		foreach ( ec_cross_site_service_assertion_headers() as $claim => $header ) {
			$claims[ $claim ] = $headers[ $header ];
		}
		$payload = ec_cross_site_service_assertion_payload(
			$claims,
			$request->get_method(),
			$request->get_route(),
			ec_cross_site_service_assertion_digest( ec_cross_site_service_assertion_canonical_query( $request->get_query_params() ) ),
			ec_cross_site_service_assertion_digest( ec_cross_site_service_assertion_request_body( $request ) )
		);
		$request->set_header( 'X-EC-Service-Signature', hash_hmac( 'sha256', $payload, $secret ) );
		return $request;
	}

	private function verify( WP_REST_Request $request, string $site_key = 'wire' ) {
		return $this->on_site( $site_key, static fn () => ec_cross_site_verify_service_assertion( null, rest_get_server(), $request ) );
	}

	private function assert_refused( $result, string $code = 'ec_service_assertion_invalid', int $status = 403 ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
	}

	/** Dispatch on the target; each callback handles one request for the route, outermost first. */
	private function dispatch( WP_REST_Request $request, callable ...$callbacks ): WP_REST_Response {
		$this->callbacks = $callbacks;
		return $this->on_site(
			'wire',
			static function () use ( $request ): WP_REST_Response {
				$server   = rest_get_server();
				$response = rest_ensure_response( $server->dispatch( $request ) );
				return apply_filters( 'rest_post_dispatch', $response, $server, $request );
			}
		);
	}

	private function has_grant( string $service_id = self::SERVICE, string $scope = self::SCOPE ): bool {
		return ec_cross_site_request_has_service_grant( $service_id, $scope );
	}

	public function test_target_accepts_a_minted_assertion_without_changing_the_user(): void {
		$headers = $this->mint();
		$this->assertCount( 11, $headers );
		$request = $this->request( $headers );
		$changes = did_action( 'set_current_user' );

		$this->assertNull( $this->verify( $request ) );

		$context = ec_cross_site_verified_service_context( $request );
		$this->assertSame( self::SERVICE, $context['service_id'] );
		$this->assertSame( self::SCOPE, $context['scope'] );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( $changes, did_action( 'set_current_user' ) );
	}

	public function test_positive_user_authentication_coexists(): void {
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$request = $this->request( array_merge( ec_cross_site_build_auth_headers( $user_id ), $this->mint() ) );
		$changes = did_action( 'set_current_user' );

		$this->assertNull( $this->verify( $request ) );
		$this->assertSame( $user_id, get_current_user_id() );
		$this->assertSame( $changes, did_action( 'set_current_user' ) );
	}

	public function test_requests_without_an_assertion_are_unchanged_and_partial_ones_refused(): void {
		$plain = new WP_REST_Request( 'GET', '/example/v1/public' );
		$this->assertSame( 'unchanged', ec_cross_site_verify_service_assertion( 'unchanged', rest_get_server(), $plain ) );

		$this->assert_refused( $this->verify( $this->request( array( 'X-EC-Service-ID' => self::SERVICE ) ) ) );
	}

	/** @dataProvider provide_unsigned_requests */
	public function test_assertion_is_bound_to_the_exact_request( array $parts ): void {
		$this->assert_refused( $this->verify( $this->request( $this->mint(), ...$parts ) ) );
	}

	public static function provide_unsigned_requests(): array {
		return array(
			'wrong route'  => array( array( 'route' => '/example/v1/records/read' ) ),
			'wrong method' => array( array( 'method' => 'PUT' ) ),
			'wrong body'   => array( array( 'body' => array( 'changed' => true ) ) ),
			'wrong query'  => array( array( 'query' => array( 'page' => 2 ) ) ),
		);
	}

	public function test_wrong_target_host_is_refused(): void {
		$_SERVER['HTTP_HOST'] = 'other.example.test';

		$this->assert_refused( $this->verify( $this->request( $this->mint() ) ) );
	}

	public function test_wrong_target_site_is_refused(): void {
		$this->assert_refused( $this->verify( $this->request( $this->mint() ), 'docs' ) );
	}

	public function test_non_loopback_caller_is_refused(): void {
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';

		$this->assert_refused( $this->verify( $this->request( $this->mint() ) ) );
	}

	public function test_forged_signature_is_refused(): void {
		$this->assert_refused( $this->verify( $this->request( array_merge( $this->mint(), array( 'X-EC-Service-Signature' => str_repeat( '0', 64 ) ) ) ) ) );
		$this->assert_refused( $this->verify( $this->resign( $this->mint(), array(), str_repeat( 'x', 64 ) ) ) );
	}

	/** @dataProvider provide_invalid_lifetimes */
	public function test_signed_lifetime_outside_the_bounds_is_refused( int $issued, int $expires ): void {
		$now     = time();
		$request = $this->resign(
			$this->mint(),
			array(
				'X-EC-Service-Issued-At'  => (string) ( $now + $issued ),
				'X-EC-Service-Expires-At' => (string) ( $now + $expires ),
			),
			str_repeat( 'c', 64 )
		);

		$this->assert_refused( $this->verify( $request ) );
	}

	public static function provide_invalid_lifetimes(): array {
		return array(
			'expired'            => array( -120, -60 ),
			'issued beyond skew' => array( 30, 60 ),
			'overlong'           => array( 0, 61 ),
		);
	}

	public function test_ungranted_scope_is_refused_even_when_signed(): void {
		$this->assert_refused( $this->verify( $this->resign( $this->mint(), array( 'X-EC-Service-Scope' => 'records:read' ), str_repeat( 'c', 64 ) ) ) );
	}

	public function test_only_a_registered_service_on_its_source_site_can_mint(): void {
		$this->assert_refused( $this->mint( 'unknown.worker' ), 'ec_service_assertion_denied' );
		$this->assert_refused( $this->mint( self::SERVICE, 'docs' ), 'ec_service_assertion_denied' );
	}

	public function test_replay_is_refused_until_the_scheduled_cleanup(): void {
		$headers = $this->mint();

		$this->assertNull( $this->verify( $this->request( $headers ) ) );
		$this->assert_refused( $this->verify( $this->request( $headers ) ), 'ec_service_assertion_replay' );

		$this->on_site(
			'wire',
			function () use ( $headers ): void {
				global $wpdb;
				$find   = "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%_ec_service_replay_%'";
				$marker = $wpdb->get_col( $find ); // phpcs:ignore WordPress.DB
				$this->assertCount( 1, $marker, 'The target site stores the marker.' );
				$this->assertSame( (int) $headers['X-EC-Service-Expires-At'] + 1, wp_next_scheduled( EC_CROSS_SITE_SERVICE_ASSERTION_REPLAY_HOOK, $marker ) );
				do_action( EC_CROSS_SITE_SERVICE_ASSERTION_REPLAY_HOOK, $marker[0] );
				$this->assertSame( array(), $wpdb->get_col( $find ) ); // phpcs:ignore WordPress.DB
			}
		);
	}

	public function test_key_rotation_accepts_overlap_keys_until_they_are_removed(): void {
		$old = array( 'X-EC-Service-Key-ID' => 'key-old' );
		$this->assertNull( $this->verify( $this->resign( $this->mint(), $old, str_repeat( 'o', 64 ) ) ) );

		$this->target_grants = array( $this->grant( array( 'keys' => array( 'key-current' => str_repeat( 'c', 64 ) ) ) ) );
		$this->assert_refused( $this->verify( $this->resign( $this->mint(), $old, str_repeat( 'o', 64 ) ) ) );
	}

	public function test_storage_failure_fails_closed_without_leaking_secrets(): void {
		$headers = $this->mint();
		$this->break_replay_store( PHP_INT_MAX );

		$error = $this->verify( $this->request( $headers ) );

		$this->assert_refused( $error, 'ec_service_assertion_unavailable', 503 );
		$this->assertStringNotContainsString( str_repeat( 'c', 64 ), serialize( $error ) );
		$this->assertStringNotContainsString( $headers['X-EC-Service-Signature'], serialize( $error ) );
	}

	public function test_service_request_uses_http_and_the_target_accepts_what_was_sent(): void {
		$this->http_answers[ self::ROUTE ] = $this->http_answer( 200, '{}' );

		$response = $this->on_site(
			'community',
			static fn () => ec_cross_site_rest_request(
				'wire',
				'POST',
				self::ROUTE,
				array(
					'user_id'           => 0,
					'body'              => self::BODY,
					'query'             => self::QUERY,
					'service_assertion' => array(
						'service_id' => self::SERVICE,
						'scope'      => self::SCOPE,
					),
				)
			)
		);

		$this->assertSame( array(), $response );
		$this->assertCount( 1, $this->http_requests );
		$sent = $this->last_http_request();
		$this->assertArrayNotHasKey( 'X-EC-Internal-User', $sent['headers'], 'User zero makes no user claim.' );

		$received = new WP_REST_Request( 'POST', $sent['path'] );
		$received->set_headers( $sent['headers'] );
		$received->set_body( $sent['args']['body'] );
		parse_str( $sent['query'], $query );
		$received->set_query_params( $query );
		$this->assertNull( $this->verify( $received ) );
	}

	/** Without deployment constants, first use provisions a keyring both sites read. */
	public function test_keyring_is_provisioned_once_and_derives_a_key_per_service(): void {
		delete_site_option( EC_CROSS_SITE_SERVICE_ASSERTION_KEYRING );

		$keys   = ec_cross_site_service_assertion_service_keys( self::SERVICE );
		$stored = get_site_option( EC_CROSS_SITE_SERVICE_ASSERTION_KEYRING );
		$root   = $stored['keys'][ $stored['active_key_id'] ];
		$this->assertSame( 64, strlen( $root ) );
		$this->assertNotSame( '', $keys['active_key_id'] );
		$this->assertSame( 64, strlen( $keys['keys'][ $keys['active_key_id'] ] ) );

		$this->assertSame( $keys, $this->on_site( 'wire', static fn () => ec_cross_site_service_assertion_service_keys( self::SERVICE ) ) );
		$this->assertSame( $stored, get_site_option( EC_CROSS_SITE_SERVICE_ASSERTION_KEYRING ), 'The keyring is reused.' );

		$this->assertNotSame( $keys['keys'], ec_cross_site_service_assertion_service_keys( 'worker.beta' )['keys'] );
		$this->assertNotContains( $root, $keys['keys'], 'The root key is never exposed.' );
		$this->assertSame( array(), ec_cross_site_service_assertion_service_keys( 'bad service id' )['keys'] );
	}

	public function test_unusable_keyring_is_replaced(): void {
		update_site_option(
			EC_CROSS_SITE_SERVICE_ASSERTION_KEYRING,
			array(
				'active_key_id' => 'weak',
				'keys'          => array( 'weak' => 'short' ),
			)
		);

		$keys = ec_cross_site_service_assertion_service_keys( self::SERVICE );

		$this->assertNotSame( 'weak', $keys['active_key_id'] );
		$this->assertSame( 64, strlen( $keys['keys'][ $keys['active_key_id'] ] ) );
	}

	public function test_provisioned_keys_keep_every_refusal(): void {
		$keys                = ec_cross_site_service_assertion_service_keys( self::SERVICE );
		$secret              = $keys['keys'][ $keys['active_key_id'] ];
		$other               = ec_cross_site_service_assertion_service_keys( 'worker.beta' );
		$grant               = $this->grant( $keys );
		$this->source_grants = array( $grant );
		$this->target_grants = array( $grant );

		$headers = $this->mint();
		$this->assertSame( $keys['active_key_id'], $headers['X-EC-Service-Key-ID'] );
		$this->assertNull( $this->verify( $this->request( $headers ) ) );
		$this->assert_refused( $this->verify( $this->request( $headers ) ), 'ec_service_assertion_replay' );

		$this->assert_refused( $this->verify( $this->request( $this->mint(), 'POST', self::ROUTE, array( 'z' => 3 ) ) ) );
		$this->assert_refused( $this->verify( $this->request( array_merge( $this->mint(), array( 'X-EC-Service-Signature' => str_repeat( 'a', 64 ) ) ) ) ) );
		$this->assert_refused( $this->verify( $this->resign( $this->mint(), array(), $other['keys'][ $other['active_key_id'] ] ) ), 'ec_service_assertion_invalid' );
		$expired = array(
			'X-EC-Service-Issued-At'  => (string) ( time() - 120 ),
			'X-EC-Service-Expires-At' => (string) ( time() - 60 ),
		);
		$this->assert_refused( $this->verify( $this->resign( $this->mint(), $expired, $secret ) ) );
	}

	public function test_refused_assertion_never_reaches_the_route(): void {
		$called   = false;
		$headers  = array_merge( $this->mint(), array( 'X-EC-Service-Signature' => str_repeat( '0', 64 ) ) );
		$response = $this->dispatch(
			$this->request( $headers ),
			static function () use ( &$called ): array {
				$called = true;
				return array();
			}
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( $called );
	}

	public function test_active_request_grant_must_match_exactly(): void {
		$request = $this->request( $this->mint() );
		$this->assertNull( ec_cross_site_current_rest_request() );
		$this->assertFalse( $this->has_grant(), 'No request is active outside REST callbacks.' );

		$response = $this->dispatch(
			$request,
			function ( WP_REST_Request $active ): array {
				$this->assertSame( $active, ec_cross_site_current_rest_request() );
				$this->assertTrue( $this->has_grant() );
				$this->assertFalse( $this->has_grant( self::SERVICE, 'records:read' ) );
				$this->assertFalse( $this->has_grant( 'worker.beta' ) );

				$this->target_grants = array();
				$this->assertFalse( $this->has_grant(), 'Removing the grant revokes the active request.' );
				$this->target_grants = array( $this->grant( array( 'route' => '/example/v1/records/read' ) ) );
				$this->assertFalse( $this->has_grant(), 'Another route.' );
				$this->target_grants = array( $this->grant( array( 'source_site_id' => 3 ) ) );
				$this->assertFalse( $this->has_grant(), 'Another source site.' );
				$this->target_grants = array( $this->grant() );
				return array( 'done' => true );
			}
		);

		$this->assertSame( array( 'done' => true ), $response->get_data(), 'Tracking leaves the response unchanged.' );
		$this->assertNull( ec_cross_site_current_rest_request() );
		$this->assertFalse( $this->has_grant(), 'A released request has no grant.' );
	}

	public function test_nested_requests_do_not_inherit_the_grant(): void {
		$request = $this->request( $this->mint() );
		$nested  = new WP_REST_Request( 'POST', self::ROUTE );
		$invalid = new WP_REST_Request( 'POST', self::ROUTE );
		$invalid->set_query_params( array( 'page' => 'not-a-number' ) );
		$bound_after_error = null;
		add_filter(
			'rest_request_before_callbacks',
			static function ( $response ) use ( &$bound_after_error ) {
				if ( is_wp_error( $response ) ) {
					$bound_after_error = ec_cross_site_current_rest_request();
				}
				return $response;
			},
			11
		);
		// Core re-checks permissions here, so the outer request must still be active.
		$during_post_dispatch = null;
		add_filter(
			'rest_post_dispatch',
			function ( $response ) use ( &$during_post_dispatch ) {
				$during_post_dispatch = $this->has_grant();
				return $response;
			},
			19
		);

		$response = $this->dispatch(
			$request,
			function () use ( $request, $nested, $invalid, &$bound_after_error ): array {
				$this->assertSame( array( 'nested' => true ), rest_do_request( $nested )->get_data() );
				$this->assertSame( $request, ec_cross_site_current_rest_request() );
				$this->assertTrue( $this->has_grant(), 'The outer grant applies again.' );

				$this->assertSame( 400, rest_do_request( $invalid )->get_status() );
				$this->assertSame( $request, $bound_after_error, 'A request refused before its callbacks is not bound.' );
				return array();
			},
			function () use ( $nested ): array {
				$this->assertSame( $nested, ec_cross_site_current_rest_request() );
				$this->assertFalse( $this->has_grant() );
				return array( 'nested' => true );
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $during_post_dispatch );
		$this->assertNull( ec_cross_site_current_rest_request() );
	}

	public function test_release_drops_a_nested_request_that_never_finished(): void {
		$request = $this->request( $this->mint() );

		$response = $this->dispatch(
			$request,
			function () use ( $request ): array {
				try {
					rest_do_request( new WP_REST_Request( 'POST', self::ROUTE ) );
				} catch ( RuntimeException $error ) {
					$this->assertNotSame( $request, ec_cross_site_current_rest_request(), 'The crashed request is still bound.' );
				}
				return array();
			},
			static function (): void {
				throw new RuntimeException( 'Route crashed.' );
			}
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( ec_cross_site_current_rest_request() );
		$this->assertSame( 'kept', ec_cross_site_release_rest_request( 'kept', rest_get_server(), $request ), 'Releasing an unbound request does nothing.' );
		$this->assertNull( ec_cross_site_current_rest_request() );
	}

	/** Consumers own their vocabulary; the shared contract names none of them. */
	public function test_contract_stays_free_of_product_terms(): void {
		foreach ( array( 'inc/core/service-assertions.php', 'docs/service-assertions.md' ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/shop|events|commerce|payment|stripe|shippo/i', (string) file_get_contents( EXTRACHILL_NETWORK_PLUGIN_DIR . $file ), $file );
		}
	}
}

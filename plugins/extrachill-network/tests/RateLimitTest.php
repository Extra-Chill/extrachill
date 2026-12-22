<?php
/**
 * Tests for the shared fixed-window rate limiter and its feature adapters.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

/**
 * Runs the production cache store against core's object cache, flagged external.
 *
 * @group rate-limit
 */
class RateLimitTest extends WP_UnitTestCase {

	/**
	 * Object cache in place before the test.
	 *
	 * @var WP_Object_Cache
	 */
	private $original_cache;

	/**
	 * Request server values before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $original_server;

	public function set_up() {
		parent::set_up();
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/security-classifier.php';
		$this->original_cache  = $GLOBALS['wp_object_cache'];
		$this->original_server = $_SERVER;
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
		wp_using_ext_object_cache( true );
		// Counters belong to wall-clock minutes; never start one about to end.
		$remaining = 60 - time() % 60;
		if ( $remaining < 5 ) {
			sleep( $remaining );
		}
	}

	public function tear_down() {
		$GLOBALS['wp_object_cache'] = $this->original_cache;
		$_SERVER                    = $this->original_server;
		wp_using_ext_object_cache( false );
		parent::tear_down();
	}

	public function test_admits_up_to_the_limit_and_counts_rejections(): void {
		$this->assertSame( 0, extrachill_rate_limit_count( 'client', 60 ) );
		$this->assertTrue( extrachill_rate_limit_admit( 'client', 2, 60 ) );
		$this->assertTrue( extrachill_rate_limit_admit( 'client', 2, 60 ), 'The exact limit is admitted.' );

		$retry = extrachill_rate_limit_admit( 'client', 2, 60 );
		$this->assertIsInt( $retry );
		$this->assertGreaterThanOrEqual( 1, $retry );
		$this->assertLessThanOrEqual( 60, $retry );

		$this->assertSame( 3, extrachill_rate_limit_count( 'client', 60 ), 'Rejected attempts are counted.' );
		$this->assertSame( 3, extrachill_rate_limit_count( 'client', 60 ), 'Counting is read-only.' );
		$this->assertTrue( extrachill_rate_limit_admit( 'another-client', 2, 60 ), 'Keys are isolated.' );
	}

	public function test_reset_clears_the_current_window(): void {
		extrachill_rate_limit_admit( 'client', 1, 60 );
		$this->assertTrue( extrachill_rate_limit_reset( 'client', 60 ) );
		$this->assertSame( 0, extrachill_rate_limit_count( 'client', 60 ) );
		$this->assertTrue( extrachill_rate_limit_admit( 'client', 1, 60 ) );
	}

	public function test_failed_increment_refuses(): void {
		$GLOBALS['wp_object_cache'] = new class() extends WP_Object_Cache {
			public function incr( $key, $offset = 1, $group = 'default' ) {
				return false;
			}
		};
		$this->assertTrue( extrachill_rate_limit_admit( 'client', 2, 60 ), 'The first admission only adds.' );
		$this->assert_unavailable( extrachill_rate_limit_admit( 'client', 2, 60 ) );
	}

	public function test_missing_persistent_cache_fails_closed(): void {
		wp_using_ext_object_cache( false );
		$this->assert_unavailable( extrachill_rate_limit_admit( 'client', 2, 60 ) );
		$this->assert_unavailable( extrachill_rate_limit_count( 'client', 60 ) );
		$this->assert_unavailable( extrachill_rate_limit_reset( 'client', 60 ) );
	}

	/**
	 * @dataProvider invalid_stores
	 *
	 * @param mixed $store Replacement store.
	 */
	public function test_invalid_replacement_store_fails_closed( $store ): void {
		add_filter( 'extrachill_rate_limit_store', static fn() => $store );
		$this->assert_unavailable( extrachill_rate_limit_admit( 'client', 2, 60 ) );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalid_stores(): array {
		return array(
			'not callable'   => array( 'not_callable' ),
			'invalid result' => array( static fn() => false ),
		);
	}

	public function test_new_window_starts_empty(): void {
		$start = time();
		$this->assertTrue( extrachill_rate_limit_admit( 'rollover', 1, 1 ) );
		while ( time() === $start ) {
			usleep( 1000 );
		}
		$this->assertSame( 0, extrachill_rate_limit_count( 'rollover', 1 ) );
		$this->assertTrue( extrachill_rate_limit_admit( 'rollover', 1, 1 ) );
	}

	/**
	 * @dataProvider api_adapters
	 *
	 * @param string $kind Adapter kind.
	 */
	public function test_api_adapter_keeps_its_public_error_contract( string $kind ): void {
		$adapter = 'extrachill_api_check_public_' . $kind . '_rate_limit';
		$request = new WP_REST_Request();

		$this->assertTrue( $adapter( $request, 'scope', 1 ) );
		$error = $adapter( $request, 'scope', 1 );
		$this->assertWPError( $error );
		$this->assertSame( 'public_' . $kind . '_rate_limited', $error->get_error_code() );
		$data = $error->get_error_data();
		$this->assertSame( 429, $data['status'] );
		$this->assertSame( (string) $data['retry_after'], $data['headers']['Retry-After'] );

		wp_using_ext_object_cache( false );
		$this->assertSame( 'api_rate_limiter_unavailable', $adapter( $request, 'other', 1 )->get_error_code() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function api_adapters(): array {
		return array(
			'read'  => array( 'read' ),
			'write' => array( 'write' ),
		);
	}

	public function test_analytics_adapter_admits_240_writes_then_refuses(): void {
		for ( $i = 1; $i <= 240; ++$i ) {
			$this->assertTrue( extrachill_analytics_check_public_write_rate_limit(), "Write {$i} is admitted." );
		}
		$error = extrachill_analytics_check_public_write_rate_limit();
		$this->assertWPError( $error );
		$this->assertSame( 'analytics_write_rate_limited', $error->get_error_code() );
		$this->assertSame( 429, $error->get_error_data()['status'] );

		wp_using_ext_object_cache( false );
		$error = extrachill_analytics_check_public_write_rate_limit();
		$this->assertWPError( $error );
		$this->assertSame( 'analytics_write_limiter_unavailable', $error->get_error_code() );
		$this->assertSame( 503, $error->get_error_data()['status'] );
	}

	/**
	 * Assert the limiter's fail-closed error.
	 *
	 * @param mixed $result Limiter result.
	 */
	private function assert_unavailable( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'rate_limiter_unavailable', $result->get_error_code() );
	}
}

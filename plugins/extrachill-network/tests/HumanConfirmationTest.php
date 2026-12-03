<?php
/**
 * Tests for transport confirmation records.
 *
 * @package ExtraChillNetwork
 */

class HumanConfirmationTest extends WP_UnitTestCase {

	private const ISOLATED_GLOBALS = array(
		'wp_rest_server',
		'ec_cross_site_active_rest_requests',
		'ec_human_confirmation_context',
		'ec_in_cross_site_dispatch',
	);

	private array $previous_globals = array();
	private int $previous_user_id   = 0;

	public function set_up(): void {
		parent::set_up();
		$this->previous_globals = array_intersect_key( $GLOBALS, array_flip( self::ISOLATED_GLOBALS ) );
		$this->previous_user_id = get_current_user_id();
	}

	public function tear_down(): void {
		// Internal REST dispatch does not fire rest_post_dispatch to release the outer request.
		foreach ( self::ISOLATED_GLOBALS as $key ) {
			if ( array_key_exists( $key, $this->previous_globals ) ) {
				$GLOBALS[ $key ] = $this->previous_globals[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		parent::tear_down();
		wp_set_current_user( $this->previous_user_id );
	}

	public function test_grant_is_bound_and_single_use(): void {
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$binding = array(
			'ability' => 'example/write',
			'input'   => ec_human_confirmation_digest( array( 'id' => 2 ) ),
			'version' => 'v1',
		);
		$handle  = ec_human_confirmation_store(
			'grant',
			array(
				'key'     => 'agreement',
				'channel' => 'form',
				'binding' => $binding,
			)
		);
		$this->assertNotNull( $handle );
		$context = ec_human_confirmation_rehydrate( $handle );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertArrayNotHasKey( 'grant', ec_human_confirmation_rehydrate( $handle ) );
		$this->assertNull( ec_human_confirmation_with_context( $context, static fn () => ec_human_confirmation_consume( 'agreement', $binding ) ) );
		wp_set_current_user( $user );

		ec_human_confirmation_with_context(
			$context,
			function () use ( $binding, $handle ) {
				$this->assertSame( $handle, ec_human_confirmation_forward_handle() );
				$this->assertNull( ec_human_confirmation_consume( 'agreement', array( 'input' => ec_human_confirmation_digest( array( 'id' => 3 ) ) ) + $binding ) );
				$this->assertNotNull( ec_human_confirmation_consume( 'agreement', $binding ) );
				$this->assertNull( ec_human_confirmation_consume( 'agreement', $binding ) );
			}
		);
		$this->assertSame( array(), ec_human_confirmation_context() );
	}

	public function test_expired_grant_cannot_be_consumed(): void {
		wp_set_current_user( self::factory()->user->create() );
		$binding = array( 'ability' => 'example/write' );
		$handle  = ec_human_confirmation_store(
			'grant',
			array(
				'key'     => 'agreement',
				'channel' => 'form',
				'binding' => $binding,
			)
		);
		$context = ec_human_confirmation_rehydrate( $handle );
		ec_human_confirmation_on_storage_site(
			static function () use ( $handle ) {
				$key = '_ec_confirmation_' . $handle;
				update_option( $key, array( 'expires' => time() - 1 ) + get_option( $key ) );
			}
		);
		$this->assertNull( ec_human_confirmation_with_context( $context, static fn () => ec_human_confirmation_consume( 'agreement', $binding ) ) );
	}

	public function test_in_process_dispatch_rehydrates_only_for_target_user(): void {
		$user  = self::factory()->user->create();
		$other = self::factory()->user->create();
		wp_set_current_user( $user );
		// Do not add the test route to a server shared with another test.
		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();
		$server->register_route(
			'ec-confirmation-test/v1',
			'/ec-confirmation-test/v1/check',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => '__return_true',
					'callback'            => static fn () => array( 'available' => ec_human_confirmation_available() ),
				),
			)
		);
		ec_human_confirmation_with_context(
			array(
				'can_confirm' => true,
				'channel'     => 'form',
			),
			function () use ( $other ) {
				$route = '/ec-confirmation-test/v1/check';
				$this->assertSame( array( 'available' => true ), ec_cross_site_rest_request_in_process( 'main', 'POST', $route ) );
				$this->assertSame( array( 'available' => false ), ec_cross_site_rest_request_in_process( 'main', 'POST', $route, array( 'user_id' => $other ) ) );
				$this->assertTrue( ec_human_confirmation_available() );
			}
		);
	}

	public function test_http_loopback_forwards_handle_and_preserves_challenge(): void {
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$intercept = function ( $preempt, $args ) use ( $user ) {
			$handle = $args['headers']['X-EC-Human-Confirmation'];
			$this->assertSame( 0, $args['redirection'] );
			$this->assertTrue( ec_human_confirmation_rehydrate( $handle )['can_confirm'] );
			wp_set_current_user( self::factory()->user->create() );
			try {
				$this->assertFalse( ec_human_confirmation_rehydrate( $handle )['can_confirm'] );
			} finally {
				wp_set_current_user( $user );
			}
			return array(
				'response' => array( 'code' => 409 ),
				'body'     => wp_json_encode(
					array(
						'code'    => 'human_confirmation_required',
						'message' => 'Confirm this operation.',
						'data'    => array( 'confirmation' => array( 'key' => 'agreement' ) ),
					)
				),
			);
		};
		add_filter( 'pre_http_request', $intercept, 10, 2 );
		try {
			$error = ec_human_confirmation_with_context(
				array(
					'can_confirm' => true,
					'channel'     => 'form',
				),
				static fn () => ec_cross_site_rest_request( 'shop', 'POST', '/wp-abilities/v1/abilities/example/confirmation-test/run' )
			);
			$this->assertSame( 'human_confirmation_required', $error->get_error_code() );
			$this->assertSame( array( 'key' => 'agreement' ), $error->get_error_data()['confirmation'] );
		} finally {
			remove_filter( 'pre_http_request', $intercept, 10 );
		}
	}

	public function test_forwarded_context_is_user_bound_and_expires(): void {
		$user = self::factory()->user->create();
		wp_set_current_user( $user );
		$handle  = ec_human_confirmation_with_context(
			array(
				'can_confirm' => true,
				'channel'     => 'form',
			),
			'ec_human_confirmation_forward_handle'
		);
		$request = new WP_REST_Request( 'POST', '/example/write' );
		$request->set_header( 'X-EC-Human-Confirmation', $handle );
		ec_cross_site_bind_rest_request( null, null, $request );
		try {
			$this->assertTrue( ec_human_confirmation_available() );
			wp_set_current_user( self::factory()->user->create() );
			$this->assertFalse( ec_human_confirmation_available() );
			wp_set_current_user( $user );
			ec_human_confirmation_on_storage_site(
				static function () use ( $handle ) {
					$key = '_ec_confirmation_' . $handle;
					update_option( $key, array( 'expires' => time() - 1 ) + get_option( $key ) );
				}
			);
			$this->assertFalse( ec_human_confirmation_available() );
		} finally {
			ec_cross_site_release_rest_request( null, null, $request );
		}
	}
}

<?php
/**
 * Logins and registrations whose refresh token can't be stored.
 *
 * The failure is forced at the database write, so wp-native-auth's own error
 * travels through each flow.
 *
 * @package ExtraChill\Users\Tests
 */

require_once dirname( __DIR__ ) . '/support/OAuthFlowFixtures.php';

class Test_Token_Mint_Failure extends WP_UnitTestCase {

	use ExtraChill_Users_OAuth_Flow_Fixtures;

	private const PASSWORD = 'secure-password';

	/** @var string[] Logins announced through `wp_login`. */
	private $logins = array();

	/** @var int Refresh token writes that were made to fail. */
	private $failed_writes = 0;

	/** @var string|null */
	private $original_remote_addr = null;

	/** @var bool */
	private $suppressed_errors = false;

	protected function setUp(): void {
		global $wpdb;

		parent::setUp();
		$this->set_up_oauth();
		$this->suppressed_errors = $wpdb->suppress_errors( false );
		$this->logins            = array();
		$this->failed_writes     = 0;

		// The login limiter fails closed without a client address and a store.
		$this->original_remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR']     = '203.0.113.40';
		add_filter( 'extrachill_rate_limit_store', static fn() => static fn() => 0 );

		add_action( 'wp_login', array( $this, 'record_login' ) );
		// Both filters return the callable to run, not its result.
		add_filter( 'extrachill_users_registration_turnstile_verifier', static fn() => '__return_true' );
		add_filter( 'extrachill_users_registration_admitter', static fn() => '__return_true' );
	}

	protected function tearDown(): void {
		$this->restore_token_writes();
		if ( null === $this->original_remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->original_remote_addr;
		}
		$this->tear_down_oauth();
		parent::tearDown();
	}

	public function record_login( $user_login ): void {
		$this->logins[] = (string) $user_login;
	}

	public function break_token_write( $query ) {
		if ( str_starts_with( $query, 'INSERT INTO `' . wp_native_auth_refresh_tokens_table_name() . '`' ) ) {
			++$this->failed_writes;
			return 'INVALID REFRESH TOKEN WRITE';
		}

		return $query;
	}

	private function fail_token_writes(): void {
		global $wpdb;
		$wpdb->suppress_errors( true );
		add_filter( 'query', array( $this, 'break_token_write' ) );
	}

	private function restore_token_writes(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, 'break_token_write' ) );
		$wpdb->suppress_errors( $this->suppressed_errors );
	}

	/** The client gets the storage error, and nothing signed the account in. */
	private function assert_mint_failed( $result, int $user_id ): void {
		$this->assertSame( 1, $this->failed_writes, 'the refresh token write was attempted and failed' );
		$this->assertWPError( $result );
		$this->assertSame( 'refresh_token_storage_failed', $result->get_error_code() );
		$this->assertSame( 500, rest_convert_error_to_response( $result )->get_status() );
		$this->assertSame( array(), $this->logins );
		$this->assert_not_signed_in( $user_id );
	}

	private function log_in( string $identifier ) {
		return extrachill_users_login_with_tokens(
			$identifier,
			self::PASSWORD,
			$this->device_id,
			array(
				'set_cookie'  => true,
				'device_name' => 'browser',
				'redirect_to' => $this->return_to,
			)
		);
	}

	private function register( string $email ) {
		return extrachill_users_register_with_tokens(
			array(
				'email'            => $email,
				'password'         => self::PASSWORD,
				'password_confirm' => self::PASSWORD,
				'device_id'        => $this->device_id,
				'device_name'      => 'browser',
				'set_cookie'       => true,
			)
		);
	}

	private function google_login( string $email ) {
		return ec_google_login_with_tokens(
			$this->sign(
				array(
					'sub'            => 'google-sub',
					'aud'            => 'google-client',
					'iss'            => 'accounts.google.com',
					'exp'            => time() + 3600,
					'iat'            => time(),
					'email'          => $email,
					'email_verified' => true,
					'name'           => 'Google User',
				)
			),
			$this->device_id,
			array(
				'set_cookie'  => true,
				'device_name' => 'browser',
			)
		);
	}

	private function assert_signed_in( array $result, WP_User $user ): void {
		$this->assertSame( $user->ID, $result['user']['id'] );
		$this->assertSame( array( $user->ID ), $this->auth_cookie_users );
		$this->assertSame( array( $user->user_login ), $this->logins );
		$this->assertSame( $user->ID, get_current_user_id() );
		$this->assert_usable_tokens( $result, $user->ID, 'browser' );
	}

	public function test_mint_returns_the_storage_error(): void {
		$user = $this->community_member( 'fan@example.com' );
		$this->fail_token_writes();

		$this->assert_mint_failed( extrachill_users_mint_token_pair( $user->ID, $this->device_id ), $user->ID );
	}

	public function test_password_login_fails_without_signing_in_and_can_be_retried(): void {
		$user = $this->community_member( 'fan@example.com' );
		wp_set_password( self::PASSWORD, $user->ID );
		$this->fail_token_writes();

		$this->assert_mint_failed( $this->log_in( 'fan@example.com' ), $user->ID );

		$this->restore_token_writes();
		$result = $this->log_in( 'fan@example.com' );

		$this->assertIsArray( $result );
		$this->assertSame(
			array( 'access_token', 'access_expires_at', 'refresh_token', 'refresh_expires_at', 'redirect_url', 'user' ),
			array_keys( $result )
		);
		$this->assertSame( $this->return_to, $result['redirect_url'] );
		$this->assert_signed_in( $result, $user );
	}

	public function test_failed_registration_mint_leaves_an_account_that_can_log_in(): void {
		$this->fail_token_writes();

		$result = $this->register( 'new-fan@example.com' );

		$user = get_user_by( 'email', 'new-fan@example.com' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assert_mint_failed( $result, $user->ID );
		$this->assertStringContainsString( 'Your account was created', $result->get_error_message() );
		$this->assertStringContainsString( 'log in with your email and password', $result->get_error_message() );

		$this->restore_token_writes();
		$login = $this->log_in( 'new-fan@example.com' );

		$this->assertIsArray( $login );
		$this->assert_signed_in( $login, $user );
	}

	public function test_registration_still_signs_in_with_the_same_response(): void {
		$result = $this->register( 'new-fan@example.com' );

		$this->assertIsArray( $result );
		$this->assertSame(
			array( 'access_token', 'access_expires_at', 'refresh_token', 'refresh_expires_at', 'onboarding_completed', 'redirect_url', 'user' ),
			array_keys( $result )
		);
		$this->assert_signed_in( $result, get_user_by( 'email', 'new-fan@example.com' ) );
	}

	public function test_oauth_login_of_a_member_fails_without_signing_in(): void {
		$user = $this->community_member( 'fan@example.com' );
		$this->fail_token_writes();

		$result = $this->google_login( 'fan@example.com' );

		$this->assert_mint_failed( $result, $user->ID );
		$this->assertStringNotContainsString( 'account was created', $result->get_error_message() );
	}

	public function test_failed_oauth_registration_mint_leaves_an_account_that_can_sign_in(): void {
		$this->fail_token_writes();

		$result = $this->google_login( 'new-fan@example.com' );

		$user = ec_get_user_by_google_id( 'google-sub' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assert_mint_failed( $result, $user->ID );
		$this->assertStringContainsString( 'Your account was created', $result->get_error_message() );

		$this->restore_token_writes();
		$login = $this->google_login( 'new-fan@example.com' );

		$this->assertIsArray( $login );
		$this->assert_signed_in( $login, $user );
	}

	public function test_apple_login_fails_without_signing_in(): void {
		$user = $this->community_member( 'relay@privaterelay.appleid.com' );
		$this->fail_token_writes();

		$result = ec_apple_login_with_tokens(
			$this->sign( $this->apple_claims() ),
			$this->device_id,
			array( 'raw_nonce' => 'raw-nonce' )
		);

		$this->assert_mint_failed( $result, $user->ID );
	}
}

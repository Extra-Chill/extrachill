<?php
/**
 * Shared fixtures for the OAuth flow tests.
 *
 * Everything inside WordPress is real: users, meta, options, transients, the
 * community site and the wp-native-auth token stack. Only the edges are
 * replaced: provider HTTP (`pre_http_request`), mail (`pre_wp_mail`) and
 * cookie headers (`send_auth_cookies`, `ec_oauth_web_pre_set_cookie`).
 *
 * @package ExtraChill\Users\Tests
 */

require_once __DIR__ . '/fixtures.php';

trait ExtraChill_Users_OAuth_Flow_Fixtures {

	/** @var OpenSSLAsymmetricKey|null Throwaway provider signing key. */
	private static $signing_key = null;

	/** @var array<string,array<string,mixed>> Provider responses (decoded JSON) by URL. */
	private $provider_responses = array();

	/** @var list<array{url:string,args:array<string,mixed>}> Requests sent to providers. */
	private $provider_requests = array();

	/** @var array<string,array{value:string,attributes:array<string,mixed>}> Last browser-binding cookie by name. */
	private $flow_cookies = array();

	/** @var int[] Users given an auth cookie. */
	private $auth_cookie_users = array();

	/** @var list<array{0:int,1:array<string,mixed>}> Logins paused by the test challenge policy. */
	private $challenges = array();

	/** @var array<string,string> */
	private $original_cookies = array();

	/** @var string */
	private $device_id = '12345678-1234-4234-8234-123456789abc';

	/** @var string */
	private $return_to = 'https://community.extrachill.com/feature/';

	public static function wpSetUpBeforeClass(): void {
		ec_users_tests_ensure_site( (int) ec_get_blog_id( 'community' ) );
		$signing_key = openssl_pkey_new(
			array(
				'config'           => __DIR__ . '/openssl.cnf',
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		self::assertNotFalse( $signing_key, 'OpenSSL could not generate the provider signing key.' );
		self::$signing_key = $signing_key;
	}

	public static function wpTearDownAfterClass(): void {
		self::$signing_key = null;
	}

	private function set_up_oauth(): void {
		if ( ! wp_has_ability_category( 'extrachill-users' ) ) {
			do_action( 'wp_abilities_api_categories_init' );
		}
		if ( ! wp_has_ability( 'extrachill/create-user' ) ) {
			do_action( 'wp_abilities_api_init' );
		}

		$details = openssl_pkey_get_details( self::$signing_key );
		$jwks    = array(
			'keys' => array(
				array(
					'kid' => 'local',
					'kty' => 'RSA',
					'n'   => $this->base64url( $details['rsa']['n'] ),
					'e'   => $this->base64url( $details['rsa']['e'] ),
				),
			),
		);

		$this->provider_requests  = array();
		$this->provider_responses = array(
			'https://appleid.apple.com/auth/keys' => $jwks,
			EC_GOOGLE_JWKS_URL                    => $jwks,
		);
		$this->flow_cookies       = array();
		$this->auth_cookie_users  = array();
		$this->challenges         = array();
		$this->original_cookies   = $_COOKIE;

		update_site_option( 'extrachill_apple_bundle_id', 'com.extrachill.app' );
		update_site_option( 'extrachill_apple_client_id', 'com.extrachill.web' );
		update_site_option( 'extrachill_google_client_id', 'google-client' );

		$community = (int) ec_get_blog_id( 'community' );
		update_blog_option( $community, 'home', 'https://community.extrachill.com' );
		update_blog_option( $community, 'permalink_structure', '/%postname%/' );

		add_filter( 'pre_http_request', array( $this, 'answer_provider_request' ), 10, 3 );
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_action( 'set_auth_cookie', array( $this, 'record_auth_cookie' ), 10, 4 );
		add_filter( 'ec_oauth_web_pre_set_cookie', array( $this, 'record_flow_cookie' ), 10, 4 );
		add_filter( 'extrachill_users_registration_newsletter_subscriber', '__return_empty_string' );
	}

	private function tear_down_oauth(): void {
		wp_native_auth_unregister_challenge_policy( 'oauth-test' );
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		$_COOKIE = $this->original_cookies;
		wp_set_current_user( 0 );
	}

	/** Provider edge: answer a known URL and fail on any other request. */
	public function answer_provider_request( $response, array $args, string $url ): array {
		unset( $response );
		$this->provider_requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		$this->assertArrayHasKey( $url, $this->provider_responses, 'Unexpected HTTP request: ' . $url );

		return array(
			'headers'  => array( 'cache-control' => 'max-age=3600' ),
			'body'     => wp_json_encode( $this->provider_responses[ $url ] ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	public function record_auth_cookie( $cookie, $expire, $expiration, $user_id ): void {
		unset( $cookie, $expire, $expiration );
		$this->auth_cookie_users[] = (int) $user_id;
	}

	/** Browser edge: keep the cookie the way a browser would and skip the header. */
	public function record_flow_cookie( $sent, string $name, string $value, array $attributes ): bool {
		unset( $sent );
		$this->flow_cookies[ $name ] = array(
			'value'      => $value,
			'attributes' => $attributes,
		);
		if ( '' === $value ) {
			unset( $_COOKIE[ $name ] );
		} else {
			$_COOKIE[ $name ] = $value;
		}

		return true;
	}

	/**
	 * Requests sent to one provider URL.
	 *
	 * @return list<array<string,mixed>> Request arguments.
	 */
	private function requests_to( string $url ): array {
		$matching = array();
		foreach ( $this->provider_requests as $request ) {
			if ( $url === $request['url'] ) {
				$matching[] = $request['args'];
			}
		}

		return $matching;
	}

	private function base64url( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url encoding for JWT fixtures.
	}

	private function sign( array $claims ): string {
		$header    = array(
			'alg' => 'RS256',
			'kid' => 'local',
		);
		$body      = $this->base64url( wp_json_encode( $header ) ) . '.' . $this->base64url( wp_json_encode( $claims ) );
		$signature = '';
		openssl_sign( $body, $signature, self::$signing_key, OPENSSL_ALGO_SHA256 );

		return $body . '.' . $this->base64url( $signature );
	}

	private function apple_claims( array $overrides = array() ): array {
		return array_merge(
			array(
				'sub'              => 'apple-sub',
				'aud'              => 'com.extrachill.app',
				'iss'              => 'https://appleid.apple.com',
				'exp'              => time() + 3600,
				'iat'              => time(),
				'nonce'            => hash( 'sha256', 'raw-nonce' ),
				'email'            => 'relay@privaterelay.appleid.com',
				'email_verified'   => true,
				'is_private_email' => 'true',
			),
			$overrides
		);
	}

	/** Create an account that belongs to the community site. */
	private function community_member( string $email, string $display_name = 'Existing Member' ): WP_User {
		$user_id = self::factory()->user->create(
			array(
				'user_email'   => $email,
				'display_name' => $display_name,
			)
		);
		add_user_to_blog( (int) ec_get_blog_id( 'community' ), $user_id, 'subscriber' );

		return get_user_by( 'id', $user_id );
	}

	/** Pause every login through wp-native-auth's real challenge loop. */
	private function challenge_every_login(): void {
		$registered = wp_native_auth_register_challenge_policy(
			'oauth-test',
			function ( WP_User $user, array $context ): array {
				$this->challenges[] = array( (int) $user->ID, $context );
				return array( 'type' => 'test-code' );
			},
			static function ( WP_User $user, array $response ): bool {
				unset( $user );
				return '123456' === ( $response['code'] ?? '' );
			}
		);
		$this->assertTrue( $registered );
	}

	private function count_users_on_network(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counts every account, whatever its site membership.
	}

	/** No cookie, current user or refresh session exists for the account. */
	private function assert_not_signed_in( int $user_id ): void {
		$this->assertSame( array(), $this->auth_cookie_users );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( array(), wp_native_auth_list_user_sessions( $user_id ) );
	}

	/** The response carries tokens that wp-native-auth itself accepts. */
	private function assert_usable_tokens( array $response, int $user_id, string $device_name ): void {
		$this->assertSame( $user_id, wp_native_auth_validate_access_token( $response['access_token'] ) );
		$this->assertGreaterThan( time(), strtotime( $response['access_expires_at'] ) );
		$this->assertGreaterThan( strtotime( $response['access_expires_at'] ), strtotime( $response['refresh_expires_at'] ) );

		$session = wp_native_auth_find_refresh_session_by_token( $response['refresh_token'] );
		$this->assertIsArray( $session );
		$this->assertSame( $user_id, (int) $session['user_id'] );
		$this->assertSame( $this->device_id, $session['device_id'] );
		$this->assertSame( $device_name, wp_native_auth_list_user_sessions( $user_id )[0]['device_name'] );
	}

	/** The destination is unchanged except for the one-time token that confirms the new account. */
	private function assert_new_account_redirect( string $expected, string $redirect_url, int $user_id ): void {
		$this->assertSame( $expected, remove_query_arg( EC_USERS_ACCOUNT_CREATED_PARAM, $redirect_url ) );
		parse_str( (string) wp_parse_url( $redirect_url, PHP_URL_QUERY ), $query );
		$this->assertTrue( ec_users_consume_account_created_token( $query[ EC_USERS_ACCOUNT_CREATED_PARAM ] ?? '', $user_id ) );
	}

	/** A web sign-in paused for 2FA: the login block can resume it, and nobody is signed in. */
	private function assert_challenge_handoff( array $result, string $provider ): void {
		$this->assertSame( array( 'redirect_url' ), array_keys( $result ) );
		$this->assertStringStartsWith( 'https://community.extrachill.com/login/', $result['redirect_url'] );
		$this->assertStringContainsString( 'oauth_challenge=1', $result['redirect_url'] );

		$staged = ec_oauth_web_read_challenge();
		$this->assertIsArray( $staged );
		$this->assertTrue( $staged['challenge']['challenge_required'] );
		$this->assertArrayNotHasKey( 'access_token', $staged['challenge'] );
		$this->assertArrayNotHasKey( 'refresh_token', $staged['challenge'] );

		$this->assertCount( 1, $this->challenges );
		list( $user_id, $context ) = $this->challenges[0];
		$this->assertSame( $provider, $context['extrachill']['provider'] );
		$this->assert_not_signed_in( $user_id );
	}
}

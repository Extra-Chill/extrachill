<?php
/**
 * Apple web sign-in: configuration, authorization request, code exchange and 2FA.
 *
 * @package ExtraChill\Users\Tests
 */

require_once dirname( __DIR__ ) . '/support/OAuthFlowFixtures.php';

class Test_OAuth_Apple_Web_Login extends WP_UnitTestCase {

	use ExtraChill_Users_OAuth_Flow_Fixtures;

	private const TOKEN_URL = 'https://appleid.apple.com/auth/token';

	/** @var string Public half of the client-secret key. */
	private $client_public_key = '';

	protected function setUp(): void {
		parent::setUp();
		$this->set_up_oauth();
		// Apple web sign-in runs on the community site only; tear_down_oauth() switches back.
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
	}

	protected function tearDown(): void {
		$this->tear_down_oauth();
		parent::tearDown();
	}

	private function configure_apple_web(): void {
		$options = array(
			'config'           => dirname( __DIR__ ) . '/support/openssl.cnf',
			'private_key_type' => OPENSSL_KEYTYPE_EC,
			'curve_name'       => 'prime256v1',
		);
		$key     = openssl_pkey_new( $options );
		$this->assertNotFalse( $key, 'OpenSSL could not generate the client-secret key.' );
		$pem = '';
		$this->assertTrue( openssl_pkey_export( $key, $pem, null, $options ) );
		$this->client_public_key = openssl_pkey_get_details( $key )['key'];

		update_site_option( 'extrachill_apple_team_id', 'TEAM' );
		update_site_option( 'extrachill_apple_key_id', 'KEY' );
		update_site_option( 'extrachill_apple_private_key', $pem );
	}

	/**
	 * Start a sign-in the way the browser does.
	 *
	 * @return array{url:string,query:array<string,string>,flow:array<string,mixed>}
	 */
	private function start( string $return_to, bool $from_join ): array {
		$this->configure_apple_web();
		$url = ec_apple_web_start_oauth( $return_to, $from_join );
		$this->assertIsString( $url );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$flow = get_site_transient( 'ec_apple_state_' . hash( 'sha256', $query['state'] ) );
		$this->assertIsArray( $flow );

		return array(
			'url'   => $url,
			'query' => $query,
			'flow'  => $flow,
		);
	}

	/** Apple answers the code exchange with an identity token for this nonce claim. */
	private function answer_code_exchange( string $nonce_claim ): void {
		$claims = $this->apple_claims(
			array(
				'aud'            => 'com.extrachill.web',
				'sub'            => 'apple-web-sub',
				'email'          => 'fan@privaterelay.appleid.com',
				'email_verified' => 'true',
				'nonce'          => $nonce_claim,
			)
		);

		$this->provider_responses[ self::TOKEN_URL ] = array(
			'id_token'      => $this->sign( $claims ),
			'refresh_token' => 'r1',
		);
	}

	public function test_sign_in_is_offered_only_with_server_credentials(): void {
		$this->assertSame( '', ec_apple_web_signin_url( $this->return_to, false ) );

		$this->configure_apple_web();

		$this->assertStringStartsWith(
			'https://community.extrachill.com/wp-json/extrachill/v1/auth/apple/web/start',
			ec_apple_web_signin_url( $this->return_to, true )
		);
	}

	public function test_start_requests_a_form_post_code_with_name_and_email(): void {
		$started = $this->start( $this->return_to, false );

		$this->assertStringStartsWith( 'https://appleid.apple.com/auth/authorize?', $started['url'] );
		$this->assertSame( 'form_post', $started['query']['response_mode'] );
		$this->assertSame( 'code', $started['query']['response_type'] );
		$this->assertSame( 'name email', $started['query']['scope'] );
		$this->assertSame( 'com.extrachill.web', $started['query']['client_id'] );
		$this->assertSame( $this->return_to, $started['flow']['return_to'] );

		$cookie = $this->flow_cookies[ EC_APPLE_STATE_COOKIE ];
		$this->assertSame( hash( 'sha256', $cookie['value'] ), $started['flow']['browser_hash'] );
		$this->assertTrue( $cookie['attributes']['secure'] );
		$this->assertTrue( $cookie['attributes']['httponly'] );
		$this->assertSame( 'None', $cookie['attributes']['samesite'], 'Apple returns with a cross-site POST' );
	}

	public function test_start_binds_the_nonce_pins_the_callback_and_drops_unsafe_destinations(): void {
		$started = $this->start( 'https://untrusted.example/', true );

		$this->assertSame( hash( 'sha256', $started['flow']['nonce'] ), $started['query']['nonce'] );
		$this->assertSame( 'https://community.extrachill.com/wp-json/extrachill/v1/auth/apple/web/callback', $started['query']['redirect_uri'] );
		$this->assertSame( '', $started['flow']['return_to'] );
		$this->assertTrue( $started['flow']['from_join'] );
	}

	public function test_first_authorization_name_is_parsed_defensively(): void {
		$this->assertSame(
			array(
				'given_name'  => 'Jerry',
				'family_name' => 'Garcia',
			),
			ec_apple_web_profile( '{"name":{"firstName":"Jerry","lastName":"Garcia"},"email":"x@example.com"}' )
		);
		$this->assertSame(
			array(
				'given_name'  => '',
				'family_name' => '',
			),
			ec_apple_web_profile( 'not json' )
		);
	}

	public function test_callback_without_the_browser_cookie_returns_to_login_with_an_error(): void {
		$started = $this->start( $this->return_to, false );
		unset( $_COOKIE[ EC_APPLE_STATE_COOKIE ] );

		$url = ec_apple_web_callback_redirect( $started['query']['state'], 'code' );

		$this->assertStringStartsWith( 'https://community.extrachill.com/login/', $url );
		$this->assertStringContainsString( 'apple_error=1', $url );
		$this->assertSame( array(), $this->provider_requests );
		$this->assertSame( array(), $this->auth_cookie_users );
	}

	public function test_identity_token_for_another_nonce_is_rejected(): void {
		$started = $this->start( $this->return_to, false );
		$this->answer_code_exchange( hash( 'sha256', 'other' ) );
		$users = $this->count_users_on_network();

		$result = ec_apple_web_complete_oauth( 'code', $started['flow'] );

		$this->assertWPError( $result );
		$this->assertSame( 'apple_signin_failed', $result->get_error_code() );
		$this->assertCount( 1, $this->requests_to( self::TOKEN_URL ), 'the identity token was received' );
		$this->assertSame( $users, $this->count_users_on_network() );
		$this->assertSame( array(), $this->auth_cookie_users );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_login_links_the_subject_and_stores_the_refresh_token(): void {
		$started = $this->start( $this->return_to, false );
		$this->answer_code_exchange( $started['query']['nonce'] );

		$result = ec_apple_web_complete_oauth( 'code', $started['flow'], '{"name":{"firstName":"Jerry","lastName":"Garcia"}}' );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'redirect_url' ), array_keys( $result ) );
		$user = get_user_by( 'email', 'fan@privaterelay.appleid.com' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assert_new_account_redirect( $this->return_to, $result['redirect_url'], $user->ID );
		$this->assertSame( array( $user->ID ), $this->auth_cookie_users );
		$this->assertSame( $user->ID, get_current_user_id() );
		$this->assertSame( 'apple-web-sub', get_user_meta( $user->ID, 'apple_user_id', true ) );
		$this->assertSame( 'r1', get_user_meta( $user->ID, EXTRACHILL_USERS_APPLE_REFRESH_TOKEN_META_KEY, true ) );
		$this->assertSame( 'Jerry Garcia', $user->display_name );
	}

	public function test_code_exchange_uses_an_es256_client_secret(): void {
		$started = $this->start( $this->return_to, false );
		$this->answer_code_exchange( $started['query']['nonce'] );

		$this->assertIsArray( ec_apple_web_complete_oauth( 'code', $started['flow'] ) );

		$requests = $this->requests_to( self::TOKEN_URL );
		$this->assertCount( 1, $requests );
		$body = $requests[0]['body'];
		$this->assertSame( 'authorization_code', $body['grant_type'] );
		$this->assertSame( 'com.extrachill.web', $body['client_id'] );
		$this->assertSame( 'code', $body['code'] );
		$this->assertSame( $started['query']['redirect_uri'], $body['redirect_uri'] );

		$parts = explode( '.', $body['client_secret'] );
		$this->assertCount( 3, $parts );
		$this->assertSame(
			array(
				'alg' => 'ES256',
				'kid' => 'KEY',
			),
			json_decode( ec_base64url_decode( $parts[0] ), true )
		);
		$claims = json_decode( ec_base64url_decode( $parts[1] ), true );
		$this->assertSame( 'TEAM', $claims['iss'] );
		$this->assertSame( 'com.extrachill.web', $claims['sub'] );
		$this->assertSame( 'https://appleid.apple.com', $claims['aud'] );

		// JWS carries the raw R||S pair; OpenSSL verifies the DER form.
		$signature = ec_base64url_decode( $parts[2] );
		$this->assertSame( 64, strlen( $signature ) );
		$der = '';
		foreach ( str_split( $signature, 32 ) as $integer ) {
			$der .= ec_asn1_integer( ltrim( $integer, "\x00" ) );
		}
		$this->assertSame(
			1,
			openssl_verify( $parts[0] . '.' . $parts[1], ec_asn1_sequence( $der ), $this->client_public_key, OPENSSL_ALGO_SHA256 )
		);
	}

	public function test_challenge_goes_back_to_the_login_block_before_cookies(): void {
		$this->challenge_every_login();
		$started = $this->start( $this->return_to, false );
		$this->answer_code_exchange( $started['query']['nonce'] );

		$result = ec_apple_web_complete_oauth( 'code', $started['flow'] );

		$this->assertIsArray( $result );
		$this->assert_challenge_handoff( $result, 'apple' );
	}
}

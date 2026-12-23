<?php
/**
 * Integration tests for the auth transports over the real extrachill-users and wp-native-auth services.
 *
 * @package ExtraChill\API\Tests
 */

require_once WP_PLUGIN_DIR . '/extrachill-users/tests/support/OAuthFlowFixtures.php';

/** Verifies the API auth adapters validate input and return Users results unchanged. */
class AuthRoutesTest extends WP_UnitTestCase {

	use ExtraChill_Users_OAuth_Flow_Fixtures;

	/** @var array<string,mixed> */
	private $original_server;

	/** Sign in as the native app does; web clients need a Turnstile answer. */
	public function set_up() {
		parent::set_up();
		$this->original_server             = $_SERVER;
		$_SERVER['HTTP_EXTRACHILL_CLIENT'] = 'app';
		$this->set_up_oauth();
		// Login counts failures; the default store needs an object cache.
		add_filter( 'extrachill_rate_limit_store', static fn() => static fn() => 0 );
	}

	/** Drop the login state and the test challenge policy. */
	public function tear_down() {
		wp_native_auth_unregister_challenge_policy( 'two-factor-test' );
		$this->tear_down_oauth();
		$_SERVER = $this->original_server;
		parent::tear_down();
	}

	/** Registration transports expose default-off newsletter consent. */
	public function test_registration_routes_declare_default_off_newsletter_consent() {
		$routes = rest_get_server()->get_routes();

		foreach ( array( '/extrachill/v1/auth/register', '/extrachill/v1/auth/google', '/extrachill/v1/auth/apple' ) as $path ) {
			$this->assertArrayHasKey( $path, $routes );
			$this->assertArrayHasKey( 'newsletter_consent', $routes[ $path ][0]['args'] );
			$this->assertFalse( $routes[ $path ][0]['args']['newsletter_consent']['default'] );
		}
	}

	/** GitHub uses browser GET redirects. */
	public function test_github_browser_routes_are_registered() {
		$routes = rest_get_server()->get_routes();
		foreach ( array( 'start', 'callback' ) as $action ) {
			$route = $routes[ '/extrachill/v1/auth/github/' . $action ][0];
			$this->assertTrue( $route['methods']['GET'] );
			$this->assertSame( 'extrachill_api_auth_github_available', $route['permission_callback'] );
		}
	}

	/** Apple web starts with a GET and returns with Apple's form POST. */
	public function test_apple_web_routes_are_registered() {
		$routes = rest_get_server()->get_routes();
		foreach ( array( 'start' => 'GET', 'callback' => 'POST' ) as $action => $method ) {
			$route = $routes[ '/extrachill/v1/auth/apple/web/' . $action ][0];
			$this->assertTrue( $route['methods'][ $method ] );
			$this->assertSame( 'extrachill_api_auth_apple_web_available', $route['permission_callback'] );
		}
	}

	/** The shared web OAuth 2FA handoff is a POST. */
	public function test_oauth_challenge_route_is_registered() {
		$routes = rest_get_server()->get_routes();
		$route  = $routes['/extrachill/v1/auth/oauth/challenge'][0];
		$this->assertTrue( $route['methods']['POST'] );
		$this->assertSame( 'extrachill_api_auth_oauth_challenge_available', $route['permission_callback'] );
	}

	/** A web OAuth challenge response cannot be fetched by another origin. */
	public function test_oauth_challenge_rejects_other_origins() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/oauth/challenge' );
		$request->set_header( 'Origin', 'https://untrusted.example' );
		$response = extrachill_api_auth_oauth_challenge( $request );
		$this->assertSame( 403, $response->get_status() );
		$this->assertNull( $response->get_data() );
	}

	/** Password registration forwards affirmative consent to Users policy. */
	public function test_password_registration_forwards_newsletter_consent() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/register' );
		$request->set_param( 'newsletter_consent', true );
		$payload = extrachill_api_auth_registration_payload( $request, '550e8400-e29b-41d4-a716-446655440000' );

		$this->assertTrue( $payload['newsletter_consent'] );
	}

	/** Google registration forwards affirmative consent to Users policy. */
	public function test_google_registration_forwards_newsletter_consent() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/google' );
		$request->set_param( 'newsletter_consent', true );
		$options = extrachill_api_auth_google_options( $request );

		$this->assertTrue( $options['newsletter_consent'] );
	}

	/** Apple is a public POST transport. */
	public function test_apple_route_is_registered() {
		$route = rest_get_server()->get_routes()['/extrachill/v1/auth/apple'][0];
		$this->assertTrue( $route['methods']['POST'] );
		$this->assertSame( '__return_true', $route['permission_callback'] );
		$this->assertSame( 'extrachill_api_auth_apple_handler', $route['callback'] );
	}

	/** REST rejects omitted required credentials before calling the service. */
	public function test_apple_requires_token_nonce_and_device_id() {
		foreach ( array( 'identity_token', 'nonce', 'device_id' ) as $missing ) {
			$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/apple' );
			$params  = array(
				'identity_token' => 'apple-token',
				'nonce'          => 'raw-nonce',
				'device_id'      => '550e8400-e29b-41d4-a716-446655440000',
			);
			unset( $params[ $missing ] );
			$request->set_body_params( $params );
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_missing_callback_param', $response->get_data()['code'] );
		}
	}

	/** Apple options preserve the raw nonce and forward registration metadata. */
	public function test_apple_options_mapping() {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/apple' );
		$params  = array(
			'nonce'               => 'raw+nonce/unchanged=',
			'device_name'         => 'iPhone',
			'given_name'          => 'Jane',
			'family_name'         => 'Doe',
			'registration_source' => 'app',
			'registration_method' => 'apple',
			'registration_page'   => 'https://extrachill.com/join',
			'newsletter_consent'  => true,
		);
		$request->set_body_params( $params );
		$expected = $params;
		unset( $expected['nonce'] );
		$expected['raw_nonce'] = $params['nonce'];
		$this->assertEquals( $expected, extrachill_api_auth_apple_options( $request ) );

		foreach ( array( null, false, 'false', '0' ) as $consent ) {
			$request->set_param( 'newsletter_consent', $consent );
			$this->assertFalse( extrachill_api_auth_apple_options( $request )['newsletter_consent'] );
		}
	}

	/** Apple validates the device through Users before it asks Apple for anything. */
	public function test_apple_rejects_an_invalid_device_before_the_service() {
		$response = rest_do_request( $this->apple_request( array( 'device_id' => 'not-a-uuid' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_device_id', $response->get_data()['code'] );
		$this->assertSame( array(), $this->provider_requests );
	}

	/** A verified identity token signs the member in with the submitted device and profile. */
	public function test_apple_returns_the_users_session() {
		$response = rest_do_request( $this->apple_request() );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assert_usable_tokens( $data, $data['user']['id'], 'iPhone' );
		$consent = get_user_meta( $data['user']['id'], EXTRACHILL_USERS_NEWSLETTER_CONSENT_META_KEY, true );
		$this->assertTrue( $consent['consented'] );
		$this->assertSame( 'app', $consent['registration_source'] );
	}

	/** A Users error keeps its code and status. */
	public function test_apple_returns_users_errors_unchanged() {
		$response = rest_do_request( $this->apple_request( array( 'identity_token' => 'apple-token' ) ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'invalid_apple_token', $response->get_data()['code'] );
	}

	/** Without Apple configuration the service is never reached. */
	public function test_apple_reports_missing_configuration() {
		delete_site_option( 'extrachill_apple_bundle_id' );
		delete_site_option( 'extrachill_apple_client_id' );

		$response = rest_do_request( $this->apple_request() );

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'apple_not_configured', $response->get_data()['code'] );
		$this->assertSame( array(), $this->provider_requests );
	}

	/** Login refuses empty credentials. */
	public function test_login_requires_credentials() {
		$response = rest_do_request( $this->login_request( '', '' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'missing_credentials', $response->get_data()['code'] );
	}

	/** Registration refuses an invalid device before it creates an account. */
	public function test_registration_rejects_an_invalid_device() {
		$users   = $this->count_users_on_network();
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/register' );
		$request->set_body_params(
			array(
				'email'            => 'new-member@example.com',
				'password'         => 'long-password',
				'password_confirm' => 'long-password',
				'device_id'        => 'not-a-uuid',
			)
		);
		$response = extrachill_api_auth_register_handler( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'invalid_device_id', $response->get_error_code() );
		$this->assertSame( 400, $response->get_error_data()['status'] );
		$this->assertSame( $users, $this->count_users_on_network() );
	}

	/** The login continuation is a public POST transport. */
	public function test_login_continue_route_is_registered() {
		$route = rest_get_server()->get_routes()['/extrachill/v1/auth/login/continue'][0];
		$this->assertTrue( $route['methods']['POST'] );
		$this->assertSame( '__return_true', $route['permission_callback'] );
		$this->assertSame( 'extrachill_api_auth_login_continue_handler', $route['callback'] );
		foreach ( array( 'continuation_token', 'device_id', 'challenge_response' ) as $arg ) {
			$this->assertTrue( $route['args'][ $arg ]['required'] );
		}
	}

	/** REST rejects omitted continuation fields before calling the service. */
	public function test_login_continue_requires_token_device_and_response() {
		foreach ( array( 'continuation_token', 'device_id', 'challenge_response' ) as $missing ) {
			$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/login/continue' );
			$request->set_header( 'Content-Type', 'application/json' );
			$params = array(
				'continuation_token' => 'continuation-token',
				'device_id'          => '550e8400-e29b-41d4-a716-446655440000',
				'challenge_response' => array( 'code' => '123456' ),
			);
			unset( $params[ $missing ] );
			$request->set_body( wp_json_encode( $params ) );
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_missing_callback_param', $response->get_data()['code'] );
		}
	}

	/**
	 * A challenged login returns the challenge untouched; the continuation validates the device and
	 * hands the response over unchanged, and re-challenges, errors and sessions come back unchanged.
	 */
	public function test_challenged_login_continues_through_users() {
		$user      = $this->community_member( 'challenged@example.com' );
		$challenge = array(
			'type'      => 'two_factor',
			'provider'  => 'Two_Factor_Totp',
			'providers' => array(
				array(
					'key'    => 'Two_Factor_Totp',
					'label'  => 'Authenticator app',
					'resend' => false,
				),
			),
		);
		$responses = array();
		$results   = array(
			array( 'status' => 'code_sent' ) + $challenge,
			new WP_Error(
				'two_factor_too_fast',
				'Slow down.',
				array(
					'status'      => 429,
					'retry_after' => 30,
				)
			),
			true,
		);
		wp_set_password( 'correct-password', $user->ID );
		wp_native_auth_register_challenge_policy(
			'two-factor-test',
			static fn() => $challenge,
			static function ( $challenged, $response ) use ( &$responses, &$results ) {
				$responses[] = $response;
				return array_shift( $results );
			}
		);

		$response = rest_do_request( $this->login_request( $user->user_login, 'correct-password' ) );
		$login    = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $login['challenge_required'] );
		$this->assertSame( 'two-factor-test', $login['challenge_policy'] );
		$this->assertSame( $challenge, $login['challenge'] );
		$this->assertArrayNotHasKey( 'access_token', $login );
		$this->assert_not_signed_in( $user->ID );

		$token    = $login['continuation_token'];
		$response = rest_do_request( $this->continue_request( $token, 'not-a-uuid' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_device_id', $response->get_data()['code'] );
		$this->assertSame( array(), $responses );

		$response = rest_do_request( $this->continue_request( $token, $this->device_id ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['challenge_required'] );
		$this->assertSame( 'code_sent', $response->get_data()['challenge']['status'] );
		$this->assertSame( $token, $response->get_data()['continuation_token'] );

		$response = rest_do_request( $this->continue_request( $token, $this->device_id ) );
		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'two_factor_too_fast', $response->get_data()['code'] );
		$this->assertSame( 30, $response->get_data()['data']['retry_after'] );

		$response = rest_do_request( $this->continue_request( $token, $this->device_id ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assert_usable_tokens( $response->get_data(), $user->ID, 'iPhone' );
		$this->assertSame( array_fill( 0, 3, $this->code() ), $responses );
	}

	/** The submitted code. */
	private function code(): array {
		return array(
			'provider' => 'Two_Factor_Totp',
			'code'     => '123456',
		);
	}

	/** Build an Apple sign-in; the token is signed by the provider key Users fetches. */
	private function apple_request( array $params = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/apple' );
		$request->set_body_params(
			$params + array(
				'identity_token'      => $this->sign( $this->apple_claims() ),
				'nonce'               => 'raw-nonce',
				'device_id'           => $this->device_id,
				'device_name'         => 'iPhone',
				'registration_source' => 'app',
				'newsletter_consent'  => true,
			)
		);
		return $request;
	}

	/** Build a password login. */
	private function login_request( string $identifier, string $password ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/login' );
		$request->set_body_params(
			array(
				'identifier'  => $identifier,
				'password'    => $password,
				'device_id'   => $this->device_id,
				'device_name' => 'iPhone',
			)
		);
		return $request;
	}

	/** Build a JSON continuation. */
	private function continue_request( string $token, string $device_id ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/extrachill/v1/auth/login/continue' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'continuation_token' => $token,
					'device_id'          => $device_id,
					'challenge_response' => $this->code(),
				)
			)
		);
		return $request;
	}
}

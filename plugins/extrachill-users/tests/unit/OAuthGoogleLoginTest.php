<?php
/**
 * Google identity tokens and token login.
 *
 * @package ExtraChill\Users\Tests
 */

require_once dirname( __DIR__ ) . '/support/OAuthFlowFixtures.php';

class Test_OAuth_Google_Login extends WP_UnitTestCase {

	use ExtraChill_Users_OAuth_Flow_Fixtures;

	protected function setUp(): void {
		parent::setUp();
		$this->set_up_oauth();
	}

	protected function tearDown(): void {
		$this->tear_down_oauth();
		parent::tearDown();
	}

	private function google_claims( array $overrides = array() ): array {
		return array_merge(
			array(
				'sub'            => 'google-sub',
				'aud'            => 'google-client',
				'iss'            => 'accounts.google.com',
				'exp'            => time() + 3600,
				'iat'            => time(),
				'email'          => 'fan@example.com',
				'email_verified' => true,
				'name'           => 'Google User',
			),
			$overrides
		);
	}

	public function test_browser_login_returns_tokens_sets_cookies_and_records_google(): void {
		$result = ec_google_login_with_tokens(
			$this->sign( $this->google_claims() ),
			$this->device_id,
			array(
				'newsletter_consent'   => true,
				'set_cookie'           => true,
				'device_name'          => 'browser',
				'success_redirect_url' => $this->return_to,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame(
			array( 'success', 'access_token', 'access_expires_at', 'refresh_token', 'refresh_expires_at', 'onboarding_completed', 'redirect_url', 'user' ),
			array_keys( $result )
		);

		$user_id = $result['user']['id'];
		$this->assertSame( $user_id, ec_get_user_by_google_id( 'google-sub' )->ID );
		$this->assertSame( 'fan@example.com', get_userdata( $user_id )->user_email );
		$this->assertSame( 'Google User', get_userdata( $user_id )->display_name );
		$this->assertSame( array( $user_id ), $this->auth_cookie_users );
		$this->assertSame( $user_id, get_current_user_id() );
		$this->assert_usable_tokens( $result, $user_id, 'browser' );
		$this->assert_new_account_redirect( $this->return_to, $result['redirect_url'], $user_id );

		$this->assertSame( 'google', get_user_meta( $user_id, 'registration_method', true ) );
		$consent = get_user_meta( $user_id, EXTRACHILL_USERS_NEWSLETTER_CONSENT_META_KEY, true );
		$this->assertTrue( $consent['consented'] );
		$this->assertSame( 'google', $consent['registration_method'] );
	}

	public function test_browser_login_returns_an_existing_member_to_the_exact_destination(): void {
		$member = $this->community_member( 'fan@example.com' );

		$result = ec_google_login_with_tokens(
			$this->sign( $this->google_claims() ),
			$this->device_id,
			array(
				'set_cookie'           => true,
				'success_redirect_url' => $this->return_to,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( $member->ID, $result['user']['id'] );
		$this->assertSame( $this->return_to, $result['redirect_url'] );
		$this->assertSame( array( $member->ID ), $this->auth_cookie_users );
	}

	public function test_login_stops_at_a_challenge_before_cookies_and_tokens(): void {
		$this->challenge_every_login();

		$result = ec_google_login_with_tokens(
			$this->sign( $this->google_claims() ),
			$this->device_id,
			array(
				'set_cookie'           => true,
				'success_redirect_url' => $this->return_to,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['challenge_required'] );
		$this->assertArrayNotHasKey( 'access_token', $result );
		$this->assertArrayNotHasKey( 'refresh_token', $result );
		$this->assertCount( 1, $this->challenges );

		list( $user_id, $context ) = $this->challenges[0];
		$this->assertSame( ec_get_user_by_google_id( 'google-sub' )->ID, $user_id );
		$this->assertSame( 'oauth', $context['extrachill']['flow'] );
		$this->assertSame( 'google', $context['extrachill']['provider'] );
		$this->assertSame( $this->return_to, $context['extrachill']['success_redirect_url'] );
		$this->assert_not_signed_in( $user_id );
	}

	public function test_audience_may_be_a_list_that_contains_the_client(): void {
		$identity = ec_verify_google_token( $this->sign( $this->google_claims( array( 'aud' => array( 'other', 'google-client' ) ) ) ) );

		$this->assertIsArray( $identity );
		$this->assertSame( 'google-sub', $identity['google_id'] );
	}

	public function test_verified_email_must_be_boolean_true(): void {
		$result = ec_verify_google_token( $this->sign( $this->google_claims( array( 'email_verified' => 'true' ) ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'email_not_verified', $result->get_error_code() );
	}
}

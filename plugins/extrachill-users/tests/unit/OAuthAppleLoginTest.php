<?php
/**
 * Apple identity tokens, linked account resolution and native login.
 *
 * @package ExtraChill\Users\Tests
 */

require_once dirname( __DIR__ ) . '/support/OAuthFlowFixtures.php';

class Test_OAuth_Apple_Login extends WP_UnitTestCase {

	use ExtraChill_Users_OAuth_Flow_Fixtures;

	protected function setUp(): void {
		parent::setUp();
		$this->set_up_oauth();
	}

	protected function tearDown(): void {
		$this->tear_down_oauth();
		parent::tearDown();
	}

	private function identity( array $overrides = array() ): array {
		return array_merge(
			array(
				'apple_id'         => 'apple-sub',
				'email'            => 'relay@privaterelay.appleid.com',
				'email_verified'   => true,
				'is_private_email' => true,
			),
			$overrides
		);
	}

	private function assert_rejected_token( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_apple_token', $result->get_error_code() );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	public function test_valid_token_returns_the_identity_and_caches_the_keys(): void {
		$this->assertSame( $this->identity(), ec_verify_apple_token( $this->sign( $this->apple_claims() ), 'raw-nonce' ) );
		$this->assertIsArray( ec_verify_apple_token( $this->sign( $this->apple_claims() ), 'raw-nonce' ) );
		$this->assertCount( 1, $this->requests_to( 'https://appleid.apple.com/auth/keys' ) );
	}

	/** @dataProvider boolean_claims */
	public function test_email_flags_are_true_only_for_apples_two_true_values( $claim, bool $expected ): void {
		$claims = $this->apple_claims(
			array(
				'email_verified'   => $claim,
				'is_private_email' => $claim,
			)
		);
		$result = ec_verify_apple_token( $this->sign( $claims ), 'raw-nonce' );

		$this->assertIsArray( $result );
		$this->assertSame( $expected, $result['email_verified'] );
		$this->assertSame( $expected, $result['is_private_email'] );
	}

	public static function boolean_claims(): array {
		return array(
			'true'           => array( true, true ),
			'string true'    => array( 'true', true ),
			'false'          => array( false, false ),
			'string false'   => array( 'false', false ),
			'integer one'    => array( 1, false ),
		);
	}

	public function test_nonce_must_be_present_and_match(): void {
		foreach ( array( '', 'wrong-nonce' ) as $nonce ) {
			$this->assert_rejected_token( ec_verify_apple_token( $this->sign( $this->apple_claims() ), $nonce ) );
		}
	}

	public function test_nonce_and_subject_claims_are_required(): void {
		foreach ( array( 'nonce', 'sub' ) as $missing ) {
			$claims = $this->apple_claims();
			unset( $claims[ $missing ] );
			$this->assert_rejected_token( ec_verify_apple_token( $this->sign( $claims ), 'raw-nonce' ) );
		}
	}

	public function test_audience_must_be_the_app_or_the_services_id(): void {
		foreach ( array( 'com.extrachill.app', 'com.extrachill.web', array( 'unknown', 'com.extrachill.app' ) ) as $audience ) {
			$this->assertIsArray( ec_verify_apple_token( $this->sign( $this->apple_claims( array( 'aud' => $audience ) ) ), 'raw-nonce' ) );
		}
		$this->assert_rejected_token( ec_verify_apple_token( $this->sign( $this->apple_claims( array( 'aud' => 'unknown' ) ) ), 'raw-nonce' ) );
	}

	public function test_forged_payload_is_rejected(): void {
		$parts    = explode( '.', $this->sign( $this->apple_claims() ) );
		$parts[1] = $this->base64url( wp_json_encode( $this->apple_claims( array( 'sub' => 'forged' ) ) ) );
		$forged   = implode( '.', $parts );

		$this->assert_rejected_token( ec_verify_apple_token( $forged, 'raw-nonce' ) );
		$this->assertSame(
			'invalid_signature',
			ec_verify_rs256_jwt( $forged, 'https://appleid.apple.com/auth/keys', 'com.extrachill.app', 'https://appleid.apple.com' )->get_error_code()
		);
	}

	public function test_expiry_issue_time_and_issuer_are_checked(): void {
		$cases = array(
			'token_expired'       => array( 'exp' => time() - 60 ),
			'token_not_valid_yet' => array( 'iat' => time() + 600 ),
			'invalid_issuer'      => array( 'iss' => 'https://evil.example' ),
		);
		foreach ( $cases as $code => $override ) {
			$token = $this->sign( $this->apple_claims( $override ) );
			$this->assert_rejected_token( ec_verify_apple_token( $token, 'raw-nonce' ) );
			$this->assertSame(
				$code,
				ec_verify_rs256_jwt( $token, 'https://appleid.apple.com/auth/keys', 'com.extrachill.app', 'https://appleid.apple.com' )->get_error_code()
			);
		}
	}

	public function test_linked_subject_wins_over_email_and_keeps_its_profile(): void {
		$linked = $this->community_member( 'different@example.com' );
		ec_link_apple_account( $linked->ID, 'apple-sub' );
		$this->community_member( 'relay@privaterelay.appleid.com' );

		$result = ec_oauth_apple_user( $this->identity(), array( 'given_name' => 'Untrusted' ), array() );

		$this->assertSame( $linked->ID, $result['user_id'] );
		$this->assertFalse( $result['is_new'] );
		$this->assertSame( 'Existing Member', get_userdata( $linked->ID )->display_name );
	}

	public function test_linked_subject_signs_in_without_an_email(): void {
		$linked = $this->community_member( 'different@example.com' );
		ec_link_apple_account( $linked->ID, 'apple-sub' );

		$this->assertSame( $linked->ID, ec_oauth_apple_user( $this->identity( array( 'email' => '' ) ), array(), array() )['user_id'] );
	}

	public function test_linked_subject_is_found_from_a_site_the_member_does_not_belong_to(): void {
		$linked = $this->community_member( 'different@example.com' );
		ec_link_apple_account( $linked->ID, 'apple-sub' );
		remove_user_from_blog( $linked->ID, get_current_blog_id() );
		$users = $this->count_users_on_network();

		$result = ec_oauth_apple_user( $this->identity(), array(), array() );

		$this->assertSame( $linked->ID, $result['user_id'] );
		$this->assertSame( $users, $this->count_users_on_network(), 'no duplicate account' );
	}

	public function test_linked_google_subject_is_found_from_a_site_the_member_does_not_belong_to(): void {
		$linked = $this->community_member( 'different@example.com' );
		update_user_meta( $linked->ID, 'google_user_id', 'google-sub' );
		remove_user_from_blog( $linked->ID, get_current_blog_id() );

		$found = ec_get_user_by_google_id( 'google-sub' );

		$this->assertInstanceOf( WP_User::class, $found );
		$this->assertSame( $linked->ID, $found->ID );
	}

	public function test_unlinked_subject_needs_an_email(): void {
		$result = ec_oauth_apple_user( $this->identity( array( 'email' => '' ) ), array(), array() );

		$this->assertWPError( $result );
		$this->assertSame( 'missing_apple_email', $result->get_error_code() );
	}

	public function test_disabled_email_linking_is_a_conflict(): void {
		$existing = $this->community_member( 'relay@privaterelay.appleid.com' );
		add_filter( 'ec_apple_auto_link_verified_email', '__return_false' );

		$result = ec_oauth_apple_user( $this->identity(), array(), array() );

		$this->assertWPError( $result );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( '', get_user_meta( $existing->ID, 'apple_user_id', true ) );
	}

	public function test_unverified_email_cannot_link(): void {
		$existing = $this->community_member( 'relay@privaterelay.appleid.com' );

		$result = ec_oauth_apple_user( $this->identity( array( 'email_verified' => false ) ), array(), array() );

		$this->assertWPError( $result );
		$this->assertSame( 'email_not_verified', $result->get_error_code() );
		foreach ( array( 'apple_user_id', 'oauth_linked_at', '_ec_verified_oauth_email' ) as $key ) {
			$this->assertSame( '', get_user_meta( $existing->ID, $key, true ), $key );
		}
	}

	public function test_verified_email_links_the_existing_account(): void {
		$existing = $this->community_member( 'relay@privaterelay.appleid.com' );
		$linked   = array();
		add_action(
			'ec_apple_account_linked',
			static function ( ...$args ) use ( &$linked ): void {
				$linked[] = $args;
			},
			10,
			3
		);

		$result = ec_oauth_apple_user( $this->identity(), array( 'given_name' => 'Ignored' ), array() );

		$this->assertTrue( $result['linked_existing'] );
		$this->assertFalse( $result['is_new'] );
		$this->assertSame( $existing->ID, $result['user_id'] );
		$this->assertSame( 'Existing Member', get_userdata( $existing->ID )->display_name );
		$this->assertSame( array( array( $existing->ID, 'apple-sub', 'relay@privaterelay.appleid.com' ) ), $linked );
		$this->assertSame( 'apple-sub', get_user_meta( $existing->ID, 'apple_user_id', true ) );
		$this->assertNotEmpty( get_user_meta( $existing->ID, 'oauth_linked_at', true ) );
		$this->assertTrue( ec_users_has_verified_oauth_email( $existing->ID, 'relay@privaterelay.appleid.com' ) );
		$this->assertFalse( ec_users_has_verified_oauth_email( $existing->ID, 'different@example.com' ), 'the proof does not follow an email change' );
	}

	public function test_new_account_uses_the_verified_email_and_the_first_name(): void {
		$result = ec_oauth_apple_user(
			$this->identity(),
			array(
				'given_name'  => 'Apple',
				'family_name' => 'User',
			),
			array( 'email' => 'attacker@example.com' )
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['is_new'] );
		$user = get_userdata( $result['user_id'] );
		$this->assertSame( 'Apple User', $user->display_name );
		$this->assertSame( 'relay@privaterelay.appleid.com', $user->user_email );
		$this->assertSame( 'appleuser', $user->user_login );
		$this->assertFalse( get_user_by( 'email', 'attacker@example.com' ) );
	}

	public function test_native_login_returns_tokens_and_ignores_browser_options(): void {
		$result = ec_apple_login_with_tokens(
			$this->sign( $this->apple_claims() ),
			$this->device_id,
			array(
				'raw_nonce'            => 'raw-nonce',
				'newsletter_consent'   => true,
				'device_name'          => 'iPhone',
				'set_cookie'           => true,
				'success_redirect_url' => 'https://evil.example/',
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertFalse( $result['onboarding_completed'] );
		$this->assertSame( ec_get_site_url( 'community' ), $result['redirect_url'] );
		$this->assertSame( array(), $this->auth_cookie_users );
		$this->assertSame( 0, get_current_user_id() );

		$user_id = $result['user']['id'];
		$this->assert_usable_tokens( $result, $user_id, 'iPhone' );

		$consent = get_user_meta( $user_id, EXTRACHILL_USERS_NEWSLETTER_CONSENT_META_KEY, true );
		$this->assertTrue( $consent['consented'] );
		$this->assertSame( 'web', $consent['registration_source'] );
		$this->assertSame( 'apple', $consent['registration_method'] );
		$this->assertSame( '', $consent['source_url'] );
	}

	public function test_native_login_needs_a_uuid_device(): void {
		$result = ec_apple_login_with_tokens( $this->sign( $this->apple_claims() ), 'bad', array( 'raw_nonce' => 'raw-nonce' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_device_id', $result->get_error_code() );
	}

	public function test_native_login_checks_community_membership_before_tokens(): void {
		$user = $this->community_member( 'relay@privaterelay.appleid.com' );
		remove_user_from_blog( $user->ID, (int) ec_get_blog_id( 'community' ) );

		$result = ec_apple_login_with_tokens( $this->sign( $this->apple_claims() ), $this->device_id, array( 'raw_nonce' => 'raw-nonce' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'extrachill_not_a_member', $result->get_error_code() );
		$this->assert_not_signed_in( $user->ID );
	}

	public function test_native_login_stops_at_a_challenge_before_tokens(): void {
		$user = $this->community_member( 'relay@privaterelay.appleid.com' );
		$this->challenge_every_login();

		$result = ec_apple_login_with_tokens( $this->sign( $this->apple_claims() ), $this->device_id, array( 'raw_nonce' => 'raw-nonce' ) );

		$this->assertTrue( $result['challenge_required'] );
		$this->assertArrayNotHasKey( 'access_token', $result );
		$this->assertArrayNotHasKey( 'refresh_token', $result );
		$this->assertSame( 'apple', $this->challenges[0][1]['extrachill']['provider'] );
		$this->assert_not_signed_in( $user->ID );
	}
}

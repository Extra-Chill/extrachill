<?php
/**
 * GitHub web sign-in: state, configuration, account linking and 2FA.
 *
 * @package ExtraChill\Users\Tests
 */

require_once dirname( __DIR__ ) . '/support/OAuthFlowFixtures.php';

class Test_OAuth_GitHub_Login extends WP_UnitTestCase {

	use ExtraChill_Users_OAuth_Flow_Fixtures;

	private const TOKEN_URL   = 'https://github.com/login/oauth/access_token';
	private const PROFILE_URL = 'https://api.github.com/user';
	private const EMAILS_URL  = 'https://api.github.com/user/emails?per_page=100';

	protected function setUp(): void {
		parent::setUp();
		$this->set_up_oauth();
		// GitHub sign-in runs on the community site only; tear_down_oauth() switches back.
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
	}

	protected function tearDown(): void {
		$this->tear_down_oauth();
		parent::tearDown();
	}

	private function configure_github(): void {
		update_site_option( 'extrachill_github_client_id', 'client' );
		update_site_option( 'extrachill_github_client_secret', 'secret' );
	}

	/**
	 * Start a sign-in the way the browser does.
	 *
	 * @return array{state:string,browser:string,key:string,query:array<string,string>}
	 */
	private function start( string $return_to, bool $from_join ): array {
		$this->configure_github();
		$url = ec_github_start_oauth( $return_to, $from_join );
		$this->assertIsString( $url );
		$this->assertStringStartsWith( 'https://github.com/login/oauth/authorize?', $url );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return array(
			'state'   => $query['state'],
			'browser' => $this->flow_cookies[ EC_GITHUB_STATE_COOKIE ]['value'],
			'key'     => 'ec_github_state_' . hash( 'sha256', $query['state'] ),
			'query'   => $query,
		);
	}

	/** A started and consumed flow, with GitHub ready to answer for one account. */
	private function consumed_flow( int $github_id, array $emails, bool $from_join = false ): array {
		$started = $this->start( $this->return_to, $from_join );
		$flow    = ec_github_consume_state( $started['state'], $started['browser'] );
		$this->assertIsArray( $flow );

		$this->provider_responses[ self::TOKEN_URL ]   = array( 'access_token' => 'gho_mock' );
		$this->provider_responses[ self::PROFILE_URL ] = array(
			'id'    => $github_id,
			'email' => 'developer@example.com',
		);
		$this->provider_responses[ self::EMAILS_URL ]  = $emails;

		return $flow;
	}

	private function email_record( $primary = true, $verified = true ): array {
		return array(
			'email'    => 'developer@example.com',
			'primary'  => $primary,
			'verified' => $verified,
		);
	}

	private function assert_github_error( $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( 'github_signin_failed', $result->get_error_code() );
	}

	public function test_state_must_match_the_browser_and_works_once(): void {
		$started = $this->start( $this->return_to, true );
		$stored  = get_site_transient( $started['key'] );
		$other   = str_repeat( 'c', 64 );

		$this->assert_github_error( ec_github_consume_state( '', $started['browser'] ) );
		$this->assert_github_error( ec_github_consume_state( $other, $started['browser'] ) );
		$this->assert_github_error( ec_github_consume_state( $started['state'], '' ) );
		$this->assert_github_error( ec_github_consume_state( $started['state'], $other ) );

		$flow = ec_github_consume_state( $started['state'], $started['browser'] );
		$this->assertIsArray( $flow );
		$this->assertSame( $stored, $flow );
		$this->assertSame( $this->return_to, $flow['return_to'] );
		$this->assertTrue( $flow['from_join'] );

		$this->assertFalse( get_site_transient( $started['key'] ) );
		$this->assert_github_error( ec_github_consume_state( $started['state'], $started['browser'] ) );
	}

	public function test_expired_state_is_rejected(): void {
		$started = $this->start( $this->return_to, false );
		$expired = array_merge( get_site_transient( $started['key'] ), array( 'expires_at' => time() - 1 ) );
		set_site_transient( $started['key'], $expired, 10 * MINUTE_IN_SECONDS );

		$this->assert_github_error( ec_github_consume_state( $started['state'], $started['browser'] ) );
	}

	public function test_sign_in_is_offered_only_with_both_credentials(): void {
		$this->assertFalse( ec_is_github_oauth_configured() );
		$this->assertSame( '', ec_github_signin_url( $this->return_to, false ) );

		update_site_option( 'extrachill_github_client_id', 'client' );
		$this->assertFalse( ec_is_github_oauth_configured() );
		$this->assertSame( '', ec_github_signin_url( $this->return_to, false ) );

		update_site_option( 'extrachill_github_client_secret', 'secret' );
		$this->assertTrue( ec_is_github_oauth_configured() );
		$this->assertStringStartsWith(
			'https://community.extrachill.com/wp-json/extrachill/v1/auth/github/start',
			ec_github_signin_url( $this->return_to, false )
		);
	}

	public function test_start_binds_pkce_pins_the_callback_and_drops_unsafe_destinations(): void {
		$started = $this->start( 'https://untrusted.example/', true );
		$query   = $started['query'];
		$flow    = get_site_transient( $started['key'] );

		$this->assertSame( 'client', $query['client_id'] );
		$this->assertSame( 'user:email', $query['scope'] );
		$this->assertSame( 'S256', $query['code_challenge_method'] );
		$this->assertSame( $this->base64url( hash( 'sha256', $flow['pkce'], true ) ), $query['code_challenge'] );
		$this->assertSame( 'https://community.extrachill.com/wp-json/extrachill/v1/auth/github/callback', $query['redirect_uri'] );
		$this->assertSame( '', $flow['return_to'] );
		$this->assertTrue( $flow['from_join'] );

		$this->assertSame( hash( 'sha256', $started['browser'] ), $flow['browser_hash'] );
		$cookie = $this->flow_cookies[ EC_GITHUB_STATE_COOKIE ]['attributes'];
		$this->assertTrue( $cookie['secure'] );
		$this->assertTrue( $cookie['httponly'] );
		$this->assertSame( 'Lax', $cookie['samesite'] );
	}

	/** @dataProvider untrusted_email_flags */
	public function test_only_a_boolean_verified_primary_email_can_link_or_register( $primary, $verified ): void {
		$member = $this->community_member( 'developer@example.com' );
		$flow   = $this->consumed_flow( 123, array( $this->email_record( $primary, $verified ) ) );
		$users  = $this->count_users_on_network();

		$this->assert_github_error( ec_github_complete_oauth( 'code', $flow ) );

		$this->assertCount( 1, $this->requests_to( self::EMAILS_URL ), 'the email rule was reached' );
		$this->assertSame( '', get_user_meta( $member->ID, 'github_user_id', true ) );
		$this->assertSame( $users, $this->count_users_on_network() );
		$this->assert_not_signed_in( $member->ID );
	}

	public static function untrusted_email_flags(): array {
		return array(
			'primary, not verified'       => array( true, false ),
			'verified, not primary'       => array( false, true ),
			'primary, "true" as a string' => array( true, 'true' ),
		);
	}

	public function test_verified_primary_email_links_and_signs_in_with_only_a_redirect(): void {
		$member = $this->community_member( 'developer@example.com' );
		$flow   = $this->consumed_flow( 123, array( $this->email_record() ) );
		$users  = $this->count_users_on_network();

		$this->assertSame( array( 'redirect_url' => $this->return_to ), ec_github_complete_oauth( 'code', $flow ) );

		$this->assertSame( array( $member->ID ), $this->auth_cookie_users );
		$this->assertSame( $member->ID, get_current_user_id() );
		$this->assertSame( '123', get_user_meta( $member->ID, 'github_user_id', true ) );
		$this->assertSame( $users, $this->count_users_on_network() );

		$exchanges = $this->requests_to( self::TOKEN_URL );
		$this->assertCount( 1, $exchanges );
		$this->assertSame( 'code', $exchanges[0]['body']['code'] );
		$this->assertSame( $flow['pkce'], $exchanges[0]['body']['code_verifier'] );
		foreach ( array( self::PROFILE_URL, self::EMAILS_URL ) as $url ) {
			$requests = $this->requests_to( $url );
			$this->assertCount( 1, $requests );
			$this->assertSame( 'Bearer gho_mock', $requests[0]['headers']['Authorization'] );
			$this->assertSame( 0, $requests[0]['redirection'] );
		}
	}

	public function test_a_different_linked_id_is_never_replaced(): void {
		$member = $this->community_member( 'developer@example.com' );
		update_user_meta( $member->ID, 'github_user_id', '123' );
		$flow = $this->consumed_flow( 124, array( $this->email_record() ) );

		$this->assert_github_error( ec_github_complete_oauth( 'code', $flow ) );

		$this->assertSame( array( '123' ), get_user_meta( $member->ID, 'github_user_id' ) );
		$this->assert_not_signed_in( $member->ID );
	}

	public function test_linked_id_signs_in_without_reading_email(): void {
		$member = $this->community_member( 'developer@example.com' );
		update_user_meta( $member->ID, 'github_user_id', '123' );
		$flow = $this->consumed_flow( 123, array( $this->email_record() ) );

		$this->assertIsArray( ec_github_complete_oauth( 'code', $flow ) );

		$this->assertSame( array( $member->ID ), $this->auth_cookie_users );
		$this->assertSame( array( self::TOKEN_URL, self::PROFILE_URL ), array_column( $this->provider_requests, 'url' ) );
	}

	public function test_registration_uses_the_shared_creation_path_and_keeps_join_intent(): void {
		$flow = $this->consumed_flow( 123, array( $this->email_record() ), true );

		$result = ec_github_complete_oauth( 'code', $flow );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'redirect_url' ), array_keys( $result ) );
		$user = get_user_by( 'email', 'developer@example.com' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( '123', get_user_meta( $user->ID, 'github_user_id', true ) );
		$this->assertSame( 'github', get_user_meta( $user->ID, 'registration_method', true ) );
		$this->assertSame( 'web', get_user_meta( $user->ID, 'registration_source', true ) );
		$this->assertSame( $this->return_to, get_user_meta( $user->ID, 'registration_page', true ) );
		$this->assertTrue( ec_is_onboarding_from_join( $user->ID ) );
		$this->assertSame( $this->return_to, get_user_meta( $user->ID, 'onboarding_redirect_url', true ) );
		$this->assertTrue( is_user_member_of_blog( $user->ID, (int) ec_get_blog_id( 'community' ) ) );
		$this->assertSame( array( $user->ID ), $this->auth_cookie_users );
		$this->assert_new_account_redirect( ec_get_site_url( 'community' ) . '/onboarding', $result['redirect_url'], $user->ID );
	}

	public function test_challenge_goes_back_to_the_login_block_before_cookies_and_tokens(): void {
		$this->challenge_every_login();
		$flow = $this->consumed_flow( 123, array( $this->email_record() ), true );

		$result = ec_github_complete_oauth( 'code', $flow );

		$this->assertIsArray( $result );
		$this->assert_challenge_handoff( $result, 'github' );
		$this->assertStringContainsString( 'from_join=true', $result['redirect_url'] );
	}
}

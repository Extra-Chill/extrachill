<?php
/** Tests for the nonce-protected local logout and its continuation hook. */

class CustomLogoutTest extends WP_UnitTestCase {
	public function test_only_verified_logout_destroys_the_session_and_dispatches_a_continuation(): void {
		$original_get     = $_GET;
		$original_cookies = $_COOKIE;
		$user_id          = self::factory()->user->create();
		$sessions         = WP_Session_Tokens::get_instance( $user_id );
		$expires          = time() + HOUR_IN_SECONDS;
		$token            = $sessions->create( $expires );
		wp_set_current_user( $user_id );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token );

		$continuation = static function ( $url, $signed_out_user ) use ( $user_id, $sessions, $token ) {
			self::assertSame( $user_id, $signed_out_user );
			self::assertSame( 0, get_current_user_id() );
			self::assertFalse( $sessions->verify( $token ) );
			return add_query_arg( 'signed_out', '1', $url );
		};
		$redirect = static function ( $location, $status ) {
			throw new RuntimeException( $location, $status );
		};
		$has_network_redirect = remove_filter( 'ec_users_custom_logout_redirect', 'ec_network_link_logout_redirect', 10 );
		add_filter( 'ec_users_custom_logout_redirect', $continuation, 10, 2 );
		add_filter( 'wp_redirect', $redirect, 10, 2 );
		add_filter( 'send_auth_cookies', '__return_false' );
		try {
			$_GET = array( 'custom_logout' => '1', 'logout_nonce' => 'invalid' );
			extrachill_handle_custom_logout();
			$this->assertTrue( $sessions->verify( $token ) );
			$this->assertSame( $user_id, get_current_user_id() );

			$_GET['logout_nonce'] = wp_create_nonce( 'custom-logout-action' );
			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessage( add_query_arg( 'signed_out', '1', home_url() ) );
			$this->expectExceptionCode( 303 );
			extrachill_handle_custom_logout();
		} finally {
			$_GET    = $original_get;
			$_COOKIE = $original_cookies;
			wp_set_current_user( 0 );
			remove_filter( 'ec_users_custom_logout_redirect', $continuation, 10 );
			remove_filter( 'wp_redirect', $redirect, 10 );
			remove_filter( 'send_auth_cookies', '__return_false' );
			if ( $has_network_redirect ) {
				add_filter( 'ec_users_custom_logout_redirect', 'ec_network_link_logout_redirect', 10, 2 );
			}
		}
	}
}

<?php
/** Link Pages browser session boundaries. */

class LinkPageSessionTest extends WP_UnitTestCase {
	public function test_only_canonical_link_host_gets_host_only_cookies(): void {
		$this->assertTrue( ec_network_link_page_cookie_host( 'ExtraChill.Link:443' ) );
		$this->assertFalse( ec_network_link_page_cookie_host( 'artist.extrachill.com' ) );
		$this->assertFalse( ec_network_link_page_cookie_host( 'extrachill.link.example.org' ) );
		$this->assertFalse( ec_network_link_page_cookie_host( '' ) );
	}

	public function test_handoff_accepts_only_link_host_frontend_destinations(): void {
		foreach ( array( 'https://extrachill.link/', 'https://extrachill.link/my-band', 'https://extrachill.link/my-band/writing/', 'https://extrachill.link/my-band/writing', 'https://extrachill.link/my-band/edit?ec_link_sso=1', 'https://extrachill.link/my-band/analytics?ec_link_sso=1', 'https://extrachill.link/edit?ec_link_sso=1&link_page=42' ) as $url ) {
			$this->assertSame( $url, ec_network_link_session_return_url( $url ) );
		}
		foreach ( array( 'http://extrachill.link/edit', 'https://user@extrachill.link/edit', 'https://extrachill.link:444/edit', 'https://extrachill.link.example.org/edit', 'https://extrachill.link/wp-admin/admin-post.php', 'https://extrachill.link/edit?custom_logout=1', 'https://extrachill.link/a/b/c', 'https://extrachill.link/my-band/%2F', 'https://extrachill.link/my-band/writing?x=1', 'https://extrachill.link.example.org/my-band/writing/', 'https://extrachill.link/my-band/analytics?redirect_to=elsewhere' ) as $url ) {
			$this->assertSame( '', ec_network_link_session_return_url( $url ) );
		}
	}

	public function test_redemption_requires_the_initiating_browsers_state(): void {
		$state = str_repeat( 'a', 64 );
		$payload = array( 'browser_state_hash' => hash( 'sha256', $state ) );
		$this->assertTrue( ec_network_link_session_matches_state( $payload, $state ) );
		$this->assertFalse( ec_network_link_session_matches_state( $payload, str_repeat( 'b', 64 ) ) );
		$this->assertFalse( ec_network_link_session_matches_state( $payload, '' ) );
		$this->assertFalse( ec_network_link_session_matches_state( array(), $state ) );
	}

	public function test_edit_sign_in_preserves_the_requested_page(): void {
		$url = ec_network_link_page_edit_login_url( '', 42 );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'ec_link_session_start', $query['action'] );
		$this->assertSame( '1', $query['login'] );
		$this->assertSame( rtrim( ec_get_site_url( 'link_pages' ), '/' ) . '/edit?ec_link_sso=1&link_page=42', $query['return'] );
	}

	public function test_http_link_site_keeps_the_flow_without_secure_only_cookies(): void {
		$override = static function ( $url, $key ) {
			return 'link_pages' === $key ? 'http://extrachill.link' : $url;
		};
		add_filter( 'ec_site_url_override', $override, 10, 2 );
		try {
			$this->assertSame( 'http', ec_network_link_session_scheme() );
			$this->assertTrue( ec_network_link_session_transport_ok() );
			$this->assertSame( 'ec_link_session_state', ec_network_link_session_state_cookie() );
			$this->assertSame( 'ec_link_signed_out', ec_network_link_signed_out_cookie() );
			$this->assertSame( 'http://extrachill.link/edit', ec_network_link_session_return_url( 'http://extrachill.link/edit' ) );
			$this->assertSame( '', ec_network_link_session_return_url( 'https://extrachill.link/edit' ) );
		} finally {
			remove_filter( 'ec_site_url_override', $override, 10 );
		}
		$this->assertSame( 'https', ec_network_link_session_scheme() );
		$this->assertSame( '__Host-ec_link_session_state', ec_network_link_session_state_cookie() );
		$this->assertSame( '__Host-ec_link_signed_out', ec_network_link_signed_out_cookie() );
	}

	public function test_logout_grant_is_signed_single_use_and_bound_to_the_destination_and_account(): void {
		$return = 'https://extrachill.link/my-band';
		$grant  = ec_network_link_logout_issue( 'network', 42, $return );

		$this->assertNotSame( '', $grant );
		$this->assertSame( '', ec_network_link_logout_redeem( 'network', $grant . '0', 42 ) );
		$this->assertSame( '', ec_network_link_logout_redeem( 'link', $grant, 42 ) );
		$this->assertSame( '', ec_network_link_logout_redeem( 'network', $grant, 43 ) );
		$this->assertSame( $return, ec_network_link_logout_redeem( 'network', $grant, 42 ) );
		$this->assertSame( '', ec_network_link_logout_redeem( 'network', $grant, 42 ) );
		$this->assertNull( extrachill_verify( 'link-logout-network', $grant, time() + EC_LINK_LOGOUT_TTL ) );
	}

	public function test_link_logout_endpoint_accepts_only_network_returns(): void {
		$return = 'https://artist.extrachill.com/';
		$grant  = ec_network_link_logout_issue( 'link', 42, $return );
		$this->assertSame( $return, ec_network_link_logout_redeem( 'link', $grant, 0 ) );

		foreach ( array( 'https://extrachill.link/', 'https://www.extrachill.link/', 'https://artist.extrachill.com.example.org/' ) as $invalid ) {
			$this->assertSame( '', ec_network_link_logout_network_return( $invalid ) );
		}
	}

	public function test_logout_routes_both_directions_on_the_http_rig(): void {
		$original_server = $_SERVER;
		$override        = static function ( $url, $key ) {
			return 'http://' . ( 'link_pages' === $key ? 'extrachill.link' : 'extrachill.com' );
		};
		add_filter( 'ec_site_url_override', $override, 10, 2 );
		try {
			$_SERVER['HTTP_HOST']   = 'extrachill.link';
			$_SERVER['REQUEST_URI'] = '/my-band/?custom_logout=1&logout_nonce=example';
			$url                    = ec_network_link_logout_redirect( 'http://extrachill.link/', 42 );
			$this->assertStringStartsWith( 'http://extrachill.com/wp-admin/admin-post.php?', $url );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
			$this->assertSame( 'ec_network_session_logout', $args['action'] );
			$this->assertSame( 'http://extrachill.link/my-band/', ec_network_link_logout_redeem( 'network', $args['grant'], 42 ) );

			$_SERVER['HTTP_HOST'] = 'artist.extrachill.com';
			$url                  = ec_network_link_logout_redirect( 'http://artist.extrachill.com/', 42 );
			$this->assertStringStartsWith( 'http://extrachill.link/wp-admin/admin-post.php?', $url );
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
			$this->assertSame( 'ec_link_session_logout', $args['action'] );
			$this->assertSame( 'http://artist.extrachill.com/', ec_network_link_logout_redeem( 'link', $args['grant'], 42 ) );
		} finally {
			$_SERVER = $original_server;
			remove_filter( 'ec_site_url_override', $override, 10 );
		}
	}

	public function test_link_logout_hop_destroys_only_the_receiving_browser_session(): void {
		$original_server  = $_SERVER;
		$original_get     = $_GET;
		$original_cookies = $_COOKIE;
		$user_id          = self::factory()->user->create();
		$sessions         = WP_Session_Tokens::get_instance( $user_id );
		$expires          = time() + HOUR_IN_SECONDS;
		$token            = $sessions->create( $expires );
		$other_token      = $sessions->create( $expires );
		$return           = 'https://extrachill.com/';
		$grant            = ec_network_link_logout_issue( 'link', $user_id, $return );
		$redirect         = static function ( $location, $status ) {
			throw new RuntimeException( $location, $status );
		};
		add_filter( 'wp_redirect', $redirect, 10, 2 );
		add_filter( 'send_auth_cookies', '__return_false' );
		try {
			$_SERVER['HTTP_HOST']        = 'extrachill.link';
			$_SERVER['HTTPS']            = 'on';
			$_GET['grant']               = $grant;
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token );
			// admin-post may dispatch as nopriv when only the front-end cookie is present.
			wp_set_current_user( 0 );
			try {
				do_action( 'admin_post_nopriv_ec_link_session_logout' );
				$this->fail( 'The logout hop did not redirect.' );
			} catch ( RuntimeException $exception ) {
				$this->assertSame( $return, $exception->getMessage() );
				$this->assertSame( 303, $exception->getCode() );
			}
			$this->assertFalse( $sessions->verify( $token ) );
			$this->assertTrue( $sessions->verify( $other_token ) );
			$this->assertSame( 0, get_current_user_id() );
		} finally {
			$_SERVER = $original_server;
			$_GET    = $original_get;
			$_COOKIE = $original_cookies;
			wp_set_current_user( 0 );
			remove_filter( 'wp_redirect', $redirect, 10 );
			remove_filter( 'send_auth_cookies', '__return_false' );
		}
	}

	public function test_destroying_all_network_sessions_invalidates_a_cookie_minted_on_another_site(): void {
		$user_id = self::factory()->user->create();
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		try {
			$link_cookie = wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in' );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( $user_id, wp_validate_auth_cookie( $link_cookie, 'logged_in' ) );
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
		switch_to_blog( $site_id );
		try {
			$this->assertFalse( wp_validate_auth_cookie( $link_cookie, 'logged_in' ) );
		} finally {
			restore_current_blog();
		}
	}

	public function test_network_password_change_invalidates_a_link_site_cookie(): void {
		$user_id = self::factory()->user->create();
		$site_id = self::factory()->blog->create();
		$cookie  = ec_with_blog( $site_id, static function () use ( $user_id ) {
			return wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in' );
		} );
		$this->assertSame( $user_id, wp_validate_auth_cookie( $cookie, 'logged_in' ) );
		wp_set_password( wp_generate_password(), $user_id );
		ec_with_blog( $site_id, function () use ( $cookie ) {
			$this->assertFalse( wp_validate_auth_cookie( $cookie, 'logged_in' ) );
		} );
	}

	public function test_signed_in_editor_records_the_hint_and_lifts_a_stale_logout_marker(): void {
		$hint       = EC_LINK_EDITOR_HINT_COOKIE;
		$signed_out = ec_network_link_signed_out_cookie();
		$this->assertSame( array( $hint => '1' ), ec_network_link_editor_hint_changes( array() ) );
		$this->assertSame( array(), ec_network_link_editor_hint_changes( array( $hint => '1' ) ) );
		$this->assertSame(
			array( $signed_out => '', $hint => '1' ),
			ec_network_link_editor_hint_changes( array( $signed_out => '1795930000' ) )
		);
	}

	public function test_edit_view_by_a_signed_in_user_is_not_redirected_to_sso(): void {
		$original_server = $_SERVER;
		$redirect        = static function ( $location ) {
			throw new RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $redirect );
		$GLOBALS['ec_link_page_edit_request'] = true;
		try {
			wp_set_current_user( self::factory()->user->create() );
			$_SERVER['HTTP_HOST'] = 'extrachill.link';
			ec_network_link_page_require_edit_session();
			$this->assertTrue( true );
		} finally {
			$_SERVER = $original_server;
			remove_filter( 'wp_redirect', $redirect );
			unset( $GLOBALS['ec_link_page_edit_request'] );
			wp_set_current_user( 0 );
		}
	}

	public function test_automatic_edit_handoff_passes_logout_time_without_prompting_for_login(): void {
		$original_server  = $_SERVER;
		$original_get     = $_GET;
		$original_cookies = $_COOKIE;
		$return           = 'https://extrachill.link/edit?ec_link_sso=1&link_page=42';
		$signed_out_at    = (string) time();
		$redirect         = static function ( $location ) {
			throw new RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			wp_set_current_user( 0 );
			$_SERVER['HTTP_HOST']                           = 'extrachill.link';
			$_SERVER['HTTPS']                               = 'on';
			$_COOKIE[ ec_network_link_signed_out_cookie() ] = $signed_out_at;
			$_GET = array( 'return' => $return, 'login' => '1', 'auto' => '1' );
			try {
				ec_network_link_session_start();
				$this->fail( 'The automatic edit handoff must redirect.' );
			} catch ( RuntimeException $e ) {
				parse_str( (string) wp_parse_url( $e->getMessage(), PHP_URL_QUERY ), $query );
				$this->assertSame( '1', $query['ec_link_session_mint'] );
				$this->assertSame( $return, $query['return'] );
				$this->assertSame( $signed_out_at, $query['signed_out_at'] );
				$this->assertArrayNotHasKey( 'login', $query );
			}
		} finally {
			$_SERVER = $original_server;
			$_GET    = $original_get;
			$_COOKIE = $original_cookies;
			remove_filter( 'wp_redirect', $redirect );
		}
	}

	public function test_automatic_relogin_requires_the_current_network_session_to_be_newer_than_logout(): void {
		$original_cookies = $_COOKIE;
		$user_id          = self::factory()->user->create();
		$sessions         = WP_Session_Tokens::get_instance( $user_id );
		$expires          = time() + HOUR_IN_SECONDS;
		$signed_out_at    = time() - 60;
		$older            = $sessions->create( $expires );
		$newer            = $sessions->create( $expires );
		$sessions->update( $older, array( 'expiration' => $expires, 'login' => $signed_out_at - 1 ) );
		$sessions->update( $newer, array( 'expiration' => $expires, 'login' => $signed_out_at + 1 ) );

		try {
			wp_set_current_user( $user_id );
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $older );
			$this->assertSame( 0, ec_network_link_session_mint_user( (string) $signed_out_at ) );

			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $newer );
			$this->assertSame( $user_id, ec_network_link_session_mint_user( (string) $signed_out_at ) );
			$this->assertSame( 0, ec_network_link_session_mint_user( (string) ( $signed_out_at + 1 ) ) );
			$this->assertSame( 0, ec_network_link_session_mint_user( '1' ) ); // Legacy marker without a logout time.
			$this->assertSame( $user_id, ec_network_link_session_mint_user( null ) );

			$sessions->destroy( $newer );
			$this->assertSame( 0, ec_network_link_session_mint_user( (string) $signed_out_at ) );
		} finally {
			$_COOKIE = $original_cookies;
			wp_set_current_user( 0 );
		}
	}

	public function test_session_token_endpoint_is_same_origin_admin_ajax(): void {
		$url = ec_network_link_session_token_url();
		$this->assertStringStartsWith( admin_url( 'admin-ajax.php' ), $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'action' => 'ec_link_session_token' ), $query );
		parse_str( (string) wp_parse_url( ec_network_link_session_token_url( true ), PHP_URL_QUERY ), $query );
		$this->assertSame( 'edit', $query['purpose'] );
		$this->assertTrue( has_action( 'wp_ajax_ec_link_session_token' ) > 0 );
		$this->assertTrue( has_action( 'wp_ajax_nopriv_ec_link_session_token' ) > 0 );
	}

	public function test_only_edit_sessions_get_the_long_token_lifetime(): void {
		$this->assertSame( 0, ec_network_link_session_token_ttl( false ) );
		$this->assertSame( 2 * HOUR_IN_SECONDS, ec_network_link_session_token_ttl( true ) );
		$ttl = static function () {
			return -5;
		};
		add_filter( 'ec_link_session_edit_token_ttl', $ttl );
		try {
			$this->assertSame( 0, ec_network_link_session_token_ttl( true ) );
		} finally {
			remove_filter( 'ec_link_session_edit_token_ttl', $ttl );
		}
	}

	public function test_editor_endpoints_target_the_owner_api_with_a_local_token_source(): void {
		$endpoints = ec_network_link_page_edit_endpoints( array() );
		$this->assertSame( ec_network_link_page_artist_api_base() . '/link-pages/editor-configuration', $endpoints['configuration_url'] );
		$this->assertSame( ec_network_link_session_token_url( true ), $endpoints['token_url'] );
	}
}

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
		foreach ( array( 'https://extrachill.link/', 'https://extrachill.link/my-band', 'https://extrachill.link/edit?ec_link_sso=1&link_page=42' ) as $url ) {
			$this->assertSame( $url, ec_network_link_session_return_url( $url ) );
		}
		foreach ( array( 'http://extrachill.link/edit', 'https://user@extrachill.link/edit', 'https://extrachill.link:444/edit', 'https://extrachill.link.example.org/edit', 'https://extrachill.link/wp-admin/admin-post.php', 'https://extrachill.link/edit?custom_logout=1' ) as $url ) {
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
			$this->assertSame( 'http://extrachill.link/edit', ec_network_link_session_return_url( 'http://extrachill.link/edit' ) );
			$this->assertSame( '', ec_network_link_session_return_url( 'https://extrachill.link/edit' ) );
		} finally {
			remove_filter( 'ec_site_url_override', $override, 10 );
		}
		$this->assertSame( 'https', ec_network_link_session_scheme() );
		$this->assertSame( '__Host-ec_link_session_state', ec_network_link_session_state_cookie() );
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

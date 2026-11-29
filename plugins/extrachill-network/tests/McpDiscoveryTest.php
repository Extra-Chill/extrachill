<?php
/**
 * Public MCP discovery tests.
 *
 * @package ExtraChill\Network
 */

declare( strict_types=1 );

/**
 * @group routing
 */
class McpDiscoveryTest extends WP_UnitTestCase {

	public function test_discovery_hooks_are_registered(): void {
		$this->assertSame( 0, has_action( 'template_redirect', 'ec_serve_mcp_server_card' ) );
		$this->assertNotFalse( has_filter( 'wp_headers', 'ec_add_mcp_link_header' ) );
		$this->assertNotFalse( has_filter( 'wp_native_auth_oauth_protected_resource_metadata', 'ec_use_auth_as_oauth_authorization_server' ) );
	}

	public function test_both_paths_on_both_sites_publish_the_same_card(): void {
		$this->require_multisite();
		$expected = array(
			'name'           => 'Extra Chill',
			'description'    => 'Access Extra Chill artist profiles, link pages, events, community, shop, and newsletter via the extrachill-ability-search and extrachill-ability-call MCP tools.',
			'endpoint'       => 'https://auth.extrachill.com/wp-json/extrachill-mcp/v1/mcp',
			'endpoint_alias' => 'https://extrachill.com/mcp/',
			'transport'      => 'streamable-http',
			'authorization'  => array(
				'protected_resource_metadata' => 'https://auth.extrachill.com/.well-known/oauth-protected-resource',
				'dynamic_client_registration' => true,
				'grant_types_supported'       => array( 'urn:ietf:params:oauth:grant-type:device_code' ),
			),
			'documentation'  => 'https://extrachill.com/mcp/',
		);

		foreach ( array( 'main', 'link_pages' ) as $site ) {
			switch_to_blog( ec_get_blog_id( $site ) );
			try {
				foreach ( array( '/.well-known/mcp', '/.well-known/mcp.json?source=agent' ) as $path ) {
					$this->assertSame( $expected, ec_get_mcp_server_card( $path, 'GET' ) );
					$this->assertSame( $expected, ec_get_mcp_server_card( $path, 'HEAD' ) );
					$this->assertNull( ec_get_mcp_server_card( $path, 'POST' ) );
				}
				$this->assertNull( ec_get_mcp_server_card( '/.well-known/mcp.txt', 'GET' ) );
				$this->assertNull( ec_get_mcp_server_card( '/mcp/', 'GET' ) );
			} finally {
				restore_current_blog();
			}
		}
	}

	public function test_auth_url_override_is_used_for_transport_and_discovery(): void {
		$this->require_multisite();
		$override = static function ( $url, $key ) {
			return 'auth' === $key ? 'https://auth.example.test/' : $url;
		};
		add_filter( 'ec_site_url_override', $override, 10, 2 );
		switch_to_blog( ec_get_blog_id( 'main' ) );
		try {
			$card = ec_get_mcp_server_card( '/.well-known/mcp', 'GET' );
			$this->assertSame( 'https://auth.example.test/wp-json/extrachill-mcp/v1/mcp', $card['endpoint'] );
			$this->assertSame( $card['endpoint'], ec_get_mcp_transport_redirect_url( '/mcp', 'DELETE', '' ) );
			$this->assertSame( 'https://auth.example.test/.well-known/oauth-protected-resource', $card['authorization']['protected_resource_metadata'] );
		} finally {
			restore_current_blog();
			remove_filter( 'ec_site_url_override', $override, 10 );
		}
	}

	public function test_link_header_is_added_without_replacing_existing_links(): void {
		$this->require_multisite();
		global $wp;
		$mcp_link = '<https://extrachill.com/mcp/>; rel="mcp"';
		$existing = array( 'Link' => '<https://example.test/wp-json/>; rel="https://api.w.org/"' );
		foreach ( array( 'main', 'link_pages' ) as $site ) {
			switch_to_blog( ec_get_blog_id( $site ) );
			try {
				$this->assertSame( array( 'Link' => $mcp_link ), apply_filters( 'wp_headers', array(), $wp ) );
				$this->assertSame( array( 'Link' => $existing['Link'] . ', ' . $mcp_link ), apply_filters( 'wp_headers', $existing, $wp ) );
			} finally {
				restore_current_blog();
			}
		}
	}

	public function test_other_sites_do_not_publish_discovery(): void {
		$this->require_multisite();
		$headers = array( 'Content-Type' => 'text/html' );
		foreach ( array( 'auth', 'community' ) as $site ) {
			switch_to_blog( ec_get_blog_id( $site ) );
			try {
				$this->assertNull( ec_get_mcp_server_card( '/.well-known/mcp', 'GET' ) );
				$this->assertNull( ec_get_mcp_server_card( '/.well-known/mcp.json', 'GET' ) );
				$this->assertSame( $headers, ec_add_mcp_link_header( $headers ) );
			} finally {
				restore_current_blog();
			}
		}
	}

	public function test_every_site_advertises_auth_as_the_authorization_server(): void {
		$this->require_multisite();
		foreach ( array( 'main', 'link_pages', 'auth', 'community' ) as $site ) {
			switch_to_blog( ec_get_blog_id( $site ) );
			try {
				$resource = untrailingslashit( home_url() );
				$metadata = ec_use_auth_as_oauth_authorization_server(
					array(
						'resource'              => $resource,
						'authorization_servers' => array( $resource ),
						'scopes_supported'      => array( 'account' ),
					)
				);

				$this->assertSame( array( 'https://auth.extrachill.com' ), $metadata['authorization_servers'], $site );
				$this->assertSame( $resource, $metadata['resource'], $site );
				$this->assertSame( array( 'account' ), $metadata['scopes_supported'], $site );
			} finally {
				restore_current_blog();
			}
		}
	}

	public function test_authorization_server_follows_auth_url_override(): void {
		$this->require_multisite();
		$override = static function ( $url, $key ) {
			return 'auth' === $key ? 'https://auth.example.test/' : $url;
		};
		add_filter( 'ec_site_url_override', $override, 10, 2 );
		try {
			$metadata = ec_use_auth_as_oauth_authorization_server( array( 'authorization_servers' => array( 'https://extrachill.com' ) ) );
			$this->assertSame( array( 'https://auth.example.test' ), $metadata['authorization_servers'] );
		} finally {
			remove_filter( 'ec_site_url_override', $override, 10 );
		}
	}

	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'MCP discovery uses multisite blog IDs.' );
		}
	}
}

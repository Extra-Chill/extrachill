<?php
/**
 * Owner-neutral /edit entry.
 *
 * @package ExtraChillLinkPages
 */

use PHPUnit\Framework\TestCase;

final class EditEntryTest extends TestCase {
	protected function setUp(): void {
		ec_test_reset();
		unset( $GLOBALS['ec_link_page_edit_request'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ec_link_page_edit_request'], $GLOBALS['ec_link_page_tool_route'], $_GET['link_page'] );
	}

	private function resolve_page_tool( string $path ): void {
		$GLOBALS['ec_test']['blogs'][4]['posts'][40] = (object) array(
			'ID'          => 40,
			'post_type'   => 'ec_link_page',
			'post_status' => 'publish',
			'post_name'   => 'example',
		);
		$_SERVER['HTTP_HOST']   = 'extrachill.link';
		$_SERVER['REQUEST_URI'] = $path;
		$GLOBALS['wp_query']    = new EcTestQuery( array( 'posts' => array(), 'query_vars' => array(), 'is_404' => true ) );
		add_filter( 'ec_link_page_terminate_request', '__return_false' );
		ec_resolve_link_page_public_query();
	}

	public function test_per_page_tools_select_the_page_not_the_query_parameter(): void {
		$_GET['link_page'] = '99';
		foreach ( array( 'edit', 'analytics' ) as $tool ) {
			$this->resolve_page_tool( '/example/' . $tool . '?link_page=99' );
			$this->assertSame( 40, ec_link_page_tool_id() );
			$this->assertFalse( $GLOBALS['wp_query']->is_404 );
			$this->assertSame( array(), $GLOBALS['wp_query']->posts );
			$this->assertSame( EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/' . $tool . '-shell.php', ec_link_page_public_template( '/theme/index.php' ) );
			$this->assertTrue( ec_link_page_edit_robots( array() )['noindex'] );
		}
	}

	public function test_legacy_edit_redirects_to_the_published_pages_editor(): void {
		$_GET['link_page'] = '40';
		$this->resolve_page_tool( '/edit?link_page=40' );
		$this->assertSame( array( 'https://extrachill.link/example/edit', 301, false ), $GLOBALS['ec_test']['redirect'] );
		$this->assertFalse( ec_is_link_page_edit_request() );
	}

	public function test_reserved_tab_slugs_cannot_be_saved_or_resolved(): void {
		foreach ( array( 'edit', 'analytics' ) as $slug ) {
			$tab = array(
				'id'          => 'a',
				'label'       => $slug,
				'slug'        => $slug,
				'section_ids' => array(),
			);
			$this->assertInstanceOf( WP_Error::class, ec_sanitize_link_page_tabs( array( $tab ), array() ) );
			$this->assertNull( ec_link_page_split_tab_path( 'example/' . $slug ) );
			$this->assertSame( $slug . '-2', ec_link_page_tab_slug( $slug, array() ) );
		}
	}

	public function test_edit_path_on_public_host_serves_the_shell(): void {
		$_SERVER['HTTP_HOST']   = 'extrachill.link';
		$_SERVER['REQUEST_URI'] = '/edit';
		$GLOBALS['wp_query']    = new EcTestQuery( array( 'posts' => array(), 'query_vars' => array(), 'is_404' => true ) );
		ec_resolve_link_page_public_query();
		$this->assertTrue( ec_is_link_page_edit_request() );
		$this->assertFalse( $GLOBALS['wp_query']->is_404 );
		$this->assertSame( EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/edit-shell.php', ec_link_page_public_template( '/theme/index.php' ) );
		$this->assertSame( 'Edit your link page', ec_link_page_edit_document_title( 'x' ) );
		$this->assertTrue( ec_link_page_edit_robots( array() )['noindex'] );
	}

	public function test_edit_shell_opts_into_custom_host_route_views(): void {
		$this->assertFalse( ec_link_page_edit_allow_route_view( false ) );
		$GLOBALS['ec_link_page_edit_request'] = true;
		$this->assertTrue( ec_link_page_edit_allow_route_view( false ) );
	}

	public function test_other_paths_are_not_the_edit_shell(): void {
		$_SERVER['HTTP_HOST']   = 'extrachill.link';
		$_SERVER['REQUEST_URI'] = '/editor-fan/';
		$GLOBALS['wp_query']    = new EcTestQuery( array( 'posts' => array(), 'query_vars' => array(), 'is_404' => true ) );
		add_filter( 'ec_link_page_terminate_request', '__return_false' );
		ec_resolve_link_page_public_query();
		$this->assertFalse( ec_is_link_page_edit_request() );
		$this->assertSame( 'x', ec_link_page_edit_document_title( 'x' ) );
	}

	public function test_endpoints_are_host_supplied_and_url_sanitized(): void {
		$this->assertSame( array( 'configuration_url' => '', 'token_url' => '' ), ec_get_link_page_edit_endpoints() );
		add_filter( 'ec_link_page_edit_endpoints', static function () { return array( 'configuration_url' => 'https://host.example/wp-json/x', 'token_url' => 'javascript:alert(1)' ); } );
		$endpoints = ec_get_link_page_edit_endpoints();
		$this->assertSame( 'https://host.example/wp-json/x', $endpoints['configuration_url'] );
		$this->assertSame( '', $endpoints['token_url'] );
	}

	public function test_configuration_is_unavailable_without_an_owner_answer(): void {
		$this->assertSame( array( 'available' => false ), ec_get_link_page_editor_configuration_for_user( array() ) );
	}

	public function test_configuration_passes_the_requested_page_and_keeps_only_valid_scripts(): void {
		$seen = null;
		add_filter(
			'ec_link_page_editor_configuration',
			static function ( $configuration, $attributes ) use ( &$seen ) {
				$seen = $attributes;
				return array(
					'adapter'    => 'owner',
					'identities' => array( array( 'id' => 1 ) ),
					'scripts'    => array( array( 'src' => 'https://host.example/adapter.js' ), array( 'src' => 'javascript:alert(1)' ), 'bad' ),
				);
			},
			10,
			2
		);
		$configuration = ec_get_link_page_editor_configuration_for_user( array( 'link_page_id' => 40 ) );
		$this->assertSame( array( 'link_page_id' => 40 ), $seen );
		$this->assertTrue( $configuration['available'] );
		$this->assertSame( array( array( 'src' => 'https://host.example/adapter.js' ) ), $configuration['scripts'] );
		$this->assertNotEmpty( $configuration['apiRoot'] );
	}
}

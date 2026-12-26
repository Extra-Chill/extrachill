<?php
/**
 * Cold-boot behavior that a booted multisite WordPress cannot show.
 *
 * Runs on the host through phpunit-host.xml.dist (the cold-boot suite in homeboy.json):
 * each fixture boots parts of the plugin in a fresh PHP process.
 *
 * @package ExtraChillLinkPages
 */

use PHPUnit\Framework\TestCase;

final class BootstrapAndPurity extends TestCase {

	private function artistWorktree(): string {
		// Prefer the monorepo sibling over the legacy standalone checkout.
		$path = getenv( 'ARTIST_PLATFORM_WORKTREE' ) ?: dirname( __DIR__, 3 ) . '/extrachill-artist-platform';
		if ( ! is_dir( $path . '/inc/link-pages' ) ) {
			$this->markTestSkipped( 'Cross-runtime coverage skipped: the Extra Chill Artist Platform sibling checkout is unavailable. Set ARTIST_PLATFORM_WORKTREE to an extrachill-artist-platform checkout containing inc/link-pages (expected default: ' . $path . ').' );
		}
		return $path;
	}

	private function fixture( $name, array $environment = array() ): array {
		$command = '';
		foreach ( $environment as $key => $value ) { $command .= $key . '=' . escapeshellarg( $value ) . ' '; }
		$command .= escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/fixtures/' . $name );
		exec( $command, $output, $status );
		$this->assertSame( 0, $status, implode( "\n", $output ) );
		return json_decode( implode( "\n", $output ), true );
	}

	public function test_shows_feed_uses_loaded_adapter(): void {
		$direct = $this->fixture( 'shows-feed-adapter.php' );
		$this->assertSame(
			array(
				'owner_reference' => 'term:7:venue:1524',
				'limit'           => 3,
			),
			$direct['input']
		);
		$this->assertCount( 1, $direct['items'] );
		$this->assertSame( '8:00 pm · The Drin', $direct['items'][0]['excerpt'] );
		$this->assertArrayNotHasKey( 'ticket_url', $direct['items'][0] );
	}

	public function test_loading_the_plugin_defines_its_public_functions_and_hooks(): void {
		$result = $this->fixture( 'plugin-load.php' );

		// Every shipped file is loaded: a missing require leaves its functions undefined.
		$root     = dirname( __DIR__, 2 );
		$declared = array();
		foreach ( array_merge( array( $root . '/extrachill-link-pages.php' ), glob( $root . '/inc/*.php' ), glob( $root . '/inc/*/*.php' ) ) as $file ) {
			preg_match_all( '/^function\s+(ec_[a-z0-9_]+)\s*\(/m', file_get_contents( $file ), $matches );
			$declared = array_merge( $declared, $matches[1] );
		}
		$this->assertSame( array(), array_values( array_diff( $declared, $result['functions'] ) ) );

		// Entry points other plugins call.
		foreach (
			array(
				'ec_link_page_post_type',
				'ec_get_link_page_storage_blog_id',
				'ec_with_link_page_storage_blog',
				'ec_get_link_page_owner',
				'ec_get_link_page_id_for_owner',
				'ec_register_link_page_owner_compatibility_provider',
				'ec_register_link_page_operation_provider',
				'ec_register_link_page_public_projection_provider',
				'ec_prepare_link_page_operation',
				'ec_read_link_page',
				'ec_save_link_page',
				'ec_read_link_page_persistence',
				'ec_save_link_page_persistence',
				'ec_provision_owned_link_page_composed',
				'ec_get_link_page_public_url',
				'ec_link_page_editor_is_available',
				'ec_enqueue_link_page_editor',
				'ec_social_link_types',
			) as $function
		) {
			$this->assertContains( $function, $result['functions'] );
		}
		$this->assertTrue( $result['engine'] );

		foreach (
			array(
				array( 'init', 'ec_register_link_page_post_type_if_ready', 5 ),
				array( 'init', 'ec_register_managed_qr_codes', 6 ),
				array( 'init', 'ec_register_link_page_editor', 20 ),
				array( 'init', 'ec_register_link_page_public_rewrites', 25 ),
				array( 'plugins_loaded', 'ec_register_link_page_feed_sources', 30 ),
				array( 'plugins_loaded', 'ec_register_link_page_platform_feed_sources', 30 ),
				array( 'wp_abilities_api_init', 'ec_register_link_page_tab_abilities', 10 ),
				array( 'wp_initialize_site', 'ec_initialize_link_pages_site', 200 ),
				array( 'wp_loaded', 'ec_flush_queued_link_pages_sites', 200 ),
				array( 'admin_notices', 'ec_link_pages_runtime_error_notice', 10 ),
				array( 'network_admin_notices', 'ec_link_pages_runtime_error_notice', 10 ),
				array( 'template_redirect', 'ec_resolve_link_page_public_query', 5 ),
				array( 'template_include', 'ec_link_page_public_template', PHP_INT_MAX ),
				array( 'ec_link_pages_cleanup_expired_links', 'ec_cleanup_expired_link_page_links', 10 ),
			) as $hook
		) {
			$this->assertContains( $hook, $result['hooks'] );
		}
		$this->assertSame( 'ec_activate_link_pages', $result['activate'] );
		$this->assertSame( 'ec_deactivate_link_pages', $result['deactivate'] );
	}

	public function test_activation_registers_storage_and_flushes_once(): void {
		$result = $this->fixture( 'plugin-load.php' );
		$this->assertSame( 1, $result['registrations'] );
		$this->assertSame( 1, $result['flushes'] );
		$this->assertFalse( $result['error'] );
	}

	/** Deployed consumers call these until their next release. */
	public function test_retained_validation_functions_return_true(): void {
		$result = $this->fixture( 'plugin-load.php' );
		$this->assertTrue( $result['validation'] );
		$this->assertTrue( $result['ready'] );
	}

	public function test_multisite_storage_constant_is_validated(): void {
		$this->assertSame( 4, $this->fixture( 'storage-resolution.php', array( 'STORAGE_BLOG_ID' => '4' ) )['storage_blog_id'] );
		$this->assertSame( 0, $this->fixture( 'storage-resolution.php', array( 'STORAGE_BLOG_ID' => '999' ) )['storage_blog_id'] );
	}

	/** WordPress has no get_site() on single site, so an unguarded call was fatal on every page load. */
	public function test_single_site_resolves_storage_and_registers_without_multisite_functions(): void {
		$single = $this->fixture( 'storage-resolution.php' );
		$this->assertFalse( $single['has_get_site'] );
		$this->assertSame( 1, $single['storage_blog_id'] );
		$this->assertSame(
			array(
				'1'  => 1,
				'4'  => 0,
				'0'  => 0,
				'-3' => 0,
			),
			$single['validated']
		);
		$this->assertSame( array( 'ec_link_page' ), $single['post_types'] );
	}

	public function test_real_external_adapter_registers_against_runtime(): void {
		$path = $this->artistWorktree();
		$result = $this->fixture( 'external-adapter.php', array( 'ARTIST_PLATFORM_WORKTREE' => $path ) );
		// Artist Platform binds pages only through the stored owner reference.
		$this->assertSame( array(), $result['owner_providers'] );
		$this->assertSame( array( 'artist-platform' ), $result['operation_providers'] );
	}

	public function test_generic_source_is_owner_neutral(): void {
		$root = dirname( __DIR__, 2 );
		$source = '';
		foreach ( array_merge( glob( $root . '/*.php' ), glob( $root . '/inc/*.php' ), glob( $root . '/templates/*.php' ), glob( $root . '/templates/components/*.php' ), glob( $root . '/assets/js/*.js' ), glob( $root . '/assets/css/*.css' ) ) as $file ) {
			$source .= file_get_contents( $file );
		}
		$source = strtolower( $source );
		// The retained validation functions name the consumers that decide when they can go.
		$source = str_replace( 'remove once the artist platform and events versions that stopped calling them are live', '', $source );
		$historical_contract_identifiers = array(
			'artist_link_page',
			'extrachill_artist_link_page_minimal_head',
		);
		$source = str_replace( $historical_contract_identifiers, '', $source );
		foreach ( array( 'artist', 'manage-artist', 'manage-link-page', 'dev_view_link_page', "'artist_id'", "'join' ===", 'venue', 'promoter', 'booking', 'subscription', 'domain authorization' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $source );
		}
	}

	public function test_artist_platform_carries_no_copy_of_the_generic_runtime(): void {
		$external = $this->artistWorktree();

		// This plugin is the only provider of the generic API: the consumer
		// must not ship its own owner-reference or operations runtime.
		$this->assertFileDoesNotExist( $external . '/inc/link-pages/owner-reference.php' );
		$this->assertFileDoesNotExist( $external . '/inc/link-pages/operations.php' );
	}

}

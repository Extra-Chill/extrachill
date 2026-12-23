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

	public function test_shows_feed_uses_loaded_adapter_and_handles_absent_runtime(): void {
		$unavailable = $this->fixture( 'shows-feed-adapter.php', array( 'SHOWS_ADAPTER' => 'unavailable' ) );
		$this->assertSame( array(), $unavailable['items'] );

		$direct = $this->fixture( 'shows-feed-adapter.php', array( 'SHOWS_ADAPTER' => 'direct' ) );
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

	public function test_activation_coexists_with_loaded_fallback_symbols(): void {
		$result = $this->fixture( 'activation-coexistence.php' );
		$this->assertTrue( $result['ready'] );
		$this->assertSame( 1, $result['registrations'] );
		$this->assertSame( 1, $result['flushes'] );
		$this->assertSame( array( 'fallback' ), $result['fallback'] );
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
		$this->assertTrue( $result['ready'] );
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
		$historical_contract_identifiers = array(
			'artist_link_page',
			'extrachill_artist_link_page_minimal_head',
			'extrachill_redirect_artist_link_page_cpt_to_custom_domain',
			'extrachill_artist_link_page_sitemap_urls',
			'extrachill_artist_enqueue_link_page_minimal_assets',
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

	/** @dataProvider incompatibleRuntimeProvider */
	public function test_incompatible_preloaded_runtimes_fail_explicitly( $mode, $error ): void {
		$result = $this->fixture( 'runtime-compatibility.php', array( 'RUNTIME_MODE' => $mode ) );
		$this->assertSame( $error, $result['validation'] );
		$this->assertSame( $error, $result['activation'] );
	}

	public function incompatibleRuntimeProvider(): array {
		return array(
			'partial component' => array( 'partial', 'ec_link_pages_runtime_partial' ),
			'partial storage component' => array( 'partial_storage', 'ec_link_pages_runtime_partial' ),
			'partial lifecycle component' => array( 'partial_lifecycle', 'ec_link_pages_runtime_partial' ),
			'partial tabs component' => array( 'partial_tabs', 'ec_link_pages_runtime_partial' ),
			'wrong constants' => array( 'wrong_constants', 'ec_link_pages_runtime_incompatible' ),
			'wrong API' => array( 'wrong_api', 'ec_link_pages_runtime_incompatible' ),
			'incompatible signature' => array( 'incompatible_signature', 'ec_link_pages_runtime_incompatible' ),
			'readiness exception' => array( 'readiness_exception', 'ec_link_pages_runtime_readiness_failed' ),
		);
	}

	public function test_complete_preloaded_operations_allow_owner_component_to_load_independently(): void {
		$result = $this->fixture( 'runtime-compatibility.php', array( 'RUNTIME_MODE' => 'operations_only' ) );
		$this->assertTrue( $result['validation'] );
		$this->assertTrue( $result['activation'] );
		$this->assertTrue( $result['owner_loaded'] );
		$this->assertTrue( $result['operation_loaded'] );
	}
}

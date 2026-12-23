<?php
/**
 * Artist Platform attaches to the real Link Pages runtime and carries no copy
 * of it.
 *
 * Booting without a usable runtime and loading Link Pages late need their own
 * process: tests/fixtures/link-pages-{runtime-refusal,load-order}-smoke.php.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';

final class LinkPageRuntimeHandoffTest extends EC_Artist_Platform_TestCase {

	public function test_the_loaded_runtime_owns_the_generic_api_and_the_adapter_registers_once(): void {
		$this->assertTrue( extrachill_artist_platform_validate_link_pages_runtime() );
		$this->assertTrue( extrachill_artist_platform_boot_link_pages_runtime(), 'A second boot is harmless.' );
		$this->assertArrayNotHasKey( 'extrachill_artist_platform_link_pages_runtime_error', $GLOBALS );
		$this->assertFalse( has_action( 'admin_notices', 'extrachill_artist_platform_link_pages_runtime_notice' ) );

		$this->assertSame( 'ec_link_page', ec_link_page_post_type() );
		$this->assertSame( 'ec_link_page', extrachill_artist_platform_link_page_post_type() );
		$this->assertSame( '_ec_link_page_owner_reference', EC_LINK_PAGE_OWNER_META_KEY );
		$this->assertTrue( post_type_exists( 'artist_profile' ) );
		$this->assertFalse( function_exists( 'extrachill_register_artist_link_page_cpt' ) );

		$this->assertNotContains( 'artist-platform', array_column( ec_link_page_owner_compatibility_registry()->snapshot(), 'name' ) );
		foreach ( array( ec_link_page_operation_provider_registry(), ec_link_page_public_projection_registry() ) as $registry ) {
			$this->assertCount( 1, array_keys( array_column( $registry->snapshot(), 'name' ), 'artist-platform', true ) );
		}
	}

	public function test_link_pages_is_a_hard_plugin_dependency(): void {
		$header = get_file_data( dirname( __DIR__ ) . '/extrachill-artist-platform.php', array( 'requires' => 'Requires Plugins' ) );
		$this->assertSame( 'extrachill-link-pages', $header['requires'] );
	}

	/**
	 * No ec_* function Artist Platform declares may also be declared by
	 * extrachill-link-pages, and the bundled/standalone switch is gone.
	 */
	public function test_artist_platform_declares_no_generic_link_pages_functions(): void {
		$artist_root       = dirname( __DIR__ );
		$artist_functions  = self::declared_ec_functions( $artist_root );
		$runtime_functions = self::declared_ec_functions( rtrim( EXTRACHILL_LINK_PAGES_PLUGIN_DIR, '/' ) );

		$this->assertNotEmpty( $runtime_functions );
		$this->assertSame( array(), array_values( array_intersect( $artist_functions, $runtime_functions ) ) );
		$this->assertSame( array_values( array_unique( $artist_functions ) ), $artist_functions );
		$this->assertFileDoesNotExist( $artist_root . '/inc/link-pages/operations.php' );
		$this->assertFileDoesNotExist( $artist_root . '/inc/link-pages/owner-reference.php' );
		$this->assertFalse( function_exists( 'extrachill_artist_platform_uses_external_link_pages_runtime' ) );
	}

	/**
	 * Every ec_* function declared in a plugin's shipped PHP source.
	 *
	 * @param string $root Plugin root.
	 * @return string[]
	 */
	private static function declared_ec_functions( string $root ): array {
		$functions = array();
		$files     = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$path = $file->getPathname();
			if ( 'php' !== $file->getExtension() || preg_match( '#/(tests|vendor|build|node_modules)/#', substr( $path, strlen( $root ) ) ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source-file read, not a remote URL.
			preg_match_all( '/^\s*function\s+(ec_[a-z0-9_]+)\s*\(/m', (string) file_get_contents( $path ), $matches );
			$functions = array_merge( $functions, $matches[1] );
		}
		sort( $functions );
		return $functions;
	}
}

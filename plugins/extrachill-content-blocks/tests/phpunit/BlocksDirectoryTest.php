<?php
/**
 * Block directory resolution tests.
 *
 * Production must never register blocks from src/blocks, whose block.json
 * points at compiled view scripts and styles that only exist in build/
 * (Extra-Chill/extrachill#2038).
 *
 * @package ExtraChillContentBlocks
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Test fixtures use plain filesystem calls.

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/inc/blocks-directory.php';

/**
 * Block directory resolution.
 */
class BlocksDirectoryTest extends TestCase {

	/**
	 * Temporary plugin root.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Create an empty plugin root with src/blocks.
	 */
	protected function setUp(): void {
		wp_stubs_reset();
		$this->root = sys_get_temp_dir() . '/ec-content-blocks-' . uniqid( '', true );
		mkdir( $this->root . '/src/blocks', 0777, true );
	}

	/**
	 * Remove the temporary plugin root.
	 */
	protected function tearDown(): void {
		@rmdir( $this->root . '/build/blocks' );
		@rmdir( $this->root . '/build' );
		@rmdir( $this->root . '/src/blocks' );
		@rmdir( $this->root . '/src' );
		@rmdir( $this->root );
	}

	/**
	 * The build/blocks directory is used whenever it exists.
	 */
	public function test_build_output_wins_in_every_environment(): void {
		mkdir( $this->root . '/build/blocks', 0777, true );

		foreach ( array( 'production', 'staging', 'development', 'local' ) as $environment ) {
			$this->assertSame( 'build/blocks', extrachill_content_blocks_resolve_blocks_dir( $this->root, $environment ) );
		}
		$this->assertSame( 'build/blocks', extrachill_content_blocks_logic_dir( $this->root ) );
	}

	/**
	 * Production never registers from src/blocks.
	 */
	public function test_production_without_build_refuses_src_fallback(): void {
		$this->assertNull( extrachill_content_blocks_resolve_blocks_dir( $this->root, 'production' ) );
	}

	/**
	 * Development checkouts may register from src/blocks.
	 */
	public function test_development_without_build_falls_back_to_src(): void {
		$this->assertSame( 'src/blocks', extrachill_content_blocks_resolve_blocks_dir( $this->root, 'development' ) );
		$this->assertSame( 'src/blocks', extrachill_content_blocks_resolve_blocks_dir( $this->root, 'local' ) );
	}

	/**
	 * The fallback policy can be overridden.
	 */
	public function test_fallback_policy_is_filterable(): void {
		add_filter( 'extrachill_content_blocks_allow_src_fallback', '__return_true' );
		$this->assertSame( 'src/blocks', extrachill_content_blocks_resolve_blocks_dir( $this->root, 'production' ) );
	}

	/**
	 * PHP business logic keeps loading without build/.
	 */
	public function test_business_logic_still_loads_from_src_without_build(): void {
		$this->assertSame( 'src/blocks', extrachill_content_blocks_logic_dir( $this->root ) );
	}

	/**
	 * The plugin bootstrap uses the resolver instead of an inline fallback.
	 */
	public function test_plugin_bootstrap_routes_registration_through_the_resolver(): void {
		$bootstrap = file_get_contents( dirname( __DIR__, 2 ) . '/extrachill-content-blocks.php' );

		$this->assertStringContainsString( 'extrachill_content_blocks_resolve_blocks_dir( __DIR__, wp_get_environment_type() )', $bootstrap );
		$this->assertStringContainsString( 'extrachill_content_blocks_report_missing_build();', $bootstrap );
		$this->assertStringNotContainsString( "? 'build/blocks' : 'src/blocks'", $bootstrap );
	}
}

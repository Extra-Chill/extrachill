<?php

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class BlockRegistrationOrderTest extends LinkPagesTestCase {
	private const BLOCK = 'extrachill/link-page-editor';

	/** The editor block as the plugin registered it, when build/ exists. */
	private ?WP_Block_Type $original = null;

	/** block.json files registered during the test. */
	private array $registered_files = array();

	/** Build files this test created because build/ is generated, not committed. */
	private array $created_build_files = array();

	public function set_up(): void {
		parent::set_up();
		$registry       = WP_Block_Type_Registry::get_instance();
		$this->original = $registry->get_registered( self::BLOCK );
		if ( $this->original ) {
			$registry->unregister( self::BLOCK );
		}
		add_filter(
			'block_type_metadata',
			function ( $metadata ) {
				$this->registered_files[] = $metadata['file'];
				return $metadata;
			}
		);

		$block = EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'build/editor';
		if ( ! is_dir( $block ) ) {
			mkdir( $block, 0777, true );
		}
		foreach ( array( 'block.json' => '{"name":"extrachill/link-page-editor"}', 'index.asset.php' => '<?php return array();' ) as $name => $contents ) {
			if ( ! file_exists( $block . '/' . $name ) ) {
				file_put_contents( $block . '/' . $name, $contents );
				$this->created_build_files[] = $block . '/' . $name;
			}
		}
	}

	public function tear_down(): void {
		$registry = WP_Block_Type_Registry::get_instance();
		if ( $registry->is_registered( self::BLOCK ) ) {
			$registry->unregister( self::BLOCK );
		}
		if ( $this->original ) {
			$registry->register( $this->original );
		}
		foreach ( $this->created_build_files as $file ) {
			unlink( $file );
		}
		$this->created_build_files = array();
		parent::tear_down();
	}

	public function test_shared_runtime_skips_an_already_registered_legacy_block(): void {
		$legacy = register_block_type( self::BLOCK, array( 'title' => 'Legacy' ) );
		ec_register_link_page_editor();

		$this->assertSame( $legacy, WP_Block_Type_Registry::get_instance()->get_registered( self::BLOCK ) );
		$this->assertSame( array(), $this->registered_files );
	}

	public function test_shared_runtime_claims_the_block_before_new_consumer_fallback(): void {
		ec_register_link_page_editor();

		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) );
		$this->assertCount( 1, $this->registered_files );
		$this->assertStringEndsWith( '/build/editor/block.json', $this->registered_files[0] );

		ec_register_link_page_editor();
		$this->assertCount( 1, $this->registered_files );
	}
}

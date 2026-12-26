<?php
/**
 * News Wire pages load their stylesheet and script from separate handles.
 *
 * @package ExtraChillNewsWire
 */

class NewsWireAssetsTest extends WP_UnitTestCase {

	/** Script and style registries before the test. */
	private array $registries;

	public function set_up() {
		parent::set_up();
		$this->registries       = array( $GLOBALS['wp_scripts'] ?? null, $GLOBALS['wp_styles'] ?? null );
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		// The theme registers these on every page.
		wp_register_style( 'extrachill-root', 'https://example.org/root.css', array(), '1' );
		wp_register_style( 'extrachill-style', 'https://example.org/style.css', array(), '1' );
	}

	public function tear_down() {
		list( $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] ) = $this->registries;
		parent::tear_down();
	}

	/** Queued handles that load a file from this plugin. */
	private function wire_handles( WP_Dependencies $registry ): array {
		return array_values(
			array_filter(
				$registry->queue,
				static fn( $handle ) => str_contains( (string) $registry->registered[ $handle ]->src, '/extrachill-news-wire/assets/' )
			)
		);
	}

	public function test_archive_loads_one_stylesheet_and_one_script(): void {
		$this->assertSame( 10, has_action( 'wp_enqueue_scripts', 'enqueue_news_wire_assets' ) );
		$this->go_to( get_post_type_archive_link( 'news_wire' ) );
		$this->assertTrue( is_post_type_archive( 'news_wire' ) );
		enqueue_news_wire_assets();

		$this->assertSame( array( 'extrachill-news-wire' ), $this->wire_handles( wp_styles() ) );
		$this->assertSame( array( 'extrachill-news-wire-script' ), $this->wire_handles( wp_scripts() ) );
		$this->assertSame( (string) filemtime( EC_NEWS_WIRE_PLUGIN_DIR . 'assets/news-wire.css' ), wp_styles()->registered['extrachill-news-wire']->ver );
		$this->assertSame( (string) filemtime( EC_NEWS_WIRE_PLUGIN_DIR . 'assets/news-wire.js' ), wp_scripts()->registered['extrachill-news-wire-script']->ver );
	}

	/** Issue #16: WordPress reports stylesheet handles in a script's dependencies as incorrect use. */
	public function test_script_shares_nothing_with_the_stylesheets(): void {
		$this->go_to( get_post_type_archive_link( 'news_wire' ) );
		enqueue_news_wire_assets();

		$this->assertArrayNotHasKey( 'extrachill-news-wire', wp_scripts()->registered );
		$deps = wp_scripts()->registered['extrachill-news-wire-script']->deps;
		$this->assertSame( array(), array_intersect( $deps, array_keys( wp_styles()->registered ) ) );

		// WordPress leaves out a script when a dependency is not a registered script.
		$this->assertStringContainsString( 'assets/news-wire.js', get_echo( array( wp_scripts(), 'do_items' ), array( 'extrachill-news-wire-script' ) ) );
	}

	public function test_a_story_loads_only_the_stylesheet(): void {
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'news_wire' ) ) ) );
		enqueue_news_wire_assets();

		$this->assertSame( array( 'extrachill-news-wire' ), $this->wire_handles( wp_styles() ) );
		$this->assertSame( array(), $this->wire_handles( wp_scripts() ) );
	}
}

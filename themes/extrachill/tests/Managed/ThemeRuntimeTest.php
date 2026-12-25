<?php
/**
 * The managed suite runs against the active theme on a real network.
 *
 * @package ExtraChill
 */

final class ThemeRuntimeTest extends WP_UnitTestCase {

	public function test_the_theme_is_active_on_a_network(): void {
		$this->assertTrue( is_multisite() );
		$this->assertSame( 'extrachill', get_stylesheet() );
		$this->assertSame( get_template_directory(), EXTRACHILL_PARENT_DIR );
		$this->assertTrue( function_exists( 'extrachill_ui_tabs' ) );
		$this->assertSame( 10, has_action( 'after_setup_theme', 'extrachill_setup' ) );
	}
}

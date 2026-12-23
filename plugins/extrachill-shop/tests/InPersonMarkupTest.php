<?php
/**
 * The pay-me page only uses classes the theme or the Shop stylesheet defines.
 *
 * Reads the source files of this plugin and the theme, so it needs no WordPress.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source files.

final class InPersonMarkupTest extends \PHPUnit\Framework\TestCase {
	public function test_pay_me_source_uses_only_allowed_classes(): void {
		$plugin        = dirname( __DIR__ );
		$source        = file_get_contents( $plugin . '/inc/stripe/in-person.php' );
		$theme         = dirname( $plugin, 2 ) . '/themes/extrachill/style.css';
		$plugin_css    = file_get_contents( $plugin . '/assets/css/woocommerce.css' );
		$theme_classes = array( 'button-1', 'button-large', 'notice', 'notice-error', 'notice-info', 'notice-success' );
		$shop_classes  = array( 'ec-shop-pay', 'ec-shop-pay-grid', 'ec-shop-pay-photo', 'ec-shop-handoff' );
		preg_match_all( '/class="([^"]+)"/', $source, $matches );
		$this->assertNotEmpty( $matches[1] );
		foreach ( $matches[1] as $attribute ) {
			foreach ( preg_split( '/\s+/', $attribute ) as $class ) {
				$this->assertContains( $class, array_merge( $theme_classes, $shop_classes ) );
			}
		}
		foreach ( $shop_classes as $class ) {
			$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $plugin_css );
		}
		if ( is_file( $theme ) ) {
			$theme_css = file_get_contents( $theme );
			foreach ( $theme_classes as $class ) {
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $theme_css );
			}
		}
		$this->assertStringNotContainsString( 'style="', $source );
	}
}

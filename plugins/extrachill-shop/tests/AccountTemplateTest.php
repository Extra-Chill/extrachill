<?php
/**
 * WooCommerce My Account template regression tests.
 *
 * @package ExtraChillShop
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/inc/core/woocommerce-templates.php';

final class AccountTemplateTest extends TestCase {
	/**
	 * My Account requests must not fall through to the theme's fallback template.
	 */
	public function test_account_page_uses_shop_template(): void {
		$GLOBALS['test_is_account_page'] = true;

		try {
			$this->assertSame(
				EXTRACHILL_SHOP_PLUGIN_DIR . 'woocommerce/myaccount.php',
				apply_filters( 'template_include', '/theme/index.php' )
			);
		} finally {
			unset( $GLOBALS['test_is_account_page'] );
		}
	}

	/**
	 * Unrelated requests must keep their original template.
	 */
	public function test_non_account_page_keeps_original_template(): void {
		$this->assertSame( '/theme/page.php', apply_filters( 'template_include', '/theme/page.php' ) );
	}

	/**
	 * The wrapper must rely on existing styling rather than ship its own CSS.
	 */
	public function test_account_template_ships_no_css(): void {
		$source = file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'woocommerce/myaccount.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local template source.
		$this->assertIsString( $source );
		$this->assertDoesNotMatchRegularExpression( '/<style\b|\bstyle\s*=|<link\b[^>]*\bstylesheet\b|\bwp_(?:enqueue_style|register_style|add_inline_style)\s*\(/i', $source );
	}
}

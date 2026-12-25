<?php
/**
 * My Account uses the Shop template and renders inside the theme.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class AccountTemplateTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		tear_down as tear_down_shop;
	}

	/** Undo use_theme(): the hooks are gone by now, so the active theme is found again. */
	public function tear_down(): void {
		$this->tear_down_shop();
		wp_set_template_globals();
	}

	/** Open WooCommerce's account page. */
	private function open_account_page(): void {
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'My Account',
				'post_content' => '<p>My Account content</p>[woocommerce_my_account]',
			)
		);
		update_option( 'woocommerce_myaccount_page_id', $page );
		$this->go_to( get_permalink( $page ) );
		$this->assertTrue( is_account_page() );
	}

	/** Take header.php and footer.php from the network theme, mounted beside the plugins. */
	private function use_theme(): void {
		$theme = WP_PLUGIN_DIR . '/extrachill';
		require_once $theme . '/inc/core/icons.php';
		require_once $theme . '/inc/core/site-title.php';
		require_once $theme . '/inc/components/ui.php';
		require_once $theme . '/inc/components/ui-header.php';
		add_filter( 'template_directory', static fn() => $theme );
		add_filter( 'stylesheet_directory', static fn() => $theme );
		wp_set_template_globals();
	}

	/** My Account requests must not fall through to the theme's fallback template. */
	public function test_account_page_uses_shop_template(): void {
		$this->open_account_page();
		$this->assertSame( EXTRACHILL_SHOP_PLUGIN_DIR . 'woocommerce/myaccount.php', apply_filters( 'template_include', '/theme/index.php' ) );
	}

	/** Unrelated requests must keep their original template. */
	public function test_non_account_page_keeps_original_template(): void {
		$this->go_to( get_permalink( self::factory()->post->create( array( 'post_type' => 'page' ) ) ) );
		$this->assertTrue( is_page() );
		$this->assertSame( '/theme/page.php', apply_filters( 'template_include', '/theme/page.php' ) );
	}

	/** The account renders once in WooCommerce's wrapper, between the theme's header, breadcrumbs and footer. */
	public function test_account_page_renders_between_the_theme_header_breadcrumbs_and_footer(): void {
		$this->use_theme();
		// The header asks Events whether the customer sells anything.
		$this->owner_abilities['extrachill/list-commerce-sellers'] = static fn(): array => array( 'sellers' => array() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->open_account_page();

		$template = apply_filters( 'template_include', '/theme/index.php' );
		ob_start();
		try {
			include $template;
		} finally {
			$html = (string) ob_get_clean();
		}

		$this->assertMatchesRegularExpression(
			'~<header\b.*</header>.*<nav class="breadcrumbs".*</nav>\s*<div class="woocommerce">\s*<p>My Account content</p>.*</div>.*<footer\b~s',
			$html
		);
		$this->assertSame( 1, substr_count( $html, 'My Account content' ) );
		$this->assertStringContainsString( 'woocommerce-MyAccount-navigation', $html );
	}

	/** The wrapper must rely on existing styling rather than ship its own CSS. */
	public function test_account_template_ships_no_css(): void {
		$source = file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'woocommerce/myaccount.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local template source.
		$this->assertIsString( $source );
		$this->assertDoesNotMatchRegularExpression( '/<style\b|\bstyle\s*=|<link\b[^>]*\bstylesheet\b|\bwp_(?:enqueue_style|register_style|add_inline_style)\s*\(/i', $source );
	}
}

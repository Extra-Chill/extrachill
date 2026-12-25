<?php
/**
 * The in-person pages only use classes the theme or the Shop stylesheet defines.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class InPersonMarkupTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	private const THEME_CLASSES = array( 'button-1', 'button-large', 'notice', 'notice-error', 'notice-info', 'notice-success' );
	private const SHOP_CLASSES  = array( 'ec-shop-pay', 'ec-shop-pay-grid', 'ec-shop-pay-photo', 'ec-shop-handoff' );

	/** Classes used in markup, sorted. */
	private function classes( string $html ): array {
		preg_match_all( '/class="([^"]+)"/', $html, $matches );
		$classes = array_unique( preg_split( '/\s+/', implode( ' ', $matches[1] ) ) );
		sort( $classes );
		return $classes;
	}

	public function test_pay_me_source_uses_only_allowed_classes(): void {
		$source = file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc/stripe/in-person.php' );
		$this->assertEqualsCanonicalizing( array_merge( self::THEME_CLASSES, self::SHOP_CLASSES ), $this->classes( $source ) );
		$this->assertStringNotContainsString( 'style="', $source );

		$styles = array(
			array( self::SHOP_CLASSES, EXTRACHILL_SHOP_PLUGIN_DIR . 'assets/css/woocommerce.css' ),
			array( self::THEME_CLASSES, WP_PLUGIN_DIR . '/extrachill/style.css' ),
		);
		foreach ( $styles as list( $classes, $file ) ) {
			$css = file_get_contents( $file );
			foreach ( $classes as $class ) {
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '(?![\w-])/', $css );
			}
		}
	}

	/** The rendered screens, WooCommerce's own price markup included, bring no other class or inline style. */
	public function test_rendered_in_person_screens_use_only_allowed_classes(): void {
		$product = $this->create_product( $this->seller );
		update_post_meta( $product->get_id(), EXTRACHILL_SHOP_IN_PERSON_PRODUCT_META, '1' );
		$order = $this->create_order( $product, 1, '0' );
		$order->update_meta_data( EXTRACHILL_SHOP_IN_PERSON_ORDER_META, 'yes' );
		$html  = extrachill_shop_in_person_page_html( extrachill_shop_in_person_page( $product->get_id() ), 'Sold out.' );
		$html .= extrachill_shop_merch_table_html( 'Lo-Fi', array_map( static fn( $item ) => array( 'image_url' => 'https://shop.example/merch.jpg' ) + $item, extrachill_shop_merch_table_products( $this->seller ) ) );
		$html .= extrachill_shop_in_person_confirmation_html( $order );
		$order->set_status( 'processing' );
		$order->set_date_paid( time() );
		$html .= extrachill_shop_in_person_confirmation_html( $order );

		$allowed = array_merge( self::THEME_CLASSES, self::SHOP_CLASSES );
		$used    = array_filter( $this->classes( $html ), static fn( $class ) => ! str_starts_with( $class, 'woocommerce-Price-' ) && 'amount' !== $class );
		$this->assertEqualsCanonicalizing( $allowed, $used );
		$this->assertStringNotContainsString( 'style="', $html );
	}
}

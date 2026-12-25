<?php
/**
 * WooCommerce buttons keep their own classes and take the theme's primary style.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class ButtonClassesTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	public function test_product_loop_keeps_woocommerce_classes_and_adds_the_primary_style(): void {
		$product = $this->create_product( null );
		$args    = apply_filters( 'woocommerce_loop_add_to_cart_args', array( 'class' => 'button add_to_cart_button' ), $product );
		$this->assertSame( 'button add_to_cart_button button-primary button-medium', $args['class'] );

		// The button WooCommerce renders for a real product.
		$GLOBALS['product'] = $product;
		try {
			$html = get_echo( 'woocommerce_template_loop_add_to_cart' );
		} finally {
			unset( $GLOBALS['product'] );
		}
		$this->assertMatchesRegularExpression( '/class="button [^"]*\badd_to_cart_button\b[^"]* button-primary button-medium"/', $html );
	}

	public function test_place_order_keeps_woocommerce_markup_and_adds_the_primary_style(): void {
		$html = apply_filters( 'woocommerce_order_button_html', '<button type="submit" class="button alt" id="place_order">Place order</button>' );
		$this->assertSame( '<button type="submit" class="button alt button-primary button-medium" id="place_order">Place order</button>', $html );

		// The button WooCommerce's own checkout template renders.
		$html = wc_get_template_html(
			'checkout/payment.php',
			array(
				'checkout'           => WC()->checkout(),
				'available_gateways' => array(),
				'order_button_text'  => 'Place order',
			)
		);
		$this->assertMatchesRegularExpression( '/<button type="submit" class="button alt button-primary button-medium[^"]*"[^>]* id="place_order"/', $html );
	}
}

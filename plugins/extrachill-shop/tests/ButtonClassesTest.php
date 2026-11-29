<?php
/**
 * WooCommerce button style contracts.
 *
 * @package ExtraChillShop
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/inc/core/filters/button-classes.php';

final class ButtonClassesTest extends TestCase {
	public function test_product_loop_keeps_woocommerce_classes_and_adds_the_primary_style(): void {
		$args = apply_filters( 'woocommerce_loop_add_to_cart_args', array( 'class' => 'button add_to_cart_button' ) );

		$this->assertSame( 'button add_to_cart_button button-primary button-medium', $args['class'] );
	}

	public function test_place_order_keeps_woocommerce_markup_and_adds_the_primary_style(): void {
		$html = apply_filters( 'woocommerce_order_button_html', '<button type="submit" class="button alt" id="place_order">Place order</button>' );

		$this->assertSame( '<button type="submit" class="button alt button-primary button-medium" id="place_order">Place order</button>', $html );
	}
}

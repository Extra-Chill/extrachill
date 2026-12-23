<?php
/**
 * Buy now: one product straight to Stripe hosted checkout (extrachill#2075),
 * on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class BuyNowCheckoutTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	/** A $10 shirt. */
	private int $shirt;

	/** A shirt in M ($12) and L ($14), and its variation IDs by size. */
	private int $sized;
	private array $sizes;

	/** A $10 shirt that ships free. */
	private int $free;

	public function set_up(): void {
		$this->set_up_shop();
		$this->shirt                       = $this->create_product( $this->seller )->get_id();
		list( $this->sized, $this->sizes ) = $this->create_sized_product( $this->seller, array( 'M' => '12', 'L' => '14' ) );
		$this->free                        = $this->create_product( $this->seller )->get_id();
		update_post_meta( $this->free, '_ships_free', '1' );
	}

	private function buy( array $input ) {
		return extrachill_shop_start_buy_now_checkout( $input );
	}

	private function orders(): array {
		return wc_get_orders( array( 'limit' => -1 ) );
	}

	private function created_order(): WC_Order {
		$orders = $this->orders();
		$this->assertCount( 1, $orders );
		return $orders[0];
	}

	/** The last Session created: its parameters and the account it was created on. */
	private function session_request(): array {
		$sessions = $this->stripe->created_sessions();
		return end( $sessions );
	}

	public function test_simple_product_gets_an_order_and_a_session_with_shipping(): void {
		$result = $this->buy(
			array(
				'product'    => $this->shirt,
				'quantity'   => 2,
				'email'      => 'buyer@example.com',
				'return_url' => 'https://extrachill.link/band',
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( array( 'checkout_url', 'session_id' ), array_keys( $result ) );
		$this->assertSame( $this->stripe->sessions[ $result['session_id'] ]['url'], $result['checkout_url'] );
		$order = $this->created_order();
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 'extrachill_buy_now', $order->get_created_via() );
		$this->assertSame( 'extrachill_stripe_checkout', $order->get_payment_method() );
		$this->assertSame( 'buyer@example.com', $order->get_billing_email() );
		$shipping = array_values( $order->get_items( 'shipping' ) );
		$this->assertCount( 1, $shipping );
		$this->assertSame( 'extrachill_artist_shipping', $shipping[0]->get_method_id() );
		$this->assertSame( 5.0, (float) $shipping[0]->get_total() );
		$this->assertSame( 25.0, (float) $order->get_total() );

		$request = $this->session_request();
		$data    = $request['params'];
		$this->assertSame( $this->account, $request['account'] );
		$this->assertSame( 2000, $data['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 500, $data['line_items'][1]['price_data']['unit_amount'] );
		// Commission on $20 plus the $5 shipping hold, as for a cart order.
		$this->assertSame( 700, $data['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( 500, (int) $order->get_meta( '_extrachill_shipping_hold_minor' ) );
		$this->assertSame( array( 'allowed_countries' => array( 'US' ) ), $data['shipping_address_collection'] );
		$this->assertSame( 'buyer@example.com', $data['customer_email'] );
		$this->assertSame( 'https://extrachill.link/band', $data['cancel_url'] );
		$this->assertSame( (string) $order->get_id(), $data['metadata']['order_id'] );
	}

	public function test_variable_product_without_a_size_fails_clearly(): void {
		$result = $this->buy( array( 'product' => $this->sized, 'quantity' => 1 ) );

		$this->assertWPError( $result );
		$this->assertSame( 'size_required', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->orders() );
		$this->assertSame( array(), $this->stripe->created_sessions() );
	}

	public function test_variable_product_buys_the_chosen_size(): void {
		$this->assertIsArray( $this->buy( array( 'product' => $this->sized, 'size' => 'L', 'quantity' => 1 ) ) );
		$order = $this->created_order();
		$line  = current( $order->get_items() );
		$this->assertSame( $this->sizes['L'], $line->get_variation_id() );
		$this->assertSame( $this->sized, $line->get_product_id() );
		$this->assertSame( 14.0, (float) $line->get_total() );

		$order->delete( true );
		$this->assertIsArray( $this->buy( array( 'product' => $this->sized, 'variation' => $this->sizes['M'] ) ) );
		$this->assertSame( $this->sizes['M'], current( $this->created_order()->get_items() )->get_variation_id() );
	}

	public function test_unknown_size_or_foreign_variation_is_refused(): void {
		$this->assertSame( 'size_not_available', $this->buy( array( 'product' => $this->sized, 'size' => 'xxl' ) )->get_error_code() );
		$this->assertSame( 'size_not_available', $this->buy( array( 'product' => $this->sized, 'variation' => $this->shirt ) )->get_error_code() );
		$this->assertSame( 'size_not_available', $this->buy( array( 'product' => $this->shirt, 'size' => 'm' ) )->get_error_code() );
		$this->assertSame( array(), $this->orders() );
	}

	public function test_free_shipping_product_gets_no_shipping_line(): void {
		$this->assertIsArray( $this->buy( array( 'product' => $this->free, 'quantity' => 1 ) ) );
		$order = $this->created_order();
		$this->assertSame( array(), $order->get_items( 'shipping' ) );
		$data = $this->session_request()['params'];
		$this->assertCount( 1, $data['line_items'] );
		$this->assertSame( '0', (string) $order->get_meta( '_extrachill_shipping_hold_minor' ) );
		// The address is still needed to ship it.
		$this->assertArrayHasKey( 'shipping_address_collection', $data );
		$this->assertArrayNotHasKey( 'customer_email', $data );
		$this->assertSame( wc_get_cart_url(), $data['cancel_url'] );
	}

	public function test_out_of_stock_and_unpublished_products_are_refused(): void {
		wc_update_product_stock_status( $this->shirt, 'outofstock' );
		$this->assertSame( 'out_of_stock', $this->buy( array( 'product' => $this->shirt ) )->get_error_code() );
		wp_update_post( array( 'ID' => $this->free, 'post_status' => 'draft' ) );
		$this->assertSame( 'product_not_found', $this->buy( array( 'product' => $this->free ) )->get_error_code() );
		$this->assertSame( 'product_not_found', $this->buy( array( 'product' => $this->sizes['M'] ) )->get_error_code() );
		$this->assertSame( array(), $this->orders() );
	}

	public function test_more_than_the_stock_is_refused(): void {
		$product = wc_get_product( $this->shirt );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 3 );
		$product->save();
		$this->assertSame( 'out_of_stock', $this->buy( array( 'product' => $this->shirt, 'quantity' => 4 ) )->get_error_code() );
		$this->assertSame( array(), $this->orders() );
	}

	public function test_invalid_input_is_refused(): void {
		$this->assertSame( 'invalid_quantity', $this->buy( array( 'product' => $this->shirt, 'quantity' => 11 ) )->get_error_code() );
		$this->assertSame( 'invalid_email', $this->buy( array( 'product' => $this->shirt, 'email' => 'nope' ) )->get_error_code() );
		foreach ( array( 'https://evil.example/band', 'javascript:alert(1)', '//evil.example', 'ftp://extrachill.link/x' ) as $url ) {
			$this->assertSame( 'invalid_return_url', $this->buy( array( 'product' => $this->shirt, 'return_url' => $url ) )->get_error_code(), $url );
		}
		$this->assertSame( array(), $this->orders() );
	}

	public function test_stripe_failure_deletes_the_unseen_order(): void {
		$this->stripe->failing = array( 'POST checkout/sessions' );
		$result                = $this->buy( array( 'product' => $this->shirt ) );
		$this->assertSame( 'merch_checkout_failed', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->orders() );
	}

	public function test_fulfilment_copies_the_collected_address_onto_the_order(): void {
		$paid = 0;
		add_action(
			'woocommerce_payment_complete',
			function () use ( &$paid ) {
				++$paid;
			}
		);
		$session = $this->paid_session(
			$this->buy( array( 'product' => $this->shirt ) )['session_id'],
			array(
				'customer_details' => array( 'email' => 'payer@example.com', 'name' => 'Pat Payer', 'phone' => '+15555550100' ),
				'shipping_details' => array(
					'name'    => 'Sam Q Shipper',
					'address' => array( 'line1' => '1 Main St', 'line2' => 'Apt 2', 'city' => 'Charleston', 'state' => 'SC', 'postal_code' => '29401', 'country' => 'US' ),
				),
			),
			'pi_buy_now'
		);

		$this->assertTrue( $this->stripe_event( 'checkout.session.completed', $session ) );

		$this->assertSame( 1, $paid );
		$order = $this->created_order();
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame(
			array( 'first_name' => 'Sam', 'last_name' => 'Q Shipper', 'address_1' => '1 Main St', 'address_2' => 'Apt 2', 'city' => 'Charleston', 'state' => 'SC', 'postcode' => '29401', 'country' => 'US' ),
			array_filter( $order->get_address( 'shipping' ) )
		);
		$this->assertSame( 'payer@example.com', $order->get_billing_email() );
		$this->assertSame( 'Pat', $order->get_billing_first_name() );
		$this->assertSame( 'Payer', $order->get_billing_last_name() );
		$this->assertSame( '+15555550100', $order->get_billing_phone() );
	}

	public function test_cart_orders_keep_the_woo_checkout_session_shape(): void {
		$this->start_checkout( $this->create_order( wc_get_product( $this->shirt ) ) );
		$data = $this->session_request()['params'];
		$this->assertArrayNotHasKey( 'shipping_address_collection', $data );
		$this->assertSame( wc_get_cart_url(), $data['cancel_url'] );
		$this->assertSame( 'buyer@example.com', $data['customer_email'] );
	}

	public function test_ships_free_rule_works_on_product_lists_and_orders(): void {
		$this->assertTrue( extrachill_shop_products_ship_free( array( $this->free ) ) );
		$this->assertFalse( extrachill_shop_products_ship_free( array( $this->free, $this->shirt ) ) );
		$this->assertFalse( extrachill_shop_products_ship_free( array() ) );
		$this->assertSame( 0.0, extrachill_shop_products_shipping_cost( array( $this->free ) ) );
		$this->assertSame( 5.0, extrachill_shop_products_shipping_cost( array( $this->shirt ) ) );
		$this->assertTrue( extrachill_shop_order_ships_free( $this->create_order( wc_get_product( $this->free ), 1, '0' ) ) );
		$this->assertFalse( extrachill_shop_order_ships_free( $this->create_order( wc_get_product( $this->shirt ), 1, '0' ) ) );
	}

	public function test_ability_is_public_hidden_from_rest_and_closed(): void {
		$ability = wp_get_ability( 'extrachill/start-merch-checkout' );
		$this->assertSame( 'extrachill-shop', $ability->get_category() );
		$this->assertFalse( $ability->get_meta_item( 'show_in_rest' ) );
		$schema = $ability->get_input_schema();
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( array( 'product' ), $schema['required'] );
		$this->assertSame( 10, $schema['properties']['quantity']['maximum'] );
		// Anyone may run it, and it starts the checkout.
		wp_set_current_user( 0 );
		$this->assertTrue( $ability->check_permissions( array( 'product' => $this->shirt ) ) );
		$result = $ability->execute( array( 'product' => $this->shirt ) );
		$this->assertIsArray( $result );
		$this->assertSame( array( $result['session_id'] ), array_keys( $this->created_order()->get_meta( '_extrachill_checkout_sessions' ) ) );
	}
}

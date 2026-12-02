<?php
/**
 * Buy now: one product straight to Stripe hosted checkout (extrachill#2075).
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles and WordPress/WooCommerce stubs.
require_once __DIR__ . '/MerchCheckoutTest.php';
require_once __DIR__ . '/SellerOrderNotificationsTest.php';
require_once __DIR__ . '/fixtures/ticket-wc-orders.php';
if ( ! function_exists( 'extrachill_shop_get_flat_rate_per_artist' ) ) {
	// Mirrors inc/shipping/shipping-settings.php, whose Shippo helpers other suites stub.
	function extrachill_shop_get_flat_rate_per_artist() { return 5.00; }
}
if ( ! function_exists( 'ec_get_allowed_redirect_hosts' ) ) {
	// Mirrors extrachill-network's network host list.
	function ec_get_allowed_redirect_hosts() { return array( 'extrachill.com', 'shop.extrachill.com', 'extrachill.link' ); }
}
require_once dirname( __DIR__ ) . '/inc/shipping/checkout-shipping.php';
require_once dirname( __DIR__ ) . '/inc/stripe/buy-now.php';
require_once dirname( __DIR__ ) . '/inc/abilities/merch-checkout.php';

if ( ! class_exists( 'WC_Order_Item_Shipping' ) ) {
	class WC_Order_Item_Shipping {
		public $method_title = '', $method_id = '', $total = 0.0;
		public function set_method_title( $title ) { $this->method_title = $title; }
		public function set_method_id( $id ) { $this->method_id = $id; }
		public function set_total( $total ) { $this->total = (float) $total; }
		public function get_total() { return $this->total; }
		public function get_type() { return 'shipping'; }
	}
}

/** A product, variation or variable product as Buy now reads it. */
final class BuyNowTestProduct {
	public function __construct(
		public int $id,
		public string $type = 'simple',
		public float $price = 10.0,
		public int $parent = 0,
		public array $children = array(),
		public bool $in_stock = true,
		public string $status = 'publish',
		public bool $physical = true
	) {}
	public function get_id() { return $this->id; }
	public function get_parent_id() { return $this->parent; }
	public function get_status() { return $this->status; }
	public function is_type( $type ) { return in_array( $this->type, (array) $type, true ); }
	public function get_children() { return $this->children; }
	public function is_purchasable() { return 'variable' !== $this->type && $this->price > 0; }
	public function is_in_stock() { return $this->in_stock; }
	public function has_enough_stock( $quantity ) { return $this->in_stock; }
	public function needs_shipping() { return $this->physical; }
	public function get_price() { return $this->price; }
	public function get_name() { return 'Product ' . $this->id; }
}

/** An order line for a product, reporting its parent like WooCommerce does. */
final class BuyNowTestLineItem {
	public function __construct( public BuyNowTestProduct $product, public int $quantity ) {}
	public function get_product_id() { return $this->product->get_parent_id() ?: $this->product->get_id(); }
	public function get_variation_id() { return $this->product->get_parent_id() ? $this->product->get_id() : 0; }
	public function get_total() { return $this->product->get_price() * $this->quantity; }
	public function get_total_tax() { return 0; }
	public function get_quantity() { return $this->quantity; }
	public function get_name() { return $this->product->get_name(); }
	public function get_type() { return 'line_item'; }
}

/** A WooCommerce product order as Buy now and merch checkout use it. */
final class BuyNowTestOrder {
	use WooRefundTracking;
	public $meta = array(), $items = array(), $address = array(), $total = 0.0, $status = 'pending';
	public $payment_method = '', $paid = 0, $deleted = false, $notes = array();
	public function __construct( public int $id, public array $args = array() ) {}
	public function get_id() { return $this->id; }
	public function get_order_number() { return (string) $this->id; }
	public function add_product( $product, $quantity ) { $this->items[] = new BuyNowTestLineItem( $product, $quantity ); }
	public function add_item( $item ) { $this->items[] = $item; }
	public function get_items( $type = 'line_item' ) {
		return array_values( array_filter( $this->items, static fn( $item ) => in_array( $item->get_type(), (array) $type, true ) ) );
	}
	public function calculate_totals( $and_taxes = true ) {
		$this->total = array_sum( array_map( static fn( $item ) => $item->get_total(), $this->items ) );
		return $this->total;
	}
	public function get_total() { return $this->total; }
	public function get_shipping_total() { return array_sum( array_map( static fn( $item ) => $item->get_total(), $this->get_items( 'shipping' ) ) ); }
	public function get_shipping_tax() { return 0; }
	public function get_currency() { return 'USD'; }
	public function get_checkout_order_received_url() { return 'https://shop.extrachill.com/checkout/order-received/' . $this->id . '/?key=secret'; }
	public function set_payment_method( $method ) { $this->payment_method = $method; }
	public function set_payment_method_title( $title ) {}
	public function get_payment_method() { return $this->payment_method; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function save() { return $this->id; }
	public function delete( $force = false ) { $this->deleted = true; unset( $GLOBALS['test_orders'][ $this->id ] ); return true; }
	public function is_paid() { return $this->paid > 0; }
	public function payment_complete( $intent = '' ) { ++$this->paid; $this->status = 'processing'; return true; }
	public function has_status( $statuses ) { return in_array( $this->status, (array) $statuses, true ); }
	public function get_status() { return $this->status; }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public function update_status( $status, $note = '' ) { $this->status = $status; if ( '' !== $note ) { $this->notes[] = $note; } return true; }
	public function get_address( $type = 'billing' ) { return $this->address[ $type ] ?? array(); }
	public function __call( $name, $arguments ) {
		if ( preg_match( '/^(set|get)_(billing|shipping)_(\w+)$/', $name, $match ) ) {
			if ( 'set' === $match[1] ) {
				$this->address[ $match[2] ][ $match[3] ] = $arguments[0];
				return null;
			}
			return $this->address[ $match[2] ][ $match[3] ] ?? '';
		}
		throw new BadMethodCallException( $name );
	}
}

final class BuyNowCheckoutTest extends \PHPUnit\Framework\TestCase {
	private const SELLER = array( 'type' => 'venue', 'id' => 9911 );

	protected function setUp(): void {
		$GLOBALS['test_options']             = array();
		$GLOBALS['test_post_meta']           = array();
		$GLOBALS['test_orders']              = array();
		$GLOBALS['stripe_session_ids']       = array();
		$GLOBALS['stripe_session_status']    = array();
		$GLOBALS['stripe_sessions_created']  = array();
		$GLOBALS['ticket_session_request']   = null;
		$GLOBALS['test_session_create_fail'] = false;
		$GLOBALS['test_owner_callback']      = static fn() => array( 'type' => 'venue', 'id' => 9911, 'name' => 'Venue' );
		$GLOBALS['test_wc_order_factory']    = static fn( $id, $args ) => new BuyNowTestOrder( $id, $args );
		$GLOBALS['test_wc_products']         = array(
			10 => new BuyNowTestProduct( 10 ),
			20 => new BuyNowTestProduct( 20, 'variable', 0.0, 0, array( 21, 22 ) ),
			21 => new BuyNowTestProduct( 21, 'variation', 12.0, 20 ),
			22 => new BuyNowTestProduct( 22, 'variation', 14.0, 20 ),
			30 => new BuyNowTestProduct( 30 ),
		);
		foreach ( array( 10, 20, 30 ) as $product ) {
			extrachill_shop_set_product_seller( $product, self::SELLER );
		}
		update_post_meta( 21, 'attribute_pa_size', 'm' );
		update_post_meta( 22, 'attribute_pa_size', 'l' );
		update_post_meta( 30, '_ships_free', '1' );
		extrachill_shop_set_seller_stripe_account_record( self::SELLER, array( 'account_id' => 'acct_merch', 'status' => 'active', 'status_synced_at' => '2026-11-01T00:00:00+00:00' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['test_wc_order_factory'], $GLOBALS['test_wc_products'] );
	}

	private function created_order(): BuyNowTestOrder {
		$orders = array_filter( $GLOBALS['test_orders'], static fn( $order ) => $order instanceof BuyNowTestOrder );
		$this->assertCount( 1, $orders );
		return reset( $orders );
	}

	public function test_simple_product_gets_an_order_and_a_session_with_shipping(): void {
		$result = extrachill_shop_start_buy_now_checkout( array(
			'product'    => 10,
			'quantity'   => 2,
			'email'      => 'buyer@example.com',
			'return_url' => 'https://extrachill.link/band',
		) );

		$this->assertSame( array( 'checkout_url' => 'https://checkout.stripe.com/test', 'session_id' => 'cs_ticket' ), $result );
		$order = $this->created_order();
		$this->assertSame( 'extrachill_buy_now', $order->args['created_via'] );
		$this->assertSame( 'extrachill_stripe_checkout', $order->get_payment_method() );
		$this->assertSame( 'buyer@example.com', $order->get_billing_email() );
		$shipping = $order->get_items( 'shipping' );
		$this->assertCount( 1, $shipping );
		$this->assertSame( 'extrachill_artist_shipping', $shipping[0]->method_id );
		$this->assertSame( 5.0, $shipping[0]->get_total() );
		$this->assertSame( 25.0, $order->get_total() );

		list( $data, $options ) = $GLOBALS['ticket_session_request'];
		$this->assertSame( 'acct_merch', $options['stripe_account'] );
		$this->assertSame( 2000, $data['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 500, $data['line_items'][1]['price_data']['unit_amount'] );
		// Commission on $20 plus the $5 shipping hold, as for a cart order.
		$this->assertSame( 700, $data['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( 500, $order->meta['_extrachill_shipping_hold_minor'] );
		$this->assertSame( array( 'allowed_countries' => array( 'US' ) ), $data['shipping_address_collection'] );
		$this->assertSame( 'buyer@example.com', $data['customer_email'] );
		$this->assertSame( 'https://extrachill.link/band', $data['cancel_url'] );
		$this->assertSame( (string) $order->get_id(), $data['metadata']['order_id'] );
	}

	public function test_variable_product_without_a_size_fails_clearly(): void {
		$result = extrachill_shop_start_buy_now_checkout( array( 'product' => 20, 'quantity' => 1 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'size_required', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $GLOBALS['test_orders'] );
		$this->assertNull( $GLOBALS['ticket_session_request'] );
	}

	public function test_variable_product_buys_the_chosen_size(): void {
		$this->assertIsArray( extrachill_shop_start_buy_now_checkout( array( 'product' => 20, 'size' => 'L', 'quantity' => 1 ) ) );
		$line = $this->created_order()->get_items()[0];
		$this->assertSame( 22, $line->get_variation_id() );
		$this->assertSame( 20, $line->get_product_id() );

		$GLOBALS['test_orders'] = array();
		$this->assertIsArray( extrachill_shop_start_buy_now_checkout( array( 'product' => 20, 'variation' => 21 ) ) );
		$this->assertSame( 21, $this->created_order()->get_items()[0]->get_variation_id() );
	}

	public function test_unknown_size_or_foreign_variation_is_refused(): void {
		$this->assertSame( 'size_not_available', extrachill_shop_start_buy_now_checkout( array( 'product' => 20, 'size' => 'xxl' ) )->get_error_code() );
		$this->assertSame( 'size_not_available', extrachill_shop_start_buy_now_checkout( array( 'product' => 20, 'variation' => 10 ) )->get_error_code() );
		$this->assertSame( 'size_not_available', extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'size' => 'm' ) )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['test_orders'] );
	}

	public function test_free_shipping_product_gets_no_shipping_line(): void {
		$this->assertIsArray( extrachill_shop_start_buy_now_checkout( array( 'product' => 30, 'quantity' => 1 ) ) );
		$order = $this->created_order();
		$this->assertSame( array(), $order->get_items( 'shipping' ) );
		list( $data ) = $GLOBALS['ticket_session_request'];
		$this->assertCount( 1, $data['line_items'] );
		$this->assertSame( 0, $order->meta['_extrachill_shipping_hold_minor'] );
		// The address is still needed to ship it.
		$this->assertArrayHasKey( 'shipping_address_collection', $data );
		$this->assertArrayNotHasKey( 'customer_email', $data );
		$this->assertSame( 'https://shop.example/cart', $data['cancel_url'] );
	}

	public function test_out_of_stock_and_unpublished_products_are_refused(): void {
		$GLOBALS['test_wc_products'][10]->in_stock = false;
		$this->assertSame( 'out_of_stock', extrachill_shop_start_buy_now_checkout( array( 'product' => 10 ) )->get_error_code() );
		$GLOBALS['test_wc_products'][30]->status = 'draft';
		$this->assertSame( 'product_not_found', extrachill_shop_start_buy_now_checkout( array( 'product' => 30 ) )->get_error_code() );
		$this->assertSame( 'product_not_found', extrachill_shop_start_buy_now_checkout( array( 'product' => 21 ) )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['test_orders'] );
	}

	public function test_invalid_input_is_refused(): void {
		$this->assertSame( 'invalid_quantity', extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'quantity' => 11 ) )->get_error_code() );
		$this->assertSame( 'invalid_email', extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'email' => 'nope' ) )->get_error_code() );
		foreach ( array( 'https://evil.example/band', 'javascript:alert(1)', '//evil.example', 'ftp://extrachill.link/x' ) as $url ) {
			$this->assertSame( 'invalid_return_url', extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'return_url' => $url ) )->get_error_code(), $url );
		}
		$this->assertSame( array(), $GLOBALS['test_orders'] );
	}

	public function test_stripe_failure_deletes_the_unseen_order(): void {
		$GLOBALS['test_session_create_fail'] = true;
		$result = extrachill_shop_start_buy_now_checkout( array( 'product' => 10 ) );
		$this->assertSame( 'merch_checkout_failed', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
		$this->assertSame( array(), $GLOBALS['test_orders'] );
	}

	public function test_fulfilment_copies_the_collected_address_onto_the_order(): void {
		extrachill_shop_start_buy_now_checkout( array( 'product' => 10 ) );
		$order   = $this->created_order();
		$session = (object) array(
			'id'               => 'cs_ticket',
			'payment_status'   => 'paid',
			'payment_intent'   => 'pi_buy_now',
			'metadata'         => (object) array( 'kind' => 'extrachill_merch', 'order_id' => (string) $order->get_id() ),
			'customer_details' => (object) array( 'email' => 'payer@example.com', 'name' => 'Pat Payer', 'phone' => '+15555550100' ),
			'shipping_details' => (object) array(
				'name'    => 'Sam Q Shipper',
				'address' => (object) array( 'line1' => '1 Main St', 'line2' => 'Apt 2', 'city' => 'Charleston', 'state' => 'SC', 'postal_code' => '29401', 'country' => 'US' ),
			),
		);

		$this->assertTrue( extrachill_shop_fulfil_merch_session( $session, 'acct_merch' ) );

		$this->assertSame( 1, $order->paid );
		$this->assertSame(
			array( 'first_name' => 'Sam', 'last_name' => 'Q Shipper', 'address_1' => '1 Main St', 'address_2' => 'Apt 2', 'city' => 'Charleston', 'state' => 'SC', 'postcode' => '29401', 'country' => 'US' ),
			$order->address['shipping']
		);
		$this->assertSame( 'payer@example.com', $order->get_billing_email() );
		$this->assertSame( 'Pat', $order->get_billing_first_name() );
		$this->assertSame( 'Payer', $order->get_billing_last_name() );
		$this->assertSame( '+15555550100', $order->get_billing_phone() );
	}

	public function test_cart_orders_keep_the_woo_checkout_session_shape(): void {
		extrachill_shop_set_product_seller( 10, self::SELLER );
		extrachill_shop_start_merch_checkout( new MerchCheckoutOrder() );
		list( $data ) = $GLOBALS['ticket_session_request'];
		$this->assertArrayNotHasKey( 'shipping_address_collection', $data );
		$this->assertSame( 'https://shop.example/cart', $data['cancel_url'] );
		$this->assertSame( 'buyer@example.com', $data['customer_email'] );
	}

	public function test_ships_free_rule_works_on_product_lists_and_orders(): void {
		$this->assertTrue( extrachill_shop_products_ship_free( array( 30 ) ) );
		$this->assertFalse( extrachill_shop_products_ship_free( array( 30, 10 ) ) );
		$this->assertFalse( extrachill_shop_products_ship_free( array() ) );
		$this->assertSame( 0.0, extrachill_shop_products_shipping_cost( array( 30 ) ) );
		$this->assertSame( 5.0, extrachill_shop_products_shipping_cost( array( 10 ) ) );
		$order = new BuyNowTestOrder( 1 );
		$order->add_product( $GLOBALS['test_wc_products'][30], 1 );
		$this->assertTrue( extrachill_shop_order_ships_free( $order ) );
	}

	public function test_ability_is_public_hidden_from_rest_and_closed(): void {
		$GLOBALS['test_abilities'] = array();
		extrachill_shop_register_merch_checkout_ability();
		$ability = $GLOBALS['test_abilities']['extrachill/start-merch-checkout'];
		$this->assertSame( 'extrachill-shop', $ability['category'] );
		$this->assertSame( '__return_true', $ability['permission_callback'] );
		$this->assertSame( 'extrachill_shop_start_buy_now_checkout', $ability['execute_callback'] );
		$this->assertFalse( $ability['meta']['show_in_rest'] );
		$this->assertFalse( $ability['input_schema']['additionalProperties'] );
		$this->assertSame( array( 'product' ), $ability['input_schema']['required'] );
		$this->assertSame( 10, $ability['input_schema']['properties']['quantity']['maximum'] );
	}
}

<?php
/**
 * A one-line merch order for the tests that still run without WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles.
require_once __DIR__ . '/woo-refunds.php';
require_once dirname( __DIR__, 2 ) . '/inc/stripe/checkout-handler.php';

function wc_get_cart_url() { return 'https://shop.example/cart'; }

final class MerchCheckoutItem {
	public function get_product_id() { return 10; }
	public function get_total() { return 20; }
	public function get_total_tax() { return 0; }
	public function get_quantity() { return 2; }
	public function get_name() { return 'Shirt'; }
}
final class MerchCheckoutOrder {
	use WooRefundTracking;
	public $meta = array();
	public $paid = 0;
	public function get_id() { return 123; }
	public function get_items() { return array( new MerchCheckoutItem() ); }
	public function get_total() { return 25; }
	public $shipping = 5.0;
	public function get_shipping_total() { return $this->shipping; }
	public function get_shipping_tax() { return 0; }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public function get_currency() { return 'USD'; }
	public function get_billing_email() { return 'buyer@example.com'; }
	public function get_checkout_order_received_url() { return 'https://shop.example/received?key=secret'; }
	public $status = 'pending';
	public $notes  = array();
	public function get_payment_method() { return 'extrachill_stripe_checkout'; }
	public function get_order_number() { return (string) $this->get_id(); }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save() {}
	public function is_paid() { return $this->paid > 0; }
	public function payment_complete( $intent ) { ++$this->paid; $this->status = 'processing'; }
	public function has_status( $statuses ) { return in_array( $this->status, (array) $statuses, true ); }
	public function update_status( $status, $note = '' ) { $this->status = $status; $this->notes[] = $note; }
	public function get_status() { return $this->status; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
}

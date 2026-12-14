<?php
/** Focused merch wallet and hosted parity tests. */
// phpcs:disable -- Test doubles.

require_once __DIR__ . '/MerchProcessingFeeTest.php';

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {}
}

final class WalletCheckoutOrder extends WC_Order {
	public $meta = array( '_extrachill_wallet_order' => 'yes' );
	public $completions = 0;
	public function get_id() { return 456; }
	public function get_currency() { return 'USD'; }
	public function get_total() { return 30; }
	public function get_items() { return array( new MerchProcessingItem( 25 ) ); }
	public function get_shipping_total() { return 5; }
	public function get_shipping_tax() { return 0; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save() {}
	public function is_paid() { return $this->completions > 0; }
	public function get_date_paid( $context = 'view' ) { return $this->completions ? '2026-12-14' : null; }
	public function has_status( $status ) { return false; }
	public function payment_complete( $intent ) { ++$this->completions; return true; }
}

final class WalletCheckoutTest extends \PHPUnit\Framework\TestCase {
	private $original_db;

	protected function setUp(): void {
		$this->original_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_3_';
			public $acquired = 0;
			public $released = 0;
			public function prepare( $query, $key ) { return sprintf( $query, $key ); }
			public function get_var( $query ) { ++$this->acquired; return 1; }
			public function query( $query ) { ++$this->released; }
		};
		$GLOBALS['test_options'] = $GLOBALS['test_site_options'] = $GLOBALS['test_blog_options'] = $GLOBALS['test_post_meta'] = array();
		$GLOBALS['test_owner_callback'] = static fn() => array( 'type' => 'venue', 'id' => 9911, 'name' => 'Venue' );
		$seller = array( 'type' => 'venue', 'id' => 9911 );
		extrachill_shop_set_product_seller( 10, $seller );
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_merch', 'status' => 'active', 'status_synced_at' => '2026-11-01', 'fee_payer' => 'application_express' ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_db;
		unset( $GLOBALS['wallet_intent_request'] );
	}

	public function test_shared_charge_matches_hosted_checkout_fee_and_meta(): void {
		$order = new MerchProcessingOrder( 25, 5 );
		$charge = extrachill_shop_prepare_merch_charge( $order );
		$this->assertSame( array(), $order->meta );
		$this->assertSame( 3000, $charge['total_minor'] );
		$this->assertSame( 867, $charge['fee'] );
		$this->assertSame(
			array(
				'_extrachill_stripe_account' => 'acct_merch',
				'_extrachill_seller' => 'venue:9911',
				'_extrachill_application_fee' => 867,
				EXTRACHILL_SHOP_SHIPPING_HOLD_META => 500,
				EXTRACHILL_SHOP_PROCESSING_FEE_META => 117,
				'_extrachill_processing_payer' => 'platform',
			),
			$charge['order_meta']
		);
		$this->assertFalse( is_wp_error( extrachill_shop_start_merch_checkout( $order ) ) );
		$this->assertSame( 867, $GLOBALS['ticket_session_request'][0]['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( $charge['order_meta'], array_intersect_key( $order->meta, $charge['order_meta'] ) );
	}

	public function test_wallet_intent_uses_connected_account_and_rejects_stale_quote(): void {
		$order = new WalletCheckoutOrder();
		$this->assertTrue( is_wp_error( extrachill_shop_create_wallet_intent( $order, array( 'account' => 'acct_merch', 'amount' => 2900 ), array() ) ) );
		$this->assertArrayNotHasKey( 'wallet_intent_request', $GLOBALS );
		$shipping = array( 'name' => 'Buyer', 'address' => array( 'line1' => '1 Main St', 'country' => 'US' ) );
		$intent = extrachill_shop_create_wallet_intent( $order, array( 'account' => 'acct_merch', 'amount' => 3000 ), $shipping );
		$this->assertSame( 'pi_wallet_secret_test', $intent->client_secret );
		list( $params, $options ) = $GLOBALS['wallet_intent_request'];
		$this->assertSame( 'acct_merch', $options['stripe_account'] );
		$this->assertSame( 867, $params['application_fee_amount'] );
		$this->assertSame( 3000, $params['amount'] );
		$this->assertSame( $shipping, $params['shipping'] );
		$this->assertSame( array( 'kind' => 'extrachill_merch_wallet', 'order_id' => '456' ), $params['metadata'] );
		$this->assertSame( 'pi_wallet', $order->meta['_extrachill_payment_intent'] );
		$this->assertSame( 500, $order->meta[ EXTRACHILL_SHOP_SHIPPING_HOLD_META ] );
		$this->assertSame( 117, $order->meta[ EXTRACHILL_SHOP_PROCESSING_FEE_META ] );
		$this->assertTrue( is_wp_error( extrachill_shop_start_merch_checkout( $order ) ) );
	}

	public function test_succeeded_event_is_bound_to_its_intent_and_fulfils_once(): void {
		$order = new WalletCheckoutOrder();
		$order->meta['_extrachill_stripe_account'] = 'acct_merch';
		$order->meta['_extrachill_payment_intent'] = 'pi_wallet';
		$GLOBALS['test_orders'] = array( 456 => $order );
		$intent = (object) array(
			'id' => 'pi_wrong',
			'amount_received' => 3000,
			'currency' => 'usd',
			'status' => 'succeeded',
			'metadata' => (object) array( 'kind' => EXTRACHILL_SHOP_WALLET_KIND, 'order_id' => '456' ),
		);
		$event = (object) array( 'type' => 'payment_intent.succeeded', 'account' => 'acct_merch', 'data' => (object) array( 'object' => $intent ) );
		$this->assertTrue( is_wp_error( extrachill_shop_route_webhook_event( $event ) ) );
		$intent->id = 'pi_wallet';
		$event->account = 'acct_wrong';
		$this->assertTrue( is_wp_error( extrachill_shop_route_webhook_event( $event ) ) );
		$this->assertSame( 0, $order->completions );
		$event->account = 'acct_merch';
		$this->assertTrue( extrachill_shop_route_webhook_event( $event ) );
		$this->assertTrue( extrachill_shop_route_webhook_event( $event ) );
		$this->assertSame( 1, $order->completions );
		$this->assertSame( 4, $GLOBALS['wpdb']->acquired );
		$this->assertSame( 4, $GLOBALS['wpdb']->released );
	}
}

<?php
/**
 * Direct-charge merch checkout and refunds, on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class MerchCheckoutTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	/** Two $10 shirts and $5 shipping. */
	private function order( bool $platform = false ): WC_Order {
		return $this->create_order( $this->create_product( $platform ? null : $this->seller ) );
	}

	/** A paid $25 order whose charge carries the $7 application fee. */
	private function paid_order( bool $platform = false ): WC_Order {
		$order = $this->pay( $this->order( $platform ), 'pi_merch' );
		if ( ! $platform ) {
			$this->stripe->fee = array( 'id' => 'fee_merch', 'amount' => 700, 'amount_refunded' => 0 );
		}
		return $order;
	}

	private function remaining( WC_Order $order ): float {
		return round( (float) $this->reload( $order )->get_remaining_refund_amount(), 2 );
	}

	public function test_gateway_registers_and_redirects_to_stripe(): void {
		$gateway = WC()->payment_gateways()->payment_gateways()['extrachill_stripe_checkout'] ?? null;
		$this->assertInstanceOf( ExtraChill_Merch_Gateway::class, $gateway );
		$this->assertSame(
			array(
				'result'   => 'success',
				'redirect' => 'https://checkout.stripe.com/c/pay/cs_test_1',
			),
			$gateway->process_payment( $this->order()->get_id() )
		);
		$this->assertTrue( $gateway->supports( 'refunds' ) );
	}

	public function test_direct_charge_session(): void {
		$order = $this->order();
		$this->start_checkout( $order );
		$request = $this->stripe->created_sessions()[0];
		$data    = $request['params'];
		$this->assertSame( $this->account, $request['account'] );
		// 10% of the $20 items plus the $5 shipping, which pays for the label.
		$this->assertSame( 700, $data['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( '500', $this->reload( $order )->get_meta( '_extrachill_shipping_hold_minor' ) );
		$this->assertSame(
			array(
				'kind'     => 'extrachill_merch',
				'order_id' => (string) $order->get_id(),
			),
			$data['metadata']
		);
		$this->assertSame( 2000, $data['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 500, $data['line_items'][1]['price_data']['unit_amount'] );
		$this->assertArrayNotHasKey( 'transfer_data', $data['payment_intent_data'] );
		$this->assertArrayNotHasKey( 'automatic_tax', $data );
	}

	public function test_full_refund_succeeds_after_woocommerce_saves_the_refund(): void {
		$order = $this->paid_order();
		$this->assertNotWPError( $this->refund( $order, 25, 'Return' ) );
		$this->assertSame( 0.0, $this->remaining( $order ) );
		$refunds = $this->stripe->sent_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( 'pi_merch', $refunds[0]['params']['payment_intent'] );
		$this->assertSame( 2500, $refunds[0]['params']['amount'] );
		$this->assertSame( 'false', (string) wp_json_encode( filter_var( $refunds[0]['params']['refund_application_fee'], FILTER_VALIDATE_BOOLEAN ) ) );
		$this->assertSame( $this->account, $refunds[0]['account'] );
		$this->assertSame( 'Return', $refunds[0]['params']['metadata']['reason'] );
		// Nothing was labelled, so the whole fee goes back to the seller.
		$this->assertSame( array( 700 ), $this->stripe->fee_refunds() );
	}

	public function test_partial_refunds_succeed_and_over_refund_is_rejected_by_woocommerce(): void {
		$order = $this->paid_order();
		foreach ( array( 10, 10 ) as $amount ) {
			$this->assertNotWPError( $this->refund( $order, $amount ) );
		}
		$this->assertSame( 5.0, $this->remaining( $order ) );
		$over = $this->refund( $order, 6 );
		$this->assertWPError( $over );
		$this->assertSame( 'Invalid refund amount.', $over->get_error_message() );
		$this->assertCount( 2, $this->stripe->sent_refunds() );
		$this->assertNotWPError( $this->refund( $order, 5 ) );
		$this->assertSame( 0.0, $this->remaining( $order ) );
		$refunds = $this->stripe->sent_refunds();
		$this->assertSame( array( 1000, 1000, 500 ), array_map( static fn( $refund ) => $refund['params']['amount'], $refunds ) );
		// Two equal partial refunds are distinct Stripe refunds, not an idempotent replay.
		$this->assertCount( 3, array_unique( array_column( $refunds, 'key' ) ) );
		foreach ( $refunds as $refund ) {
			$this->assertFalse( filter_var( $refund['params']['refund_application_fee'], FILTER_VALIDATE_BOOLEAN ) );
			$this->assertSame( $this->account, $refund['account'] );
		}
	}

	public function test_platform_product_refund_uses_platform_account(): void {
		$order = $this->paid_order( true );
		$this->assertSame( '', $order->get_meta( '_extrachill_stripe_account' ) );
		$this->assertNotWPError( $this->refund( $order, 25 ) );
		$refund = $this->stripe->sent_refunds()[0];
		$this->assertSame( 2500, $refund['params']['amount'] );
		$this->assertSame( '', $refund['account'] );
		$this->assertArrayNotHasKey( 'refund_application_fee', $refund['params'] );
	}

	public function test_failed_stripe_refund_rolls_back_and_retry_uses_a_new_key(): void {
		$order                 = $this->paid_order();
		$this->stripe->failing = array( 'POST refunds' );
		$this->assertWPError( $this->refund( $order, 25 ) );
		$this->assertSame( 25.0, $this->remaining( $order ) );
		$this->assertSame( array(), $this->reload( $order )->get_refunds() );
		$this->assertSame( '1', $this->reload( $order )->get_meta( EXTRACHILL_SHOP_REFUND_ATTEMPTS_META ), 'The failed attempt is counted.' );
		$this->stripe->failing = array();
		$this->assertNotWPError( $this->refund( $order, 25 ) );
		// Stripe would replay a refused request under its old key; the retry gets its own.
		$key = 'ec-merch-refund-' . $order->get_id() . '-2500-2500-';
		$this->assertSame( array( $key . '1', $key . '2' ), array_column( $this->stripe->sent_refunds(), 'key' ) );
	}

	public function test_refund_without_payment_intent_is_refused(): void {
		$this->assertSame( 'refund_unavailable', extrachill_shop_refund_merch_payment( $this->order(), 10 )->get_error_code() );
	}

	public function test_platform_session_has_no_account_or_fee(): void {
		$this->start_checkout( $this->order( true ) );
		$request = $this->stripe->created_sessions()[0];
		$this->assertSame( '', $request['account'] );
		$this->assertArrayNotHasKey( 'application_fee_amount', $request['params']['payment_intent_data'] );
	}

	public function test_unready_seller_is_refused(): void {
		extrachill_shop_update_stripe_account_by_id( $this->account, 'restricted', true );
		$this->assertSame( 'seller_payments_unavailable', extrachill_shop_start_merch_checkout( $this->order() )->get_error_code() );
	}

	/** @dataProvider platform_or_seller */
	public function test_webhook_is_account_bound_and_idempotent_on_both_endpoints( bool $platform ): void {
		$paid = 0;
		add_action(
			'woocommerce_payment_complete',
			static function () use ( &$paid ) {
				++$paid;
			}
		);
		$order   = $this->order( $platform );
		$account = $platform ? '' : $this->account;
		$session = $this->paid_session( $this->start_checkout( $order ), array(), 'pi_merch' );
		$this->assertWPError( extrachill_shop_fulfil_merch_session( \Stripe\Checkout\Session::constructFrom( $session ), 'acct_wrong' ) );
		$this->assertSame( 0, $paid );
		$this->assertTrue( $this->stripe_event( 'checkout.session.completed', $session, $account ) );
		$this->assertTrue( $this->stripe_event( 'checkout.session.completed', $session, $account ) );
		$this->assertSame( 1, $paid );
		$order = $this->reload( $order );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'pi_merch', $order->get_meta( '_extrachill_payment_intent' ) );
	}

	public static function platform_or_seller(): array {
		return array(
			'seller account'   => array( false ),
			'platform account' => array( true ),
		);
	}
}

<?php
/**
 * Merch sellers pay card processing (#1563), on real WordPress and WooCommerce.
 *
 * When Extra Chill pays processing on a seller's direct charges (Express,
 * `controller.fees.payer = application*`), the merch application fee is the
 * commission plus the processing estimate on the whole charge, plus the
 * shipping hold. When the account pays, or the payer is unknown, it is the
 * commission plus the hold. Refunds keep the processing part.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class MerchProcessingFeeTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	public function set_up(): void {
		$this->set_up_shop();
		$this->payer( 'application_express' );
	}

	private function payer( string $payer ): void {
		$this->connect_seller( $this->seller, $this->account, array( 'fee_payer' => $payer ) );
	}

	/** One item plus shipping, in dollars. */
	private function order( string $items = '25', string $shipping = '5' ): WC_Order {
		return $this->create_order( $this->create_product( $this->seller, $items ), 1, $shipping );
	}

	private function charged_fee(): int {
		$sessions = $this->stripe->created_sessions();
		return end( $sessions )['params']['payment_intent_data']['application_fee_amount'];
	}

	/**
	 * Worked orders at the shipped defaults (10%, 2.9% + 30c).
	 *
	 * [ items, shipping, payer, commission, processing, application fee ]
	 */
	public static function worked_orders(): array {
		return array(
			// $30 charge: 2.9% = 87c, + 30c = $1.17.
			'$25 + $5, platform pays' => array( 2500, 500, 'application_express', 250, 117, 867 ),
			'$25 + $5, account pays'  => array( 2500, 500, 'account', 250, 0, 750 ),
			// $15 charge: 2.9% = 43.5c, rounded up to 44c, + 30c = 74c.
			'$10 + $5, platform pays' => array( 1000, 500, 'application_express', 100, 74, 674 ),
			'$10 + $5, account pays'  => array( 1000, 500, 'account', 100, 0, 600 ),
			// $3 charge: 2.9% = 8.7c, rounded up to 9c, + 30c = 39c.
			'$3 free shipping, platform pays' => array( 300, 0, 'application', 30, 39, 69 ),
			'$3 free shipping, account pays'  => array( 300, 0, 'account', 30, 0, 30 ),
		);
	}

	/** @dataProvider worked_orders */
	public function test_worked_orders( int $items, int $shipping, string $payer, int $commission, int $processing, int $fee ): void {
		$total = $items + $shipping;
		$parts = extrachill_commerce_merch_fee( $items, $total, $this->seller, $payer, $shipping );
		$this->assertSame( array( $commission, $processing, $shipping, $fee ), array( $parts['commission'], $parts['processing'], $parts['shipping_hold'], $parts['application_fee'] ) );

		// Real processing at 2.9% + 30c, rounded to the nearest cent.
		$real = (int) round( $total * 0.029 ) + 30;
		if ( 'account' === $payer ) {
			// The processor takes processing from the seller: charged once, not twice.
			$seller_items = $total - $fee - $real;
			$extra_chill  = $fee - $shipping;
		} else {
			// The processor takes processing from Extra Chill, out of the fee.
			$seller_items = $total - $fee;
			$extra_chill  = $fee - $shipping - $real;
		}
		// Either way the seller keeps the items minus 10% minus processing on
		// the whole charge (the shipping pays for the label or comes back to
		// them), and Extra Chill keeps its 10%, up to a cent of rounding.
		$this->assertEqualsWithDelta( $items - $commission - $real, $seller_items, 1 );
		$this->assertEqualsWithDelta( $commission, $extra_chill, 1 );
		$this->assertGreaterThanOrEqual( $commission, $extra_chill, 'The estimate rounds up, so Extra Chill is never short.' );
	}

	public function test_unknown_payer_takes_the_commission_only(): void {
		foreach ( array( '', 'something_new' ) as $payer ) {
			$parts = extrachill_commerce_merch_fee( 2500, 3000, $this->seller, $payer, 500 );
			$this->assertSame( 750, $parts['application_fee'], "payer '$payer'" );
			$this->assertSame( 0, $parts['processing'] );
			$this->assertSame( 'account', $parts['processing_payer'] );
		}
	}

	public function test_fee_is_capped_at_the_charge_total(): void {
		// 20c sticker, free shipping: the 30c fixed estimate alone exceeds the charge.
		$parts = extrachill_commerce_merch_fee( 20, 20, $this->seller, 'application_express' );
		$this->assertSame( array( 0, 20, 20 ), array( $parts['commission'], $parts['processing'], $parts['application_fee'] ) );
		// With shipping, the hold always fits; processing then commission give way.
		$parts = extrachill_commerce_merch_fee( 10, 25, $this->seller, 'application_express', 15 );
		$this->assertSame( array( 0, 10, 15, 25 ), array( $parts['commission'], $parts['processing'], $parts['shipping_hold'], $parts['application_fee'] ) );
		// Platform products and empty charges have no fee.
		$this->assertSame( 0, extrachill_commerce_merch_fee( 2500, 3000, null, 'application_express', 500 )['application_fee'] );
		$this->assertSame( 0, extrachill_commerce_merch_fee( 0, 0, $this->seller, 'application_express' )['application_fee'] );
	}

	public function test_checkout_charges_the_processing_and_records_it(): void {
		$order = $this->order( '25', '5' );
		$this->start_checkout( $order );
		$order = $this->reload( $order );
		$this->assertSame( 867, $this->charged_fee() );
		$this->assertSame( '867', $order->get_meta( '_extrachill_application_fee' ) );
		$this->assertSame( '117', $order->get_meta( EXTRACHILL_SHOP_PROCESSING_FEE_META ) );
		$this->assertSame( 'platform', $order->get_meta( '_extrachill_processing_payer' ) );
		// The label hold is unchanged.
		$this->assertSame( '500', $order->get_meta( EXTRACHILL_SHOP_SHIPPING_HOLD_META ) );
		// The seller's order view shows what they actually receive.
		$this->assertSame( 21.33, extrachill_shop_get_order_seller_record( $order )['seller_payout'] );
	}

	public function test_checkout_for_an_account_payer_takes_the_commission_only(): void {
		$this->payer( 'account' );
		$order = $this->order( '25', '5' );
		$this->start_checkout( $order );
		$order = $this->reload( $order );
		$this->assertSame( 750, $this->charged_fee() );
		$this->assertSame( '0', $order->get_meta( EXTRACHILL_SHOP_PROCESSING_FEE_META ) );
		$this->assertSame( 'account', $order->get_meta( '_extrachill_processing_payer' ) );
		$this->assertSame( '500', $order->get_meta( EXTRACHILL_SHOP_SHIPPING_HOLD_META ) );
	}

	public function test_free_shipping_order_has_no_hold(): void {
		$order = $this->order( '3', '0' );
		$this->start_checkout( $order );
		$order = $this->reload( $order );
		$this->assertSame( 69, $this->charged_fee() );
		$this->assertSame( '0', $order->get_meta( EXTRACHILL_SHOP_SHIPPING_HOLD_META ) );
	}

	public function test_unknown_payer_is_looked_up_once_at_checkout_and_saved(): void {
		$this->payer( '' );
		$this->stripe->accounts[ $this->account ] = array( 'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true, 'controller' => array( 'type' => 'application', 'fees' => array( 'payer' => 'application_express' ) ) );
		$this->start_checkout( $this->order() );
		$this->assertSame( 867, $this->charged_fee() );
		$this->assertSame( array( 'GET accounts/' . $this->account ), array_column( $this->stripe->requests( 'GET accounts/' ), 'call' ) );
		$this->assertSame( 'application_express', extrachill_shop_get_seller_stripe_account_record( $this->seller )['fee_payer'] );
		$this->start_checkout( $this->order() );
		$this->assertCount( 1, $this->stripe->requests( 'GET accounts/' ) );
	}

	public function test_failed_payer_lookup_falls_back_to_the_commission_only(): void {
		$this->stripe->failing = array( 'GET accounts/' );
		$this->payer( '' );
		$this->start_checkout( $this->order() );
		$this->assertSame( 750, $this->charged_fee() );
		$this->start_checkout( $this->order() );
		$this->assertCount( 1, $this->stripe->requests( 'GET accounts/' ), 'A failed lookup is not retried within the TTL.' );
	}

	// ─── Refunds ──────────────────────────────────────────────────────

	private function paid_order( bool $label = false ): WC_Order {
		$order = $this->pay( $this->order() );
		if ( $label ) {
			$order->update_meta_data( '_extrachill_shipment', array( 'label_url' => 'https://label', 'cost' => 4.35, 'shipping_held' => 5.0 ) );
			$order->save();
		}
		$this->stripe->fee = array( 'id' => 'fee_1', 'amount' => (int) $order->get_meta( '_extrachill_application_fee' ), 'amount_refunded' => 0 );
		return $order;
	}

	private function kept_fee(): int {
		return $this->stripe->fee['amount'] - $this->stripe->fee['amount_refunded'];
	}

	public function test_full_refund_keeps_the_processing(): void {
		$order = $this->paid_order();
		$this->assertNotWPError( $this->refund( $order, 30 ) );
		// Commission $2.50 + unspent shipping $5.00; the $1.17 processing stays.
		$this->assertSame( array( 750 ), $this->stripe->fee_refunds() );
		$this->assertSame( 117, $this->kept_fee() );
	}

	public function test_full_refund_after_a_label_keeps_the_hold_and_the_processing(): void {
		$order = $this->paid_order( true );
		$this->refund( $order, 30 );
		$this->assertSame( array( 250 ), $this->stripe->fee_refunds() );
	}

	public function test_partial_refunds_prorate_only_the_commission(): void {
		$order = $this->paid_order();
		$this->refund( $order, 15 );
		// Half the charge: half the $2.50 commission.
		$this->assertSame( array( 125 ), $this->stripe->fee_refunds() );
		$this->refund( $order, 15 );
		$this->assertSame( array( 125, 625 ), $this->stripe->fee_refunds() );
		$this->assertSame( 117, $this->kept_fee() );
	}

	public function test_shipping_release_then_refund_still_keeps_the_processing(): void {
		$order = $this->paid_order();
		$this->assertSame( 500, extrachill_shop_release_shipping_hold( $order ) );
		$this->refund( $order, 30 );
		$this->assertSame( array( 500, 250 ), $this->stripe->fee_refunds() );
		$this->assertSame( 117, $this->kept_fee() );
	}

	public function test_account_payer_refund_returns_the_whole_commission_as_before(): void {
		$this->payer( 'account' );
		$order = $this->paid_order();
		$this->refund( $order, 30 );
		$this->assertSame( array( 750 ), $this->stripe->fee_refunds() );
	}

	public function test_tickets_are_unchanged(): void {
		// #1553 / #1560 worked examples at the shared estimate.
		$this->assertSame( array( 'buyer_fee' => 194, 'application_fee' => 100 ), extrachill_commerce_fee( 'extrachill_ticket', 2000, $this->seller, 1, 'account' ) );
		$this->assertSame( array( 'buyer_fee' => 194, 'application_fee' => 194 ), extrachill_commerce_fee( 'extrachill_ticket', 2000, $this->seller, 1, 'application_express' ) );
		$this->assertSame( array( 'buyer_fee' => 682, 'application_fee' => 682 ), extrachill_commerce_fee( 'extrachill_ticket', 8000, $this->seller, 4, 'application_express' ) );
	}
}

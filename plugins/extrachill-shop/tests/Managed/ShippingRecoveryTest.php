<?php
/**
 * Shipping recovery (#1403): the buyer's shipping is taken in the application
 * fee and pays for an Extra Chill label, or goes back to a seller who ships
 * the order themselves.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShippoHttpDouble;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class ShippingRecoveryTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private ShippoHttpDouble $shippo;

	public function set_up(): void {
		$this->set_up_shop();
		$this->shippo      = $this->connect_labels( $this->seller );
		$this->stripe->fee = array( 'id' => 'fee_1', 'amount' => 700, 'amount_refunded' => 0 );
		wp_set_current_user( $this->owner );
	}

	/** A $25 order: $20 of shirts plus $5 shipping, or $5 of other fees when it ships free. */
	private function order( bool $ships_free = false, ?array $seller = null ): WC_Order {
		$product = $this->create_product( $seller );
		$order   = $ships_free
			? $this->add_order_fee( $this->create_order( $product, 2, '0' ), '5' )
			: $this->create_order( $product );
		return $this->ship_to_buyer( $order );
	}

	/** A paid order holding $5 of shipping in a $7 application fee. */
	private function paid_order( bool $ships_free = false ): WC_Order {
		$order = $this->pay( $this->order( $ships_free, $this->seller ), 'pi_merch' );
		$this->assertSame( $ships_free ? '0' : '500', $order->get_meta( EXTRACHILL_SHOP_SHIPPING_HOLD_META ) );
		return $order;
	}

	private function charged(): array {
		return $this->stripe->created_sessions()[0]['params']['payment_intent_data'];
	}

	private function fee_calls(): array {
		return array_merge( $this->stripe->requests( 'GET payment_intents/' ), $this->stripe->requests( 'GET application_fees/' ), $this->stripe->requests( 'POST application_fees/' ) );
	}

	private function mark_shipped( WC_Order $order, array $extra = array() ) {
		return wp_get_ability( 'extrachill/shop-update-order-status' )->execute( array( 'id' => $order->get_id(), 'seller' => $this->seller, 'status' => 'completed' ) + $extra );
	}

	private function buy_label( WC_Order $order ) {
		return wp_get_ability( 'extrachill/shop-create-shipping-label' )->execute( array( 'order_id' => $order->get_id(), 'seller' => $this->seller ) );
	}

	public function test_ships_free_order_holds_nothing(): void {
		$order = $this->order( true, $this->seller );
		// Total stays $25, so the $5 left is order fees, not shipping.
		$this->assertSame( 25.0, (float) $order->get_total() );
		$this->start_checkout( $order );
		$this->assertSame( 200, $this->charged()['application_fee_amount'] );
		$this->assertSame( '0', $this->reload( $order )->get_meta( EXTRACHILL_SHOP_SHIPPING_HOLD_META ) );
	}

	public function test_checkout_payout_record_shows_the_held_shipping(): void {
		$order = $this->order( false, $this->seller );
		$this->start_checkout( $order );
		$order = $this->reload( $order );
		$this->assertSame( '700', $order->get_meta( '_extrachill_application_fee' ) );
		$record = extrachill_shop_get_order_seller_record( $order );
		$this->assertEquals( 7.0, $record['application_fee'] );
		$this->assertEquals( 5.0, $record['shipping_held'] );
		$this->assertEquals( 18.0, $record['seller_payout'] );
	}

	public function test_platform_product_holds_nothing_and_has_no_fee(): void {
		$order = $this->order(); // No seller: an Extra Chill product.
		$this->start_checkout( $order );
		$this->assertArrayNotHasKey( 'application_fee_amount', $this->charged() );
		$this->assertSame( '0', $this->reload( $order )->get_meta( EXTRACHILL_SHOP_SHIPPING_HOLD_META ) );
	}

	public function test_shipping_without_a_label_returns_the_shipping_to_the_seller(): void {
		$order = $this->paid_order();
		$this->assertNotWPError( $this->mark_shipped( $order, array( 'tracking_number' => '9400' ) ) );
		$order = $this->reload( $order );
		$this->assertSame( 'completed', $order->get_status() );
		$refunds = $this->stripe->requests( 'POST application_fees/' );
		$this->assertCount( 1, $refunds );
		$this->assertSame( 'POST application_fees/fee_1/refunds', $refunds[0]['call'] );
		$this->assertSame( 500, $refunds[0]['params']['amount'] );
		$this->assertSame( 'ec-shipping-release-' . $order->get_id(), $refunds[0]['key'] );
		// The charge is read on the seller's account; the fee lives on the platform.
		$this->assertSame( array( $this->account, '', '' ), array_column( $this->fee_calls(), 'account' ) );
		$this->assertSame( '500', $order->get_meta( EXTRACHILL_SHOP_SHIPPING_RELEASED_META ) );
		$this->assertStringContainsString( '$5.00 shipping returned', implode( ' ', $this->notes( $order ) ) );
	}

	public function test_release_happens_once(): void {
		$order = $this->paid_order();
		$this->mark_shipped( $order );
		$this->mark_shipped( $order, array( 'tracking_number' => '9400' ) );
		$this->assertSame( array( 500 ), $this->stripe->fee_refunds() );
		$this->assertSame( 0, extrachill_shop_order_shipping_hold( $this->reload( $order ) ) );
	}

	public function test_partly_refunded_order_returns_at_most_the_unrefunded_fee(): void {
		$order                                = $this->paid_order();
		$this->stripe->fee['amount_refunded'] = 400;
		$this->mark_shipped( $order );
		$this->assertSame( array( 300 ), $this->stripe->fee_refunds() );
	}

	public function test_fully_refunded_order_returns_nothing_more(): void {
		$order                                = $this->paid_order();
		$this->stripe->fee['amount_refunded'] = 700;
		$this->mark_shipped( $order );
		$this->assertSame( array(), $this->stripe->fee_refunds() );
		$this->assertSame( '0', $this->reload( $order )->get_meta( EXTRACHILL_SHOP_SHIPPING_RELEASED_META ) );
	}

	public function test_stripe_failure_leaves_the_order_unshipped_for_a_retry(): void {
		$order                 = $this->paid_order();
		$notes                 = $this->notes( $order );
		$this->stripe->failing = array( 'GET application_fees/' );
		$this->assertSame( 'shipping_release_failed', $this->mark_shipped( $order, array( 'tracking_number' => '9400' ) )->get_error_code() );
		$unchanged = $this->reload( $order );
		$this->assertSame( 'processing', $unchanged->get_status() );
		$this->assertFalse( $unchanged->meta_exists( EXTRACHILL_SHOP_SHIPPING_RELEASED_META ) );
		$this->assertFalse( $unchanged->meta_exists( '_extrachill_shipment' ) );
		$this->assertSame( $notes, $this->notes( $order ) );

		$this->stripe->failing = array();
		$this->assertNotWPError( $this->mark_shipped( $order ) );
		$this->assertSame( array( 500 ), $this->stripe->fee_refunds() );
	}

	public function test_order_without_a_hold_makes_no_stripe_call(): void {
		$this->assertNotWPError( $this->mark_shipped( $this->paid_order( true ) ) );
		$this->assertSame( array(), $this->fee_calls() );
	}

	public function test_extra_chill_label_keeps_the_shipping(): void {
		$order  = $this->paid_order();
		$result = $this->buy_label( $order );
		$this->assertNotWPError( $result );
		$this->assertSame( '9400', $result['tracking_number'] );
		$this->assertEquals( 5.0, $this->reload( $order )->get_meta( '_extrachill_shipment' )['shipping_held'] );
		$this->assertStringContainsString( 'Label $4.35, covered by $5.00 shipping charged', implode( ' ', $this->notes( $order ) ) );

		// Marking the labelled order shipped afterwards keeps the shipping with the platform.
		$this->assertNotWPError( $this->mark_shipped( $order ) );
		$this->assertSame( array(), $this->fee_calls() );
		$this->assertSame( 500, extrachill_shop_order_shipping_hold( $this->reload( $order ) ) );
	}

	public function test_no_extra_chill_label_after_the_shipping_was_returned(): void {
		$order = $this->paid_order();
		$this->mark_shipped( $order );
		$this->assertSame( 'shipping_released', $this->buy_label( $order )->get_error_code() );
		$this->assertSame( array(), $this->shippo->sent( 'transactions' ) );
	}
}

<?php
/**
 * Label parcels, label cost against the shipping hold, and application fee
 * refunds that keep shipping already spent on a label (#1441).
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShippoHttpDouble;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class LabelParcelAndFeeRefundTest extends WP_UnitTestCase {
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

	// ─── Parcel defaults ──────────────────────────────────────────────

	/** The store's weight and dimension units. */
	private function store_units( string $weight, string $dimension ): void {
		update_option( 'woocommerce_weight_unit', $weight );
		update_option( 'woocommerce_dimension_unit', $dimension );
	}

	/** Default parcel of an order with these lines, each `[ product fields, quantity ]`. */
	private function parcel_for( array ...$lines ): array {
		$order = wc_create_order();
		foreach ( $lines as list( $props, $quantity ) ) {
			$order->add_product( $this->create_product( $this->seller, '10', $props ), $quantity );
		}
		$order->save();
		return extrachill_shop_order_default_parcel( $this->reload( $order ) );
	}

	private function sides( array $parcel ): array {
		return array( $parcel['length'], $parcel['width'], $parcel['height'] );
	}

	public function test_parcel_defaults_to_the_standard_box_without_product_data(): void {
		$parcel = $this->parcel_for( array( array(), 1 ) );
		$this->assertSame( extrachill_shop_get_default_parcel(), $parcel );
		$this->assertSame( 16.0, $parcel['weight'] );
		$this->assertSame( 'oz', $parcel['mass_unit'] );
	}

	public function test_parcel_sums_weights_and_takes_the_largest_dimensions(): void {
		$this->store_units( 'lbs', 'in' );
		$parcel = $this->parcel_for(
			array( array( 'weight' => '0.5', 'length' => '12', 'width' => '9', 'height' => '1' ), 2 ),
			array( array( 'weight' => '0.25', 'length' => '6', 'width' => '6', 'height' => '6' ), 1 ),
			array( array(), 3 ) // No data: adds nothing.
		);
		$this->assertSame( 20.0, $parcel['weight'] ); // (0.5 × 2 + 0.25) lb.
		$this->assertSame( array( 12.0, 9.0, 6.0 ), $this->sides( $parcel ) );
	}

	public function test_parcel_converts_metric_store_units(): void {
		// WooCommerce defaults: kg and cm.
		$this->store_units( 'kg', 'cm' );
		$parcel = $this->parcel_for( array( array( 'weight' => '0.2', 'length' => '30', 'width' => '20', 'height' => '5' ), 1 ) );
		$this->assertSame( 7.1, $parcel['weight'] );
		$this->assertSame( array( 11.9, 7.9, 2.0 ), $this->sides( $parcel ) );
	}

	public function test_parcel_weight_only_keeps_the_default_box(): void {
		$this->store_units( 'oz', 'in' );
		$parcel = $this->parcel_for( array( array( 'weight' => '40' ), 1 ) );
		$this->assertSame( 40.0, $parcel['weight'] );
		$this->assertSame( array( 10.0, 8.0, 4.0 ), $this->sides( $parcel ) );
	}

	public function test_entered_parcels_are_validated(): void {
		$ok = extrachill_shop_normalize_parcel( array( 'weight' => '2.5', 'mass_unit' => 'lb', 'length' => 14, 'width' => 10, 'height' => 3 ) );
		$this->assertSame( array( 'weight' => 2.5, 'mass_unit' => 'lb', 'distance_unit' => 'in', 'length' => 14.0, 'width' => 10.0, 'height' => 3.0 ), $ok );
		foreach ( array(
			array( 'weight' => 0, 'mass_unit' => 'oz', 'length' => 1, 'width' => 1, 'height' => 1 ),
			array( 'weight' => 1, 'mass_unit' => 'kg', 'length' => 1, 'width' => 1, 'height' => 1 ),
			array( 'weight' => 71, 'mass_unit' => 'lb', 'length' => 1, 'width' => 1, 'height' => 1 ),
			array( 'weight' => 1, 'mass_unit' => 'oz', 'length' => 200, 'width' => 1, 'height' => 1 ),
			array( 'weight' => 1, 'mass_unit' => 'oz', 'length' => 5, 'width' => 5 ),
			'heavy',
		) as $bad ) {
			$this->assertSame( 'invalid_parcel', extrachill_shop_normalize_parcel( $bad )->get_error_code() );
		}
	}

	// ─── Label purchase ───────────────────────────────────────────────

	/** A paid $25 order: $2 commission + $5 shipping hold = $7 application fee. */
	private function paid_order( array $props = array(), bool $platform = false ): WC_Order {
		$product = $this->create_product( $platform ? null : $this->seller, '10', $props );
		return $this->pay( $this->ship_to_buyer( $this->create_order( $product ) ), 'pi_merch' );
	}

	private function buy( WC_Order $order, array $extra = array() ) {
		return wp_get_ability( 'extrachill/shop-create-shipping-label' )->execute( array( 'order_id' => $order->get_id(), 'seller' => $this->seller ) + $extra );
	}

	private function shipment( WC_Order $order ): array {
		return $this->reload( $order )->get_meta( '_extrachill_shipment' );
	}

	public function test_custom_parcel_is_sent_with_the_label_request_and_recorded(): void {
		$order              = $this->paid_order();
		$this->shippo->cost = '4.80';
		$result             = $this->buy( $order, array( 'parcel' => array( 'weight' => 2.5, 'mass_unit' => 'lb', 'length' => 14, 'width' => 10, 'height' => 3 ) ) );
		$this->assertNotWPError( $result );
		$this->assertSame( '9400', $result['tracking_number'] );
		$this->assertSame(
			array( array( 'length' => '14', 'width' => '10', 'height' => '3', 'distance_unit' => 'in', 'weight' => '2.5', 'mass_unit' => 'lb' ) ),
			$this->shippo->sent( 'shipments' )[0]['parcels']
		);
		$shipment = $this->shipment( $order );
		$this->assertSame( 2.5, $shipment['parcel']['weight'] );
		$this->assertSame( 4.8, $shipment['cost'] );
		$this->assertEquals( 5.0, $shipment['shipping_held'] );
		$this->assertEquals( 0.0, $shipment['overage'] );
	}

	public function test_label_without_a_parcel_uses_the_product_defaults(): void {
		$this->store_units( 'oz', 'in' );
		// Two of them: 12 oz together.
		$order = $this->paid_order( array( 'weight' => '6', 'length' => '11', 'width' => '9', 'height' => '2' ) );
		$this->assertNotWPError( $this->buy( $order ) );
		$this->assertSame(
			array( array( 'length' => '11', 'width' => '9', 'height' => '2', 'distance_unit' => 'in', 'weight' => '12', 'mass_unit' => 'oz' ) ),
			$this->shippo->sent( 'shipments' )[0]['parcels']
		);
	}

	public function test_order_view_prefills_the_parcel_and_shows_the_hold(): void {
		$view = extrachill_shop_ability_build_order_response( $this->paid_order() );
		$this->assertSame( extrachill_shop_get_default_parcel(), $view['label_parcel'] );
		$this->assertSame( 5.0, $view['shipping_held'] );
		$this->assertSame( 0.0, $view['label_cost'] );
	}

	public function test_quote_prices_the_label_against_the_hold_without_buying(): void {
		$quote = $this->buy( $this->paid_order(), array( 'quote' => true ) );
		$this->assertTrue( $quote['quote'] );
		$this->assertSame( 4.35, $quote['cost'] );
		$this->assertSame( 5.0, $quote['shipping_held'] );
		$this->assertFalse( $quote['exceeds_shipping'] );
		$this->assertTrue( $quote['can_purchase'] );
		$this->assertFalse( $quote['requires_confirmation'] );
		$this->assertSame( array(), $this->shippo->sent( 'transactions' ) );
	}

	public function test_label_above_the_hold_is_blocked_for_sellers(): void {
		$order              = $this->paid_order();
		$this->shippo->cost = '7.80';

		$quote = $this->buy( $order, array( 'quote' => true ) );
		$this->assertTrue( $quote['exceeds_shipping'] );
		$this->assertFalse( $quote['can_purchase'] );

		// Confirming does not help a seller.
		$result = $this->buy( $order, array( 'confirm_overage' => true ) );
		$this->assertSame( 'label_exceeds_shipping', $result->get_error_code() );
		$this->assertStringContainsString( 'Ship the order yourself', $result->get_error_message() );
		$this->assertSame( 7.8, $result->get_error_data()['cost'] );
		$this->assertSame( array(), $this->shippo->sent( 'transactions' ) );
		$order = $this->reload( $order );
		$this->assertFalse( $order->meta_exists( '_extrachill_shipment' ) );
		$this->assertSame( 'processing', $order->get_status() );
	}

	public function test_shop_manager_can_buy_above_the_hold_after_confirming(): void {
		$order              = $this->paid_order();
		$this->shippo->cost = '7.80';
		wp_get_current_user()->add_cap( 'manage_woocommerce' );

		$quote = $this->buy( $order, array( 'quote' => true ) );
		$this->assertTrue( $quote['can_purchase'] );
		$this->assertTrue( $quote['requires_confirmation'] );

		$this->assertSame( 'label_overage_unconfirmed', $this->buy( $order )->get_error_code() );
		$this->assertSame( array(), $this->shippo->sent( 'transactions' ) );

		$result = $this->buy( $order, array( 'confirm_overage' => true ) );
		$this->assertSame( '9400', $result['tracking_number'] );
		$this->assertCount( 1, $this->shippo->sent( 'transactions' ) );
		$this->assertEquals( 2.8, $this->shipment( $order )['overage'] );
		$this->assertStringContainsString( 'Extra Chill pays the $2.80 difference', implode( ' ', $this->notes( $order ) ) );
	}

	// ─── Refunds ──────────────────────────────────────────────────────

	/** A paid order whose $4.35 label was already bought. */
	private function labelled_order(): WC_Order {
		$order = $this->paid_order();
		$this->assertNotWPError( $this->buy( $order ) );
		return $this->reload( $order );
	}

	public function test_full_refund_without_a_label_refunds_the_whole_fee(): void {
		$order = $this->paid_order();
		$this->assertSame( '700', $order->get_meta( '_extrachill_application_fee' ) );
		$this->assertNotWPError( $this->refund( $order, 25 ) );
		$this->assertFalse( filter_var( $this->stripe->sent_refunds()[0]['params']['refund_application_fee'], FILTER_VALIDATE_BOOLEAN ) );
		$this->assertSame( array( 700 ), $this->stripe->fee_refunds() );
		$this->assertSame( 700, $this->stripe->fee['amount_refunded'] );
		// The charge is read on the seller's account; the fee is refunded on the platform.
		$this->assertSame( array( $this->account ), array_column( $this->stripe->requests( 'GET payment_intents/' ), 'account' ) );
		$this->assertSame( array( '' ), array_column( $this->stripe->requests( 'POST application_fees/' ), 'account' ) );
	}

	public function test_full_refund_after_a_label_keeps_the_shipping_hold(): void {
		$this->assertNotWPError( $this->refund( $this->labelled_order(), 25 ) );
		$this->assertSame( array( 200 ), $this->stripe->fee_refunds() );
	}

	public function test_partial_refunds_prorate_only_the_commission(): void {
		$order = $this->paid_order();
		$this->refund( $order, 10 );
		// 40% of the charge refunded: 40% of the $2 commission, none of the unspent shipping yet.
		$this->assertSame( array( 80 ), $this->stripe->fee_refunds() );
		$this->refund( $order, 15 );
		// Fully refunded with no label bought: the rest of the fee, shipping included.
		$this->assertSame( array( 80, 620 ), $this->stripe->fee_refunds() );
	}

	public function test_partial_refunds_after_a_label_never_return_the_hold(): void {
		$order = $this->labelled_order();
		$this->refund( $order, 10 );
		$this->refund( $order, 15 );
		$this->assertSame( array( 80, 120 ), $this->stripe->fee_refunds() );
		$this->assertSame( 200, $this->stripe->fee['amount_refunded'] );
	}

	public function test_refund_after_shipping_was_returned_to_the_seller_returns_only_commission(): void {
		$order = $this->paid_order();
		$this->assertSame( 500, extrachill_shop_release_shipping_hold( $order ) );
		$order->save();
		$this->refund( $order, 25 );
		$this->assertSame( array( 500, 200 ), $this->stripe->fee_refunds() );
	}

	public function test_fee_refund_tops_up_and_never_repeats(): void {
		$order = $this->paid_order();
		$this->refund( $order, 25 );
		$this->assertSame( 0, extrachill_shop_refund_merch_application_fee( $this->reload( $order ) ) );
		$this->assertSame( array( 700 ), $this->stripe->fee_refunds() );
	}

	public function test_failed_fee_refund_keeps_the_buyer_refund_and_notes_it(): void {
		$order                 = $this->paid_order();
		$this->stripe->failing = array( 'POST application_fees/' );
		$this->assertNotWPError( $this->refund( $order, 25 ) );
		$this->assertSame( 0.0, (float) $this->reload( $order )->get_remaining_refund_amount() );
		$this->assertStringContainsString( 'returning the Extra Chill application fee to the seller failed', implode( ' ', $this->notes( $order ) ) );
	}

	public function test_platform_product_refund_is_unchanged(): void {
		$order = $this->paid_order( array(), true ); // No seller: an Extra Chill product.
		$this->assertSame( '', $order->get_meta( '_extrachill_stripe_account' ) );
		$this->assertNotWPError( $this->refund( $order, 25 ) );
		$refund = $this->stripe->sent_refunds()[0];
		$this->assertSame( 2500, $refund['params']['amount'] );
		$this->assertArrayNotHasKey( 'refund_application_fee', $refund['params'] );
		$this->assertSame( '', $refund['account'] );
		$this->assertSame( array(), $this->stripe->requests( 'GET payment_intents/' ) );
		$this->assertSame( array(), $this->stripe->requests( 'GET application_fees/' ) );
		$this->assertSame( array(), $this->stripe->fee_refunds() );
	}
}

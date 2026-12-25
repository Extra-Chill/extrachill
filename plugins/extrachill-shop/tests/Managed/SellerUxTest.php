<?php
/**
 * Seller UX (#1442): fee rates shown to sellers, disputed orders held from
 * fulfilment, dashboard refunds reconciled from `charge.refunded`, partial
 * refunds, and the seller's shipping and return policy.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class SellerUxTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const MERCH_SUMMARY = 'Merch fee: 10% of the item price (shipping not included) + card processing on the whole order (about 2.9% + $0.30).';

	public function set_up(): void {
		$this->set_up_shop();
		wp_set_current_user( $this->owner );
	}

	private function run_ability( string $name, array $input ) {
		return wp_get_ability( 'extrachill/' . $name )->execute( $input );
	}

	private function address(): array {
		return array(
			'name'    => 'Venue',
			'street1' => '1 Main',
			'street2' => '',
			'city'    => 'Charleston',
			'state'   => 'SC',
			'zip'     => '29401',
			'country' => 'US',
		);
	}

	// ── Fees ───────────────────────────────────────────────────────────────

	public function test_default_fee_rates_and_wording(): void {
		$fees = extrachill_shop_seller_fee_rates();
		$this->assertSame( 10.0, $fees['merch_percent'] );
		$this->assertSame( 0.0, $fees['ticket_percent'] );
		$this->assertSame( self::MERCH_SUMMARY, $fees['merch_summary'] );
		$this->assertSame( 1.0, $fees['ticket_buyer_fee_per_ticket'] );
		$this->assertSame( array( 2.9, 0.3 ), array( $fees['processing_percent'], $fees['processing_fixed'] ) );
		$this->assertSame( 'Tickets: you keep the full ticket price. Extra Chill takes nothing from it. Buyers pay a service fee of $1.00 per ticket plus card processing, shown at checkout.', $fees['ticket_summary'] );
	}

	public function test_ticket_wording_without_a_buyer_fee(): void {
		update_site_option( 'extrachill_commerce_fees', array( 'ticket_buyer_fee_per_ticket_minor' => 0 ) );
		$this->assertSame( 'Tickets: you keep the full ticket price. Extra Chill takes nothing from it. Buyers pay a service fee that covers card processing, shown at checkout.', extrachill_shop_seller_fee_rates()['ticket_summary'] );
		update_site_option(
			'extrachill_commerce_fees',
			array(
				'ticket_buyer_fee_per_ticket_minor' => 0,
				'processing_percent'                => 0,
				'processing_fixed_minor'            => 0,
			)
		);
		$this->assertSame( 'Tickets: you keep the full ticket price. Extra Chill takes nothing from it.', extrachill_shop_seller_fee_rates()['ticket_summary'] );
		// Merch sellers still pay real card processing; only the estimate is hidden.
		$this->assertSame( 'Merch fee: 10% of the item price (shipping not included) + card processing on the whole order.', extrachill_shop_seller_fee_rates()['merch_summary'] );
	}

	public function test_fee_rates_follow_the_network_setting_checkout_charges_with(): void {
		update_site_option(
			'extrachill_commerce_fees',
			array(
				'merch_percent'               => 12.5,
				'ticket_percent'              => 2,
				'ticket_buyer_fee_flat_minor' => 100,
				'ticket_buyer_fee_percent'    => 3,
			)
		);
		$fees = extrachill_shop_seller_fee_rates();
		$this->assertSame( 'Merch fee: 12.5% of the item price (shipping not included) + card processing on the whole order (about 2.9% + $0.30).', $fees['merch_summary'] );
		$this->assertSame( 1.0, $fees['ticket_buyer_fee_flat'] );
		$this->assertSame( 'Extra Chill fee on tickets: 2% of the ticket price. Buyers pay a service fee of $1.00 per ticket plus $1.00 per order plus 3% of the ticket price plus card processing, shown at checkout.', $fees['ticket_summary'] );
		// The rate shown is the rate charged.
		$this->assertSame( 250, extrachill_commerce_fee( 'extrachill_merch', 2000, $this->seller )['application_fee'] );
	}

	public function test_payout_status_carries_the_fee_rates_connected_or_not(): void {
		$unconnected = $this->create_venue( 'New Room' );
		$this->add_member( $unconnected, $this->owner );
		$status = $this->run_ability( 'shop-stripe-status', array( 'seller' => $unconnected ) );
		$this->assertFalse( $status['connected'] );
		$this->assertSame( extrachill_shop_seller_fee_rates(), $status['fees'] );

		$connected = $this->run_ability( 'shop-stripe-status', array( 'seller' => $this->seller ) );
		$this->assertTrue( $connected['connected'] );
		$this->assertSame( self::MERCH_SUMMARY, $connected['fees']['merch_summary'] );
	}

	// ── Disputed orders ────────────────────────────────────────────────────

	/** A paid $25 order, $5 of it shipping, that the buyer then disputed. */
	private function disputed_order(): WC_Order {
		$order = $this->pay( $this->ship_to_buyer( $this->create_order( $this->create_product( $this->seller ) ) ), 'pi_merch' );
		$this->assertSame( '700', $order->get_meta( '_extrachill_application_fee' ) );
		$dispute = array(
			'id'             => 'dp_1',
			'object'         => 'dispute',
			'payment_intent' => 'pi_merch',
			'amount'         => 2500,
			'reason'         => 'fraudulent',
			'metadata'       => array(),
		);
		$this->assertTrue( $this->stripe_event( 'charge.dispute.created', $dispute ) );
		$order = $this->reload( $order );
		$this->assertSame( array( 'on-hold', 'dp_1' ), array( $order->get_status(), $order->get_meta( '_extrachill_dispute' ) ) );
		return $order;
	}

	public function test_disputed_order_cannot_be_marked_shipped(): void {
		$order  = $this->disputed_order();
		$result = $this->run_ability(
			'shop-update-order-status',
			array(
				'id'              => $order->get_id(),
				'seller'          => $this->seller,
				'status'          => 'completed',
				'tracking_number' => '9400',
			)
		);
		$this->assertSame( 'order_disputed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
		$this->assertSame( array(), $this->stripe->requests( 'GET application_fees' ) );
		$this->assertSame( array(), $this->stripe->fee_refunds() );
	}

	public function test_disputed_order_cannot_get_a_label(): void {
		$shippo = $this->connect_labels( $this->seller );
		$result = $this->run_ability(
			'shop-create-shipping-label',
			array(
				'order_id' => $this->disputed_order()->get_id(),
				'seller'   => $this->seller,
			)
		);
		$this->assertSame( 'order_disputed', $result->get_error_code() );
		$this->assertSame( array(), $shippo->calls );
	}

	public function test_disputed_order_cannot_be_refunded_from_the_shop_manager(): void {
		$order  = $this->disputed_order();
		$result = extrachill_shop_refund_seller_portion( $order, $this->seller, '', 5 );
		$this->assertSame( 'order_disputed', $result->get_error_code() );
		$this->assertSame( array(), $this->reload( $order )->get_refunds() );
		$this->assertSame( array(), $this->stripe->sent_refunds() );
	}

	public function test_order_record_flags_the_dispute_and_refundable_amount(): void {
		$order  = $this->disputed_order();
		$record = extrachill_shop_ability_build_order_response( $order );
		$this->assertTrue( $record['disputed'] );
		$this->assertSame( 25.0, $record['refundable'] );
		$this->assertSame( 0.0, $record['refunded_total'] );
		// A hold for another reason, or a settled dispute, is not a dispute.
		$order->set_status( 'processing' );
		$order->save();
		$this->assertFalse( extrachill_shop_ability_build_order_response( $this->reload( $order ) )['disputed'] );
		$order->set_status( 'on-hold' );
		$order->delete_meta_data( '_extrachill_dispute' );
		$order->save();
		$this->assertFalse( extrachill_shop_order_is_disputed( $this->reload( $order ) ) );
	}

	public function test_missing_address_error_points_to_the_shipping_tab(): void {
		$shippo = $this->connect_shippo();
		$order  = $this->disputed_order();
		$order->delete_meta_data( '_extrachill_dispute' );
		$order->save();
		$result = $this->run_ability(
			'shop-create-shipping-label',
			array(
				'order_id' => $order->get_id(),
				'seller'   => $this->seller,
			)
		);
		$this->assertStringContainsString( 'Shipping tab', $result->get_error_message() );
		$this->assertStringNotContainsString( 'Settings tab', $result->get_error_message() );
		$this->assertSame( array(), $shippo->calls );
	}

	// ── Partial refunds ────────────────────────────────────────────────────

	public function test_refund_amount_validation(): void {
		$this->assertSame( 25.0, extrachill_shop_validate_refund_amount( null, 25 ) );
		$this->assertSame( 25.0, extrachill_shop_validate_refund_amount( '', 25 ) );
		$this->assertSame( 10.01, extrachill_shop_validate_refund_amount( '10.005', 25 ) );
		$this->assertSame( 25.0, extrachill_shop_validate_refund_amount( 25, 25 ) );
		foreach ( array( 0, '0.001', -5, 'ten' ) as $bad ) {
			$this->assertSame( 'invalid_refund_amount', extrachill_shop_validate_refund_amount( $bad, 25 )->get_error_code() );
		}
		$over = extrachill_shop_validate_refund_amount( 25.01, 25 );
		$this->assertSame( 'refund_exceeds_remaining', $over->get_error_code() );
		$this->assertSame( 'You can refund up to $25.00 on this order.', $over->get_error_message() );
	}

	/** A paid $25 order without shipping, with a $2.50 fee. */
	private function merch_order(): WC_Order {
		$order = $this->pay( $this->create_order( $this->create_product( $this->seller, '25' ), 1, '0' ), 'pi_merch' );
		$this->assertSame( '250', $order->get_meta( '_extrachill_application_fee' ) );
		$this->stripe->fee = array(
			'id'              => 'fee_merch',
			'amount'          => 250,
			'amount_refunded' => 0,
		);
		return $order;
	}

	/** @return WC_Order_Refund[] Refunds WooCommerce recorded, oldest first. */
	private function recorded( WC_Order $order ): array {
		$refunds = $this->reload( $order )->get_refunds();
		usort( $refunds, static fn( $a, $b ) => $a->get_id() <=> $b->get_id() );
		return $refunds;
	}

	/** @return float[] */
	private function recorded_amounts( WC_Order $order ): array {
		return array_map( static fn( $refund ) => (float) $refund->get_amount(), $this->recorded( $order ) );
	}

	private function remaining( WC_Order $order ): float {
		return (float) $this->reload( $order )->get_remaining_refund_amount();
	}

	private function seller_refund( WC_Order $order, string $reason = '', $amount = null ) {
		return extrachill_shop_refund_seller_portion( $this->reload( $order ), $this->seller, $reason, $amount );
	}

	public function test_partial_refund_refunds_the_amount_and_a_share_of_the_fee(): void {
		$order  = $this->merch_order();
		$result = $this->seller_refund( $order, 'One shirt missing', '10' );
		$this->assertSame( 10.0, $result['refund_amount'] );
		$this->assertSame( 15.0, $result['remaining'] );
		$this->assertSame( array( 10.0 ), $this->recorded_amounts( $order ) );
		$this->assertSame( 1000, $this->stripe->sent_refunds()[0]['params']['amount'] );
		$this->assertSame( array( 100 ), $this->stripe->fee_refunds() );
		// The rest can still be refunded; more than the rest cannot.
		$this->assertSame( 'refund_exceeds_remaining', $this->seller_refund( $order, '', 15.01 )->get_error_code() );
		$this->assertCount( 1, $this->recorded( $order ) );
		$this->assertSame( 15.0, $this->seller_refund( $order )['refund_amount'] );
		$this->assertSame( 'already_refunded', $this->seller_refund( $order )->get_error_code() );
	}

	public function test_refund_ability_accepts_an_amount(): void {
		$schema = wp_get_ability( 'extrachill/shop-refund-order' )->get_input_schema();
		$this->assertSame( 'number', $schema['properties']['amount']['type'] );
		$this->assertNotContains( 'amount', $schema['required'] );
	}

	// ── charge.refunded for merch ─────────────────────────────────────────

	/** Deliver `charge.refunded` for the merch order's charge. */
	private function charge_refunded( int $amount_refunded, array $refunds, bool $has_more = false, ?string $account = null, string $intent = 'pi_merch' ) {
		return $this->stripe_event(
			'charge.refunded',
			array(
				'id'              => 'ch_merch',
				'object'          => 'charge',
				'payment_intent'  => $intent,
				'amount_refunded' => $amount_refunded,
				'refunds'         => array(
					'object'   => 'list',
					'has_more' => $has_more,
					'data'     => $refunds,
				),
				'metadata'        => array(),
			),
			$account
		);
	}

	private static function stripe_refund( string $id, int $amount, array $metadata = array() ): array {
		return array(
			'id'       => $id,
			'object'   => 'refund',
			'amount'   => $amount,
			'status'   => 'succeeded',
			'metadata' => $metadata,
		);
	}

	public function test_dashboard_refund_is_recorded_once_with_a_note_and_fee_share(): void {
		$order   = $this->merch_order();
		$refunds = array( self::stripe_refund( 're_dash', 1000 ) );
		$this->assertTrue( $this->charge_refunded( 1000, $refunds ) );
		$this->assertSame( array( 10.0 ), $this->recorded_amounts( $order ) );
		$this->assertFalse( $this->recorded( $order )[0]->get_refunded_payment() );
		$this->assertSame( array(), $this->stripe->sent_refunds() );
		$this->assertSame( 're_dash', $this->recorded( $order )[0]->get_meta( '_extrachill_stripe_refund_id' ) );
		$noted = fn(): array => array_filter( $this->notes( $order ), static fn( $note ) => str_contains( $note, '$10.00 from their payout dashboard' ) );
		$this->assertCount( 1, $noted() );
		// #1460 fee math: 10 of 25 refunded returns 10/25 of the $2.50 fee.
		$this->assertSame( array( 100 ), $this->stripe->fee_refunds() );

		// Stripe retries the same event: nothing more is recorded or refunded.
		$this->assertTrue( $this->charge_refunded( 1000, $refunds ) );
		$this->assertCount( 1, $this->recorded( $order ) );
		$this->assertCount( 1, $this->stripe->fee_refunds() );
		$this->assertCount( 1, $noted() );
		$this->assertSame( 15.0, $this->remaining( $order ) );
	}

	public function test_second_dashboard_refund_records_only_the_new_amount(): void {
		$order = $this->merch_order();
		$this->charge_refunded( 1000, array( self::stripe_refund( 're_dash', 1000 ) ) );
		// Stripe lists newest first; the charge now shows the full $25 refunded.
		$this->charge_refunded( 2500, array( self::stripe_refund( 're_dash2', 1500 ), self::stripe_refund( 're_dash', 1000 ) ) );
		$this->assertSame( array( 10.0, 15.0 ), $this->recorded_amounts( $order ) );
		$this->assertSame( 0.0, $this->remaining( $order ) );
		$this->assertSame( array( 100, 150 ), $this->stripe->fee_refunds() );
	}

	public function test_our_own_refund_is_not_recorded_twice(): void {
		$order = $this->merch_order();
		$this->assertNotWPError( $this->seller_refund( $order, '', 20 ) );
		// The WooCommerce refund is tagged with the Stripe refund it issued.
		$this->assertCount( 1, $this->recorded( $order ) );
		$this->assertSame( 're_test_1', $this->recorded( $order )[0]->get_meta( '_extrachill_stripe_refund_id' ) );
		$this->assertSame( array( 200 ), $this->stripe->fee_refunds() );

		// Our refund's webhook arrives, carrying the metadata Shop sent.
		$own = self::stripe_refund( 're_test_1', 2000, $this->stripe->sent_refunds()[0]['params']['metadata'] );
		$this->assertTrue( $this->charge_refunded( 2000, array( $own ) ) );
		$this->assertCount( 1, $this->recorded( $order ) );
		$this->assertSame( array( 200 ), $this->stripe->fee_refunds() );

		// A dashboard refund on top is recorded; our refund still is not.
		$this->assertTrue( $this->charge_refunded( 2300, array( self::stripe_refund( 're_dash', 300 ), $own ) ) );
		$this->assertSame( array( 20.0, 3.0 ), $this->recorded_amounts( $order ) );
	}

	public function test_own_refund_without_the_tag_is_skipped_by_its_metadata(): void {
		$order = $this->merch_order();
		// The webhook can beat the refund tag; the amount check and the
		// refund's order metadata both stop a double record.
		$untagged = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => 5,
				'refund_payment' => false,
			)
		);
		$this->assertNotWPError( $untagged );
		$own = self::stripe_refund( 're_own', 500, array( 'order_id' => (string) $order->get_id() ) );
		$this->assertTrue( $this->charge_refunded( 800, array( self::stripe_refund( 're_dash', 300 ), $own ) ) );
		$this->assertSame( array( 5.0, 3.0 ), $this->recorded_amounts( $order ) );
	}

	public function test_truncated_refund_list_is_paged_from_stripe(): void {
		$order                 = $this->merch_order();
		$this->stripe->refunds = array( self::stripe_refund( 're_dash', 700 ) );
		$this->assertTrue( $this->charge_refunded( 700, array(), true ) );
		$listed = $this->stripe->requests( 'GET refunds' )[0];
		$this->assertEquals(
			array(
				'charge' => 'ch_merch',
				'limit'  => 100,
			),
			$listed['params']
		);
		$this->assertSame( $this->account, $listed['account'] );
		$this->assertSame( array( 7.0 ), $this->recorded_amounts( $order ) );
	}

	public function test_refund_on_another_account_or_unknown_charge_changes_nothing(): void {
		$order   = $this->merch_order();
		$notes   = $this->notes( $order );
		$refunds = array( self::stripe_refund( 're_x', 1000 ) );
		// The handler logs the miss for operators.
		$log = $this->logged(
			function () use ( $refunds ): void {
				$this->assertTrue( $this->charge_refunded( 1000, $refunds, false, 'acct_other' ) );
				$this->assertTrue( $this->charge_refunded( 1000, $refunds, false, null, 'pi_unknown' ) );
			}
		);
		$this->assertNotSame( '', $log );
		$this->assertSame( array(), $this->recorded( $order ) );
		$this->assertSame( $notes, $this->notes( $order ) );
	}

	// ── Shipping and return policy ────────────────────────────────────────

	public function test_policy_saves_alone_and_keeps_the_address(): void {
		$policy = "Ships in 3 days.\nReturns within 30 days.";
		extrachill_shop_set_seller_shipping_address( $this->seller, $this->address() );
		$result = $this->run_ability(
			'shop-update-shipping-address',
			array(
				'seller'        => $this->seller,
				'return_policy' => " Ships in 3 days.\n<b>Returns</b> within 30 days. ",
			)
		);
		$this->assertTrue( $result['success'] );
		$this->assertSame( $policy, $result['return_policy'] );
		$this->assertSame( $this->address(), $result['address'] );

		$read = $this->run_ability( 'shop-get-shipping-address', array( 'seller' => $this->seller ) );
		$this->assertSame( $policy, $read['return_policy'] );
		$this->assertSame( $this->address(), $read['address'] );
		$this->assertTrue( $read['is_set'] );

		// Saving the address again keeps the policy.
		$renamed = array_merge( array( 'seller' => $this->seller ), $this->address(), array( 'name' => 'New Name' ) );
		$this->assertNotWPError( $this->run_ability( 'shop-update-shipping-address', $renamed ) );
		$this->assertSame( $policy, extrachill_shop_get_seller_return_policy( $this->seller ) );
		$this->assertSame( 'New Name', extrachill_shop_get_seller_shipping_address( $this->seller )['name'] );

		// And an empty policy clears it.
		$cleared = array(
			'seller'        => $this->seller,
			'return_policy' => '',
		);
		$this->assertNotWPError( $this->run_ability( 'shop-update-shipping-address', $cleared ) );
		$this->assertSame( '', extrachill_shop_get_seller_return_policy( $this->seller ) );
	}

	public function test_policy_only_record_is_not_a_ship_from_address(): void {
		extrachill_shop_set_seller_return_policy( $this->seller, 'No returns.' );
		$read = $this->run_ability( 'shop-get-shipping-address', array( 'seller' => $this->seller ) );
		$this->assertFalse( $read['is_set'] );
		$this->assertSame( 'No returns.', $read['return_policy'] );
	}

	public function test_policy_is_capped(): void {
		$this->assertSame( EXTRACHILL_SHOP_RETURN_POLICY_MAX, strlen( extrachill_shop_sanitize_return_policy( str_repeat( 'a', 2500 ) ) ) );
	}

	public function test_policy_renders_escaped_on_the_storefront_and_product_tab(): void {
		extrachill_shop_set_seller_return_policy( $this->seller, "Ships in 3 days & <script>x</script>\nNo returns." );
		$html = extrachill_shop_return_policy_html( extrachill_shop_get_seller_return_policy( $this->seller ) );
		$this->assertStringContainsString( 'Ships in 3 days &amp; &lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script>', $html );

		$GLOBALS['product'] = $this->create_product( $this->seller );
		try {
			$tabs = apply_filters( 'woocommerce_product_tabs', array( 'description' => array( 'title' => 'Description' ) ) );
			$this->assertSame( 'Shipping & Returns', $tabs['extrachill_shipping_returns']['title'] );
			$tab = get_echo( $tabs['extrachill_shipping_returns']['callback'] );
			$this->assertStringContainsString( 'No returns.', $tab );
			$this->assertStringNotContainsString( '<script>', $tab );

			// Sellers without a policy get no tab.
			extrachill_shop_set_seller_return_policy( $this->seller, '' );
			$this->assertArrayNotHasKey( 'extrachill_shipping_returns', apply_filters( 'woocommerce_product_tabs', array() ) );
		} finally {
			unset( $GLOBALS['product'] );
		}
	}

	public function test_storefront_header_shows_the_policy(): void {
		wp_set_current_user( 0 );
		extrachill_shop_set_seller_return_policy( $this->seller, 'Ships within a week.' );
		$html = get_echo( 'extrachill_shop_render_storefront_header', array( $this->seller ) );
		$this->assertStringContainsString( 'Shipping &amp; returns', $html );
		$this->assertStringContainsString( 'Ships within a week.', $html );
	}
}

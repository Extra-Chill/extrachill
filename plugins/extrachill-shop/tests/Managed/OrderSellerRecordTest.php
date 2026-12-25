<?php
/**
 * Venue order end to end through the canonical order seller record:
 * order creation -> checkout -> seller order view -> tracking -> label -> label read.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class OrderSellerRecordTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	public function test_venue_order_flows_through_one_record(): void {
		$this->use_shop_domain();
		wp_set_current_user( $this->owner );
		// $20 of shirts and $5 that is not shipping.
		$order = $this->ship_to_buyer( $this->add_order_fee( $this->create_order( $this->create_product( $this->seller ), 2, '0' ), '5' ) );
		$id    = $order->get_id();

		// Order creation derives the seller.
		$key = 'venue:' . $this->seller['id'];
		do_action( 'woocommerce_checkout_order_created', $order );
		$this->assertSame( $key, $this->reload( $order )->get_meta( '_extrachill_seller' ) );

		// Checkout charges on the venue's account and records the fee.
		$order = $this->pay( $this->reload( $order ) );
		$this->assertSame( $this->account, $order->get_meta( '_extrachill_stripe_account' ) );
		$this->assertSame( '200', $order->get_meta( '_extrachill_application_fee' ) );
		$this->assertSame( $key, $order->get_meta( '_extrachill_seller' ) );
		foreach ( array( '_artist_payouts', '_seller_payouts', '_extrachill_order_seller' ) as $retired ) {
			$this->assertFalse( $order->meta_exists( $retired ) );
		}

		$record = extrachill_shop_get_order_seller_record( $order );
		$this->assertSame( $this->seller, $record['seller'] );
		$this->assertSame( $this->account, $record['stripe_account'] );
		$this->assertSame( 25.0, $record['total'] );
		$this->assertSame( 2.0, $record['application_fee'] );
		$this->assertSame( 23.0, $record['seller_payout'] );
		$this->assertSame( $record, extrachill_shop_get_order_seller_payout( $order, $this->seller ) );
		$this->assertNull( extrachill_shop_get_order_seller_payout( $order, array( 'type' => 'promoter', 'id' => $this->seller['id'] ) ) );

		// The seller's order view.
		$view = extrachill_shop_ability_build_order_response( $order );
		$this->assertSame( 23.0, $view['seller_payout'] );
		$this->assertSame( 25.0, $view['order_total'] );
		$this->assertSame( '', $view['label_url'] );
		$this->assertSame( 'Shirt', $view['items'][0]['name'] );

		// Manual tracking lands in the shipment record, without a label.
		$view = extrachill_shop_ability_update_order_status( array( 'id' => $id, 'seller' => $this->seller, 'status' => 'processing', 'tracking_number' => '1ZMANUAL' ) );
		$this->assertSame( '1ZMANUAL', $view['tracking_number'] );
		$this->assertSame( '', $view['label_url'] );

		// Buying a label replaces the tracking and is read back everywhere.
		$shippo                                   = $this->connect_labels( $this->seller );
		$shippo->cost                             = '5.00';
		$shippo->label['label_url']               = 'https://labels.example/321.pdf';
		$shippo->label['tracking_number']         = '9400LABEL';
		$shippo->label['tracking_url_provider']   = 'https://track.example/9400LABEL';
		$order = $this->reload( $order );
		$order->update_meta_data( EXTRACHILL_SHOP_SHIPPING_HOLD_META, 500 );
		$order->save();
		$this->mail = array();
		$ability    = wp_get_ability( 'extrachill/shop-create-shipping-label' );
		$input      = array( 'order_id' => $id, 'seller' => $this->seller );
		$label      = $ability->execute( $input );
		$this->assertNotWPError( $label );
		$this->assertSame( 'https://labels.example/321.pdf', $label['label_url'] );
		$order = $this->reload( $order );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( 'tx_1', $order->get_meta( '_extrachill_shipment' )['transaction_id'] );

		$view = extrachill_shop_ability_build_order_response( $order );
		$this->assertSame( 'https://labels.example/321.pdf', $view['label_url'] );
		$this->assertSame( '9400LABEL', $view['tracking_number'] );

		$read = wp_get_ability( 'extrachill/shop-get-shipping-label' )->execute( $input );
		$this->assertTrue( $read['has_label'] );
		$this->assertSame( 'https://track.example/9400LABEL', $read['tracking_url'] );
		$this->assertSame( 'Ground Advantage', $read['service'] );
		$this->assertEqualsWithDelta( strtotime( current_time( 'mysql' ) ), strtotime( $read['purchased_at'] ), 60 );
		$this->assertArrayNotHasKey( 'transaction_id', $read );

		// A second purchase is a reprint of the stored label.
		$again = $ability->execute( $input );
		$this->assertTrue( $again['reprint'] );
		$this->assertSame( '9400LABEL', $again['tracking_number'] );
		$this->assertCount( 1, $shippo->sent( 'transactions' ) );

		// The label email links to the venue's own shop manager.
		$mail = array_values( array_filter( $this->mail, static fn( $mail ) => str_starts_with( $mail['subject'], 'Shipping Label Ready' ) ) );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( 'https://shop.extrachill.com/manage/?seller=' . $key, $mail[0]['message'] );

		// Another seller can read none of it.
		$other = $this->create_venue( 'Another Room' );
		$this->add_member( $other, $this->owner );
		$this->assertSame( 'order_not_found', wp_get_ability( 'extrachill/shop-get-shipping-label' )->execute( array( 'order_id' => $id, 'seller' => $other ) )->get_error_code() );
	}
}

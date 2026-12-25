<?php
/**
 * Seller refunds. Fee rates are covered by CommerceFeeTest.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class RefundAndCommissionTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	private array $artist;

	/** A paid direct-charge artist order: $20 of shirts and $5 of handling, with a $2 fee. */
	private function artist_order(): WC_Order {
		$this->artist = $this->create_artist( 'The Band' );
		$this->connect_seller( $this->artist, 'acct_artist' );
		$order = $this->add_order_fee( $this->create_order( $this->create_product( $this->artist ), 2, '0' ), '5' );
		return $this->paid( $order, 'pi_artist', 200 );
	}

	private function paid( WC_Order $order, string $intent, int $fee ): WC_Order {
		$order = $this->pay( $order, $intent );
		$this->assertSame( (string) $fee, $order->get_meta( '_extrachill_application_fee' ) );
		$this->stripe->fee = array( 'id' => 'fee_1', 'amount' => $fee, 'amount_refunded' => 0 );
		return $order;
	}

	private function remaining( WC_Order $order ): float {
		return (float) $this->reload( $order )->get_remaining_refund_amount();
	}

	private function seller_refund( WC_Order $order, ?array $seller = null, string $reason = '' ) {
		return extrachill_shop_refund_seller_portion( $this->reload( $order ), $seller ?? $this->artist, $reason );
	}

	public function test_seller_full_refund_is_one_direct_charge_refund(): void {
		$order = $this->artist_order();
		$this->assertSame(
			array(
				'success'       => true,
				'order_id'      => $order->get_id(),
				'refund_amount' => 25.0,
				'remaining'     => 0.0,
			),
			$this->seller_refund( $order )
		);
		$this->assertSame( 0.0, $this->remaining( $order ) );
		$this->assertTrue( $this->reload( $order )->get_refunds()[0]->get_refunded_payment() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
		$refund = $this->stripe->sent_refunds()[0];
		$this->assertSame( 'pi_artist', $refund['params']['payment_intent'] );
		$this->assertSame( 2500, $refund['params']['amount'] );
		$this->assertFalse( filter_var( $refund['params']['refund_application_fee'], FILTER_VALIDATE_BOOLEAN ) );
		$this->assertSame( 'acct_artist', $refund['account'] );
	}

	public function test_venue_refund_uses_order_seller_record_and_rounds_cents(): void {
		$order = $this->paid( $this->create_order( $this->create_product( $this->seller, '8.29' ), 1, '0' ), 'pi_venue', 83 );
		$this->assertTrue( $this->seller_refund( $order, $this->seller, 'Sold out' )['success'] );
		$row = $this->reload( $order )->get_refunds()[0];
		$this->assertSame( 8.29, (float) $row->get_amount() );
		$this->assertSame( 'Sold out', $row->get_reason() );
		$this->assertSame( 829, $this->stripe->sent_refunds()[0]['params']['amount'] );
		$this->assertSame( $this->account, $this->stripe->sent_refunds()[0]['account'] );
	}

	public function test_seller_refund_after_partial_refund_refunds_the_remainder(): void {
		$order = $this->artist_order();
		$this->assertNotWPError( $this->refund( $order, 10 ) );
		$this->assertSame( 15.0, $this->seller_refund( $order )['refund_amount'] );
		$this->assertSame( array( 1000, 1500 ), array_column( array_column( $this->stripe->sent_refunds(), 'params' ), 'amount' ) );
		$this->assertSame( 0.0, $this->remaining( $order ) );
	}

	public function test_second_refund_is_refused(): void {
		$order = $this->artist_order();
		$this->seller_refund( $order );
		$again = $this->seller_refund( $order );
		$this->assertWPError( $again );
		$this->assertSame( 'already_refunded', $again->get_error_code() );
		$this->assertCount( 1, $this->reload( $order )->get_refunds() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
	}

	public function test_failed_stripe_refund_leaves_order_refundable_and_retry_succeeds(): void {
		$order                 = $this->artist_order();
		$this->stripe->failing = array( 'POST refunds' );
		$this->assertSame( 'refund_failed', $this->seller_refund( $order )->get_error_code() );
		$this->assertSame( 25.0, $this->remaining( $order ) );

		$this->stripe->failing = array();
		$this->assertTrue( $this->seller_refund( $order )['success'] );
		$this->assertCount( 1, $this->reload( $order )->get_refunds() );
	}

	public function test_seller_not_on_order_is_refused(): void {
		$order = $this->artist_order();
		$this->assertSame( 'invalid_seller', $this->seller_refund( $order, array( 'type' => 'promoter', 'id' => 88 ) )->get_error_code() );
		$this->assertSame( array(), $this->reload( $order )->get_refunds() );
		$this->assertSame( array(), $this->stripe->sent_refunds() );
	}

	public function test_transfer_era_refund_code_is_gone(): void {
		$source = file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc/stripe/refunds.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( array( 'createReversal', '_stripe_transfers', '_seller_refunds', 'reverse_transfer' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $source );
		}
	}
}

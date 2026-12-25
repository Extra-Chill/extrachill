<?php
/**
 * Disputed ticket payments, on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\TicketFixtures;

require_once dirname( __DIR__ ) . '/Support/TicketFixtures.php';

final class TicketDisputeTest extends WP_UnitTestCase {
	use TicketFixtures;

	/** The dispute as Stripe reports it. */
	private function dispute_data( array $changes = array() ): array {
		return $changes + array(
			'id'             => 'dp_ticket',
			'object'         => 'dispute',
			'payment_intent' => 'pi_ticket',
			'metadata'       => array(),
		);
	}

	private function open_dispute() {
		return $this->stripe_event( 'charge.dispute.created', $this->dispute_data() );
	}

	private function close_dispute( string $status, int $amount = 2297 ) {
		return $this->stripe_event( 'charge.dispute.closed', $this->dispute_data( array( 'status' => $status, 'amount' => $amount ) ) );
	}

	/** Buy tickets, then dispute the payment. */
	private function disputed_order(): void {
		$this->buy();
		$this->assertTrue( $this->open_dispute() );
		$this->owner_requests = array();
	}

	/** Owner operations asked for, in order. */
	private function operations(): array {
		return array_map( static fn( $request ) => basename( $request['ability'] ), $this->owner_requests );
	}

	/** An order's last note. */
	private function last_note(): string {
		// Notes added within a second are ordered by ID.
		$notes = wc_get_order_notes( array( 'order_id' => $this->order()->get_id() ) );
		usort( $notes, static fn( $a, $b ) => $a->id <=> $b->id );
		return end( $notes )->content;
	}

	public function test_dispute_revokes_passes_once_and_blocks_refunds(): void {
		$this->buy();
		$this->owner_requests = array();
		$this->assertTrue( $this->open_dispute() );
		$this->assertTrue( $this->open_dispute() );
		$this->assertSame( array( 'revoke-ticket-passes' ), $this->operations() );
		$this->assertSame( 'dispute', $this->owner_requests[0]['input']['reason'] );
		$order = $this->order();
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'disputed', extrachill_shop_ticket_order_state( $order ) );
		$this->assertSame( 'dp_ticket', $order->get_meta( '_extrachill_dispute' ) );
		$this->assertSame( 'completed', $order->get_meta( EXTRACHILL_SHOP_DISPUTE_PRIOR_STATUS_META ) );
		$this->assertSame( 'ticket_disputed', $this->refund_tickets()->get_error_code() );
		$this->assertCount( 0, $this->stripe->sent_refunds() );
	}

	public function test_failed_dispute_revoke_is_retried(): void {
		$this->buy();
		$this->events_answers( 'revoke-ticket-passes', new WP_Error( 'owner_runtime_unavailable', 'Events unreachable.', array( 'status' => 503 ) ) );
		$this->assertSame( 'owner_runtime_unavailable', $this->open_dispute()->get_error_code() );
		$this->assertSame( 'completed', $this->order()->get_status() );
	}

	public function test_dispute_before_fulfilment_blocks_passes_even_when_closed_arrives_first(): void {
		$this->checkout();
		// Paid and disputed at Stripe before Shop heard of the payment.
		$this->paid_session( $this->session, array(), 'pi_ticket' );
		foreach ( array( $this->close_dispute( 'lost' ), $this->open_dispute() ) as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 409, $result->get_error_data()['status'] );
		}
		$this->stripe->intents['pi_ticket'] = array( 'latest_charge' => array( 'id' => 'ch_ticket', 'object' => 'charge', 'refunded' => false, 'disputed' => true ) );
		$this->stripe->disputes             = array( $this->dispute_data( array( 'status' => 'lost', 'amount' => 2297 ) ) );
		$result                             = $this->pay_session();
		$this->assertWPError( $result );
		$this->assertSame( 'ticket_charge_disputed', $result->get_error_code() );
		$lookups = $this->stripe->requests( 'GET disputes' );
		$this->assertCount( 1, $lookups );
		$this->assertSame( array( 'charge' => 'ch_ticket', 'limit' => 100 ), $lookups[0]['params'] );
		$this->assertSame( $this->account, $lookups[0]['account'] );
		$this->assertTrue( $this->close_dispute( 'lost' ) );
		$this->assertTrue( $this->open_dispute() );
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertSame( array( 22.97 ), $this->refunded_amounts( $this->order() ) );
		$this->assertCount( 0, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_won_dispute_resumes_fulfilment_for_a_pending_ticket_order(): void {
		$this->checkout();
		$this->stripe->intents['pi_ticket'] = array( 'latest_charge' => array( 'id' => 'ch_ticket', 'object' => 'charge', 'refunded' => false, 'disputed' => true ) );
		$this->stripe->disputes             = array( $this->dispute_data( array( 'status' => 'needs_response' ) ) );
		$this->assertWPError( $this->pay_session() );
		$this->assertTrue( $this->open_dispute() );
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( 'on-hold', $this->order()->get_status() );
		$this->assertCount( 0, $this->requests_to( 'issue-ticket-passes' ) );

		$this->stripe->disputes = array( $this->dispute_data( array( 'status' => 'won', 'amount' => 2297 ) ) );
		$this->assertTrue( $this->close_dispute( 'won' ) );
		$this->assertTrue( $this->close_dispute( 'won' ) );
		$this->assertSame( 'completed', $this->order()->get_status() );
		$this->assertCount( 1, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_won_ticket_dispute_restores_passes_and_unblocks_refunds(): void {
		$this->disputed_order();
		$this->assertTrue( $this->close_dispute( 'won' ) );
		$this->assertSame( array( 'restore-ticket-passes', 'notify-commerce-seller' ), $this->operations() );
		$this->assertSame(
			array(
				'order_reference' => $this->session,
				'reason'          => 'dispute',
				'email'           => 'buyer@example.com',
			),
			$this->owner_requests[0]['input'],
			'Only dispute-cancelled passes come back, emailed to the buyer.'
		);
		$seller = $this->owner_requests[1]['input'];
		$this->assertSame( $this->seller['id'], $seller['seller']['id'] );
		$this->assertSame( 'venue', $seller['seller']['type'] );
		$this->assertStringContainsString( 'settled in your favor', $seller['subject'] );
		$this->assertStringContainsString( 'passes work again', $seller['body_html'] );

		$order = $this->order();
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( 'dp_ticket:won', $order->get_meta( EXTRACHILL_SHOP_DISPUTE_OUTCOME_META ) );
		$this->assertSame( '', $order->get_meta( '_extrachill_dispute' ) );
		$notes = count( $this->notes( $order ) );
		$this->assertStringContainsString( '2 pass(es) cancelled by the dispute work again', $this->last_note() );

		// Replay: no second restore, so no second buyer email, and no second note.
		$this->owner_requests = array();
		$this->assertTrue( $this->close_dispute( 'won' ) );
		$this->assertSame( array(), $this->owner_requests );
		$this->assertCount( $notes, $this->notes( $order ) );

		// A late `created` for the same, now closed, dispute does not cancel them again.
		$this->assertTrue( $this->open_dispute() );
		$this->assertSame( array(), $this->owner_requests );
		$this->assertSame( 'completed', $this->order()->get_status() );

		// Refunds work again.
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
	}

	public function test_warning_closed_inquiry_counts_as_won(): void {
		$this->disputed_order();
		$this->assertTrue( $this->close_dispute( 'warning_closed' ) );
		$this->assertSame( 'restore-ticket-passes', $this->operations()[0] );
		$this->assertSame( 'completed', $this->order()->get_status() );
	}

	public function test_won_dispute_after_check_in_restores_nothing_but_unblocks_refunds(): void {
		$this->disputed_order();
		$this->events_answers( 'restore-ticket-passes', array( 'restored' => 0 ) );
		$this->assertTrue( $this->close_dispute( 'won' ) );
		$this->assertSame( 'completed', $this->order()->get_status() );
		$this->assertStringContainsString( 'No passes needed restoring', $this->last_note() );
		$this->assertStringNotContainsString( 'passes work again', $this->owner_requests[1]['input']['body_html'] );
	}

	public function test_failed_restore_is_retried_without_recording_the_outcome(): void {
		$this->disputed_order();
		$this->events_answers( 'restore-ticket-passes', new WP_Error( 'owner_runtime_unavailable', 'Events unreachable.', array( 'status' => 503 ) ) );
		$this->assertSame( 'owner_runtime_unavailable', $this->close_dispute( 'won' )->get_error_code() );

		$order = $this->order();
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( '', $order->get_meta( EXTRACHILL_SHOP_DISPUTE_OUTCOME_META ) );
	}

	public function test_lost_ticket_dispute_keeps_passes_cancelled_and_records_the_returned_money(): void {
		$this->disputed_order();
		$this->assertTrue( $this->close_dispute( 'lost' ) );
		$this->assertSame( array( 'record-checkout-ticket-sales', 'notify-commerce-seller' ), $this->operations() );
		$input = $this->owner_requests[0]['input'];
		$this->assertSame( 'dp_ticket', $input['external_report_id'] );
		$this->assertSame( -2297, $input['gross_minor'] );
		$this->assertSame( -2, $input['tickets_sold'] );
		$this->assertSame( 0, $input['fees_minor'], 'The platform fee is not returned on a lost dispute.' );
		$this->assertStringContainsString( 'dispute', $this->owner_requests[1]['input']['subject'] );

		$order = $this->order();
		$this->assertSame( 'dp_ticket:lost', $order->get_meta( EXTRACHILL_SHOP_DISPUTE_OUTCOME_META ) );
		// The bank returned the whole payment: a WooCommerce refund, tagged with the dispute.
		$this->assertSame( 'refunded', $order->get_status() );
		$this->assertSame( array( 22.97 ), $this->refunded_amounts( $order ) );
		$this->assertSame( 'dp_ticket', $order->get_refunds()[0]->get_meta( EXTRACHILL_SHOP_REFUND_ID_META ) );
		$this->assertFalse( $order->get_refunds()[0]->get_refunded_payment() );
		$this->assertStringContainsString( 'passes stay cancelled', $this->last_note() );
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets(), 'Already refunded by the bank.' );
		$this->assertCount( 0, $this->stripe->sent_refunds() );

		$this->owner_requests = array();
		$this->assertTrue( $this->close_dispute( 'lost' ) );
		$this->assertSame( array(), $this->owner_requests );
		$this->assertCount( 1, $this->refunded_amounts( $this->order() ) );
	}

	public function test_partly_lost_dispute_stays_on_hold_and_unrefundable(): void {
		$this->disputed_order();
		$this->assertTrue( $this->close_dispute( 'lost', 1000 ) );
		$order = $this->order();
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( array( 10.0 ), $this->refunded_amounts( $order ) );
		$this->assertSame( 'ticket_disputed', $this->refund_tickets()->get_error_code() );
		$this->assertCount( 0, $this->stripe->sent_refunds() );
	}
}

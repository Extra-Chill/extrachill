<?php
/**
 * Missed ticket webhooks and undelivered pass emails, on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\TicketFixtures;

require_once dirname( __DIR__ ) . '/Support/TicketFixtures.php';

final class TicketReconciliationTest extends WP_UnitTestCase {
	use TicketFixtures;

	private const NO_PAYMENTS = array(
		'fulfilled' => 0,
		'closed'    => 0,
		'open'      => 0,
		'failed'    => 0,
	);

	private const NO_EMAILS = array(
		'sent'      => 0,
		'failed'    => 0,
		'exhausted' => 0,
	);

	/** Age the order past the webhook grace period. */
	private function age_order(): void {
		$order = $this->order();
		$order->set_date_created( time() - HOUR_IN_SECONDS );
		$order->save();
	}

	/** The buyer paid, but the webhook never arrived. */
	private function missed_webhook(): void {
		$this->age_order();
		$this->paid_session( $this->session, array(), 'pi_ticket' );
	}

	/** Buy tickets whose pass emails Events could not send. */
	private function buy_without_emails( int $failed ): WC_Order {
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'issued', $failed ) );
		return $this->buy();
	}

	private function resend_answers( int $emailed, int $failed ): void {
		$this->events_answers( 'resend-ticket-pass-emails', array(
			'emailed' => $emailed,
			'failed'  => $failed,
		) );
	}

	private function assertNoted( string $text ): void {
		$this->assertStringContainsString( $text, implode( "\n", $this->notes( $this->order() ) ) );
	}

	public function test_reconciliation_fulfils_a_paid_order_whose_webhook_never_arrived(): void {
		$this->checkout();
		$this->missed_webhook();
		$this->assertSame( array( 'fulfilled' => 1 ) + self::NO_PAYMENTS, extrachill_shop_reconcile_pending_ticket_orders() );
		$order = $this->order();
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( 'pi_ticket', $order->get_meta( '_extrachill_payment_intent' ) );
		$this->assertSame( $this->session, $order->get_meta( EXTRACHILL_SHOP_TICKET_RECONCILED_META ) );
		$this->assertNoted( 'never completed fulfilment' );
		// The Session is read on the seller's account, as the webhook would carry it.
		$this->assertSame( $this->account, $this->stripe->requests( 'GET checkout/sessions/' . $this->session )[0]['account'] );
		$issue = $this->requests_to( 'issue-ticket-passes' );
		$this->assertCount( 1, $issue );
		$this->assertSame( $this->session, $issue[0]['input']['idempotency_key'] );
		$this->assertSame( 'buyer@example.com', $issue[0]['input']['email'] );
		// A late webhook after reconciliation is a no-op.
		$count = count( $this->owner_requests );
		$this->assertTrue( $this->pay_session() );
		$this->assertCount( $count, $this->owner_requests );
		$this->assertSame( array( $order->get_id() ), $this->payments );
		// Completed orders drop out of the next run.
		$this->assertSame( 0, extrachill_shop_reconcile_pending_ticket_orders()['fulfilled'] );
	}

	public function test_reconciliation_leaves_recent_and_open_sessions_alone(): void {
		$this->checkout();
		$queries = array();
		add_filter(
			'woocommerce_order_query_args',
			static function ( array $args ) use ( &$queries ): array {
				$queries[] = $args;
				return $args;
			}
		);
		// Inside the grace period the webhook still has time; Stripe is not asked.
		$this->assertSame( self::NO_PAYMENTS, extrachill_shop_reconcile_pending_ticket_orders() );
		$this->assertSame( array(), $this->stripe->requests( 'GET checkout/sessions/' . $this->session ) );
		$query = $queries[0];
		$this->assertSame( array( 'wc-pending' ), $query['status'] );
		$this->assertSame( EXTRACHILL_SHOP_TICKET_RECONCILE_BATCH, $query['limit'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\.\.\d+$/', $query['date_created'] );
		$this->assertContains( array(
			'key'   => EXTRACHILL_SHOP_ORDER_KIND_META,
			'value' => EXTRACHILL_SHOP_TICKET_KIND,
		), $query['meta_query'] );

		$this->age_order();
		$this->assertSame( 1, extrachill_shop_reconcile_pending_ticket_orders()['open'] );
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertSame( array(), $this->requests_to( 'issue-ticket-passes' ) );
		// Too old to reconcile: left for an operator.
		$this->assertSame( 0, extrachill_shop_reconcile_pending_ticket_orders( time() + 30 * DAY_IN_SECONDS )['open'] );
	}

	public function test_reconciliation_cancels_an_order_whose_session_expired_unpaid(): void {
		$this->checkout();
		$this->age_order();
		$this->stripe->sessions[ $this->session ]['status'] = 'expired';
		$this->assertSame( 1, extrachill_shop_reconcile_pending_ticket_orders()['closed'] );
		$this->assertSame( 'cancelled', $this->order()->get_status() );
		$this->assertSame( 'expired', extrachill_shop_ticket_order_state( $this->order() ) );
		$this->assertSame( array(), $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_reconciliation_failures_are_retried_on_the_next_run(): void {
		$this->checkout();
		$this->missed_webhook();
		$this->stripe->failing = array( 'GET checkout/sessions/' );
		$this->assertSame( 1, extrachill_shop_reconcile_pending_ticket_orders()['failed'] );
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->stripe->failing = array();
		// Events is down: the order stays pending with the payment stored.
		$this->events_answers( 'issue-ticket-passes', new WP_Error( 'owner_unavailable', 'Down.', array( 'status' => 503 ) ) );
		$this->assertSame( 1, extrachill_shop_reconcile_pending_ticket_orders()['failed'] );
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertSame( 'pi_ticket', $this->order()->get_meta( '_extrachill_payment_intent' ) );
		$this->events_answers( 'issue-ticket-passes', $this->issued() );
		$this->assertSame( 1, extrachill_shop_reconcile_pending_ticket_orders()['fulfilled'] );
		$this->assertSame( 'completed', $this->order()->get_status() );
	}

	public function test_reconciliation_of_a_refunded_charge_does_not_issue_passes(): void {
		$this->checkout();
		$this->missed_webhook();
		$this->stripe->intents['pi_ticket'] = array( 'latest_charge' => $this->refunded_charge() );
		extrachill_shop_reconcile_pending_ticket_orders();
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertCount( 0, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_reconciliation_of_a_sold_out_show_refunds_instead_of_issuing(): void {
		$this->checkout();
		$this->missed_webhook();
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'sold_out' ) );
		$this->assertSame( 1, extrachill_shop_reconcile_pending_ticket_orders()['fulfilled'] );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
		$this->assertSame( 'refunded', $this->order()->get_status() );
	}

	public function test_undelivered_pass_emails_are_flagged_and_retried_until_sent(): void {
		$order = $this->buy_without_emails( 2 );
		$this->assertSame( 'completed', $order->get_status(), 'The passes exist, so the order is issued.' );
		$this->assertSame( '1', $order->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META ) );
		$this->resend_answers( 0, 2 );
		$this->assertSame( array( 'sent' => 0, 'failed' => 1, 'exhausted' => 0 ), extrachill_shop_retry_ticket_pass_emails() );
		$this->assertSame( '1', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_ATTEMPTS_META ) );
		$this->resend_answers( 2, 0 );
		$this->assertSame( array( 'sent' => 1, 'failed' => 0, 'exhausted' => 0 ), extrachill_shop_retry_ticket_pass_emails() );
		$resend = $this->requests_to( 'resend-ticket-pass-emails' );
		$this->assertCount( 2, $resend );
		$this->assertSame( array(
			'order_reference' => $this->session,
			'email'           => 'buyer@example.com',
		), $resend[1]['input'] );
		$this->assertSame( 'extrachill.events.tickets', $resend[1]['service'] );
		$order = $this->order();
		$this->assertSame( '', $order->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META ) );
		$this->assertSame( '', $order->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_ATTEMPTS_META ) );
		$this->assertNoted( 'Re-sent 2 pass email(s)' );
		// Nothing left to retry.
		$this->assertSame( self::NO_EMAILS, extrachill_shop_retry_ticket_pass_emails() );
		$this->assertCount( 2, $this->requests_to( 'resend-ticket-pass-emails' ) );
	}

	public function test_delivered_pass_emails_are_not_retried(): void {
		$order = $this->buy();
		$this->assertSame( '', $order->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META ) );
		do_action( EXTRACHILL_SHOP_TICKET_RECONCILE_HOOK );
		$this->assertSame( array( 'payments' => self::NO_PAYMENTS, 'emails' => self::NO_EMAILS ), extrachill_shop_run_ticket_reconciliation() );
		$this->assertSame( array(), $this->requests_to( 'resend-ticket-pass-emails' ) );
	}

	public function test_pass_email_retries_are_bounded(): void {
		$this->buy_without_emails( 1 );
		$this->events_answers( 'resend-ticket-pass-emails', new WP_Error( 'owner_unavailable', 'Down.', array( 'status' => 503 ) ) );
		for ( $i = 1; $i < EXTRACHILL_SHOP_TICKET_PASS_EMAIL_MAX_ATTEMPTS; $i++ ) {
			$this->assertSame( 1, extrachill_shop_retry_ticket_pass_emails()['failed'] );
		}
		$this->assertSame( 1, extrachill_shop_retry_ticket_pass_emails()['exhausted'] );
		$this->assertSame( 'exhausted', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META ) );
		$this->assertNoted( 'manually' );
		$this->assertSame( self::NO_EMAILS, extrachill_shop_retry_ticket_pass_emails(), 'An exhausted order is not retried again.' );
		$this->assertCount( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_MAX_ATTEMPTS, $this->requests_to( 'resend-ticket-pass-emails' ) );
	}

	public function test_refunded_orders_stop_pass_email_retries(): void {
		$this->buy_without_emails( 2 );
		// Refunded orders are not queried; a refund_pending order has no active passes left.
		$this->change_order( $this->session, array(), 'refunded' );
		$this->assertSame( self::NO_EMAILS, extrachill_shop_retry_ticket_pass_emails() );
		$this->change_order( $this->session, array(), 'completed' );
		$this->resend_answers( 0, 0 );
		$this->assertSame( 1, extrachill_shop_retry_ticket_pass_emails()['sent'] );
		$this->assertSame( '', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META ) );
		$this->assertNoted( 'No active passes' );
	}

	public function test_won_dispute_restore_emails_clear_a_pending_pass_email_retry(): void {
		$this->buy();
		$dispute = array(
			'id'             => 'dp_ticket',
			'object'         => 'dispute',
			'payment_intent' => 'pi_ticket',
			'amount'         => 2297,
			'metadata'       => array(),
		);
		$this->assertTrue( $this->stripe_event( 'charge.dispute.created', $dispute ) );
		$this->change_order( $this->session, array(
			EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META  => '1',
			EXTRACHILL_SHOP_TICKET_PASS_EMAIL_ATTEMPTS_META => '3',
		) );
		$this->assertTrue( $this->stripe_event( 'charge.dispute.closed', $dispute + array( 'status' => 'won' ) ) );
		$this->assertSame( '', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META ) );
		$this->assertSame( '', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_ATTEMPTS_META ) );
	}

	public function test_reconciliation_is_scheduled_once_with_action_scheduler(): void {
		as_unschedule_all_actions( EXTRACHILL_SHOP_TICKET_RECONCILE_HOOK );
		$this->assertTrue( extrachill_shop_schedule_ticket_reconciliation() );
		$this->assertTrue( extrachill_shop_schedule_ticket_reconciliation() );
		$actions = array_values( as_get_scheduled_actions( array(
			'hook'   => EXTRACHILL_SHOP_TICKET_RECONCILE_HOOK,
			'status' => ActionScheduler_Store::STATUS_PENDING,
		) ) );
		$this->assertCount( 1, $actions );
		$this->assertSame( EXTRACHILL_SHOP_TICKET_RECONCILE_INTERVAL, (int) $actions[0]->get_schedule()->get_recurrence() );
		$this->assertSame( array(), $actions[0]->get_args() );
		$this->assertSame( EXTRACHILL_SHOP_TICKET_RECONCILE_GROUP, $actions[0]->get_group() );
	}
}

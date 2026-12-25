<?php
/**
 * Ticket fulfilment and refunds, on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\TicketFixtures;

require_once dirname( __DIR__ ) . '/Support/TicketFixtures.php';

final class TicketFulfilmentTest extends WP_UnitTestCase {
	use TicketFixtures;

	public function test_checkout_and_refund_observations(): void {
		$this->buy();
		$this->refund_tickets();
		$calls = $this->requests_to( 'record-checkout-ticket-sales' );
		$this->assertCount( 2, $calls );
		$this->assertSame( array( 'POST', 'POST' ), array_column( $calls, 'method' ) );
		$this->assertSame( $this->session, $calls[0]['input']['external_report_id'] );
		$this->assertSame( 2297, $calls[0]['input']['gross_minor'] );
		$this->assertSame( 200, $calls[0]['input']['fees_minor'] );
		$this->assertSame( 're_test_1', $calls[1]['input']['external_report_id'] );
		$this->assertSame( -2297, $calls[1]['input']['gross_minor'] );
		$this->assertSame( -200, $calls[1]['input']['fees_minor'] );
		$this->assertSame( -2, $calls[1]['input']['tickets_sold'] );
	}

	public function test_fulfilment_completes_the_order_and_stores_the_payment(): void {
		$order = $this->buy();
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( array( $order->get_id() ), $this->payments );
		$this->assertNotNull( $order->get_date_paid() );
		$this->assertSame( 'pi_ticket', $order->get_meta( '_extrachill_payment_intent' ) );
		$this->assertSame( 'pi_ticket', $order->get_transaction_id() );
		$this->assertSame( 'issued', extrachill_shop_ticket_order_state( $order ) );
	}

	public function test_full_refund_returns_the_service_fee_and_the_application_fee(): void {
		$this->buy();
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets() );
		$sent   = $this->stripe->sent_refunds()[0];
		$params = $sent['params'];
		// No amount: the whole charge, tickets plus Service fee, goes back to the buyer.
		$this->assertArrayNotHasKey( 'amount', $params );
		$this->assertSame( 'pi_ticket', $params['payment_intent'] );
		$this->assertSame( 'true', $params['refund_application_fee'] );
		$this->assertSame( '200', $params['metadata']['application_fee_minor'] );
		$this->assertSame( $this->account, $sent['account'] );
		$calls  = $this->requests_to( 'record-checkout-ticket-sales' );
		$refund = end( $calls )['input'];
		$this->assertSame( -2297, $refund['gross_minor'] );
		$this->assertSame( -200, $refund['fees_minor'] );
		$this->assertSame( -2, $refund['tickets_sold'], 'A refund of the whole charge, fee included, cancels the tickets.' );
		$this->assertSame( array( 22.97 ), $this->refunded_amounts( $this->order() ) );
	}

	public function test_refund_everyone_refunds_each_order_in_full(): void {
		$this->checkout();
		$this->checkout( array( 'quantity' => 4 ) );
		$this->checkout();
		foreach ( array( 'cs_test_1', 'cs_test_2' ) as $reference ) {
			$this->mark_paid( $reference, 'pi_' . $reference );
		}
		$this->assertSame( 4563, extrachill_shop_ticket_order_amounts( $this->order( 'cs_test_2' ) )['total_minor'] );
		$this->assertSame( 400, extrachill_shop_ticket_order_amounts( $this->order( 'cs_test_2' ) )['application_fee_minor'] );
		$unpaid = $this->order( 'cs_test_3' );
		$this->assertSame( 'pending', $unpaid->get_status() );
		$this->assertSame( '', $unpaid->get_meta( '_extrachill_payment_intent' ) );
		$this->assertNotContains( $unpaid->get_id(), array_map( static fn( $order ) => $order->get_id(), extrachill_shop_get_event_ticket_orders( $this->event ) ) );
		$queries = array();
		add_filter(
			'woocommerce_order_query_args',
			static function ( array $args ) use ( &$queries ): array {
				$queries[] = $args;
				return $args;
			}
		);
		$this->assertSame( 2, $this->refund_show()['refunded'] );
		$refunds = array_column( $this->stripe->sent_refunds(), 'params' );
		$this->assertCount( 2, $refunds );
		foreach ( $refunds as $refund ) {
			$this->assertArrayNotHasKey( 'amount', $refund );
			$this->assertSame( 'true', $refund['refund_application_fee'] );
		}
		$this->assertEqualsCanonicalizing( array( '200', '400' ), array_column( array_column( $refunds, 'metadata' ), 'application_fee_minor' ) );
		$this->assertSame( 'refunded', $this->order( 'cs_test_1' )->get_status() );
		$this->assertSame( 'refunded', $this->order( 'cs_test_2' )->get_status() );
		$this->assertSame( 'pending', $this->order( 'cs_test_3' )->get_status() );
		// The show's orders come from an event + status query, never a scan.
		// Pending and failed orders can have a captured payment before fulfilment.
		$query = current( array_filter( $queries, static fn( $args ) => array( 'wc-processing', 'wc-completed', 'wc-pending', 'wc-failed' ) === ( $args['status'] ?? null ) ) );
		$this->assertIsArray( $query );
		$this->assertContains( array(
			'key'   => EXTRACHILL_SHOP_TICKET_EVENT_META,
			'value' => (string) $this->event,
		), $query['meta_query'] );
	}

	public function test_fulfilment_replay_and_service_identity(): void {
		$this->buy();
		$count = count( $this->owner_requests );
		$this->assertTrue( $this->pay_session() );
		$this->assertCount( $count, $this->owner_requests );
		$call = end( $this->owner_requests );
		$this->assertSame( 'extrachill/issue-ticket-passes', $call['ability'] );
		$this->assertSame( 0, $call['user'] );
		$this->assertSame( 'extrachill.events.tickets', $call['service'], 'Signed as the ticket service.' );
		$this->assertSame( $this->session, $call['input']['idempotency_key'] );
		$this->assertCount( 1, $this->payments );
	}

	/** @dataProvider held_pass_statuses */
	public function test_sold_out_duplicate_with_existing_passes_never_refunds( string $status ): void {
		$this->checkout();
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'sold_out' ) );
		$this->events_answers( 'get-ticket-order-status', array(
			'event_id'     => $this->event,
			'passes'       => array(
				array(
					'code'   => 'pass',
					'status' => $status,
				),
			),
			'any_redeemed' => false,
			'refundable'   => true,
		) );
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( 'completed', $this->order()->get_status() );
		$this->assertTrue( $this->pay_session() );
		$this->assertCount( 0, $this->stripe->sent_refunds() );
	}

	public static function held_pass_statuses(): array {
		return array(
			'active'   => array( 'active' ),
			'redeemed' => array( 'redeemed' ),
		);
	}

	public function test_sold_out_status_lookup_failure_retries_without_refund(): void {
		$this->checkout();
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'sold_out' ) );
		$this->events_answers( 'get-ticket-order-status', new WP_Error( 'events_unavailable', 'Retry later.', array( 'status' => 503 ) ) );
		$this->assertSame( 'events_unavailable', $this->pay_session()->get_error_code() );
		$this->assertCount( 0, $this->stripe->sent_refunds() );
		$this->assertSame( 'pending', $this->order()->get_status() );
	}

	public function test_sold_out_failed_refund_retry_does_not_issue_again(): void {
		$this->checkout();
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'sold_out' ) );
		$this->stripe->failing = array( 'POST refunds' );
		$this->assertSame( 'ticket_refund_failed', $this->pay_session()->get_error_code() );
		$this->assertSame( 'sold_out', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META ) );
		$this->stripe->failing = array();
		$this->events_answers( 'issue-ticket-passes', $this->issued() );
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertCount( 1, $this->requests_to( 'issue-ticket-passes' ) );
		$this->assertSame( array(), $this->payments );
	}

	public function test_sold_out_auto_refund_and_replay(): void {
		$this->checkout();
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'sold_out' ) );
		$this->assertTrue( $this->pay_session() );
		$this->pay_session();
		$refunds = $this->stripe->sent_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( 'true', $refunds[0]['params']['refund_application_fee'] );
		$this->assertSame( $this->account, $refunds[0]['account'] );
		$order = $this->order();
		$this->assertSame( 'sold_out', $order->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_REASON_META ) );
		// Never issued, so never paid in WooCommerce: straight from pending to refunded.
		$this->assertSame( 'refunded', $order->get_status() );
		$this->assertSame( array(), $this->payments );
		$this->assertSame( array( 22.97 ), $this->refunded_amounts( $order ) );
		$this->assertSame( 're_test_1', $order->get_refunds()[0]->get_meta( EXTRACHILL_SHOP_REFUND_ID_META ) );
	}

	public function test_invalid_ticket_purchase_refunds_and_retries_the_refund_not_issuance(): void {
		$this->checkout();
		$this->events_answers( 'issue-ticket-passes', new WP_Error( 'invalid_ticket_purchase', 'Invalid purchase.', array( 'status' => 400 ) ) );
		$this->stripe->failing = array( 'POST refunds' );
		$this->assertSame( 'ticket_refund_failed', $this->pay_session()->get_error_code() );
		$this->assertSame( 'issuance_failed', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META ) );

		$this->stripe->failing = array();
		$this->assertTrue( $this->pay_session() );
		$this->assertTrue( $this->pay_session() );
		$this->assertCount( 1, $this->requests_to( 'issue-ticket-passes' ) );
		$this->assertCount( 2, $this->stripe->sent_refunds(), 'The refused refund and its retry.' );
		$this->assertSame( array( 'pi_ticket' ), $this->stripe->refunded );
		$this->assertSame( 'true', $this->stripe->sent_refunds()[1]['params']['refund_application_fee'] );
		$this->assertSame( 'issuance_failed', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_REASON_META ) );
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertSame( array( 22.97 ), $this->refunded_amounts( $this->order() ) );
	}

	public function test_nonterminal_issuance_errors_remain_retryable(): void {
		$this->checkout();
		foreach ( array( 403, 429, 503 ) as $status ) {
			$this->events_answers( 'issue-ticket-passes', new WP_Error( 'events_unavailable', 'Retry later.', array( 'status' => $status ) ) );
			$result = $this->pay_session();
			$this->assertWPError( $result );
			$this->assertSame( 'events_unavailable', $result->get_error_code() );
			$this->assertSame( $status, $result->get_error_data()['status'] );
		}
		$this->assertCount( 0, $this->stripe->sent_refunds() );
		$this->assertSame( 'pending', $this->order()->get_status() );
	}

	public function test_refund_refused_after_check_in_then_allowed_before(): void {
		$this->buy();
		$this->redeemed = true;
		$this->assertSame( 'ticket_already_redeemed', $this->refund_tickets()->get_error_code() );
		$this->assertCount( 0, $this->stripe->sent_refunds() );
		$this->redeemed = false;
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
	}

	public function test_failed_refund_can_be_retried(): void {
		$this->buy();
		$this->stripe->failing = array( 'POST refunds' );
		$this->assertSame( 'ticket_refund_failed', $this->refund_tickets()->get_error_code() );
		$this->assertSame( 'refund_pending', extrachill_shop_ticket_order_state( $this->order() ) );
		$this->assertSame( array(), $this->refunded_amounts( $this->order() ), 'Nothing is recorded until the refund succeeds.' );
		$this->stripe->failing = array();
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets() );
		// Stripe would replay the refusal under the first key; the retry gets its own.
		$this->assertSame( array( 'ticket-refund-cs_test_1-1', 'ticket-refund-cs_test_1-2' ), array_column( $this->stripe->sent_refunds(), 'key' ) );
		$this->assertSame( array( 'pi_ticket' ), $this->stripe->refunded );
		$this->assertSame( '2', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_ATTEMPTS_META ) );
		$this->assertSame( 'refunded', extrachill_shop_ticket_order_state( $this->order() ) );
		$this->assertSame( '', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META ) );
	}

	public function test_wrong_account_and_unpaid_sessions_do_not_issue(): void {
		$this->checkout();
		$paid = $this->paid_session( $this->session, array(), 'pi_ticket' );
		$this->assertSame( 'ticket_account_mismatch', $this->stripe_event( 'checkout.session.completed', $paid, 'acct_other' )->get_error_code() );
		$this->assertTrue( $this->stripe_event( 'checkout.session.completed', array( 'payment_status' => 'unpaid' ) + $paid ) );
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertSame( array(), $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_source_grants_are_bounded(): void {
		add_filter( 'extrachill_shop_ticket_service_assertion_keys', static fn() => array( 'test' => 'secret' ) );
		add_filter( 'extrachill_shop_ticket_service_assertion_active_key_id', static fn() => 'test' );
		$grants = extrachill_shop_register_ticket_source_grants( array() );
		$this->assertCount( 9, $grants );
		foreach ( $grants as $grant ) {
			$this->assertSame( 'events.extrachill.com', $grant['target_host'] );
			$this->assertSame( 'extrachill/events:tickets', $grant['scope'] );
		}
		$this->assertSame( 'owner_runtime_unavailable', extrachill_shop_execute_ticket_owner_ability( 'delete-event', array() )->get_error_code() );
	}

	public function test_refund_webhook_after_check_in_is_acknowledged(): void {
		$this->buy();
		$this->redeemed = true;
		$result         = null;
		$log            = $this->logged( function () use ( &$result ): void {
			$result = $this->charge_refunded();
		} );
		$this->assertTrue( $result );
		$this->assertStringContainsString( 'ticket refund after check-in: order ' . $this->order()->get_id(), $log );
	}

	public function test_refund_webhook_revokes_and_non_ticket_routes_normally(): void {
		$this->buy();
		$this->assertTrue( $this->charge_refunded() );
		$this->assertSame( 'extrachill/revoke-ticket-passes', end( $this->owner_requests )['ability'] );
		$this->assertTrue( $this->stripe_event( 'payment_intent.succeeded', array( 'object' => 'payment_intent', 'metadata' => array() ), '' ) );
	}

	public function test_refund_before_fulfilment_is_retried_and_never_issues_passes(): void {
		$this->checkout();
		// Paid and refunded at Stripe before Shop heard of the payment.
		$this->paid_session( $this->session, array(), 'pi_ticket' );
		$result = $this->charge_refunded();
		$this->assertWPError( $result );
		$this->assertSame( 'ticket_order_not_found', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $this->account, $this->stripe->requests( 'GET payment_intents/pi_ticket' )[0]['account'] );
		$this->assertSame( '', $this->order()->get_meta( '_extrachill_payment_intent' ) );

		$this->stripe->intents['pi_ticket'] = array( 'latest_charge' => $this->refunded_charge() );
		$this->assertTrue( $this->pay_session() );
		$this->assertTrue( $this->charge_refunded() );
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertSame( array( 22.97 ), $this->refunded_amounts( $this->order() ) );
		$this->assertCount( 0, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_payment_intent_lookup_failure_does_not_acknowledge_refund_or_issue_passes(): void {
		$this->checkout();
		$this->stripe->failing = array( 'GET payment_intents/' );
		foreach ( array( $this->charge_refunded(), $this->pay_session() ) as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 502, $result->get_error_data()['status'] );
		}
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertCount( 0, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_zero_decimal_currency_keeps_whole_yen_from_stripe_to_woocommerce(): void {
		$this->offer['currency']    = 'jpy';
		$this->offer['price_minor'] = 2000;
		$preview                    = extrachill_shop_get_ticket_checkout_prices( array( 'event' => $this->event ) );
		$this->assertSame( 'jpy', $preview['currency'] );
		$price = $preview['prices'][1];
		$this->assertSame( 4000, $price['subtotal_minor'], 'Two ¥2,000 tickets.' );

		$this->checkout( array( 'expected_price' => $price['price_key'] ) );
		$items = $this->last_session()['line_items'];
		$this->assertSame( 'jpy', $items[0]['price_data']['currency'] );
		$this->assertSame( 2000, $items[0]['price_data']['unit_amount'], 'Stripe takes yen, not hundredths of a yen.' );
		$this->assertSame( $price['service_fee_minor'], $items[1]['price_data']['unit_amount'] );

		$order = $this->order();
		$this->assertSame( 'JPY', $order->get_currency() );
		$this->assertSame( 4000.0, (float) current( $order->get_items( 'line_item' ) )->get_total() );
		$this->assertSame( (float) $price['service_fee_minor'], (float) current( $order->get_items( 'fee' ) )->get_total() );
		$this->assertSame( (float) $price['total_minor'], (float) $order->get_total() );
		$this->assertSame( $price['total_minor'], extrachill_shop_ticket_order_amounts( $order )['total_minor'] );

		$this->mark_paid( $this->session, 'pi_jpy' );
		$this->assertTrue( extrachill_shop_record_ticket_refund( $this->order(), 're_jpy', 500, 'Partial refund' ) );
		$order = $this->order();
		$this->assertSame( array( 500.0 ), $this->refunded_amounts( $order ), 'A ¥500 refund, not ¥5.' );
		$this->assertSame( 500, extrachill_shop_ticket_order_report_row( $order )['refunded_minor'] );
		$this->assertSame( 0, extrachill_shop_ticket_sales_totals( array( $order ) )[0]['currency_exponent'] );
	}

	public function test_partial_dashboard_refund_records_money_and_keeps_passes(): void {
		$this->buy();
		$charge             = $this->refunded_charge( array( 'refunded' => false ) );
		$charge['refunds']['data'][0]['amount'] = 500;
		$this->owner_requests                   = array();
		$this->assertTrue( $this->charge_refunded( $charge ) );
		$this->assertCount( 1, $this->owner_requests );
		$this->assertSame( 'extrachill/record-checkout-ticket-sales', $this->owner_requests[0]['ability'] );
		$this->assertSame( -500, $this->owner_requests[0]['input']['gross_minor'] );
		$this->assertSame( 0, $this->owner_requests[0]['input']['tickets_sold'] );
		$order = $this->order();
		$this->assertSame( 'completed', $order->get_status() );
		// Recorded as a $5 WooCommerce refund, without calling Stripe again.
		$this->assertSame( array( 5.0 ), $this->refunded_amounts( $order ) );
		$this->assertFalse( $order->get_refunds()[0]->get_refunded_payment() );
		$this->assertCount( 0, $this->stripe->sent_refunds() );
		// A replay records nothing new.
		$this->assertTrue( $this->charge_refunded( $charge ) );
		$this->assertSame( array( 5.0 ), $this->refunded_amounts( $this->order() ) );
	}

	public function test_show_refund_refunds_open_orders_and_counts_check_ins(): void {
		$this->buy();
		// A paid order for another show and an abandoned checkout for this one.
		$show       = $this->event;
		$other_show = $show + 1;

		$this->offer['event_id'] = $other_show;
		$this->checkout();
		$this->mark_paid( 'cs_test_2', 'pi_other' );
		$this->offer['event_id'] = $show;
		$this->checkout();
		$this->assertSame( array(
			'refunded'   => 1,
			'checked_in' => 0,
			'failed'     => 0,
		), $this->refund_show() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
		$this->assertSame( 'completed', $this->order( 'cs_test_2' )->get_status() );
		$this->assertSame( 'pending', $this->order( 'cs_test_3' )->get_status() );
		// Running it again finds nothing left to refund.
		$this->assertSame( array(
			'refunded'   => 0,
			'checked_in' => 0,
			'failed'     => 0,
		), $this->refund_show() );
		// An order someone checked in on is counted, never refunded.
		$this->redeemed = true;
		$this->event    = $other_show;
		$this->assertSame( array(
			'refunded'   => 0,
			'checked_in' => 1,
			'failed'     => 0,
		), $this->refund_show() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
	}

	public function test_open_session_paid_after_show_cancellation_is_refunded_without_active_passes(): void {
		$this->checkout();
		$this->assertSame( 'pending', $this->order()->get_status() );

		// What Events answers after cancelling an unpublished show.
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'show_unavailable' ) );
		$this->events_answers( 'get-event-ticket-offer', new WP_Error( 'event_not_found', 'Unpublished.', array( 'status' => 404 ) ) );
		$input = array( 'event_id' => $this->event );
		$this->assertTrue( $this->as_user( $this->owner, static fn() => extrachill_shop_event_ticket_refund_permission( $input ) ) );
		$this->assertSame( array( 'refunded' => 0, 'checked_in' => 0, 'failed' => 0 ), $this->refund_show() );
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertSame( 'show_unavailable', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_REASON_META ) );
		$this->assertCount( 1, $this->requests_to( 'revoke-ticket-passes' ) );
		$this->assertSame( array( 22.97 ), $this->refunded_amounts( $this->order() ) );
		$report = extrachill_shop_get_event_ticket_order_report( $input );
		$this->assertSame( 'refunded', $report['orders'][0]['state'] );
		$this->assertTrue( $this->pay_session() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
		$this->assertCount( 1, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_unavailable_show_refund_retries_even_if_the_show_reopens(): void {
		$this->checkout();
		$this->events_answers( 'issue-ticket-passes', $this->issued( 'show_unavailable' ) );
		$this->stripe->failing = array( 'POST refunds' );
		$this->assertSame( 'ticket_refund_failed', $this->pay_session()->get_error_code() );
		$this->assertSame( 'show_unavailable', $this->order()->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META ) );
		$this->events_answers( 'issue-ticket-passes', $this->issued() );
		$this->stripe->failing = array();
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertCount( 1, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_show_refund_includes_paid_orders_still_pending_fulfilment(): void {
		$this->checkout();
		$this->paid_session( $this->session, array(), 'pi_ticket' );
		$this->change_order( $this->session, array( '_extrachill_payment_intent' => 'pi_ticket' ) );
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertSame( array( 'refunded' => 1, 'checked_in' => 0, 'failed' => 0 ), $this->refund_show() );
		$this->assertSame( 'refunded', $this->order()->get_status() );
		$this->assertTrue( $this->pay_session() );
		$this->assertCount( 1, $this->stripe->sent_refunds() );
		$this->assertCount( 0, $this->requests_to( 'issue-ticket-passes' ) );
	}

	public function test_show_refund_requires_seller_finance_authority(): void {
		$this->buy();
		// Someone on the venue's team, but not an owner of its finances.
		$member = self::factory()->user->create();
		$this->add_member( $this->seller, $member, false );
		foreach ( array( $member, $this->buyer ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertSame( 'cannot_manage_seller', extrachill_shop_refund_event_ticket_orders( array( 'event_id' => $this->event ) )->get_error_code() );
			$this->assertSame( 'cannot_manage_seller', extrachill_shop_refund_ticket_order( array( 'order_reference' => $this->session ) )->get_error_code() );
		}
		$this->assertCount( 0, $this->stripe->sent_refunds() );
		$this->assertSame( 'completed', $this->order()->get_status() );
	}
}

<?php
/**
 * Ticket fees, checkout and cancellation, on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\TicketFixtures;

require_once dirname( __DIR__ ) . '/Support/TicketFixtures.php';

final class TicketCheckoutTest extends WP_UnitTestCase {
	use TicketFixtures;

	public function test_fee_math_and_defaults(): void {
		// Shipped defaults: $1 per ticket plus the 2.9% + 30¢ processing estimate.
		$this->assertSame( array(
			'buyer_fee'       => 194,
			'application_fee' => 100,
		), extrachill_commerce_fee( 'extrachill_ticket', 2000, $this->seller, 1 ) );
		$this->assertSame( array(
			'buyer_fee'       => 682,
			'application_fee' => 400,
		), extrachill_commerce_fee( 'extrachill_ticket', 8000, $this->seller, 4 ) );
		// Older settings still apply on top: per-order fee, buyer percent, seller percent.
		$this->set_fees( array(
			'ticket_buyer_fee_per_ticket_minor' => 0,
			'ticket_buyer_fee_flat_minor'       => 100,
			'ticket_buyer_fee_percent'          => 3,
			'ticket_percent'                    => 5,
			'ticket_processing_percent'         => 0,
			'ticket_processing_fixed_minor'     => 0,
		) );
		$this->assertSame( array(
			'buyer_fee'       => 160,
			'application_fee' => 260,
		), extrachill_commerce_fee( 'extrachill_ticket', 2000, $this->seller ) );
		// Everything off: no fee at all.
		$this->set_fees( array(
			'ticket_buyer_fee_per_ticket_minor' => 0,
			'ticket_processing_percent'         => 0,
			'ticket_processing_fixed_minor'     => 0,
		) );
		$this->assertSame( array(
			'buyer_fee'       => 0,
			'application_fee' => 0,
		), extrachill_commerce_fee( 'extrachill_ticket', 2000, $this->seller, 2 ) );
	}

	/** @return array<string,array{int,int,string,int,int}> */
	public static function payer_orders(): array {
		// price, quantity, Stripe controller.fees.payer, service fee, application fee.
		return array(
			'account pays, $20 x 1'     => array( 2000, 1, 'account', 194, 100 ),
			'account pays, $20 x 4'     => array( 2000, 4, 'account', 682, 400 ),
			'Express pays, $20 x 1'     => array( 2000, 1, 'application_express', 194, 194 ),
			'Express pays, $20 x 4'     => array( 2000, 4, 'application_express', 682, 682 ),
			'application pays, $20 x 1' => array( 2000, 1, 'application', 194, 194 ),
			'application pays, $20 x 4' => array( 2000, 4, 'application', 682, 682 ),
		);
	}

	/**
	 * The buyer pays the same either way; the application fee follows who
	 * Stripe debits for processing, so the venue nets the subtotal and Extra
	 * Chill about $1 per ticket in both cases.
	 *
	 * @dataProvider payer_orders
	 */
	public function test_application_fee_follows_the_processing_fee_payer( int $price, int $quantity, string $payer, int $service_fee, int $application_fee ): void {
		$subtotal = $price * $quantity;
		$fees     = extrachill_commerce_fee( 'extrachill_ticket', $subtotal, $this->seller, $quantity, $payer );
		$this->assertSame( array(
			'buyer_fee'       => $service_fee,
			'application_fee' => $application_fee,
		), $fees );
		$total = $subtotal + $fees['buyer_fee'];
		// What Stripe takes (2.9% + 30¢, nearest cent) and from whom.
		$processing = (int) round( $total * 0.029 ) + 30;
		if ( 'account' === $payer ) {
			$venue_net    = $total - $processing - $fees['application_fee'];
			$platform_net = $fees['application_fee'];
		} else {
			$venue_net    = $total - $fees['application_fee'];
			$platform_net = $fees['application_fee'] - $processing;
		}
		$this->assertSame( $subtotal, $venue_net, 'Venue nets exactly the subtotal.' );
		$this->assertSame( 100 * $quantity, $platform_net, 'Extra Chill nets $1 per ticket.' );
	}

	public function test_unknown_payer_uses_the_venue_safe_account_math(): void {
		$account = extrachill_commerce_fee( 'extrachill_ticket', 8000, $this->seller, 4, 'account' );
		foreach ( array( '', 'something_new' ) as $payer ) {
			$this->assertSame( 'account', extrachill_commerce_processing_payer( $payer ) );
			$this->assertSame( $account, extrachill_commerce_fee( 'extrachill_ticket', 8000, $this->seller, 4, $payer ), "payer '$payer'" );
		}
		$this->assertSame( $account, extrachill_commerce_fee( 'extrachill_ticket', 8000, $this->seller, 4 ) );
		foreach ( array( 'application', 'application_express', 'application_custom' ) as $payer ) {
			$this->assertSame( 'platform', extrachill_commerce_processing_payer( $payer ) );
		}
		// Whoever really pays, the venue never nets less than the subtotal.
		$total      = 8000 + $account['buyer_fee'];
		$processing = (int) round( $total * 0.029 ) + 30;
		$this->assertSame( 8000, $total - $processing - $account['application_fee'] );
		$this->assertGreaterThanOrEqual( 8000, $total - $account['application_fee'] );
	}

	public function test_seller_fee_is_still_taken_from_the_venue_when_the_platform_pays(): void {
		$this->set_fees( array( 'ticket_percent' => 5 ) );
		$fees = extrachill_commerce_fee( 'extrachill_ticket', 2000, $this->seller, 1, 'application_express' );
		$this->assertSame( 2000 - 100, 2000 + $fees['buyer_fee'] - $fees['application_fee'] );
	}

	public function test_express_checkout_charges_the_full_service_fee_as_application_fee(): void {
		$this->connect_seller( $this->seller, $this->account, array( 'fee_payer' => 'application_express' ) );
		$this->assertSame( $this->session, $this->checkout()['session_id'] );
		$params = $this->last_session();
		// The buyer pays the same $22.97; the whole $2.97 Service fee is the application fee.
		$this->assertSame( 297, $params['line_items'][1]['price_data']['unit_amount'] );
		$this->assertSame( 297, $params['payment_intent_data']['application_fee_amount'] );
		$amounts = extrachill_shop_ticket_order_amounts( $this->order() );
		$this->assertSame( 2297, $amounts['total_minor'] );
		$this->assertSame( 297, $amounts['application_fee_minor'] );
		$this->assertSame( 'platform', $amounts['processing_payer'] );
		$this->assertSame( 'application_express', $this->order()->get_meta( '_extrachill_fee_payer' ) );
		$this->assertSame( array(), $this->stripe->requests( 'GET accounts' ), 'A stored payer needs no Stripe call.' );
		// A full refund returns the application fee actually charged.
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets() );
		$refund = $this->stripe->sent_refunds()[0]['params'];
		$this->assertArrayNotHasKey( 'amount', $refund );
		$this->assertSame( 'true', $refund['refund_application_fee'] );
		$this->assertSame( '297', $refund['metadata']['application_fee_minor'] );
	}

	public function test_unknown_payer_is_looked_up_once_and_cached(): void {
		$this->forget_fee_payer();
		$this->stripe->accounts[ $this->account ] = array(
			'charges_enabled'   => true,
			'payouts_enabled'   => true,
			'details_submitted' => true,
			'controller'        => array( 'fees' => array( 'payer' => 'application_express' ) ),
		);
		$this->checkout();
		$this->assertSame( 297, $this->last_session()['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( 'application_express', extrachill_shop_get_seller_stripe_account_record( $this->seller )['fee_payer'] );
		// The status Stripe reported earlier is kept.
		$this->assertSame( 'active', extrachill_shop_get_seller_stripe_account_record( $this->seller )['status'] );
		$this->checkout();
		$this->assertCount( 1, $this->stripe->requests( 'GET accounts/' . $this->account ) );
	}

	public function test_failed_payer_lookup_falls_back_to_the_venue_safe_fee(): void {
		$this->forget_fee_payer();
		$this->stripe->failing = array( 'GET accounts/' );
		$this->checkout();
		$this->assertSame( 200, $this->last_session()['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( 'account', extrachill_shop_ticket_order_amounts( $this->order() )['processing_payer'] );
		// The miss is remembered briefly: the next checkout does not ask again.
		$this->checkout();
		$this->assertCount( 1, $this->stripe->requests( 'GET accounts/' . $this->account ) );
	}

	/** @return array<string,array{int,int}> */
	public static function ticket_orders(): array {
		$cases = array();
		foreach ( array( 500, 2000, 5000 ) as $price ) {
			foreach ( array( 1, 4, 10 ) as $quantity ) {
				$cases[ sprintf( '$%d x %d', $price / 100, $quantity ) ] = array( $price, $quantity );
			}
		}
		return $cases;
	}

	/**
	 * @dataProvider ticket_orders
	 */
	public function test_venue_nets_the_full_subtotal_at_the_processing_estimate( int $price, int $quantity ): void {
		$subtotal = $price * $quantity;
		$fees     = extrachill_commerce_fee( 'extrachill_ticket', $subtotal, $this->seller, $quantity );
		$total    = $subtotal + $fees['buyer_fee'];
		// The estimate rounds the percentage up, so the venue nets exactly the
		// subtotal at the estimate...
		$estimate = extrachill_commerce_processing_estimate( $total, ec_commerce_fee_settings() );
		$this->assertSame( (int) ceil( $total * 0.029 ) + 30, $estimate );
		$this->assertSame( $subtotal, $total - $estimate - $fees['application_fee'], 'Venue nets exactly the subtotal.' );
		// ...and the same or a cent more when the processor rounds to the nearest cent.
		$net = $total - ( (int) round( $total * 0.029 ) + 30 ) - $fees['application_fee'];
		$this->assertContains( $net - $subtotal, array( 0, 1 ) );
		// Extra Chill keeps about $1 per ticket (rounding can cost it a cent or two).
		$this->assertEqualsWithDelta( 100 * $quantity, $fees['application_fee'], 2 );
		// The smallest such total: a cent less would not cover the fees and processing.
		$this->assertLessThan( $subtotal + 100 * $quantity + 30, ( $total - 1 ) - (int) ceil( ( $total - 1 ) * 0.029 ) );
	}

	public function test_venue_never_nets_less_than_the_subtotal_at_any_price(): void {
		$settings = ec_commerce_fee_settings();
		foreach ( array( 1, 2, 3, 99, 101, 333, 999, 1234, 4999, 12345, 99999 ) as $price ) {
			foreach ( array( 1, 3, 7, 10 ) as $quantity ) {
				$subtotal = $price * $quantity;
				$fees     = extrachill_commerce_fee( 'extrachill_ticket', $subtotal, $this->seller, $quantity );
				$total    = $subtotal + $fees['buyer_fee'];
				$this->assertSame( $subtotal, $total - extrachill_commerce_processing_estimate( $total, $settings ) - $fees['application_fee'], "$price x $quantity" );
				$this->assertGreaterThanOrEqual( 0, $fees['application_fee'] );
			}
		}
		// A processing estimate with no buyer fee still keeps the venue whole.
		$this->set_fees( array( 'ticket_buyer_fee_per_ticket_minor' => 0 ) );
		$fees = extrachill_commerce_fee( 'extrachill_ticket', 1000, $this->seller, 1 );
		$this->assertGreaterThanOrEqual( 0, $fees['application_fee'] );
		$this->assertSame( 1000, 1000 + $fees['buyer_fee'] - extrachill_commerce_processing_estimate( 1000 + $fees['buyer_fee'], ec_commerce_fee_settings() ) - $fees['application_fee'] );
	}

	public function test_free_tickets_and_platform_tickets_have_no_fee(): void {
		$none = array(
			'buyer_fee'       => 0,
			'application_fee' => 0,
		);
		$this->assertSame( $none, extrachill_commerce_fee( 'extrachill_ticket', 0, $this->seller, 4 ) );
		$this->assertSame( $none, extrachill_commerce_fee( 'extrachill_ticket', 2000, null, 1 ) );
		// A free offer never reaches Stripe.
		$this->offer['price_minor'] = 0;
		$this->assertSame( 'invalid_ticket_price', $this->checkout()->get_error_code() );
		$this->assertSame( array(), $this->stripe->calls );
	}

	public function test_direct_charge_session(): void {
		$this->assertSame( $this->session, $this->checkout()['session_id'] );
		$this->assertSame( $this->account, $this->stripe->created_sessions()[0]['account'] );
		$params = $this->last_session();
		// Two $10 tickets: one ticket line, one Service fee line.
		$this->assertCount( 2, $params['line_items'] );
		$this->assertSame( 2, $params['line_items'][0]['quantity'] );
		$this->assertSame( 1000, $params['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 'Service fee', $params['line_items'][1]['price_data']['product_data']['name'] );
		$this->assertSame( 1, $params['line_items'][1]['quantity'] );
		$this->assertSame( 297, $params['line_items'][1]['price_data']['unit_amount'] );
		$this->assertSame( 200, $params['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( 'extrachill_ticket', $params['payment_intent_data']['metadata']['kind'] );
		$this->assertStringContainsString( 'session_id={CHECKOUT_SESSION_ID}', $params['success_url'] );
		$this->assertEqualsWithDelta( time() + 1800, $params['expires_at'], 2 );
		$this->assertArrayNotHasKey( 'automatic_tax', $params );
		// The WooCommerce order keeps the split.
		$order = $this->order();
		$this->assertSame( array(
			'subtotal_minor'        => 2000,
			'service_fee_minor'     => 297,
			'total_minor'           => 2297,
			'application_fee_minor' => 200,
			'currency'              => 'usd',
			'processing_payer'      => 'account',
		), extrachill_shop_ticket_order_amounts( $order ) );
		$this->assertSame( (string) $order->get_id(), $params['metadata']['order_id'] );
	}

	/** Start a guest's checkout for the last two tickets; returns the input its cancel link carries. */
	private function start_cancellable_checkout(): array {
		wp_set_current_user( 0 );
		$this->offer['remaining'] = 2;
		$this->assertSame( $this->session, $this->checkout()['session_id'] );
		parse_str( (string) wp_parse_url( $this->last_session()['cancel_url'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'cancelled', $query['tickets'] );
		return array( 'event' => $this->event, 'token' => $query['cancel_token'] );
	}

	/** Requests that read or closed the first Session. */
	private function session_requests( string $method ): array {
		return $this->stripe->requests( $method . ' checkout/sessions/' );
	}

	public function test_cancel_ticket_checkout_releases_last_tickets_and_is_safe_to_replay(): void {
		$input = $this->start_cancellable_checkout();
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
		$this->owner_requests = array();
		$ability              = wp_get_ability( 'extrachill/cancel-ticket-checkout' );
		$this->assertSame( 'DELETE', ec_ticket_ability_endpoint( 'cancel-ticket-checkout', $ability->get_meta()['annotations'] )['method'] );
		$this->assertTrue( $ability->check_permissions( $input ) );
		$this->assertSame( array( 'cancelled' => true, 'expired' => false ), $ability->execute( $input ) );
		$this->assertSame( 'cancelled', $this->order()->get_status() );
		$this->assertSame( 0, extrachill_shop_held_ticket_quantity( $this->event ) );
		$this->assertSame( array( 'cancelled' => true, 'expired' => false ), extrachill_shop_cancel_ticket_checkout( $input ) );
		$expired = $this->session_requests( 'POST' );
		$this->assertCount( 1, $expired );
		$this->assertSame( 'POST checkout/sessions/' . $this->session . '/expire', $expired[0]['call'] );
		$this->assertSame( $this->account, $expired[0]['account'] );
		$this->assertSame( array(), $this->owner_requests );
		$this->assertSame( 'cs_test_2', $this->checkout()['session_id'] );
	}

	public function test_cancel_ticket_checkout_rejects_tampered_and_wrong_show_links(): void {
		$input = $this->start_cancellable_checkout();
		foreach ( array( array( 'token' => 'x' . $input['token'] ) + $input, array( 'event' => $this->event + 1 ) + $input ) as $invalid ) {
			$this->assertSame( 'invalid_ticket_cancel', extrachill_shop_cancel_ticket_checkout( $invalid )->get_error_code() );
		}
		$this->assertSame( array(), $this->session_requests( 'GET' ) );
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
	}

	public function test_cancel_ticket_checkout_preserves_completed_stripe_sessions(): void {
		$input = $this->start_cancellable_checkout();
		$this->stripe->sessions[ $this->session ]['status'] = 'complete';
		$this->owner_requests                               = array();
		// A completed but unpaid Session can still settle via delayed payment.
		foreach ( array( 'paid', 'unpaid' ) as $payment_status ) {
			$this->stripe->sessions[ $this->session ]['payment_status'] = $payment_status;
			$this->assertSame( array( 'cancelled' => false, 'expired' => false ), extrachill_shop_cancel_ticket_checkout( $input ) );
		}
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
		$this->assertSame( array(), $this->session_requests( 'POST' ) );
		$this->assertSame( array(), $this->owner_requests );
	}

	public function test_cancel_ticket_checkout_leaves_paid_order_awaiting_fulfilment(): void {
		$input = $this->start_cancellable_checkout();
		$order = $this->order();
		$order->update_meta_data( '_extrachill_payment_intent', 'pi_paid' );
		$order->save();
		$this->assertSame( array( 'cancelled' => false, 'expired' => false ), extrachill_shop_cancel_ticket_checkout( $input ) );
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
		$this->assertSame( array(), $this->session_requests( 'GET' ) );
	}

	public function test_cancel_ticket_checkout_reports_a_hold_that_already_expired(): void {
		$input = $this->start_cancellable_checkout();
		// Stripe closed the Session before the fan came back; the webhook has not arrived.
		$this->stripe->sessions[ $this->session ]['status'] = 'expired';
		$this->assertSame( array( 'cancelled' => true, 'expired' => true ), extrachill_shop_cancel_ticket_checkout( $input ) );
		$this->assertSame( array(), $this->session_requests( 'POST' ) );
		$this->assertSame( 'cancelled', $this->order()->get_status() );
		$this->assertSame( 0, extrachill_shop_held_ticket_quantity( $this->event ) );
		$this->assertSame( array( 'cancelled' => true, 'expired' => true ), extrachill_shop_cancel_ticket_checkout( $input ) );
	}

	public function test_cancel_ticket_checkout_after_the_expiry_webhook_reports_expiry(): void {
		$input = $this->start_cancellable_checkout();
		$this->stripe->sessions[ $this->session ]['status'] = 'expired';
		$this->stripe_event( 'checkout.session.expired', $this->stripe->sessions[ $this->session ] );
		$this->assertSame( 'cancelled', $this->order()->get_status() );
		$this->stripe->calls = array();
		$this->assertSame( array( 'cancelled' => true, 'expired' => true ), extrachill_shop_cancel_ticket_checkout( $input ) );
		$this->assertSame( array(), $this->session_requests( 'GET' ) );
	}

	public function test_cancel_ticket_checkout_waits_for_stripe_confirmation_before_releasing(): void {
		$input                 = $this->start_cancellable_checkout();
		$this->stripe->failing = array( 'POST checkout/sessions/' );
		$this->assertSame( 'ticket_cancel_unconfirmed', extrachill_shop_cancel_ticket_checkout( $input )->get_error_code() );
		$this->assertSame( 'pending', $this->order()->get_status() );
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
		// If Stripe closed the Session but the response was lost, retry can close the order.
		$this->stripe->sessions[ $this->session ]['status'] = 'expired';
		$this->assertSame( array( 'cancelled' => true, 'expired' => false ), extrachill_shop_cancel_ticket_checkout( $input ) );
		$this->assertSame( 0, extrachill_shop_held_ticket_quantity( $this->event ) );
	}

	/** @return array<string,array{string}> */
	public static function overlong_names(): array {
		return array(
			'150 ASCII characters' => array( str_repeat( 'A', 150 ) ),
			'34 CJK characters'    => array( str_repeat( '山', 34 ) ),
		);
	}

	/** @dataProvider overlong_names */
	public function test_checkout_rejects_overlong_buyer_names_before_creating_a_session( string $name ): void {
		$result = $this->checkout( array( 'name' => $name ) );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_ticket_name', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		// Nothing happened yet: no offer read, no Session, no order.
		$this->assertSame( array(), $this->owner_requests );
		$this->assertSame( array(), $this->stripe->calls );
		$this->assertSame( array(), $this->ticket_orders_stored() );
	}

	public function test_checkout_accepts_a_name_at_the_byte_limit(): void {
		$name = str_repeat( '山', 33 ) . 'A';
		$this->assertIsArray( $this->checkout( array( 'name' => $name ) ) );
		$this->assertSame( $name, $this->last_session()['metadata']['name'] );
	}

	public function test_checkout_creates_a_pending_woocommerce_order_without_products(): void {
		$this->checkout();
		$order = $this->order();
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 'extrachill_ticket', $order->get_created_via() );
		$this->assertTrue( extrachill_shop_order_is_ticket( $order ) );
		// One product-less ticket line: quantity = tickets, total = subtotal.
		$lines = array_values( $order->get_items( 'line_item' ) );
		$this->assertCount( 1, $lines );
		$this->assertSame( 'Event tickets: Lo-Fi show', $lines[0]->get_name() );
		$this->assertSame( 0, $lines[0]->get_product_id() );
		$this->assertSame( 2, $lines[0]->get_quantity() );
		$this->assertSame( 20.0, (float) $lines[0]->get_total() );
		$this->assertSame( (string) $this->event, $lines[0]->get_meta( 'event_id' ) );
		$fees = array_values( $order->get_items( 'fee' ) );
		$this->assertCount( 1, $fees );
		$this->assertSame( 'Service fee', $fees[0]->get_name() );
		$this->assertSame( 2.97, (float) $fees[0]->get_total() );
		$this->assertSame( 22.97, (float) $order->get_total() );
		$this->assertSame( 'USD', $order->get_currency() );
		$this->assertSame( 'Buyer', $order->get_billing_first_name() );
		$this->assertSame( 'buyer@example.com', $order->get_billing_email() );
		$this->assertSame( EXTRACHILL_SHOP_TICKET_PAYMENT_METHOD, $order->get_payment_method() );
		// Order meta: kind, seller index, bound account, event and reference.
		$this->assertSame( 'venue:' . $this->seller['id'], $order->get_meta( '_extrachill_seller' ) );
		$this->assertSame( $this->account, $order->get_meta( '_extrachill_stripe_account' ) );
		$this->assertSame( 'account', $order->get_meta( '_extrachill_fee_payer' ) );
		$this->assertSame( (string) $this->event, $order->get_meta( EXTRACHILL_SHOP_TICKET_EVENT_META ) );
		$this->assertSame( $this->session, $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META ) );
		$this->assertSame( array( $this->session => $this->account ), $order->get_meta( '_extrachill_checkout_sessions' ) );
		$this->assertSame( '', $order->get_meta( '_extrachill_payment_intent' ) );
	}

	public function test_failed_stripe_session_leaves_no_order_behind(): void {
		$this->stripe->failing = array( 'POST checkout/sessions' );
		$this->assertSame( 'ticket_checkout_failed', $this->checkout()->get_error_code() );
		$this->assertCount( 1, $this->stripe->created_sessions() );
		$this->assertSame( array(), $this->ticket_orders_stored() );
		$this->stripe->failing = array();
		$this->stripe->calls   = array();
		// WooCommerce reports an exception while it builds an order as an error.
		add_filter( 'woocommerce_currency', static fn() => throw new Exception( 'orders table is gone' ) );
		$this->assertSame( 'ticket_checkout_failed', $this->checkout()->get_error_code() );
		$this->assertSame( array(), $this->stripe->calls, 'No order, no Stripe Session.' );
	}

	public function test_ticket_orders_send_no_woocommerce_emails_and_keep_stock(): void {
		$this->checkout();
		$ticket = $this->order();
		$merch  = $this->create_order( $this->create_product( $this->seller ) );
		foreach ( array( 'new_order', 'customer_processing_order', 'customer_completed_order', 'customer_refunded_order', 'customer_partially_refunded_order', 'customer_on_hold_order', 'cancelled_order', 'failed_order' ) as $email ) {
			$this->assertNotFalse( has_filter( 'woocommerce_email_enabled_' . $email, 'extrachill_shop_suppress_ticket_order_email' ), $email );
			$this->assertFalse( apply_filters( 'woocommerce_email_enabled_' . $email, true, $ticket ), $email );
			$this->assertTrue( apply_filters( 'woocommerce_email_enabled_' . $email, true, $merch ), "Merch keeps $email" );
		}
		// Emails without an order object are untouched.
		$this->assertTrue( extrachill_shop_suppress_ticket_order_email( true, null ) );
		// No stock changes, no shipping, and out of My Account > Orders.
		$this->assertFalse( apply_filters( 'woocommerce_can_reduce_order_stock', true, $ticket ) );
		$this->assertTrue( apply_filters( 'woocommerce_can_reduce_order_stock', true, $merch ) );
		$this->assertSame( 0.0, (float) $ticket->get_shipping_total() );
		$this->assertSame( array(), array_filter( $ticket->get_items( 'line_item' ), static fn( $item ) => $item->get_product() ) );
		$query = apply_filters( 'woocommerce_my_account_my_orders_query', array( 'customer' => $this->buyer ) );
		$this->assertContains( extrachill_shop_not_ticket_meta_clause(), $query['meta_query'] );
		$merch->set_customer_id( $this->buyer );
		$merch->save();
		$this->assertSame( array( $merch->get_id() ), wc_get_orders( $query + array( 'return' => 'ids' ) ) );
		// The seller's merch notification never fires for a ticket order.
		$this->assertNull( extrachill_shop_get_order_seller_record( $ticket ) );
		// WooCommerce's own mailer stays quiet through payment.
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( array(), $this->mail );
	}
}

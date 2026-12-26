<?php
/**
 * Ticket holds, types, codes and sales reports, on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\TicketFixtures;

require_once dirname( __DIR__ ) . '/Support/TicketFixtures.php';

final class TicketInventoryTest extends WP_UnitTestCase {
	use TicketFixtures;

	private const FRIENDS = array(
		'code'             => 'FRIENDS',
		'percent_off'      => 20,
		'amount_off_minor' => 0,
		'max_uses'         => 3,
		'ticket_types'     => array( 'ga' ),
	);

	public function test_zero_fees_and_refusals(): void {
		$this->set_fees( array(
			'ticket_buyer_fee_per_ticket_minor' => 0,
			'processing_percent'                => 0,
			'processing_fixed_minor'            => 0,
		) );
		$this->checkout();
		$this->assertCount( 1, $this->last_session()['line_items'], 'No Service fee line without a fee.' );
		$this->assertSame( 0, $this->last_session()['payment_intent_data']['application_fee_amount'] );
		$this->offer['sale_open'] = false;
		$this->assertSame( 'ticket_sale_closed', $this->checkout()->get_error_code() );
		$this->offer['sale_open'] = true;
		$this->offer['remaining'] = 1;
		$this->assertSame( 'ticket_sold_out', $this->checkout()->get_error_code() );
		$this->offer['remaining'] = null;
		$this->connect_seller( $this->seller, $this->account, array( 'status' => 'restricted', 'charges_enabled' => false ) );
		$this->assertSame( 'seller_payments_unavailable', $this->checkout()->get_error_code() );
		$this->assertCount( 1, $this->stripe->created_sessions() );
	}

	public function test_checkout_prices_match_discounted_stripe_line_items_and_order(): void {
		$this->offer['ticket_types'] = array(
			array( 'id' => 'ga', 'name' => 'GA', 'price_minor' => 1000, 'unit_price_minor' => 1000, 'remaining' => null, 'code_applies' => false ),
			array( 'id' => 'vip', 'name' => 'VIP', 'price_minor' => 2000, 'unit_price_minor' => 1500, 'remaining' => 2, 'code_applies' => true ),
		);
		$this->offer['code']         = array( 'code' => 'FRIENDS' );
		$this->set_seller_fees( array( 'ticket_buyer_fee_per_ticket_minor' => 75 ) );
		$this->set_event_fees( array(
			'ticket_buyer_fee_flat_minor' => 30,
			'ticket_buyer_fee_percent'    => 3,
			'processing_percent'          => 0,
			'processing_fixed_minor'      => 0,
		) );
		$ability = wp_get_ability( 'extrachill/get-ticket-checkout-prices' );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		wp_set_current_user( 0 );
		$preview = $ability->execute( array( 'event' => $this->event, 'code' => 'friends' ) );
		wp_set_current_user( $this->buyer );
		$this->assertEquals( array( 'event' => $this->event, 'code' => 'FRIENDS' ), $this->owner_requests[0]['input'] );
		$this->assertSame( 'usd', $preview['currency'] );
		$this->assertCount( 2, $preview['prices'], 'Only the matching type and available quantities are priced.' );
		$this->assertSame( 1650, $preview['prices'][0]['total_minor'] );
		$price = $preview['prices'][1];
		$this->assertSame( array( 'ticket_type' => 'vip', 'quantity' => 2, 'subtotal_minor' => 3000, 'service_fee_minor' => 270, 'total_minor' => 3270, 'price_key' => 'usd:3000:270' ), $price );
		$this->assertSame( array(), $this->ticket_orders_stored() );
		$this->assertSame( array(), $this->stripe->calls );

		$this->checkout( array( 'ticket_type' => 'vip', 'code' => 'FRIENDS', 'expected_price' => $price['price_key'] ) );
		$items = $this->last_session()['line_items'];
		$this->assertSame( $price['subtotal_minor'], $items[0]['quantity'] * $items[0]['price_data']['unit_amount'] );
		$this->assertSame( $price['service_fee_minor'], $items[1]['price_data']['unit_amount'] );
		$this->assertSame( $price['total_minor'], extrachill_shop_ticket_order_amounts( $this->order() )['total_minor'] );
	}

	public function test_checkout_rejects_changed_price_before_creating_an_order_or_session(): void {
		$preview = extrachill_shop_get_ticket_checkout_prices( array( 'event' => $this->event ) );
		$this->set_event_fees( array( 'ticket_buyer_fee_flat_minor' => 50 ) );
		$result = $this->checkout( array( 'expected_price' => $preview['prices'][1]['price_key'] ) );
		$this->assertSame( 'ticket_price_changed', $result->get_error_code() );
		$this->assertSame( array(), $this->ticket_orders_stored() );
		$this->assertSame( array(), $this->stripe->calls );
	}

	public function test_checkout_charges_the_event_fee_override_and_orders_keep_their_fee(): void {
		// #1698: a zero-fee show (a memorial): no Service fee, no application fee.
		$this->set_event_fees( array(
			'ticket_percent'                    => 0,
			'ticket_buyer_fee_per_ticket_minor' => 0,
			'ticket_buyer_fee_flat_minor'       => 0,
			'ticket_buyer_fee_percent'          => 0,
			'processing_percent'                => 0,
			'processing_fixed_minor'            => 0,
		) );
		$preview = extrachill_shop_get_ticket_checkout_prices( array( 'event' => $this->event ) );
		$this->assertSame( 0, $preview['prices'][1]['service_fee_minor'] );
		$this->checkout( array( 'expected_price' => $preview['prices'][1]['price_key'] ) );
		$params = $this->last_session();
		$this->assertCount( 1, $params['line_items'], 'No Service fee line.' );
		$this->assertSame( 0, $params['payment_intent_data']['application_fee_amount'] );
		$stored = array(
			'subtotal_minor'        => 2000,
			'service_fee_minor'     => 0,
			'total_minor'           => 2000,
			'application_fee_minor' => 0,
			'currency'              => 'usd',
			'processing_payer'      => 'account',
		);
		$this->assertSame( $stored, extrachill_shop_ticket_order_amounts( $this->order() ) );

		// Clearing the override changes later checkouts, never a placed order.
		$this->set_event_fees( null );
		$this->assertSame( $stored, extrachill_shop_ticket_order_amounts( $this->order() ) );
		$this->assertSame( 'cs_test_2', $this->checkout()['session_id'] );
		$this->assertSame( 200, $this->last_session()['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( $stored, extrachill_shop_ticket_order_amounts( $this->order() ) );
	}

	public function test_checkout_applies_the_seller_override_under_the_event_override(): void {
		$this->set_seller_fees( array( 'ticket_percent' => 10 ) );
		$this->checkout();
		// The $2.00 the defaults take, plus 10% of the $20 subtotal from the venue.
		$this->assertSame( 400, $this->last_session()['payment_intent_data']['application_fee_amount'] );
		$this->set_event_fees( array( 'ticket_percent' => 0 ) );
		$this->checkout();
		$this->assertSame( 200, $this->last_session()['payment_intent_data']['application_fee_amount'], 'The event wins.' );
	}

	public function test_public_ticket_holds_ability(): void {
		wp_set_current_user( 0 );
		$ability = wp_get_ability( 'extrachill/get-event-ticket-holds' );
		$this->assertTrue( $ability->check_permissions( array( 'event' => $this->event ) ), 'Anyone may read holds.' );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		$this->assertSame( array( 'event' ), $ability->get_input_schema()['required'] );
		$none = array(
			'held'    => 0,
			'by_type' => array(),
		);
		$this->assertSame( $none, $ability->execute( array( 'event' => $this->event ) ) );
		$this->checkout();
		$this->assertSame( array(
			'held'    => 2,
			'by_type' => array( 'general' => 2 ),
		), $ability->execute( array( 'event' => $this->event ) ) );
		$this->assertSame( $none, $ability->execute( array( 'event' => $this->event + 1 ) ) );
		$this->change_order( $this->session, array( EXTRACHILL_SHOP_TICKET_HOLD_UNTIL_META => time() - 1 ) );
		$this->assertSame( $none, $ability->execute( array( 'event' => $this->event ) ) );
	}

	public function test_open_checkouts_hold_their_tickets(): void {
		$this->offer['remaining'] = 3;
		$this->assertSame( 'cs_test_1', $this->checkout()['session_id'] );
		$order = $this->order( 'cs_test_1' );
		$hold  = (int) $order->get_meta( EXTRACHILL_SHOP_TICKET_HOLD_UNTIL_META );
		// The hold ends when Stripe closes the Session.
		$this->assertSame( $this->last_session()['expires_at'], $hold );
		$this->assertEqualsWithDelta( time() + EXTRACHILL_SHOP_TICKET_HOLD_SECONDS, $hold, 5 );
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
		$this->assertSame( 0, extrachill_shop_held_ticket_quantity( $this->event, $order->get_id() ) );
		$this->assertSame( 0, extrachill_shop_held_ticket_quantity( $this->event + 1 ), 'Holds are per show.' );

		// Events still reports 3 left, but two of them are held.
		$error = $this->checkout();
		$this->assertSame( 'tickets_held', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertCount( 1, $this->stripe->created_sessions(), 'No Session for a held-out checkout.' );
		$this->assertCount( 1, $this->ticket_orders_stored(), 'No order left behind.' );
		// The one ticket not held can still be bought.
		$this->assertSame( 'cs_test_2', $this->checkout( array( 'quantity' => 1 ) )['session_id'] );
		$this->assertSame( 3, extrachill_shop_held_ticket_quantity( $this->event ) );
	}

	public function test_holds_end_with_the_session_and_last_while_paid_but_unissued(): void {
		$this->offer['remaining'] = 2;
		$this->checkout();
		$this->assertSame( 'tickets_held', $this->checkout()->get_error_code() );
		// Paid, fulfilment pending: the hold outlives the Session until passes are issued.
		$this->change_order( $this->session, array(
			'_extrachill_payment_intent'           => 'pi_one',
			EXTRACHILL_SHOP_TICKET_HOLD_UNTIL_META => (string) ( time() - 1 ),
		) );
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
		// Unpaid and past its expiry: released even before the expired webhook.
		$this->change_order( $this->session, array( '_extrachill_payment_intent' => null ) );
		$this->assertSame( 0, extrachill_shop_held_ticket_quantity( $this->event ) );
		$this->change_order( $this->session, array( EXTRACHILL_SHOP_TICKET_HOLD_UNTIL_META => (string) ( time() + 600 ) ) );
		$this->assertSame( 2, extrachill_shop_held_ticket_quantity( $this->event ) );
		// An expired (cancelled) or issued order holds nothing.
		foreach ( array( 'cancelled', 'failed', 'completed', 'refunded' ) as $status ) {
			$this->change_order( $this->session, array(), $status );
			$this->assertSame( 0, extrachill_shop_held_ticket_quantity( $this->event ), $status );
		}
		$this->change_order( $this->session, array(), 'cancelled' );
		$this->assertSame( 'cs_test_2', $this->checkout()['session_id'] );
	}

	public function test_racing_checkouts_never_oversell_the_last_tickets(): void {
		$this->offer['remaining'] = 2;
		// Another checkout saves its hold after this one's first count.
		$race = function () use ( &$race ): void {
			remove_action( 'woocommerce_new_order', $race );
			$other = wc_create_order( array( 'status' => 'pending' ) );
			$item  = new WC_Order_Item_Product();
			$item->set_quantity( 1 );
			$other->add_item( $item );
			$other->update_meta_data( EXTRACHILL_SHOP_ORDER_KIND_META, EXTRACHILL_SHOP_TICKET_KIND );
			$other->update_meta_data( EXTRACHILL_SHOP_TICKET_EVENT_META, (string) $this->event );
			$other->update_meta_data( EXTRACHILL_SHOP_TICKET_HOLD_UNTIL_META, (string) ( time() + 600 ) );
			$other->save();
		};
		add_action( 'woocommerce_new_order', $race );
		$this->assertSame( 'tickets_held', $this->checkout()->get_error_code() );
		$this->assertSame( array(), $this->stripe->calls, 'The losing checkout never reaches Stripe.' );
		$this->assertSame( 1, extrachill_shop_held_ticket_quantity( $this->event ), 'Only the other checkout still holds.' );
	}

	public function test_checkout_charges_the_chosen_type(): void {
		$this->tiered_offer();
		$this->assertSame( 'ticket_type_unavailable', $this->checkout()->get_error_code(), 'Two types: the buyer must pick.' );
		$this->assertSame( 'ticket_type_unavailable', $this->checkout( array( 'ticket_type' => 'nope' ) )->get_error_code() );
		$this->assertSame( $this->session, $this->checkout( array( 'ticket_type' => 'vip' ) )['session_id'] );
		$params = $this->last_session();
		$this->assertSame( 3000, $params['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 'Lo-Fi show — VIP', $params['line_items'][0]['price_data']['product_data']['name'] );
		$this->assertSame( 'vip', $params['metadata']['ticket_type'] );
		$this->assertArrayNotHasKey( 'ticket_code', $params['metadata'] );
		$order = $this->order();
		$this->assertSame( 'vip', $order->get_meta( EXTRACHILL_SHOP_TICKET_TYPE_META ) );
		$this->assertSame( 'Event tickets: Lo-Fi show (VIP)', current( $order->get_items( 'line_item' ) )->get_name() );
		$this->assertSame( 6000, extrachill_shop_ticket_order_amounts( $order )['subtotal_minor'] );
		$this->assertSame( array(
			'held'    => 2,
			'by_type' => array( 'vip' => 2 ),
		), extrachill_shop_held_ticket_quantities( $this->event ) );

		// Fulfilment issues the passes as VIP.
		$this->assertTrue( $this->pay_session() );
		$this->assertSame( 'vip', $this->requests_to( 'issue-ticket-passes' )[0]['input']['ticket_type'] );
	}

	public function test_type_holds_are_counted_per_type(): void {
		$this->tiered_offer();
		$this->checkout( array(
			'ticket_type' => 'vip',
			'quantity'    => 1,
		) );
		$this->assertSame( 'tickets_held', $this->checkout( array(
			'ticket_type' => 'vip',
			'quantity'    => 2,
		) )->get_error_code(), 'One of two VIP is held.' );
		$this->assertSame( 'cs_test_2', $this->checkout( array(
			'ticket_type' => 'ga',
			'quantity'    => 2,
		) )['session_id'], 'GA is unaffected.' );
		$this->assertSame( 'ticket_sold_out', $this->checkout( array(
			'ticket_type' => 'vip',
			'quantity'    => 3,
		) )->get_error_code() );
	}

	public function test_code_discounts_the_charge_and_the_fees(): void {
		$this->tiered_offer( self::FRIENDS );
		$this->assertSame( 'ticket_code_not_applicable', $this->checkout( array(
			'ticket_type' => 'vip',
			'code'        => 'friends',
		) )->get_error_code() );
		$this->assertSame( $this->session, $this->checkout( array(
			'ticket_type' => 'ga',
			'code'        => ' friends ',
		) )['session_id'] );
		$offers = $this->requests_to( 'get-event-ticket-offer' );
		$this->assertSame( 'FRIENDS', end( $offers )['input']['code'], 'The code is read upper-cased from Events.' );
		$params = $this->last_session();
		$this->assertSame( 800, $params['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 'Lo-Fi show — GA (code FRIENDS)', $params['line_items'][0]['price_data']['product_data']['name'] );
		$this->assertSame( 'FRIENDS', $params['metadata']['ticket_code'] );
		$order   = $this->order();
		$amounts = extrachill_shop_ticket_order_amounts( $order );
		$this->assertSame( 1600, $amounts['subtotal_minor'] );
		// $2 platform fee plus processing on $16 instead of $20 (2.97 undiscounted).
		$this->assertSame( 285, $amounts['service_fee_minor'], 'Fees follow the paid subtotal.' );
		$this->assertSame( 1885, $amounts['total_minor'] );
		$line = current( $order->get_items( 'line_item' ) );
		$this->assertSame( 20.0, (float) $line->get_subtotal(), 'List price before the code.' );
		$this->assertSame( 16.0, (float) $line->get_total() );
		$this->assertSame( 4.0, (float) $order->get_discount_total() );
		$this->assertSame( 'FRIENDS', $order->get_meta( EXTRACHILL_SHOP_TICKET_CODE_META ) );
		$this->assertSame( '400', $order->get_meta( EXTRACHILL_SHOP_TICKET_DISCOUNT_META ) );
		$this->assertSame( 2, extrachill_shop_ticket_code_uses( $this->event, 'FRIENDS' ) );
	}

	public function test_sales_report_lists_paid_orders_with_code_type_and_money(): void {
		$this->tiered_offer( array( 'max_uses' => 0 ) + self::FRIENDS );
		$this->checkout( array(
			'ticket_type' => 'ga',
			'code'        => 'FRIENDS',
			'name'        => 'Ada Lovelace',
		) );
		$this->tiered_offer();
		$this->checkout( array( 'ticket_type' => 'ga' ) );
		$this->checkout( array( 'ticket_type' => 'ga' ) );
		$this->mark_paid( 'cs_test_1', 'pi_code' );
		$this->mark_paid( 'cs_test_2', 'pi_gone' );
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets( 'cs_test_2' ) );

		$rows = array_column( extrachill_shop_get_event_ticket_order_report( array( 'event_id' => $this->event ) )['orders'], null, 'order_reference' );
		$this->assertEqualsCanonicalizing( array( 'cs_test_1', 'cs_test_2' ), array_keys( $rows ), 'Open checkouts never took money.' );
		$code = $rows['cs_test_1'];
		$this->assertSame( array( 'ga', 'FRIENDS', 2, 1600, 400, 1885, 'issued', 0 ), array( $code['ticket_type'], $code['code'], $code['quantity'], $code['subtotal_minor'], $code['discount_minor'], $code['total_minor'], $code['state'], $code['refunded_minor'] ) );
		$this->assertSame( 'buyer@example.com', $code['email'] );
		$this->assertGreaterThan( 0, $code['fees_minor'] );
		$gone = $rows['cs_test_2'];
		$this->assertSame( 'refunded', $gone['state'] );
		$this->assertSame( $gone['total_minor'], $gone['refunded_minor'] );
		$this->assertSame( 0, $gone['fees_minor'], 'A refund returns the application fee.' );
		$this->assertSame( '', $gone['code'] );
	}

	public function test_seller_sales_totals_add_up_paid_orders_per_show_from_stored_amounts(): void {
		$sales = array();
		foreach ( array( 'kept', 'back', 'open', 'other', 'elsewhere' ) as $name ) {
			$sales[ $name ] = $this->checkout()['session_id'];
		}
		$other_show = $this->event + 1;
		$this->change_order( $sales['other'], array( EXTRACHILL_SHOP_TICKET_EVENT_META => (string) $other_show ) );
		foreach ( array( 'kept', 'back', 'other', 'elsewhere' ) as $name ) {
			$this->mark_paid( $sales[ $name ], 'pi_' . $name );
		}
		$this->assertSame( array( 'refunded' => true ), $this->refund_tickets( $sales['back'] ) );
		// Paid to the show's previous seller, so not this seller's money.
		$this->change_order( $sales['elsewhere'], array( '_extrachill_seller' => 'venue:' . ( $this->seller['id'] + 1 ) ) );

		$events = array_column( extrachill_shop_get_seller_ticket_sales_totals( array( 'seller' => $this->seller ) )['events'], 'totals', 'event_id' );
		$this->assertEqualsCanonicalizing( array( $this->event, $other_show ), array_keys( $events ) );
		$kept = extrachill_shop_ticket_order_report_row( $this->order( $sales['kept'] ) );
		$back = extrachill_shop_ticket_order_report_row( $this->order( $sales['back'] ) );
		$this->assertGreaterThan( 0, $kept['fees_minor'] );
		$this->assertSame(
			array(
				array(
					'currency'                 => 'usd',
					'currency_exponent'        => 2,
					'orders'                   => 2,
					'gross_minor'              => $kept['total_minor'] + $back['total_minor'],
					'fees_minor'               => $kept['fees_minor'],
					'refunds_minor'            => $back['total_minor'],
					'net_minor'                => $kept['total_minor'] - $kept['fees_minor'],
					'card_fees_paid_by_seller' => true,
				),
			),
			$events[ $this->event ],
			'Open checkouts and orders paid to another seller are left out; a refund returns the buyer\'s money and the fee.'
		);
		$this->assertSame( 1, $events[ $other_show ][0]['orders'] );
		$this->assertSame( 'missing_seller', extrachill_shop_get_seller_ticket_sales_totals( array() )->get_error_code() );
	}

	public function test_code_use_limit_counts_paid_and_open_checkouts(): void {
		$this->tiered_offer( array( 'ticket_types' => array() ) + self::FRIENDS );
		$with_code = array(
			'ticket_type' => 'ga',
			'code'        => 'FRIENDS',
		);
		$this->checkout( $with_code );
		$this->mark_paid( 'cs_test_1', 'pi_one' );
		$this->assertSame( 'ticket_code_used_up', $this->checkout( $with_code )->get_error_code() );
		$this->assertSame( 'cs_test_2', $this->checkout( $with_code + array( 'quantity' => 1 ) )['session_id'] );
		$this->assertSame( 3, extrachill_shop_ticket_code_uses( $this->event, 'FRIENDS' ) );
	}

	public function test_bad_and_free_codes_are_refused_before_stripe(): void {
		$this->tiered_offer( null, true );
		$this->assertSame( 'ticket_code_invalid', $this->checkout( array(
			'ticket_type' => 'ga',
			'code'        => 'NOPE',
		) )->get_error_code() );
		$this->tiered_offer( array(
			'code'             => 'COMP',
			'percent_off'      => 0,
			'amount_off_minor' => 5000,
			'max_uses'         => 0,
			'ticket_types'     => array(),
		) );
		$this->offer['ticket_types'][0]['unit_price_minor'] = 0;
		$this->assertSame( 'ticket_code_free', $this->checkout( array(
			'ticket_type' => 'ga',
			'code'        => 'COMP',
		) )->get_error_code() );
		$this->assertSame( array(), $this->stripe->calls );
		$this->assertSame( array(), $this->ticket_orders_stored() );
	}

	public function test_single_price_show_needs_no_type_and_keeps_its_names(): void {
		$this->offer['ticket_types'] = array(
			array(
				'id'               => 'general',
				'name'             => 'General admission',
				'price_minor'      => 1000,
				'unit_price_minor' => 1000,
				'remaining'        => null,
				'code_applies'     => false,
			),
		);
		$this->checkout();
		$params = $this->last_session();
		$this->assertSame( 'Lo-Fi show', $params['line_items'][0]['price_data']['product_data']['name'] );
		$this->assertSame( 'general', $params['metadata']['ticket_type'] );
		$this->assertTrue( $this->pay_session() );
		$this->assertArrayNotHasKey( 'ticket_type', $this->requests_to( 'issue-ticket-passes' )[0]['input'], 'Single-price shows send what they always did.' );
	}

	public function test_unlimited_shows_need_no_hold_count(): void {
		$statuses = array();
		add_filter(
			'woocommerce_order_query_args',
			static function ( array $args ) use ( &$statuses ): array {
				$statuses[] = (array) ( $args['status'] ?? array() );
				return $args;
			}
		);
		$this->checkout();
		$this->assertNotContains( array( 'wc-pending' ), $statuses );
		// A limited show does count holds, so the check above can fail.
		$this->offer['remaining'] = 10;
		$this->checkout();
		$this->assertContains( array( 'wc-pending' ), $statuses );
	}
}

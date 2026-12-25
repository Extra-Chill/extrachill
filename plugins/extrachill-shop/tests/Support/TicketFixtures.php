<?php
/**
 * Ticket sale fixtures for managed WordPress tests.
 *
 * @package ExtraChillShop\Tests\Support
 */

namespace ExtraChillShop\Tests\Support;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;

require_once __DIR__ . '/ShopCommerceFixtures.php';

/**
 * Sells tickets to a show on the Events site for the venue of ShopCommerceFixtures.
 *
 * Events answers through its real transport: the show's offer is `$offer`, and
 * `events_answers()` changes what one of its ticket operations answers.
 */
trait TicketFixtures {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	/** @var string The first Session Stripe creates in a test; also the ticket order's reference. */
	private string $session = 'cs_test_1';

	/** @var int A show on the Events site. */
	private int $event;

	/** @var int The signed-in buyer. */
	private int $buyer;

	/** @var array What Events offers for the show. */
	private array $offer;

	/** @var bool Whether a pass was already scanned at the door. */
	private bool $redeemed = false;

	/** @var int[] Orders WooCommerce completed a payment for, one entry per payment. */
	private array $payments = array();

	/** Put a show on sale: two $10 tickets cost the buyer $22.97 at the default fees. */
	public function set_up(): void {
		$this->set_up_shop();
		// Production keeps orders in WooCommerce's order tables.
		wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled() );
		$this->event = ec_with_blog(
			EC_BLOG_ID_EVENTS,
			static fn(): int => self::factory()->post->create(
				array(
					'post_type'  => 'data_machine_events',
					'post_title' => 'Lo-Fi show',
				)
			)
		);
		$this->offer = array(
			'event_id'    => $this->event,
			'title'       => 'Lo-Fi show',
			'url'         => 'https://events.extrachill.com/show',
			'enabled'     => true,
			'sale_open'   => true,
			'remaining'   => null,
			'price_minor' => 1000,
			'currency'    => 'usd',
			'seller'      => $this->seller,
		);

		$this->owner_abilities['extrachill/get-event-ticket-offer'] = fn(): array => $this->offer;
		$this->events_answers( 'issue-ticket-passes', $this->issued() );
		$this->events_answers( 'get-event-ticket-seller', fn(): array => array( 'seller' => $this->offer['seller'] ) );
		$this->events_answers( 'record-checkout-ticket-sales', array( 'recorded' => true ) );
		$this->events_answers( 'restore-ticket-passes', array( 'restored' => 2 ) );
		$this->events_answers(
			'get-ticket-order-status',
			fn(): array => array(
				'event_id'     => $this->event,
				'passes'       => array(),
				'any_redeemed' => $this->redeemed,
				'refundable'   => ! $this->redeemed,
			)
		);
		$this->events_answers(
			'revoke-ticket-passes',
			fn() => $this->redeemed ? new \WP_Error( 'ticket_already_redeemed', 'Already redeemed.', array( 'status' => 409 ) ) : array( 'revoked' => true )
		);
		add_action(
			'woocommerce_payment_complete',
			function ( $order_id ): void {
				$this->payments[] = (int) $order_id;
			}
		);

		$this->buyer = self::factory()->user->create();
		wp_set_current_user( $this->buyer );
	}

	/** Every site switch must be restored. */
	public function assert_post_conditions(): void {
		parent::assert_post_conditions();
		$this->assertSame( array(), $this->unexpected_http, 'No request leaves the test.' );
		$this->assertSame( array(), $this->stripe->unexpected, 'Every Stripe request is expected.' );
		$this->assertSame( EC_BLOG_ID_SHOP, get_current_blog_id() );
		$this->assertFalse( ms_is_switched(), 'Every switch_to_blog() is restored.' );
	}

	/** Set what Events answers for an operation: a value, an error or a callback. */
	private function events_answers( string $operation, $answer ): void {
		$this->owner_abilities[ 'extrachill/' . $operation ] = $answer instanceof \Closure ? $answer : static fn() => $answer;
	}

	/** What Events answers for an issuance. */
	private function issued( string $status = 'issued', int $emails_failed = 0 ): array {
		return array(
			'status'        => $status,
			'passes'        => array(),
			'emails_failed' => $emails_failed,
		);
	}

	/** Start a checkout for two tickets. */
	private function checkout( array $overrides = array() ) {
		return extrachill_shop_start_ticket_checkout(
			array_merge(
				array(
					'event'          => $this->event,
					'quantity'       => 2,
					'name'           => 'Buyer',
					'email'          => 'buyer@example.com',
					'terms_accepted' => true,
				),
				$overrides
			)
		);
	}

	/** Parameters of the last Session Shop asked Stripe for. */
	private function last_session(): array {
		$sessions = $this->stripe->created_sessions();
		return end( $sessions )['params'];
	}

	/** The ticket order with this reference, read from the database. */
	private function order( string $reference = '' ): \WC_Order {
		$reference = $reference ? $reference : $this->session;
		$order     = extrachill_shop_get_ticket_order( $reference );
		$this->assertInstanceOf( \WC_Order::class, $order, "Ticket order $reference" );
		return $this->reload( $order );
	}

	/** IDs of every ticket order there is. */
	private function ticket_orders_stored(): array {
		return wc_get_orders( extrachill_shop_ticket_order_query( array( 'return' => 'ids', 'limit' => -1, 'status' => 'any' ) ) );
	}

	/** Deliver Stripe's report that a Session was paid. */
	private function pay_session( string $reference = '', string $intent = 'pi_ticket', array $fields = array() ) {
		return $this->stripe_event( 'checkout.session.completed', $this->paid_session( $reference ? $reference : $this->session, $fields + array( 'customer_email' => 'buyer@example.com' ), $intent ) );
	}

	/** Start a checkout and pay it. */
	private function buy( array $overrides = array(), string $intent = 'pi_ticket' ): \WC_Order {
		$checkout = $this->checkout( $overrides );
		$this->assertIsArray( $checkout );
		$this->assertTrue( $this->pay_session( $checkout['session_id'], $intent ) );
		return $this->order( $checkout['session_id'] );
	}

	/** Change fields on a stored order without going through a checkout. */
	private function change_order( string $reference, array $meta, string $status = '' ): void {
		$order = $this->order( $reference );
		foreach ( $meta as $key => $value ) {
			if ( null === $value ) {
				$order->delete_meta_data( $key );
			} else {
				$order->update_meta_data( $key, $value );
			}
		}
		if ( '' !== $status ) {
			$order->set_status( $status );
		}
		$order->save();
	}

	/** An offer with a GA and a VIP type, as Events returns it when read with a code. */
	private function tiered_offer( ?array $code = null, bool $invalid = false ): void {
		$this->offer['ticket_types'] = array(
			array(
				'id'               => 'ga',
				'name'             => 'GA',
				'price_minor'      => 1000,
				'unit_price_minor' => $code ? 800 : 1000,
				'remaining'        => null,
				'code_applies'     => (bool) $code,
			),
			array(
				'id'               => 'vip',
				'name'             => 'VIP',
				'price_minor'      => 3000,
				'unit_price_minor' => 3000,
				'remaining'        => 2,
				'code_applies'     => false,
			),
		);
		$this->offer['code']         = $code;
		$this->offer['code_invalid'] = $invalid;
	}

	/** Mark an order paid as fulfilment would, without the webhook. */
	private function mark_paid( string $reference, string $intent ): void {
		$this->paid_session( $reference, array(), $intent );
		$order = $this->order( $reference );
		$order->update_meta_data( '_extrachill_payment_intent', $intent );
		$order->set_status( 'completed' );
		$order->save();
	}

	/** Run a callback as someone else. */
	private function as_user( int $user_id, callable $callback ) {
		$previous = get_current_user_id();
		wp_set_current_user( $user_id );
		try {
			return $callback();
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/** Refund an order as the venue's owner. */
	private function refund_tickets( string $reference = '' ) {
		return $this->as_user( $this->owner, fn() => extrachill_shop_refund_ticket_order( array( 'order_reference' => $reference ? $reference : $this->session ) ) );
	}

	/** Refund everyone at the show as the venue's owner. */
	private function refund_show() {
		return $this->as_user( $this->owner, fn() => extrachill_shop_refund_event_ticket_orders( array( 'event_id' => $this->event ) ) );
	}

	/** Deliver Stripe's report that a charge was refunded in full. */
	private function charge_refunded( array $changes = array() ) {
		return $this->stripe_event( 'charge.refunded', $this->refunded_charge( $changes ) );
	}

	/** A charge as Stripe reports it once refunded; real charges carry no PaymentIntent metadata. */
	private function refunded_charge( array $changes = array() ): array {
		return array_merge(
			array(
				'id'             => 'ch_ticket',
				'object'         => 'charge',
				'refunded'       => true,
				'disputed'       => false,
				'payment_intent' => 'pi_ticket',
				'metadata'       => array(),
				'refunds'        => array(
					'object'   => 'list',
					'url'      => '/v1/charges/ch_ticket/refunds',
					'has_more' => false,
					'data'     => array(
						array(
							'id'       => 're_ticket',
							'object'   => 'refund',
							'amount'   => 2297,
							'created'  => 1700000000,
							'status'   => 'succeeded',
							'metadata' => array(),
						),
					),
				),
			),
			$changes
		);
	}

	/** Amounts refunded on an order, oldest first. */
	private function refunded_amounts( \WC_Order $order ): array {
		return array_reverse( array_map( static fn( $refund ) => (float) $refund->get_amount(), $order->get_refunds() ) );
	}

	/** Override the network's fees. */
	private function set_fees( array $fees ): void {
		update_site_option( 'extrachill_commerce_fees', $fees );
	}

	/** Override, or with null clear, the show's fees. */
	private function set_event_fees( ?array $fees ): void {
		ec_with_blog( EC_BLOG_ID_EVENTS, fn() => null === $fees ? delete_post_meta( $this->event, EC_COMMERCE_FEE_EVENT_META ) : update_post_meta( $this->event, EC_COMMERCE_FEE_EVENT_META, $fees ) );
	}

	/** Override the venue's fees. */
	private function set_seller_fees( array $fees ): void {
		update_option( EC_COMMERCE_FEE_SELLER_OPTION_PREFIX . $this->seller['type'] . ':' . $this->seller['id'], $fees );
	}

	/** Forget who pays the venue's processing fees. */
	private function forget_fee_payer(): void {
		$name   = 'extrachill_shop_stripe_seller_venue:' . $this->seller['id'];
		$record = get_option( $name );
		unset( $record['fee_payer'] );
		update_option( $name, $record );
	}
}

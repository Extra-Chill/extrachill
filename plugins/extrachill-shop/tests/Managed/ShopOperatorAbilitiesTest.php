<?php
/**
 * The operator abilities behind `wp extrachill shop`.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\PriorityBoostFixtures;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';
require_once dirname( __DIR__ ) . '/Support/PriorityBoostFixtures.php';

final class ShopOperatorAbilitiesTest extends WP_UnitTestCase {
	use PriorityBoostFixtures;
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const ABILITIES = array(
		'extrachill/shop-list-sellers'         => array(),
		'extrachill/shop-operator-list-orders' => array(),
		'extrachill/shop-get-order'            => array( 'id' => 1 ),
		'extrachill/shop-replay-webhook'       => array( 'event_id' => 'evt_1' ),
		'extrachill/shop-retry-priority-boost' => array( 'order_id' => 1 ),
	);

	public function set_up(): void {
		$this->set_up_shop();
		$this->open_priority_boost();
		$operator = self::factory()->user->create_and_get();
		$operator->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $operator->ID );
	}

	private function run_ability( string $name, array $input = array() ) {
		return wp_get_ability( 'extrachill/' . $name )->execute( $input );
	}

	/** An order recorded for a seller. */
	private function seller_order( string $seller, string $status = 'processing' ): WC_Order {
		$order = $this->create_order( $this->create_product( null ) );
		$order->update_meta_data( '_extrachill_seller', $seller );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	public function test_registers_five_operator_abilities_gated_on_manage_woocommerce(): void {
		$callback = new ReflectionProperty( WP_Ability::class, 'permission_callback' );
		$gated    = array_filter( wp_get_abilities(), static fn( $ability ) => 'extrachill_shop_operator_permission' === $callback->getValue( $ability ) );
		$this->assertEqualsCanonicalizing( array_keys( self::ABILITIES ), array_values( array_map( static fn( $ability ) => $ability->get_name(), $gated ) ) );

		foreach ( self::ABILITIES as $name => $input ) {
			$this->assertTrue( wp_get_ability( $name )->check_permissions( $input ), $name );
		}
		// Owning a seller's finances does not make someone an operator.
		foreach ( array( $this->owner, 0 ) as $user ) {
			wp_set_current_user( $user );
			foreach ( self::ABILITIES as $name => $input ) {
				$this->assertFalse( wp_get_ability( $name )->check_permissions( $input ), $name );
			}
		}
	}

	public function test_list_sellers_merges_product_owners_and_stripe_records(): void {
		$artist = $this->create_artist( 'Operator Band' );
		$this->create_product( $artist );
		$this->create_product( $artist );
		update_option( 'extrachill_shop_stripe_seller_bogus', array( 'account_id' => 'acct_x' ) );
		$artist_key = 'artist:' . $artist['id'];
		$venue_key  = 'venue:' . $this->seller['id'];

		$sellers = $this->run_ability( 'shop-list-sellers' )['sellers'];

		$this->assertSame( array( $artist_key, $venue_key ), array_column( $sellers, 'key' ) );
		$this->assertSame( array( 2, 0 ), array_column( $sellers, 'products' ) );
		$this->assertSame( array( 'Operator Band', 'Lo-Fi' ), array_column( $sellers, 'name' ) );
		$this->assertSame( array( '', $this->account ), array_column( $sellers, 'stripe_account' ) );
		$this->assertTrue( $sellers[1]['onboarding_complete'] );
		$this->assertSame( array( $venue_key ), array_column( $this->run_ability( 'shop-list-sellers', array( 'type' => 'venue' ) )['sellers'], 'key' ) );
	}

	public function test_operator_list_orders_filters_by_order_seller_and_status(): void {
		$artist    = $this->seller_order( 'artist:8121' );
		$completed = $this->seller_order( 'artist:8121', 'completed' );
		$venue     = $this->seller_order( 'venue:8122' );
		$held      = $this->seller_order( 'venue:8122', 'on-hold' );

		// Every WooCommerce status is listed by default.
		$all = $this->run_ability( 'shop-operator-list-orders' );
		$this->assertSame( 4, $all['total'] );
		$this->assertEqualsCanonicalizing( array( $artist->get_id(), $completed->get_id(), $venue->get_id(), $held->get_id() ), array_column( $all['orders'], 'id' ) );

		$one = $this->run_ability(
			'shop-operator-list-orders',
			array(
				'seller' => array(
					'type' => 'artist',
					'id'   => 8121,
				),
				'status' => 'processing',
			)
		);
		$this->assertSame( 1, $one['total'] );
		$this->assertSame( array( $artist->get_id() ), array_column( $one['orders'], 'id' ) );
		$this->assertSame( 'artist:8121', $one['orders'][0]['seller'] );

		// The ability's schema refuses these too; the callback has its own stable errors.
		$this->assertSame( 'invalid_status', extrachill_shop_ability_operator_list_orders( array( 'status' => 'shipped' ) )->get_error_code() );
		$label = array(
			'type' => 'label',
			'id'   => 1,
		);
		$this->assertSame( 'invalid_seller', extrachill_shop_ability_operator_list_orders( array( 'seller' => $label ) )->get_error_code() );
	}

	public function test_get_order_reports_seller_payment_refs_and_boost_receipts(): void {
		$order = $this->boost_order( 'processing' );
		$order->update_meta_data( '_extrachill_seller', 'promoter:9' );
		$order->update_meta_data(
			'_extrachill_checkout_sessions',
			array(
				'cs_old' => 'acct_p',
				'cs_new' => 'acct_p',
			)
		);
		$order->update_meta_data( '_extrachill_stripe_account', 'acct_p' );
		$order->update_meta_data( '_extrachill_payment_intent', 'pi_1' );
		$order->save();
		$input = array( 'id' => $order->get_id() );

		$result = $this->run_ability( 'shop-get-order', $input );

		$this->assertSame(
			array(
				'type' => 'promoter',
				'id'   => 9,
			),
			$result['seller']
		);
		$this->assertSame( 'acct_p', $result['stripe_account'] );
		$this->assertSame( 'pi_1', $result['payment_intent'] );
		$this->assertSame( array( 'cs_old', 'cs_new' ), $result['checkout_sessions'] );
		$this->assertSame( 'Event Priority Boost', $result['items'][0]['name'] );
		$this->assertSame(
			array(
				'event'   => 'event-slug',
				'title'   => 'Event title',
				'granted' => false,
			),
			$result['items'][0]['priority_boost']
		);

		$order->update_meta_data( '_extrachill_priority_boost_receipt_' . $this->item_ids( $order )[0], array( 'operation_id' => 'x' ) );
		$order->save();
		$this->assertTrue( $this->run_ability( 'shop-get-order', $input )['items'][0]['priority_boost']['granted'] );
		$this->assertSame( 'order_not_found', $this->run_ability( 'shop-get-order', array( 'id' => $order->get_id() + 1000 ) )->get_error_code() );
	}

	public function test_replay_fetches_event_from_stripe_and_routes_it(): void {
		$this->stripe->events['evt_1'] = array(
			'type'     => 'customer.created',
			'livemode' => false,
			'data'     => array(
				'object' => array(
					'id'       => 'cus_1',
					'object'   => 'customer',
					'metadata' => array( 'kind' => '' ),
				),
			),
		);
		$routed = array();
		add_action(
			'extrachill_shop_unhandled_webhook',
			static function ( $type ) use ( &$routed ) {
				$routed[] = $type;
			}
		);

		$result = $this->run_ability(
			'shop-replay-webhook',
			array(
				'event_id' => 'evt_1',
				'account'  => 'acct_9',
			)
		);

		$this->assertSame( array( 'GET events/evt_1' ), array_column( $this->stripe->calls, 'call' ) );
		$this->assertSame( 'acct_9', $this->stripe->calls[0]['account'] );
		$this->assertTrue( $result['routed'] );
		$this->assertSame( array( 'customer.created' ), $routed );
		$this->assertSame( 'acct_9', $result['account'] );
		$this->assertSame( 'customer.created', $result['type'] );

		$this->assertSame( 'invalid_event', extrachill_shop_ability_replay_webhook( array( 'event_id' => 'pi_1' ) )->get_error_code() );
		$this->assertSame( 'stripe_event_not_found', $this->run_ability( 'shop-replay-webhook', array( 'event_id' => 'evt_2' ) )->get_error_code() );
		$this->assertCount( 1, $routed );
	}

	public function test_retry_grants_only_unreceipted_boosts_and_reports_each(): void {
		$order = $this->boost_order( 'completed', 2 );
		$items = $this->item_ids( $order );
		$order->update_meta_data( '_extrachill_priority_boost_receipt_' . $items[0], array( 'operation_id' => 'earlier' ) );
		$order->save();
		$input = array( 'order_id' => $order->get_id() );

		$result = $this->run_ability( 'shop-retry-priority-boost', $input );

		$this->assertSame( array( 'already_granted', 'granted' ), array_column( $result['items'], 'result' ) );
		$this->assertSame( $items, array_column( $result['items'], 'item_id' ) );
		$this->assertCount( 1, $this->grants );
		$this->assertSame( 'shop-order:' . $order->get_id() . ':item:' . $items[1], $this->grants[0]['input']['idempotency_key'] );
		// Both receipts are read back from the database, so the order was saved.
		$this->assertSame( array( 'operation_id' => 'earlier' ), $this->receipt( $order ) );
		$this->assertSame( $this->granted()['receipt'], $this->receipt( $order, 1 ) );

		// Re-running is a no-op.
		$again = $this->run_ability( 'shop-retry-priority-boost', $input );
		$this->assertSame( array( 'already_granted', 'already_granted' ), array_column( $again['items'], 'result' ) );
		$this->assertCount( 1, $this->grants );
	}

	public function test_retry_reports_owner_errors_and_unpaid_orders(): void {
		$this->refuse_grants( 'rest_forbidden', 'nope' );
		$order  = $this->boost_order();
		$result = $this->run_ability( 'shop-retry-priority-boost', array( 'order_id' => $order->get_id() ) );
		$this->assertSame( 'rest_forbidden', $result['items'][0]['error'] );
		$this->assertSame( array( 'Priority boost pending: Events owner returned rest_forbidden.' ), $this->boost_notes( $order ) );

		$unpaid = $this->boost_order( 'pending' );
		$this->assertSame( 'priority_boost_order_not_paid', $this->run_ability( 'shop-retry-priority-boost', array( 'order_id' => $unpaid->get_id() ) )['items'][0]['error'] );
		$this->assertCount( 1, $this->grants );

		$plain = $this->create_order( $this->create_product( null ) );
		$this->assertSame( 'no_priority_boost', $this->run_ability( 'shop-retry-priority-boost', array( 'order_id' => $plain->get_id() ) )->get_error_code() );
		$this->assertSame( 'order_not_found', $this->run_ability( 'shop-retry-priority-boost', array( 'order_id' => $plain->get_id() + 1000 ) )->get_error_code() );
	}
}

<?php
/**
 * Paid Priority Boosts: the grant requested from Events, its receipt, and bounded retries.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\PriorityBoostFixtures;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';
require_once dirname( __DIR__ ) . '/Support/PriorityBoostFixtures.php';

final class PriorityBoostTest extends WP_UnitTestCase {
	use PriorityBoostFixtures;
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	public function set_up(): void {
		$this->set_up_shop();
		$this->open_priority_boost();
		wp_set_current_user( 0 );
	}

	/** Pay for a boost as a buyer does; WooCommerce completes the order and Shop asks for the grant. */
	private function purchase( string $slug = 'event-slug', string $title = 'Event title' ): WC_Order {
		$order = $this->boost_order( 'pending', 1, $slug, $title );
		$this->assertTrue( $order->payment_complete() );
		$order = $this->reload( $order );
		$this->assertSame( 'completed', $order->get_status() );
		return $order;
	}

	/** @return array<int,ActionScheduler_Action> Retries waiting for an order, by action ID. */
	private function queued_retries( WC_Order $order ): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => 'extrachill_shop_retry_priority_boost',
				'args'     => array( $order->get_id() ),
				'group'    => 'extrachill-shop',
				'status'   => 'pending',
				'per_page' => -1,
			)
		);
	}

	private function retry_time( WC_Order $order ): int {
		$queued = $this->queued_retries( $order );
		$this->assertCount( 1, $queued );
		return reset( $queued )->get_schedule()->get_date()->getTimestamp();
	}

	/** Run the queued retry as Action Scheduler does. */
	private function run_retry( WC_Order $order ): void {
		$queued = $this->queued_retries( $order );
		$this->assertCount( 1, $queued );
		$action = key( $queued );
		ActionScheduler::runner()->process_action( $action );
		$this->assertSame( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler::store()->get_status( $action ) );
	}

	/** @return string[] Assertion nonces sent, oldest first. */
	private function nonces(): array {
		return array_map( static fn( $grant ) => $grant['headers']['X-EC-Service-Nonce'], $this->grants );
	}

	private function assert_pending( WC_Order $order, string $code ): void {
		$this->assertSame( '', $this->receipt( $order ) );
		$this->assertSame( array( 'Priority boost pending: Events owner returned ' . $code . '.' ), $this->boost_notes( $order ) );
	}

	public function test_purchase_uses_events_owner_ability_and_stores_receipt(): void {
		$order = $this->purchase();

		$this->assertCount( 1, $this->grants );
		$request = $this->requests_to( 'grant-event-priority-boost' )[0];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 0, $request['user'] );
		$grant = $this->grants[0];
		$this->assertSame( '/wp-json/wp-abilities/v1/abilities/extrachill/grant-event-priority-boost/run', wp_parse_url( $grant['url'], PHP_URL_PATH ) );
		$this->assertSame( wp_parse_url( ec_get_site_url( 'events' ), PHP_URL_HOST ), $grant['headers']['Host'] );
		$this->assertSame( 'extrachill.events.priority-boost', $grant['headers']['X-EC-Service-ID'] );
		$this->assertSame( 'extrachill/events:priority-boost', $grant['headers']['X-EC-Service-Scope'] );
		$this->assertSame(
			array(
				'event'              => 'event-slug',
				'external_reference' => 'shop-order:' . $order->get_id(),
				'idempotency_key'    => 'shop-order:' . $order->get_id() . ':item:' . $this->item_ids( $order )[0],
			),
			$grant['input']
		);
		$this->assertSame( $this->granted()['receipt'], $this->receipt( $order ) );
		$this->assertSame( array( 'Priority boost granted for event: Event title' ), $this->boost_notes( $order ) );
	}

	public function test_paid_fulfillment_as_user_zero_requests_service_authority(): void {
		$this->purchase();

		$this->assertSame( 0, get_current_user_id() );
		$this->assertCount( 1, $this->grants );
		$headers = $this->grants[0]['headers'];
		$this->assertArrayNotHasKey( 'X-EC-Internal-User', $headers );
		$this->assertSame( (string) EC_BLOG_ID_SHOP, $headers['X-EC-Service-Source-Site'] );
		$this->assertSame( (string) EC_BLOG_ID_EVENTS, $headers['X-EC-Service-Target-Site'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $headers['X-EC-Service-Signature'] );
	}

	/** @dataProvider untrusted_callers */
	public function test_unpaid_anonymous_and_customer_contexts_cannot_request_authority( bool $signed_in ): void {
		wp_set_current_user( $signed_in ? self::factory()->user->create( array( 'role' => 'customer' ) ) : 0 );
		$order = $this->boost_order( 'pending' );

		extrachill_shop_handle_priority_boost_purchase( $order->get_id() );

		$this->assertSame( array(), $this->grants );
		$this->assert_pending( $order, 'priority_boost_order_not_paid' );
	}

	/** @return array<string,array{0:bool}> */
	public static function untrusted_callers(): array {
		return array(
			'anonymous' => array( false ),
			'customer'  => array( true ),
		);
	}

	public function test_exact_replay_does_not_call_owner_again(): void {
		$order = $this->boost_order();
		$order->update_meta_data( '_extrachill_priority_boost_receipt_' . $this->item_ids( $order )[0], array( 'operation_id' => 'existing' ) );
		$order->save();

		extrachill_shop_handle_priority_boost_purchase( $order->get_id() );

		$this->assertSame( array(), $this->grants );
		$this->assertSame( array(), $this->boost_notes( $order ) );
		$this->assertSame( array( 'operation_id' => 'existing' ), $this->receipt( $order ) );
	}

	public function test_conflicting_replay_remains_pending(): void {
		$this->refuse_grants( 'priority_boost_idempotency_conflict', 'Conflict.', 409 );
		$this->assert_pending( $this->purchase( 'other-event', 'Other event' ), 'priority_boost_idempotency_conflict' );
	}

	public function test_missing_owner_ability_remains_pending(): void {
		$this->refuse_grants( 'rest_ability_not_found', 'Ability not found.', 404 );
		$this->assert_pending( $this->purchase(), 'rest_ability_not_found' );
	}

	public function test_owner_error_does_not_leak_message_into_order_note(): void {
		$this->refuse_grants( 'events_internal_error', 'Sensitive owner detail.', 500 );
		$order = $this->purchase();
		$this->assertStringNotContainsString( 'Sensitive', implode( ' ', $this->notes( $order ) ) );
		$this->assertStringContainsString( 'events_internal_error', $this->boost_notes( $order )[0] );
	}

	public function test_transport_assertion_failure_retries_with_fresh_assertion(): void {
		$this->refuse_grants( 'ec_service_assertion_unavailable', 'Assertion provider detail.', 503 );
		$order = $this->purchase();
		$this->assertSame( '', $this->receipt( $order ) );
		$this->answer_grants( fn() => $this->granted() );
		extrachill_shop_handle_priority_boost_purchase( $order->get_id() );

		$this->assertCount( 2, $this->grants );
		$this->assertCount( 2, array_unique( $this->nonces() ) );
		$this->assertSame( $this->granted()['receipt'], $this->receipt( $order ) );
		$this->assertStringNotContainsString( 'provider detail', implode( ' ', $this->notes( $order ) ) );
	}

	public function test_fresh_transport_attempts_preserve_events_business_idempotency(): void {
		$attempt = 0;
		$this->answer_grants(
			function () use ( &$attempt ) {
				return $this->granted( 0 < $attempt++ );
			}
		);
		$order = $this->boost_order();
		$items = $order->get_items();
		$item  = reset( $items );

		$first  = extrachill_shop_grant_event_priority_boost( $order, $item );
		$second = extrachill_shop_grant_event_priority_boost( $order, $item );

		$this->assertFalse( $first['replayed'] );
		$this->assertTrue( $second['replayed'] );
		$this->assertCount( 2, array_unique( $this->nonces() ) );
		$this->assertSame( $this->grants[0]['input'], $this->grants[1]['input'] );
	}

	public function test_invalid_owner_response_remains_pending_without_leaking_fields(): void {
		$this->answer_grants( fn() => $this->granted() + array( 'payment_secret' => 'must-not-leak' ) );
		$order = $this->purchase();
		$this->assert_pending( $order, 'priority_boost_owner_response_invalid' );
		$this->assertStringNotContainsString( 'must-not-leak', wp_json_encode( array( $this->reload( $order )->get_data(), $this->notes( $order ) ) ) );
	}

	public function test_mismatched_owner_event_response_remains_pending(): void {
		$this->answer_grants( fn() => array_replace_recursive( $this->granted(), array( 'event' => array( 'slug' => 'different-event' ) ) ) );
		$this->assert_pending( $this->purchase(), 'priority_boost_owner_response_invalid' );
	}

	public function test_provider_unavailable_remains_retryable(): void {
		$this->refuse_grants( 'owner_runtime_unavailable', 'Provider unavailable.', 503 );
		$order = $this->purchase();
		$this->assert_pending( $order, 'owner_runtime_unavailable' );
		$this->assertCount( 1, $this->queued_retries( $order ) );
	}

	public function test_failed_grant_schedules_bounded_retry(): void {
		$this->refuse_grants( 'ec_service_assertion_denied', 'Denied.' );
		$order = $this->purchase();

		$this->assertGreaterThan( time(), $this->retry_time( $order ) );
		$this->assertSame( '1', $this->reload( $order )->get_meta( '_extrachill_priority_boost_retry_attempts' ) );

		// A second failure while a retry is queued does not double-schedule.
		extrachill_shop_handle_priority_boost_purchase( $order->get_id() );
		$this->assertCount( 2, $this->grants );
		$this->assertCount( 1, $this->queued_retries( $order ) );
	}

	public function test_retry_picks_up_pending_grant(): void {
		$this->refuse_grants( 'ec_service_assertion_denied', 'Denied.' );
		$order = $this->purchase();
		$this->assertSame( '', $this->receipt( $order ) );

		$this->answer_grants( fn() => $this->granted() );
		$this->run_retry( $order );

		$this->assertSame( $this->granted()['receipt'], $this->receipt( $order ) );
		$this->assertContains( 'Priority boost granted for event: Event title', $this->boost_notes( $order ) );
		$this->assertCount( 2, $this->boost_notes( $order ) );
		$this->assertSame( array(), $this->queued_retries( $order ) );
		$this->assertSame( 'shop-order:' . $order->get_id() . ':item:' . $this->item_ids( $order )[0], $this->grants[1]['input']['idempotency_key'] );
	}

	public function test_failing_retry_reschedules_with_backoff(): void {
		$this->refuse_grants( 'events_internal_error', 'Down.', 500 );
		$order = $this->purchase();
		$first = $this->retry_time( $order );

		$this->run_retry( $order );

		$this->assertGreaterThan( $first, $this->retry_time( $order ) );
		$this->assertSame( '2', $this->reload( $order )->get_meta( '_extrachill_priority_boost_retry_attempts' ) );
	}

	public function test_retry_skips_orders_no_longer_completed(): void {
		$order = $this->boost_order( 'refunded' );
		extrachill_shop_retry_priority_boost( $order->get_id() );
		$this->assertSame( array(), $this->grants );
	}

	public function test_retries_stop_after_backoff_is_exhausted(): void {
		$this->refuse_grants( 'events_internal_error', 'Down.', 500 );
		$order = $this->boost_order();
		$order->update_meta_data( '_extrachill_priority_boost_retry_attempts', (string) count( extrachill_shop_priority_boost_retry_delays() ) );
		$order->save();

		extrachill_shop_retry_priority_boost( $order->get_id() );
		extrachill_shop_retry_priority_boost( $order->get_id() );

		$this->assertCount( 2, $this->grants );
		$this->assertSame( array(), $this->queued_retries( $order ) );
		$this->assertCount( 1, array_filter( $this->notes( $order ), static fn( $note ) => str_contains( $note, 'retries exhausted' ) ) );
	}
}

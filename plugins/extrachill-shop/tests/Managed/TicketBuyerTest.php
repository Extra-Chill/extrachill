<?php
/**
 * What ticket buyers agree to, see in their account, recover and claim, on real WordPress and WooCommerce.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\TicketFixtures;

require_once dirname( __DIR__ ) . '/Support/TicketFixtures.php';

final class TicketBuyerTest extends WP_UnitTestCase {
	use TicketFixtures;

	/** A paid ticket order bought with an email address, by a guest unless it has an owner. */
	private function recovery_order( string $reference, string $email, int $owner = 0, string $status = 'completed' ): WC_Order {
		$order = wc_create_order( array( 'customer_id' => $owner ) );
		$order->set_billing_email( $email );
		$order->set_status( $status );
		$order->update_meta_data( EXTRACHILL_SHOP_ORDER_KIND_META, EXTRACHILL_SHOP_TICKET_KIND );
		$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFERENCE_META, $reference );
		$order->save();
		return $order;
	}

	/** A paid order for something else. */
	private function other_order( string $email ): WC_Order {
		$order = $this->recovery_order( '', $email );
		$order->delete_meta_data( EXTRACHILL_SHOP_ORDER_KIND_META );
		$order->save();
		return $order;
	}

	/** Ask for tickets by email, with the persistent cache production keeps its rate limits in. */
	private function ask( string $email, string $ip, bool $signed_in, string $captcha ): string {
		$previous = wp_using_ext_object_cache( true );
		try {
			return extrachill_shop_request_ticket_resend( $email, $ip, $signed_in, $captcha );
		} finally {
			wp_using_ext_object_cache( (bool) $previous );
		}
	}

	/** Arguments of the queued recovery jobs, oldest first. */
	private function recovery_jobs(): array {
		$jobs = as_get_scheduled_actions( array(
			'hook'     => 'extrachill_shop_email_recovered_tickets',
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => -1,
		) );
		ksort( $jobs );
		return array_values( array_map( static fn( $job ) => $job->get_args(), $jobs ) );
	}

	/** Every meta key stored for the buyer. */
	private function buyer_meta(): array {
		$keys = array_keys( get_user_meta( $this->buyer ) );
		sort( $keys );
		return $keys;
	}

	public function test_checkout_without_terms_is_rejected_before_stripe(): void {
		foreach ( array( array( 'terms_accepted' => false ), array( 'terms_accepted' => 'yes' ) ) as $overrides ) {
			$error = $this->checkout( $overrides );
			$this->assertSame( 'terms_required', $error->get_error_code() );
			$this->assertSame( 400, $error->get_error_data()['status'] );
			$this->assertSame( 'https://extrachill.com/terms-of-service/', $error->get_error_data()['terms_url'] );
		}
		$input = array(
			'event'    => $this->event,
			'quantity' => 2,
			'name'     => 'Buyer',
			'email'    => 'buyer@example.com',
		);
		$this->assertSame( 'terms_required', extrachill_shop_start_ticket_checkout( $input )->get_error_code() );
		$this->assertSame( array(), $this->stripe->calls );
		$this->assertSame( array(), $this->ticket_orders_stored() );
	}

	public function test_checkout_records_terms_version_and_buyer(): void {
		$meta     = $this->buyer_meta();
		$accepted = '';
		// Read as it is saved: the sandbox's SQLite database rewrites ISO 8601 dates.
		add_action(
			'woocommerce_after_order_object_save',
			static function ( $order ) use ( &$accepted ): void {
				$accepted = $order->get_meta( '_extrachill_terms_accepted_at' );
			}
		);
		$this->checkout();
		$order = $this->order();
		$this->assertSame( '2026-11-14', $order->get_meta( '_extrachill_terms_version' ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $accepted );
		$this->assertSame( strtotime( $accepted ), strtotime( $order->get_meta( '_extrachill_terms_accepted_at' ) ) );
		$this->assertSame( $this->buyer, $order->get_customer_id() );
		$this->assertSame( 'buyer@example.com', $order->get_billing_email() );
		$this->assertSame( 'Lo-Fi show', $order->get_meta( EXTRACHILL_SHOP_TICKET_EVENT_TITLE_META ) );
		$metadata = $this->last_session()['metadata'];
		$this->assertSame( '2026-11-14', $metadata['terms_version'] );
		$this->assertSame( $accepted, $metadata['terms_accepted_at'] );
		$this->assertSame( (string) $this->buyer, $metadata['buyer_user_id'] );
		// The order's customer is the buyer index; no user meta is written.
		$this->assertSame( $meta, $this->buyer_meta() );
	}

	public function test_guest_checkout_records_no_buyer(): void {
		$meta = $this->buyer_meta();
		wp_set_current_user( 0 );
		$this->checkout();
		$this->assertSame( 0, $this->order()->get_customer_id() );
		$this->assertArrayNotHasKey( 'buyer_user_id', $this->last_session()['metadata'] );
		$this->assertSame( $meta, $this->buyer_meta() );
	}

	public function test_account_tab_lists_the_buyers_paid_tickets(): void {
		$this->checkout();
		$this->events_answers( 'get-ticket-order-status', array(
			'event_id' => $this->event,
			'passes'   => array(
				array(
					'code'   => 'ABC234',
					'status' => 'active',
					'url'    => 'https://events.extrachill.com/show/guest-list/?pass=ABC234',
				),
				array(
					'code'   => 'DEF567',
					'status' => 'redeemed',
				),
			),
		) );
		// Unpaid Sessions stay off the list.
		$this->assertSame( array(), extrachill_shop_list_my_ticket_orders()['orders'] );
		$this->assertTrue( $this->pay_session() );
		$orders = extrachill_shop_list_my_ticket_orders()['orders'];
		$this->assertCount( 1, $orders );
		$this->assertSame( $this->session, $orders[0]['reference'] );
		$this->assertSame( $this->order()->get_id(), $orders[0]['order_id'] );
		$this->assertSame( 'issued', $orders[0]['status'] );
		$this->assertSame( 2, $orders[0]['quantity'] );
		$this->assertSame( 'ABC234', $orders[0]['passes'][0]['code'] );
		$this->assertSame( '', $orders[0]['passes'][1]['url'] );
		$html = extrachill_shop_account_tickets_html( $orders );
		$this->assertStringContainsString( 'Lo-Fi show', $html );
		$this->assertStringContainsString( 'Confirmed', $html );
		$this->assertStringContainsString( 'href="https://events.extrachill.com/show/guest-list/?pass=ABC234"', $html );
		$this->assertStringContainsString( 'DEF567 · Checked in', $html );
		$this->assertSame( 1, substr_count( $html, 'Open pass' ), 'Only active passes link out.' );
	}

	public function test_buyer_cannot_see_another_buyers_tickets(): void {
		$this->buy();
		$this->assertCount( 1, extrachill_shop_list_my_ticket_orders()['orders'] );
		$other   = self::factory()->user->create( array( 'user_email' => 'buyer@example.com' ) );
		$queries = array();
		add_filter(
			'woocommerce_order_query_args',
			static function ( array $args ) use ( &$queries ): array {
				$queries[] = $args;
				return $args;
			}
		);
		wp_set_current_user( $other );
		$this->assertSame( array(), extrachill_shop_list_my_ticket_orders()['orders'] );
		// The query is by the buyer's customer ID and the ticket kind.
		$query = end( $queries );
		$this->assertSame( $other, $query['customer_id'] );
		$this->assertContains( array(
			'key'   => EXTRACHILL_SHOP_ORDER_KIND_META,
			'value' => EXTRACHILL_SHOP_TICKET_KIND,
		), $query['meta_query'] );
		// A guest checkout under the same email never shows up either.
		wp_set_current_user( 0 );
		$this->checkout();
		$this->mark_paid( 'cs_test_2', 'pi_guest' );
		wp_set_current_user( $other );
		$this->assertSame( array(), extrachill_shop_list_my_ticket_orders()['orders'] );
		$this->assertSame( array(), extrachill_shop_get_buyer_ticket_orders( 0 ) );
		$this->assertStringContainsString( 'no ticket orders yet', extrachill_shop_account_tickets_html( array() ) );
	}

	public function test_account_menu_and_endpoint_registration(): void {
		$items = extrachill_shop_tickets_menu_item( array(
			'dashboard' => 'Dashboard',
			'orders'    => 'Orders',
			'downloads' => 'Downloads',
		) );
		$this->assertSame( array( 'dashboard', 'orders', 'tickets', 'downloads' ), array_keys( $items ) );
		$this->assertSame( 'Tickets', $items['tickets'] );
		$this->assertSame( 'Tickets', wc_get_account_menu_items()['tickets'], 'On the real My Account menu.' );
		$this->assertSame( 'tickets', extrachill_shop_tickets_query_var( array() )['tickets'] );
		$this->assertSame( 'tickets', WC()->query->get_query_vars()['tickets'] );
		$ability = wp_get_ability( 'extrachill/list-my-ticket-orders' );
		$this->assertTrue( $ability->check_permissions() );
		wp_set_current_user( 0 );
		$this->assertFalse( $ability->check_permissions(), 'Signed-in buyers only.' );
		$this->assertSame( 'boolean', wp_get_ability( 'extrachill/start-ticket-checkout' )->get_input_schema()['properties']['terms_accepted']['type'] );
	}

	public function test_recovery_resend_is_uniform_and_scopes_the_signed_batch_to_the_billing_inbox(): void {
		$this->recovery_order( 'cs_1', 'BUYER@example.com' );
		$this->recovery_order( 'cs_2', 'buyer@example.com', $this->buyer );
		$this->recovery_order( 'cs_3', 'other@example.com' );
		$this->recovery_order( 'cs_4', 'buyer@example.com', 0, 'pending' );
		$this->events_answers( 'email-recovered-ticket-passes', array( 'emailed' => 2 ) );
		ec_update_turnstile_secret_key( 'turnstile-secret' );
		$checked = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$checked ) {
				if ( 'https://challenges.cloudflare.com/turnstile/v0/siteverify' !== $url ) {
					return $pre;
				}
				$checked[] = $args['body']['response'];
				return array(
					'headers'  => array(),
					'body'     => wp_json_encode( array( 'success' => 'accepted' === $args['body']['response'] ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			0,
			3
		);

		$known   = $this->ask( 'Buyer@example.com', '192.0.2.1', false, 'accepted' );
		$unknown = $this->ask( 'unknown@example.com', '192.0.2.1', false, 'accepted' );
		$this->assertSame( $known, $unknown );
		$this->assertSame( $known, $this->ask( 'buyer@example.com', '192.0.2.1', false, 'rejected' ) );
		$this->assertSame( array( 'accepted', 'accepted', 'rejected' ), $checked );
		$this->assertSame( array( array( 'buyer@example.com' ), array( 'unknown@example.com' ) ), $this->recovery_jobs() );
		$this->assertSame( array(), $this->owner_requests );
		foreach ( $this->recovery_jobs() as $args ) {
			do_action( 'extrachill_shop_email_recovered_tickets', ...$args );
		}
		$calls = $this->requests_to( 'email-recovered-ticket-passes' );
		$this->assertCount( 1, $calls );
		$this->assertSame( 'extrachill.events.tickets', $calls[0]['service'] );
		$this->assertSame( 'buyer@example.com', $calls[0]['input']['email'] );
		$this->assertEqualsCanonicalizing( array( 'cs_1', 'cs_2' ), $calls[0]['input']['order_references'] );
	}

	public function test_recovery_limits_by_normalized_email_and_by_ip(): void {
		for ( $i = 1; $i <= 4; ++$i ) {
			$this->ask( $i % 2 ? 'Buyer@example.com' : 'buyer@example.com', '192.0.2.' . $i, true, '' );
		}
		$this->assertCount( 3, $this->recovery_jobs() );
		for ( $i = 1; $i <= 11; ++$i ) {
			$this->ask( "buyer$i@example.com", '192.0.2.100', true, '' );
		}
		$this->assertCount( 13, $this->recovery_jobs() );
	}

	public function test_only_a_valid_ticket_link_claims_matching_guest_orders_and_account_lists_them(): void {
		$email   = 'buyer@example.com';
		$claimer = self::factory()->user->create( array( 'user_email' => $email ) );
		$guest   = $this->recovery_order( 'cs_1', 'BUYER@example.com' );
		$other   = $this->recovery_order( 'cs_2', 'other@example.com' );
		$owned   = $this->recovery_order( 'cs_3', $email, $this->buyer );
		$merch   = $this->other_order( $email );
		$token   = extrachill_shop_create_ticket_link( $claimer, $email );

		$this->assertFalse( extrachill_shop_confirm_ticket_link( $this->buyer, $email, $token ) );
		$this->assertFalse( extrachill_shop_confirm_ticket_link( $claimer, 'other@example.com', $token ) );
		$this->assertFalse( extrachill_shop_confirm_ticket_link( $claimer, $email, $token . '0' ) );
		$this->assertSame( array(), extrachill_shop_get_buyer_ticket_orders( $claimer ) );

		$proof = str_repeat( 'a', 48 ) . '.' . ( time() - 1 );
		set_transient( 'ec_ticket_link_' . str_repeat( 'a', 48 ), 1 );
		$this->assertFalse( extrachill_shop_confirm_ticket_link( $claimer, $email, $proof . '.' . extrachill_shop_ticket_link_mac( $claimer, $email, $proof ) ) );
		$this->assertSame( 0, $this->reload( $guest )->get_customer_id() );
		$this->assertTrue( extrachill_shop_confirm_ticket_link( $claimer, $email, $token ) );
		$this->assertFalse( extrachill_shop_confirm_ticket_link( $claimer, $email, $token ) );
		$this->assertSame( $claimer, $this->reload( $guest )->get_customer_id() );
		$this->assertSame( 0, $this->reload( $other )->get_customer_id() );
		$this->assertSame( $this->buyer, $this->reload( $owned )->get_customer_id() );
		$this->assertSame( 0, $this->reload( $merch )->get_customer_id() );
		$this->assertSame( array( $guest->get_id() ), array_column( extrachill_shop_get_buyer_ticket_orders( $claimer ), 'order_id' ) );
	}

	public function test_woocommerce_email_only_backfill_excludes_ticket_orders(): void {
		$ticket   = $this->recovery_order( 'cs_1', 'buyer@example.com' );
		$merch    = $this->other_order( 'buyer@example.com' );
		$customer = self::factory()->user->create( array( 'user_email' => 'buyer@example.com' ) );
		// WooCommerce's own backfill links past guest orders by email alone.
		wc_update_new_customer_past_orders( $customer );
		$this->assertSame( $customer, $this->reload( $merch )->get_customer_id() );
		$this->assertSame( 0, $this->reload( $ticket )->get_customer_id() );
	}
}

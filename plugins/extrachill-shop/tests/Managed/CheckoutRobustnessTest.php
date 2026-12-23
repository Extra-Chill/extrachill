<?php
/**
 * Checkout robustness (#1400) on real WordPress and WooCommerce: stored seller
 * payability, one open Session per order, expired / failed / disputed
 * Sessions, and the trimmed webhook router.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class CheckoutRobustnessTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const PLATFORM_EXPRESS = array( 'type' => 'application', 'fees' => array( 'payer' => 'application_express' ) );

	private int $completed_payments = 0;

	public function set_up(): void {
		$this->set_up_shop();
		update_option( 'admin_email', 'admin@extrachill.com' );
		add_action( 'woocommerce_payment_complete', fn() => ++$this->completed_payments );
	}

	/** Two $10 shirts and $5 shipping. */
	private function order(): WC_Order {
		return $this->create_order( $this->create_product( $this->seller ) );
	}

	private function status( WC_Order $order ): string {
		return $this->reload( $order )->get_status();
	}

	/** Send a Session event for a Session the double knows, paid or not. */
	private function session_event( string $type, string $id, bool $paid = true, ?string $account = null ) {
		$session = $paid ? $this->paid_session( $id, array(), 'pi_' . $id ) : $this->stripe->sessions[ $id ];
		return $this->stripe_event( $type, $session, $account );
	}

	private function account_lookups(): array {
		return array_column( $this->stripe->requests( 'GET accounts/' ), 'call' );
	}

	private function account_updated( string $account, array $fields = array() ) {
		return $this->stripe_event( 'account.updated', $fields + array( 'id' => $account, 'object' => 'account', 'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true ), $account );
	}

	// ── Seller payability ────────────────────────────────────────────────────

	public function test_known_status_is_read_from_storage_without_calling_stripe(): void {
		$this->assertTrue( extrachill_shop_seller_can_receive_payments( $this->seller ) );
		extrachill_shop_update_stripe_account_by_id( $this->account, 'restricted', true );
		$this->assertFalse( extrachill_shop_seller_can_receive_payments( $this->seller ) );
		$this->assertSame( array(), $this->account_lookups() );
	}

	public function test_starting_checkout_makes_no_live_account_call(): void {
		// A stored payer (every account created or updated since #1560) needs no lookup.
		$this->connect_seller( $this->seller, $this->account, array( 'fee_payer' => 'application_express' ) );
		$this->start_checkout( $this->order() );
		$this->assertSame( array(), $this->account_lookups() );
	}

	public function test_unknown_status_falls_back_to_one_cached_live_check(): void {
		$seller = $this->create_venue( 'New Room' );
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_new', 'status' => 'pending' ) );
		$this->stripe->accounts['acct_new'] = array( 'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true );
		$this->assertTrue( extrachill_shop_seller_can_receive_payments( $seller ) );
		$this->assertTrue( extrachill_shop_seller_can_receive_payments( $seller ) );
		$this->assertSame( array( 'GET accounts/acct_new' ), $this->account_lookups() );
		$this->assertSame( 120, EXTRACHILL_SHOP_STRIPE_LIVE_STATUS_TTL );
	}

	public function test_failed_live_check_is_not_payable(): void {
		$seller = $this->create_venue( 'Down Room' );
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_down', 'status' => 'pending' ) );
		$this->stripe->failing = array( 'GET accounts/acct_down' );
		$this->assertFalse( extrachill_shop_seller_can_receive_payments( $seller ) );
		$this->assertSame( array( 'GET accounts/acct_down' ), $this->account_lookups() );
		$this->assertFalse( extrachill_shop_seller_can_receive_payments( $this->create_venue( 'No Account' ) ) );
	}

	public function test_account_updated_makes_the_status_known(): void {
		$seller = $this->create_venue( 'Hook Room' );
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_hook', 'status' => 'pending' ) );
		$this->assertTrue( $this->account_updated( 'acct_hook' ) );
		$this->assertTrue( extrachill_shop_seller_can_receive_payments( $seller ) );
		$this->assertSame( array(), $this->account_lookups() );
		$this->assertNotSame( '', extrachill_shop_get_seller_stripe_account_record( $seller )['status_synced_at'] );
	}

	public function test_account_updated_stores_who_pays_processing(): void {
		$seller = $this->create_venue( 'Express Room' );
		$payer  = static fn(): string => extrachill_shop_get_seller_stripe_account_record( $seller )['fee_payer'];
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_express', 'status' => 'pending' ) );
		$this->assertSame( '', $payer() );
		$this->assertTrue( $this->account_updated( 'acct_express', array( 'controller' => self::PLATFORM_EXPRESS ) ) );
		$this->assertSame( 'application_express', $payer() );
		$this->assertSame( 'application_express', extrachill_shop_get_seller_fee_payer( $seller ) );
		// A later payload without the controller hash keeps the known payer.
		$this->assertTrue( $this->account_updated( 'acct_express' ) );
		$this->assertSame( 'application_express', $payer() );
		// So does a status refresh that does not report it.
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_express', 'status' => 'active', 'status_synced_at' => gmdate( 'c' ) ) );
		$this->assertSame( 'application_express', $payer() );
		// A payer Stripe reports replaces the stored one.
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_express', 'status' => 'active', 'fee_payer' => 'account' ) );
		$this->assertSame( 'account', $payer() );
		$this->assertSame( array(), $this->account_lookups() );
	}

	public function test_new_account_record_keeps_the_payer_from_the_create_response(): void {
		// Account::create() responses carry controller.fees.payer (Express: the platform).
		$created = \Stripe\Account::constructFrom( array( 'id' => 'acct_created', 'object' => 'account', 'type' => 'express', 'controller' => self::PLATFORM_EXPRESS ) );
		$this->assertSame(
			array( 'account_id' => 'acct_created', 'status' => 'pending', 'onboarding_complete' => false, 'fee_payer' => 'application_express' ),
			extrachill_shop_new_stripe_account_record( $created )
		);
		// The create path stores it.
		$seller = $this->create_venue( 'Fresh Room' );
		$this->add_member( $seller, $this->owner );
		wp_set_current_user( $this->owner );
		$result = extrachill_shop_create_seller_stripe_account( $seller );
		$this->assertTrue( $result['success'], $result['error'] ?? '' );
		$record = extrachill_shop_get_seller_stripe_account_record( $seller );
		$this->assertSame( array( $result['account_id'], 'pending', 'application_express' ), array( $record['account_id'], $record['status'], $record['fee_payer'] ) );
		// Standard accounts report the account, arrays work too, and a response without it is unknown.
		$this->assertSame( 'account', extrachill_shop_stripe_fee_payer( array( 'controller' => array( 'fees' => array( 'payer' => 'account' ) ) ) ) );
		$this->assertSame( '', extrachill_shop_stripe_fee_payer( \Stripe\Account::constructFrom( array( 'id' => 'acct_old' ) ) ) );
		$this->assertSame( '', extrachill_shop_stripe_fee_payer( \Stripe\Account::constructFrom( array( 'controller' => array( 'fees' => null ) ) ) ) );
	}

	public function test_merch_fee_adds_processing_only_when_the_platform_pays(): void {
		// $20 items + $5 shipping = $25 charge. Commission $2.00, shipping hold
		// $5.00; processing estimate 2.9% x $25 + 30c = $1.03 (73c rounded up + 30c).
		foreach ( array( 'account' => 700, 'application_express' => 803, 'application' => 803 ) as $payer => $fee ) {
			$this->connect_seller( $this->seller, $this->account, array( 'fee_payer' => $payer ) );
			$this->start_checkout( $this->order() );
			$sessions = $this->stripe->created_sessions();
			$this->assertSame( $fee, end( $sessions )['params']['payment_intent_data']['application_fee_amount'], "payer '$payer'" );
		}
		$this->assertSame( array(), $this->account_lookups(), 'A stored payer is never looked up.' );
	}

	public function test_account_updated_for_unknown_account_is_acknowledged_without_binding(): void {
		$log = $this->logged( fn() => $this->assertTrue( $this->account_updated( 'acct_stranger' ) ) );
		$this->assertStringContainsString( 'no seller is bound', $log );
		$this->assertFalse( get_option( 'extrachill_shop_stripe_account_' . hash( 'sha256', 'acct_stranger' ) ) );
	}

	// ── One open Session per order ────────────────────────────────────────────

	private function expired_sessions(): array {
		return array_values( array_filter( $this->stripe->calls, static fn( $call ) => str_ends_with( $call['call'], '/expire' ) ) );
	}

	public function test_new_checkout_expires_the_previous_session_on_its_account(): void {
		$order = $this->order();
		$first = $this->start_checkout( $order );
		$this->assertSame( array(), $this->expired_sessions() );
		$second  = $this->start_checkout( $order );
		$expired = $this->expired_sessions();
		$this->assertCount( 1, $expired );
		$this->assertSame( array( "POST checkout/sessions/$first/expire", $this->account ), array( $expired[0]['call'], $expired[0]['account'] ) );
		$this->assertSame( array( $first => $this->account, $second => $this->account ), $this->reload( $order )->get_meta( '_extrachill_checkout_sessions' ) );
		$this->assertCount( 2, array_unique( array_column( $this->stripe->created_sessions(), 'key' ) ) );
	}

	public function test_platform_session_is_expired_on_the_platform_account(): void {
		$order = $this->create_order( $this->create_product( null ) );
		$first = $this->start_checkout( $order );
		$this->start_checkout( $order );
		$expired = $this->expired_sessions();
		$this->assertCount( 1, $expired );
		$this->assertSame( array( "POST checkout/sessions/$first/expire", '' ), array( $expired[0]['call'], $expired[0]['account'] ) );
	}

	public function test_already_paid_previous_session_blocks_a_second_charge(): void {
		$order = $this->order();
		$this->paid_session( $this->start_checkout( $order ) );
		$this->assertSame( 'checkout_already_paid', extrachill_shop_start_merch_checkout( $order )->get_error_code() );
		$this->assertCount( 1, $this->stripe->created_sessions() );
		$this->stripe->failing = array( 'GET checkout/sessions/' );
		$this->assertSame( 'merch_checkout_failed', extrachill_shop_start_merch_checkout( $order )->get_error_code() );
		$this->assertCount( 1, $this->stripe->created_sessions() );
	}

	public function test_already_expired_previous_session_is_not_expired_again(): void {
		$order = $this->order();
		$this->stripe->sessions[ $this->start_checkout( $order ) ]['status'] = 'expired';
		$this->start_checkout( $order );
		$this->assertSame( array(), $this->expired_sessions() );
	}

	/** @dataProvider hold_windows */
	public function test_session_expiry_follows_the_woocommerce_hold( $hold, $minutes ): void {
		update_option( 'woocommerce_hold_stock_minutes', $hold );
		$this->start_checkout( $this->order() );
		$data = $this->stripe->created_sessions()[0]['params'];
		if ( null === $minutes ) {
			$this->assertArrayNotHasKey( 'expires_at', $data );
		} else {
			$this->assertEqualsWithDelta( time() + $minutes * 60, $data['expires_at'], 5 );
		}
	}

	public static function hold_windows(): array {
		return array(
			'default 60'           => array( '60', 60 ),
			'below Stripe minimum' => array( '10', 30 ),
			'above Stripe maximum' => array( '3000', 1440 ),
			'hold disabled'        => array( '', null ),
		);
	}

	public function test_paying_an_older_session_still_fulfils_the_order(): void {
		$order  = $this->order();
		$first  = $this->start_checkout( $order );
		$second = $this->start_checkout( $order );
		$this->assertTrue( $this->session_event( 'checkout.session.completed', $first ) );
		$this->assertSame( 1, $this->completed_payments );
		// The newer Session paying too is a replay, not a second fulfilment.
		$this->assertTrue( $this->session_event( 'checkout.session.completed', $second ) );
		$this->assertSame( 1, $this->completed_payments );
		$order = $this->reload( $order );
		$this->assertSame( 'pi_' . $first, $order->get_meta( '_extrachill_payment_intent' ) );
		$this->assertSame( $this->account, $order->get_meta( '_extrachill_stripe_account' ) );
	}

	public function test_unrecorded_session_or_wrong_account_is_refused(): void {
		$order   = $this->order();
		$id      = $this->start_checkout( $order );
		$unknown = array( 'id' => 'cs_unknown' ) + $this->paid_session( $id );
		$this->assertSame( 'merch_account_mismatch', $this->stripe_event( 'checkout.session.completed', $unknown )->get_error_code() );
		$this->assertSame( 'merch_account_mismatch', $this->session_event( 'checkout.session.completed', $id, true, 'acct_other' )->get_error_code() );
		$this->assertSame( 0, $this->completed_payments );
		$this->assertSame( 'pending', $this->status( $order ) );
	}

	public function test_async_payment_succeeded_fulfils(): void {
		$order = $this->order();
		$id    = $this->start_checkout( $order );
		$this->assertTrue( $this->session_event( 'checkout.session.completed', $id, false ) );
		$this->assertSame( 0, $this->completed_payments );
		$this->assertTrue( $this->session_event( 'checkout.session.async_payment_succeeded', $id ) );
		$this->assertSame( 1, $this->completed_payments );
		$this->assertSame( 'processing', $this->status( $order ) );
	}

	// ── Expired and failed Sessions ───────────────────────────────────────────

	public function test_expired_latest_session_cancels_the_pending_order(): void {
		$order = $this->order();
		$id    = $this->start_checkout( $order );
		$this->assertTrue( $this->session_event( 'checkout.session.expired', $id, false ) );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertStringContainsString( $id, implode( "\n", $this->notes( $order ) ) );
	}

	public function test_expiring_a_superseded_session_leaves_the_order_alone(): void {
		$order = $this->order();
		$first = $this->start_checkout( $order );
		$this->start_checkout( $order );
		$notes = $this->notes( $order );
		$this->assertTrue( $this->session_event( 'checkout.session.expired', $first, false ) );
		$this->assertSame( 'pending', $this->status( $order ) );
		$this->assertSame( $notes, $this->notes( $order ) );
	}

	public function test_expired_session_never_cancels_a_paid_order(): void {
		$order = $this->order();
		$id    = $this->start_checkout( $order );
		$this->assertTrue( $this->session_event( 'checkout.session.completed', $id ) );
		$this->stripe->sessions[ $id ]['payment_status'] = 'unpaid';
		$this->assertTrue( $this->session_event( 'checkout.session.expired', $id, false ) );
		$this->assertSame( 'processing', $this->status( $order ) );
	}

	public function test_async_payment_failed_marks_the_order_failed(): void {
		$order = $this->order();
		$this->assertTrue( $this->session_event( 'checkout.session.async_payment_failed', $this->start_checkout( $order ), false ) );
		$this->assertSame( 'failed', $this->status( $order ) );
	}

	public function test_expired_event_for_another_account_is_refused(): void {
		$order = $this->order();
		$this->assertWPError( $this->session_event( 'checkout.session.expired', $this->start_checkout( $order ), false, 'acct_other' ) );
		$this->assertSame( 'pending', $this->status( $order ) );
	}

	private function ticket_order( string $status ): WC_Order {
		$order = wc_create_order( array( 'status' => 'pending' ) );
		$order->update_meta_data( EXTRACHILL_SHOP_ORDER_KIND_META, EXTRACHILL_SHOP_TICKET_KIND );
		$order->update_meta_data( '_extrachill_stripe_account', 'acct_venue' );
		$order->update_meta_data( '_extrachill_checkout_sessions', array( 'cs_t' => 'acct_venue' ) );
		$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFERENCE_META, 'cs_t' );
		$order->set_status( $status );
		$order->save();
		$this->owner_requests = array();
		return $order;
	}

	private function ticket_event( WC_Order $order, string $type, string $account = 'acct_venue' ) {
		return $this->stripe_event( $type, array( 'id' => 'cs_t', 'object' => 'checkout.session', 'payment_status' => 'unpaid', 'metadata' => array( 'kind' => 'extrachill_ticket', 'order_id' => (string) $order->get_id() ) ), $account );
	}

	public function test_expired_or_failed_ticket_session_closes_the_pending_order(): void {
		$order = $this->ticket_order( 'pending' );
		$this->assertTrue( $this->ticket_event( $order, 'checkout.session.expired' ) );
		// Through the merch expiry path: an expired Session cancels the order.
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( 'expired', extrachill_shop_ticket_order_state( $this->reload( $order ) ) );
		// Events recorded nothing for an unpaid Session, so nothing is called there.
		$this->assertSame( array(), $this->owner_requests );
		$order = $this->ticket_order( 'pending' );
		$this->assertTrue( $this->ticket_event( $order, 'checkout.session.async_payment_failed' ) );
		$this->assertSame( 'failed', $this->status( $order ) );
		$this->assertSame( array(), $this->owner_requests );
	}

	public function test_closing_ticket_session_leaves_paid_orders_and_checks_account(): void {
		$order = $this->ticket_order( 'completed' );
		$this->assertTrue( $this->ticket_event( $order, 'checkout.session.expired' ) );
		$this->assertSame( 'completed', $this->status( $order ) );
		$order = $this->ticket_order( 'pending' );
		$this->assertSame( 'ticket_account_mismatch', $this->ticket_event( $order, 'checkout.session.expired', 'acct_other' )->get_error_code() );
		$this->assertSame( 'pending', $this->status( $order ) );
		// A merch order never closes through a ticket event, and vice versa.
		$order->delete_meta_data( EXTRACHILL_SHOP_ORDER_KIND_META );
		$order->save();
		$this->assertSame( 'ticket_account_mismatch', $this->ticket_event( $order, 'checkout.session.expired' )->get_error_code() );
		$this->assertSame( 'pending', $this->status( $order ) );
	}

	// ── Merch disputes ────────────────────────────────────────────────────────

	/** A paid $25 order; what it sent on the way is forgotten. */
	private function paid_order(): WC_Order {
		$order = $this->pay( $this->order(), 'pi_sale' );
		$this->forget_messages();
		return $order;
	}

	private function forget_messages(): void {
		$this->owner_requests = array();
		$this->mail           = array();
	}

	private function dispute( ?string $account = null ) {
		return $this->stripe_event( 'charge.dispute.created', array( 'id' => 'dp_merch', 'object' => 'dispute', 'payment_intent' => 'pi_sale', 'amount' => 2500, 'reason' => 'product_not_received', 'metadata' => array() ), $account );
	}

	private function dispute_mail(): array {
		return array_values( array_filter( $this->mail, static fn( $mail ) => str_contains( $mail['subject'], 'disputed' ) ) );
	}

	private function dispute_recipients(): array {
		return array_merge( ...array_map( static fn( $mail ) => (array) $mail['to'], $this->dispute_mail() ) );
	}

	public function test_merch_dispute_holds_the_order_and_emails_seller_and_admin(): void {
		$order = $this->paid_order();
		$this->assertTrue( $this->dispute() );
		$order = $this->reload( $order );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'dp_merch', $order->get_meta( '_extrachill_dispute' ) );
		$notes = implode( "\n", $this->notes( $order ) );
		$this->assertStringContainsString( '$25.00', $notes );
		$this->assertStringContainsString( 'product not received', $notes );
		// The venue's finance owners are emailed through Events.
		$sent = $this->requests_to( 'notify-commerce-seller' );
		$this->assertCount( 1, $sent );
		$this->assertSame( $this->seller, $sent[0]['input']['seller'] );
		$this->assertSame( 'Order #' . $order->get_order_number() . ' was disputed', $sent[0]['input']['subject'] );
		// The admin gets a copy.
		$this->assertSame( array( 'admin@extrachill.com' ), $this->dispute_recipients() );
		$this->assertStringContainsString( $this->account, $this->dispute_mail()[0]['message'] );
		// Stripe retries are acknowledged without a second round of email.
		$this->assertTrue( $this->dispute() );
		$this->assertCount( 1, $this->requests_to( 'notify-commerce-seller' ) );
		$this->assertCount( 1, $this->dispute_mail() );
	}

	public function test_artist_merch_dispute_emails_the_roster(): void {
		$emails = array( 'user4@example.com', 'user5@example.com' );
		$artist = $this->create_artist( 'The Band' );
		foreach ( $emails as $email ) {
			$this->add_member( $artist, self::factory()->user->create( array( 'user_email' => $email ) ) );
		}
		$this->connect_seller( $artist, 'acct_artist' );
		$order = $this->pay( $this->create_order( $this->create_product( $artist ) ), 'pi_sale' );
		$this->forget_messages();
		$this->assertTrue( $this->dispute( 'acct_artist' ) );
		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->assertEqualsCanonicalizing( array_merge( $emails, array( 'admin@extrachill.com' ) ), $this->dispute_recipients() );
	}

	public function test_dispute_on_another_account_does_not_touch_the_order(): void {
		$order = $this->paid_order();
		$log   = $this->logged( fn() => $this->assertTrue( $this->dispute( 'acct_other' ) ) );
		$this->assertStringContainsString( 'matches no merch order', $log );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( array(), $this->mail );
	}

	// ── Closed disputes (#1471) ───────────────────────────────────────────────

	private function closed( string $status, array $fields = array(), ?string $account = null ) {
		return $this->stripe_event( 'charge.dispute.closed', $fields + array( 'id' => 'dp_merch', 'object' => 'dispute', 'payment_intent' => 'pi_sale', 'amount' => 2500, 'status' => $status, 'reason' => 'product_not_received', 'metadata' => array() ), $account );
	}

	private function charge_refunded( int $amount ) {
		return $this->stripe_event(
			'charge.refunded',
			array(
				'id'              => 'ch_merch',
				'object'          => 'charge',
				'payment_intent'  => 'pi_sale',
				'amount_refunded' => $amount,
				'refunds'         => array( 'object' => 'list', 'has_more' => false, 'data' => array( array( 'id' => 're_x', 'object' => 'refund', 'amount' => $amount, 'status' => 'succeeded', 'metadata' => array() ) ) ),
				'metadata'        => array(),
			)
		);
	}

	private function disputed_paid_order( string $before = 'processing' ): WC_Order {
		$order = $this->paid_order();
		if ( 'processing' !== $before ) {
			$order->update_status( $before );
		}
		$this->assertTrue( $this->dispute() );
		$this->forget_messages();
		return $this->reload( $order );
	}

	private function seller_subjects(): array {
		return array_map( static fn( $request ) => $request['input']['subject'], $this->requests_to( 'notify-commerce-seller' ) );
	}

	/** Recorded refund amounts, oldest first. */
	private function recorded_refunds( WC_Order $order ): array {
		$refunds = $this->reload( $order )->get_refunds();
		usort( $refunds, static fn( $a, $b ) => $a->get_id() <=> $b->get_id() );
		return array_map( static fn( $refund ) => (float) $refund->get_amount(), $refunds );
	}

	public function test_dispute_hold_remembers_the_prior_status(): void {
		$order = $this->disputed_paid_order( 'completed' );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'completed', $order->get_meta( '_extrachill_dispute_prior_status' ) );
	}

	public function test_won_dispute_restores_the_status_and_clears_the_flag_once(): void {
		$order = $this->disputed_paid_order( 'completed' );
		$this->assertTrue( $this->closed( 'won' ) );
		$order = $this->reload( $order );
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertFalse( $order->meta_exists( '_extrachill_dispute' ) );
		$this->assertFalse( $order->meta_exists( '_extrachill_dispute_prior_status' ) );
		$this->assertSame( 'dp_merch:won', $order->get_meta( '_extrachill_dispute_outcome' ) );
		$this->assertFalse( extrachill_shop_order_is_disputed( $order ) );
		$notes = $this->notes( $order );
		$this->assertStringContainsString( "seller's favor", html_entity_decode( implode( "\n", $notes ), ENT_QUOTES ) );
		$this->assertSame( array( 'Order #' . $order->get_order_number() . ': dispute settled in your favor' ), $this->seller_subjects() );
		$this->assertSame( array(), $this->recorded_refunds( $order ) );

		// Replays change nothing and send no more email.
		$this->assertTrue( $this->closed( 'won' ) );
		$this->assertSame( $notes, $this->notes( $order ) );
		$this->assertCount( 1, $this->seller_subjects() );
		// A late `created` replay does not put it back on hold.
		$this->assertTrue( $this->dispute() );
		$this->assertSame( 'completed', $this->status( $order ) );
		$this->assertCount( 1, $this->seller_subjects() );
	}

	public function test_won_without_a_recorded_status_falls_back_to_processing(): void {
		$order = $this->disputed_paid_order();
		$order->delete_meta_data( '_extrachill_dispute_prior_status' );
		$order->save();
		$this->assertTrue( $this->closed( 'warning_closed' ) );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( 'dp_merch:won', $this->reload( $order )->get_meta( '_extrachill_dispute_outcome' ) );
	}

	public function test_lost_dispute_records_one_refund_and_marks_the_order_refunded(): void {
		$order = $this->disputed_paid_order();
		$this->assertTrue( $this->closed( 'lost' ) );
		$order = $this->reload( $order );
		$this->assertSame( 'refunded', $order->get_status() );
		$this->assertSame( array( 25.0 ), $this->recorded_refunds( $order ) );
		$this->assertFalse( $order->get_refunds()[0]->get_refunded_payment() );
		$this->assertSame( 'dp_merch', $order->get_refunds()[0]->get_meta( '_extrachill_stripe_refund_id' ) );
		$this->assertFalse( $order->meta_exists( '_extrachill_dispute' ) );
		$this->assertSame( 'dp_merch:lost', $order->get_meta( '_extrachill_dispute_outcome' ) );
		$this->assertStringContainsString( 'returned $25.00 to the buyer', implode( "\n", $this->notes( $order ) ) );
		$this->assertSame( array( 'Order #' . $order->get_order_number() . ': dispute lost' ), $this->seller_subjects() );

		// Replay, then a charge.refunded for the same money: still one refund.
		$this->assertTrue( $this->closed( 'lost' ) );
		$this->assertTrue( $this->charge_refunded( 2500 ) );
		$this->assertSame( array( 25.0 ), $this->recorded_refunds( $order ) );
		$this->assertCount( 1, $this->seller_subjects() );
		$this->assertSame( 0.0, (float) $this->reload( $order )->get_remaining_refund_amount() );
		$this->assertSame( array(), $this->stripe->sent_refunds(), 'The bank already returned the money.' );
	}

	public function test_lost_dispute_after_charge_refunded_is_not_recorded_twice(): void {
		$order = $this->disputed_paid_order();
		$this->assertTrue( $this->charge_refunded( 2500 ) );
		$this->assertSame( array( 25.0 ), $this->recorded_refunds( $order ) );
		$this->assertTrue( $this->closed( 'lost' ) );
		$this->assertSame( array( 25.0 ), $this->recorded_refunds( $order ) );
		$this->assertSame( 'refunded', $this->status( $order ) );
		$this->assertSame( 'dp_merch:lost', $this->reload( $order )->get_meta( '_extrachill_dispute_outcome' ) );
	}

	public function test_partial_lost_dispute_keeps_later_dashboard_refunds(): void {
		$order = $this->disputed_paid_order();
		$this->assertTrue( $this->closed( 'lost', array( 'amount' => 1000 ) ) );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( 15.0, (float) $this->reload( $order )->get_remaining_refund_amount() );
		// The seller then refunds $5 from their dashboard; the charge shows only that.
		$this->assertTrue( $this->charge_refunded( 500 ) );
		$this->assertSame( array( 10.0, 5.0 ), $this->recorded_refunds( $order ) );
	}

	public function test_closed_dispute_on_unknown_charge_or_account_is_ignored(): void {
		$order = $this->disputed_paid_order();
		$log   = $this->logged(
			function () {
				$this->assertTrue( $this->closed( 'won', array( 'payment_intent' => 'pi_unknown' ) ) );
				$this->assertTrue( $this->closed( 'lost', array(), 'acct_other' ) );
			}
		);
		$this->assertSame( 2, substr_count( $log, 'matches no merch order' ) );
		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->assertSame( 'dp_merch', $this->reload( $order )->get_meta( '_extrachill_dispute' ) );
		$this->assertSame( array(), $this->recorded_refunds( $order ) );
		$this->assertSame( array(), $this->owner_requests );
	}

	public function test_dispute_still_under_review_changes_nothing(): void {
		$order = $this->disputed_paid_order();
		$this->assertTrue( $this->closed( 'under_review' ) );
		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->assertSame( array(), $this->owner_requests );
	}

	// ── Removed transfer-era handlers ─────────────────────────────────────────

	public function test_removed_platform_events_change_nothing(): void {
		$order = $this->paid_order();
		foreach ( array( 'payment_intent.succeeded', 'payment_intent.payment_failed', 'charge.refunded' ) as $type ) {
			$this->assertTrue( $this->stripe_event( $type, array( 'id' => 'pi_sale', 'payment_intent' => 'pi_sale', 'amount_refunded' => 2500, 'currency' => 'usd', 'metadata' => array( 'order_id' => (string) $order->get_id() ) ), '' ) );
		}
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( array(), $this->recorded_refunds( $order ) );
		$this->assertSame( 1, $this->completed_payments );
		$source = static fn( string $file ): string => file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc/stripe/' . $file );
		foreach ( array( 'payment_intent.succeeded', 'payment_intent.payment_failed', 'extrachill_shop_payment_succeeded', 'extrachill_shop_payment_failed', 'extrachill_shop_charge_refunded', 'extrachill_shop_stripe_account_updated', '_stripe_charges' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $source( 'webhooks.php' ) );
		}
		$this->assertStringNotContainsString( '_extrachill_checkout_session\'', $source( 'checkout-handler.php' ) );
		$this->assertStringNotContainsString( 'Account::retrieve', $source( 'checkout-handler.php' ) . $source( 'tickets.php' ) );
	}

	public function test_payments_page_lists_the_events_the_code_handles(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		extrachill_network_boot_administration_provider();
		$page = html_entity_decode( get_echo( 'ec_render_network_payments_page' ), ENT_QUOTES );
		$this->assertSame( 1, preg_match( '/"Your account" events: (.+?)\. Paste/', $page, $platform ) );
		$this->assertSame( 1, preg_match( '/"Connected accounts" events: (.+?)\. Paste/', $page, $connect ) );
		$sessions = array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired' );
		$listed   = static fn( $text ) => preg_match_all( '/[a-z_]+\.[a-z_.]+/', $text, $m ) ? $m[0] : array();
		$this->assertSame( $sessions, $listed( $platform[1] ) );
		$this->assertSame( array_merge( $sessions, array( 'charge.refunded', 'charge.dispute.created', 'charge.dispute.closed', 'account.updated' ) ), $listed( $connect[1] ) );
	}
}

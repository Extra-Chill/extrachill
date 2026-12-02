<?php
/**
 * In-person sales (extrachill#2094): Stripe onboarding prefill, local
 * handoff checkout, and the per-product pay-me link and QR.
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles and WordPress/WooCommerce stubs.
require_once __DIR__ . '/BuyNowCheckoutTest.php';
require_once dirname( __DIR__ ) . '/inc/stripe/account-prefill.php';
require_once dirname( __DIR__ ) . '/inc/stripe/in-person.php';
require_once dirname( __DIR__ ) . '/inc/abilities/shop-list-products.php';
require_once dirname( __DIR__ ) . '/inc/abilities/shop-create-shipping-label.php';
require_once dirname( __DIR__ ) . '/inc/core/seller-order-notifications.php';

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://shop.extrachill.com/wp-admin/' . $path;
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy = '' ) { return false; }
}
if ( ! function_exists( 'extrachill_rate_limit_admit' ) ) {
	// Mirrors extrachill-network's fixed-window limiter: true, retry seconds or WP_Error.
	function extrachill_rate_limit_admit( $key, $limit, $window ) {
		if ( ! empty( $GLOBALS['test_rate_limit_down'] ) ) {
			return new WP_Error( 'rate_limiter_unavailable', 'Unavailable.' );
		}
		$GLOBALS['test_rate_limit_hits'][ $key ] = 1 + ( $GLOBALS['test_rate_limit_hits'][ $key ] ?? 0 );
		return $GLOBALS['test_rate_limit_hits'][ $key ] <= $limit ? true : 42;
	}
}
if ( ! function_exists( 'extrachill_shop_is_shippo_configured' ) ) {
	function extrachill_shop_is_shippo_configured() { return true; }
}

final class InPersonSalesTest extends \PHPUnit\Framework\TestCase {
	private const SELLER = array( 'type' => 'venue', 'id' => 9911 );

	protected function setUp(): void {
		// The products, seller and Stripe account of BuyNowCheckoutTest.
		$GLOBALS['test_options']             = array();
		$GLOBALS['test_post_meta']           = array();
		$GLOBALS['test_orders']              = array();
		$GLOBALS['stripe_session_ids']       = array();
		$GLOBALS['stripe_session_status']    = array();
		$GLOBALS['stripe_sessions_created']  = array();
		$GLOBALS['ticket_session_request']   = null;
		$GLOBALS['test_session_create_fail'] = false;
		$GLOBALS['test_rate_limit_hits']     = array();
		$GLOBALS['test_rate_limit_down']     = false;
		$GLOBALS['test_owner_callback']      = static fn() => array( 'type' => 'venue', 'id' => 9911, 'name' => 'Venue' );
		$GLOBALS['test_wc_order_factory']    = static fn( $id, $args ) => new BuyNowTestOrder( $id, $args );
		$GLOBALS['test_wc_products']         = array(
			10 => new BuyNowTestProduct( 10 ),
			20 => new BuyNowTestProduct( 20, 'variable', 0.0, 0, array( 21, 22 ) ),
			21 => new BuyNowTestProduct( 21, 'variation', 12.0, 20 ),
			22 => new BuyNowTestProduct( 22, 'variation', 14.0, 20 ),
			30 => new BuyNowTestProduct( 30 ),
		);
		foreach ( array( 10, 20, 30 ) as $product ) {
			extrachill_shop_set_product_seller( $product, self::SELLER );
		}
		update_post_meta( 21, 'attribute_pa_size', 'm' );
		update_post_meta( 22, 'attribute_pa_size', 'l' );
		foreach ( array( 10, 20 ) as $product ) {
			update_post_meta( $product, EXTRACHILL_SHOP_IN_PERSON_PRODUCT_META, '1' );
		}
		extrachill_shop_set_seller_stripe_account_record( self::SELLER, array( 'account_id' => 'acct_merch', 'status' => 'active', 'status_synced_at' => '2026-11-01T00:00:00+00:00' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['test_wc_order_factory'], $GLOBALS['test_wc_products'] );
	}

	private function created_order(): BuyNowTestOrder {
		$orders = array_filter( $GLOBALS['test_orders'], static fn( $order ) => $order instanceof BuyNowTestOrder );
		$this->assertCount( 1, $orders );
		return reset( $orders );
	}

	// ── 1. Stripe onboarding prefill ──────────────────────────────────────

	public function test_artist_account_is_prefilled_with_email_name_and_profile(): void {
		$params = extrachill_shop_stripe_account_prefill(
			true,
			array( 'type' => 'artist', 'id' => 12186, 'name' => 'QRiSG', 'url' => 'https://extrachill.link/qrisg' ),
			array( 'email' => 'chris@example.com', 'first_name' => 'Chris', 'last_name' => 'Gardner' )
		);

		$this->assertSame( 'chris@example.com', $params['email'] );
		$this->assertSame( array( 'first_name' => 'Chris', 'last_name' => 'Gardner', 'email' => 'chris@example.com' ), $params['individual'] );
		$this->assertSame( 'https://extrachill.link/qrisg', $params['business_profile']['url'] );
		$this->assertSame( 'Merch sold through Extra Chill', $params['business_profile']['product_description'] );
		$this->assertSame( '5699', $params['business_profile']['mcc'] );
		$this->assertSame( 'QRiSG', $params['business_profile']['name'] );
	}

	public function test_prefill_leaves_out_what_is_unknown_or_invalid(): void {
		// Venues choose their business type in Stripe, so no `individual`.
		$venue = extrachill_shop_stripe_account_prefill( false, array( 'url' => 'http://localhost/venue' ), array( 'email' => 'not-an-email', 'first_name' => 'Pat' ) );
		$this->assertArrayNotHasKey( 'email', $venue );
		$this->assertArrayNotHasKey( 'individual', $venue );
		$this->assertArrayNotHasKey( 'url', $venue['business_profile'] );
		$this->assertArrayNotHasKey( 'name', $venue['business_profile'] );
		$this->assertSame( '5699', $venue['business_profile']['mcc'] );

		$artist = extrachill_shop_stripe_account_prefill( true, array(), array( 'email' => '', 'first_name' => '', 'last_name' => '' ) );
		$this->assertArrayNotHasKey( 'individual', $artist );
		$this->assertArrayNotHasKey( 'email', $artist );
	}

	public function test_prefill_applies_only_when_the_account_is_created(): void {
		$source = file_get_contents( dirname( __DIR__ ) . '/inc/stripe/stripe-connect.php' );
		$create = strpos( $source, '\Stripe\Account::create( $params )' );
		$merge  = strpos( $source, 'extrachill_shop_stripe_account_prefill(' );
		$exists = strpos( $source, 'if ( $existing ) {' );
		$this->assertNotFalse( $merge );
		// The existing-record path returns before the prefill is built.
		$this->assertLessThan( $merge, $exists );
		$this->assertLessThan( $create, $merge );
	}

	// ── 2. In-person checkout ─────────────────────────────────────────────

	public function test_in_person_checkout_charges_no_shipping_and_collects_phone_not_address(): void {
		$result = extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'quantity' => 2, 'in_person' => true ) );

		$this->assertIsArray( $result );
		$order = $this->created_order();
		$this->assertSame( 'yes', $order->meta[ EXTRACHILL_SHOP_IN_PERSON_ORDER_META ] );
		$this->assertArrayNotHasKey( EXTRACHILL_SHOP_COLLECT_SHIPPING_META, $order->meta );
		$this->assertSame( array(), $order->get_items( 'shipping' ) );
		$this->assertSame( 20.0, $order->get_total() );

		list( $data ) = $GLOBALS['ticket_session_request'];
		$this->assertCount( 1, $data['line_items'] );
		$this->assertArrayNotHasKey( 'shipping_address_collection', $data );
		$this->assertSame( array( 'enabled' => true ), $data['phone_number_collection'] );
		$this->assertSame( 0, $order->meta['_extrachill_shipping_hold_minor'] );
		// Commission only: no shipping hold in the fee.
		$this->assertSame( 200, $data['payment_intent_data']['application_fee_amount'] );
	}

	public function test_in_person_needs_the_seller_to_offer_it(): void {
		update_post_meta( 10, EXTRACHILL_SHOP_IN_PERSON_PRODUCT_META, '0' );
		$result = extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'in_person' => true ) );
		$this->assertSame( 'in_person_unavailable', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['test_orders'] );
	}

	public function test_shipping_checkout_is_unchanged_for_in_person_products(): void {
		extrachill_shop_start_buy_now_checkout( array( 'product' => 10 ) );
		$order = $this->created_order();
		$this->assertArrayNotHasKey( EXTRACHILL_SHOP_IN_PERSON_ORDER_META, $order->meta );
		$this->assertCount( 1, $order->get_items( 'shipping' ) );
		list( $data ) = $GLOBALS['ticket_session_request'];
		$this->assertArrayHasKey( 'shipping_address_collection', $data );
		$this->assertArrayNotHasKey( 'phone_number_collection', $data );
	}

	public function test_paid_in_person_order_is_completed_as_handed_over(): void {
		extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'in_person' => true ) );
		$order   = $this->created_order();
		$session = (object) array(
			'id'               => 'cs_ticket',
			'payment_status'   => 'paid',
			'payment_intent'   => 'pi_in_person',
			'metadata'         => (object) array( 'kind' => 'extrachill_merch', 'order_id' => (string) $order->get_id() ),
			'customer_details' => (object) array( 'email' => 'fan@example.com', 'name' => 'Fan Person', 'phone' => '+15555550111' ),
		);

		$this->assertTrue( extrachill_shop_fulfil_merch_session( $session, 'acct_merch' ) );

		$this->assertSame( 1, $order->paid );
		$this->assertSame( 'completed', $order->status );
		$this->assertStringContainsString( 'in person', end( $order->notes ) );
		$this->assertSame( 'fan@example.com', $order->get_billing_email() );
		$this->assertSame( '+15555550111', $order->get_billing_phone() );
		$this->assertSame( array(), $order->address['shipping'] ?? array() );

		$this->assertTrue( extrachill_shop_order_is_in_person( $order ) );
	}

	public function test_in_person_order_gets_no_label_even_without_a_ship_from_address(): void {
		extrachill_shop_start_buy_now_checkout( array( 'product' => 10, 'in_person' => true ) );
		$order = $this->created_order();
		$GLOBALS['test_orders'][ $order->get_id() ] = $order;
		$this->assertFalse( extrachill_shop_get_seller_shipping_address( self::SELLER ) );

		$result = extrachill_shop_ability_create_shipping_label( array( 'order_id' => $order->get_id(), 'seller' => self::SELLER ) );

		$this->assertSame( 'in_person_order', $result->get_error_code() );
	}

	public function test_seller_notification_says_in_person_not_ship_to(): void {
		$order = new BuyNowTestOrder( 77 );
		$order->update_meta_data( EXTRACHILL_SHOP_IN_PERSON_ORDER_META, 'yes' );
		$order->set_billing_first_name( 'Fan' );
		$order->set_billing_last_name( 'Person' );
		$order->set_billing_email( 'fan@example.com' );
		$order->set_billing_phone( '+15555550111' );

		$html = extrachill_shop_build_order_notification_body( $order, 'QRiSG', array( 'seller_payout' => 18, 'items' => array() ) );

		$this->assertStringContainsString( 'in person', $html );
		$this->assertStringNotContainsString( 'Ship To', $html );
		$this->assertStringContainsString( 'fan@example.com', $html );

		$order->delete_meta_data( EXTRACHILL_SHOP_IN_PERSON_ORDER_META );
		$this->assertStringContainsString( 'Ship To', extrachill_shop_build_order_notification_body( $order, 'QRiSG', array( 'items' => array() ) ) );
	}

	// ── 3. Pay-me link and QR ─────────────────────────────────────────────

	public function test_product_output_exposes_the_pay_me_link_and_qr(): void {
		$fields = extrachill_shop_ability_product_in_person_fields( 10 );
		$this->assertTrue( $fields['in_person'] );
		$this->assertSame( 'https://shop.extrachill.com/?ec_pay=10', $fields['in_person_checkout_url'] );
		$this->assertSame( 'https://shop.extrachill.com/wp-admin/admin-post.php?action=ec_shop_pay_qr&product=10', $fields['in_person_qr_url'] );

		$this->assertSame(
			array( 'in_person' => false, 'in_person_checkout_url' => '', 'in_person_qr_url' => '' ),
			extrachill_shop_ability_product_in_person_fields( 30 )
		);
	}

	public function test_pay_me_page_lists_sizes_in_stock_and_refuses_other_products(): void {
		$GLOBALS['test_wc_products'][21]->in_stock = false;
		$page = extrachill_shop_in_person_page( 20 );
		$this->assertSame( array( array( 'slug' => 'l', 'name' => 'L' ) ), $page['sizes'] );
		$this->assertSame( 'https://shop.extrachill.com/?ec_pay=20', $page['action'] );

		$html = extrachill_shop_in_person_page_html( $page );
		$this->assertStringContainsString( 'method="post"', $html );
		$this->assertStringContainsString( 'name="size"', $html );

		$simple = extrachill_shop_in_person_page( 10 );
		$this->assertSame( array(), $simple['sizes'] );
		$this->assertSame( '10.00', $simple['price'] );

		// Not offered in person, a variation, or unpublished: no page.
		$this->assertSame( 'product_not_found', extrachill_shop_in_person_page( 30 )->get_error_code() );
		$this->assertSame( 'product_not_found', extrachill_shop_in_person_page( 21 )->get_error_code() );
		$GLOBALS['test_wc_products'][10]->status = 'draft';
		$this->assertSame( 'product_not_found', extrachill_shop_in_person_page( 10 )->get_error_code() );
		// Viewing the page never creates an order.
		$this->assertSame( array(), $GLOBALS['test_orders'] );
	}

	public function test_paying_from_the_page_starts_an_in_person_checkout(): void {
		$result = extrachill_shop_start_in_person_checkout( 20, array( 'size' => 'l', 'quantity' => 1 ), 'client-a' );

		$this->assertIsArray( $result );
		$order = $this->created_order();
		$this->assertSame( 22, $order->get_items()[0]->get_variation_id() );
		$this->assertSame( 'yes', $order->meta[ EXTRACHILL_SHOP_IN_PERSON_ORDER_META ] );
		list( $data ) = $GLOBALS['ticket_session_request'];
		$this->assertSame( 'https://shop.extrachill.com/?ec_pay=20', $data['cancel_url'] );
	}

	public function test_page_checkouts_are_rate_limited_and_fail_closed(): void {
		$GLOBALS['test_rate_limit_hits']['shop_in_person:client-b'] = EXTRACHILL_SHOP_IN_PERSON_RATE_LIMIT;
		$this->assertSame( 'in_person_rate_limited', extrachill_shop_start_in_person_checkout( 10, array(), 'client-b' )->get_error_code() );

		$GLOBALS['test_rate_limit_down'] = true;
		$this->assertSame( 'in_person_admission_unavailable', extrachill_shop_start_in_person_checkout( 10, array(), 'client-c' )->get_error_code() );
		$this->assertSame( 'in_person_admission_unavailable', extrachill_shop_start_in_person_checkout( 10, array(), '' )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['test_orders'] );
	}

	public function test_qr_grant_covers_only_the_one_pay_me_link(): void {
		$url   = extrachill_shop_in_person_checkout_url( 10 );
		$grant = extrachill_shop_in_person_qr_grant( $url );
		$this->assertTrue( $grant( false, 'extrachill/generate-qr-code', array( 'url' => $url ) ) );
		$this->assertFalse( $grant( false, 'extrachill/generate-qr-code', array( 'url' => 'https://evil.example/' ) ) );
		$this->assertFalse( $grant( false, 'extrachill/other-ability', array( 'url' => $url ) ) );
		$this->assertFalse( $grant( false, 'extrachill/generate-qr-code' ) );
		// No QR for a product that is not sold in person.
		$this->assertFalse( extrachill_shop_can_get_in_person_qr( 30 ) );
	}

	public function test_ability_schemas_accept_in_person(): void {
		$GLOBALS['test_abilities'] = array();
		extrachill_shop_register_merch_checkout_ability();
		$this->assertSame( 'boolean', $GLOBALS['test_abilities']['extrachill/start-merch-checkout']['input_schema']['properties']['in_person']['type'] );
		foreach ( array( 'shop-create-product', 'shop-update-product' ) as $file ) {
			$this->assertStringContainsString( "'in_person'", file_get_contents( dirname( __DIR__ ) . '/inc/abilities/' . $file . '.php' ) );
		}
	}
}

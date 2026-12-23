<?php
/**
 * In-person sales (extrachill#2094) on real WordPress and WooCommerce: Stripe
 * onboarding prefill, local handoff checkout, and the per-product pay-me link
 * and QR.
 *
 * @package ExtraChillShop
 */

// phpcs:disable WordPress.Files.FileName,Squiz.Commenting.ClassComment.Missing,Squiz.Commenting.FunctionComment.Missing,Squiz.Commenting.VariableComment.Missing

use ExtraChillNetwork\Commerce\Auth\ShippoAuthProvider;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class InPersonSalesTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
		tear_down as tear_down_shop;
	}

	/** A $10 shirt sold in person. */
	private int $shirt;

	/** A shirt in M ($12) and L ($14) sold in person, and its variation IDs by size. */
	private int $sized;
	private array $sizes;

	/** A $10 shirt that is only shipped. */
	private int $shipped;

	private ?bool $external_cache = null;

	public function set_up(): void {
		$this->set_up_shop();
		$this->shirt                       = $this->create_product( $this->seller )->get_id();
		list( $this->sized, $this->sizes ) = $this->create_sized_product( $this->seller, array( 'M' => '12', 'L' => '14' ) );
		$this->shipped                     = $this->create_product( $this->seller )->get_id();
		$this->sell_in_person( $this->shirt );
		$this->sell_in_person( $this->sized );
	}

	public function tear_down(): void {
		if ( null !== $this->external_cache ) {
			wp_using_ext_object_cache( $this->external_cache );
		}
		$this->tear_down_shop();
	}

	private function sell_in_person( int $product ): void {
		update_post_meta( $product, EXTRACHILL_SHOP_IN_PERSON_PRODUCT_META, '1' );
	}

	/** Checkouts are only admitted with a shared object cache, as in production. */
	private function use_shared_cache( bool $shared = true ): void {
		$previous             = (bool) wp_using_ext_object_cache( $shared );
		$this->external_cache = $this->external_cache ?? $previous;
	}

	private function buy( array $input ) {
		return extrachill_shop_start_buy_now_checkout( $input );
	}

	private function orders(): array {
		return wc_get_orders( array( 'limit' => -1 ) );
	}

	private function created_order(): WC_Order {
		$orders = $this->orders();
		$this->assertCount( 1, $orders );
		return $orders[0];
	}

	/** Parameters of the last Session created. */
	private function session_params(): array {
		$sessions = $this->stripe->created_sessions();
		return end( $sessions )['params'];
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
		$user = self::factory()->user->create( array( 'user_email' => 'chris@example.com', 'first_name' => 'Chris', 'last_name' => 'Gardner' ) );
		wp_set_current_user( $user );
		$artist = $this->create_artist( 'QRiSG', $user );

		$created = extrachill_shop_create_seller_stripe_account( $artist );
		$this->assertTrue( $created['success'], $created['error'] ?? '' );
		$sent = $this->stripe->requests( 'POST accounts' );
		$this->assertCount( 1, $sent );
		$this->assertSame( 'chris@example.com', $sent[0]['params']['email'] );
		$this->assertSame( array( 'first_name' => 'Chris', 'last_name' => 'Gardner', 'email' => 'chris@example.com' ), $sent[0]['params']['individual'] );
		$this->assertSame( 'QRiSG', $sent[0]['params']['business_profile']['name'] );
		$this->assertSame( 'https://artist.extrachill.com/qrisg/', $sent[0]['params']['business_profile']['url'] );

		// An existing account is returned as it is: nothing is sent again.
		$this->assertSame( array( 'success' => true, 'account_id' => $created['account_id'] ), extrachill_shop_create_seller_stripe_account( $artist ) );
		$this->assertCount( 1, $this->stripe->requests( 'POST accounts' ) );
	}

	// ── 2. In-person checkout ─────────────────────────────────────────────

	public function test_in_person_checkout_charges_no_shipping_and_collects_phone_not_address(): void {
		$result = $this->buy( array( 'product' => $this->shirt, 'quantity' => 2, 'in_person' => true ) );

		$this->assertIsArray( $result );
		$order = $this->created_order();
		$this->assertSame( 'yes', $order->get_meta( EXTRACHILL_SHOP_IN_PERSON_ORDER_META ) );
		$this->assertFalse( $order->meta_exists( EXTRACHILL_SHOP_COLLECT_SHIPPING_META ) );
		$this->assertSame( array(), $order->get_items( 'shipping' ) );
		$this->assertSame( 20.0, (float) $order->get_total() );

		$data = $this->session_params();
		$this->assertCount( 1, $data['line_items'] );
		$this->assertArrayNotHasKey( 'shipping_address_collection', $data );
		// As the Stripe SDK sends it.
		$this->assertSame( array( 'enabled' => 'true' ), $data['phone_number_collection'] );
		$this->assertSame( '0', (string) $order->get_meta( '_extrachill_shipping_hold_minor' ) );
		// Commission only: no shipping hold in the fee.
		$this->assertSame( 200, $data['payment_intent_data']['application_fee_amount'] );
	}

	public function test_in_person_needs_the_seller_to_offer_it(): void {
		update_post_meta( $this->shirt, EXTRACHILL_SHOP_IN_PERSON_PRODUCT_META, '0' );
		$this->assertSame( 'in_person_unavailable', $this->buy( array( 'product' => $this->shirt, 'in_person' => true ) )->get_error_code() );
		$this->assertSame( array(), $this->orders() );
	}

	public function test_shipping_checkout_is_unchanged_for_in_person_products(): void {
		$this->assertIsArray( $this->buy( array( 'product' => $this->shirt ) ) );
		$order = $this->created_order();
		$this->assertFalse( $order->meta_exists( EXTRACHILL_SHOP_IN_PERSON_ORDER_META ) );
		$this->assertCount( 1, $order->get_items( 'shipping' ) );
		$data = $this->session_params();
		$this->assertArrayHasKey( 'shipping_address_collection', $data );
		$this->assertArrayNotHasKey( 'phone_number_collection', $data );
	}

	public function test_paid_in_person_order_is_completed_as_handed_over(): void {
		$paid = 0;
		add_action(
			'woocommerce_payment_complete',
			function () use ( &$paid ) {
				++$paid;
			}
		);
		$session = $this->paid_session(
			$this->buy( array( 'product' => $this->shirt, 'in_person' => true ) )['session_id'],
			array( 'customer_details' => array( 'email' => 'fan@example.com', 'name' => 'Fan Person', 'phone' => '+15555550111' ) ),
			'pi_in_person'
		);

		$this->assertTrue( $this->stripe_event( 'checkout.session.completed', $session ) );

		$this->assertSame( 1, $paid );
		$order = $this->created_order();
		$this->assertSame( 'completed', $order->get_status() );
		$this->assertStringContainsString( 'in person', implode( "\n", $this->notes( $order ) ) );
		$this->assertSame( 'fan@example.com', $order->get_billing_email() );
		$this->assertSame( '+15555550111', $order->get_billing_phone() );
		$this->assertSame( array(), array_filter( $order->get_address( 'shipping' ) ) );
		$this->assertTrue( extrachill_shop_order_is_in_person( $order ) );
	}

	public function test_in_person_order_gets_no_label_even_without_a_ship_from_address(): void {
		( new ShippoAuthProvider() )->save_config( array( 'api_key' => 'shippo_test_shop' ) );
		$this->buy( array( 'product' => $this->shirt, 'in_person' => true ) );
		$this->assertFalse( extrachill_shop_get_seller_shipping_address( $this->seller ) );
		wp_set_current_user( $this->owner );

		$result = wp_get_ability( 'extrachill/shop-create-shipping-label' )->execute( array( 'order_id' => $this->created_order()->get_id(), 'seller' => $this->seller ) );

		$this->assertSame( 'in_person_order', $result->get_error_code() );
	}

	public function test_seller_notification_says_in_person_not_ship_to(): void {
		$order = $this->create_order( wc_get_product( $this->shirt ), 2, '0' );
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
		$fields = extrachill_shop_ability_product_in_person_fields( $this->shirt );
		$this->assertTrue( $fields['in_person'] );
		$this->assertSame( home_url( '/?ec_pay=' . $this->shirt ), $fields['in_person_checkout_url'] );
		$this->assertSame( admin_url( 'admin-post.php?action=ec_shop_pay_qr&product=' . $this->shirt ), $fields['in_person_qr_url'] );

		$this->assertSame(
			array( 'in_person' => false, 'in_person_checkout_url' => '', 'in_person_qr_url' => '' ),
			extrachill_shop_ability_product_in_person_fields( $this->shipped )
		);
	}

	public function test_pay_me_page_lists_sizes_in_stock_and_refuses_other_products(): void {
		wc_update_product_stock( $this->sizes['M'], 0 );
		$photo = self::factory()->attachment->create_object( 'shirt.jpg', $this->sized, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata(
			$photo,
			array(
				'width'  => 2000,
				'height' => 2000,
				'file'   => 'shirt.jpg',
				'sizes'  => array( 'medium_large' => array( 'file' => 'shirt-768x768.jpg', 'width' => 768, 'height' => 768, 'mime-type' => 'image/jpeg' ) ),
			)
		);
		set_post_thumbnail( $this->sized, $photo );

		$page = extrachill_shop_in_person_page( $this->sized );
		$this->assertSame( array( array( 'slug' => 'l', 'name' => 'L' ) ), $page['sizes'] );
		$this->assertSame( home_url( '/?ec_pay=' . $this->sized ), $page['action'] );
		$this->assertSame( '$14.00', $page['price'] );

		$html = extrachill_shop_in_person_page_html( $page );
		$this->assertStringContainsString( 'method="post"', $html );
		$this->assertStringContainsString( 'name="size"', $html );
		$this->assertStringContainsString( 'From Lo-Fi', $html );
		$this->assertStringContainsString( 'src="' . wp_get_upload_dir()['baseurl'] . '/shirt-768x768.jpg"', $html );
		$this->assertStringContainsString( 'name="quantity"', $html );
		$this->assertStringContainsString( 'class="button-1 button-large"', $html );

		$simple = extrachill_shop_in_person_page( $this->shirt );
		$this->assertSame( array(), $simple['sizes'] );
		$this->assertSame( '$10.00', $simple['price'] );

		// Not offered in person, a variation, or unpublished: no page.
		$this->assertSame( 'product_not_found', extrachill_shop_in_person_page( $this->shipped )->get_error_code() );
		$this->assertSame( 'product_not_found', extrachill_shop_in_person_page( $this->sizes['L'] )->get_error_code() );
		wp_update_post( array( 'ID' => $this->shirt, 'post_status' => 'draft' ) );
		$this->assertSame( 'product_not_found', extrachill_shop_in_person_page( $this->shirt )->get_error_code() );
		// Viewing the page never creates an order.
		$this->assertSame( array(), $this->orders() );
	}

	public function test_merch_table_lists_only_the_sellers_available_in_person_items(): void {
		$others = array(
			$this->create_product( $this->create_artist( 'Same Night' ) ),
			$this->create_product( $this->seller, '10', array( 'stock_status' => 'outofstock' ) ),
			$this->create_product( $this->seller, '10', array( 'status' => 'draft' ) ),
		);
		foreach ( $others as $product ) {
			$this->sell_in_person( $product->get_id() );
		}

		$items = extrachill_shop_merch_table_products( $this->seller );
		$this->assertEqualsCanonicalizing( array( $this->shirt, $this->sized ), array_column( $items, 'product_id' ) );
		$items[0]['image_url'] = 'https://shop.example/merch.jpg';
		$html                  = extrachill_shop_merch_table_html( 'Venue <name>', $items );
		$this->assertStringContainsString( 'Venue &lt;name&gt;', $html );
		$this->assertStringContainsString( 'src="https://shop.example/merch.jpg"', $html );
		$this->assertStringContainsString( 'href="' . home_url( '/?ec_pay=' . $this->sized ) . '"', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertSame( array(), $this->orders() );

		$links = extrachill_shop_ability_merch_table_fields( $this->seller );
		$key   = 'venue%3A' . $this->seller['id'];
		$this->assertSame( home_url( '/?ec_merch_table=' . $key ), $links['merch_table_url'] );
		$this->assertSame( admin_url( 'admin-post.php?action=ec_shop_pay_qr&seller=' . $key ), $links['merch_table_qr_url'] );
	}

	/** What the thank-you screen shows for an order opened with a key. */
	private function confirmation( WC_Order $order, string $key ): string {
		$query       = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Restored below.
		$_GET['key'] = $key;
		try {
			return get_echo( 'extrachill_shop_render_in_person_confirmation', array( $order->get_id() ) );
		} finally {
			$_GET = $query;
		}
	}

	public function test_only_paid_in_person_orders_show_a_handoff_receipt(): void {
		$order = $this->create_order( wc_get_product( $this->sizes['L'] ), 2, '0' );
		$order->update_meta_data( EXTRACHILL_SHOP_IN_PERSON_ORDER_META, 'yes' );
		$item = current( $order->get_items() );
		$item->set_name( 'Tour <Tee>' );
		$item->save();
		$order->save();
		// An extension may add items without the product methods; they are skipped.
		add_filter( 'woocommerce_order_get_items', static fn( $items, $order, $types ) => array( 'line_item' ) === $types ? array_merge( $items, array( new stdClass() ) ) : $items, 10, 3 );

		$html = extrachill_shop_in_person_confirmation_html( $order );
		$this->assertStringContainsString( 'Waiting for payment confirmation', $html );
		$this->assertStringNotContainsString( '<h2>Paid</h2>', $html );

		$order->set_status( 'processing' );
		$order->set_date_paid( '2026-11-01T21:25:13+00:00' );
		$html = extrachill_shop_in_person_confirmation_html( $order );
		foreach ( array( '<h2>Paid</h2>', '2 × Tour &lt;Tee&gt;', 'Size: L', 'Order #' . $order->get_order_number(), 'Nov 1, 2026, 9:25:13 pm' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertStringContainsString( '$28.00', html_entity_decode( wp_strip_all_tags( $html ) ) );
		$this->assertSame( 1, substr_count( $html, '<li>' ) );

		remove_all_filters( 'woocommerce_order_get_items' );
		$order->save();
		$other = $this->create_order( wc_get_product( $this->shirt ) );
		$this->assertSame( '', $this->confirmation( $other, $order->get_order_key() ) );
		$this->assertSame( '', $this->confirmation( $order, 'wrong-key' ) );
		$this->assertSame( $html, $this->confirmation( $order, $order->get_order_key() ) );

		$order->delete_meta_data( EXTRACHILL_SHOP_IN_PERSON_ORDER_META );
		$this->assertSame( '', extrachill_shop_in_person_confirmation_html( $order ) );
	}

	public function test_paying_from_the_page_starts_an_in_person_checkout(): void {
		$this->use_shared_cache();
		$result = extrachill_shop_start_in_person_checkout( $this->sized, array( 'size' => 'l', 'quantity' => 1 ), 'client-a' );

		$this->assertIsArray( $result );
		$order = $this->created_order();
		$this->assertSame( $this->sizes['L'], current( $order->get_items() )->get_variation_id() );
		$this->assertSame( 'yes', $order->get_meta( EXTRACHILL_SHOP_IN_PERSON_ORDER_META ) );
		$this->assertSame( home_url( '/?ec_pay=' . $this->sized ), $this->session_params()['cancel_url'] );
	}

	public function test_page_checkouts_are_rate_limited_and_fail_closed(): void {
		$this->use_shared_cache();
		for ( $i = 0; $i < EXTRACHILL_SHOP_IN_PERSON_RATE_LIMIT; $i++ ) {
			$this->assertTrue( extrachill_rate_limit_admit( 'shop_in_person:client-b', EXTRACHILL_SHOP_IN_PERSON_RATE_LIMIT, MINUTE_IN_SECONDS ) );
		}
		$this->assertSame( 'in_person_rate_limited', extrachill_shop_start_in_person_checkout( $this->shirt, array(), 'client-b' )->get_error_code() );

		$this->assertSame( 'in_person_admission_unavailable', extrachill_shop_start_in_person_checkout( $this->shirt, array(), '' )->get_error_code() );
		// Without a shared cache nothing can be counted, so nothing is admitted.
		$this->use_shared_cache( false );
		$this->assertSame( 'in_person_admission_unavailable', extrachill_shop_start_in_person_checkout( $this->shirt, array(), 'client-c' )->get_error_code() );
		$this->assertSame( array(), $this->orders() );
	}

	public function test_qr_grant_covers_only_the_one_pay_me_link(): void {
		$url   = extrachill_shop_in_person_checkout_url( $this->shirt );
		$grant = extrachill_shop_in_person_qr_grant( $url );
		$this->assertTrue( $grant( false, 'extrachill/generate-qr-code', array( 'url' => $url ) ) );
		$this->assertFalse( $grant( false, 'extrachill/generate-qr-code', array( 'url' => 'https://evil.example/' ) ) );
		$this->assertFalse( $grant( false, 'extrachill/other-ability', array( 'url' => $url ) ) );
		$this->assertFalse( $grant( false, 'extrachill/generate-qr-code' ) );
		// The seller gets the QR of a product sold in person, and nobody else does.
		wp_set_current_user( $this->owner );
		$this->assertTrue( extrachill_shop_can_get_in_person_qr( $this->shirt ) );
		$this->assertFalse( extrachill_shop_can_get_in_person_qr( $this->shipped ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertFalse( extrachill_shop_can_get_in_person_qr( $this->shirt ) );
	}

	public function test_a_product_loads_as_sized_as_soon_as_it_gets_sizes(): void {
		$product = $this->create_product( $this->seller )->get_id();
		$this->assertTrue( wc_get_product( $product )->is_type( 'simple' ) );
		$this->assertTrue( extrachill_shop_setup_product_variations( $product, array( array( 'name' => 'M', 'stock' => 1 ) ), 10.0 ) );
		$this->assertTrue( wc_get_product( $product )->is_type( 'variable' ) );
		$this->assertTrue( extrachill_shop_setup_product_variations( $product, array() ) );
		$this->assertTrue( wc_get_product( $product )->is_type( 'simple' ) );
	}

	public function test_ability_schemas_accept_in_person(): void {
		foreach ( array( 'start-merch-checkout', 'shop-create-product', 'shop-update-product' ) as $ability ) {
			$this->assertSame( 'boolean', wp_get_ability( 'extrachill/' . $ability )->get_input_schema()['properties']['in_person']['type'], $ability );
		}
	}
}

<?php
/**
 * Buyers see their seller and tracking (#1439): in WooCommerce's customer
 * emails and on the order view.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShippoHttpDouble;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class ShippingTrackingTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const TRACKING_URL = 'https://track.example/9400111?a=1';

	private array $venue;
	private string $page;
	private ShippoHttpDouble $shippo;

	public function set_up(): void {
		$this->set_up_shop();
		// Tests restore hooks from before WooCommerce's mailer existed, and the mailer is built once.
		$mailer = WC()->mailer();
		if ( ! has_action( 'woocommerce_order_status_completed_notification' ) ) {
			$mailer->init();
		}
		$this->shippo        = $this->connect_shippo();
		$this->shippo->label = array(
			'object_id'             => 't',
			'status'                => 'SUCCESS',
			'tracking_number'       => '9400111',
			'label_url'             => 'https://label.example/1.pdf',
			'tracking_url_provider' => self::TRACKING_URL,
		);
		$this->stripe->fee   = array( 'id' => 'fee_1', 'amount' => 700, 'amount_refunded' => 0 );
		$this->venue         = $this->create_venue( 'Lo-Fi & Friends' );
		$this->page          = 'https://events.extrachill.com/venue/' . ec_with_blog( EC_BLOG_ID_EVENTS, fn() => get_term( $this->venue['id'] )->slug ) . '/';
		$this->add_member( $this->venue, $this->owner );
		$this->connect_seller( $this->venue, 'acct_merch' );
		extrachill_shop_set_seller_shipping_address( $this->venue, array( 'name' => 'Venue', 'street1' => '1 Main', 'street2' => '', 'city' => 'Charleston', 'state' => 'SC', 'zip' => '29401', 'country' => 'US' ) );
		wp_set_current_user( $this->owner );
	}

	/** A merch order for $20 plus $5 shipping, paid through Stripe. */
	private function paid_order(): WC_Order {
		$order = $this->create_order( $this->create_product( $this->venue ) );
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$order->set_address( array( 'first_name' => 'Test', 'last_name' => 'Buyer', 'address_1' => '456 Destination', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '78701', 'country' => 'US' ), $type );
		}
		$order->set_billing_email( 'buyer@example.com' );
		$order->save();
		$order      = $this->pay( $order, 'pi_merch' );
		$this->mail = array();
		return $order;
	}

	private function mark_shipped( WC_Order $order, array $extra = array() ): array {
		$result = wp_get_ability( 'extrachill/shop-update-order-status' )->execute( array( 'id' => $order->get_id(), 'seller' => $this->venue, 'status' => 'completed' ) + $extra );
		$this->assertNotWPError( $result );
		return $result;
	}

	private function buy_label( WC_Order $order ): array {
		$result = wp_get_ability( 'extrachill/shop-create-shipping-label' )->execute( array( 'order_id' => $order->get_id(), 'seller' => $this->venue ) );
		$this->assertNotWPError( $result );
		return $result;
	}

	/** Emails sent to the buyer. */
	private function buyer_mail(): array {
		return array_values( array_filter( $this->mail, static fn( $mail ) => in_array( 'buyer@example.com', (array) $mail['to'], true ) ) );
	}

	private function customer_notes( WC_Order $order ): array {
		return wc_get_order_notes( array( 'order_id' => $order->get_id(), 'type' => 'customer' ) );
	}

	/** What the plugin adds to a WooCommerce email. */
	private function email_block( WC_Order $order, bool $plain = false, bool $to_admin = false ): string {
		return get_echo( 'extrachill_shop_email_buyer_order_details', array( $this->reload( $order ), $to_admin, $plain ) );
	}

	/** What the plugin adds to the order view. */
	private function order_view( WC_Order $order ): string {
		return get_echo( 'extrachill_shop_render_buyer_order_details', array( $this->reload( $order ) ) );
	}

	private function seller_link(): string {
		return '<a href="' . $this->page . '">Lo-Fi &amp; Friends</a>';
	}

	public function test_hooks_into_woocommerce_customer_emails_and_order_view(): void {
		$order = $this->reload( $this->paid_order() );
		$this->assertStringContainsString( $this->seller_link(), get_echo( 'do_action', array( 'woocommerce_email_order_meta', $order, false, false, WC()->mailer()->emails['WC_Email_Customer_Completed_Order'] ) ) );
		$this->assertStringContainsString( $this->seller_link(), get_echo( 'do_action', array( 'woocommerce_order_details_after_order_table', $order ) ) );
	}

	public function test_mark_shipped_sends_one_email_with_tracking(): void {
		$order = $this->paid_order();
		$this->mark_shipped( $order, array( 'tracking_number' => '1Z999' ) );
		$this->assertCount( 1, $this->buyer_mail(), 'The Completed order email is the shipped email.' );
		$this->assertSame( array(), $this->customer_notes( $order ) );
		$this->assertStringContainsString( 'Tracking number: 1Z999', $this->buyer_mail()[0]['message'] );

		$email = $this->email_block( $order );
		$this->assertStringContainsString( 'Tracking number: 1Z999', $email );
		$this->assertStringContainsString( $this->seller_link(), $email );
		$this->assertSame( array( 500 ), $this->stripe->fee_refunds(), 'The $5 shipping goes back to the seller.' );

		// Marking it shipped again with the same tracking sends nothing more.
		$this->mark_shipped( $order, array( 'tracking_number' => '1Z999' ) );
		$this->assertCount( 1, $this->buyer_mail() );
		$this->assertSame( array( 500 ), $this->stripe->fee_refunds() );
	}

	public function test_label_then_mark_shipped_sends_one_email_with_carrier_and_link(): void {
		$order = $this->paid_order();
		$label = $this->buy_label( $order );
		$this->assertSame( '9400111', $label['tracking_number'] );
		$this->assertSame( 4.35, $label['cost'] );
		$this->mark_shipped( $order, array( 'tracking_number' => '9400111' ) );
		$this->assertCount( 1, $this->buyer_mail() );
		$this->assertStringContainsString( self::TRACKING_URL, $this->buyer_mail()[0]['message'] );
		$this->assertCount( 1, $this->shippo->sent( 'transactions' ) );
		$this->assertSame( array(), $this->stripe->fee_refunds(), 'The held shipping paid for the label.' );

		$this->assertStringContainsString( 'Shipped via USPS. Tracking number: <a href="' . self::TRACKING_URL . '">9400111</a>', $this->email_block( $order ) );

		$plain = $this->email_block( $order, true );
		$this->assertStringContainsString( 'Shipped via USPS. Tracking number: 9400111', $plain );
		$this->assertStringContainsString( 'Track your package: ' . self::TRACKING_URL, $plain );
		$this->assertStringContainsString( 'Seller page: ' . $this->page, $plain );
		$this->assertStringNotContainsString( '<', $plain );
	}

	public function test_tracking_added_after_shipping_reaches_the_buyer_once(): void {
		$order = $this->paid_order();
		$this->mark_shipped( $order );
		$this->assertCount( 1, $this->buyer_mail() );

		$this->mark_shipped( $order, array( 'tracking_number' => '1ZLATE' ) );
		$this->assertCount( 2, $this->buyer_mail() );
		$this->assertCount( 1, $this->customer_notes( $order ) );
		$this->assertStringContainsString( 'Tracking number: 1ZLATE', $this->buyer_mail()[1]['message'] );
		$this->assertStringContainsString( 'Tracking number: 1ZLATE', $this->email_block( $order ) );

		$this->mark_shipped( $order, array( 'tracking_number' => '1ZLATE' ) );
		$this->assertCount( 2, $this->buyer_mail() );
	}

	public function test_account_view_shows_tracking(): void {
		$order = $this->paid_order();
		$this->buy_label( $order );
		$view = $this->order_view( $order );
		$this->assertStringContainsString( '<h2>Seller and shipping</h2>', $view );
		$this->assertStringContainsString( '<a href="' . self::TRACKING_URL . '">9400111</a>', $view );
		$this->assertStringContainsString( 'Lo-Fi &amp; Friends', $view );
	}

	public function test_confirmation_names_the_seller_without_tracking(): void {
		$order = $this->paid_order();
		$email = $this->email_block( $order );
		$this->assertStringContainsString( 'Sold and shipped by ' . $this->seller_link(), $email );
		$this->assertStringContainsString( 'Contact the seller', $email );
		$this->assertStringNotContainsString( 'Tracking', $email );
		$this->assertSame( $email, $this->order_view( $order ) );
	}

	public function test_admin_emails_and_platform_orders_show_nothing(): void {
		$order = $this->paid_order();
		$this->assertSame( '', $this->email_block( $order, false, true ) );

		$platform = $this->create_order( $this->create_product( null ) );
		$this->assertSame( '', $this->order_view( $platform ) );
		$this->assertSame( '', $this->email_block( $platform ) );
		$this->assertSame( '', $this->email_block( $platform, true ) );
	}

	public function test_seller_without_a_public_page_links_to_its_storefront(): void {
		$this->use_shop_domain();
		$venue = $this->create_venue( 'No Page' );
		$this->owner_abilities['extrachill/get-commerce-seller'] = fn( array $input, int $user ): array => array( 'url' => '' ) + $this->answer_commerce_seller( $input, $user );
		$order = $this->create_order( $this->create_product( $venue ) );
		$order->update_meta_data( '_extrachill_seller', 'venue:' . $venue['id'] );
		$order->save();
		$this->assertStringContainsString( 'Sold and shipped by <a href="https://shop.extrachill.com/venue/no-page/">No Page</a>.', $this->order_view( $order ) );
	}
}

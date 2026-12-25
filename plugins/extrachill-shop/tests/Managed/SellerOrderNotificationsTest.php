<?php
/**
 * Seller order emails: artists directly, venues and promoters through Events.
 *
 * @package ExtraChillShop
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class SellerOrderNotificationsTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const FINANCE_EMAILS = array( 'user4@example.com', 'user5@example.com' );

	private array $artist;

	/** @var int[] The artist's finance owners. */
	private array $finance = array();

	/** @var WC_Order The last order notify() took. */
	private WC_Order $order;

	/** @var array[] Headers of requests to Events' notifier. */
	private array $notify_headers = array();

	/** An artist with two finance owners, a bandmate, and a revoked member. */
	public function set_up(): void {
		$this->set_up_shop();
		$this->use_shop_domain();
		$this->artist = $this->create_artist( 'The Band' );
		foreach ( self::FINANCE_EMAILS as $email ) {
			$user            = self::factory()->user->create( array( 'user_email' => $email ) );
			$this->finance[] = $user;
			$this->add_member( $this->artist, $user );
		}
		$this->add_member( $this->artist, self::factory()->user->create( array( 'user_email' => 'bandmate@example.com' ) ), false );
		$revoked = self::factory()->user->create( array( 'user_email' => 'revoked@example.com' ) );
		$this->add_member( $this->artist, $revoked );
		$this->change_member( $revoked, array( 'status' => 'revoked' ) );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( str_contains( $url, 'notify-commerce-seller' ) ) {
					$this->notify_headers[] = $args['headers'];
				}
				return $pre;
			},
			0,
			3
		);
	}

	/** Change one of the artist's memberships. */
	private function change_member( int $user, array $changes ): void {
		$store = new TeamMembershipRepository();
		$row   = $store->get( 'artist', $this->artist['id'], $user );
		$this->assertNotFalse( $store->update( 'artist', $this->artist['id'], $user, (int) $row['version'], $changes ) );
	}

	/**
	 * Take an order with one $20 line per seller (null is a platform product),
	 * and return the seller emails Shop sent for it.
	 */
	private function notify( array $sellers, array $meta = array() ): array {
		$order = wc_create_order();
		foreach ( $sellers as $i => $seller ) {
			$order->add_product( $this->create_product( $seller, '10', array( 'name' => 'Product ' . ( 10 + $i ) ) ), 2 );
		}
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->calculate_totals( false );
		$order->save();
		do_action( 'woocommerce_checkout_order_created', $order );
		$this->mail           = array();
		$this->owner_requests = array();
		$this->order          = $this->reload( $order );
		$this->order->update_status( 'processing' );
		$this->assertSame( EC_BLOG_ID_SHOP, get_current_blog_id() );
		return array_values( array_filter( $this->mail, static fn( $mail ) => str_starts_with( $mail['subject'], 'New Order #' ) ) );
	}

	/** The message Shop asked Events to send. */
	private function events_message(): array {
		$requests = $this->requests_to( 'notify-commerce-seller' );
		$this->assertCount( 1, $requests );
		$this->assertSame( 0, $requests[0]['user'] );
		$sent = end( $this->notify_headers );
		$this->assertSame( 'events.extrachill.com', $sent['Host'] );
		$this->assertSame( 'extrachill.events.tickets', $sent['X-EC-Service-ID'] );
		return $requests[0]['input'];
	}

	private function recipients( array $mail ): array {
		$to = array_merge( array(), ...array_map( static fn( $one ) => (array) $one['to'], $mail ) );
		sort( $to );
		return $to;
	}

	public function test_artist_order_mail_goes_only_to_members_with_finance_access(): void {
		$mail = $this->notify( array( $this->artist ) );
		$this->assertSame( self::FINANCE_EMAILS, $this->recipients( $mail ), 'The bandmate without finance access gets no sales mail.' );
		$this->assertStringContainsString( 'https://shop.extrachill.com/manage/?seller=artist:' . $this->artist['id'], $mail[0]['message'] );
	}

	public function test_artist_recipients_resolve_without_artist_platform_loaded(): void {
		// Shop runs on its own blog, where extrachill-artist-platform is not
		// active; only its contract is available (extrachill#2707).
		$this->assertFalse( defined( 'EXTRACHILL_ARTIST_PLATFORM_VERSION' ) );
		$this->create_artist( 'Another Band', self::factory()->user->create() );
		$data = extrachill_shop_get_artist_notification_data( $this->artist['id'] );
		$this->assertEqualsCanonicalizing( self::FINANCE_EMAILS, $data['recipients'] );
		$this->assertSame( 'The Band', $data['name'] );
		ec_with_blog( EC_BLOG_ID_ARTIST, fn() => wp_update_post( array( 'ID' => $this->artist['id'], 'post_status' => 'draft' ) ) );
		$this->assertSame( array(), extrachill_shop_get_artist_finance_recipients( $this->artist['id'] ) );
		$this->assertSame( EC_BLOG_ID_SHOP, get_current_blog_id() );
	}

	public function test_artist_with_no_finance_member_resolves_empty(): void {
		foreach ( $this->finance as $user ) {
			$this->change_member( $user, array( 'is_owner' => 0 ) );
		}
		$log = $this->logged( fn() => $this->assertSame( array(), extrachill_shop_get_artist_notification_data( $this->artist['id'] )['recipients'] ) );
		$this->assertStringContainsString( 'seller notification has no recipients (artist ' . $this->artist['id'] . ')', $log );
	}

	public function test_venue_order_is_emailed_by_events(): void {
		$this->assertSame( array(), $this->notify( array( $this->seller ) ), 'Shop never mails venue owners itself.' );
		$input = $this->events_message();
		$this->assertSame( $this->seller, $input['seller'] );
		$this->assertSame( 'New Order #' . $this->order->get_order_number() . ' - Lo-Fi', $input['subject'] );
		$this->assertStringContainsString( 'Product 10', $input['body_html'] );
		$this->assertSame( 'https://shop.extrachill.com/manage/?seller=venue:' . $this->seller['id'], $input['cta_url'] );
	}

	public function test_promoter_order_is_emailed_by_events(): void {
		$promoter = $this->create_promoter( 'Real South' );
		$this->notify( array( $promoter ) );
		$this->assertSame( $promoter, $this->events_message()['seller'] );
	}

	public function test_events_outage_does_not_break_the_order(): void {
		$this->owner_abilities['extrachill/notify-commerce-seller'] = static fn() => new WP_Error( 'owner_runtime_unavailable', 'Down', array( 'status' => 503 ) );
		$log = $this->logged( fn() => $this->assertSame( array(), $this->notify( array( $this->seller ) ) ) );
		$this->assertStringContainsString( 'seller notification failed', $log );
		$this->assertCount( 1, $this->requests_to( 'notify-commerce-seller' ) );
		$this->assertSame( 'processing', $this->reload( $this->order )->get_status() );
	}

	public function test_mixed_and_platform_orders_have_no_seller_to_notify(): void {
		foreach ( array( array( $this->artist, $this->seller ), array( null ) ) as $sellers ) {
			$this->assertSame( array(), $this->notify( $sellers ) );
			$this->assertSame( array(), $this->requests_to( 'notify-commerce-seller' ) );
		}
	}

	public function test_payout_is_the_order_total_minus_the_checkout_fee(): void {
		$this->notify( array( $this->seller, $this->seller ), array( '_extrachill_application_fee' => 350 ) );
		$body = $this->events_message()['body_html'];
		$this->assertStringContainsString( 'Product 10', $body );
		$this->assertStringContainsString( 'Product 11', $body );
		$this->assertStringContainsString( '<strong>Your Payout:</strong> $36.50', $body );
	}

	public function test_payout_uses_the_commerce_fee(): void {
		// Two $20 lines at the legacy 10% default: $40 - $4.
		$body = $this->notify( array( $this->artist, $this->artist ) )[0]['message'];
		$this->assertStringContainsString( '<strong>Your Payout:</strong> $36.00', $body );
		$this->assertStringNotContainsString( 'The buyer paid', $body );

		update_site_option( 'extrachill_commerce_fees', array( 'merch_percent' => 15 ) );
		$body = $this->notify( array( $this->artist, $this->artist ) )[0]['message'];
		$this->assertStringContainsString( '<strong>Your Payout:</strong> $34.00', $body );
	}

	public function test_email_explains_the_shipping_hold(): void {
		$body = $this->notify( array( $this->artist ), array( EXTRACHILL_SHOP_SHIPPING_HOLD_META => 500 ) )[0]['message'];
		$this->assertStringContainsString( 'The buyer paid $5.00 shipping', $body );
		$this->assertStringContainsString( 'paid out to you when you mark the order shipped', $body );
	}
}

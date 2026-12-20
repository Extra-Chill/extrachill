<?php
// phpcs:disable -- Test doubles and WordPress/WooCommerce stubs.
/** Seller order emails: artists directly, venues and promoters through Events. */
namespace {
	function get_userdata( $id ) { return (object) array( 'ID' => $id, 'user_email' => "user$id@example.com" ); }
	if ( ! function_exists( 'esc_html' ) ) { function esc_html( $text ) { return htmlspecialchars( (string) $text ); } }
	function ec_send_email( $data ) { $GLOBALS['notification_mail'][] = $data; }
	// Products registered in `$GLOBALS['test_wc_products']` (Buy now tests) win.
	function wc_get_product( $id ) { if ( isset( $GLOBALS['test_wc_products'][ $id ] ) ) { return $GLOBALS['test_wc_products'][ $id ]; } return new class( $id ) {
		private $id;
		public function __construct( $id ) { $this->id = $id; }
		public function get_name() { return 'Product ' . $this->id; }
		// Weight and dimensions in the store units, from `$GLOBALS['test_product_dims']`.
		public function get_weight() { return $GLOBALS['test_product_dims'][ $this->id ]['weight'] ?? ''; }
		public function get_length() { return $GLOBALS['test_product_dims'][ $this->id ]['length'] ?? ''; }
		public function get_width() { return $GLOBALS['test_product_dims'][ $this->id ]['width'] ?? ''; }
		public function get_height() { return $GLOBALS['test_product_dims'][ $this->id ]['height'] ?? ''; }
	}; }
	function ec_with_blog( int $blog_id, callable $callback ) {
		switch_to_blog( $blog_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}
	require_once dirname( __DIR__, 2 ) . '/extrachill-artist-platform/contract.php';
	// Reuse existing suite WordPress doubles when this file runs alone.
	require_once __DIR__ . '/SellerCommerceTest.php';
	require_once __DIR__ . '/TicketTest.php';
	require_once dirname( __DIR__ ) . '/inc/core/marketplace-settings.php';
	require_once dirname( __DIR__ ) . '/inc/core/artist-product-meta.php';
	require_once dirname( __DIR__ ) . '/inc/stripe/checkout-handler.php';
	require_once dirname( __DIR__ ) . '/inc/core/shop-manager.php';
	require_once dirname( __DIR__ ) . '/inc/core/order-seller-index.php';
	require_once dirname( __DIR__ ) . '/inc/core/seller-order-notifications.php';

	final class SellerOrderNotificationsTest extends \PHPUnit\Framework\TestCase {
		protected function setUp(): void {
			$GLOBALS['notification_mail']   = $GLOBALS['test_blog_stack'] = array();
			$GLOBALS['notification_events'] = array();
			$GLOBALS['notification_down']   = false;
			$GLOBALS['notification_order_meta'] = array();
			$GLOBALS['test_site_options']   = $GLOBALS['test_blog_options'] = array();
			$GLOBALS['test_options']        = $GLOBALS['test_post_meta'] = array();
			$GLOBALS['test_posts'][9] = (object) array(
				'ID' => 9, 'post_title' => 'The Band', 'post_name' => 'the-band',
				'post_type' => 'artist_profile', 'post_status' => 'publish',
			);
			// Users 4 and 5 own artist 9; user 6 is a bandmate without finance access.
			$GLOBALS['test_artist_members']   = array( 4 => array( 9 ), 5 => array( 9 ), 6 => array( 9 ) );
			$GLOBALS['test_artist_bandmates'] = array( 6 => array( 9 ) );
			// Artist 9's network roster; user 7 was revoked and user 8 belongs to another artist.
			$GLOBALS['test_team_selects'] = array();
			$GLOBALS['test_team_rows']    = array();
			foreach ( array( array( 4, 9, 'active' ), array( 5, 9, 'active' ), array( 6, 9, 'active' ), array( 7, 9, 'revoked' ), array( 8, 10, 'active' ) ) as list( $user, $artist, $status ) ) {
				$GLOBALS['test_team_rows'][] = array( 'team_type' => 'artist', 'artist_id' => $artist, 'user_id' => $user, 'status' => $status );
			}
			$GLOBALS['test_owner_callback'] = static function ( $site, $method, $route, $args ) {
				if ( str_contains( $route, 'get-commerce-seller' ) ) {
					return array( 'type' => $args['query']['input']['type'], 'id' => 77, 'name' => 'Lo-Fi' );
				}
				if ( str_contains( $route, 'notify-commerce-seller' ) ) {
					$GLOBALS['notification_events'][] = array( $site, $args );
					return $GLOBALS['notification_down'] ? new WP_Error( 'owner_runtime_unavailable', 'Down' ) : array( 'sent' => 1 );
				}
				return new WP_Error( 'unexpected', $route );
			};
		}
		protected function tearDown(): void {
			// Other suites derive the roster from `test_artist_members`.
			unset( $GLOBALS['test_team_rows'], $GLOBALS['test_posts'][9] );
		}
		private function notify( array $types, $fee_minor = '' ): array {
			$items = array();
			foreach ( $types as $i => $type ) {
				$id = $i + 10;
				if ( $type ) {
					extrachill_shop_set_product_seller( $id, array(
						'type' => $type,
						'id'   => 'artist' === $type ? 9 : 77,
					) );
				}
				$items[] = new class( $id ) {
					private $id;
					public function __construct( $id ) { $this->id = $id; }
					public function get_product_id() { return $this->id; }
					public function get_quantity() { return 2; }
					public function get_total() { return 20; }
				};
			}
			$order = new class( $items ) {
				public $meta = array();
				private $items;
				public function __construct( $items ) { $this->items = $items; }
				public function get_items( $type = 'line_item' ) { return $this->items; }
				public function get_total() { return 20 * count( $this->items ); }
				public function get_meta( $key ) { return $this->meta[ $key ] ?? $GLOBALS['notification_order_meta'][ $key ] ?? ''; }
				public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
				public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
				public function save_meta_data() {}
				public function get_order_number() { return 123; }
				public function get_billing_first_name() { return 'Test'; }
				public function get_billing_last_name() { return 'Buyer'; }
				public function get_address( $type ) { return array( 'address_1' => '123 Main' ); }
			};
			// Order creation derives the seller; checkout records the fee.
			extrachill_shop_index_order_seller( $order );
			$order->meta['_extrachill_application_fee'] = $fee_minor;
			$GLOBALS['test_orders'][1]                 = $order;
			extrachill_shop_notify_sellers_of_order( 1 );
			$this->assertSame( array(), $GLOBALS['test_blog_stack'] );
			return $GLOBALS['notification_mail'];
		}
		public function test_artist_order_mail_goes_only_to_members_with_finance_access(): void {
			$mail = $this->notify( array( 'artist' ) );
			$this->assertSame( array( 'user4@example.com', 'user5@example.com' ), array_column( $mail, 'to' ), 'The bandmate without finance access gets no sales mail.' );
			$this->assertSame( 'https://shop.extrachill.com/manage/?seller=artist:9', $mail[0]['context']['cta_url'] );
		}
		public function test_artist_recipients_resolve_without_artist_platform_loaded(): void {
			// Shop runs on its own blog, where extrachill-artist-platform is not
			// active; only its contract is available (extrachill#2707).
			$this->assertFalse( defined( 'EXTRACHILL_ARTIST_PLATFORM_VERSION' ) );
			$GLOBALS['test_artist_members'][7] = array( 9 );
			$GLOBALS['test_artist_members'][8] = array( 10 );
			$data = extrachill_shop_get_artist_notification_data( 9 );
			$this->assertSame( array( 'user4@example.com', 'user5@example.com' ), $data['recipients'] );
			$this->assertSame( 'The Band', $data['name'] );
			$GLOBALS['test_posts'][9]->post_status = 'draft';
			$this->assertSame( array(), extrachill_shop_get_artist_finance_recipients( 9 ) );
			$this->assertSame( array( array( 'artist', array( 'term' => 9, 'status' => 'active' ) ) ), $GLOBALS['test_team_selects'] );
			$this->assertSame( array(), $GLOBALS['test_blog_stack'] );
		}
		public function test_artist_with_no_finance_member_resolves_empty(): void {
			$GLOBALS['test_artist_bandmates'] = array( 4 => array( 9 ), 5 => array( 9 ), 6 => array( 9 ) );
			$log = ini_get( 'error_log' );
			$file = tempnam( sys_get_temp_dir(), 'ec-shop-log' );
			ini_set( 'error_log', $file );
			try {
				$this->assertSame( array(), extrachill_shop_get_artist_notification_data( 9 )['recipients'] );
			} finally {
				ini_set( 'error_log', (string) $log );
			}
			$this->assertStringContainsString( 'seller notification has no recipients (artist 9)', (string) file_get_contents( $file ) );
			unlink( $file );
		}
		private function events_message( $index = 0 ) {
			list( $site, $args ) = $GLOBALS['notification_events'][ $index ];
			$this->assertSame( 'events', $site );
			$this->assertSame( 0, $args['user_id'] );
			$this->assertSame( 'extrachill.events.tickets', $args['service_assertion']['service_id'] );
			return $args['body']['input'];
		}
		public function test_venue_order_is_emailed_by_events(): void {
			$this->assertSame( array(), $this->notify( array( 'venue' ) ), 'Shop never mails venue owners itself.' );
			$input = $this->events_message();
			$this->assertSame( array( 'type' => 'venue', 'id' => 77 ), $input['seller'] );
			$this->assertSame( 'New Order #123 - Lo-Fi', $input['subject'] );
			$this->assertStringContainsString( 'Product 10', $input['body_html'] );
			$this->assertSame( 'https://shop.extrachill.com/manage/?seller=venue:77', $input['cta_url'] );
		}
		public function test_promoter_order_is_emailed_by_events(): void {
			$this->notify( array( 'promoter' ) );
			$this->assertSame( array( 'type' => 'promoter', 'id' => 77 ), $this->events_message()['seller'] );
		}
		public function test_events_outage_does_not_break_the_order(): void {
			$GLOBALS['notification_down'] = true;
			$this->assertSame( array(), $this->notify( array( 'venue' ) ) );
			$this->assertCount( 1, $GLOBALS['notification_events'] );
		}
		public function test_mixed_and_platform_orders_have_no_seller_to_notify(): void {
			$this->assertSame( array(), $this->notify( array( 'artist', 'venue' ) ) );
			$GLOBALS['test_post_meta'] = array();
			$this->assertSame( array(), $this->notify( array( null ) ) );
			$this->assertSame( array(), $GLOBALS['notification_events'] );
		}
		public function test_payout_is_the_order_total_minus_the_checkout_fee(): void {
			$this->notify( array( 'venue', 'venue' ), 350 );
			$body = $this->events_message()['body_html'];
			$this->assertStringContainsString( 'Product 10', $body );
			$this->assertStringContainsString( 'Product 11', $body );
			$this->assertStringContainsString( '<strong>Your Payout:</strong> $36.50', $body );
		}
		public function test_payout_uses_the_commerce_fee(): void {
			// Two $20 lines at the legacy 10% default: $40 - $4.
			$mail = $this->notify( array( 'artist', 'artist' ) );
			$this->assertStringContainsString( '<strong>Your Payout:</strong> $36.00', $mail[0]['context']['body_html'] );
			$this->assertStringNotContainsString( 'shipping', $mail[0]['context']['body_html'] );

			$GLOBALS['notification_mail']                             = array();
			$GLOBALS['test_site_options']['extrachill_commerce_fees'] = array( 'merch_percent' => 15 );
			$mail = $this->notify( array( 'artist', 'artist' ) );
			$this->assertStringContainsString( '<strong>Your Payout:</strong> $34.00', $mail[0]['context']['body_html'] );
		}
		public function test_email_explains_the_shipping_hold(): void {
			$GLOBALS['notification_order_meta'] = array( '_extrachill_shipping_hold_minor' => 500 );
			$body = $this->notify( array( 'artist' ) )[0]['context']['body_html'];
			$this->assertStringContainsString( 'The buyer paid $5.00 shipping', $body );
			$this->assertStringContainsString( 'paid out to you when you mark the order shipped', $body );
		}
	}
}

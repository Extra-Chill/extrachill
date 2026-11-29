<?php
/**
 * Store API hook contracts for network browsers, cart validation and payment.
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles and WordPress/WooCommerce stubs.

use Automattic\WooCommerce\StoreApi\Authentication;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\StoreApi;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BlocksPaymentMethodTest.php';
require_once __DIR__ . '/fixtures/store-api.php';
require_once dirname( __DIR__ ) . '/inc/core/store-api-cors.php';
require_once dirname( __DIR__ ) . '/inc/products/product-provisioning.php';
require_once dirname( __DIR__ ) . '/inc/products/lifetime-membership-product.php';
require_once dirname( __DIR__ ) . '/inc/products/lifetime-membership.php';

final class StoreApiTest extends TestCase {
	private const MIXED = 'Your cart has items from another seller. Check out or empty it first.';

	private array $saved_globals;
	private array $isolation_keys;
	private array $saved_post;
	private array $saved_server;

	protected function setUp(): void {
		$this->saved_post   = $_POST;
		$this->saved_server = $_SERVER;
		$_POST              = array();
		unset( $_SERVER['REQUEST_METHOD'] );

		$cart = new class() {
			public $cart_context = 'store-api';
			public $items = array();
			public function get_cart() { return $this->items; }
		};
		$state = array(
			// Keep the real plugin registrations; only the REST sender is request-specific.
			'test_actions'             => $GLOBALS['test_actions'],
			'test_filters'             => array_diff_key( $GLOBALS['test_filters'], array( 'rest_pre_serve_request' => true ) ),
			'wp'                       => null,
			'wc'                       => (object) array( 'cart' => $cart ),
			'store_api_sites'           => array(),
			'test_wc_notices'           => array(),
			'test_product_skus'         => array(),
			'test_options'              => array(),
			'test_site_options'         => array(),
			'test_post_meta'            => array(),
			'test_transients'           => array(),
			'test_orders'               => array(),
			'test_owner_callback'      => null,
			'test_owner_calls'          => array(),
			'test_stripe_status_calls'  => array(),
			'test_stripe_status'        => array( 'success' => false ),
			'test_session_create_fail' => false,
			'stripe_session_ids'       => array(),
			'stripe_sessions_created'  => array(),
			'ticket_session_request'   => array(),
		);
		$this->isolation_keys = array_keys( $state );
		$this->saved_globals  = array_intersect_key( $GLOBALS, $state );
		foreach ( $state as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
	}

	protected function tearDown(): void {
		foreach ( $this->isolation_keys as $key ) {
			if ( array_key_exists( $key, $this->saved_globals ) ) {
				$GLOBALS[ $key ] = $this->saved_globals[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
		$_POST   = $this->saved_post;
		$_SERVER = $this->saved_server;
	}

	private function cors( string $route, string $origin, string $method ): array {
		$old_actions = $GLOBALS['test_actions'];
		$old_filters = $GLOBALS['test_filters'];
		try {
			$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => $route ) );
			$_SERVER['REQUEST_METHOD'] = $method;
			add_action( 'rest_api_init', static function () {
				add_filter( 'rest_pre_serve_request', 'rest_send_cors_headers', 10, 4 );
			}, 10 );
			add_action( 'rest_api_init', array( StoreApi::container()->get( Authentication::class ), 'init' ), 11 );
			do_action( 'rest_api_init' );
			$callbacks = array_column( $GLOBALS['test_filters']['rest_pre_serve_request'], 'callback' );
			if ( ! str_starts_with( $route, '/wc/store/' ) ) {
				$this->assertSame( array( 'rest_send_cors_headers' ), $callbacks );
				return array();
			}
			$this->assertSame( array( 'extrachill_shop_send_store_api_cors' ), $callbacks );
			$this->assertContains( 'Cart-Token', apply_filters( 'rest_allowed_cors_headers', array() ) );
			$this->assertContains( 'Cart-Token', apply_filters( 'rest_exposed_cors_headers', array() ) );

			$request = new class( $route, $origin ) {
				public function __construct( private string $route, private string $origin ) {}
				public function get_route() { return $this->route; }
				public function get_header( $header ) {
					return array( 'Origin' => $this->origin, 'Access-Control-Request-Method' => 'POST', 'Cart-Token' => 'token' )[ $header ] ?? null;
				}
			};
			$response = new class() {
				public function get_headers() { return array( 'Vary' => 'Accept-Encoding' ); }
			};
			$server = new class() {
				public $headers = array();
				public function send_header( $key, $value ) { $this->headers[ $key ] = $value; }
			};
			$this->assertSame( 'OPTIONS' === $method, apply_filters( 'rest_pre_serve_request', false, $response, $request, $server ) );
			return $server->headers;
		} finally {
			$GLOBALS['test_actions'] = $old_actions;
			$GLOBALS['test_filters'] = $old_filters;
		}
	}

	public function test_cors_only_allows_current_network_domains_on_store_routes(): void {
		$GLOBALS['store_api_sites'] = array( 'extrachill.link' => array( 4 ), 'new-network-domain.example' => array( 5 ) );
		$headers = $this->cors( '/wc/store/v1/cart/add-item', 'https://extrachill.link', 'OPTIONS' );
		$this->assertSame( 'https://extrachill.link', $headers['Access-Control-Allow-Origin'] );
		$this->assertSame( 'true', $headers['Access-Control-Allow-Credentials'] );
		$this->assertStringContainsString( 'POST', $headers['Access-Control-Allow-Methods'] );
		$this->assertSame( 'https://new-network-domain.example', $this->cors( '/wc/store/v1/cart', 'https://new-network-domain.example', 'GET' )['Access-Control-Allow-Origin'] );

		foreach ( array( 'https://foreign.example', 'https://extrachill.link.foreign.example', 'http://extrachill.link', 'https://extrachill.link:8443' ) as $origin ) {
			foreach ( array( 'GET', 'OPTIONS' ) as $method ) {
				$this->assertSame( array( 'Vary' => 'Accept-Encoding, Origin' ), $this->cors( '/wc/store/v1/cart', $origin, $method ) );
			}
		}
		$this->assertSame( array(), $this->cors( '/wp/v2/posts', 'https://extrachill.link', 'GET' ) );
	}

	public function test_store_api_add_item_uses_variation_parent_seller(): void {
		extrachill_shop_set_product_seller( 10, array( 'type' => 'venue', 'id' => 9911 ) );
		$cart = WC()->cart;
		$cart->items = array( array( 'product_id' => 10 ) );
		$product = new class() {
			public $parent = 10;
			public function get_parent_id() { return $this->parent; }
			public function get_id() { return 55; }
		};
		do_action( 'woocommerce_store_api_validate_add_to_cart', $product, array() );
		$product->parent = 11; // Platform product; cannot share a seller cart.
		// WooCommerce calls the classic filter first. Defer to the API action
		// for its structured error, but keep the classic notice otherwise.
		$this->assertTrue( apply_filters( 'woocommerce_add_to_cart_validation', true, 11, 1 ) );
		$cart->cart_context = 'shortcode';
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, 11, 1 ) );
		$this->assertSame( array( self::MIXED ), $GLOBALS['test_wc_notices']['error'] );
		$cart->cart_context = 'store-api';
		try {
			do_action( 'woocommerce_store_api_validate_add_to_cart', $product, array() );
			$this->fail( 'Mixed seller addition was not rejected.' );
		} catch ( RouteException $error ) {
			$this->assertSame( 400, $error->getCode() );
			$this->assertSame( 'mixed_sellers', $error->getErrorCode() );
			$this->assertSame( self::MIXED, $error->getMessage() );
		}
	}

	public function test_store_api_checkout_cart_validation_reports_mixed_sellers(): void {
		extrachill_shop_set_product_seller( 10, array( 'type' => 'venue', 'id' => 9911 ) );
		$cart = WC()->cart;
		$cart->items = array( array( 'product_id' => 10 ), array( 'product_id' => 11 ) );
		$errors = new WP_Error();
		do_action( 'woocommerce_store_api_cart_errors', $errors, $cart );
		$this->assertSame( 'mixed_sellers', $errors->get_error_code() );
		$this->assertSame( self::MIXED, $errors->get_error_message() );
	}

	public function test_store_api_membership_recipient_is_validated_and_saved(): void {
		$GLOBALS['test_product_skus'] = array( 41 => 'ec-lifetime-membership' );
		$_POST['community_username'] = 'classic-form-value'; // Must not override Store API data.
		foreach ( array( '' => 'Please enter a valid Community Username for the Lifetime Membership.', 'unknown' => 'That Community Username does not exist.', ' buyer ' => null ) as $username => $message ) {
			$data = apply_filters( 'woocommerce_store_api_add_to_cart_data', array( 'id' => 41, 'cart_item_data' => array() ), array( 'extensions' => array( 'extrachill-shop' => array( 'community_username' => $username ) ) ) );
			// CartController prepares item data before running legacy validation.
			$item_data = apply_filters( 'woocommerce_add_cart_item_data', $data['cart_item_data'], 41, 0, 1 );
			$this->assertSame( null === $message, apply_filters( 'woocommerce_add_to_cart_validation', true, 41, 1, 0, array(), $item_data ) );
			if ( $message ) {
				$this->assertSame( $message, array_pop( $GLOBALS['test_wc_notices']['error'] ) );
			}
		}
		$item = new class() {
			public $meta = array();
			public function add_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
		};
		do_action( 'woocommerce_checkout_create_order_line_item', $item, 'key', $item_data, new MerchCheckoutOrder() );
		$this->assertSame( 'buyer', $item->meta['community_username'] );
	}

	public function test_store_api_merch_payment_result_redirects_to_stripe(): void {
		$order = new MerchCheckoutOrder();
		$GLOBALS['test_orders'] = array( $order->get_id() => $order );
		$GLOBALS['test_owner_callback'] = static fn() => array( 'type' => 'venue', 'id' => 9911, 'name' => 'Venue' );
		$seller = array( 'type' => 'venue', 'id' => 9911 );
		extrachill_shop_set_product_seller( 10, $seller );
		extrachill_shop_set_seller_stripe_account_record( $seller, array( 'account_id' => 'acct_merch', 'status' => 'active', 'status_synced_at' => '2026-11-01T00:00:00+00:00' ) );

		$registry = new BlocksPaymentMethodTestRegistry();
		do_action( 'woocommerce_blocks_payment_method_type_registration', $registry );
		$method = $registry->registered['extrachill_stripe_checkout'];
		$method->initialize();
		$this->assertTrue( $method->is_active() );
		$gateways = apply_filters( 'woocommerce_payment_gateways', array() );
		$gateway = new $gateways[0]();
		$this->assertSame( $method->get_name(), $gateway->id );

		// WooCommerce StoreApi\Legacy maps the selected gateway's result and
		// redirect to PaymentResult; CheckoutSchema serializes it as payment_result.
		$result = $gateway->process_payment( $order->get_id() );
		$response = array( 'payment_result' => array( 'payment_status' => $result['result'], 'redirect_url' => $result['redirect'] ) );
		$this->assertSame( 'success', $response['payment_result']['payment_status'] );
		$this->assertSame( 'https://checkout.stripe.com/test', $response['payment_result']['redirect_url'] );
		$this->assertCount( 1, $GLOBALS['stripe_sessions_created'] );
		list( $data, $options ) = $GLOBALS['ticket_session_request'];
		$this->assertSame( 'acct_merch', $options['stripe_account'] );
		$this->assertSame( 700, $data['payment_intent_data']['application_fee_amount'] );
		$this->assertSame( 500, $order->get_meta( '_extrachill_shipping_hold_minor' ) );
		$this->assertSame( $order->get_checkout_order_received_url(), $data['success_url'] );
		$this->assertSame( wc_get_cart_url(), $data['cancel_url'] );
	}
}

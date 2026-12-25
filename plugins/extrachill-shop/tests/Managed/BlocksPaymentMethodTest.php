<?php
/**
 * Block checkout payment method registration for the Stripe Checkout gateway.
 *
 * @package ExtraChillShop
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class BlocksPaymentMethodTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const SETTINGS = 'woocommerce_extrachill_stripe_checkout_settings';
	private const HANDLE   = 'extrachill-shop-blocks-stripe-checkout';

	public function set_up(): void {
		$this->set_up_shop();
		delete_option( self::SETTINGS );
		wp_deregister_script( self::HANDLE );
		WC()->payment_gateways(); // Loads the gateway classes.
	}

	/** The method as WooCommerce Blocks registers it. */
	private function registered_method(): ExtraChill_Merch_Blocks_Payment_Method {
		$registry = new PaymentMethodRegistry();
		do_action( 'woocommerce_blocks_payment_method_type_registration', $registry );
		$method = $registry->get_registered( 'extrachill_stripe_checkout' );
		$this->assertInstanceOf( ExtraChill_Merch_Blocks_Payment_Method::class, $method );
		$method->initialize();
		return $method;
	}

	public function test_registration_hook_is_wired(): void {
		$this->assertNotFalse( has_action( 'woocommerce_blocks_payment_method_type_registration', 'extrachill_shop_register_merch_blocks_payment_method' ) );
	}

	public function test_registers_method_matching_gateway_id(): void {
		$method = $this->registered_method();
		$this->assertInstanceOf( AbstractPaymentMethodType::class, $method );
		$this->assertSame( ExtraChill_Merch_Gateway::ID, $method->get_name() );
		$this->assertSame( ( new ExtraChill_Merch_Gateway() )->id, $method->get_name() );
		$this->assertArrayHasKey( $method->get_name(), WC()->payment_gateways()->payment_gateways() );
	}

	public function test_active_by_default_when_settings_never_saved(): void {
		$this->assertTrue( $this->registered_method()->is_active() );
		$this->assertSame( 'yes', ( new ExtraChill_Merch_Gateway() )->enabled );
	}

	public function test_respects_enabled_setting(): void {
		update_option( self::SETTINGS, array( 'enabled' => 'no' ) );
		$this->assertFalse( $this->registered_method()->is_active() );
		$this->assertSame( 'no', ( new ExtraChill_Merch_Gateway() )->enabled );

		update_option( self::SETTINGS, array( 'enabled' => 'yes' ) );
		$this->assertTrue( $this->registered_method()->is_active() );
		$this->assertSame( 'yes', ( new ExtraChill_Merch_Gateway() )->enabled );
	}

	public function test_script_registered_with_blocks_dependencies_and_shipped_asset(): void {
		$this->assertSame( array( self::HANDLE ), $this->registered_method()->get_payment_method_script_handles() );
		$script = wp_scripts()->registered[ self::HANDLE ];
		foreach ( array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ) as $dep ) {
			$this->assertContains( $dep, $script->deps );
		}
		$this->assertStringEndsWith( 'assets/js/blocks-stripe-checkout.js', $script->src );

		$js = file_get_contents( EXTRACHILL_SHOP_PLUGIN_DIR . 'assets/js/blocks-stripe-checkout.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin source.
		$this->assertStringContainsString( "name: 'extrachill_stripe_checkout'", $js );
		$this->assertStringContainsString( 'registerPaymentMethod', $js );
		$rules = array_map( 'trim', file( EXTRACHILL_SHOP_PLUGIN_DIR . '.buildignore', FILE_IGNORE_NEW_LINES ) );
		foreach ( array( 'assets', 'assets/', '/assets', '/assets/', 'assets/js', 'assets/js/', '/assets/js/' ) as $exclusion ) {
			$this->assertNotContains( $exclusion, $rules );
		}
	}

	public function test_payment_method_data_uses_gateway_settings(): void {
		$data = $this->registered_method()->get_payment_method_data();
		$this->assertSame( 'Pay securely', $data['title'] );
		$this->assertSame( "You'll be redirected to our secure checkout to pay.", $data['description'] );

		update_option(
			self::SETTINGS,
			array(
				'enabled'     => 'yes',
				'title'       => 'Card (Stripe)',
				'description' => 'Custom copy',
			)
		);
		$data = $this->registered_method()->get_payment_method_data();
		$this->assertSame( 'Card (Stripe)', $data['title'] );
		$this->assertSame( 'Custom copy', $data['description'] );
	}
}

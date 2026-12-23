<?php
/**
 * US shipping zone provisioning: first run creates, re-runs are no-ops.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class ShippingZoneProvisioningTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	/** Start as a shop that has never been provisioned. */
	public function set_up(): void {
		$this->set_up_shop();
		foreach ( array_keys( WC_Shipping_Zones::get_zones() ) as $zone_id ) {
			WC_Shipping_Zones::delete_zone( $zone_id );
		}
		delete_option( EXTRACHILL_SHOP_SHIPPING_ZONE_VERSION_OPTION );
	}

	/** The only zone, read again from the database. */
	private function zone(): WC_Shipping_Zone {
		$zones = WC_Shipping_Zones::get_zones();
		$this->assertCount( 1, $zones );
		return WC_Shipping_Zones::get_zone( array_key_first( $zones ) );
	}

	/** Whether each method is enabled in the only zone, by method ID. */
	private function methods(): array {
		return array_map( static fn( $method ) => $method->enabled, array_column( $this->zone()->get_shipping_methods(), null, 'id' ) );
	}

	public function test_first_run_creates_us_zone_with_enabled_artist_shipping(): void {
		extrachill_shop_maybe_provision_shipping_zone();

		$zone = $this->zone();
		$this->assertSame( 'United States', $zone->get_zone_name() );
		$this->assertEquals( array( (object) array( 'code' => 'US', 'type' => 'country' ) ), $zone->get_zone_locations() );
		$this->assertSame( array( 'extrachill_artist_shipping' => 'yes' ), $this->methods() );
		$this->assertCount( 1, $zone->get_shipping_methods() );
		$this->assertSame( '1', get_option( EXTRACHILL_SHOP_SHIPPING_ZONE_VERSION_OPTION ) );
	}

	public function test_second_run_is_a_no_op(): void {
		extrachill_shop_maybe_provision_shipping_zone();
		$zone  = $this->zone();
		$saves = did_action( 'woocommerce_after_shipping_zone_object_save' );
		$adds  = did_action( 'woocommerce_shipping_zone_method_added' );

		extrachill_shop_maybe_provision_shipping_zone();

		$this->assertSame( $saves, did_action( 'woocommerce_after_shipping_zone_object_save' ) );
		$this->assertSame( $adds, did_action( 'woocommerce_shipping_zone_method_added' ) );
		$this->assertSame( $zone->get_id(), $this->zone()->get_id() );
		$this->assertCount( 1, $this->zone()->get_shipping_methods() );
	}

	public function test_ensure_is_idempotent_even_without_version_guard(): void {
		$toggles = did_action( 'woocommerce_shipping_zone_method_status_toggled' );
		$first   = extrachill_shop_ensure_shipping_zone();
		$this->assertTrue( $first['zone_created'] );
		$this->assertTrue( $first['method_added'] );

		$second = extrachill_shop_ensure_shipping_zone();
		$this->assertFalse( $second['zone_created'] );
		$this->assertFalse( $second['method_added'] );
		$this->assertFalse( $second['method_enabled'] );
		$this->assertSame( $first['zone_id'], $second['zone_id'] );
		$this->assertSame( $first['instance_id'], $second['instance_id'] );
		$this->assertCount( 1, $this->zone()->get_shipping_methods() );
		$this->assertSame( $toggles, did_action( 'woocommerce_shipping_zone_method_status_toggled' ), 'An enabled method is left alone.' );
	}

	public function test_adopts_existing_us_zone_and_reenables_disabled_method(): void {
		global $wpdb;
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Domestic' );
		$zone->add_location( 'US', 'country' );
		$zone->save();
		$zone->add_shipping_method( 'flat_rate' );
		$instance_id = $zone->add_shipping_method( 'extrachill_artist_shipping' );
		// WooCommerce's own toggle writes this row; it has no API.
		$wpdb->update( $wpdb->prefix . 'woocommerce_shipping_zone_methods', array( 'is_enabled' => 0 ), array( 'instance_id' => $instance_id ) );
		$this->assertSame( array( 'flat_rate' => 'yes', 'extrachill_artist_shipping' => 'no' ), $this->methods() );
		$toggles = did_action( 'woocommerce_shipping_zone_method_status_toggled' );

		$result = extrachill_shop_ensure_shipping_zone();

		$this->assertFalse( $result['zone_created'] );
		$this->assertFalse( $result['method_added'] );
		$this->assertTrue( $result['method_enabled'] );
		$this->assertSame( $instance_id, $result['instance_id'] );
		$this->assertSame( $zone->get_id(), $result['zone_id'] );
		$this->assertSame( 'Domestic', $this->zone()->get_zone_name() );
		$this->assertSame( array( 'flat_rate' => 'yes', 'extrachill_artist_shipping' => 'yes' ), $this->methods() );
		$this->assertSame( $toggles + 1, did_action( 'woocommerce_shipping_zone_method_status_toggled' ) );
	}

	public function test_failed_method_attach_does_not_mark_provisioned(): void {
		add_filter(
			'woocommerce_shipping_methods',
			static function ( array $methods ): array {
				unset( $methods['extrachill_artist_shipping'] );
				return $methods;
			},
			PHP_INT_MAX
		);
		extrachill_shop_maybe_provision_shipping_zone();
		$this->assertCount( 0, $this->zone()->get_shipping_methods() );
		$this->assertFalse( get_option( EXTRACHILL_SHOP_SHIPPING_ZONE_VERSION_OPTION ) );
	}
}

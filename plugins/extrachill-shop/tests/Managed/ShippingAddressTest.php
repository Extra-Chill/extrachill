<?php
/**
 * Seller-owned shipping addresses.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class ShippingAddressTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	private const ADDRESS = array(
		'name'    => 'Seller',
		'street1' => '123 Main',
		'street2' => '',
		'city'    => 'Charleston',
		'state'   => 'SC',
		'zip'     => '29401',
		'country' => 'US',
	);

	/** One seller of each type, owned by the signed-in owner. */
	private function sellers(): array {
		$artist   = $this->create_artist( 'The Band', $this->owner );
		$promoter = $this->create_promoter( 'Real South' );
		$this->add_member( $promoter, $this->owner );
		wp_set_current_user( $this->owner );
		return array( $artist, $this->seller, $promoter );
	}

	private function run_ability( string $name, array $input ) {
		return wp_get_ability( 'extrachill/shop-' . $name )->execute( $input );
	}

	public function test_get_and_update_for_every_seller_type(): void {
		foreach ( $this->sellers() as $seller ) {
			$input = array_merge( array( 'seller' => $seller ), self::ADDRESS );
			$this->assertTrue( $this->run_ability( 'update-shipping-address', $input )['success'] );
			$this->assertTrue( $this->run_ability( 'update-shipping-address', $input )['success'], 'Saving the same address again succeeds.' );
			$result = $this->run_ability( 'get-shipping-address', array( 'seller' => $seller ) );
			$this->assertSame( $seller, $result['seller'] );
			$this->assertSame( self::ADDRESS, $result['address'] );
			$this->assertTrue( $result['is_set'] );
			if ( 'artist' === $seller['type'] ) {
				$this->assertSame( '', ec_with_blog( EC_BLOG_ID_ARTIST, static fn() => get_post_meta( $seller['id'], '_shipping_address', true ) ), 'The profile holds no address.' );
			}
		}
		$this->assertSame( 'missing_seller', extrachill_shop_ability_get_shipping_address( array( 'artist_id' => 24 ) )->get_error_code() );
	}

	public function test_ship_from_reads_only_the_shop_record(): void {
		$seller = $this->create_artist( 'The Band' );
		// Artist-era profile meta is no longer read or migrated (#1401).
		ec_with_blog( EC_BLOG_ID_ARTIST, static fn() => update_post_meta( $seller['id'], '_shipping_address', self::ADDRESS ) );
		$switches = did_action( 'switch_blog' );
		$this->assertFalse( extrachill_shop_get_seller_shipping_address( $seller ) );
		$this->assertSame( $switches, did_action( 'switch_blog' ), 'No other site is read.' );
		$this->assertFalse( get_option( 'extrachill_shop_shipping_seller_artist:' . $seller['id'], false ) );
		$updated = array_merge( self::ADDRESS, array( 'name' => 'New address' ) );
		extrachill_shop_set_seller_shipping_address( $seller, $updated );
		$this->assertSame( $updated, extrachill_shop_get_seller_shipping_address( $seller ) );
	}

	public function test_abilities_refuse_unauthorized_seller(): void {
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' ); // Core's notice for a refused ability.
		wp_set_current_user( self::factory()->user->create() );
		$inputs = array(
			'get-shipping-address'    => array(),
			'update-shipping-address' => self::ADDRESS,
			'create-shipping-label'   => array( 'order_id' => 123 ),
		);
		foreach ( $inputs as $name => $input ) {
			$ability = wp_get_ability( 'extrachill/shop-' . $name );
			$error   = $ability->check_permissions( array( 'seller' => $this->seller ) + $input );
			$this->assertSame( 'cannot_manage_seller', $error->get_error_code(), $name );
			$this->assertWPError( $ability->execute( array( 'seller' => $this->seller ) + $input ) );
		}
		$this->assertFalse( extrachill_shop_get_seller_shipping_address( $this->seller ) );
	}

	public function test_update_requires_existing_address_shape(): void {
		wp_set_current_user( $this->owner );
		$result = $this->run_ability( 'update-shipping-address', array( 'seller' => $this->seller, 'name' => 'Only name' ) );
		$this->assertSame( 'invalid_address', $result->get_error_code() );
		$this->assertFalse( extrachill_shop_get_seller_shipping_address( $this->seller ) );
	}

	public function test_labels_use_shop_address_for_order_seller(): void {
		$shippo        = $this->connect_shippo();
		$shippo->label = array( 'status' => 'ERROR', 'messages' => array( array( 'text' => 'Captured shipment.' ) ) );
		foreach ( $this->sellers() as $index => $seller ) {
			// Each seller ships from its own street, so a mix-up shows.
			$address = array_merge( self::ADDRESS, array( 'street1' => ( 100 + $index ) . ' Main' ) );
			extrachill_shop_set_seller_shipping_address( $seller, $address );
			$this->connect_seller( $seller, 'acct_' . $seller['type'] );
			$order = $this->create_order( $this->create_product( $seller ) );
			$order->set_address( array( 'address_1' => '456 Destination', 'country' => 'US' ), 'shipping' );
			$order->save();
			$order = $this->pay( $order, 'pi_' . $seller['type'] );

			$result = $this->run_ability( 'create-shipping-label', array( 'order_id' => $order->get_id(), 'seller' => $seller ) );

			$this->assertSame( 'shippo_label_failed', $result->get_error_code() );
			$this->assertSame( 'Captured shipment.', $result->get_error_message() );
			$shipments = $shippo->sent( 'shipments' );
			$this->assertCount( $index + 1, $shipments );
			$this->assertSame( $address, $shipments[ $index ]['address_from'] );
			$this->assertSame( '456 Destination', $shipments[ $index ]['address_to']['street1'] );
			$this->assertSame( 'processing', $this->reload( $order )->get_status(), 'A failed label ships nothing.' );
		}
		$this->assertSame( array( 'ShippoToken shippo_test_shop' ), array_values( array_unique( array_column( $shippo->calls, 'authorization' ) ) ) );
	}
}

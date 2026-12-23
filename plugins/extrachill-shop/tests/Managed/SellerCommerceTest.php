<?php
/**
 * Typed sellers in product ownership, authorization, and checkout.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class SellerCommerceTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	public function test_seller_input_requires_a_typed_seller(): void {
		$venue = array( 'type' => 'venue', 'id' => 1524 );
		$this->assertSame( 'missing_seller', extrachill_shop_seller_from_input( array( 'artist_id' => 9 ) )->get_error_code() );
		$this->assertSame( $venue, extrachill_shop_seller_from_input( array( 'seller' => $venue ) ) );
		$this->assertSame( 'missing_seller', extrachill_shop_seller_from_input( array() )->get_error_code() );
		$this->assertSame( 'invalid_seller', extrachill_shop_seller_from_input( array( 'seller' => array( 'type' => 'label', 'id' => 1 ) ) )->get_error_code() );
	}

	public function test_venue_and_promoter_authority_comes_from_events_owner(): void {
		$hosts = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args ) use ( &$hosts ) {
				$hosts[] = $args['headers']['Host'] ?? '';
				return $pre;
			},
			0,
			2
		);

		// The user owns the venue's finances, and nothing of the promoter's.
		$promoter = $this->create_promoter( 'Real South' );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->seller ) );
		$this->assertSame( 'cannot_manage_seller', extrachill_shop_can_manage_seller( $this->owner, $promoter )->get_error_code() );
		$this->assertWPError( extrachill_shop_can_manage_seller( $this->owner, array( 'type' => 'venue', 'id' => 4040 ) ) );

		$this->assertSame( array_fill( 0, 3, 'events.extrachill.com' ), $hosts );
		$this->assertSame( array( $this->owner, $this->owner, $this->owner ), array_column( $this->requests_to( 'get-commerce-seller' ), 'user' ) );

		// The promoter's own finance owner is allowed.
		$promoter_owner = self::factory()->user->create();
		$this->add_member( $promoter, $promoter_owner );
		$this->assertTrue( extrachill_shop_can_manage_seller( $promoter_owner, $promoter ) );
	}

	/** Seller meta stored on a product. */
	private function seller_meta( int $product ): array {
		return array_filter( array_map( static fn( $values ) => $values[0], get_post_meta( $product ) ), static fn( $key ) => str_starts_with( $key, '_extrachill_shop_seller' ), ARRAY_FILTER_USE_KEY );
	}

	public function test_product_seller_storage_is_one_typed_pair_for_every_seller(): void {
		$product = $this->create_product( null )->get_id();
		$artist  = array( 'type' => 'artist', 'id' => 9 );
		$venue   = array( 'type' => 'venue', 'id' => 1524 );

		$this->assertTrue( extrachill_shop_set_product_seller( $product, $artist ) );
		$this->assertSame( array( '_extrachill_shop_seller_type' => 'artist', '_extrachill_shop_seller_id' => '9' ), $this->seller_meta( $product ) );
		$this->assertSame( $artist, extrachill_shop_get_product_seller( $product ) );

		$this->assertTrue( extrachill_shop_set_product_seller( $product, $venue ) );
		$this->assertSame( array( '_extrachill_shop_seller_type' => 'venue', '_extrachill_shop_seller_id' => '1524' ), $this->seller_meta( $product ) );
		$this->assertSame( $venue, extrachill_shop_get_product_seller( $product ) );

		$this->assertFalse( extrachill_shop_set_product_seller( $product, array( 'type' => 'venue', 'id' => '1524' ) ) );
		$platform = $this->create_product( null )->get_id();
		$this->assertFalse( extrachill_shop_get_product_seller( $platform ) );

		extrachill_shop_clear_product_seller( $product );
		$this->assertFalse( extrachill_shop_get_product_seller( $product ) );
		$this->assertSame( array(), $this->seller_meta( $product ) );
		// The retired artist-only key is not a seller.
		update_post_meta( $platform, '_artist_profile_id', 9 );
		$this->assertFalse( extrachill_shop_get_product_seller( $platform ) );
	}

	public function test_checkout_refuses_mixed_sellers_including_platform(): void {
		$artist   = $this->create_artist( 'The Band' );
		$product  = fn( ?array $seller ): int => $this->create_product( $seller )->get_id();
		$first    = $product( $artist );
		$second   = $product( $artist );
		$venue    = $product( $this->seller );
		$platform = $product( null );

		$this->assertSame( $artist, extrachill_shop_single_seller( array( $first, $second ) ) );
		$this->assertSame( 'mixed_sellers', extrachill_shop_single_seller( array( $first, $venue ) )->get_error_code() );
		$this->assertSame( 'mixed_sellers', extrachill_shop_single_seller( array( $first, $platform ) )->get_error_code() );
		$this->assertSame( 'mixed_sellers', extrachill_shop_single_seller( array( $platform, $first ) )->get_error_code() );
		$this->assertNull( extrachill_shop_single_seller( array( $platform, $product( null ) ) ) );
	}
}

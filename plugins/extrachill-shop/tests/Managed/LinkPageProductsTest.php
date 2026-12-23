<?php
/**
 * Link Page `products` feed source: only the owning artist's purchasable products.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class LinkPageProductsTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private const ABILITY = 'extrachill-shop/link-page-products';

	private array $artist;

	public function set_up(): void {
		$this->set_up_shop();
		$this->artist = $this->create_artist( 'The Band', $this->owner );
	}

	/** The artist's Link Page owner reference. */
	private function reference(): string {
		return 'post:' . EC_BLOG_ID_ARTIST . ':artist_profile:' . $this->artist['id'];
	}

	/** Create a product; later days are newer. */
	private function product( string $name, int $day, ?array $seller = null, array $props = array() ): WC_Product {
		return $this->create_product( $seller ?? $this->artist, '25', array_merge( array( 'name' => $name, 'date_created' => sprintf( '2026-05-%02dT00:00:00+00:00', $day ) ), $props ) );
	}

	/** What another site reads. */
	private function items( array $input ): array {
		$result = wp_get_ability( self::ABILITY )->execute( $input );
		$this->assertNotWPError( $result );
		return $result['items'];
	}

	public function test_registers_a_public_readonly_ability_for_other_sites(): void {
		$ability = wp_get_ability( self::ABILITY );
		$this->assertSame( 'extrachill-shop', $ability->get_category() );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		$schema = $ability->get_input_schema();
		$this->assertSame( array( 'owner_reference' ), $schema['required'] );
		$this->assertFalse( $schema['additionalProperties'], 'The seller is never taken from the input.' );

		wp_set_current_user( 0 );
		$this->assertTrue( $ability->check_permissions( array( 'owner_reference' => $this->reference() ) ) );
		$this->assertWPError( $ability->execute( array( 'owner_reference' => $this->reference(), 'seller' => $this->artist ) ) );

		// Link Pages registers the source, and reads it through its own callback.
		$this->assertSame( 'ec_link_page_products_feed_items', ec_link_page_section_source_registry()->get( 'products' )['feed_items'] );
	}

	public function test_ability_returns_no_items_for_non_artist_owners(): void {
		$this->product( 'Tee', 1 );
		$this->assertCount( 1, $this->items( array( 'owner_reference' => $this->reference() ) ) );
		$this->assertSame( array(), $this->items( array( 'owner_reference' => 'post:13:page:5' ) ) );
		$this->assertSame( array( 'items' => array() ), extrachill_shop_link_page_products_ability( array() ) );
	}

	public function test_returns_only_the_owners_purchasable_products(): void {
		$image = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $image, '_wp_attached_file', '2026/05/tee.jpg' );
		wp_update_attachment_metadata( $image, array(
			'width'  => 900,
			'height' => 900,
			'file'   => '2026/05/tee.jpg',
			'sizes'  => array(
				'thumbnail' => array(
					'file'      => 'tee-150x150.jpg',
					'width'     => 150,
					'height'    => 150,
					'mime-type' => 'image/jpeg',
				),
			),
		) );

		$tee = $this->product( 'Tee', 9, null, array( 'image_id' => $image ) );
		$this->product( 'Other artist', 8, $this->create_artist( 'Other Band' ) );
		$this->product( 'Venue with the same id', 7, array( 'type' => 'venue', 'id' => $this->artist['id'] ) );
		$this->product( 'Awaiting approval', 6, null, array( 'status' => 'pending' ) );
		$this->product( 'No price', 5, null, array( 'regular_price' => '' ) );
		$this->product( 'Hidden', 4, null, array( 'catalog_visibility' => 'hidden' ) );
		$this->product( 'Sale', 3, null, array( 'sale_price' => '20' ) );
		$this->product( 'Sold out', 2, null, array( 'stock_status' => 'outofstock' ) );

		$this->assertSame( $this->artist, extrachill_shop_link_page_owner_seller( $this->reference() ) );
		$items = $this->items( array( 'owner_reference' => $this->reference() ) );

		$this->assertSame( array( 'Tee', 'Sale', 'Sold out' ), array_column( $items, 'title' ) );
		$this->assertSame( get_permalink( $tee->get_id() ), $items[0]['url'] );
		$this->assertSame( wp_get_upload_dir()['baseurl'] . '/2026/05/tee-150x150.jpg', $items[0]['image'] );
		$this->assertSame( '$25.00', $items[0]['price'] );
		$this->assertSame( '', $items[0]['regular_price'] );
		$this->assertTrue( $items[0]['in_stock'] );
		$this->assertSame( '$20.00', $items[1]['price'] );
		$this->assertSame( '$25.00', $items[1]['regular_price'] );
		$this->assertFalse( $items[2]['in_stock'] );
		$this->assertSame( '2026-05-09T00:00:00+00:00', $items[0]['date'] );
	}

	public function test_non_artist_owners_get_no_products(): void {
		$this->product( 'Tee', 1 );
		$id = $this->artist['id'];
		foreach ( array( 'post:5:artist_profile:' . $id, 'post:4:page:' . $id, 'term:4:artist_profile:' . $id, 'garbage', '' ) as $reference ) {
			$this->assertNull( extrachill_shop_link_page_owner_seller( $reference ) );
			$this->assertSame( array(), extrachill_shop_link_page_products_feed_items( array( 'owner_reference' => $reference ), array(), 10 ) );
		}
	}

	public function test_limit_caps_items(): void {
		foreach ( array( 1, 2, 3 ) as $day ) {
			$this->product( 'Tee ' . $day, $day );
		}
		$this->assertCount( 2, $this->items( array( 'owner_reference' => $this->reference(), 'limit' => 2 ) ) );
	}
}

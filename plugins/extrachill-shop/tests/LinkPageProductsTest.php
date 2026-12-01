<?php
// phpcs:disable -- Test doubles and WordPress/WooCommerce stubs.
/** Link Page `products` feed source: only the owning artist's purchasable products. */
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/inc/core/artist-taxonomy.php';
require_once dirname( __DIR__ ) . '/inc/core/link-page-products.php';

if ( ! function_exists( 'ec_parse_link_page_owner_reference' ) ) {
	function ec_parse_link_page_owner_reference( $reference ) {
		if ( ! is_string( $reference ) || 1 !== preg_match( '/^(post|term):([1-9][0-9]*):([a-z0-9_-]+):([1-9][0-9]*)$/', $reference, $m ) ) {
			return new WP_Error( 'invalid_link_page_owner_reference', 'Malformed.' );
		}
		return array( 'kind' => $m[1], 'blog_id' => (int) $m[2], 'subtype' => $m[3], 'object_id' => (int) $m[4], 'reference' => $reference );
	}
}
if ( ! function_exists( 'ec_register_link_page_section_source' ) ) {
	function ec_register_link_page_section_source( $id, $args ) {
		$GLOBALS['test_link_page_sources'][ $id ] = $args;
		return true;
	}
}
if ( ! function_exists( 'get_posts' ) ) {
	// Same contract as the ShopOperatorAbilitiesTest double: products matching the typed seller meta query.
	function get_posts( $args ) {
		$type = $args['meta_query'][0]['value'] ?? null;
		$id   = $args['meta_query'][1]['value'] ?? null;
		return array_keys( array_filter(
			$GLOBALS['test_post_meta'] ?? array(),
			static fn( $meta ) => $type === ( $meta['_extrachill_shop_seller_type'] ?? null ) && (int) $id === (int) ( $meta['_extrachill_shop_seller_id'] ?? 0 )
		) );
	}
}
if ( ! function_exists( 'wc_price' ) ) {
	function wc_price( $amount ) {
		return '<span class="woocommerce-Price-amount amount"><bdi><span class="woocommerce-Price-currencySymbol">&#36;</span>' . number_format( (float) $amount, 2 ) . '</bdi></span>';
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text );
	}
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	function wp_get_attachment_image_url( $id, $size ) {
		return 'https://shop.test/img-' . $id . '-' . $size . '.jpg';
	}
}

final class Link_Page_Products_Test_Product {
	public $status = 'publish';
	public $visible = true;
	public $purchasable = true;
	public $in_stock = true;
	public $price = '25';
	public $regular = '25';
	public $sale = false;
	public $image = 0;

	public function __construct( public int $id, public string $name ) {}
	public function get_status() { return $this->status; }
	public function is_visible() { return $this->visible; }
	public function is_purchasable() { return $this->purchasable; }
	public function is_in_stock() { return $this->in_stock; }
	public function get_price() { return $this->price; }
	public function get_regular_price() { return $this->regular; }
	public function is_on_sale() { return $this->sale; }
	public function get_image_id() { return $this->image; }
	public function get_name() { return $this->name; }
	public function get_permalink() { return 'https://shop.test/product/' . $this->id . '/'; }
	public function get_date_created() { return new DateTimeImmutable( '2026-05-0' . ( $this->id % 9 + 1 ) . 'T00:00:00+00:00' ); }
}

final class LinkPageProductsTest extends TestCase {
	private const OWNER = 'post:4:artist_profile:12114';

	protected function setUp(): void {
		$GLOBALS['test_products']       = array();
		$GLOBALS['test_post_meta']      = array();
	}

	private function product( int $id, int $seller_id, string $type = 'artist' ): Link_Page_Products_Test_Product {
		$product                         = new Link_Page_Products_Test_Product( $id, 'Product ' . $id );
		$GLOBALS['test_products'][ $id ] = $product;
		$GLOBALS['test_post_meta'][ $id ] = array(
			'_extrachill_shop_seller_type' => $type,
			'_extrachill_shop_seller_id'   => $seller_id,
		);
		return $product;
	}

	public function test_registers_a_public_readonly_ability_for_other_sites(): void {
		unset( $GLOBALS['test_abilities']['extrachill-shop/link-page-products'] );
		extrachill_shop_register_link_page_products_ability();
		$args = $GLOBALS['test_abilities']['extrachill-shop/link-page-products'];
		$this->assertSame( 'extrachill-shop', $args['category'] );
		$this->assertSame( '__return_true', $args['permission_callback'] );
		$this->assertTrue( $args['meta']['show_in_rest'] );
		$this->assertTrue( $args['meta']['annotations']['readonly'] );
		$this->assertSame( array( 'owner_reference' ), $args['input_schema']['required'] );
		$this->assertFalse( $args['input_schema']['additionalProperties'], 'The seller is never taken from the input.' );
		$this->assertArrayNotHasKey( 'products', $GLOBALS['test_link_page_sources'] ?? array(), 'Link Pages registers the source.' );
	}

	public function test_ability_returns_no_items_for_non_artist_owners(): void {
		$this->product( 101, 12114 );
		$this->assertSame( array( 'items' => array() ), extrachill_shop_link_page_products_ability( array( 'owner_reference' => 'post:13:page:5' ) ) );
		$this->assertSame( array( 'items' => array() ), extrachill_shop_link_page_products_ability( array() ) );
	}

	public function test_returns_only_the_owners_purchasable_products(): void {
		$this->product( 101, 12114 )->image = 55;
		$this->product( 102, 999 );                       // Another artist.
		$this->product( 103, 12114, 'venue' );            // A venue with the same id.
		$this->product( 104, 12114 )->status      = 'pending'; // Awaiting approval.
		$this->product( 105, 12114 )->purchasable = false;
		$this->product( 106, 12114 )->visible     = false;
		$sale          = $this->product( 107, 12114 );
		$sale->price   = '20';
		$sale->sale    = true;
		$sold_out      = $this->product( 108, 12114 );
		$sold_out->in_stock = false;

		$seller = extrachill_shop_link_page_owner_seller( self::OWNER );
		$this->assertSame( array( 'type' => 'artist', 'id' => 12114 ), $seller );
		$items = extrachill_shop_link_page_products_query( $seller, 10, array( $this, 'load' ) );

		$this->assertSame( array( 'Product 101', 'Product 107', 'Product 108' ), array_column( $items, 'title' ) );
		$this->assertSame( 'https://shop.test/product/101/', $items[0]['url'] );
		$this->assertSame( 'https://shop.test/img-55-thumbnail.jpg', $items[0]['image'] );
		$this->assertSame( '$25.00', $items[0]['price'] );
		$this->assertSame( '', $items[0]['regular_price'] );
		$this->assertTrue( $items[0]['in_stock'] );
		$this->assertSame( '$20.00', $items[1]['price'] );
		$this->assertSame( '$25.00', $items[1]['regular_price'] );
		$this->assertFalse( $items[2]['in_stock'] );
		$this->assertSame( '2026-05-03T00:00:00+00:00', $items[0]['date'] );
	}

	public function test_non_artist_owners_get_no_products(): void {
		$this->product( 101, 12114 );
		foreach ( array( 'post:5:artist_profile:12114', 'post:4:page:12114', 'term:4:artist_profile:12114', 'garbage', '' ) as $reference ) {
			$this->assertNull( extrachill_shop_link_page_owner_seller( $reference ) );
			$this->assertSame( array(), extrachill_shop_link_page_products_feed_items( array( 'owner_reference' => $reference ), array(), 10 ) );
		}
	}

	public function test_limit_caps_items(): void {
		foreach ( array( 101, 102, 103 ) as $id ) {
			$this->product( $id, 12114 );
		}
		$this->assertCount( 2, extrachill_shop_link_page_products_query( extrachill_shop_link_page_owner_seller( self::OWNER ), 2, array( $this, 'load' ) ) );
	}

	public function load( $id ) {
		return $GLOBALS['test_products'][ $id ] ?? false;
	}
}

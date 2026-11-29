<?php
// phpcs:disable -- Test doubles and WordPress/WooCommerce stubs.
/** Merch section source for Link Pages (#1952): owner → seller, write-time product snapshots, freshness hooks. */
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/inc/core/artist-product-meta.php';
require_once dirname( __DIR__ ) . '/inc/core/artist-taxonomy.php';
require_once dirname( __DIR__ ) . '/inc/core/legal-documents.php';
require_once dirname( __DIR__ ) . '/inc/core/link-page-merch.php';

// Stubs shared with other suites mirror their definitions exactly so load order never matters.
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args ) {
		$GLOBALS['operator_post_queries'][] = $args;
		$type = $args['meta_query'][0]['value'] ?? null;
		$id   = $args['meta_query'][1]['value'] ?? null;
		return array_keys( array_filter(
			$GLOBALS['test_post_meta'] ?? array(),
			static fn( $meta ) => $type === ( $meta['_extrachill_shop_seller_type'] ?? null ) && (int) $id === (int) ( $meta['_extrachill_shop_seller_id'] ?? 0 )
		) );
	}
}
if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( $post_id ) {
		return isset( $GLOBALS['test_posts'][ $post_id ] ) ? $GLOBALS['test_posts'][ $post_id ]->post_status : false;
	}
}
if ( ! function_exists( 'get_post_thumbnail_id' ) ) {
	function get_post_thumbnail_id( $post_id ) {
		return $GLOBALS['test_thumbnails'][ $post_id ] ?? 0;
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post_id ) {
		return 'https://shop.extrachill.com/product/p-' . $post_id . '/';
	}
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
		return 'https://shop.extrachill.com/img/' . $id . '-' . $size . '.jpg';
	}
}
if ( ! function_exists( 'wp_get_object_terms' ) ) {
	function wp_get_object_terms( $id, $taxonomy, $args = array() ) {
		return $GLOBALS['test_product_types'][ $id ] ?? array( 'simple' );
	}
}
if ( ! function_exists( 'get_children' ) ) {
	function get_children( $args ) {
		return $GLOBALS['test_children'][ $args['post_parent'] ] ?? array();
	}
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		return 'pa_size' === $taxonomy ? (object) array( 'name' => strtoupper( $value ) ) : false;
	}
}
if ( ! function_exists( 'get_rest_url' ) ) {
	function get_rest_url( $blog_id = null, $path = '' ) {
		return 'https://shop.extrachill.com/wp-json/' . $path;
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
}
if ( ! function_exists( 'ec_parse_link_page_owner_reference' ) ) {
	function ec_parse_link_page_owner_reference( $reference ) {
		if ( 1 !== preg_match( '/^(post|term):(\d+):([a-z_]+):(\d+)$/', (string) $reference, $m ) ) {
			return new WP_Error( 'invalid_link_page_owner_reference', 'Invalid.' );
		}
		return array( 'kind' => $m[1], 'blog_id' => (int) $m[2], 'subtype' => $m[3], 'object_id' => (int) $m[4], 'reference' => $reference );
	}
}
if ( ! function_exists( 'ec_format_link_page_owner_reference' ) ) {
	function ec_format_link_page_owner_reference( $owner ) {
		return sprintf( '%s:%d:%s:%d', $owner['kind'], $owner['blog_id'], $owner['subtype'], $owner['object_id'] );
	}
}
if ( ! function_exists( 'ec_register_link_page_section_source' ) ) {
	function ec_register_link_page_section_source( $id, $args ) {
		$GLOBALS['test_link_page_sources'][ $id ] = $args;
		return true;
	}
}
if ( ! function_exists( 'ec_refresh_link_page_sections_for_source' ) ) {
	function ec_refresh_link_page_sections_for_source( $source_id, $owner_reference = null ) {
		$GLOBALS['test_link_page_refreshes'][] = array( $source_id, $owner_reference );
		return array( 'processed' => 1, 'refreshed' => 1, 'errors' => array() );
	}
}

final class LinkPageMerchTest extends TestCase {
	private const ARTIST_PAGE = 'post:4:artist_profile:12';

	private $saved_actions;

	protected function tearDown(): void {
		$GLOBALS['test_actions'] = $this->saved_actions;
	}

	protected function setUp(): void {
		// Other suites read hooks their files registered at load; restore them after each test.
		$this->saved_actions = $GLOBALS['test_actions'] ?? array();
		$GLOBALS['test_post_meta']          = array();
		$GLOBALS['test_posts']              = array();
		$GLOBALS['test_post_types']         = array();
		$GLOBALS['test_thumbnails']         = array();
		$GLOBALS['test_product_types']      = array();
		$GLOBALS['test_children']           = array();
		$GLOBALS['test_link_page_refreshes'] = array();
		$GLOBALS['test_link_page_sources']  = array();
		$GLOBALS['test_actions']            = array();
		$GLOBALS['test_user_id']            = 50;
		$GLOBALS['test_admins']             = array();
		$GLOBALS['test_feature_denied']     = array();
		$GLOBALS['test_artist_members']     = array();
		$queue = &extrachill_shop_link_page_merch_refresh_queue();
		$queue = array();
		extrachill_shop_reset_seller_permission_cache();
	}

	private function product( int $id, array $meta, string $status = 'publish', string $title = 'Tour Tee' ): void {
		$GLOBALS['test_posts'][ $id ]      = (object) array( 'ID' => $id, 'post_title' => $title, 'post_type' => 'product', 'post_status' => $status );
		$GLOBALS['test_post_types'][ $id ] = 'product';
		$GLOBALS['test_post_meta'][ $id ]  = $meta + array( '_extrachill_shop_seller_type' => 'artist', '_extrachill_shop_seller_id' => 12, '_stock_status' => 'instock' );
	}

	private function variation( int $parent, int $id, string $size, string $price, string $stock = 'instock' ): void {
		$GLOBALS['test_children'][ $parent ][] = $id;
		$GLOBALS['test_posts'][ $id ]          = (object) array( 'ID' => $id, 'post_parent' => $parent, 'post_type' => 'product_variation', 'post_status' => 'publish' );
		$GLOBALS['test_post_types'][ $id ]     = 'product_variation';
		// Variation meta lives apart from test_post_meta so the seller query only sees products.
		$GLOBALS['test_post_meta'][ $id ] = array( '_price' => $price, '_stock_status' => $stock, 'attribute_pa_size' => $size );
	}

	public function test_owner_references_map_to_sellers_and_back(): void {
		$this->assertSame( array( 'type' => 'artist', 'id' => 12 ), extrachill_shop_link_page_owner_seller( self::ARTIST_PAGE ) );
		$this->assertSame( array( 'type' => 'venue', 'id' => 30 ), extrachill_shop_link_page_owner_seller( 'term:7:venue:30' ) );
		$this->assertSame( array( 'type' => 'promoter', 'id' => 31 ), extrachill_shop_link_page_owner_seller( 'term:7:promoter:31' ) );
		$this->assertSame( 'link_page_merch_owner_unsupported', extrachill_shop_link_page_owner_seller( 'post:4:profile:12' )->get_error_code() );
		$this->assertSame( 'link_page_merch_owner_unsupported', extrachill_shop_link_page_owner_seller( 'term:9:venue:30' )->get_error_code(), 'Only the Events blog owns venue pages.' );

		$this->assertSame( self::ARTIST_PAGE, extrachill_shop_link_page_seller_owner_reference( array( 'type' => 'artist', 'id' => 12 ) ) );
		$this->assertSame( 'term:7:promoter:31', extrachill_shop_link_page_seller_owner_reference( array( 'type' => 'promoter', 'id' => 31 ) ) );
	}

	public function test_registration_declares_the_source_with_resolve_and_add_gate(): void {
		extrachill_shop_register_link_page_merch_source();
		$source = $GLOBALS['test_link_page_sources']['shop_products'];
		$this->assertSame( 'Merch', $source['label'] );
		$this->assertSame( 'extrachill_shop_resolve_link_page_merch', $source['resolve'] );
		$this->assertSame( 'extrachill_shop_authorize_link_page_merch', $source['authorize_add'] );
		foreach ( array( 'save_post_product', 'trashed_post', 'before_delete_post', 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock_status' ) as $hook ) {
			$this->assertArrayHasKey( $hook, $GLOBALS['test_actions'], $hook );
		}
	}

	public function test_adding_requires_the_shop_rollout_gate_and_seller_access(): void {
		$context = array( 'owner_reference' => self::ARTIST_PAGE );
		$GLOBALS['test_artist_members'][50] = array( 12 );
		$this->assertTrue( extrachill_shop_authorize_link_page_merch( $context ) );

		extrachill_shop_reset_seller_permission_cache();
		$GLOBALS['test_feature_denied'] = array( 50 );
		$this->assertSame( 'shop_unavailable', extrachill_shop_authorize_link_page_merch( $context )->get_error_code() );
		$this->assertContains( array( 'shop', 50 ), $GLOBALS['test_feature_checks'] );

		$this->assertSame( 'link_page_merch_owner_unsupported', extrachill_shop_authorize_link_page_merch( array( 'owner_reference' => 'post:4:profile:1' ) )->get_error_code() );
	}

	public function test_resolve_snapshots_only_published_purchasable_seller_products(): void {
		$this->product( 501, array( '_price' => '25' ) );
		$GLOBALS['test_thumbnails'][501] = 900;
		$this->product( 502, array( '_price' => '20' ), 'draft', 'Draft Tee' );
		$this->product( 503, array( '_price' => '15', '_stock_status' => 'outofstock' ), 'publish', 'Sold Out' );
		$this->product( 504, array( '_price' => '' ), 'publish', 'No Price' );
		$this->product( 505, array( '_price' => '9', '_extrachill_shop_seller_id' => 99 ), 'publish', 'Other Artist' );
		$this->product( 99, array( '_price' => '5' ), 'publish', 'Priority Boost' );

		$this->product( 510, array(), 'publish', 'Hoodie' );
		$GLOBALS['test_product_types'][510] = array( 'variable' );
		$this->variation( 510, 511, 's', '40' );
		$this->variation( 510, 512, 'm', '45' );
		$this->variation( 510, 513, 'l', '45', 'outofstock' );

		$this->product( 520, array(), 'publish', 'All Gone' );
		$GLOBALS['test_product_types'][520] = array( 'variable' );
		$this->variation( 520, 521, 's', '40', 'outofstock' );

		$links = extrachill_shop_resolve_link_page_merch( array( 'owner_reference' => self::ARTIST_PAGE ) );
		$this->assertSame( array( 'Tour Tee', 'Hoodie' ), array_column( $links, 'link_text' ) );

		$this->assertSame( 'https://shop.extrachill.com/product/p-501/', $links[0]['link_url'] );
		$this->assertSame(
			array(
				'id'          => 501,
				'price'       => '$25.00',
				'image_url'   => 'https://shop.extrachill.com/img/900-thumbnail.jpg',
				'checkout_id' => 501,
				'options'     => array(),
				'store_api'   => 'https://shop.extrachill.com/wp-json/wc/store/v1',
				'payment'     => 'extrachill_stripe_checkout',
				'terms_url'   => extrachill_shop_legal_document( 'terms', 'url' ),
			),
			$links[0]['product']
		);
		$this->assertSame( 'From $40.00', $links[1]['product']['price'] );
		$this->assertSame( 0, $links[1]['product']['checkout_id'], 'Variable products check out by the chosen variation.' );
		$this->assertSame( array( array( 'id' => 511, 'label' => 'S' ), array( 'id' => 512, 'label' => 'M' ) ), $links[1]['product']['options'] );
	}

	public function test_resolve_refuses_unsupported_owners_so_the_last_snapshot_is_kept(): void {
		$this->assertInstanceOf( WP_Error::class, extrachill_shop_resolve_link_page_merch( array( 'owner_reference' => 'post:4:profile:12' ) ) );
	}

	public function test_product_changes_refresh_only_the_affected_owner_once(): void {
		$this->product( 501, array( '_price' => '25' ) );
		$this->product( 510, array( '_extrachill_shop_seller_type' => 'venue', '_extrachill_shop_seller_id' => 30 ), 'publish', 'Venue Hoodie' );
		$this->variation( 510, 511, 's', '40' );

		extrachill_shop_link_page_merch_product_changed( 501 );
		extrachill_shop_link_page_merch_product_changed( 501 );
		extrachill_shop_link_page_merch_product_changed( new class() { public function get_id() { return 511; } } );
		extrachill_shop_link_page_merch_product_changed( 777 ); // Not a product.

		$this->assertCount( 1, $GLOBALS['test_actions']['shutdown'] );
		$this->assertSame( array(), $GLOBALS['test_link_page_refreshes'], 'Refresh waits for shutdown.' );
		extrachill_shop_flush_link_page_merch_refresh();
		$this->assertSame(
			array( array( 'shop_products', self::ARTIST_PAGE ), array( 'shop_products', 'term:7:venue:30' ) ),
			$GLOBALS['test_link_page_refreshes']
		);
		$this->assertSame( array(), extrachill_shop_flush_link_page_merch_refresh(), 'The queue empties after a flush.' );
	}

	public function test_seller_reassignment_refreshes_every_merch_section(): void {
		$this->product( 501, array( '_price' => '25' ) );
		extrachill_shop_link_page_merch_product_changed( 501 );
		extrachill_shop_link_page_merch_meta_changed( 1, 501, '_extrachill_shop_seller_id' );
		extrachill_shop_link_page_merch_meta_changed( 2, 501, '_price' );
		extrachill_shop_flush_link_page_merch_refresh();
		$this->assertSame( array( array( 'shop_products', null ) ), $GLOBALS['test_link_page_refreshes'] );
	}
}

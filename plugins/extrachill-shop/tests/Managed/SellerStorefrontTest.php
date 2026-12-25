<?php
/**
 * Seller storefronts: `/<type>/<slug>/` paths, slug resolution, legacy `?seller=` redirects.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class SellerStorefrontTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	/** @var string The venue's slug. Storefronts remember slugs for the whole request, so each test has its own. */
	private string $slug;

	public function set_up(): void {
		$this->set_up_shop();
		$this->use_shop_domain();
		$this->seller = $this->create_venue( 'Lo-Fi Brewing ' . wp_unique_id() );
		$this->slug   = ec_with_blog( EC_BLOG_ID_EVENTS, fn() => get_term( $this->seller['id'] )->slug );
		$this->set_permalink_structure( '/%postname%/' );
		// go_to() starts a new WP object, which forgets the query vars that init registered.
		extrachill_shop_storefront_rewrite_rules();
		$registered = $GLOBALS['wp']->public_query_vars;
		add_filter( 'query_vars', static fn( $vars ) => array_unique( array_merge( $vars, $registered ) ) );
	}

	/** The venue's storefront. */
	private function storefront(): string {
		return 'https://shop.extrachill.com/venue/' . $this->slug . '/';
	}

	public function test_storefront_urls_are_type_and_slug_paths(): void {
		foreach ( array( 'artist' => 'extra-chill', 'venue' => 'lo-fi-brewing', 'promoter' => 'real-south' ) as $type => $slug ) {
			$this->assertSame( 'https://shop.extrachill.com/' . $type . '/' . $slug . '/', extrachill_shop_get_seller_store_url( array( 'type' => $type, 'id' => 7, 'slug' => $slug ) ) );
		}
		$this->assertSame( '', extrachill_shop_get_seller_store_url( array( 'type' => 'label', 'id' => 3, 'slug' => 'x' ) ) );
	}

	public function test_ticket_sales_live_on_each_sellers_events_screen(): void {
		$this->assertSame( 'https://events.extrachill.com/ticket-sales/?artist=9', extrachill_shop_seller_ticket_sales_url( array( 'type' => 'artist', 'id' => 9 ) ) );
		$this->assertSame( 'https://events.extrachill.com/venue-settings/?venue_id=1524#tab-tickets', extrachill_shop_seller_ticket_sales_url( array( 'type' => 'venue', 'id' => 1524 ) ) );
		$this->assertSame( 'https://events.extrachill.com/venue-settings/?identity=promoter:12', extrachill_shop_seller_ticket_sales_url( array( 'type' => 'promoter', 'id' => 12 ) ) );
		$this->assertSame( '', extrachill_shop_seller_ticket_sales_url( array( 'type' => 'label', 'id' => 3 ) ) );
		$this->assertSame( '', extrachill_shop_seller_ticket_sales_url( array( 'type' => 'artist', 'id' => 0 ) ) );
	}

	public function test_slug_is_filled_from_public_identity_when_missing(): void {
		$this->assertSame( $this->storefront(), extrachill_shop_get_seller_store_url( $this->seller ) );
		$this->assertSame( $this->slug, get_site_transient( 'ec_shop_public_seller_v2_venue_' . $this->seller['id'] )['slug'] );
		$this->assertSame( '', extrachill_shop_get_seller_store_url( array( 'type' => 'venue', 'id' => 9 ) ) );
	}

	public function test_storefront_path_resolves_venue_slug_through_events_and_caches(): void {
		$this->go_to( home_url( '/venue/' . $this->slug . '/' ) );
		$this->assertSame( 'venue', get_query_var( 'ec_shop_seller_type' ) );
		$this->assertFalse( is_404() );
		$this->assertSame( $this->seller, extrachill_shop_get_requested_storefront_seller() );
		$requests = $this->requests_to( 'get-commerce-seller' );
		$this->assertCount( 1, $requests );
		$this->assertSame( array( 'type' => 'venue', 'slug' => $this->slug ), $requests[0]['input'] );
		$this->assertSame( $this->seller, get_site_transient( 'ec_shop_seller_slug_venue_' . md5( $this->slug ) ) );

		$this->go_to( home_url( '/venue/' . $this->slug . '/page/3/' ) );
		$this->assertSame( 3, (int) get_query_var( 'paged' ) );
		$this->assertSame( $this->seller, extrachill_shop_get_requested_storefront_seller() );
		$this->assertCount( 1, $this->requests_to( 'get-commerce-seller' ) );
	}

	public function test_storefront_path_resolves_artist_profile_slug(): void {
		$artist = $this->create_artist( 'Extra Chill ' . wp_unique_id() );
		$slug   = ec_with_blog( EC_BLOG_ID_ARTIST, static fn() => get_post( $artist['id'] )->post_name );
		$this->assertSame( $artist, extrachill_shop_resolve_storefront_slug( 'artist', $slug ) );
		$this->assertSame( array(), $this->owner_requests );
	}

	public function test_unknown_slug_resolves_to_nothing_and_caches_the_miss(): void {
		$nobody = 'nobody-' . wp_unique_id();
		$this->assertNull( extrachill_shop_resolve_storefront_slug( 'promoter', $nobody ) );
		$this->assertSame( 'none', get_site_transient( 'ec_shop_seller_slug_promoter_' . md5( $nobody ) ) );
		$this->assertNull( extrachill_shop_resolve_storefront_slug( 'label', $this->slug ) );

		$this->go_to( home_url( '/promoter/' . $nobody . '/' ) );
		$level = ob_get_level();
		do_action( 'template_redirect' );
		while ( ob_get_level() > $level ) {
			ob_end_clean(); // Network buffers front-end pages to serve WebP images.
		}
		$this->assertTrue( is_404() );
	}

	public function test_legacy_seller_links_redirect_to_paths(): void {
		$key = 'venue:' . $this->seller['id'];
		$this->assertSame( $this->storefront(), extrachill_shop_storefront_legacy_redirect_url( array( 'seller' => $key, 'paged' => '3' ) ) );
		$this->assertSame( $this->storefront() . '?sort=price-asc', extrachill_shop_storefront_legacy_redirect_url( array( 'seller' => $key, 'sort' => 'price-asc' ) ) );
		$this->assertSame( home_url( '/?sort=random' ), extrachill_shop_storefront_legacy_redirect_url( array( 'seller' => '', 'sort' => 'random' ) ) );
		$this->assertSame( '', extrachill_shop_storefront_legacy_redirect_url( array( 'seller' => 'venue:999' ) ) );
		$this->assertSame( '', extrachill_shop_storefront_legacy_redirect_url( array( 'sort' => 'random' ) ) );
	}

	public function test_products_meta_query_is_the_same_typed_pair_for_every_seller(): void {
		foreach ( array( 'artist' => 12, 'venue' => 1524 ) as $type => $id ) {
			$seller  = array( 'type' => $type, 'id' => $id );
			$product = $this->create_product( $seller )->get_id();
			$this->create_product( array( 'type' => 'promoter', 'id' => $id ) );
			$query = extrachill_shop_seller_products_meta_query( $seller );
			$this->assertSame( array( '_extrachill_shop_seller_type', $type ), array( $query[0]['key'], $query[0]['value'] ) );
			$this->assertSame( array( '_extrachill_shop_seller_id', $id ), array( $query[1]['key'], $query[1]['value'] ) );
			$this->assertSame( array( $product ), get_posts( array( 'post_type' => 'product', 'fields' => 'ids', 'meta_query' => $query ) ) );
		}
	}

	public function test_public_identity_carries_slug_and_is_cached(): void {
		$public = array(
			'type' => 'venue',
			'id'   => $this->seller['id'],
			'name' => ec_with_blog( EC_BLOG_ID_EVENTS, fn() => get_term( $this->seller['id'] )->name ),
			'slug' => $this->slug,
			'url'  => 'https://events.extrachill.com/venue/' . $this->slug . '/',
		);
		$this->assertSame( $public, extrachill_shop_get_public_seller( $this->seller ) );
		$this->assertSame( $public, get_site_transient( 'ec_shop_public_seller_v2_venue_' . $this->seller['id'] ) );
		$this->assertCount( 1, $this->requests_to( 'get-commerce-seller' ) );
	}
}

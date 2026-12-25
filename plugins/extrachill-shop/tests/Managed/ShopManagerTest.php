<?php
/**
 * Seller shop manager: selection, page provisioning, and seller-scoped order updates.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class ShopManagerTest extends WP_UnitTestCase {
	use ShopCommerceFixtures;

	private const SELLERS = array(
		array( 'type' => 'artist', 'id' => 12, 'name' => 'The Band' ),
		array( 'type' => 'venue', 'id' => 1524, 'name' => 'Lo-Fi Brewing' ),
	);

	/** Only a seller's finance owner passes an ability's permission check. */
	private function assert_owner_only( WP_Ability $ability, array $input ): void {
		wp_set_current_user( $this->owner );
		$this->assertTrue( $ability->check_permissions( $input ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'cannot_manage_seller', $ability->check_permissions( $input )->get_error_code() );
		wp_set_current_user( 0 );
		$this->assertSame( 'rest_not_logged_in', $ability->check_permissions( $input )->get_error_code() );
	}

	public function test_explicit_seller_is_selected_and_never_falls_back(): void {
		$this->assertSame( self::SELLERS[1], extrachill_shop_resolve_manager_seller( self::SELLERS, 'venue:1524', 'artist:12' ) );
		$this->assertNull( extrachill_shop_resolve_manager_seller( self::SELLERS, 'venue:99', 'artist:12' ) );
		$this->assertNull( extrachill_shop_resolve_manager_seller( self::SELLERS, '', 'artist:12' ) );
	}

	public function test_without_explicit_seller_uses_recent_then_first(): void {
		$this->assertSame( self::SELLERS[1], extrachill_shop_resolve_manager_seller( self::SELLERS, null, 'venue:1524' ) );
		$this->assertSame( self::SELLERS[0], extrachill_shop_resolve_manager_seller( self::SELLERS, null, 'promoter:3' ) );
		$this->assertSame( self::SELLERS[0], extrachill_shop_resolve_manager_seller( self::SELLERS, null, '' ) );
		$this->assertNull( extrachill_shop_resolve_manager_seller( array(), null, '' ) );
	}

	public function test_manager_url_preselects_each_seller_type(): void {
		$this->use_shop_domain();
		$base = 'https://shop.extrachill.com/manage/';
		$this->assertSame( $base, extrachill_shop_get_shop_manager_url() );
		foreach ( array( 'artist' => 12, 'venue' => 1524, 'promoter' => 8 ) as $type => $id ) {
			$this->assertSame( $base . '?seller=' . $type . ':' . $id, extrachill_shop_get_shop_manager_url( array( 'type' => $type, 'id' => $id ) ) );
		}
		$this->assertSame( $base, extrachill_shop_get_shop_manager_url( array( 'type' => 'label', 'id' => 3 ) ) );
		$this->assertSame( $base, extrachill_shop_get_shop_manager_url( array( 'type' => 'venue', 'id' => 0 ) ) );
	}

	public function test_seller_keys_parse_strictly(): void {
		$this->assertSame( array( 'type' => 'promoter', 'id' => 8 ), extrachill_shop_parse_seller_key( 'promoter:8' ) );
		foreach ( array( 'shop:1', 'venue:0', 'venue:-2', 'venue:1x', 'venue', '', null, array() ) as $bad ) {
			$this->assertNull( extrachill_shop_parse_seller_key( $bad ) );
		}
	}

	/** Start as a shop without a manager page. */
	private function forget_manage_page(): void {
		delete_option( EXTRACHILL_SHOP_MANAGER_PAGE_OPTION );
		foreach ( $this->manage_pages() as $page ) {
			wp_delete_post( $page->ID, true );
		}
	}

	/** @return WP_Post[] Pages at or beside /manage. */
	private function manage_pages(): array {
		return array_values( array_filter( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1 ) ), static fn( $page ) => str_starts_with( $page->post_name, 'manage' ) ) );
	}

	public function test_manage_page_is_created_once(): void {
		$this->forget_manage_page();
		extrachill_shop_maybe_provision_manager_page();
		extrachill_shop_maybe_provision_manager_page();

		$pages = $this->manage_pages();
		$this->assertCount( 1, $pages );
		$this->assertSame( 'manage', $pages[0]->post_name );
		$this->assertSame( 'publish', $pages[0]->post_status );
		$this->assertSame( '<!-- wp:extrachill/shop-manager /-->', $pages[0]->post_content );
		$this->assertSame( $pages[0]->ID, (int) get_option( EXTRACHILL_SHOP_MANAGER_PAGE_OPTION ) );

		// A page an editor removes is not recreated.
		wp_delete_post( $pages[0]->ID, true );
		extrachill_shop_maybe_provision_manager_page();
		$this->assertSame( array(), $this->manage_pages() );
	}

	public function test_existing_manage_page_is_adopted_not_overwritten(): void {
		$this->forget_manage_page();
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'manage', 'post_content' => 'Ours' ) );

		extrachill_shop_maybe_provision_manager_page();

		$this->assertSame( array( $page ), wp_list_pluck( $this->manage_pages(), 'ID' ) );
		$this->assertSame( 'Ours', get_post( $page )->post_content );
		$this->assertSame( $page, (int) get_option( EXTRACHILL_SHOP_MANAGER_PAGE_OPTION ) );
	}

	public function test_select_seller_ability_is_owner_authorized_and_remembers_selection(): void {
		$ability = wp_get_ability( 'extrachill/shop-select-seller' );
		$input   = array( 'seller' => $this->seller );
		$this->assert_owner_only( $ability, $input );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );

		wp_set_current_user( $this->owner );
		$key = 'venue:' . $this->seller['id'];
		$this->assertSame( array( 'seller' => $key ), $ability->execute( $input ) );
		$this->assertSame( $key, get_user_meta( $this->owner, EXTRACHILL_SHOP_RECENT_SELLER_META, true ) );

		$text_id = array( 'seller' => array( 'type' => 'venue', 'id' => (string) $this->seller['id'] ) );
		$this->assertWPError( extrachill_shop_ability_select_seller( $text_id ) );
		// The Abilities API casts numeric strings to the schema's integer before the callback.
		$this->assertSame( array( 'seller' => $key ), $ability->execute( $text_id ) );
	}

	public function test_order_status_ability_accepts_typed_sellers(): void {
		$ability = wp_get_ability( 'extrachill/shop-update-order-status' );
		$schema  = $ability->get_input_schema();
		$this->assert_owner_only( $ability, array( 'id' => 90, 'seller' => $this->seller, 'status' => 'completed' ) );
		$this->assertArrayHasKey( 'seller', $schema['properties'] );
		$this->assertSame( array( 'id', 'seller', 'status' ), $schema['required'] );
	}

	public function test_order_membership_reads_the_canonical_seller_key(): void {
		$order = $this->create_order( $this->create_product( null ) );
		$order->update_meta_data( '_extrachill_seller', 'venue:1524' );
		$order->save();
		$order = $this->reload( $order );
		$this->assertTrue( extrachill_shop_order_has_seller( $order, array( 'type' => 'venue', 'id' => 1524 ) ) );
		$this->assertFalse( extrachill_shop_order_has_seller( $order, array( 'type' => 'promoter', 'id' => 1524 ) ) );
		$this->assertFalse( extrachill_shop_order_has_seller( $order, array( 'type' => 'venue', 'id' => 15 ) ) );

		$platform = $this->create_order( $this->create_product( null ) );
		$platform->update_meta_data( '_extrachill_seller', '' );
		$platform->save();
		$platform = $this->reload( $platform );
		$this->assertNull( extrachill_shop_get_order_seller( $platform ) );
		$this->assertFalse( extrachill_shop_order_has_seller( $platform, array( 'type' => 'artist', 'id' => 12 ) ) );
	}

	public function test_order_status_refuses_a_seller_not_on_the_order(): void {
		$artist = $this->create_artist( 'The Band' );
		$order  = $this->create_order( $this->create_product( null ) );
		$order->update_meta_data( '_extrachill_seller', 'artist:' . $artist['id'] );
		$order->set_status( 'processing' );
		$order->save();

		wp_set_current_user( $this->owner );
		$result = wp_get_ability( 'extrachill/shop-update-order-status' )->execute( array(
			'id'              => $order->get_id(),
			'seller'          => $this->seller,
			'status'          => 'completed',
			'tracking_number' => '1Z',
		) );

		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$order = $this->reload( $order );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_extrachill_shipment' ) );
	}
}

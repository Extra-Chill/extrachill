<?php
/**
 * Network-wide shop rollout gate for Link Page Merch sections (#1952).
 *
 * @package ExtraChill\Users
 */

/**
 * The Merch section follows the `shop` feature tier on every site.
 */
class Test_Link_Page_Merch_Permission extends WP_UnitTestCase {

	/**
	 * Reset the shop rollout option between tests.
	 */
	public function tear_down(): void {
		delete_site_option( 'ec_feature_tier_shop' );
		parent::tear_down();
	}

	/**
	 * Admin-tier shop hides and refuses the section for regular users only.
	 */
	public function test_merch_section_follows_the_shop_rollout_tier(): void {
		$member = self::factory()->user->create();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		update_site_option( 'ec_feature_tier_shop', 'admin' );

		wp_set_current_user( $member );
		$this->assertFalse( ec_can_add_link_page_merch_section() );
		$refused = ec_link_page_merch_section_can_add( true, 'shop_products' );
		$this->assertWPError( $refused );
		$this->assertSame( 'shop_unavailable', $refused->get_error_code() );
		$this->assertTrue( ec_link_page_merch_section_can_add( true, 'upcoming_events' ), 'Other sources are untouched.' );
		$this->assertSame( array( 'adapter' => 'x' ), ec_link_page_merch_editor_configuration( array( 'adapter' => 'x' ) ) );

		wp_set_current_user( $admin );
		$this->assertTrue( ec_link_page_merch_section_can_add( true, 'shop_products' ) );
		$configuration = ec_link_page_merch_editor_configuration( array( 'adapter' => 'x' ) );
		$this->assertSame( array( array( 'type' => 'shop_products', 'label' => 'Merch' ) ), $configuration['section_sources'] );
		$this->assertSame( $configuration, ec_link_page_merch_editor_configuration( $configuration ), 'The source is offered once.' );
	}

	/**
	 * A public shop tier lets any signed-in user add the section.
	 */
	public function test_public_shop_tier_allows_signed_in_users(): void {
		update_site_option( 'ec_feature_tier_shop', 'public' );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertTrue( ec_can_add_link_page_merch_section() );

		wp_set_current_user( 0 );
		$this->assertFalse( ec_can_add_link_page_merch_section() );
	}
}

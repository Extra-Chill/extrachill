<?php
/**
 * The seller permission primitive, on real users, teams and products.
 *
 * @package ExtraChillShop
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class SellerPermissionTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private array $artist;
	private array $other_artist;
	private array $promoter;

	/** @var int Artist member without finance access. */
	private int $bandmate;
	private int $outsider;
	private int $admin;

	/** The member (`$this->owner`) runs the finances of an artist, a venue and a promoter. */
	public function set_up(): void {
		$this->set_up_shop();
		$this->artist       = $this->create_artist( 'The Band', $this->owner );
		$this->other_artist = $this->create_artist( 'Another Band', self::factory()->user->create() );
		$this->promoter     = $this->create_promoter( 'Real South' );
		$this->add_member( $this->promoter, $this->owner );
		$this->bandmate = self::factory()->user->create();
		$this->add_member( $this->artist, $this->bandmate, false );
		$this->outsider = self::factory()->user->create();
		$this->admin    = $this->become_network_admin();
		wp_set_current_user( 0 );
	}

	private function assert_refused( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/** Requests that asked Events who runs a seller's finances. */
	private function finance_requests(): array {
		return $this->requests_to( 'get-commerce-seller' );
	}

	public function test_unstructured_owner_response_is_refused(): void {
		$this->owner_abilities['extrachill/get-commerce-seller'] = static fn() => '<html>Bad gateway</html>';
		$this->assert_refused( 'owner_runtime_invalid_response', extrachill_shop_can_manage_seller( $this->owner, $this->seller ) );
	}

	public function test_artist_member_allowed_and_outsider_denied(): void {
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->artist ) );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_can_manage_seller( $this->outsider, $this->artist ) );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_can_manage_seller( $this->owner, $this->other_artist ) );
		$this->assertSame( array(), $this->owner_requests, 'Artist membership is answered in-process.' );
	}

	public function test_artist_bandmate_without_finance_access_cannot_manage_the_artist_seller(): void {
		$this->assertTrue( ec_can_manage_artist( $this->bandmate, $this->artist['id'] ), 'The bandmate is a member.' );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_can_manage_seller( $this->bandmate, $this->artist ) );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->artist ), 'The finance-capable member keeps access.' );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->admin, $this->artist ) );
		// Payout status, the payout dashboard link, orders, refunds and ticket
		// sales totals all authorize through the seller input callback.
		wp_set_current_user( $this->bandmate );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_authorize_seller_input( array( 'seller' => $this->artist ) ) );
		wp_set_current_user( $this->owner );
		$this->assertTrue( extrachill_shop_authorize_seller_input( array( 'seller' => $this->artist ) ) );
	}

	public function test_venue_finance_authority_allowed_and_denied(): void {
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->seller ) );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_can_manage_seller( $this->outsider, $this->seller ) );
		$this->assertWPError( extrachill_shop_can_manage_seller( $this->owner, array( 'type' => 'venue', 'id' => 4040 ) ) );
		$this->assertSame( array( $this->owner, $this->outsider, $this->owner ), array_column( $this->finance_requests(), 'user' ), 'Events is asked as the user being checked.' );
	}

	public function test_promoter_finance_authority_allowed_and_denied(): void {
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->promoter ) );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_can_manage_seller( $this->outsider, $this->promoter ) );
	}

	public function test_owner_answer_for_a_different_seller_is_refused(): void {
		$this->owner_abilities['extrachill/get-commerce-seller'] = static fn(): array => array(
			'type'                => 'venue',
			'id'                  => 1,
			'can_manage_finances' => true,
		);
		$this->assert_refused( 'seller_not_found', extrachill_shop_can_manage_seller( $this->owner, $this->seller ) );
	}

	public function test_admin_manages_every_seller_without_owner_calls(): void {
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->admin, $this->artist ) );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->admin, array( 'type' => 'venue', 'id' => 4040 ) ) );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->admin, $this->promoter ) );
		$this->assertSame( array(), $this->owner_requests );
		// No profile has this ID, so the artist finance check would refuse it.
		$this->assertFalse( ec_can_manage_artist_finances( $this->admin, 4040 ) );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->admin, array( 'type' => 'artist', 'id' => 4040 ) ) );
	}

	public function test_feature_gate_is_enforced_for_members(): void {
		update_site_option( 'ec_feature_tier_shop', 'team' );
		foreach ( array( $this->artist, $this->seller, $this->promoter ) as $seller ) {
			$this->assert_refused( 'shop_unavailable', extrachill_shop_can_manage_seller( $this->owner, $seller ) );
		}
		$this->assertSame( array(), $this->owner_requests, 'Membership is not checked when the gate is closed.' );

		// The gate is per user: it stays open for an administrator, and opens for the member with the tier.
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->admin, $this->artist ) );
		update_site_option( 'ec_feature_tier_shop', 'public' );
		extrachill_shop_reset_seller_permission_cache();
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->artist ) );
	}

	public function test_logged_out_and_invalid_refs_are_refused(): void {
		$this->assert_refused( 'rest_not_logged_in', extrachill_shop_can_manage_seller( 0, $this->artist ) );
		$this->assert_refused( 'invalid_seller', extrachill_shop_can_manage_seller( $this->admin, array( 'type' => 'label', 'id' => 9 ) ) );
		$this->assertWPError( extrachill_shop_can_manage_seller( $this->admin, null ) );
	}

	public function test_results_are_cached_per_request(): void {
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->seller ) );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->seller ) );
		$this->assertCount( 1, $this->finance_requests() );

		// Losing finance access shows once the cache is reset: until then the artist is not asked again.
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->artist ) );
		$store = new TeamMembershipRepository();
		$row   = $store->get( 'artist', $this->artist['id'], $this->owner );
		$this->assertNotFalse( $store->update( 'artist', $this->artist['id'], $this->owner, (int) $row['version'], array( 'is_owner' => 0 ) ) );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->artist ) );

		extrachill_shop_reset_seller_permission_cache();
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_can_manage_seller( $this->owner, $this->artist ) );
		$this->assertTrue( extrachill_shop_can_manage_seller( $this->owner, $this->seller ) );
		$this->assertCount( 2, $this->finance_requests() );
	}

	public function test_seller_input_callback_uses_current_user(): void {
		wp_set_current_user( $this->owner );
		$this->assertTrue( extrachill_shop_authorize_seller_input( array( 'seller' => $this->seller ) ) );
		wp_set_current_user( $this->outsider );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_authorize_seller_input( array( 'seller' => $this->seller ) ) );
		$this->assert_refused( 'missing_seller', extrachill_shop_authorize_seller_input( array( 'artist_id' => 9 ) ) );
	}

	public function test_product_input_follows_the_products_seller(): void {
		$input = array( 'id' => $this->create_product( $this->seller )->get_id() );
		wp_set_current_user( $this->owner );
		$this->assertTrue( extrachill_shop_authorize_product_input( $input ) );
		wp_set_current_user( $this->outsider );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_authorize_product_input( $input ) );
		wp_set_current_user( $this->admin );
		$this->assertTrue( extrachill_shop_authorize_product_input( $input ) );
	}

	public function test_product_input_moving_to_another_seller_needs_both(): void {
		$product = $this->create_product( $this->artist )->get_id();
		wp_set_current_user( $this->owner );
		$this->assertTrue( extrachill_shop_authorize_product_input( array( 'id' => $product, 'seller' => $this->promoter ) ) );
		$this->assert_refused( 'cannot_manage_seller', extrachill_shop_authorize_product_input( array( 'id' => $product, 'seller' => $this->other_artist ) ) );
	}

	public function test_product_input_refuses_missing_and_platform_products(): void {
		wp_set_current_user( $this->admin );
		$deleted = $this->create_product( $this->seller )->get_id();
		wp_delete_post( $deleted, true );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assert_refused( 'product_not_found', extrachill_shop_authorize_product_input( array( 'id' => $deleted ) ) );
		$this->assert_refused( 'product_not_found', extrachill_shop_authorize_product_input( array( 'id' => $page ) ) );
		$this->assert_refused( 'product_has_no_seller', extrachill_shop_authorize_product_input( array( 'id' => $this->create_product( null )->get_id() ) ) );
	}

	/** @return array<string,array{0:string,1:string}> Every seller-scoped ability and what its input names. */
	public static function seller_abilities(): array {
		return array(
			'create product'         => array( 'shop-create-product', 'seller' ),
			'update product'         => array( 'shop-update-product', 'product' ),
			'delete product'         => array( 'shop-delete-product', 'product' ),
			'get product'            => array( 'shop-get-product', 'product' ),
			'upload product image'   => array( 'shop-upload-product-image', 'product' ),
			'delete product image'   => array( 'shop-delete-product-image', 'product' ),
			'list shipping labels'   => array( 'shop-list-shipping-labels', 'seller' ),
			'get shipping label'     => array( 'shop-get-shipping-label', 'seller' ),
			'refund order'           => array( 'shop-refund-order', 'seller' ),
			'stripe onboarding link' => array( 'shop-stripe-onboarding-link', 'seller' ),
			'stripe dashboard link'  => array( 'shop-stripe-dashboard-link', 'seller' ),
			'stripe status'          => array( 'shop-stripe-status', 'seller' ),
		);
	}

	/**
	 * Every seller-scoped Shop ability authorizes through the primitive.
	 *
	 * @dataProvider seller_abilities
	 */
	public function test_every_seller_ability_uses_the_primitive( string $name, string $names ): void {
		$ability = wp_get_ability( 'extrachill/' . $name );
		$this->assertNotNull( $ability );
		$this->assertArrayNotHasKey( 'artist_id', $ability->get_input_schema()['properties'] ?? array() );

		$product = $this->create_product( $this->seller )->get_id();
		$input   = 'product' === $names ? array( 'id' => $product ) : array( 'seller' => $this->seller );
		$this->owner_requests = array();
		wp_set_current_user( $this->owner );
		$this->assertTrue( $ability->check_permissions( $input ) );
		wp_set_current_user( $this->outsider );
		$this->assert_refused( 'cannot_manage_seller', $ability->check_permissions( $input ) );
		// Only the read-only status report may answer in-process instead of asking Events.
		$this->assertCount( 'shop-stripe-status' === $name ? 0 : 2, $this->finance_requests() );
		wp_set_current_user( $this->admin );
		$this->assertTrue( $ability->check_permissions( $input ) );
		wp_set_current_user( 0 );
		$this->assert_refused( 'rest_not_logged_in', $ability->check_permissions( $input ) );
	}

	/** Source-level guard: no Shop ability or API shop route keeps a private admin bypass. */
	public function test_no_inline_admin_bypasses_remain(): void {
		$abilities = glob( EXTRACHILL_SHOP_PLUGIN_DIR . 'inc/abilities/*.php' );
		$routes    = glob( WP_PLUGIN_DIR . '/extrachill-api/inc/routes/shop/*.php' );
		$this->assertNotEmpty( $abilities );
		$this->assertNotEmpty( $routes );
		foreach ( array_merge( $abilities, $routes ) as $file ) {
			$source = (string) file_get_contents( $file );
			$this->assertStringNotContainsString( "'manage_options'", $source, basename( $file ) );
			$this->assertDoesNotMatchRegularExpression( '/extrachill_api_shop_user_|extrachill_shop_current_user_can_manage_/', $source, basename( $file ) );
		}
	}
}

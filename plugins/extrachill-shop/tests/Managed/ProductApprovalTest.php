<?php
/**
 * Product approval setting: seller publish requests go to review, admins
 * publish directly, and both sides are emailed.
 *
 * @package ExtraChillShop
 */

use ExtraChillShop\Tests\Support\ShopCommerceFixtures;

require_once dirname( __DIR__ ) . '/Support/ShopCommerceFixtures.php';

final class ProductApprovalTest extends WP_UnitTestCase {
	use ShopCommerceFixtures {
		set_up as set_up_shop;
	}

	private int $admin;
	private int $product;
	private array $artist;

	public function set_up(): void {
		$this->set_up_shop();
		update_option( 'admin_email', 'admin@extrachill.com' );
		delete_option( 'extrachill_shop_require_approval' );
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->artist = $this->create_artist( 'The Band' );
		foreach ( array( 'drummer@example.com', 'singer@example.com' ) as $email ) {
			$this->add_member( $this->artist, self::factory()->user->create( array( 'user_email' => $email ) ) );
		}
		$this->connect_seller( $this->artist, 'acct_ready' );
		$this->product = $this->tee( 'draft' );
		$this->mail    = array();
		wp_set_current_user( get_user_by( 'email', 'singer@example.com' )->ID );
	}

	/** The artist's Tour Tee, with an image, in a status. */
	private function tee( string $status ): int {
		$product = $this->create_product( null, '10', array(
			'name'     => 'Tour Tee',
			'status'   => $status,
			'image_id' => self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) ),
		) )->get_id();
		$this->assertTrue( extrachill_shop_set_product_seller( $product, $this->artist ) );
		return $product;
	}

	private function admin_mail(): array {
		return array_values( array_filter( $this->mail, static fn( $mail ) => in_array( 'admin@extrachill.com', (array) $mail['to'], true ) ) );
	}

	/** Who was emailed, sorted. */
	private function recipients(): array {
		$to = array_merge( array(), ...array_map( static fn( $mail ) => (array) $mail['to'], $this->mail ) );
		sort( $to );
		return $to;
	}

	public function test_seller_publish_request_becomes_pending_when_approval_is_required(): void {
		$this->assertTrue( extrachill_shop_product_set_status( $this->product, 'publish' ) );
		$this->assertSame( 'pending', get_post_status( $this->product ) );
	}

	public function test_approval_is_required_by_default_and_by_yes(): void {
		$this->assertTrue( extrachill_shop_requires_product_approval() );
		update_option( 'extrachill_shop_require_approval', 'yes' );
		extrachill_shop_product_set_status( $this->product, 'publish' );
		$this->assertSame( 'pending', get_post_status( $this->product ) );
	}

	public function test_seller_publishes_directly_when_approval_is_off(): void {
		update_option( 'extrachill_shop_require_approval', 'no' );
		$this->assertTrue( extrachill_shop_product_set_status( $this->product, 'publish' ) );
		$this->assertSame( 'publish', get_post_status( $this->product ) );
		$this->assertSame( array(), $this->mail, 'Direct publishing is not an approval.' );
	}

	public function test_admin_publishes_directly(): void {
		wp_set_current_user( $this->admin );
		extrachill_shop_product_set_status( $this->product, 'publish' );
		$this->assertSame( 'publish', get_post_status( $this->product ) );
	}

	public function test_shop_manager_publishes_directly(): void {
		$manager = self::factory()->user->create();
		get_userdata( $manager )->add_cap( 'manage_woocommerce' );
		$this->assertFalse( user_can( $manager, 'manage_options' ) );
		wp_set_current_user( $manager );
		extrachill_shop_product_set_status( $this->product, 'publish' );
		$this->assertSame( 'publish', get_post_status( $this->product ) );
	}

	public function test_editing_a_published_product_keeps_it_published(): void {
		$product = $this->tee( 'publish' );
		$updates = did_action( 'post_updated' );
		$this->mail = array();
		$this->assertTrue( extrachill_shop_product_set_status( $product, 'publish' ) );
		$this->assertSame( 'publish', get_post_status( $product ) );
		$this->assertSame( $updates, did_action( 'post_updated' ), 'No status write for an unchanged status.' );
		$this->assertSame( array(), $this->mail );
	}

	public function test_seller_can_still_unpublish_to_draft(): void {
		$product = $this->tee( 'pending' );
		extrachill_shop_product_set_status( $product, 'draft' );
		$this->assertSame( 'draft', get_post_status( $product ) );
	}

	public function test_publish_validation_still_runs_before_review(): void {
		delete_post_thumbnail( $this->product );
		$result = extrachill_shop_product_set_status( $this->product, 'publish' );
		$this->assertSame( 'product_image_required', $result->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $this->product ) );
	}

	public function test_pending_requires_no_invented_status(): void {
		$this->assertSame( 'invalid_status', extrachill_shop_product_set_status( $this->product, 'pending' )->get_error_code() );
	}

	public function test_admin_is_emailed_when_a_product_enters_review(): void {
		extrachill_shop_product_set_status( $this->product, 'publish' );
		$mail = $this->admin_mail();
		$this->assertCount( 1, $mail );
		$this->assertSame( 'Product awaiting review: Tour Tee', $mail[0]['subject'] );
		$body = html_entity_decode( $mail[0]['message'] );
		$this->assertStringContainsString( admin_url( 'post.php?post=' . $this->product . '&action=edit' ), $body );
		$this->assertStringContainsString( 'The Band submitted "Tour Tee" to the shop.', $body );
		$this->assertCount( 1, $this->mail, 'Sellers are not emailed on submission.' );
	}

	public function test_seller_is_emailed_when_an_admin_approves(): void {
		extrachill_shop_product_set_status( $this->product, 'publish' );
		$this->mail = array();
		wp_set_current_user( $this->admin );
		wp_update_post( array( 'ID' => $this->product, 'post_status' => 'publish' ) );
		$this->assertSame( array( 'drummer@example.com', 'singer@example.com' ), $this->recipients() );
		$this->assertSame( 'Your product is live: Tour Tee', $this->mail[0]['subject'] );
		$this->assertStringContainsString( get_permalink( $this->product ), html_entity_decode( $this->mail[0]['message'] ) );
		$this->assertSame( array(), $this->admin_mail() );
	}

	public function test_platform_products_and_other_transitions_are_silent(): void {
		$move = static fn( int $id, string $status ) => wp_update_post( array( 'ID' => $id, 'post_status' => $status ) );

		// A platform product entering review.
		$move( $this->create_product( null, '10', array( 'status' => 'draft' ) )->get_id(), 'pending' );
		// A seller's product published without review.
		$move( $this->product, 'publish' );
		// A product that stays in review.
		$pending    = $this->tee( 'pending' );
		$this->mail = array();
		$move( $pending, 'pending' );
		// Something that is not a product, even with a seller on it.
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$this->assertTrue( extrachill_shop_set_product_seller( $page, $this->artist ) );
		$move( $page, 'pending' );
		$this->assertSame( 'pending', get_post_status( $page ) );

		$this->assertSame( array(), $this->mail );
	}
}

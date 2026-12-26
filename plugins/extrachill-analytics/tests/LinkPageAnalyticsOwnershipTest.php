<?php
/**
 * Link Page analytics authorization at the ability boundary.
 *
 * @package ExtraChill\Analytics
 */

final class LinkPageAnalyticsOwnershipTest extends WP_UnitTestCase {
	private $owner;
	private $page;
	private $reads;

	public function set_up(): void {
		parent::set_up();
		$this->owner = self::factory()->user->create();
		$this->reads = array();
		$this->page  = self::factory()->post->create( array( 'post_type' => ec_link_page_post_type() ) );
		$profile     = self::factory()->post->create( array( 'post_author' => $this->owner ) );
		$this->assertTrue( ec_assign_link_page_owner( $this->page, 'post:1:post:' . $profile ) );
		// The runtime keeps providers for the whole process, so register once.
		if ( true === ec_can_register_link_page_operation_provider( 'analytics-test', '__return_null' ) ) {
			ec_register_link_page_operation_provider( 'analytics-test', array( self::class, 'operation_provider' ) );
		}
		add_filter( 'extrachill_get_link_page_analytics', array( $this, 'provide_data' ), PHP_INT_MAX, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'extrachill_get_link_page_analytics', array( $this, 'provide_data' ), PHP_INT_MAX );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Authorize only the author of the owning post to read analytics. */
	public static function operation_provider( array $resolved ): array {
		return array(
			'authorize' => static fn( $target, $operation ) => 'read-analytics' === $operation && get_current_user_id() === (int) get_post_field( 'post_author', $resolved['owner']['object_id'] ),
			'read'      => '__return_empty_array',
			'save'      => '__return_empty_array',
		);
	}

	public function provide_data( $result, $link_page_id ): array {
		$this->reads[] = $link_page_id;
		return array( 'summary' => array( 'total_views' => 10 ) );
	}

	public function test_owner_can_read_the_requested_page(): void {
		wp_set_current_user( $this->owner );
		$ability = wp_get_ability( 'extrachill/get-link-page-analytics' );
		$this->assertTrue( $ability->check_permissions( array( 'link_page_id' => $this->page ) ) );
		$this->assertSame( array( 'summary' => array( 'total_views' => 10 ) ), $ability->execute( array( 'link_page_id' => $this->page ) ) );
		$this->assertSame( array( $this->page ), $this->reads );
	}

	public function test_other_owner_cannot_read_the_page(): void {
		wp_set_current_user( self::factory()->user->create() );
		$this->assert_read_denied();
	}

	public function test_signed_out_cannot_read_the_page(): void {
		wp_set_current_user( 0 );
		$this->assert_read_denied();
	}

	private function assert_read_denied(): void {
		$ability = wp_get_ability( 'extrachill/get-link-page-analytics' );
		$input   = array( 'link_page_id' => $this->page );
		$this->assertFalse( $ability->check_permissions( $input ) );
		$this->assertWPError( $ability->execute( $input ) );
		$this->assertSame( array(), $this->reads );
	}
}

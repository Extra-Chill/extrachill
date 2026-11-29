<?php
/**
 * Link Page analytics authorization at the ability boundary.
 *
 * @package ExtraChill\Analytics
 */

// The managed Analytics harness loads this plugin without the Link Pages runtime.
if ( ! function_exists( 'ec_prepare_link_page_operation' ) ) {
	function ec_prepare_link_page_operation( $target, $operation ) {
		$fixture = $GLOBALS['extrachill_test_analytics_owner'] ?? array();
		if ( ( $fixture['page'] ?? null ) === $target && 'read-analytics' === $operation && ( $fixture['user'] ?? null ) === get_current_user_id() ) {
			return array( 'resolved' => array( 'link_page_id' => $target ) );
		}
		return new WP_Error( 'link_page_operation_forbidden' );
	}
}

final class LinkPageAnalyticsOwnershipTest extends WP_UnitTestCase {
	private $owner;
	private $reads;

	public function set_up(): void {
		parent::set_up();
		$this->owner                                = self::factory()->user->create();
		$this->reads                                = array();
		$GLOBALS['extrachill_test_analytics_owner'] = array(
			'page' => 42,
			'user' => $this->owner,
		);
		add_filter( 'extrachill_get_link_page_analytics', array( $this, 'provide_data' ), PHP_INT_MAX, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'extrachill_get_link_page_analytics', array( $this, 'provide_data' ), PHP_INT_MAX );
		unset( $GLOBALS['extrachill_test_analytics_owner'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function provide_data( $result, $link_page_id ): array {
		$this->reads[] = $link_page_id;
		return array( 'summary' => array( 'total_views' => 10 ) );
	}

	public function test_owner_can_read_the_requested_page(): void {
		wp_set_current_user( $this->owner );
		$ability = wp_get_ability( 'extrachill/get-link-page-analytics' );
		$this->assertTrue( $ability->check_permissions( array( 'link_page_id' => 42 ) ) );
		$this->assertSame( array( 'summary' => array( 'total_views' => 10 ) ), $ability->execute( array( 'link_page_id' => 42 ) ) );
		$this->assertSame( array( 42 ), $this->reads );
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
		$input   = array( 'link_page_id' => 42 );
		$this->assertFalse( $ability->check_permissions( $input ) );
		$this->assertWPError( $ability->execute( $input ) );
		$this->assertSame( array(), $this->reads );
	}
}

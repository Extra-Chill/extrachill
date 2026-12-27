<?php
/**
 * Tests for the network menu behind the site title.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

/**
 * @group title-menu
 */
class TitleMenuTest extends WP_UnitTestCase {
	use NetworkSiteFixtures;

	protected static function network_site_keys(): array {
		return array( 'community', 'events' );
	}

	public function test_only_the_events_site_has_the_menu(): void {
		$this->assertSame( array(), apply_filters( 'extrachill_title_menu_items', array() ) );
		switch_to_blog( (int) ec_get_blog_id( 'community' ) );
		$this->assertSame( array(), apply_filters( 'extrachill_title_menu_items', array() ) );
	}

	public function test_the_events_site_lists_the_network_and_marks_itself(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$items = apply_filters( 'extrachill_title_menu_items', array() );

		$this->assertSame( array( 'Blog', 'Calendar', 'Community', 'Artists', 'Shop', 'News Wire', 'Newsletter', 'Docs' ), wp_list_pluck( $items, 'label' ) );
		$this->assertSame( ec_get_site_url( 'main' ) . '/blog', $items[0]['url'] );
		$this->assertSame( array( 'Calendar' ), array_values( wp_list_pluck( wp_list_filter( $items, array( 'current' => true ) ), 'label' ) ) );
		$this->assertCount( 8, array_unique( wp_list_pluck( $items, 'class' ) ), 'Every site has its own button color.' );
	}
}

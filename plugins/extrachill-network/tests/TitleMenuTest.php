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

	private const LABELS = array( 'Blog', 'Calendar', 'Community', 'Artists', 'Shop', 'News Wire', 'Newsletter', 'Docs' );

	/** Labels of the buttons marked as the current site. */
	private function current_labels(): array {
		$items = apply_filters( 'extrachill_title_menu_items', array() );
		return array_values( wp_list_pluck( wp_list_filter( $items, array( 'current' => true ) ), 'label' ) );
	}

	/**
	 * @dataProvider sites
	 */
	public function test_every_site_lists_the_network_and_marks_itself( string $site, string $label ): void {
		switch_to_blog( (int) ec_get_blog_id( $site ) );
		$items = apply_filters( 'extrachill_title_menu_items', array() );

		$this->assertSame( self::LABELS, wp_list_pluck( $items, 'label' ) );
		$this->assertSame( ec_get_site_url( 'main' ) . '/blog', $items[0]['url'] );
		$this->assertSame( array( $label ), $this->current_labels() );
		$this->assertCount( 8, array_unique( wp_list_pluck( $items, 'class' ) ), 'Every site has its own button color.' );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function sites(): array {
		return array(
			'events'    => array( 'events', 'Calendar' ),
			'community' => array( 'community', 'Community' ),
		);
	}

	public function test_the_main_site_marks_the_blog_only_inside_it(): void {
		$post = self::factory()->post->create();

		$this->go_to( home_url( '/' ) );
		$this->assertSame( self::LABELS, wp_list_pluck( apply_filters( 'extrachill_title_menu_items', array() ), 'label' ) );
		$this->assertSame( array(), $this->current_labels() );

		$this->go_to( get_permalink( $post ) );
		$this->assertSame( array( 'Blog' ), $this->current_labels() );
	}
}

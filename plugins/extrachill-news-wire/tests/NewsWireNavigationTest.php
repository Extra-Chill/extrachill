<?php
/**
 * News Wire pages name the wire once in the breadcrumb and have one back link.
 *
 * @package ExtraChillNewsWire
 */

class NewsWireNavigationTest extends WP_UnitTestCase {

	/** Blog ID before the test. */
	private $blog_id;

	public function set_up() {
		parent::set_up();
		require_once WP_PLUGIN_DIR . '/extrachill/inc/core/site-title.php';
		require_once WP_PLUGIN_DIR . '/extrachill/inc/footer/back-to-home-link.php';
		$this->blog_id = $GLOBALS['blog_id'];
	}

	public function tear_down() {
		$GLOBALS['blog_id'] = $this->blog_id;
		parent::tear_down();
	}

	/** Open a page, then act as the wire site, whose ID the navigation checks for. */
	private function open( string $url ): void {
		$this->go_to( $url );
		$GLOBALS['blog_id'] = EC_BLOG_ID_WIRE;
	}

	private function trail(): string {
		$root = apply_filters( 'extrachill_breadcrumbs_root', '' );
		ob_start();
		do_action( 'extrachill_breadcrumbs_after_root' );
		$after_root = ob_get_clean();
		return wp_strip_all_tags( $root . $after_root . ' > ' . apply_filters( 'extrachill_breadcrumbs_override_trail', '' ) );
	}

	/** The theme's back link as [ url, label ]. */
	private function back_link(): array {
		ob_start();
		extrachill_display_back_to_home_link();
		preg_match_all( '/<a href="([^"]+)"[^>]*>([^<]+)</', ob_get_clean(), $links, PREG_SET_ORDER );
		$this->assertCount( 1, $links );
		return array( untrailingslashit( $links[0][1] ), trim( $links[0][2] ) );
	}

	public function test_archive_names_the_wire_once_and_links_to_the_main_site(): void {
		self::factory()->term->create(
			array(
				'taxonomy' => 'festival',
				'name'     => 'Bonnaroo',
				'slug'     => 'bonnaroo',
			)
		);
		foreach ( array( array(), array( 'festival' => 'bonnaroo' ) ) as $filters ) {
			$this->open( add_query_arg( array( 'post_type' => 'news_wire' ) + $filters, home_url( '/' ) ) );
			$this->assertSame( 'Extra Chill > News Wire', $this->trail() );
			$this->assertSame( array( 'Extra Chill', 'News Wire' ), array_column( apply_filters( 'extrachill_seo_breadcrumb_items', array() ), 'name' ) );
			$this->assertSame( array( untrailingslashit( ec_get_site_url( 'main' ) ), '← Back to Extra Chill' ), $this->back_link() );
		}
	}

	public function test_festival_pages_and_stories_link_back_to_the_wire(): void {
		$term  = self::factory()->term->create(
			array(
				'taxonomy' => 'festival',
				'name'     => 'Bonnaroo',
			)
		);
		$story = self::factory()->post->create( array( 'post_type' => 'news_wire' ) );

		$this->open( get_term_link( $term, 'festival' ) );
		$this->assertSame( 'Extra Chill > News Wire > Bonnaroo', str_replace( ' › ', ' > ', $this->trail() ) );
		$this->assertSame( '← Back to News Wire', $this->back_link()[1] );

		$GLOBALS['blog_id'] = $this->blog_id;
		$this->open( get_permalink( $story ) );
		$this->assertSame( '← Back to News Wire', $this->back_link()[1] );
		$this->assertStringNotContainsString( 'Back to News Wire', (string) file_get_contents( EC_NEWS_WIRE_TEMPLATE_DIR . 'single-news_wire.php' ) );
	}
}

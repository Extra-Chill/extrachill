<?php
/**
 * The News Wire archive puts its filters in the theme's filter bar and keeps
 * them when nothing matches.
 *
 * @package ExtraChillNewsWire
 */

class NewsWireArchiveTemplateTest extends WP_UnitTestCase {

	/** Theme paths before the test. */
	private array $theme_paths;

	public function set_up() {
		parent::set_up();
		foreach ( array( 'site-title', 'templates/breadcrumbs', 'templates/no-results', 'templates/pagination' ) as $file ) {
			require_once WP_PLUGIN_DIR . '/extrachill/inc/core/' . $file . '.php';
		}
		foreach ( array( 'filter-bar', 'filter-bar-defaults' ) as $file ) {
			require_once WP_PLUGIN_DIR . '/extrachill/inc/components/' . $file . '.php';
		}
		// The test case removes hooks added while a test runs, and files load only once.
		add_filter( 'extrachill_filter_bar_items', 'extrachill_filter_bar_archive_items' );
		add_action( 'extrachill_archive_above_posts', 'extrachill_filter_bar' );

		$this->theme_paths              = array( $GLOBALS['wp_stylesheet_path'] ?? null, $GLOBALS['wp_template_path'] ?? null );
		$GLOBALS['wp_stylesheet_path'] = __DIR__ . '/fixtures/theme';
		$GLOBALS['wp_template_path']   = __DIR__ . '/fixtures/theme';

		$story = self::factory()->post->create(
			array(
				'post_type'  => 'news_wire',
				'post_title' => 'Lineup announced',
			)
		);
		$other = self::factory()->post->create( array( 'post_type' => 'news_wire' ) );
		wp_set_object_terms( $story, 'Coachella', 'festival' );
		wp_set_object_terms( $other, 'Ohio', 'location' );
	}

	public function tear_down() {
		list( $GLOBALS['wp_stylesheet_path'], $GLOBALS['wp_template_path'] ) = $this->theme_paths;
		parent::tear_down();
	}

	private function render_archive( array $filters ): string {
		$this->go_to( add_query_arg( array( 'post_type' => 'news_wire' ) + $filters, home_url( '/' ) ) );
		$this->assertTrue( is_post_type_archive( 'news_wire' ) );
		ob_start();
		try {
			require EC_NEWS_WIRE_TEMPLATE_DIR . 'archive-news_wire.php';
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** One bar, with the wire's two filters ahead of the theme's sort and search. */
	private function assert_filter_bar( string $html ): void {
		$this->assertStringContainsString( '<h1 class="page-title">News Wire</h1>', $html );
		$this->assertSame( 1, substr_count( $html, '<form ' ) );
		$this->assertStringContainsString( 'action="' . esc_url( get_post_type_archive_link( 'news_wire' ) ) . '" class="extrachill-filter-bar extrachill-filter-bar--grid"', $html );
		preg_match_all( '/<(?:select|input)[^>]* name="([^"]+)"/', $html, $names );
		$this->assertSame( array( 'festival', 'location', 'sort', 's' ), $names[1] );
		$this->assertSame( 2, substr_count( $html, 'class="filter-bar-picker"' ) );
	}

	private function reset_link(): string {
		return '<a class="filter-bar-reset" href="' . esc_url( get_post_type_archive_link( 'news_wire' ) ) . '">';
	}

	public function test_unfiltered_archive_has_one_bar_and_nothing_to_reset(): void {
		$html = $this->render_archive( array() );

		$this->assert_filter_bar( $html );
		$this->assertStringContainsString( '<option value="" selected>All Festivals</option>', $html );
		$this->assertStringContainsString( '<option value="" selected>All Locations</option>', $html );
		$this->assertStringNotContainsString( 'filter-bar-reset', $html );
	}

	public function test_filters_without_stories_keep_the_bar_and_say_so(): void {
		$html = $this->render_archive(
			array(
				'festival' => 'coachella',
				'location' => 'ohio',
			)
		);

		$this->assertSame( 0, $GLOBALS['wp_query']->post_count );
		$this->assert_filter_bar( $html );
		$this->assertStringContainsString( $this->reset_link(), $html );
		$this->assertStringContainsString( 'No stories match these filters.', $html );
		$this->assertStringContainsString( '<option value="coachella" selected>Coachella</option>', $html );
		$this->assertStringContainsString( '<option value="ohio" selected>Ohio</option>', $html );
		$this->assertStringNotContainsString( 'id="news-wire-posts-container"', $html );
	}

	public function test_filters_with_stories_list_them_without_the_message(): void {
		$html = $this->render_archive( array( 'festival' => 'coachella' ) );

		$this->assert_filter_bar( $html );
		$this->assertStringContainsString( $this->reset_link(), $html );
		$this->assertStringContainsString( 'id="news-wire-posts-container"', $html );
		$this->assertStringContainsString( 'Lineup announced', $html );
		$this->assertStringNotContainsString( 'No stories match', $html );
	}

	public function test_a_filter_without_any_stories_still_shows_its_name(): void {
		self::factory()->term->create(
			array(
				'taxonomy' => 'festival',
				'name'     => 'Quiet Fest',
				'slug'     => 'quiet-fest',
			)
		);
		$html = $this->render_archive( array( 'festival' => 'quiet-fest' ) );

		$this->assert_filter_bar( $html );
		$this->assertStringContainsString( '<option value="quiet-fest" selected>Quiet Fest</option>', $html );
	}

	public function test_search_stays_on_the_archive_and_a_blank_one_is_ignored(): void {
		$html = $this->render_archive( array( 's' => 'Lineup' ) );
		$this->assertTrue( is_search() );
		$this->assertSame( 1, $GLOBALS['wp_query']->post_count );
		$this->assertFalse( (bool) get_query_var( 'extrachill_template_owned_search' ) );
		$this->assert_filter_bar( $html );
		$this->assertStringContainsString( $this->reset_link(), $html );

		$html = $this->render_archive( array( 's' => '' ) );
		$this->assertFalse( is_search() );
		$this->assertSame( 2, $GLOBALS['wp_query']->post_count );
		$this->assertStringNotContainsString( 'filter-bar-reset', $html );
	}
}

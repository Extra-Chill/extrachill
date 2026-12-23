<?php
/**
 * The News Wire archive keeps its filters when nothing matches.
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

	private function assert_filter_form( string $html ): void {
		$this->assertStringContainsString( '<h1 class="page-title">News Wire</h1>', $html );
		$this->assertSame( 1, substr_count( $html, '<form class="festival-filter-controls"' ) );
		$this->assertStringContainsString( '<a href="' . esc_url( get_post_type_archive_link( 'news_wire' ) ) . '" class="filter-reset">Reset Filters</a>', $html );
	}

	public function test_filters_without_stories_keep_the_form_and_say_so(): void {
		$html = $this->render_archive(
			array(
				'festival' => 'coachella',
				'location' => 'ohio',
			)
		);

		$this->assertSame( 0, $GLOBALS['wp_query']->post_count );
		$this->assert_filter_form( $html );
		$this->assertStringContainsString( 'No stories match these filters.', $html );
		$this->assertMatchesRegularExpression( '/<option value="coachella"\s+selected=\'selected\'>Coachella</', $html );
		$this->assertMatchesRegularExpression( '/<option value="ohio"\s+selected=\'selected\'>Ohio</', $html );
		$this->assertStringNotContainsString( 'id="news-wire-posts-container"', $html );
	}

	public function test_filters_with_stories_list_them_without_the_message(): void {
		$html = $this->render_archive( array( 'festival' => 'coachella' ) );

		$this->assert_filter_form( $html );
		$this->assertStringContainsString( 'id="news-wire-posts-container"', $html );
		$this->assertStringContainsString( 'Lineup announced', $html );
		$this->assertStringNotContainsString( 'No stories match', $html );
	}
}

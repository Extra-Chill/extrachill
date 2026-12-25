<?php
/**
 * The single post template keeps theme, core and plugin classes on its article.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/support/RenderedUi.php';

final class SinglePostTemplateTest extends WP_UnitTestCase {

	use RenderedUi;

	public function test_the_article_keeps_theme_core_and_filtered_classes(): void {
		add_filter( 'post_class', static fn( $classes ) => array_merge( $classes, array( 'integration-target' ) ) );
		$post_id = self::factory()->post->create();
		$this->go_to( get_permalink( $post_id ) );
		// The test site activates the theme after core set its template paths.
		wp_set_template_globals();

		$template = apply_filters( 'template_include', get_index_template() );
		$this->assertSame( get_template_directory() . '/inc/single/single-post.php', $template );
		ob_start();
		load_template( $template, false );
		$article = $this->tag( (string) ob_get_clean(), 'id="post-' . $post_id . '"' );

		$this->assertStringStartsWith( '<article ', $article );
		$this->assertSame(
			array(),
			array_values( array_diff( array( 'single-post-card', 'ec-mobile-full-width-panel', "post-$post_id", 'post', 'type-post', 'status-publish', 'integration-target' ), $this->classes( $article ) ) )
		);
	}
}

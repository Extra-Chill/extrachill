<?php
/**
 * The shared related-posts renderer, consumed network-wide by plugins such as extrachill-events.
 *
 * @package ExtraChill
 */

final class RelatedPostsTest extends WP_UnitTestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		// The single post template loads this file on demand.
		require_once get_template_directory() . '/inc/single/related-posts.php';
	}

	/** Card data for a real post, as callers build it. */
	private function item( int $post_id ): array {
		return array(
			'id'        => $post_id,
			'permalink' => get_permalink( $post_id ),
			'title'     => get_the_title( $post_id ),
			'meta_html' => get_the_date( '', $post_id ),
		);
	}

	private function section( array $items ): string {
		return extrachill_render_related_tax_section(
			array(
				'heading_prefix' => 'More from ',
				'term_link'      => 'https://extrachill.test/artist/a/',
				'term_name'      => 'A',
				'items'          => $items,
			)
		);
	}

	private function display( string $taxonomy, int $post_id ): string {
		ob_start();
		extrachill_display_related_posts( $taxonomy, $post_id );
		return (string) ob_get_clean();
	}

	public function test_each_post_is_displayed_once_per_request(): void {
		$ids = self::factory()->post->create_many( 4 );

		$this->assertSame( array_slice( $ids, 0, 3 ), extrachill_related_posts_filter_displayed( array_slice( $ids, 0, 3 ) ) );
		$this->assertSame( array( $ids[3] ), extrachill_related_posts_filter_displayed( array( $ids[2], $ids[3] ) ) );
	}

	public function test_no_items_render_nothing(): void {
		$this->assertSame( '', extrachill_render_related_tax_section( array( 'items' => array() ) ) );
	}

	public function test_sections_do_not_repeat_a_post(): void {
		list( $shown, $fresh ) = self::factory()->post->create_many( 2 );

		$this->assertStringContainsString( 'related-tax-section', $this->section( array( $this->item( $shown ) ) ) );

		$second = $this->section( array( $this->item( $shown ), $this->item( $fresh ) ) );
		$this->assertStringNotContainsString( 'href="' . esc_url( get_permalink( $shown ) ) . '"', $second );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $fresh ) ) . '"', $second );

		$this->assertSame( '', $this->section( array( $this->item( $shown ) ) ), 'A section with only repeats renders nothing.' );
	}

	public function test_link_card_is_one_anchor(): void {
		$card = extrachill_render_related_tax_card(
			array(
				'id'         => 20,
				'permalink'  => 'https://extrachill.test/p/20/',
				'title'      => 'Twenty',
				'thumb_html' => '<img src="thumb.jpg" alt="" />',
				'meta_html'  => 'Sep 3, 2026',
			)
		);

		$this->assertMatchesRegularExpression( '/^\t*<a href="https:\/\/extrachill\.test\/p\/20\/" class="related-tax-card">/', $card );
		$this->assertSame( 1, substr_count( $card, '<a ' ) );
		foreach ( array( 'thumb', 'title', 'meta' ) as $part ) {
			$this->assertStringContainsString( '<span class="related-tax-' . $part . '">', $card );
		}
	}

	public function test_card_without_a_thumbnail_omits_the_element(): void {
		$card = extrachill_render_related_tax_card(
			array(
				'permalink' => 'https://extrachill.test/p/21/',
				'title'     => 'Twenty One',
				'meta_html' => 'Sep 4, 2026',
			)
		);

		$this->assertStringNotContainsString( 'related-tax-thumb', $card );
	}

	public function test_block_card_puts_badges_between_thumbnail_and_title(): void {
		$card = extrachill_render_related_tax_card(
			array(
				'id'          => 30,
				'layout'      => 'block',
				'permalink'   => 'https://extrachill.test/p/30/',
				'title'       => 'Thirty',
				'thumb_html'  => '<img src="thumb-30.jpg" alt="" loading="lazy">',
				'badges_html' => '<span class="badge">B</span>',
				'meta_html'   => '<div class="meta-row">row</div>',
			)
		);

		foreach ( array( '<div class="related-tax-card">', '<div class="related-tax-thumb">', '<h4 class="related-tax-title">', '<a href="https://extrachill.test/p/30/">Thirty</a>', '<div class="related-tax-meta">' ) as $fragment ) {
			$this->assertStringContainsString( $fragment, $card );
		}
		$this->assertMatchesRegularExpression( '/thumb-30\.jpg.*<span class="badge">B<\/span>.*<h4 class="related-tax-title">/s', $card );
	}

	public function test_display_lists_posts_that_share_the_term(): void {
		add_filter( 'extrachill_related_posts_allowed_taxonomies', static fn( $taxonomies ) => array_merge( $taxonomies, array( 'venue' ) ) );
		$venue                              = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'The Hall',
			)
		);
		list( $current, $related, $other ) = self::factory()->post->create_many( 3 );
		wp_set_object_terms( $current, $venue, 'venue' );
		wp_set_object_terms( $related, $venue, 'venue' );

		$html = $this->display( 'venue', $current );

		$this->assertStringContainsString( '>The Hall</a></h3>', $html );
		$this->assertStringContainsString( get_the_title( $related ), $html );
		$this->assertStringNotContainsString( get_the_title( $current ), $html );
		$this->assertStringNotContainsString( get_the_title( $other ), $html );
	}

	public function test_override_delegates_to_the_custom_display_action(): void {
		add_filter( 'extrachill_related_posts_allowed_taxonomies', static fn( $taxonomies ) => array_merge( $taxonomies, array( 'venue' ) ) );
		add_filter( 'extrachill_override_related_posts_display', '__return_true' );
		$calls = array();
		add_action(
			'extrachill_custom_related_posts_display',
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
			},
			10,
			2
		);
		$post_id = self::factory()->post->create();

		$this->assertSame( '', $this->display( 'venue', $post_id ) );
		$this->assertSame( array( array( 'venue', $post_id ) ), $calls );
	}
}

<?php
/**
 * News Wire cards lead with what the story is about, with or without a photo.
 *
 * @package ExtraChillNewsWire
 */

class NewsWireCardTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once WP_PLUGIN_DIR . '/extrachill/inc/core/templates/taxonomy-badges.php';
	}

	/**
	 * Create a story.
	 *
	 * @param array<string,string[]> $terms Term names by taxonomy. Artists are in billing order.
	 */
	private function create_story( array $terms ): int {
		$story = self::factory()->post->create(
			array(
				'post_type'  => 'news_wire',
				'post_title' => 'Story headline',
			)
		);
		foreach ( $terms as $taxonomy => $names ) {
			$ids = array();
			foreach ( $names as $name ) {
				$ids[] = self::factory()->term->create(
					array(
						'taxonomy' => $taxonomy,
						'name'     => $name,
					)
				);
			}
			wp_set_object_terms( $story, $ids, $taxonomy );
		}
		return $story;
	}

	private function render_card( int $story ): string {
		$GLOBALS['post'] = get_post( $story );
		setup_postdata( $GLOBALS['post'] );
		ob_start();
		try {
			require EC_NEWS_WIRE_TEMPLATE_DIR . 'content-card.php';
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
			wp_reset_postdata();
		}
	}

	private function badge_labels( string $html ): array {
		preg_match_all( '/<a href="[^"]+" class="taxonomy-badge [^"]+">([^<]*)<\/a>/', $html, $matches );
		return $matches[1];
	}

	private function festival_story(): int {
		return $this->create_story(
			array(
				'location' => array( 'Austin', 'Texas' ),
				'festival' => array( 'Levitation' ),
				'artist'   => array( 'Headliner', 'Alpha Band' ),
			)
		);
	}

	public function test_a_story_without_a_photo_starts_with_its_badges(): void {
		$card = $this->render_card( $this->festival_story() );

		$this->assertStringNotContainsString( 'news-wire-card-image', $card );
		$this->assertStringNotContainsString( '<img', $card );
		$this->assertMatchesRegularExpression( '/<article[^>]*>\s*<div class="news-wire-card-content">\s*<div class="taxonomy-badges"/', $card );
		$this->assertStringContainsString( 'class="card-link-target"', $card );
	}

	public function test_a_story_with_a_photo_keeps_it(): void {
		$story = $this->festival_story();
		$photo = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $story );
		update_post_meta( $photo, '_wp_attachment_image_alt', 'Crowd at the main stage' );
		set_post_thumbnail( $story, $photo );
		$card = $this->render_card( $story );

		$this->assertStringContainsString( '<div class="news-wire-card-image">', $card );
		$this->assertStringContainsString( 'alt="Crowd at the main stage"', $card );
		$this->assertSame( array( 'Levitation', 'Headliner', 'Austin' ), $this->badge_labels( $card ) );
	}

	public function test_a_festival_story_shows_festival_lead_artist_and_location(): void {
		$story = $this->festival_story();

		$this->assertSame( array( 'Levitation', 'Headliner', 'Austin' ), $this->badge_labels( $this->render_card( $story ) ) );

		// The story page keeps the full set.
		ob_start();
		extrachill_display_taxonomy_badges( $story );
		$this->assertEqualSets(
			array( 'Austin', 'Texas', 'Levitation', 'Headliner', 'Alpha Band' ),
			$this->badge_labels( (string) ob_get_clean() )
		);
	}

	public function test_a_tour_story_shows_topic_and_lead_artist(): void {
		$story = $this->create_story(
			array(
				'location'   => array( 'Austin', 'Boston', 'Chicago' ),
				'artist'     => array( 'Hey Arnold', 'Aaa Opener', 'Support Act' ),
				'wire_topic' => array( 'Test Tours' ),
			)
		);

		$this->assertSame( array( 'Test Tours', 'Hey Arnold' ), $this->badge_labels( $this->render_card( $story ) ) );
	}

	public function test_other_stories_show_one_badge_or_none(): void {
		$local = $this->create_story( array( 'location' => array( 'Ohio', 'Texas' ) ) );
		$this->assertSame( array( 'Ohio' ), $this->badge_labels( $this->render_card( $local ) ) );

		$bare = $this->render_card( $this->create_story( array() ) );
		$this->assertStringNotContainsString( 'taxonomy-badge', $bare );
		$this->assertMatchesRegularExpression( '/<div class="news-wire-card-content">\s*<header>/', $bare );
	}
}

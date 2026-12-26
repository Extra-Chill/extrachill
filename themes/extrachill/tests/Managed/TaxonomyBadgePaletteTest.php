<?php
/**
 * Taxonomy badges: stable palette slots, prepared cross-site badges and chosen subsets.
 *
 * Search badges come from the real Search plugin, on a second site of the network.
 *
 * @package ExtraChill
 */

final class TaxonomyBadgePaletteTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// The network runs on HTTPS, and get_site_url() follows the request's scheme.
		$_SERVER['HTTPS'] = 'on';
	}

	public function tear_down(): void {
		unset( $_SERVER['HTTPS'] );
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tear_down();
	}

	/** @dataProvider palette_slots */
	public function test_palette_slot_is_stable( string $taxonomy, string $slug, string $expected ): void {
		$this->assertSame( $expected, extrachill_taxonomy_badge_palette_class( $taxonomy, $slug ) );
	}

	public static function palette_slots(): array {
		return array(
			'location'                    => array( 'location', 'london', 'badge-palette-5' ),
			'same slug, another taxonomy' => array( 'venue', 'london', 'badge-palette-13' ),
			'percent-encoded slug'        => array( 'location', 's%c3%a3o-paulo', 'badge-palette-1' ),
			'hyphenated slug'             => array( 'location', 'oklahoma-city', 'badge-palette-9' ),
			'festival'                    => array( 'festival', 'bonnaroo', 'badge-palette-12' ),
			'artist'                      => array( 'artist', 'steel-petals', 'badge-palette-8' ),
			'unknown term'                => array( 'venue', '', '' ),
		);
	}

	private function render( int $post_id, array $args ): string {
		ob_start();
		extrachill_display_taxonomy_badges( $post_id, $args );
		return (string) ob_get_clean();
	}

	/** Hydrate a search result for a post with the venue "A & B" on another site. */
	private function search_result(): array {
		$origin = self::factory()->blog->create(
			array(
				'domain' => 'events.example',
				'path'   => '/',
			)
		);
		switch_to_blog( $origin );
		$venue   = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'A & B',
				'slug'     => 'london',
			)
		);
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, $venue, 'venue' );
		// The default category would add a second badge.
		wp_remove_object_terms( $post_id, (int) get_option( 'default_category' ), 'category' );
		$result = extrachill_hydrate_search_result( get_post( $post_id ), $origin, get_site( $origin ), false, get_main_site_id() );
		restore_current_blog();
		return $result;
	}

	public function test_prepared_cross_site_badges_render_without_a_blog_or_term_lookup(): void {
		$result = $this->search_result();
		// The rendering site has its own post with the same ID and another venue.
		$local = self::factory()->post->create( array( 'import_id' => $result['ID'] ) );
		$this->assertSame( $result['ID'], $local );
		wp_set_object_terms( $local, 'Local Room', 'venue' );
		$this->assertStringContainsString( 'Local Room', $this->render( $local, array() ) );

		$GLOBALS['post'] = (object) array(
			'_origin_site_id' => $result['site_id'],
			'taxonomy_badges' => $result['taxonomy_badges'],
		);
		// Start with no cached posts or terms; escaping still reads the site's options.
		wp_cache_flush();
		wp_load_alloptions();
		$queries  = get_num_queries();
		$switches = did_action( 'switch_blog' );

		$html     = $this->render( $local, array( 'show_wrapper' => false ) );
		$queries  = get_num_queries() - $queries;
		$switches = did_action( 'switch_blog' ) - $switches;

		$this->assertEqualHTML( '<a href="https://events.example/venue/london/" class="taxonomy-badge venue-badge venue-london badge-palette-13">A &amp; B</a>', $html );
		$this->assertStringContainsString( '>A &amp; B</a>', $html, 'The label is escaped once.' );
		$this->assertSame( 0, $queries, 'Rendering prepared badges must not look up posts or terms.' );
		$this->assertSame( 0, $switches, 'Rendering prepared badges must not switch sites.' );
	}

	public function test_an_empty_badge_selection_renders_nothing(): void {
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, 'Local Room', 'venue' );
		$this->assertStringContainsString( 'Local Room', $this->render( $post_id, array() ) );

		$this->assertSame( '', $this->render( $post_id, array( 'badges' => array() ) ) );
	}

	public function test_a_chosen_badge_subset_keeps_the_standard_markup(): void {
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, 'Local Room', 'venue' );
		wp_set_object_terms( $post_id, 'Bonnaroo', 'festival' );
		wp_remove_object_terms( $post_id, (int) get_option( 'default_category' ), 'category' );
		$badges = extrachill_collect_taxonomy_badges( $post_id );
		$this->assertSame( array( 'festival', 'venue' ), wp_list_pluck( $badges, 'taxonomy' ) );
		$full = $this->render( $post_id, array( 'show_wrapper' => false ) );

		$chosen = '';
		foreach ( $badges as $badge ) {
			$html = $this->render(
				$post_id,
				array(
					'show_wrapper' => false,
					'badges'       => array( $badge ),
				)
			);
			$this->assertStringContainsString( '>' . $badge['name'] . '</a>', $html );
			$chosen .= $html;
		}
		$this->assertSame( $full, $chosen );
	}
}

<?php
/**
 * WordPress integration tests for typo-tolerant term suggestions (extrachill#2101).
 *
 * Covers the shared matcher end to end on real term tables: candidate SQL,
 * hydration (including zero-count terms), cache invalidation, the ability, the
 * exact-name relevance boost and the suggestions template vocabulary.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

use ExtraChill\Search\TermMatcher;

class TermSuggestionsTest extends WP_UnitTestCase {

	/**
	 * Classes the suggestions markup may use; all defined in themes/extrachill/style.css.
	 *
	 * @var string[]
	 */
	private const ALLOWED_CLASSES = array( 'notice', 'notice-info' );

	public function set_up() {
		parent::set_up();

		foreach ( array( 'artist', 'venue', 'location' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy(
					$taxonomy,
					'post',
					array(
						'public'  => true,
						'rewrite' => array( 'slug' => $taxonomy ),
					)
				);
			}
		}

		wp_cache_flush();
	}

	/**
	 * Create a term with $count published posts.
	 *
	 * @param string $name     Term name.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $count    Posts to attach.
	 * @return int Term ID.
	 */
	private function term( $name, $taxonomy, $count ) {
		$term_id = self::factory()->term->create(
			array(
				'name'     => $name,
				'taxonomy' => $taxonomy,
			)
		);
		for ( $i = 0; $i < $count; $i++ ) {
			$post_id = self::factory()->post->create();
			wp_set_object_terms( $post_id, array( $term_id ), $taxonomy, true );
		}

		return $term_id;
	}

	private function seed() {
		return array(
			'emancipator' => $this->term( 'Emancipator', 'artist', 3 ),
			'cph'         => $this->term( 'Charleston Pour House', 'venue', 4 ),
			'ph'          => $this->term( 'The Pour House Music Hall & Record Shop', 'venue', 1 ),
			'lotus'       => $this->term( 'Lotus', 'artist', 3 ),
			'flying'      => $this->term( 'Flying Lotus', 'artist', 5 ),
			'juice'       => $this->term( 'Lotus Juice', 'artist', 2 ),
			'black'       => $this->term( 'Black Lotus Band', 'artist', 1 ),
			'empty'       => $this->term( 'Emancipatr', 'artist', 0 ),
			'other'       => $this->term( 'Billy Strings', 'artist', 2 ),
		);
	}

	private function suggest( $query, $limit = 5 ) {
		return extrachill_search_term_suggestions( $query, array( 'blog_id' => get_current_blog_id(), 'limit' => $limit ) );
	}

	public function test_suggestions_default_to_the_events_site() {
		$this->assertNotSame( ec_get_blog_id( 'events' ), get_current_blog_id() );
		$this->assertSame( ec_get_blog_id( 'events' ), extrachill_search_suggestion_default_blog_id() );
	}

	public function test_emancipater_suggests_emancipator() {
		$ids         = $this->seed();
		$suggestions = $this->suggest( 'Emancipater' );

		$this->assertSame( $ids['emancipator'], $suggestions[0]['term_id'] );
		$this->assertSame( 'fuzzy', $suggestions[0]['match'] );
		$this->assertSame( 'artist', $suggestions[0]['taxonomy'] );
		$this->assertSame( get_term_link( $ids['emancipator'], 'artist' ), $suggestions[0]['url'] );
		$this->assertContains( $ids['empty'], wp_list_pluck( $suggestions, 'term_id' ), 'Zero-count terms can rank below equally close tagged terms.' );
		$this->assertSame( 'Emancipator', TermMatcher::plan( $suggestions, 0 )['fallback']['name'] );
	}

	public function test_untagged_artist_survives_candidate_lookup_and_hydration() {
		$term_id = $this->term( 'Khruangbin', 'artist', 0 );

		foreach ( array( 'kruangbin', 'khruangbinn' ) as $typo ) {
			$suggestions = $this->suggest( $typo );
			$this->assertSame( $term_id, $suggestions[0]['term_id'] );
			$this->assertSame( 0, $suggestions[0]['count'] );
			$this->assertSame( 'Khruangbin', TermMatcher::plan( $suggestions, 0 )['fallback']['name'] );
		}
	}

	public function test_pour_hose_suggests_charleston_pour_house() {
		$ids         = $this->seed();
		$suggestions = $this->suggest( 'Pour Hose' );

		$this->assertSame( $ids['cph'], $suggestions[0]['term_id'] );
		$this->assertSame( 'venue', $suggestions[0]['taxonomy'] );
		$this->assertSame( $ids['cph'], TermMatcher::plan( $suggestions, 0 )['fallback']['term_id'] );
		$this->assertSame( 'The Pour House Music Hall & Record Shop', $suggestions[1]['name'], 'Names are entity-decoded.' );
	}

	public function test_lotus_exact_artist_first() {
		$ids         = $this->seed();
		$suggestions = $this->suggest( 'Lotus', 10 );
		$order       = wp_list_pluck( $suggestions, 'term_id' );

		$this->assertSame( $ids['lotus'], $order[0] );
		$this->assertSame( 'exact', $suggestions[0]['match'] );
		foreach ( array( 'flying', 'juice', 'black' ) as $key ) {
			$this->assertGreaterThan( 0, array_search( $ids[ $key ], $order, true ) );
		}
		$this->assertNotContains( $ids['other'], $order );
	}

	public function test_collapsed_space_queries_reach_hed_hi_studio() {
		$hed_hi   = $this->term( 'Hed Hi Studio', 'venue', 3 );
		$headhigh = $this->term( 'HEADHIGH', 'artist', 1 );

		$hedhi = $this->suggest( 'hedhi' );
		$this->assertSame( $hed_hi, $hedhi[0]['term_id'] );
		$this->assertSame( 'collapsed', $hedhi[0]['match'] );

		$headhi = $this->suggest( 'headhi' );
		$this->assertSame( $hed_hi, $headhi[0]['term_id'], 'One edit from the space-collapsed name beats a two-letter-short prefix.' );
		$this->assertSame( 'fuzzy', $headhi[0]['match'] );
		$this->assertContains( $headhigh, wp_list_pluck( $headhi, 'term_id' ) );
		$this->assertSame( $hed_hi, TermMatcher::plan( $headhi, 0 )['fallback']['term_id'] );

		$spaced = $this->suggest( 'hed hi' );
		$this->assertSame( $hed_hi, $spaced[0]['term_id'] );
		$this->assertSame( 'prefix', $spaced[0]['match'] );
	}

	public function test_short_and_nonsense_queries_suggest_nothing() {
		$this->seed();

		$this->assertSame( array(), $this->suggest( 'ab' ) );
		$this->assertSame( array(), $this->suggest( 'zzzzqqq' ) );
	}

	public function test_results_are_cached_and_invalidated_on_term_changes() {
		$this->seed();
		$this->assertSame( 'Emancipator', $this->suggest( 'Emancipater' )[0]['name'] );

		$renamed = $this->term( 'Emancipaters', 'artist', 9 );
		$this->assertSame( $renamed, $this->suggest( 'Emancipater' )[0]['term_id'], 'Creating a term bumps the cache version.' );
	}

	public function test_ability_returns_ranked_suggestions() {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not available.' );
		}
		$this->seed();
		$ability = wp_get_ability( 'extrachill/search-term-suggestions' );
		$this->assertNotNull( $ability );

		$result = $ability->execute(
			array(
				'query'   => 'Pour Hose',
				'blog_id' => get_current_blog_id(),
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( 'Charleston Pour House', $result[0]['name'] );
	}

	public function test_exact_artist_tag_outranks_substring_matches() {
		$lotus   = array(
			'post_title'   => 'Spring tour dates',
			'post_content' => 'Lotus announce a tour.',
			'post_date'    => '2026-01-01 12:00:00',
			'taxonomies'   => array( 'artist' => array( 'Lotus' => 1 ) ),
		);
		$flying  = array(
			'post_title'   => 'Flying Lotus Lotus Lotus',
			'post_content' => 'Flying Lotus Lotus Lotus Lotus.',
			'post_date'    => '2026-01-01 12:00:00',
			'taxonomies'   => array( 'artist' => array( 'Flying Lotus' => 2 ) ),
		);

		$this->assertTrue( extrachill_search_result_has_exact_term_tag( $lotus, 'lotus' ) );
		$this->assertFalse( extrachill_search_result_has_exact_term_tag( $flying, 'lotus' ) );
		$this->assertGreaterThan(
			extrachill_calculate_search_score( $flying, 'Lotus' ),
			extrachill_calculate_search_score( $lotus, 'Lotus' )
		);
	}

	public function test_suggestions_template_uses_theme_classes_only() {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/templates/search-suggestions.php' );
		preg_match_all( '/class="([^"<]*)"/', $source, $matches );
		$classes = array_unique( preg_split( '/\s+/', trim( implode( ' ', $matches[1] ) ) ) );

		$this->assertNotEmpty( $classes );
		$this->assertSame( array(), array_values( array_diff( $classes, self::ALLOWED_CLASSES ) ), 'Only classes defined in themes/extrachill/style.css.' );

		$theme_css = dirname( __DIR__, 3 ) . '/themes/extrachill/style.css';
		if ( file_exists( $theme_css ) ) {
			$css = (string) file_get_contents( $theme_css );
			foreach ( self::ALLOWED_CLASSES as $class ) {
				$this->assertMatchesRegularExpression( '/\.' . preg_quote( $class, '/' ) . '\b/', $css, "Theme defines .{$class}" );
			}
		}
		$this->assertDoesNotMatchRegularExpression( '/\bbtn\b/', $source );
	}

	public function test_rendered_suggestions_label_fallback_plainly() {
		$this->seed();
		$suggestions = $this->suggest( 'Emancipater' );
		$plan        = TermMatcher::plan( $suggestions, 0 );

		ob_start();
		extrachill_search_render_suggestions( $plan, 'Emancipater' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Showing results for <a href=', $html );
		$this->assertStringContainsString( '<strong>Emancipator</strong></a>', $html );
		$this->assertStringContainsString( 'Search instead for <a href=', $html );
		$this->assertStringContainsString( 'exact_search=1', $html );
		$this->assertStringContainsString( '>Emancipater</a>', $html );
		$this->assertDoesNotMatchRegularExpression( '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $html, 'No emojis in UI.' );
	}
}

<?php
/**
 * Taxonomy post counts: paging, filters, single-term lookups and errors.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class TaxonomyCountAbilityTest extends WP_UnitTestCase {
	use NetworkSiteFixtures;

	/**
	 * Artist term IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $terms = array();

	protected static function network_site_keys(): array {
		return array( 'artist' );
	}

	/** Create an artist term on main with a number of published posts. */
	private function create_artist( string $name, int $posts ): int {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'artist',
				'name'     => $name,
			)
		);
		foreach ( self::factory()->post->create_many( $posts ) as $post_id ) {
			wp_set_object_terms( $post_id, array( $term_id ), 'artist' );
		}
		$this->terms[ $name ] = $term_id;
		return $term_id;
	}

	private function create_listing(): void {
		foreach ( array( 'Alpha', 'Alpha Band', 'Beta', 'Gamma' ) as $index => $name ) {
			$this->create_artist( $name, 5 - $index );
		}
	}

	/** Execute the ability from another blog and prove it restores that blog. */
	private function counts( array $input = array() ) {
		$artist_blog = (int) ec_get_blog_id( 'artist' );
		switch_to_blog( $artist_blog );
		$depth  = count( $GLOBALS['_wp_switched_stack'] );
		$result = wp_get_ability( 'extrachill/taxonomy-post-counts' )->execute(
			array_merge(
				array(
					'site'     => 'main',
					'taxonomy' => 'artist',
				),
				$input
			)
		);
		$this->assert_blog_context( $artist_blog, $depth, 'Blog restored' );
		restore_current_blog();
		return $result;
	}

	private function ids( string ...$names ): array {
		return array_map( fn( string $name ): int => $this->terms[ $name ], $names );
	}

	public function test_schema_keeps_paging_optional(): void {
		$ability = wp_get_ability( 'extrachill/taxonomy-post-counts' );
		$input   = $ability->get_input_schema();
		foreach ( array( 'number', 'offset', 'search', 'min_count' ) as $property ) {
			$this->assertArrayHasKey( $property, $input['properties'] );
			$this->assertNotContains( $property, $input['required'] );
		}
		$this->assertSame( 1, $input['properties']['min_count']['minimum'], 'Minimum count matches published-only listing' );
		$this->assertSame( 'boolean', $ability->get_output_schema()['properties']['has_more']['type'] );
	}

	public function test_default_listing_is_complete_and_pages_cleanly(): void {
		$this->create_listing();
		$all = $this->counts();
		$this->assertSame( $this->ids( 'Alpha', 'Alpha Band', 'Beta', 'Gamma' ), array_column( $all['terms'], 'term_id' ) );
		$this->assertSame( array( 5, 4, 3, 2 ), array_column( $all['terms'], 'count' ) );
		$this->assertSame( array( 'alpha', 'alpha-band', 'beta', 'gamma' ), array_column( $all['terms'], 'slug' ) );
		$this->assertSame( 4, $all['total'] );
		$this->assertFalse( $all['has_more'] );

		$this->assertSame( $all, $this->counts( array( 'search' => '' ) ), 'Empty search preserves the default listing' );
		$this->assertSame( $all, $this->counts( array( 'number' => 0 ) ), 'Zero number is unlimited' );
		$this->assertSame( $all, $this->counts( array( 'number' => 100 ) ), 'Page larger than listing' );
		$this->assertSame( array_slice( $all['terms'], 2 ), $this->counts( array( 'offset' => 2 ) )['terms'], 'Offset without number' );

		foreach ( array( 0, 1, 2, 3, 4, 10 ) as $offset ) {
			$page = $this->counts(
				array(
					'number' => 2,
					'offset' => $offset,
				)
			);
			$this->assertSame( array_slice( $all['terms'], $offset, 2 ), $page['terms'], "Page boundary {$offset}" );
			$this->assertSame( 4, $page['total'] );
			$this->assertSame( $offset + 2 < 4, $page['has_more'], "has_more at {$offset}" );
		}
	}

	public function test_tied_counts_keep_a_stable_order(): void {
		$first  = $this->create_artist( 'Zulu', 2 );
		$second = $this->create_artist( 'Alpha', 2 );
		$third  = $this->create_artist( 'Mike', 2 );
		$this->assertSame( array( $first, $second, $third ), array_column( $this->counts()['terms'], 'term_id' ) );
	}

	public function test_search_and_minimum_count_filter_before_paging(): void {
		$this->create_listing();
		$filter   = array(
			'search'    => 'ALPHA',
			'min_count' => 4,
			'number'    => 1,
		);
		$filtered = $this->counts( $filter );
		$this->assertSame( 2, $filtered['total'] );
		$this->assertTrue( $filtered['has_more'] );
		$this->assertCount( 1, $filtered['terms'] );

		$last = $this->counts( $filter + array( 'offset' => 1 ) );
		$this->assertSame( 2, $last['total'] );
		$this->assertFalse( $last['has_more'] );
		$this->assertSame( $this->ids( 'Alpha Band' ), array_column( $last['terms'], 'term_id' ) );

		$this->assertSame( 1, $this->counts( array( 'min_count' => 5 ) )['total'], 'Inclusive min_count' );
		$this->assertSame( 2, $this->counts( array( 'search' => 'pha' ) )['total'], 'Search matches inside term name' );
		foreach ( array( array( 'min_count' => 6 ), array( 'search' => 'missing' ) ) as $no_match ) {
			$empty = $this->counts( $no_match );
			$this->assertSame( array(), $empty['terms'] );
			$this->assertSame( 0, $empty['total'] );
			$this->assertFalse( $empty['has_more'] );
		}
	}

	public function test_search_treats_like_wildcards_literally(): void {
		$literal = $this->create_artist( 'The 50%_off Band', 1 );
		$this->create_artist( 'The 50 bucks off Band', 1 );
		$this->assertSame( array( $literal ), array_column( $this->counts( array( 'search' => '50%_off' ) )['terms'], 'term_id' ) );
	}

	public function test_terms_without_a_url_are_excluded_before_paging(): void {
		$this->create_listing();
		$invalid = $this->terms['Alpha Band'];
		add_filter(
			'term_link',
			static fn( $link, $term ) => $term->term_id === $invalid ? new WP_Error( 'invalid_term' ) : $link,
			10,
			2
		);
		$page = $this->counts( array( 'number' => 2 ) );
		$this->assertSame( 3, $page['total'] );
		$this->assertTrue( $page['has_more'] );
		$this->assertSame( $this->ids( 'Alpha', 'Beta' ), array_column( $page['terms'], 'term_id' ) );
	}

	public function test_slug_lookup_ignores_bulk_options(): void {
		$this->create_listing();
		$single = $this->counts( array( 'slug' => 'alpha' ) );
		$this->assertSame( $this->ids( 'Alpha' ), array_column( $single['terms'], 'term_id' ) );
		$this->assertSame( 5, $single['terms'][0]['count'] );
		$this->assertSame( 1, $single['total'] );
		$this->assertFalse( $single['has_more'] );
		$this->assertSame(
			$single,
			$this->counts(
				array(
					'slug'      => 'alpha',
					'number'    => 1,
					'offset'    => 99,
					'search'    => 'missing',
					'min_count' => 99,
				)
			)
		);

		$missing = $this->counts( array( 'slug' => 'missing' ) );
		$this->assertSame( 0, $missing['total'] );
		$this->assertSame( array(), $missing['terms'] );
		$this->assertFalse( $missing['has_more'] );
	}

	public function test_errors_stay_errors_and_restore_the_blog(): void {
		foreach (
			array(
				array( 'unknown', '', 'unknown_site' ),
				array( 'main', '', 'taxonomy_not_found' ),
				array( 'main', 'missing-term', 'taxonomy_not_found' ),
			) as list( $site, $slug, $code )
		) {
			$result = $this->counts(
				array(
					'site'     => $site,
					'taxonomy' => 'missing',
					'slug'     => $slug,
				)
			);
			$this->assertWPError( $result );
			$this->assertSame( $code, $result->get_error_code() );
		}
	}
}

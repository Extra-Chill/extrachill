<?php
/**
 * Event marking search on a posts table that has the production FULLTEXT index.
 *
 * @package ExtraChill\Users
 */

use DataMachineEvents\Core\EventDatesTable;

/**
 * Verifies the bounded title prefilter, the compact title match and term resolution.
 */
class Test_Event_Search_Title_Prefilter extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

	private static int $blog_id;
	private static string $posts;

	/** @var array<string,int> Event IDs by title. */
	private static array $events = array();

	/** @var string[] Taxonomies this test registered. */
	private array $taxonomies = array();

	/** Schema and events are committed: InnoDB FULLTEXT only sees committed rows. */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		global $wpdb;
		extrachill_users_install_concert_tracking_table();
		self::$blog_id = $factory->blog->create();
		self::$posts   = $wpdb->get_blog_prefix( self::$blog_id ) . 'posts';

		switch_to_blog( self::$blog_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD FULLTEXT KEY ec_search (post_title, post_excerpt, post_content)', self::$posts ) );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', self::$posts . '_plain', self::$posts ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP KEY ec_search', self::$posts . '_plain' ) );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', self::$posts . '_title', self::$posts . '_plain' ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD FULLTEXT KEY title_only (post_title)', self::$posts . '_title' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		EventDatesTable::create_table();
		foreach ( array( 'Stop Light Observations at the Pour House', 'Stop Lite Observations', 'Rage Against the Machine Night', 'Pils and Machine Rage' ) as $title ) {
			self::$events[ $title ] = $factory->post->create(
				array(
					'post_type'  => 'data_machine_events',
					'post_title' => $title,
				)
			);
			EventDatesTable::upsert( self::$events[ $title ], '2026-05-01 20:00:00' );
		}
		restore_current_blog();
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		foreach ( array( '_plain', '_title' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::$posts . $suffix ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		}
		switch_to_blog( self::$blog_id );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', EventDatesTable::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		restore_current_blog();
		wp_delete_site( self::$blog_id );
	}

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'artist', 'venue', 'location' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				register_taxonomy( $taxonomy, 'data_machine_events', array( 'public' => true ) );
				$this->taxonomies[] = $taxonomy;
			}
		}
		add_filter( 'extrachill_users_events_blog_id', static fn(): int => self::$blog_id );
		add_filter( 'extrachill_users_event_timing_now', static fn(): string => '2026-07-19 12:00:00' );
		wp_cache_flush();
	}

	public function tear_down(): void {
		array_map( 'unregister_taxonomy', $this->taxonomies );
		$this->taxonomies = array();
		parent::tear_down();
	}

	/** Create a term on the events blog and return its term_taxonomy_id. */
	private function term( string $taxonomy, string $name ): int {
		switch_to_blog( self::$blog_id );
		$term = self::factory()->term->create_and_get(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
			)
		);
		restore_current_blog();
		return (int) $term->term_taxonomy_id;
	}

	/** @return string[] Titles found for a query. */
	private function search( string $query ): array {
		$found = ec_users_search_events_for_marking( self::factory()->user->create(), array( 'query' => $query ) );
		$this->assertSame( '', $GLOBALS['wpdb']->last_error );
		return array_keys( array_intersect( self::$events, array_map( 'intval', array_column( $found['events'], 'post_id' ) ) ) );
	}

	public function test_words_are_split_into_safe_prefix_words(): void {
		$cases = array(
			'Pils'                     => array( 'pils' ),
			'Wu-Tang'                  => array( 'tang' ),
			'Rage Against the Machine' => array( 'rage', 'against', 'machine' ),
			'Wu'                       => array(),
			'Blind Tiger (various*'    => array( 'blind', 'tiger', 'various' ),
			'pils PILS'                => array( 'pils' ),
		);
		foreach ( $cases as $query => $words ) {
			$this->assertSame( $words, ec_users_fulltext_prefix_words( $query ), $query );
		}
	}

	public function test_prefilter_requires_each_word_as_a_prefix(): void {
		$this->assertSame(
			"MATCH(ft.post_title, ft.post_excerpt, ft.post_content) AGAINST('+rage* +against* +machine*' IN BOOLEAN MODE)",
			ec_users_build_title_prefilter( 'Rage Against the Machine', self::$posts )
		);
		$this->assertSame( '', ec_users_build_title_prefilter( 'Wu', self::$posts ), 'A too-short query falls back to LIKE.' );
	}

	public function test_index_check_is_cached_per_table(): void {
		$checks = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$checks ) {
				$checks += (int) str_starts_with( $query, 'SHOW INDEX FROM' );
				return $query;
			}
		);
		$this->assertNotSame( '', ec_users_build_title_prefilter( 'Rage', self::$posts ) );
		$this->assertNotSame( '', ec_users_build_title_prefilter( 'Pils', self::$posts ) );
		$this->assertSame( 1, $checks );
	}

	public function test_no_fulltext_clauses_without_the_exact_index(): void {
		$this->assertSame( '', ec_users_build_title_prefilter( 'Pils', self::$posts . '_plain' ) );
		$this->assertSame( '', ec_users_build_title_prefilter( 'Pils', self::$posts . '_title' ), 'The index columns differ.' );
		$this->assertNull( ec_users_build_compact_title_match( 'stoplight', self::$posts . '_plain' ), 'Never scan every title.' );
	}

	public function test_compact_title_match_is_anchored_and_bounded(): void {
		$this->assertSame( 'stoplight', ec_users_compact_search_text( 'Stop-Light!' ) );
		$compact = ec_users_build_compact_title_match( 'stoplight', self::$posts );
		$this->assertIsArray( $compact );
		$this->assertSame( array( '+sto*', 's[^a-z0-9]*t[^a-z0-9]*o[^a-z0-9]*p[^a-z0-9]*l[^a-z0-9]*i[^a-z0-9]*g[^a-z0-9]*h[^a-z0-9]*t' ), $compact['prepare'] );
		$this->assertStringContainsString( 'MATCH(fc.post_title', $compact['sql'] );
		$this->assertSame( 2, substr_count( $compact['sql'], '%s' ) );
		$this->assertNull( ec_users_build_compact_title_match( 'Wu-T', self::$posts ), 'Under four letters.' );
		$this->assertNull( ec_users_build_compact_title_match( 'thebeatles', self::$posts ), 'The anchor is a FULLTEXT stopword.' );
	}

	public function test_search_finds_titles_through_the_index(): void {
		$queries = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return $query;
			}
		);

		$this->assertSame( array( 'Stop Light Observations at the Pour House' ), $this->search( 'stoplight' ), 'Exact letters across spaces, not fuzzy.' );
		$this->assertSame( array( 'Rage Against the Machine Night' ), $this->search( 'Rage Against the Machine' ), 'Candidates still have to contain the phrase.' );

		$searches = implode( "\n", preg_grep( '/MATCH\(ft\.post_title/', $queries ) );
		$this->assertStringContainsString( "AGAINST('+stoplight*' IN BOOLEAN MODE)", $searches );
		$this->assertStringContainsString( 'MATCH(fc.post_title', $searches );
		$this->assertStringNotContainsString( 'EXISTS', $searches, 'Terms are an uncorrelated IN, not a subquery per row.' );
	}

	public function test_closer_term_tiers_win_and_other_taxonomies_are_ignored(): void {
		$artist = $this->term( 'artist', 'Stop Light Observations' );
		$venue  = $this->term( 'venue', 'Stoplight Observations Hall' );
		$this->term( 'artist', 'Stoplight Observatians' );
		$this->term( 'location', 'Stoplight Observations' );

		$this->assertEqualSets( array( $artist, $venue ), ec_users_marking_matched_term_ids( 'stoplight observations', self::$blog_id ) );
	}

	public function test_typo_resolves_through_the_fuzzy_tier(): void {
		$artist = $this->term( 'artist', 'Stop Light Observations' );

		$this->assertSame( array( $artist ), ec_users_marking_matched_term_ids( 'stop light obsrvations', self::$blog_id ) );
		$this->assertSame( array(), ec_users_marking_matched_term_ids( 'zzzzqqq', self::$blog_id ), 'No match means no term clause.' );
		$this->assertNull( ec_users_marking_matched_term_ids( 'Wu', self::$blog_id ), 'Too-short queries keep LIKE.' );
	}

	public function test_beyond_budget_typo_keeps_terms_reached_by_all_words_but_one(): void {
		$artist = $this->term( 'artist', 'Stop Light Observations' );
		$this->term( 'artist', 'Stop Making Sense' );

		$this->assertSame( array( $artist ), ec_users_marking_matched_term_ids( 'stop lite observations', self::$blog_id ) );
		$this->assertSame( array(), ec_users_marking_matched_term_ids( 'lite observashuns', self::$blog_id ) );
	}

	public function test_filter_disables_the_matcher(): void {
		$this->term( 'artist', 'Stop Light Observations' );
		add_filter( 'extrachill_users_marking_use_term_matcher', '__return_false' );

		$this->assertNull( ec_users_marking_matched_term_ids( 'stoplight observations', self::$blog_id ) );
	}
}

<?php
/**
 * My Shows quick-add search resolves artists/venues through extrachill-search.
 *
 * @package ExtraChill\Users
 */

class Test_Marking_Search_Term_Matcher extends WP_UnitTestCase {

	private int $events_blog_id;

	private int $user_id;

	private string $dates_table;

	/** @var int[] */
	private array $slo_events = array();

	private int $other_event;

	protected function setUp(): void {
		parent::setUp();

		global $wpdb;

		$this->events_blog_id = self::factory()->blog->create();
		$this->user_id        = self::factory()->user->create();
		$this->dates_table    = $wpdb->get_blog_prefix( $this->events_blog_id ) . 'datamachine_event_dates';

		add_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		add_filter( 'extrachill_users_event_timing_now', array( $this, 'filter_timing_now' ) );

		extrachill_users_install_concert_tracking_table();
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$this->dates_table} (
				post_id BIGINT UNSIGNED NOT NULL,
				start_datetime DATETIME NOT NULL,
				end_datetime DATETIME DEFAULT NULL,
				post_status VARCHAR(20) NOT NULL DEFAULT 'publish',
				PRIMARY KEY (post_id),
				KEY start_datetime (start_datetime)
			) {$wpdb->get_charset_collate()}"
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-only table name and schema.

		register_post_type( 'data_machine_events', array( 'public' => true ) );
		register_taxonomy( 'artist', 'data_machine_events', array( 'public' => true ) );
		register_taxonomy( 'venue', 'data_machine_events', array( 'public' => true ) );

		wp_cache_flush();

		$this->slo_events  = array(
			$this->event( 'Live at the Pour House', '2026-05-01 20:00:00', 'Stop Light Observations' ),
			$this->event( 'Summer Kickoff', '2026-06-01 20:00:00', 'Stop Light Observations' ),
		);
		$this->other_event = $this->event( 'Unrelated Night', '2026-06-02 20:00:00', 'Billy Strings' );
	}

	protected function tearDown(): void {
		global $wpdb;

		remove_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		remove_filter( 'extrachill_users_event_timing_now', array( $this, 'filter_timing_now' ) );
		$wpdb->query( "DROP TABLE IF EXISTS {$this->dates_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-only table name.

		parent::tearDown();
	}

	public function filter_events_blog_id(): int {
		return $this->events_blog_id;
	}

	public function filter_timing_now(): string {
		return '2026-07-19 12:00:00';
	}

	public function test_empty_query_returns_nothing(): void {
		$result = ec_users_search_events_for_marking( $this->user_id, array( 'query' => '   ' ) );

		$this->assertSame( array(), $result['events'] );
		$this->assertSame( 0, $result['total'] );
	}

	public function test_like_fallback_without_matcher(): void {
		add_filter( 'extrachill_users_marking_use_term_matcher', '__return_false' );
		try {
			$this->assertSame( $this->slo_events, $this->search( 'stop light observations' ) );
			$this->assertSame( array(), $this->search( 'stoplight observations' ), 'LIKE alone cannot bridge the spacing.' );
		} finally {
			remove_filter( 'extrachill_users_marking_use_term_matcher', '__return_false' );
		}
	}

	public function test_collapsed_spelling_finds_artist_events(): void {
		$this->require_matcher();

		$this->assertSame( $this->slo_events, $this->search( 'stoplight observations' ) );
		$this->assertSame( $this->slo_events, $this->search( 'stop light observations' ) );
	}

	public function test_typo_finds_artist_events(): void {
		$this->require_matcher();

		$this->assertSame( $this->slo_events, $this->search( 'stop lite observations' ) );
		$this->assertSame( $this->slo_events, $this->search( 'stop light obsrvations' ) );
		$this->assertNotContains( $this->other_event, $this->search( 'stop lite observations' ) );
	}

	/**
	 * Event IDs found for a query (past, most recent first), sorted for comparison.
	 *
	 * @param string $query Query.
	 * @return int[]
	 */
	private function search( string $query ): array {
		$ids = array_map( 'intval', wp_list_pluck( ec_users_search_events_for_marking( $this->user_id, array( 'query' => $query ) )['events'], 'post_id' ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Load extrachill-search's canonical matcher when it is not already active.
	 */
	private function require_matcher(): void {
		if ( ! function_exists( 'extrachill_search_term_suggestions' ) ) {
			$candidates = array(
				dirname( __DIR__, 3 ) . '/extrachill-search/inc/core/term-suggestions.php',
				WP_PLUGIN_DIR . '/extrachill-search/inc/core/term-suggestions.php',
			);
			foreach ( $candidates as $file ) {
				if ( file_exists( $file ) ) {
					require_once $file;
					break;
				}
			}
		}

		if ( ! function_exists( 'extrachill_search_term_suggestions' ) ) {
			$this->markTestSkipped( 'extrachill-search is not available in this environment.' );
		}

		wp_cache_flush();
	}

	private function event( string $title, string $start, string $artist ): int {
		global $wpdb;

		switch_to_blog( $this->events_blog_id );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => $title,
				'post_status' => 'publish',
				'post_type'   => 'data_machine_events',
			)
		);
		wp_set_object_terms( $post_id, array( $artist ), 'artist' );
		restore_current_blog();

		$wpdb->replace(
			$this->dates_table,
			array(
				'post_id'        => $post_id,
				'start_datetime' => $start,
				'end_datetime'   => null,
				'post_status'    => 'publish',
			),
			array( '%d', '%s', '%s', '%s' )
		);

		return $post_id;
	}
}

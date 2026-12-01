<?php
/**
 * Per-tab Link Page analytics (#2076): tab views, the tab-URL click guard and
 * the one-off cleanup of tab navigation recorded as link clicks.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/** Verify the tab-view write/read path and the tab-URL click cleanup. */
final class LinkPageTabAnalyticsTest extends Extrachill_Analytics_TestCase {
	const PAGE    = 13758;
	const NO_TABS = 13759;
	const BASE    = 'https://extrachill.link/chubes/';

	/**
	 * Create the tables and describe page 13758's tabs through the filters.
	 */
	public function set_up(): void {
		parent::set_up();

		delete_option( EXTRACHILL_ANALYTICS_LINK_PAGE_DB_VERSION_OPTION );
		extrachill_analytics_link_page_create_table();
		$this->empty_tables();

		add_filter( 'extrachill_analytics_link_page_tabs', array( $this, 'tabs' ), 10, 2 );
		add_filter( 'extrachill_analytics_link_page_tab_urls', array( $this, 'tab_urls' ), 10, 2 );
	}

	/** Remove seeded rows. */
	public function tear_down(): void {
		$this->empty_tables();
		delete_option( EXTRACHILL_ANALYTICS_LINK_PAGE_TAB_CLICK_CLEANUP_OPTION );
		parent::tear_down();
	}

	/**
	 * Tabs fixture.
	 *
	 * @param array $tabs         Tabs.
	 * @param int   $link_page_id Page ID.
	 * @return array
	 */
	public function tabs( $tabs, $link_page_id ) {
		if ( self::PAGE !== $link_page_id ) {
			return $tabs;
		}
		return array(
			array(
				'id'          => 'tab-links',
				'label'       => 'Links',
				'slug'        => 'links',
				'section_ids' => array(),
			),
			array(
				'id'          => 'tab-writing',
				'label'       => 'Writing',
				'slug'        => 'writing',
				'section_ids' => array(),
			),
		);
	}

	/**
	 * Tab URL fixture.
	 *
	 * @param array $urls         URLs.
	 * @param int   $link_page_id Page ID.
	 * @return array
	 */
	public function tab_urls( $urls, $link_page_id ) {
		return self::PAGE === $link_page_id ? array( self::BASE . 'links/', self::BASE . 'writing/' ) : $urls;
	}

	public function test_fresh_tab_views_table_satisfies_schema_contract(): void {
		$ready = extrachill_analytics_link_page_schema_table_ready(
			extrachill_analytics_link_page_tab_views_table(),
			extrachill_analytics_link_page_schema_tab_view_columns(),
			extrachill_analytics_link_page_schema_tab_view_indexes()
		);
		$this->assertTrue( $ready, is_wp_error( $ready ) ? $ready->get_error_message() . ' ' . wp_json_encode( $ready->get_error_data() ) : '' );
	}

	public function test_tab_views_are_counted_per_tab_and_unknown_tabs_are_ignored(): void {
		do_action( 'extrachill_link_page_tab_view_recorded', self::PAGE, 'tab-writing' );
		do_action( 'extrachill_link_page_tab_view_recorded', self::PAGE, 'tab-writing' );
		do_action( 'extrachill_link_page_tab_view_recorded', self::PAGE, 'tab-links' );
		do_action( 'extrachill_link_page_tab_view_recorded', self::PAGE, 'not-a-tab' );
		do_action( 'extrachill_link_page_tab_view_recorded', self::NO_TABS, 'tab-links' );

		$result = extrachill_analytics_provide_link_page_analytics( null, self::PAGE, 7 );

		$this->assertSame(
			array(
				array(
					'id'    => 'tab-links',
					'slug'  => 'links',
					'label' => 'Links',
					'views' => 1,
				),
				array(
					'id'    => 'tab-writing',
					'slug'  => 'writing',
					'label' => 'Writing',
					'views' => 2,
				),
			),
			$result['tab_views']
		);

		global $wpdb;
		$table = extrachill_analytics_link_page_storage_tab_views_table();
		$this->assertSame( 2, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test probe.
	}

	public function test_window_bounds_tab_view_counts(): void {
		global $wpdb;
		$table = extrachill_analytics_link_page_storage_tab_views_table();
		$today = current_time( 'Y-m-d' );
		$old   = gmdate( 'Y-m-d', strtotime( $today . ' -10 days' ) );
		foreach ( array( $old => 9, $today => 4 ) as $day => $count ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture.
				$table,
				array(
					'link_page_id' => self::PAGE,
					'stat_date'    => $day,
					'tab_id'       => 'tab-writing',
					'view_count'   => $count,
				),
				array( '%d', '%s', '%s', '%d' )
			);
		}

		$result = extrachill_analytics_provide_link_page_analytics( null, self::PAGE, 7 );

		$this->assertSame( array( 0, 4 ), array_column( $result['tab_views'], 'views' ) );
	}

	public function test_page_without_tabs_keeps_the_existing_contract(): void {
		$result = extrachill_analytics_provide_link_page_analytics( null, self::NO_TABS, 7 );

		$this->assertArrayNotHasKey( 'tab_views', $result );
		$this->assertSame( array( 'start_date', 'end_date', 'days', 'summary', 'chart_data', 'top_links' ), array_keys( $result ) );
	}

	public function test_tab_navigation_is_not_written_as_a_link_click(): void {
		do_action( 'extrachill_link_click_recorded', self::PAGE, self::BASE . 'writing/', '' );
		do_action( 'extrachill_link_click_recorded', self::PAGE, self::BASE . 'links', '' );
		do_action( 'extrachill_link_click_recorded', self::PAGE, 'https://open.spotify.com/artist/abc', 'Spotify' );

		$result = extrachill_analytics_provide_link_page_analytics( null, self::PAGE, 7 );

		$this->assertSame( array( 'https://open.spotify.com/artist/abc' ), array_column( $result['top_links'], 'identifier' ) );
		$this->assertSame( 1, $result['summary']['total_clicks'] );
	}

	public function test_cleanup_removes_only_the_pages_own_tab_urls_and_is_idempotent(): void {
		$day = current_time( 'Y-m-d' );
		$this->seed_click( self::PAGE, $day, self::BASE . 'writing/', '', 39 );
		$this->seed_click( self::PAGE, $day, self::BASE . 'links/', '', 30 );
		$this->seed_click( self::PAGE, $day, self::BASE . 'writing/?_gl=1%2A1x2y3z%2A_ga%2AMTIz', '', 2 );
		$this->seed_click( self::PAGE, $day, 'https://open.spotify.com/artist/abc', 'Spotify', 5 );
		// Another page may link to chubes' tabs; that is a real link click.
		$this->seed_click( self::NO_TABS, $day, self::BASE . 'writing/', 'Chubes writing', 3 );

		$this->assertSame( 3, extrachill_analytics_link_page_remove_tab_url_clicks() );
		$this->assertSame( 0, extrachill_analytics_link_page_remove_tab_url_clicks(), 'A second run deletes nothing.' );

		$remaining = extrachill_analytics_provide_link_page_analytics( null, self::PAGE, 7 );
		$this->assertSame( array( 'https://open.spotify.com/artist/abc' ), array_column( $remaining['top_links'], 'identifier' ) );
		$other = extrachill_analytics_provide_link_page_analytics( null, self::NO_TABS, 7 );
		$this->assertSame( 3, $other['summary']['total_clicks'] );
	}

	public function test_one_off_cleanup_runs_once_from_the_upgrade_path(): void {
		delete_option( EXTRACHILL_ANALYTICS_LINK_PAGE_TAB_CLICK_CLEANUP_OPTION );
		$day = current_time( 'Y-m-d' );
		$this->seed_click( self::PAGE, $day, self::BASE . 'writing/', '', 39 );

		extrachill_analytics_link_page_create_table();
		$this->assertNotEmpty( get_option( EXTRACHILL_ANALYTICS_LINK_PAGE_TAB_CLICK_CLEANUP_OPTION ) );
		$this->assertSame( 0, extrachill_analytics_provide_link_page_analytics( null, self::PAGE, 7 )['summary']['total_clicks'] );

		$this->seed_click( self::PAGE, $day, self::BASE . 'links/', '', 1 );
		$this->assertNull( extrachill_analytics_link_page_maybe_remove_tab_url_clicks(), 'The one-off does not repeat.' );
	}

	public function test_one_off_cleanup_waits_for_tab_urls_to_be_resolvable(): void {
		remove_filter( 'extrachill_analytics_link_page_tab_urls', array( $this, 'tab_urls' ), 10 );
		if ( function_exists( 'ec_get_link_page_tab_url' ) ) {
			$this->markTestSkipped( 'The Link Pages runtime is loaded, so tab URLs are always resolvable.' );
		}

		delete_option( EXTRACHILL_ANALYTICS_LINK_PAGE_TAB_CLICK_CLEANUP_OPTION );
		$this->assertNull( extrachill_analytics_link_page_maybe_remove_tab_url_clicks() );
		$this->assertFalse( get_option( EXTRACHILL_ANALYTICS_LINK_PAGE_TAB_CLICK_CLEANUP_OPTION ) );
	}

	/**
	 * Insert one click row.
	 *
	 * @param int    $page  Page ID.
	 * @param string $day   Date.
	 * @param string $url   URL.
	 * @param string $text  Link text.
	 * @param int    $count Clicks.
	 */
	private function seed_click( int $page, string $day, string $url, string $text, int $count ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture.
			extrachill_analytics_link_page_storage_clicks_table(),
			array(
				'link_page_id' => $page,
				'stat_date'    => $day,
				'link_url'     => $url,
				'link_text'    => $text,
				'click_count'  => $count,
			),
			array( '%d', '%s', '%s', '%s', '%d' )
		);
	}

	/** Delete rows from the three Link Page tables. */
	private function empty_tables(): void {
		global $wpdb;
		foreach ( array( extrachill_analytics_link_page_views_table(), extrachill_analytics_link_page_clicks_table(), extrachill_analytics_link_page_tab_views_table() ) as $table ) {
			$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned tables.
		}
	}
}

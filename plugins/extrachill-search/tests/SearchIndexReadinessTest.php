<?php
/**
 * Indexed search routing and readiness against the real posts-table indexes.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

require_once __DIR__ . '/support/SearchNetworkTestCase.php';

class SearchIndexReadinessTest extends SearchNetworkTestCase {

	private const COLUMNS = array( 'post_title', 'post_excerpt', 'post_content' );

	public function tear_down() {
		// Schema changes are not rolled back.
		$this->set_events_index( 'extrachill_search_fulltext', self::COLUMNS );
		parent::tear_down();
	}

	/**
	 * Replace the FULLTEXT indexes on the events posts table, leaving the plugin's request cache alone.
	 *
	 * @param string|null $name    New index name, or null for no index.
	 * @param string[]    $columns Indexed columns.
	 */
	private function set_events_index( $name, array $columns = array() ) {
		global $wpdb;

		$table = self::posts_table( self::$events );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Disposable test schema; literal column names.
		$indexes = $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Index_type = %s', $table, 'FULLTEXT' ), 2 );
		foreach ( array_unique( $indexes ) as $index ) {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $index ) );
		}
		if ( null !== $name ) {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD FULLTEXT INDEX %i (' . implode( ', ', $columns ) . ')', $table, $name ) );
		}
		// phpcs:enable
		$this->assertSame( '', $wpdb->last_error );
		$this->queries = array();
	}

	public function test_exact_index_is_ready_until_the_request_cache_is_refreshed() {
		$this->set_events_index( 'ft_search', self::COLUMNS );
		switch_to_blog( self::$events );

		$this->assertTrue( extrachill_has_fulltext_index( true ), 'Any name will do for the exact index.' );
		$this->set_events_index( null );
		$this->assertTrue( extrachill_has_fulltext_index(), 'The request cache keeps readiness.' );
		$this->assertFalse( extrachill_has_fulltext_index( true ), 'Refreshing drops stale readiness.' );
	}

	public function test_column_drift_is_not_ready() {
		$this->set_events_index( 'custom_name', array( 'post_title', 'post_content' ) );
		switch_to_blog( self::$events );

		$status = extrachill_get_fulltext_index_status( true );

		$this->assertFalse( $status['ready'] );
		$this->assertSame( 'column_mismatch', $status['reason'] );
	}

	public function test_repair_preview_targets_the_requested_site_without_changing_it() {
		$table = self::posts_table( self::$events );
		$this->set_events_index( null );

		$repair = extrachill_ensure_fulltext_index( self::$events, false );

		$this->assertSame( 'add_index', $repair['action'] );
		$this->assertFalse( $repair['applied'] );
		$this->assertStringContainsString( "ALTER TABLE `{$table}`", $repair['sql'] );
		$this->assertCount( 1, $this->queries, 'A preview only inspects indexes.' );
		$this->assertStringContainsString( "SHOW INDEX FROM `{$table}`", $this->queries[0] );
		$this->assertSame( self::$events, $repair['blog_id'] );
		$this->assertFalse( extrachill_get_fulltext_index_status( true, self::$events )['ready'] );
	}

	public function test_site_health_names_the_remote_site_without_an_index() {
		$this->set_events_index( null );

		$health = extrachill_search_index_site_health_test();

		$this->assertSame( 'critical', $health['status'] );
		$this->assertStringContainsString( ' events.extrachill.com (blog 7: missing)</p>', $health['description'], 'Only the events site is reported.' );
		$this->assertCount( 1, preg_grep( '/SHOW INDEX FROM `' . self::posts_table( self::$events ) . '`/', $this->queries ) );
	}

	public function test_repair_installs_and_verifies_the_index_once() {
		global $wpdb;

		$table   = self::posts_table( self::$events );
		$posts   = $wpdb->posts;
		$blog_id = get_current_blog_id();
		$this->set_events_index( null );

		$applied = extrachill_ensure_fulltext_index( self::$events, true );

		$this->assertSame( 'installed', $applied['action'] );
		$this->assertTrue( $applied['applied'] );
		$this->assertTrue( $applied['ready'] );
		$this->assertCount( 3, $this->queries );
		$this->assertStringContainsString( "SHOW INDEX FROM `{$table}`", $this->queries[0] );
		$this->assertStringContainsString( "ALTER TABLE `{$table}`", $this->queries[1] );
		$this->assertStringContainsString( "SHOW INDEX FROM `{$table}`", $this->queries[2] );
		$this->assertSame( $posts, $wpdb->posts );
		$this->assertSame( $blog_id, get_current_blog_id() );

		$this->assertSame( 'none', extrachill_ensure_fulltext_index( self::$events, false )['action'], 'Repair is idempotent.' );
	}

	public function test_frontend_search_keeps_request_state_but_skips_the_main_query() {
		$this->go_to( home_url( '/?s=live+music' ) );
		$wp_query = $GLOBALS['wp_query'];

		$this->assertSame( 'live music', $wp_query->get( 's' ) );
		$this->assertTrue( $wp_query->get( 'extrachill_template_owned_search' ) );
		$this->assertSame( array(), $wp_query->posts );
		$this->assertSame( array(), $this->content_queries() );
		$this->assertSame( 0, $wp_query->found_posts );
		$this->assertSame( 0, $wp_query->max_num_pages );
	}

	public function test_canonical_query_uses_fulltext_and_hides_password_protected_posts() {
		switch_to_blog( self::$events );
		$table = self::posts_table( self::$events );

		// With `s`, core builds LIKE predicates and ordering for the plugin to replace.
		$sql = extrachill_fulltext_query( array( 's' => 'live music' ), 'live music' )->request;

		$match = "MATCH({$table}.post_title, {$table}.post_excerpt, {$table}.post_content) AGAINST('+live +music' IN BOOLEAN MODE)";
		$this->assertSame( '', $GLOBALS['wpdb']->last_error );
		$this->assertStringContainsString( " AND {$match}", $sql );
		$this->assertStringNotContainsString( 'LIKE', $sql );
		$this->assertStringContainsString( "{$table}.post_password = ''", $sql );
		$this->assertStringContainsString( "ORDER BY {$match} DESC", $sql );
		$this->assertStringNotContainsString( 'music*', $sql, 'No broad prefix expansion.' );
		$this->assertStringNotContainsString( 'live*', $sql, 'No broad prefix expansion.' );
	}

	public function test_secondary_and_empty_searches_are_not_template_owned() {
		$secondary = new WP_Query( array( 's' => 'live music' ) );
		$this->assertTrue( $secondary->is_search() );
		$this->assertSame( '', $secondary->get( 'extrachill_template_owned_search' ) );

		$this->go_to( home_url( '/?s=' ) );
		$wp_query = $GLOBALS['wp_query'];
		$this->assertTrue( $wp_query->is_main_query() );
		$this->assertTrue( $wp_query->is_search() );
		$this->assertSame( '', $wp_query->get( 'extrachill_template_owned_search' ) );
	}

	public function test_missing_index_fails_closed() {
		$this->set_events_index( null );
		switch_to_blog( self::$events );
		extrachill_get_fulltext_index_status( true );

		$this->go_to( home_url( '/?s=festival' ) );
		$wp_query = $GLOBALS['wp_query'];
		$this->assertSame( 'festival', $wp_query->get( 's' ) );
		$this->assertSame( array(), $wp_query->posts );
		$this->assertSame( array(), $this->content_queries() );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Search index is not ready' );
		extrachill_fulltext_query( array(), 'festival' );
	}
}

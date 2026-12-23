<?php
/**
 * Shared base for search tests that read several network sites.
 *
 * @package ExtraChill\Search
 */

/**
 * Creates the community and events sites at their production IDs and domains.
 *
 * InnoDB FULLTEXT only matches committed rows, so subclasses create the posts
 * they search for in wpSetUpBeforeClass(). Deleting the sites removes them.
 */
abstract class SearchNetworkTestCase extends WP_UnitTestCase {

	protected const EVENTS_HOST    = 'events.extrachill.com';
	protected const COMMUNITY_HOST = 'community.extrachill.com';

	/** @var int */
	protected static $events;

	/** @var int */
	protected static $community;

	/** @var string[] SQL sent to the database during the test. */
	protected $queries = array();

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$community = (int) ec_get_blog_id( 'community' );
		self::$events    = (int) ec_get_blog_id( 'events' );
		self::create_site( self::$community, self::COMMUNITY_HOST );
		self::create_site( self::$events, self::EVENTS_HOST );
		extrachill_ensure_fulltext_index( get_main_site_id(), true );
	}

	public static function wpTearDownAfterClass() {
		wp_delete_site( self::$events );
		wp_delete_site( self::$community );
	}

	public function set_up() {
		parent::set_up();
		wp_cache_flush();

		// The plugin builds its site map once per process, so the sites must exist by now.
		$this->assertSame( array( get_main_site_id(), self::$community, self::$events ), wp_list_pluck( extrachill_get_network_sites(), 'id' ) );

		$this->queries = array();
		add_filter(
			'query',
			function ( $sql ) {
				$this->queries[] = $sql;
				return $sql;
			}
		);
	}

	/**
	 * Create a site at a fixed ID, which wp_insert_site() cannot assign, and run the real setup hooks.
	 *
	 * @param int    $blog_id Site ID.
	 * @param string $domain  Site domain.
	 */
	private static function create_site( $blog_id, $domain ) {
		global $wpdb;

		$now = current_time( 'mysql', true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable test site.
			$wpdb->blogs,
			array(
				'blog_id'      => $blog_id,
				'site_id'      => get_current_network_id(),
				'domain'       => $domain,
				'path'         => '/',
				'registered'   => $now,
				'last_updated' => $now,
				'public'       => 1,
			)
		);
		clean_blog_cache( $blog_id );
		do_action( 'wp_initialize_site', get_site( $blog_id ), array( 'title' => $domain ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core hook.
	}

	/**
	 * Posts table name of a site.
	 *
	 * @param int $blog_id Site ID.
	 * @return string
	 */
	protected static function posts_table( $blog_id ) {
		return $GLOBALS['wpdb']->get_blog_prefix( $blog_id ) . 'posts';
	}

	/**
	 * Post searches run so far: WP_Query selects using MATCH, REGEXP or LIKE.
	 *
	 * @return string[]
	 */
	protected function content_queries() {
		return array_values( preg_grep( '/^\s*SELECT\s+(?:SQL_CALC_FOUND_ROWS\s+)?\w*posts\..*(?:MATCH\(|REGEXP|LIKE)/s', $this->queries ) );
	}
}

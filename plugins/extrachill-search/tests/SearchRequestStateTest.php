<?php
/**
 * Search requests across the network: query count, candidate cache, blog context, ordering and thread grouping.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

require_once __DIR__ . '/support/SearchNetworkTestCase.php';

class SearchRequestStateTest extends SearchNetworkTestCase {

	private const CACHE_GROUP = 'extrachill-search-candidates';

	/** Arguments the network search passes for one site's candidate query. */
	private const CANDIDATE_ARGS = array(
		'post_type'      => array( 'post' ),
		'post_status'    => array( 'publish' ),
		'posts_per_page' => 200,
		'fields'         => 'ids',
		'orderby'        => 'date',
		'order'          => 'DESC',
		'no_found_rows'  => true,
	);

	/** @var array<string,int> Post IDs by fixture name. */
	private static $ids = array();

	/** @var WP_Object_Cache|null Suite cache replaced by record_cache_writes(). */
	private $original_cache = null;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		$event = array(
			'post_type'    => 'data_machine_events',
			'post_title'   => 'Needlefest',
			'post_content' => 'Needlefest music lineup 210',
		);
		$posts = array(
			self::$events    => array(
				'needle_1'        => array( 'post_date' => '2024-08-23 12:00:00' ) + $event,
				'needle_2'        => array( 'post_date' => '2024-08-22 12:00:00' ) + $event,
				'needle_3'        => array( 'post_date' => '2024-08-21 12:00:00' ) + $event,
				'needle_draft'    => array( 'post_status' => 'draft' ) + $event,
				'needle_password' => array( 'post_password' => 'secret' ) + $event,
				'sort_middle'     => array( 'post_title' => 'Sortfest', 'post_content' => '', 'post_date' => '2025-06-01 12:00:00' ) + $event,
				'sort_oldest'     => array( 'post_title' => 'Sortfest', 'post_content' => '', 'post_date' => '2019-01-01 12:00:00' ) + $event,
				'sort_newest'     => array( 'post_title' => 'Sortfest', 'post_content' => '', 'post_date' => '2026-02-01 12:00:00' ) + $event,
			),
			self::$community => array(
				'needle_topic' => array( 'post_type' => 'topic', 'post_title' => 'Needlefest meetup', 'post_content' => '' ),
				// Closed topics are not searched, but their published replies are.
				'thread'       => array( 'post_type' => 'topic', 'post_title' => 'A.I. in Music', 'post_name' => 'a-i-in-music', 'post_content' => 'Discuss.', 'post_status' => 'closed', 'post_date' => '2024-01-01 12:00:00' ),
				'other_1'      => array( 'post_type' => 'topic', 'post_title' => 'Studio notes', 'post_content' => 'AI music gear', 'post_date' => '2024-01-02 12:00:00' ),
				'other_2'      => array( 'post_type' => 'topic', 'post_title' => 'Mixing notes', 'post_content' => 'AI music gear', 'post_date' => '2024-01-01 12:00:00' ),
			),
		);
		foreach ( $posts as $blog_id => $site_posts ) {
			switch_to_blog( $blog_id );
			foreach ( $site_posts as $name => $post ) {
				self::$ids[ $name ] = $factory->post->create( $post );
			}
			if ( self::$community === $blog_id ) {
				foreach ( array( 'reply' => 'AI music is worth discussing.', 'best_reply' => 'AI music and more AI music.' ) as $name => $content ) {
					self::$ids[ $name ] = $factory->post->create(
						array(
							'post_type'    => 'reply',
							'post_parent'  => self::$ids['thread'],
							'post_title'   => '',
							'post_content' => $content,
							'post_date'    => '2024-01-03 12:00:00',
							'menu_order'   => 'reply' === $name ? 1 : 2,
						)
					);
				}
			}
			restore_current_blog();
		}
	}

	public function tear_down() {
		if ( null !== $this->original_cache ) {
			$GLOBALS['wp_object_cache'] = $this->original_cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the suite cache.
		}
		parent::tear_down();
	}

	/**
	 * Make a frontend search request on the events site, two results per page.
	 *
	 * @param string $query_string Request query string.
	 * @return array First page of rendered results.
	 */
	private function request( $query_string ) {
		if ( get_current_blog_id() !== self::$events ) {
			switch_to_blog( self::$events );
		}
		update_option( 'posts_per_page', 2 );
		$this->go_to( home_url( '/?' . $query_string ) );
		return extrachill_get_search_results();
	}

	/**
	 * Render the second page. A second go_to() would flush the object cache that pagination relies on.
	 *
	 * @return array
	 */
	private function second_page() {
		set_query_var( 'paged', 2 );
		return extrachill_get_search_results();
	}

	/**
	 * Fixture IDs by name.
	 *
	 * @param string ...$names Fixture names.
	 * @return int[]
	 */
	private function ids( ...$names ) {
		return array_map( static fn( $name ) => self::$ids[ $name ], $names );
	}

	/**
	 * Swap in core's own object cache, recording writes: core keeps no expiry to inspect afterwards.
	 *
	 * @return object Cache with `sets`, `adds` and `deletes` lists for the candidate group.
	 */
	private function record_cache_writes() {
		$this->original_cache = $GLOBALS['wp_object_cache'];
		$cache                = new class() extends WP_Object_Cache {
			public $sets    = array();
			public $adds    = array();
			public $deletes = array();

			public function set( $key, $data, $group = 'default', $expire = 0 ) {
				if ( 'extrachill-search-candidates' === $group && ! str_ends_with( $key, '-lock' ) ) {
					$this->sets[] = array( $key, $expire );
				}
				return parent::set( $key, $data, $group, $expire );
			}

			public function add( $key, $data, $group = 'default', $expire = 0 ) {
				if ( 'extrachill-search-candidates' === $group ) {
					$this->adds[] = $key;
				}
				return parent::add( $key, $data, $group, $expire );
			}

			public function delete( $key, $group = 'default', $deprecated = false ) {
				if ( 'extrachill-search-candidates' === $group ) {
					$this->deletes[] = $key;
				}
				return parent::delete( $key, $group, $deprecated );
			}
		};
		$cache->add_global_groups( array_keys( $this->original_cache->global_groups ) );
		$cache->switch_to_blog( get_current_blog_id() );
		$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Records real cache writes.
		return $cache;
	}

	/**
	 * Run a callback and assert that it left the blog context as it was.
	 *
	 * @param callable $callback Callback.
	 * @return mixed Callback result, or the Error it threw.
	 */
	private function assert_restores_blog( callable $callback ) {
		$blog_id = get_current_blog_id();
		$stack   = $GLOBALS['_wp_switched_stack'];
		try {
			$result = $callback();
		} catch ( Error $error ) {
			$result = $error;
		}
		$this->assertSame( $blog_id, get_current_blog_id() );
		$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );
		return $result;
	}

	public function test_site_request_runs_one_bounded_query_and_paginates_from_cache() {
		switch_to_blog( self::$events );
		$this->go_to( home_url( '/?s=needlefest' ) );
		$this->assertTrue( $GLOBALS['wp_query']->is_search() );
		$this->assertSame( array(), $GLOBALS['wp_query']->posts, 'The frontend main query is short-circuited.' );
		$this->assertSame( array(), $this->content_queries(), 'The discarded main query runs no content search.' );

		$page    = $this->request( 's=needlefest' );
		$queries = $this->content_queries();
		$table   = self::posts_table( self::$events );
		$this->assertCount( 1, $queries );
		$this->assertStringNotContainsString( '*', $queries[0], 'No prefix expansion and no complete post rows.' );
		$this->assertMatchesRegularExpression( "/^\s*SELECT\s+{$table}\.ID\s+FROM/", $queries[0] );
		$this->assertStringContainsString( 'LIMIT 0, 200', $queries[0] );
		$this->assertSame( 3, $page['total'], 'Drafts and password-protected posts are not counted.' );
		$this->assertSame( $this->ids( 'needle_1', 'needle_2' ), wp_list_pluck( $page['results'], 'ID' ) );

		$this->queries = array();
		$page          = $this->second_page();
		$this->assertSame( array(), $this->content_queries(), 'Warm pagination reuses the candidates.' );
		$this->assertSame( $this->ids( 'needle_3' ), wp_list_pluck( $page['results'], 'ID' ) );
	}

	public function test_network_request_runs_one_query_per_site() {
		$page    = $this->request( 's=needlefest&search_scope=network' );
		$queries = $this->content_queries();

		$this->assertSame( 4, $page['total'] );
		$this->assertCount( 3, $queries );
		foreach ( array( get_main_site_id(), self::$community, self::$events ) as $index => $blog_id ) {
			$this->assertStringContainsString( 'FROM ' . self::posts_table( $blog_id ) . ' ', $queries[ $index ] );
		}
	}

	public function test_broad_searches_share_cached_candidates_and_selective_ones_query_once() {
		$this->assertNotEmpty( extrachill_network_search( 'music', array( self::EVENTS_HOST ) ) );
		$this->assertNotEmpty( extrachill_network_search( 'MUSIC', array( self::EVENTS_HOST ) ) );
		$this->assertNotEmpty( extrachill_network_search( 'needlefest 210', array( self::EVENTS_HOST ) ) );

		$queries = $this->content_queries();
		$this->assertCount( 2, $queries );
		$this->assertStringContainsString( "'+music'", $queries[0] );
		$this->assertStringNotContainsString( '+music*', $queries[0] );
	}

	public function test_candidate_cache_identity_is_private_scoped_and_bounded() {
		$user_id = self::factory()->user->create();
		$this->assertFalse( extrachill_get_candidate_cache_identity( self::CANDIDATE_ARGS, 'private search' ), 'Selective terms are not cached.' );

		$public = extrachill_get_candidate_cache_identity( self::CANDIDATE_ARGS, 'secretterm' );
		$this->assertStringNotContainsString( 'secretterm', $public['key'] );
		$this->assertSame( $public, extrachill_get_candidate_cache_identity( self::CANDIDATE_ARGS, 'secretterm' ) );

		wp_set_current_user( $user_id );
		$this->assertNotSame( $public['digest'], extrachill_get_candidate_cache_identity( self::CANDIDATE_ARGS, 'secretterm' )['digest'], 'Password visibility is part of the identity.' );
		wp_set_current_user( 0 );

		$ascending = array( 'order' => 'ASC' ) + self::CANDIDATE_ARGS;
		$this->assertNotSame( $public['digest'], extrachill_get_candidate_cache_identity( $ascending, 'secretterm' )['digest'], 'Ordering is part of the identity.' );

		switch_to_blog( self::$community );
		$this->assertNotSame( $public['key'], extrachill_get_candidate_cache_identity( self::CANDIDATE_ARGS, 'secretterm' )['key'], 'Sites use separate slots.' );
		restore_current_blog();

		$keys = array();
		for ( $index = 0; $index < 200; ++$index ) {
			$keys[ extrachill_get_candidate_cache_identity( self::CANDIDATE_ARGS, 'term' . $index )['key'] ] = true;
		}
		$this->assertLessThanOrEqual( 64, count( $keys ) );
	}

	public function test_cold_broad_search_fills_one_short_lived_slot_until_content_changes() {
		$cache = $this->record_cache_writes();

		extrachill_network_search( 'music', array( self::EVENTS_HOST ) );

		$this->assertCount( 1, $cache->sets );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $cache->sets[0][1] );
		$this->assertSame( array( $cache->sets[0][0] . '-lock' ), $cache->adds, 'Filling the slot takes one atomic lock.' );
		$this->assertSame( $cache->adds, $cache->deletes );
		switch_to_blog( self::$events );
		$this->assertIsArray( wp_cache_get( $cache->sets[0][0], self::CACHE_GROUP ) );
		$this->assertFalse( wp_cache_get( $cache->adds[0], self::CACHE_GROUP ), 'The lock is released.' );
		wp_update_post( array( 'ID' => self::$ids['needle_1'], 'comment_status' => 'closed' ) );
		restore_current_blog();

		extrachill_network_search( 'music', array( self::EVENTS_HOST ) );
		$this->assertCount( 2, $this->content_queries(), 'Changed content is searched again.' );
	}

	public function test_short_words_run_no_query_outside_the_allowlisted_sites() {
		$this->assertSame( array(), extrachill_network_search( 'ai music', array( self::EVENTS_HOST ) ) );
		$this->assertSame( array(), $this->content_queries() );
		$this->assertTrue( $this->request( 's=x' )['too_short'] );
	}

	public function test_empty_search_and_fallback_stay_empty() {
		$found = $this->assert_restores_blog( static fn() => extrachill_network_search( 'absentterm', array( self::EVENTS_HOST ), array( 'return_count' => true ) ) );

		$this->assertSame( array(), $found['results'] );
		$this->assertSame( 0, $found['total'] );
		$this->assertCount( 2, $this->content_queries(), 'The canonical query and its fallback both ran.' );
	}

	public function test_blog_context_is_restored_when_a_site_has_no_post_types() {
		add_filter( 'extrachill_search_site_post_types', '__return_empty_array' );

		$this->assertSame( array(), $this->assert_restores_blog( static fn() => extrachill_network_search( 'needlefest', array( self::EVENTS_HOST ) ) ) );
	}

	public function test_blog_context_is_restored_when_a_search_throws() {
		add_filter(
			'extrachill_search_site_post_types',
			static function () {
				throw new Error( 'Post type failure' );
			}
		);

		$error = $this->assert_restores_blog( static fn() => extrachill_network_search( 'needlefest', array( self::EVENTS_HOST ) ) );
		$this->assertInstanceOf( Error::class, $error );
		$this->assertSame( 'Post type failure', $error->getMessage() );
	}

	public function test_failed_fallback_removes_only_its_own_search_filter() {
		$unrelated = static fn( $search ) => $search;
		add_filter( 'posts_search', $unrelated );
		$callbacks = $GLOBALS['wp_filter']['posts_search']->callbacks;
		add_filter(
			'posts_request',
			static function () {
				throw new Error( 'Query failure' );
			}
		);

		$error = $this->assert_restores_blog(
			static fn() => extrachill_word_level_search_fallback(
				'needlefest',
				array( self::$events ),
				array(
					'post_status' => array( 'publish' ),
					'orderby'     => 'date',
					'order'       => 'DESC',
					'meta_query'  => null,
					'tax_query'   => null,
				)
			)
		);

		$this->assertInstanceOf( Error::class, $error );
		$this->assertSame( 'Query failure', $error->getMessage() );
		$this->assertSame( 10, has_filter( 'posts_search', $unrelated ) );
		$this->assertSame( $callbacks, $GLOBALS['wp_filter']['posts_search']->callbacks );
	}

	/** The requested sort orders rendered results and keeps pagination exact (extrachill#1539). */
	public function test_requested_sort_orders_pages() {
		$page = $this->request( 's=sortfest&sort=oldest' );
		$this->assertSame( $this->ids( 'sort_oldest', 'sort_middle' ), wp_list_pluck( $page['results'], 'ID' ) );
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( $this->ids( 'sort_newest' ), wp_list_pluck( $this->second_page()['results'], 'ID' ) );

		$page = $this->request( 's=sortfest&sort=recent' );
		$this->assertSame( $this->ids( 'sort_newest', 'sort_middle' ), wp_list_pluck( $page['results'], 'ID' ) );
	}

	public function test_forum_hits_collapse_into_threads_before_paging() {
		switch_to_blog( self::$community );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( '_bbp_replies_per_page', 2 );
		restore_current_blog();

		$page  = $this->assert_restores_blog(
			function () {
				$page = $this->request( 's=AI+music&search_scope=network' );
				restore_current_blog();
				return $page;
			}
		);
		$first = $page['results'][0];
		$this->assertSame( 3, $page['total'], 'Two replies in one thread are one result.' );
		$this->assertSame( self::$ids['best_reply'], $first['ID'] );
		$this->assertSame( 2, $first['matching_replies'] );
		$this->assertSame( get_home_url( self::$community, '/t/a-i-in-music/page/2/#post-' . self::$ids['best_reply'] ), $first['permalink'] );

		switch_to_blog( self::$events );
		$this->assertSame( $this->ids( 'other_2' ), wp_list_pluck( $this->second_page()['results'], 'ID' ), 'Threads are grouped before the page is cut.' );
		restore_current_blog();

		// Reopened, the topic itself matches too.
		switch_to_blog( self::$community );
		wp_update_post( array( 'ID' => self::$ids['thread'], 'post_status' => 'publish' ) );
		restore_current_blog();
		$first = $this->request( 's=AI+music&search_scope=network' )['results'][0];
		$this->assertSame( self::$ids['thread'], $first['ID'] );
		$this->assertSame( 2, $first['matching_replies'], 'The topic does not count as a reply.' );
		$this->assertSame( get_home_url( self::$community, '/t/a-i-in-music/' ), $first['permalink'], 'A topic card links straight to the topic, not to a reply or a redirect.' );

		$raw = extrachill_network_search( 'AI music', array( self::COMMUNITY_HOST ) );
		$this->assertCount( 5, $raw, 'Callers that do not group still get every hit.' );
		$this->assertSame( $this->ids( 'thread', 'best_reply', 'reply' ), array_slice( wp_list_pluck( $raw, 'ID' ), 0, 3 ) );
	}

	public function test_single_reply_is_not_labelled_as_a_group() {
		$raw  = extrachill_network_search( 'AI music', array( self::COMMUNITY_HOST ) );
		$lone = array_values( wp_list_filter( $raw, array( 'ID' => self::$ids['reply'] ) ) );
		$this->assertCount( 1, $lone );

		$grouped = extrachill_group_search_threads( $lone, 'AI music' );

		$this->assertCount( 1, $grouped );
		$this->assertArrayNotHasKey( 'matching_replies', $grouped[0] );
	}
}

<?php
/**
 * Which cached pages a post change, a code change or a direct purge removes.
 *
 * @package ExtraChillCache
 */

require_once dirname( __DIR__ ) . '/support/CacheTestCase.php';

final class PurgeTest extends CacheTestCase {

	public function set_up() {
		parent::set_up();
		// Nobody is signed in: purging must work for cron jobs, workers and webhooks.
		wp_set_current_user( 0 );
		register_post_status( 'public-custom', array( 'public' => true ) );
	}

	public function tear_down() {
		unset( $GLOBALS['wp_post_statuses']['public-custom'] );
		parent::tear_down();
	}

	public static function hooks(): array {
		return array(
			'transition receives both statuses and the post' => array( 'transition_post_status', 'extrachill_cache_purge_on_post_transition', 3 ),
			'deletion receives the post object'              => array( 'before_delete_post', 'extrachill_cache_purge_on_post_delete', 2 ),
			'legacy action receives one post ID'             => array( 'purge_post_cache', 'extrachill_cache_purge_on_post_change', 1 ),
			'internal action receives a post ID and scope'    => array( 'extrachill_cache_purge_post', 'extrachill_cache_purge_post', 2 ),
			'plugin or theme update'                         => array( 'upgrader_process_complete', 'extrachill_cache_purge_all', 0 ),
			'plugin activation'                              => array( 'activated_plugin', 'extrachill_cache_purge_all', 0 ),
			'plugin deactivation'                            => array( 'deactivated_plugin', 'extrachill_cache_purge_all', 0 ),
		);
	}

	/**
	 * @dataProvider hooks
	 */
	public function test_hooks_pass_the_arguments_each_callback_needs( string $hook, string $callback, int $accepted_args ): void {
		$this->assertSame( 10, has_action( $hook, $callback ) );
		$this->assertSame( $accepted_args, $GLOBALS['wp_filter'][ $hook ]->callbacks[10][ $callback ]['accepted_args'] );
	}

	public static function transitions(): array {
		return array(
			'initial draft creation'   => array( 'new', 'draft', false ),
			'draft update'             => array( 'draft', 'draft', false ),
			'draft to pending'         => array( 'draft', 'pending', false ),
			'pending update'           => array( 'pending', 'pending', false ),
			'pending to draft'         => array( 'pending', 'draft', false ),
			'private to trash'         => array( 'private', 'trash', false ),
			'initial publish creation' => array( 'new', 'publish', true ),
			'pending to publish'       => array( 'pending', 'publish', true ),
			'published update'         => array( 'publish', 'publish', true ),
			'publish to draft'         => array( 'publish', 'draft', true ),
			'publish to trash'         => array( 'publish', 'trash', true ),
			'custom public status'     => array( 'draft', 'public-custom', true ),
		);
	}

	/**
	 * @dataProvider transitions
	 */
	public function test_only_changes_to_public_posts_purge( string $old_status, string $new_status, bool $purges ): void {
		$post_id = 'new' === $old_status ? 0 : $this->create_post( $old_status );
		$this->cache_both_sites();
		$transitions = $this->record_hook( 'transition_post_status' );

		if ( 0 === $post_id ) {
			$this->create_post( $new_status );
		} elseif ( 'trash' === $new_status ) {
			wp_trash_post( $post_id );
		} else {
			$this->update_post( $post_id, array( 'post_status' => $new_status ) );
		}

		$this->assertSame( array( $new_status, $old_status ), array_slice( $transitions[0], 0, 2 ) );
		$this->assert_site_purged( $purges );
	}

	public static function programmatic_actions(): array {
		return array(
			'legacy action'   => array( 'purge_post_cache' ),
			'internal action' => array( 'extrachill_cache_purge_post' ),
		);
	}

	/**
	 * @dataProvider programmatic_actions
	 */
	public function test_programmatic_actions_purge_without_a_capability_check( string $action ): void {
		$post_id = $this->create_post( 'publish' );
		$this->cache_both_sites();
		$capability_checks = $this->record_hook( 'map_meta_cap' );

		$this->assertFalse( current_user_can( 'edit_post', $post_id ) );
		$this->assertNotCount( 0, $capability_checks );
		$capability_checks->exchangeArray( array() );
		do_action( $action, $post_id );

		$this->assert_site_purged( true );
		$this->assertCount( 0, $capability_checks );
	}

	public function test_an_update_with_nobody_signed_in_purges(): void {
		$post_id = $this->create_post( 'publish' );
		$this->cache_both_sites();
		$this->assertFalse( current_user_can( 'edit_post', $post_id ) );

		$this->update_post( $post_id, array( 'post_title' => 'Changed' ) );

		$this->assert_site_purged( true );
	}

	public function test_an_update_from_cron_purges(): void {
		$post_id = $this->create_post( 'publish' );
		$this->cache_both_sites();
		add_filter( 'wp_doing_cron', '__return_true' );

		$this->update_post( $post_id, array( 'post_title' => 'Changed' ) );

		$this->assert_site_purged( true );
	}

	public function test_saving_a_revision_does_not_purge(): void {
		$post_id = $this->create_post( 'publish' );
		$this->cache_both_sites();

		$revision_id = _wp_put_post_revision( $post_id );
		$this->assertSame( $post_id, wp_is_post_revision( $revision_id ) );
		extrachill_cache_purge_post( $revision_id );

		$this->assert_site_purged( false );
	}

	public function test_saving_an_autosave_does_not_purge(): void {
		$post_id = $this->create_post( 'publish' );
		$this->cache_both_sites();

		$autosave_id = _wp_put_post_revision( $post_id, true );
		$this->assertSame( $post_id, wp_is_post_autosave( $autosave_id ) );
		extrachill_cache_purge_post( $autosave_id );

		$this->assert_site_purged( false );
	}

	public function test_invalid_post_ids_do_not_purge(): void {
		// Post 1 must exist, or "true", 1.5 and "1 invalid" would be ignored as missing posts.
		if ( ! get_post( 1 ) ) {
			$this->assertSame( 1, self::factory()->post->create( array( 'import_id' => 1 ) ) );
		}
		$this->assertNull( get_post( 999999 ) );
		$this->cache_both_sites();

		foreach ( array( 0, -1, 1.5, true, '1 invalid', 999999 ) as $post_id ) {
			extrachill_cache_purge_post( $post_id );
		}

		$this->assert_site_purged( false );
	}

	public function test_deleting_a_draft_does_not_purge(): void {
		$post_id = $this->create_post( 'draft' );
		$this->cache_both_sites();

		$this->assertInstanceOf( WP_Post::class, wp_delete_post( $post_id, true ) );

		$this->assert_site_purged( false );
	}

	public function test_deleting_a_published_post_purges(): void {
		$post_id = $this->create_post( 'publish' );
		$this->cache_both_sites();

		$this->assertInstanceOf( WP_Post::class, wp_delete_post( $post_id, true ) );

		$this->assert_site_purged( true );
	}

	public function test_a_deletion_without_the_post_object_looks_the_post_up(): void {
		$post_id = $this->create_post( 'publish' );
		$this->cache_both_sites();

		extrachill_cache_purge_on_post_delete( $post_id );

		$this->assert_site_purged( true );
	}

	public function test_publishing_purges_and_announces_only_the_current_site(): void {
		switch_to_blog( self::$second_site );
		$post_id = $this->create_post( 'pending' );
		$this->cache_both_sites();
		$purged = $this->record_hook( 'extrachill_cache_purged' );

		$this->update_post( $post_id, array( 'post_status' => 'publish' ) );

		$this->assert_site_purged( true );
		$this->assertSame( array( array( self::$second_site ) ), $purged->getArrayCopy() );
	}

	public function test_exact_urls_are_deleted_from_the_current_site_only(): void {
		switch_to_blog( self::$second_site );
		$post_id = $this->create_post( 'publish', 'page' );
		$one     = home_url( '/one/' );
		$two     = home_url( '/two/' );
		$this->cache_both_sites();
		$this->cache_page( $one );
		$this->cache_page( $two );
		$this->cache_page( $one, 1 );
		add_filter( 'extrachill_cache_post_change_urls', static fn() => array( $one, $one, false, $two ) );

		extrachill_cache_purge_post( $post_id );

		$this->assert_not_cached( $one );
		$this->assert_not_cached( $two );
		$this->assert_cached( $one, 1 );
		$this->assert_site_purged( false );
	}

	public function test_permalink_only_action_leaves_other_pages_cached(): void {
		$post_id = $this->create_post( 'publish' );
		$url     = get_permalink( $post_id );
		$this->cache_both_sites();
		$this->cache_page( $url );

		do_action( 'extrachill_cache_purge_post', $post_id, true );

		$this->assert_not_cached( $url );
		$this->assert_site_purged( false );
	}

	public function test_a_post_without_exact_urls_purges_the_whole_site(): void {
		switch_to_blog( self::$second_site );
		$post_id = $this->create_post( 'publish', 'page' );
		$this->cache_both_sites();
		$urls = $this->record_hook( 'extrachill_cache_post_change_urls' );

		extrachill_cache_purge_post( $post_id );

		$this->assertSame( array( array( null, $post_id, 'page' ) ), $urls->getArrayCopy() );
		$this->assert_site_purged( true );
	}

	public static function code_changes(): array {
		return array(
			'plugin or theme update' => array( 'upgrader_process_complete', array( new stdClass(), array() ) ),
			'plugin activation'      => array( 'activated_plugin', array( 'example/example.php', true ) ),
			'plugin deactivation'    => array( 'deactivated_plugin', array( 'example/example.php', true ) ),
		);
	}

	/**
	 * A code change can alter the assets and markup of every site's pages.
	 *
	 * @dataProvider code_changes
	 */
	public function test_code_changes_purge_every_site( string $hook, array $args ): void {
		// Core's own update callbacks run on these hooks too.
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'No network in tests.' ) );
		$this->cache_both_sites();

		do_action( $hook, ...$args );

		$this->assertDirectoryDoesNotExist( EXTRACHILL_CACHE_DIR );
	}

	public function test_purge_all_removes_the_whole_tree_and_announces_it(): void {
		$this->cache_both_sites();
		$purged_all = $this->record_hook( 'extrachill_cache_purged_all' );

		extrachill_cache_purge_all();

		$this->assertDirectoryDoesNotExist( EXTRACHILL_CACHE_DIR );
		$this->assertCount( 1, $purged_all );
	}

	public function test_the_purge_source_has_no_capability_gate_or_lower_domain_names(): void {
		$source = (string) file_get_contents( EXTRACHILL_CACHE_PLUGIN_DIR . 'inc/purge.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local plugin file.

		$this->assertStringContainsString( 'function extrachill_cache_purge_post(', $source );
		$this->assertStringNotContainsString( 'current_user_can', $source );
		$this->assertDoesNotMatchRegularExpression( '/artist|venue|promoter|membership|link[ _-]?page/i', $source );
	}

	private function create_post( string $status, string $type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_status' => $status,
				'post_type'   => $type,
			)
		);
	}

	private function update_post( int $post_id, array $fields ): void {
		$this->assertSame( $post_id, wp_update_post( array( 'ID' => $post_id ) + $fields, true ) );
	}

	/** Cache the home page and one more page on both sites. */
	private function cache_both_sites(): void {
		foreach ( array( 1, self::$second_site ) as $blog_id ) {
			$this->cache_page( get_home_url( $blog_id, '/' ), $blog_id );
			$this->cache_page( get_home_url( $blog_id, '/about/' ), $blog_id );
		}
	}

	/** Assert that the current site lost every page, or none, and that the other site lost none. */
	private function assert_site_purged( bool $purged ): void {
		foreach ( array( 1, self::$second_site ) as $blog_id ) {
			if ( $purged && get_current_blog_id() === $blog_id ) {
				$this->assertDirectoryDoesNotExist( extrachill_cache_blog_dir( $blog_id ) );
				continue;
			}
			$this->assert_cached( get_home_url( $blog_id, '/' ), $blog_id );
			$this->assert_cached( get_home_url( $blog_id, '/about/' ), $blog_id );
		}
	}
}

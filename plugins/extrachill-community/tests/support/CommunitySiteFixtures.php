<?php
/**
 * Shared network fixtures for the Community WordPress tests.
 *
 * @package ExtraChillCommunity
 */

/**
 * Runs each test on the real Community site of a real multisite network.
 */
trait CommunitySiteFixtures {

	/**
	 * Site IDs this class added to the network.
	 *
	 * @var int[]
	 */
	private static $fixture_sites = array();

	/**
	 * Every created site by its canonical key; override to add more.
	 *
	 * Topic and reply forms read a member's venues from Events, and SQLite
	 * abandons the test's transaction when a query names a missing table.
	 */
	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'events' );
	}

	/** Create the canonical sites the class needs, once. */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		foreach ( static::fixture_site_keys() as $key ) {
			self::create_canonical_site( $key );
			ec_with_blog( (int) ec_get_blog_id( $key ), array( self::class, 'delete_starter_content' ) );
		}
		// Each site creates its drafts table on its first request.
		ec_with_blog( (int) ec_get_blog_id( 'community' ), 'extrachill_community_bbpress_drafts_install_table' );
		if ( in_array( 'events', static::fixture_site_keys(), true ) ) {
			self::create_event_dates_table();
		}
		wp_cache_flush();
		self::commit_transaction();
	}

	/** Drop the sites this class created. */
	public static function tear_down_after_class(): void {
		global $wpdb;
		foreach ( array_reverse( self::$fixture_sites ) as $blog_id ) {
			if ( get_main_site_id() === $blog_id ) {
				$wpdb->delete( $wpdb->blogs, array( 'blog_id' => $blog_id ) );
				clean_blog_cache( $blog_id );
				continue;
			}
			wp_delete_site( $blog_id );
		}
		self::$fixture_sites = array();
		self::commit_transaction();
		parent::tear_down_after_class();
	}

	/**
	 * Create one site at its production ID.
	 *
	 * Production resolves sites by the fixed IDs in ec_get_blog_ids(), and
	 * wp_insert_site() cannot assign an ID, so the row is inserted directly and
	 * core then builds the site's tables, options and roles.
	 */
	private static function create_canonical_site( string $key ): void {
		global $wpdb;
		$blog_id = (int) ec_get_blog_id( $key );
		if ( get_site( $blog_id ) ) {
			return;
		}
		$domain = (string) array_search( $blog_id, ec_get_domain_map(), true );
		$now    = current_time( 'mysql', true );
		$wpdb->insert(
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
		self::$fixture_sites[] = $blog_id;
		if ( get_main_site_id() === $blog_id ) {
			return;
		}

		$suppressed  = $wpdb->suppress_errors();
		$initialized = wp_initialize_site(
			$blog_id,
			array(
				'title'   => $key,
				'options' => array(
					'home'    => 'https://' . $domain,
					'siteurl' => 'https://' . $domain,
				),
			)
		);
		$wpdb->suppress_errors( $suppressed );
		if ( is_wp_error( $initialized ) ) {
			throw new RuntimeException( $key . ': ' . $initialized->get_error_message() );
		}
	}

	/**
	 * Create the dates table Data Machine Events keeps on the Events site.
	 *
	 * Rank points read it, and SQLite abandons the test's transaction when a
	 * query names a missing table.
	 */
	private static function create_event_dates_table(): void {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( (int) ec_get_blog_id( 'events' ) ) . 'datamachine_event_dates';
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i ( post_id bigint(20) unsigned NOT NULL, start_datetime datetime NOT NULL, end_datetime datetime NULL, PRIMARY KEY (post_id) )', $table ) );
	}

	/** Delete what core and bbPress publish on a new site, such as the "Hello world!" comment. */
	public static function delete_starter_content(): void {
		global $wpdb;
		foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->comments, $wpdb->commentmeta, $wpdb->term_relationships ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
		}
	}

	/** Start each test on the Community site with its production topic URLs. */
	public function set_up(): void {
		parent::set_up();
		$this->request_globals = array( $_SERVER, $_GET, $_POST, $_REQUEST );
		$this->request_blog_id = ec_network_request_blog_id();
		$this->use_production_main_urls();
		switch_to_blog( ec_get_blog_id( 'community' ) );
		// Network's guard returns to the request's site before a template renders.
		$GLOBALS['ec_network_request_blog_id'] = get_current_blog_id();
		add_action( 'bbp_locate_template', array( self::class, 'load_located_template' ), 10, 6 );
		update_option( '_bbp_include_root', 0 );
		update_option( '_bbp_topic_slug', 't' );
		$this->set_permalink_structure( '/%postname%/' );
		bbPress::register_post_types();
		bbp_add_rewrite_tags();
		bbp_add_rewrite_rules();
		bbp_add_permastructs();
		flush_rewrite_rules( false );
		if ( array() === bbp_get_template_stack() ) {
			// The suite loads bbPress after core's theme setup hooks have run.
			bbp_setup_theme();
			bbp_after_setup_theme();
		}
	}

	/** Give the main site, which core installs on localhost, its production URLs. */
	private function use_production_main_urls(): void {
		ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			static function (): void {
				update_option( 'home', 'https://extrachill.com' );
				update_option( 'siteurl', 'https://extrachill.com' );
				update_option( 'permalink_structure', '/%postname%/' );
			}
		);
	}

	/** Return to the site and request the suite was using. */
	public function tear_down(): void {
		list( $_SERVER, $_GET, $_POST, $_REQUEST ) = $this->request_globals;
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		$GLOBALS['ec_network_request_blog_id'] = $this->request_blog_id;
		if ( get_current_blog_id() !== $this->request_blog_id ) {
			// The guard cleared the switch stack while rendering a template.
			switch_to_blog( $this->request_blog_id );
			$GLOBALS['_wp_switched_stack'] = array();
			$GLOBALS['switched']           = false;
		}
		parent::tear_down();
	}

	/** Load bbPress template parts, which bbPress skips because core's suite turns WP_USE_THEMES off. */
	public static function load_located_template( $located, $name, $names, $locations, $load, $require_once ): void {
		if ( $load && $located && ! ( defined( 'WP_USE_THEMES' ) && WP_USE_THEMES ) ) {
			load_template( $located, $require_once );
		}
	}

	/**
	 * Superglobals as they were before the test.
	 *
	 * @var array[]
	 */
	private $request_globals = array();

	/** The site the suite's request was routed to. */
	private int $request_blog_id = 0;

	/** Create a member with a bbPress role on the Community site. */
	protected function create_member( string $role = 'bbp_participant', array $args = array() ): int {
		return ec_with_blog(
			(int) ec_get_blog_id( 'community' ),
			static function () use ( $role, $args ): int {
				$user_id = self::factory()->user->create( $args + array( 'role' => 'subscriber' ) );
				if ( '' !== $role ) {
					bbp_set_user_role( $user_id, $role );
				}
				return $user_id;
			}
		);
	}

	/** Create a published forum. */
	protected function create_forum( string $title = 'Music Discussion', array $args = array() ): int {
		return (int) bbp_insert_forum( $args + array( 'post_title' => $title ) );
	}

	/** Create a published topic with the metadata bbPress writes. */
	protected function create_topic( int $forum_id, array $args = array() ): int {
		return (int) bbp_insert_topic(
			$args + array(
				'post_parent'  => $forum_id,
				'post_title'   => 'Topic',
				'post_content' => 'Topic body',
			),
			array( 'forum_id' => $forum_id )
		);
	}

	/** Create a published reply with the metadata bbPress writes. */
	protected function create_reply( int $topic_id, array $args = array() ): int {
		return (int) bbp_insert_reply(
			$args + array(
				'post_parent'  => $topic_id,
				'post_content' => 'Reply body',
			),
			array(
				'forum_id' => bbp_get_topic_forum_id( $topic_id ),
				'topic_id' => $topic_id,
			)
		);
	}

	/**
	 * Let core print its own header and footer; the suite's theme has neither.
	 *
	 * Core reports that only the first time it loads each file, so a test cannot
	 * expect the notice without depending on which tests ran before it.
	 */
	protected function allow_core_header_and_footer(): void {
		remove_action( 'deprecated_file_included', array( $this, 'deprecated_function_run' ) );
		add_filter( 'deprecated_file_trigger_error', '__return_false' );
	}

	/** Load a real theme template file; the suite's active theme is not the network theme. */
	protected static function load_theme_file( string $file ): void {
		require_once WP_PLUGIN_DIR . '/extrachill/inc/' . $file;
	}

	/** Return what a template prints, dropping its buffers when it throws. */
	protected static function render( callable $callback ): string {
		$level = ob_get_level();
		ob_start();
		try {
			$callback();
			return (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/** Run a callback that redirects and exits; return the redirect it sends, or null. */
	protected static function capture_redirect( callable $callback ): ?array {
		$capture = static function ( string $location, int $status ): void {
			throw new RuntimeException( (string) wp_json_encode( array( $location, $status ) ) );
		};
		add_filter( 'wp_redirect', $capture, PHP_INT_MAX, 2 );
		try {
			$callback();
			return null;
		} catch ( RuntimeException $redirect ) {
			return json_decode( $redirect->getMessage(), true );
		} finally {
			remove_filter( 'wp_redirect', $capture, PHP_INT_MAX );
		}
	}
}

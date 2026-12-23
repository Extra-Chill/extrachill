<?php
/**
 * Publishing installed plugin docs with the real Markdown importer: which files are
 * published, where they land, who sees them, and what the hourly check reports.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.IniSet -- Fixtures are real files in the sandbox's plugins directory.

/**
 * Installs docs for two mapped plugins the suite does not mount. The sandbox's copy of
 * the platform map marks the team plugin private, because no real entry is private today.
 */
final class PublishPluginDocsTest extends DocsSiteTestCase {

	private const PUBLIC_REPO = 'plugins/extrachill-contact';
	private const TEAM_REPO   = 'plugins/extrachill-studio';

	/** Component => status its pages must get. */
	private const STATUSES = array(
		'extrachill-contact' => 'publish',
		'extrachill-studio'  => 'private',
	);

	/** Platform map file contents before the test. */
	private string $platform_map = '';

	/** Holds the captured error log and anything moved out of the plugins directory. */
	private string $scratch = '';

	/** The error_log setting before the test. */
	private string $previous_log = '';

	/** Source paths the importer has processed. */
	private array $imported = array();

	public function set_up() {
		parent::set_up();

		$this->platform_map = (string) file_get_contents( self::map_file() );
		$this->scratch      = WP_PLUGIN_DIR . '/ec-docs-scratch';
		mkdir( $this->scratch );
		$this->previous_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->scratch . '/error.log' );

		// Plugins mounted with their real docs count as published already.
		update_option( EXTRACHILL_DOCS_PUBLISHED_FINGERPRINTS_OPTION, extrachill_docs_plugin_docs_fingerprints( $this->plan() ) );

		foreach ( array_keys( self::STATUSES ) as $component ) {
			$dir = WP_PLUGIN_DIR . "/$component/docs/user";
			mkdir( $dir, 0777, true );
			file_put_contents( "$dir/start.md", "# Start\n\n[Other](other.md#part)\n" );
			file_put_contents( "$dir/README.md", "# Account help\n" );
		}
		$this->set_team_status( 'private' );

		add_filter(
			'markdown_db_import_post_data',
			function ( array $data, array $context ): array {
				$this->imported[] = $context['source_path'];
				return $data;
			},
			99,
			2
		);
	}

	public function tear_down() {
		ini_set( 'error_log', $this->previous_log );
		file_put_contents( self::map_file(), $this->platform_map );
		foreach ( array_keys( self::STATUSES ) as $component ) {
			$this->delete_tree( WP_PLUGIN_DIR . "/$component" );
		}
		$this->delete_tree( $this->scratch );
		unset( $GLOBALS['extrachill_docs_mdi_importing'], $GLOBALS['extrachill_docs_mdi_repo'] );
		parent::tear_down();
	}

	private static function map_file(): string {
		return EXTRACHILL_DOCS_PLUGIN_DIR . 'runner-configs/platform-map.yml';
	}

	private function delete_tree( string $path ): void {
		if ( is_dir( $path ) ) {
			foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $name ) {
				$this->delete_tree( "$path/$name" );
			}
			rmdir( $path );
		} elseif ( file_exists( $path ) ) {
			unlink( $path );
		}
	}

	/** Set the team plugin's page status in the platform map file. */
	private function set_team_status( string $status ): void {
		$key = '  ' . self::TEAM_REPO . ":\n";
		$this->assertSame( 1, substr_count( $this->platform_map, $key ) );
		file_put_contents( self::map_file(), str_replace( $key, $key . "    post_status: \"$status\"\n", $this->platform_map ) );
	}

	private function plan( string $repo = '' ): array {
		return extrachill_docs_plan_plugin_docs( extrachill_docs_load_platform_map(), WP_PLUGIN_DIR, $repo );
	}

	/** The layout as the importer sees it. */
	private function layout(): array {
		$layout = markdown_db_get_content_layout_profile( EXTRACHILL_DOCS_MDI_LAYOUT );
		$this->assertIsArray( $layout, 'The layout is registered.' );
		return $layout;
	}

	private function publish( string $repo, bool $dry_run = false ): array {
		return extrachill_docs_execute_publish_plugin_docs(
			array(
				'repo'    => $repo,
				'dry_run' => $dry_run,
			)
		);
	}

	private function run_hourly_check(): void {
		$this->imported = array();
		do_action( EXTRACHILL_DOCS_PUBLISH_CRON_HOOK );
	}

	private function page( string $path ): WP_Post {
		clean_post_cache( (int) get_page_by_path( $path )?->ID );
		$page = get_page_by_path( $path );
		$this->assertInstanceOf( WP_Post::class, $page, $path );
		return $page;
	}

	/** Every stored post and its meta. */
	private function stored_posts(): array {
		global $wpdb;
		return array(
			$wpdb->get_results( "SELECT * FROM {$wpdb->posts} ORDER BY ID", ARRAY_A ),
			$wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id", ARRAY_A ),
		);
	}

	/** Lines this plugin wrote to the error log. */
	private function reports(): array {
		$log = $this->scratch . '/error.log';
		return is_file( $log ) ? array_values( preg_grep( '/Extra Chill Docs:/', file( $log, FILE_IGNORE_NEW_LINES ) ) ) : array();
	}

	private function flagged(): array {
		return get_option( EXTRACHILL_DOCS_MISSING_DOCS_OPTION, array() );
	}

	private function fingerprints(): array {
		return get_option( EXTRACHILL_DOCS_PUBLISHED_FINGERPRINTS_OPTION, array() );
	}

	public function test_only_publishable_files_are_enumerated(): void {
		$paths = $this->layout()['enumerate']( WP_PLUGIN_DIR );

		foreach ( array_keys( self::STATUSES ) as $component ) {
			$this->assertSame( array( "$component/docs/user/start.md" ), array_values( preg_grep( "#^$component/#", $paths ) ) );
		}
		// The users plugin ships a real README.md next to its articles.
		$this->assertFileExists( WP_PLUGIN_DIR . '/extrachill-users/docs/user/README.md' );
		$this->assertContains( 'extrachill-users/docs/user/faqs.md', $paths );
		$this->assertSame( array(), preg_grep( '/README\.md$/', $paths ) );
	}

	public function test_readme_is_skipped_by_the_plan_the_layout_and_the_source_check(): void {
		foreach ( array_keys( self::STATUSES ) as $component ) {
			$this->assertSame(
				array(
					"plugins/$component/docs/user/README.md" => 'skipped_invalid_filename',
					"plugins/$component/docs/user/start.md"  => 'publish',
				),
				array_column( $this->plan( "plugins/$component" ), 'action', 'path' )
			);
		}
		$this->assertSame( array(), $this->layout()['map_source']( 'extrachill-contact/docs/user/README.md' ) );
		$this->assertNull( extrachill_docs_mdi_source( self::PUBLIC_REPO . '/docs/user/README.md' ) );
	}

	public function test_source_paths_cannot_leave_the_docs_directory(): void {
		$this->assertNotNull( extrachill_docs_mdi_source( self::TEAM_REPO . '/docs/user/evil.md' ) );
		$this->assertNull( extrachill_docs_mdi_source( self::TEAM_REPO . '/docs/user/../evil.md' ) );
	}

	public static function source_paths(): array {
		return array(
			'unprefixed README'    => array( 'extrachill-contact/docs/user/README.md', true ),
			'README identity'      => array( 'plugins/extrachill-studio/docs/user/README.md', true ),
			'real doc'             => array( 'plugins/extrachill-contact/docs/user/start.md', false ),
			'README of other repo' => array( 'other/docs/user/README.md', false ),
		);
	}

	/**
	 * @dataProvider source_paths
	 */
	public function test_cleanup_deletes_only_stray_posts( string $source_path, bool $stray ): void {
		$this->assertSame( $stray, extrachill_docs_is_stray_doc_source_path( $source_path ) );

		$post_id = self::factory()->post->create( array( 'meta_input' => array( '_markdown_source_path' => $source_path ) ) );
		$page_id = $this->create_page( 'readme', 0, array( 'meta_input' => array( '_markdown_source_path' => $source_path ) ) );

		$this->assertSame( $stray ? array( $post_id ) : array(), extrachill_docs_delete_stray_doc_posts() );
		$this->assertSame( ! $stray, get_post( $post_id ) instanceof WP_Post, 'A stray post is deleted, not trashed.' );
		$this->assertInstanceOf( WP_Post::class, get_post( $page_id ), 'Pages are never touched.' );
	}

	public static function components(): array {
		$cases = array();
		foreach ( self::STATUSES as $component => $status ) {
			$cases[ $status ] = array( $component, $status );
		}
		return $cases;
	}

	/**
	 * @dataProvider components
	 */
	public function test_publishing_a_plugin_creates_its_pages( string $component, string $status ): void {
		$repo   = "plugins/$component";
		$path   = "$component/docs/user/start.md";
		$parent = $this->plan( $repo )[1]['parent_slug'];
		$result = $this->publish( $repo );

		$this->assertTrue( $result['success'] );
		$this->assertSame( WP_PLUGIN_DIR, $result['rows'][0]['path'] );
		$this->assertSame( 1, $result['rows'][0]['candidate_count'], 'Only the requested plugin is imported.' );
		$this->assertSame( array( "$repo/docs/user/start.md" ), $this->imported );

		$parent_page = $this->page( $parent );
		$page        = $this->page( "$parent/start" );
		$this->assertSame( $status, $parent_page->post_status );
		$this->assertSame( $status, $page->post_status );
		$this->assertSame( 'Start', $page->post_title, 'The first heading becomes the title.' );
		$this->assertStringNotContainsString( '<h1', $page->post_content );
		$this->assertStringContainsString( 'href="' . home_url( "/$parent/other/#part" ) . '"', $page->post_content );
		$this->assertSame( "$repo/docs/user/start.md", get_post_meta( $page->ID, '_source_path', true ) );

		// The layout maps the file to its page and the page back to its file.
		$this->assertSame(
			array(
				'post_type'       => 'page',
				'post_name'       => 'start',
				'post_parent'     => $parent_page->ID,
				'source_identity' => "plugins/$path",
			),
			$this->layout()['map_source']( $path )
		);
		$this->assertSame( "plugins/$path", get_post_meta( $page->ID, '_markdown_source_identity', true ) );
		$this->assertSame( $path, $this->layout()['path_for_post']( $page ) );
	}

	public function test_a_real_plugin_publishes_its_articles_but_not_its_readme(): void {
		$files = array_map( static fn( string $file ): string => basename( $file, '.md' ), glob( WP_PLUGIN_DIR . '/extrachill-users/docs/user/*.md' ) );

		$this->assertTrue( $this->publish( 'plugins/extrachill-users' )['success'] );

		$children = get_posts(
			array(
				'post_type'      => 'page',
				'post_parent'    => $this->page( 'accounts' )->ID,
				'posts_per_page' => -1,
			)
		);
		$this->assertEqualsCanonicalizing( array_values( array_diff( $files, array( 'README' ) ) ), wp_list_pluck( $children, 'post_name' ) );
		$this->assertNull( get_page_by_path( 'readme', OBJECT, array( 'post', 'page' ) ) );
	}

	/**
	 * @dataProvider components
	 */
	public function test_import_filters_act_only_during_our_import( string $component, string $status ): void {
		$identity = "plugins/$component/docs/user/start.md";
		$context  = array( 'source_path' => $identity );
		$markdown = (string) file_get_contents( WP_PLUGIN_DIR . "/$component/docs/user/start.md" );
		$source   = new stdClass();

		$this->assertSame( array(), apply_filters( 'markdown_db_import_post_data', array(), $context, $source ) );
		$this->assertSame( $markdown, apply_filters( 'markdown_db_import_post_content', $markdown, $context, array(), $source ) );

		$GLOBALS['extrachill_docs_mdi_importing'] = true;
		$this->assertSame( $status, apply_filters( 'markdown_db_import_post_data', array(), $context, $source )['post_status'] );
		$content = apply_filters( 'markdown_db_import_post_content', $markdown, $context, array(), $source );
		$this->assertStringStartsWith( '# Start', $content, 'The importer still gets the heading.' );
		$this->assertStringContainsString( '/other/#part)', $content, 'Links are rewritten before conversion.' );
	}

	public function test_a_private_article_becomes_public_on_update(): void {
		$this->publish( self::PUBLIC_REPO );
		$page_id = $this->page( 'accounts/start' )->ID;
		wp_update_post(
			array(
				'ID'          => $page_id,
				'post_status' => 'private',
			)
		);
		$this->assertSame( 'private', get_post_status( $page_id ) );

		$result = $this->publish( self::PUBLIC_REPO );

		$this->assertSame( array( $page_id ), array_column( $result['rows'][0]['updated'], 'id' ) );
		$this->assertSame( 'publish', $this->page( 'accounts/start' )->post_status );
	}

	public function test_a_visibility_change_alone_republishes_the_pages(): void {
		$this->run_hourly_check();
		$before = $this->fingerprints();
		$this->assertSame( 'private', $this->page( 'studio/start' )->post_status );

		$this->set_team_status( 'publish' );
		$this->run_hourly_check();
		$after = $this->fingerprints();

		$this->assertNotSame( $before[ self::TEAM_REPO ], $after[ self::TEAM_REPO ] );
		$this->assertSame( array( self::TEAM_REPO . '/docs/user/start.md' ), $this->imported );
		$this->assertSame( 'publish', $this->page( 'studio' )->post_status );
		$this->assertSame( 'publish', $this->page( 'studio/start' )->post_status );

		$this->run_hourly_check();
		$this->assertSame( $after, $this->fingerprints(), 'The fingerprint is stable without changes.' );
		$this->assertSame( array(), $this->imported );
	}

	public function test_a_dry_run_succeeds_without_writing(): void {
		$before = $this->stored_posts();

		$result = $this->publish( self::TEAM_REPO, true );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'dry-run', $result['rows'][0]['mode'] );
		$this->assertSame( $before, $this->stored_posts() );
		$this->assertArrayNotHasKey( 'extrachill_docs_mdi_importing', $GLOBALS );
		$this->assertArrayNotHasKey( 'extrachill_docs_mdi_repo', $GLOBALS );
	}

	public function test_plugins_that_never_published_docs_stay_quiet(): void {
		$team_dir = WP_PLUGIN_DIR . '/extrachill-studio';
		rename( "$team_dir/docs/user/start.md", $this->scratch . '/start.md' );

		$this->run_hourly_check();
		$this->assertSame( array( self::PUBLIC_REPO . '/docs/user/start.md' ), $this->imported, 'Only the plugin with docs publishes.' );
		$this->assertSame( array(), $this->reports() );
		$this->assertSame( array(), $this->flagged() );

		rename( $team_dir, $this->scratch . '/studio' );
		$this->run_hourly_check();
		$this->assertSame( array(), $this->reports(), 'A missing plugin that never published is not reported.' );
		$this->assertSame( array(), $this->flagged() );

		rename( $this->scratch . '/studio', $team_dir );
		rename( $this->scratch . '/start.md', "$team_dir/docs/user/start.md" );
		$this->run_hourly_check();
		$this->assertArrayHasKey( self::PUBLIC_REPO, $this->fingerprints() );
		$this->assertArrayHasKey( self::TEAM_REPO, $this->fingerprints() );
	}

	public static function vanishing_paths(): array {
		return array(
			'docs folder'      => array( '/docs/user', 'no publishable docs files' ),
			'plugin directory' => array( '', 'plugin directory is missing' ),
			'only README left' => array( '/docs/user/start.md', 'no publishable docs files' ),
		);
	}

	/**
	 * @dataProvider vanishing_paths
	 */
	public function test_vanished_docs_are_reported_once_and_pages_stay( string $subpath, string $reason ): void {
		$path = WP_PLUGIN_DIR . '/extrachill-contact' . $subpath;
		$this->run_hourly_check();
		$fingerprints = $this->fingerprints();
		$posts        = $this->stored_posts();
		$this->page( 'accounts/start' );

		// Vanishing twice shows the report comes back after the flag clears.
		foreach ( array( 1, 2 ) as $count ) {
			rename( $path, $this->scratch . '/held' );
			foreach ( array( 'first', 'second' ) as $run ) {
				$this->run_hourly_check();
				$this->assertSame( array(), $this->imported, $run );
			}
			$this->assertCount( $count, $this->reports(), 'One report across two runs.' );
			$this->assertStringContainsString( self::PUBLIC_REPO, $this->reports()[ $count - 1 ] );
			$this->assertStringContainsString( $reason, $this->reports()[ $count - 1 ] );
			$this->assertSame( array( self::PUBLIC_REPO ), $this->flagged() );
			$this->assertSame( $fingerprints, $this->fingerprints() );
			$this->assertSame( $posts, $this->stored_posts() );

			rename( $this->scratch . '/held', $path );
			$this->run_hourly_check();
			$this->assertSame( array(), $this->flagged(), 'The flag clears when the docs return.' );
			$this->assertSame( $fingerprints, $this->fingerprints() );
			$this->assertSame( array(), $this->imported, 'Unchanged docs do not republish.' );
			$this->assertCount( $count, $this->reports() );
		}
	}

	public function test_docs_that_return_changed_are_republished(): void {
		$start = WP_PLUGIN_DIR . '/extrachill-contact/docs/user/start.md';
		$this->run_hourly_check();
		$before = $this->fingerprints();
		$page   = $this->page( 'accounts/start' );

		rename( $start, $this->scratch . '/held' );
		$this->run_hourly_check();
		$this->assertSame( array( self::PUBLIC_REPO ), $this->flagged() );

		rename( $this->scratch . '/held', $start );
		file_put_contents( $start, "# Start\n\nUpdated.\n" );
		$this->run_hourly_check();

		$this->assertSame( array( self::PUBLIC_REPO . '/docs/user/start.md' ), $this->imported );
		$this->assertSame( array(), $this->flagged() );
		$this->assertNotSame( $before[ self::PUBLIC_REPO ], $this->fingerprints()[ self::PUBLIC_REPO ] );
		$this->assertSame( $before[ self::TEAM_REPO ], $this->fingerprints()[ self::TEAM_REPO ] );
		$updated = $this->page( 'accounts/start' );
		$this->assertSame( $page->ID, $updated->ID );
		$this->assertStringContainsString( 'Updated.', $updated->post_content );
	}
}

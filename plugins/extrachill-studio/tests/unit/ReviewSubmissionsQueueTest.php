<?php
/**
 * Review submissions queue contract tests.
 *
 * The Studio Review tab is the only surface for the main-site blog review
 * queue: the plugin must not register a wp-admin page, and the list ability
 * must keep admitting pending team posts regardless of the Studio marker.
 *
 * @package ExtraChillStudio
 */

/**
 * Verify the wp-admin queue page is gone and the ability admission rule holds.
 */
class Test_Review_Submissions_Queue extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_plugin_registers_no_wp_admin_menu_pages(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array( $root . '/extrachill-studio.php' );
		$iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/inc', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}

		$this->assertFileDoesNotExist( $root . '/inc/review-queue.php' );
		foreach ( $files as $path ) {
			$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source scan.
			$this->assertDoesNotMatchRegularExpression( '/[\'"]admin_menu[\'"]/', $source, "{$path} must not hook admin_menu." );
			$this->assertStringNotContainsString( 'add_submenu_page', $source, "{$path} must not register a wp-admin submenu." );
			$this->assertStringNotContainsString( 'add_menu_page', $source, "{$path} must not register a wp-admin menu." );
		}

		$this->assertFalse( has_action( 'admin_menu', 'ec_studio_review_queue_register_page' ) );
		$this->assertFalse( function_exists( 'ec_studio_review_queue_register_page' ) );
		$this->assertFalse( function_exists( 'ec_studio_review_queue_render_page' ) );
		$this->assertFalse( function_exists( 'ec_studio_review_queue_format_datetime' ) );
		$this->assertFalse( defined( 'EC_STUDIO_REVIEW_QUEUE_SLUG' ) );
	}

	public function test_legacy_notification_cron_cleanup_is_still_hooked(): void {
		$this->assertNotFalse( has_action( 'init', 'ec_studio_review_queue_clear_legacy_notification_cron' ) );
	}

	public function test_list_admits_invitees_pending_post_without_studio_marker(): void {
		$main = (int) ec_get_blog_id( 'main' );
		$this->assertGreaterThan( 0, $main );

		switch_to_blog( $main );
		try {
			if ( ! get_role( 'extra_chill_pending' ) ) {
				add_role( 'extra_chill_pending', 'Extra Chill Pending', array( 'read' => true ) );
			}
			$author_id   = self::factory()->user->create( array( 'role' => 'extra_chill_pending' ) );
			$outsider_id = self::factory()->user->create( array( 'role' => 'author' ) );
			$reviewer_id = self::factory()->user->create( array( 'role' => 'editor' ) );

			$team_post = self::factory()->post->create(
				array(
					'post_author' => $author_id,
					'post_status' => 'pending',
					'post_title'  => 'Unmarked team submission',
				)
			);
			$outsider  = self::factory()->post->create(
				array(
					'post_author' => $outsider_id,
					'post_status' => 'pending',
				)
			);
			$this->assertSame( '', get_post_meta( $team_post, '_ec_studio_submission', true ) );
		} finally {
			restore_current_blog();
		}

		wp_set_current_user( $reviewer_id );
		$rows = ec_studio_list_review_submissions();

		$this->assertIsArray( $rows );
		$by_id = array_column( $rows, null, 'id' );
		$this->assertArrayHasKey( $team_post, $by_id, 'Pending team post without the Studio marker must be listed.' );
		$this->assertArrayNotHasKey( $outsider, $by_id, 'Non-team authors stay out of the queue.' );

		$row = $by_id[ $team_post ];
		$this->assertSame( 'Unmarked team submission', $row['title'] );
		$this->assertSame( $author_id, $row['author_id'] );
		$this->assertSame( '', $row['submitted_at'] );
		$this->assertNotEmpty( $row['edit_url'], 'Main-site editors still receive the edit link.' );
		$this->assertArrayNotHasKey( 'preview_url', $row );
		$this->assertFalse( $row['guidelines_acknowledged'], 'Authors who have not agreed are flagged for reviewers.' );

		update_user_meta(
			$author_id,
			EC_STUDIO_CONTRIBUTOR_GUIDELINES_META,
			array(
				'acknowledged_at' => time(),
				'version'         => EC_STUDIO_CONTRIBUTOR_GUIDELINES_VERSION,
			)
		);
		$rows  = ec_studio_list_review_submissions();
		$by_id = array_column( $rows, null, 'id' );
		$this->assertTrue( $by_id[ $team_post ]['guidelines_acknowledged'] );
	}
}

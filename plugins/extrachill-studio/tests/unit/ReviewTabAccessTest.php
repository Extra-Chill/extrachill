<?php
/**
 * Who may see and read submissions in the Studio Review tab.
 *
 * Runs on the canonical Studio site against real users, roles and per-person
 * grants, with the queue and the articles on the main site. The article read
 * crosses to the main site over loopback: the request, its signature and its
 * answer are production code, and only the network between them is replaced.
 *
 * @package ExtraChillStudio
 */

/**
 * Verify every allow and deny case of submission review access.
 */
class Test_Review_Tab_Access extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing

	private int $main;
	private int $studio;
	private int $team_member;
	private int $pending_post;
	private int $published_post;
	private int $outsider_post;

	/** Paths requested from the main site. */
	private array $loopback_paths = array();

	/** Create Studio at its production blog ID, outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		global $wpdb;

		$studio = (int) ec_get_blog_id( 'studio' );
		$wpdb->insert(
			$wpdb->blogs,
			array(
				'blog_id'      => $studio,
				'site_id'      => get_current_network_id(),
				'domain'       => 'studio.extrachill.com',
				'path'         => '/',
				'registered'   => current_time( 'mysql', true ),
				'last_updated' => current_time( 'mysql', true ),
			)
		);
		clean_blog_cache( $studio );
		// A site made by the blog factory leaves its tables behind when its row is rolled back.
		if ( wp_is_site_initialized( $studio ) ) {
			wp_uninitialize_site( $studio );
		}
		$initialized = wp_initialize_site( $studio, array( 'title' => 'Studio' ) );
		if ( is_wp_error( $initialized ) ) {
			throw new RuntimeException( 'Cannot create the Studio site: ' . $initialized->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only failure.
		}
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;

		$studio = (int) ec_get_blog_id( 'studio' );
		wp_uninitialize_site( $studio );
		$wpdb->delete( $wpdb->blogs, array( 'blog_id' => $studio ) );
		clean_blog_cache( $studio );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->main           = (int) ec_get_blog_id( 'main' );
		$this->studio         = (int) ec_get_blog_id( 'studio' );
		$this->loopback_paths = array();

		$this->assertSame( $this->main, get_current_blog_id() );
		$this->team_member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		ec_users_grant_team_role( $this->team_member, false );
		$outsider = self::factory()->user->create( array( 'role' => 'author' ) );

		$this->pending_post   = $this->create_article( $this->team_member, 'pending' );
		$this->published_post = $this->create_article( $this->team_member, 'publish' );
		$this->outsider_post  = $this->create_article( $outsider, 'pending' );

		add_filter( 'pre_http_request', array( $this, 'answer_from_main' ), 10, 3 );
		switch_to_blog( $this->studio );
	}

	protected function tearDown(): void {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function create_article( int $author, string $status ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $author,
				'post_status'  => $status,
				'post_content' => 'Article body',
			)
		);
		wp_set_object_terms( $post_id, array( self::factory()->category->create( array( 'name' => 'Music ' . $post_id ) ) ), 'category' );
		wp_set_post_tags( $post_id, 'Live' );
		return $post_id;
	}

	/** Serve a loopback request as the main site's own request: signature first, then the real route. */
	public function answer_from_main( $preempt, $args, $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$this->assertStringStartsWith( '/wp-json/extrachill/v1/blog/studio-review/', $path, 'Only the review article may be requested.' );
		$this->assertSame( 'extrachill.com', $args['headers']['Host'], 'The article is read from the main site.' );
		$this->assertSame( 'GET', $args['method'] );
		$this->loopback_paths[] = $path;

		$server = $_SERVER;
		$caller = get_current_user_id();
		try {
			return ec_with_blog(
				$this->main,
				static function () use ( $args, $path ) {
					wp_set_current_user( 0 );
					$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
					foreach ( $args['headers'] as $name => $value ) {
						$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = $value;
					}
					$authenticated = ec_cross_site_authenticate_internal_request( null );
					$response      = is_wp_error( $authenticated )
						? rest_convert_error_to_response( $authenticated )
						: rest_do_request( new WP_REST_Request( $args['method'], substr( $path, strlen( '/wp-json' ) ) ) );
					return array(
						'headers'  => array(),
						'body'     => wp_json_encode( $response->get_data() ),
						'response' => array( 'code' => $response->get_status() ),
						'cookies'  => array(),
						'filename' => null,
					);
				}
			);
		} finally {
			$_SERVER = $server;
			wp_set_current_user( $caller );
		}
	}

	/** Sign in a non-editor who holds only the per-person review grant, on the main site. */
	private function sign_in_granted_reviewer(): void {
		$user_id = $this->create_main_user( 'subscriber' );
		ec_site_set_explicit_user_cap( $this->main, $user_id, 'review_submissions', true );
		wp_set_current_user( $user_id );
		$this->assertFalse( current_user_can_for_site( $this->main, 'edit_others_posts' ), 'The reviewer is not an editor.' );
	}

	/** Create a user with one role on main and no Studio membership. */
	private function create_main_user( string $role ): int {
		return ec_with_blog( $this->main, static fn () => self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function read( int $post_id ) {
		return ec_studio_read_review_submission( array( 'id' => $post_id ) );
	}

	/** Ask the main site's endpoint directly, without Studio's own checks. */
	private function read_from_owner( int $post_id ) {
		return ec_cross_site_rest_request( 'main', 'GET', '/extrachill/v1/blog/studio-review/' . $post_id, array( 'target_runtime' => true ) );
	}

	private function assert_error( string $code, int $status, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
	}

	private function assert_only_pending_team_post_listed(): void {
		$rows = ec_studio_list_review_submissions();
		$this->assertIsArray( $rows );
		$this->assertSame( array( $this->pending_post ), array_column( $rows, 'id' ) );
	}

	/** Every path must leave the caller on Studio with only this test's own switch open. */
	private function assert_studio_context_kept(): void {
		$this->assertSame( $this->studio, get_current_blog_id() );
		$this->assertSame( array( $this->main ), $GLOBALS['_wp_switched_stack'] );
	}

	private function render_studio_block(): string {
		$attributes = array();
		ob_start();
		include dirname( __DIR__, 2 ) . '/src/blocks/studio/render.php';
		return (string) ob_get_clean();
	}

	public function test_granted_non_editor_lists_and_reads_without_an_edit_link(): void {
		$this->sign_in_granted_reviewer();

		$this->assert_only_pending_team_post_listed();
		$this->assertArrayNotHasKey( 'edit_url', ec_studio_list_review_submissions()[0] );

		$article = $this->read( $this->pending_post );
		$this->assertNotWPError( $article );
		$this->assertSame( '<p>Article body</p>', trim( $article['content'] ) );
		$this->assertSame( array( 'Music ' . $this->pending_post ), $article['categories'] );
		$this->assertSame( array( 'Live' ), $article['tags'] );
		$this->assertArrayNotHasKey( 'edit_url', $article, 'A non-editor receives no edit link.' );
		$this->assertCount( 1, $this->loopback_paths, 'The article is rendered by the main site.' );
		$this->assert_studio_context_kept();
	}

	public function test_granted_reviewer_cannot_read_a_published_article(): void {
		$this->sign_in_granted_reviewer();

		$this->assert_error( 'submission_not_found', 404, $this->read( $this->published_post ) );
		$this->assertSame( array(), $this->loopback_paths, 'Studio refuses before asking the main site.' );
	}

	public function test_granted_reviewer_cannot_read_a_non_team_article(): void {
		$this->sign_in_granted_reviewer();

		$this->assert_error( 'submission_not_found', 404, $this->read( $this->outsider_post ) );
		$this->assertSame( array(), $this->loopback_paths, 'Studio refuses before asking the main site.' );
	}

	public function test_owner_endpoint_independently_rejects_non_team_posts(): void {
		$this->sign_in_granted_reviewer();

		$this->assertNotWPError( $this->read_from_owner( $this->pending_post ) );
		$this->assert_error( 'submission_not_found', 404, $this->read_from_owner( $this->outsider_post ) );
		$this->assertCount( 2, $this->loopback_paths );
		$this->assert_studio_context_kept();
	}

	public function test_ungranted_team_member_can_neither_list_nor_read(): void {
		wp_set_current_user( $this->team_member );
		$this->assertTrue( ec_is_team_member() );

		$this->assertFalse( ec_studio_can_review_submissions() );
		$this->assert_error( 'review_forbidden', 403, ec_studio_list_review_submissions() );
		$this->assert_error( 'review_forbidden', 403, $this->read( $this->pending_post ) );
		$this->assertSame( array(), $this->loopback_paths );
	}

	public function test_direct_owner_request_requires_review_access(): void {
		wp_set_current_user( $this->team_member );

		$this->assert_error( 'rest_forbidden', 403, $this->read_from_owner( $this->pending_post ) );
		$this->assertCount( 1, $this->loopback_paths, 'The refusal comes from the main site.' );
	}

	public function test_studio_only_editor_is_denied(): void {
		$user_id = $this->create_main_user( 'subscriber' );
		add_user_to_blog( $this->studio, $user_id, 'editor' );
		wp_set_current_user( $user_id );

		$this->assertTrue( current_user_can( 'edit_others_posts' ), 'The user edits on Studio.' );
		$this->assertFalse( ec_studio_can_review_submissions() );
	}

	public function test_main_editor_can_list_read_and_edit(): void {
		wp_set_current_user( $this->create_main_user( 'editor' ) );
		$this->assertFalse( current_user_can( 'edit_others_posts' ), 'The user has no role on Studio.' );

		$this->assert_only_pending_team_post_listed();
		$article = $this->read( $this->pending_post );
		$this->assertNotWPError( $article );
		$this->assertStringContainsString( 'post.php?post=' . $this->pending_post, $article['edit_url'] );
		$this->assert_studio_context_kept();
	}

	public function test_pending_member_renders_studio_without_review_access(): void {
		$user_id = $this->create_main_user( 'subscriber' );
		ec_users_set_team_tier( $user_id, 'pending' );
		wp_set_current_user( $user_id );
		$this->assertFalse( ec_is_team_member() );

		$output = $this->render_studio_block();

		$this->assertStringContainsString( 'data-ec-studio-root', $output );
		$this->assertStringContainsString( 'data-can-review-submissions="false"', $output );
		$this->assertStringNotContainsString( 'data-can-review-submissions="true"', $output );
		$this->assertStringContainsString( 'data-can-review-claims="false"', $output, 'A pending member does not hold review_team_claims.' );
	}

	public function test_claims_queue_is_shown_to_review_team_claims_holders(): void {
		wp_set_current_user( $this->team_member );
		$this->assertTrue( current_user_can( 'review_team_claims' ) );

		$output = $this->render_studio_block();

		$this->assertStringContainsString( 'data-can-review-claims="true"', $output );
		$this->assertStringContainsString( 'data-can-review-submissions="false"', $output, 'Claim review does not grant submission review.' );
	}

	public function test_granted_reviewer_renders_the_submissions_queue(): void {
		$this->sign_in_granted_reviewer();

		$output = $this->render_studio_block();

		$this->assertStringContainsString( 'data-can-review-submissions="true"', $output );
		$this->assertStringContainsString( 'data-can-review-claims="false"', $output );
	}

	public function test_review_tab_registration_defaults_closed_and_is_conditional(): void {
		$tabs = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/blocks/studio/app/tabs.ts' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source scan.

		$this->assertStringContainsString( 'canReviewSubmissions = false', $tabs );
		$this->assertStringContainsString( 'canReviewClaims = false', $tabs );
		$this->assertStringContainsString( 'if ( canReviewSubmissions || canReviewClaims )', $tabs );
	}

	public function test_claims_rest_bridge_does_not_live_in_studio(): void {
		$this->assertFileDoesNotExist( dirname( __DIR__, 2 ) . '/inc/abilities/team-claims.php' );
	}

	public function test_grant_and_revoke_are_network_wide_and_idempotent(): void {
		$user_id = $this->create_main_user( 'subscriber' );
		wp_set_current_user( $user_id );
		$sites = array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		);
		$this->assertContains( $this->main, $sites );
		$this->assertContains( $this->studio, $sites );
		$this->assertFalse( ec_can_review_submissions() );

		$this->assertSame( $sites, ec_grant_review_submissions( $user_id ) );
		foreach ( $sites as $site ) {
			$this->assertTrue( ec_site_has_explicit_user_cap( $site, $user_id, 'review_submissions' ) );
		}
		$this->assertTrue( ec_can_review_submissions() );
		$this->assertSame( array(), ec_grant_review_submissions( $user_id ), 'A second grant changes nothing.' );

		$this->assertSame( $sites, ec_revoke_review_submissions( $user_id ) );
		foreach ( $sites as $site ) {
			$this->assertFalse( ec_site_has_explicit_user_cap( $site, $user_id, 'review_submissions' ) );
		}
		$this->assertFalse( ec_can_review_submissions() );
		$this->assertSame( array(), ec_revoke_review_submissions( $user_id ), 'A second revoke changes nothing.' );
		$this->assert_studio_context_kept();
	}
}

<?php
/**
 * Review-notify tests: one team notice per editorial submission.
 *
 * @package ExtraChill\Users
 */

require_once dirname( __DIR__ ) . '/support/team-dispatcher-double.php';

/**
 * Verify review-notify from core's pending edge to the delivered notice.
 */
class Test_Review_Notify extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	/**
	 * Fake dispatch ability.
	 *
	 * @var EC_Users_Fake_Team_Dispatcher
	 */
	private $dispatcher;

	/**
	 * Arguments of review actions waiting for the worker.
	 *
	 * @var array[]
	 */
	private $actions = array();

	/**
	 * Emails handed to wp_mail().
	 *
	 * @var array[]
	 */
	private $mail = array();

	/**
	 * Whether wp_mail() succeeds.
	 *
	 * @var bool
	 */
	private $mail_ok = true;

	/**
	 * Reviewer user ID.
	 *
	 * @var int
	 */
	private $reviewer = 0;

	/**
	 * Contributor user ID.
	 *
	 * @var int
	 */
	private $author = 0;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/inc/core/team-dispatch.php';
		require_once dirname( __DIR__, 2 ) . '/inc/notifications/review-notify.php';
		ec_users_maybe_install_notifications_table();

		$this->dispatcher           = new EC_Users_Fake_Team_Dispatcher();
		$this->dispatcher->delivers = array( 'agent-line', 'notice-line' );

		$this->reviewer = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'reviewer@example.test',
			)
		);
		$this->author   = self::factory()->user->create(
			array(
				'role'         => 'contributor',
				'display_name' => 'Tucker @everyone',
			)
		);
		update_option( 'admin_email', 'reviewer@example.test' );
		update_option( 'extrachill_studio_review_recipient', 'editors-room' );
		update_option( 'extrachill_studio_review_mention', '123456' );
		update_site_option( 'extrachill_team_dispatch_channel', 'agent-line' );
		update_site_option( 'extrachill_team_dispatch_notify_channel', 'notice-line' );
		update_site_option( 'extrachill_team_dispatch_recipient', 'team-room' );

		// Where Action Scheduler is not loaded, submissions are announced inline instead.
		add_filter(
			'pre_as_enqueue_async_action',
			function ( $pre, $hook, $args ) {
				if ( EC_USERS_REVIEW_NOTIFY_ACTION !== $hook ) {
					return $pre;
				}
				$this->actions[] = $args;
				return 1;
			},
			10,
			3
		);
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, $atts ) {
				unset( $short_circuit );
				$this->mail[] = $atts;
				return $this->mail_ok;
			},
			10,
			2
		);
	}

	private function draft( array $post = array() ): int {
		return self::factory()->post->create(
			$post + array(
				'post_author' => $this->author,
				'post_status' => 'draft',
				'post_title'  => 'Live & Loud `@here`',
			)
		);
	}

	/** Change a post's status the way wp-admin does. */
	private function set_status( int $post_id, string $status ): void {
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);
	}

	/** Run the waiting review actions. */
	private function work(): void {
		$actions       = $this->actions;
		$this->actions = array();
		foreach ( $actions as $args ) {
			do_action_ref_array( EC_USERS_REVIEW_NOTIFY_ACTION, $args );
		}
	}

	private function jobs(): array {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) . '%' ) );
		return array_map( static fn( $name ) => substr( $name, strlen( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) ), $names );
	}

	/** Run the waiting review actions, then deliver every queued notice. */
	private function deliver(): void {
		$this->work();
		foreach ( $this->jobs() as $job_id ) {
			ec_users_team_dispatch_deliver( $job_id, $this->dispatcher );
		}
	}

	private function bells( int $post_id ): int {
		global $wpdb;
		$table = extrachill_users_notifications_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted helper.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE type = 'editorial_submission' AND item_id = %d AND user_id = %d", $post_id, $this->reviewer ) );
	}

	public function test_hooks_are_registered(): void {
		$this->assertSame( 10, has_action( 'transition_post_status', 'ec_users_review_notify_on_transition' ) );
		$this->assertSame( 10, has_action( EC_USERS_REVIEW_NOTIFY_ACTION, 'ec_users_review_notify_deliver' ) );
	}

	public function test_submission_from_wp_admin_opens_an_agent_review(): void {
		$post_id = $this->draft();
		$this->set_status( $post_id, 'pending' );
		$this->deliver();

		$this->assertCount( 1, $this->dispatcher->requests );
		$request = $this->dispatcher->requests[0];
		$this->assertSame( 'agent-line', $request['connector'] );
		$this->assertSame( 'editors-room', $request['recipient'] );
		$this->assertStringStartsWith( '<@123456> ', $request['message'] );
		$this->assertStringContainsString( 'Do NOT publish unless a team member tells you to', $request['message'] );
		$this->assertStringContainsString( 'Post ID: ' . $post_id, $request['message'] );
		$this->assertStringContainsString( 'post.php?post=' . $post_id . '&action=edit', $request['message'] );
		$this->assertStringContainsString( 'Live & Loud', $request['message'] );
		$this->assertStringContainsString( 'Tucker', $request['message'] );
		$this->assertStringNotContainsString( '@everyone', $request['message'] );
		$this->assertStringNotContainsString( '@here', $request['message'] );
		$this->assertSame( 1, $this->bells( $post_id ) );
		$this->assertSame( array(), $this->mail );
	}

	public function test_plain_notice_is_the_second_choice(): void {
		$this->dispatcher->delivers = array( 'notice-line' );
		$this->set_status( $this->draft(), 'pending' );
		$this->deliver();

		$this->assertSame( array( 'agent-line', 'notice-line' ), array_column( $this->dispatcher->requests, 'connector' ) );
		$this->assertStringNotContainsString( 'checklist', $this->dispatcher->requests[1]['message'] );
		$this->assertSame( array(), $this->mail );
	}

	public function test_team_recipient_is_the_default(): void {
		delete_option( 'extrachill_studio_review_recipient' );
		delete_option( 'extrachill_studio_review_mention' );
		$this->set_status( $this->draft(), 'pending' );
		$this->deliver();

		$this->assertSame( array( 'team-room' ), array_column( $this->dispatcher->requests, 'recipient' ) );
		$this->assertStringStartsWith( '📝', $this->dispatcher->requests[0]['message'] );
	}

	public function test_failed_channels_email_the_reviewer(): void {
		$this->dispatcher->delivers = array();
		$post_id                    = $this->draft( array( 'post_title' => "The Band's Show" ) );
		$this->set_status( $post_id, 'pending' );
		$this->deliver();

		$this->assertCount( 1, $this->mail );
		$this->assertSame( 'reviewer@example.test', $this->mail[0]['to'] );
		$this->assertSame( 'New post submitted for review: The Band’s Show', $this->mail[0]['subject'] );
		$this->assertStringContainsString( admin_url( 'post.php?post=' . $post_id . '&action=edit' ), $this->mail[0]['message'] );
	}

	public function test_bell_title_is_plain_text(): void {
		global $wpdb;
		$post_id = $this->draft( array( 'post_title' => "Stu's House & Friends" ) );
		$this->set_status( $post_id, 'pending' );
		$this->work();

		$table = extrachill_users_notifications_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted helper.
		$title = $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$table} WHERE type = 'editorial_submission' AND item_id = %d", $post_id ) );
		$this->assertSame( 'New post submitted for review by Tucker @everyone: Stu’s House & Friends', $title );
	}

	public function test_unqueued_notice_is_emailed_right_away(): void {
		add_filter( 'pre_schedule_event', '__return_false' );
		$post_id = $this->draft();
		$this->set_status( $post_id, 'pending' );
		$this->work();

		$this->assertSame( array(), $this->jobs() );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( 1, $this->bells( $post_id ) );
	}

	public function test_retry_after_a_total_failure_delivers_once(): void {
		$post_id = $this->draft();
		$this->set_status( $post_id, 'pending' );
		$id = get_post_meta( $post_id, EC_USERS_REVIEW_NOTIFY_META, true )['id'];
		add_filter( 'pre_schedule_event', '__return_false' );
		$this->mail_ok = false;
		$this->work();
		// Inline announcements ran before the failure was set up.
		foreach ( $this->jobs() as $job_id ) {
			ec_users_team_dispatch_finish( $job_id );
		}
		global $wpdb;
		$wpdb->delete( extrachill_users_notifications_table_name(), array( 'item_id' => $post_id ) );
		$this->assertFalse( ec_users_review_notify_deliver( get_current_blog_id(), $post_id, 1, $id ) );
		$this->assertSame( 0, $this->bells( $post_id ) );

		remove_filter( 'pre_schedule_event', '__return_false' );
		$this->assertTrue( ec_users_review_notify_deliver( get_current_blog_id(), $post_id, 2, $id ) );
		$this->assertTrue( ec_users_review_notify_deliver( get_current_blog_id(), $post_id, 3, $id ) );
		$this->deliver();
		$this->assertCount( 1, $this->dispatcher->requests );
		$this->assertSame( 1, $this->bells( $post_id ) );
	}

	public function test_resaving_a_pending_post_is_not_a_new_submission(): void {
		$post_id = $this->draft();
		$this->set_status( $post_id, 'pending' );
		$this->deliver();
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Edited while pending',
			)
		);
		$this->deliver();

		$this->assertCount( 1, $this->dispatcher->requests );
	}

	public function test_resubmission_after_send_back_is_announced_again(): void {
		$post_id = $this->draft();
		foreach ( array( 'pending', 'draft', 'pending' ) as $status ) {
			$this->set_status( $post_id, $status );
			$this->deliver();
		}

		$this->assertCount( 2, $this->dispatcher->requests );
		$this->assertSame( 2, $this->bells( $post_id ) );
	}

	public function test_superseded_submission_is_not_announced(): void {
		$post_id = $this->draft();
		$this->set_status( $post_id, 'pending' );
		$this->deliver();
		$bells = $this->bells( $post_id );

		$this->assertFalse( ec_users_review_notify_deliver( get_current_blog_id(), $post_id, 0, 'an-earlier-submission' ) );
		$this->assertSame( $bells, $this->bells( $post_id ) );
	}

	public function test_two_posts_submitted_together_are_both_announced(): void {
		$this->set_status( $this->draft(), 'pending' );
		$this->set_status( $this->draft(), 'pending' );
		$this->deliver();

		$this->assertCount( 2, $this->dispatcher->requests );
	}

	public function test_reviewers_own_submission_is_not_announced(): void {
		$post_id = $this->draft( array( 'post_author' => $this->reviewer ) );
		$this->set_status( $post_id, 'pending' );
		$this->deliver();

		$this->assertSame( array(), $this->dispatcher->requests );
		$this->assertSame( array(), $this->mail );
		$this->assertSame( 0, $this->bells( $post_id ) );
	}

	public function test_other_post_types_and_sites_are_ignored(): void {
		$this->draft(
			array(
				'post_type'   => 'page',
				'post_status' => 'pending',
			)
		);
		ec_with_blog( self::factory()->blog->create(), fn() => $this->draft( array( 'post_status' => 'pending' ) ) );
		$this->deliver();

		$this->assertSame( array(), $this->dispatcher->requests );
	}

	public function test_deliver_skips_posts_that_left_review(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->assertFalse( ec_users_review_notify_deliver( (int) ec_get_blog_id( 'main' ), $post_id ) );
	}
}

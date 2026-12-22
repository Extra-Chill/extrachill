<?php
/**
 * Tests for Users-owned notification producer contracts.
 *
 * @package ExtraChill\Users
 */

/**
 * Verifies stable contracts for every Users-owned notification producer.
 */
class Test_Notification_Producer_Contracts extends WP_UnitTestCase {

	/**
	 * Events site fixture ID.
	 *
	 * @var int
	 */
	private int $events_blog_id;

	/**
	 * Event fixture ID.
	 *
	 * @var int
	 */
	private int $event_id;

	/**
	 * Recipient fixture ID.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Creates notification, attendance, and event fixtures.
	 */
	protected function setUp(): void {
		parent::setUp();

		global $wpdb;

		$this->events_blog_id = self::factory()->blog->create();
		$this->user_id        = self::factory()->user->create();

		extrachill_users_install_notifications_table();
		extrachill_users_install_concert_tracking_table();
		$wpdb->query( 'DELETE FROM ' . extrachill_users_notifications_table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test table from trusted helper.
		$wpdb->query( 'DELETE FROM ' . extrachill_users_concert_tracking_table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- test table from trusted helper.

		switch_to_blog( $this->events_blog_id );
		try {
			if ( ! post_type_exists( 'data_machine_events' ) ) {
				register_post_type( 'data_machine_events', array( 'public' => true ) );
			}
			\DataMachineEvents\Core\EventDatesTable::create_table();
			$this->event_id = self::factory()->post->create(
				array(
					'post_type'   => 'data_machine_events',
					'post_status' => 'publish',
					'post_title'  => 'Producer Contract Show',
				)
			);

			\DataMachineEvents\Core\EventDatesTable::upsert(
				$this->event_id,
				wp_date( 'Y-m-d H:i:s', time() + ( 5 * DAY_IN_SECONDS ) + ( 12 * HOUR_IN_SECONDS ) ),
				null,
				'publish'
			);
		} finally {
			restore_current_blog();
		}

		$wpdb->insert(
			extrachill_users_concert_tracking_table_name(),
			array(
				'user_id'    => $this->user_id,
				'event_id'   => $this->event_id,
				'blog_id'    => $this->events_blog_id,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%s' )
		);
	}

	/**
	 * A retried reminder converges on its user/event/blog receipt.
	 */
	public function test_show_reminder_replay_uses_user_event_blog_contract(): void {
		$mail = $this->capture_reminder_mail( function () {
			ec_users_deliver_show_reminder( $this->user_id, $this->event_id, $this->events_blog_id );
			ec_users_deliver_show_reminder( $this->user_id, $this->event_id, $this->events_blog_id );
		} );
		$this->assertCount( 1, $mail );
		$this->assertSame( 'Producer Contract Show is in 5 days', $mail[0]['subject'] );
		$this->assertSame( get_blog_permalink( $this->events_blog_id, $this->event_id ), $mail[0]['context']['cta_url'] );
		$this->assertSame( 'extrachill/branded', $mail[0]['template'] );
		$this->assertStringNotContainsString( 'Set your password', $mail[0]['context']['body_html'] );
		$digest_mail = array();
		$this->assertFalse(
			ec_notifications_email_send_digest(
				$this->user_id,
				static function ( $args ) use ( &$digest_mail ) {
					$digest_mail[] = $args;
					return array( 'success' => true );
				}
			)
		);
		$this->assertSame( array(), $digest_mail );

		$row = $this->notification_row( EC_USERS_SHOW_REMINDER_TYPE );

		$this->assertSame( EC_USERS_SHOW_REMINDER_PRODUCER, $row['producer'] );
		$this->assertSame( '1', $row['producer_owns_email'] );
		$this->assertSame( sprintf( 'user:%d:event:%d:blog:%d', $this->user_id, $this->event_id, $this->events_blog_id ), $row['idempotency_key'] );
		$this->assertSame( 1, $this->notification_count( EC_USERS_SHOW_REMINDER_TYPE ) );
	}

	/** An email-only account gets a claim link and an unsubscribe footer. */
	public function test_show_reminder_has_claim_link_for_unclaimed_account(): void {
		update_user_meta( $this->user_id, 'ec_unclaimed', 1 );
		$mail = $this->capture_reminder_mail( function () {
			ec_users_deliver_show_reminder( $this->user_id, $this->event_id, $this->events_blog_id );
		} );
		$this->assertCount( 1, $mail );
		$this->assertStringContainsString( '/reset-password?', $mail[0]['context']['body_html'] );
		$this->assertStringContainsString( 'Set your password', $mail[0]['context']['body_html'] );
		$this->assertStringContainsString( 'Unsubscribe', $mail[0]['context']['body_html'] );
	}

	/** Opting out keeps the bell notification but prevents email admission. */
	public function test_show_reminder_respects_notification_email_opt_out(): void {
		ec_users_set_notification_emails_disabled( $this->user_id, true );
		$mail = $this->capture_reminder_mail( function () {
			ec_users_deliver_show_reminder( $this->user_id, $this->event_id, $this->events_blog_id );
		} );
		$this->assertSame( array(), $mail );
		$this->assertSame( 1, $this->notification_count( EC_USERS_SHOW_REMINDER_TYPE ) );
	}

	/** A failed queue admission releases the receipt for the next attempt. */
	public function test_show_reminder_releases_receipt_on_queue_failure(): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded in this environment.' );
		}

		$mail = $this->capture_reminder_mail(
			function () {
				ec_users_deliver_show_reminder( $this->user_id, $this->event_id, $this->events_blog_id );
			},
			false
		);
		$this->assertCount( 1, $mail );
		$this->assertSame( 0, $this->notification_count( EC_USERS_SHOW_REMINDER_TYPE ) );
		$args = ec_users_show_reminder_args( $this->user_id, $this->event_id, $this->events_blog_id ) + array( 'attempt' => 1 );
		$this->assertNotFalse( as_next_scheduled_action( EC_USERS_SHOW_REMINDER_ACTION, $args, EC_USERS_SHOW_REMINDER_GROUP ) );
		$this->assertCount( 1, $this->capture_reminder_mail( function () {
			ec_users_deliver_show_reminder( $this->user_id, $this->event_id, $this->events_blog_id, 1 );
		} ) );
		ec_users_cancel_show_reminder( $this->user_id, $this->event_id, $this->events_blog_id );
		$this->assertFalse( as_next_scheduled_action( EC_USERS_SHOW_REMINDER_ACTION, $args, EC_USERS_SHOW_REMINDER_GROUP ) );
	}

	/**
	 * Capture queued mail without invoking a mail worker.
	 *
	 * @param callable $deliver Delivery to exercise.
	 * @param bool     $success Whether the queue admits mail.
	 * @return array
	 */
	private function capture_reminder_mail( callable $deliver, bool $success = true ): array {
		require_once dirname( __DIR__ ) . '/support/fixtures.php';
		require_once dirname( __DIR__ ) . '/support/email-queue-double.php';

		$mail  = array();
		$name  = 'datamachine/send-email-queued';
		$owner = ec_users_tests_swap_ability(
			$name,
			array(
				'label'               => 'Test queued mail',
				'description'         => 'Captures email admission.',
				'category'            => 'extrachill-users',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => static function ( $input ) use ( &$mail, $success ) {
					$mail[] = $input;
					return array( 'success' => $success );
				},
			)
		);
		try {
			$deliver();
		} finally {
			ec_users_tests_restore_ability( $name, $owner );
		}
		return $mail;
	}

	/**
	 * A repeated milestone converges on its user/count receipt.
	 */
	public function test_milestone_replay_uses_user_count_contract(): void {
		ec_users_maybe_notify_milestone( $this->user_id, $this->event_id );
		ec_users_maybe_notify_milestone( $this->user_id, $this->event_id );

		$row = $this->notification_row( 'milestone' );

		$this->assertSame( EC_USERS_CONCERT_MILESTONE_PRODUCER, $row['producer'] );
		$this->assertSame( sprintf( 'user:%d:count:1', $this->user_id ), $row['idempotency_key'] );
		$this->assertSame( 1, $this->notification_count( 'milestone' ) );
	}

	/**
	 * Empty auto-drafts never enter the publish-notification producer loop.
	 */
	public function test_publish_observer_ignores_empty_auto_drafts(): void {
		$post = self::factory()->post->create_and_get(
			array(
				'post_status' => 'auto-draft',
				'post_title'  => '',
			)
		);

		ec_users_publish_notify_on_transition( 'publish', 'auto-draft', $post );

		$this->assertSame( 'auto-draft', get_post_status( $post ) );
		$this->assertSame( 0, $this->notification_count( 'producer_contract_published' ) );
	}

	/**
	 * A registered source uses context, blog, and post identity.
	 */
	public function test_publish_source_replay_uses_context_blog_post_contract(): void {
		$post = self::factory()->post->create_and_get( array( 'post_title' => 'Published Contract' ) );
		update_post_meta( $post->ID, '_producer_contract_submitter', $this->user_id );
		$descriptor = array(
			'meta_key'       => '_producer_contract_submitter',
			'type'           => 'producer_contract_published',
			'title_template' => 'Published: %s',
		);

		ec_users_publish_notify_apply_source( 'producer-contract', $descriptor, $post );
		delete_post_meta( $post->ID, EC_USERS_PUBLISH_NOTIFIED_META_PREFIX . 'producer-contract' );
		ec_users_publish_notify_apply_source( 'producer-contract', $descriptor, $post );

		$row = $this->notification_row( 'producer_contract_published' );

		$this->assertSame( EC_USERS_PUBLISH_NOTIFY_PRODUCER, $row['producer'] );
		$this->assertSame( sprintf( 'context:producer-contract:blog:%d:post:%d', get_current_blog_id(), $post->ID ), $row['idempotency_key'] );
		$this->assertSame( '1', $row['producer_owns_email'] );
		$this->assertNotEmpty( $row['emailed_at'] );
		$this->assertSame( 1, $this->notification_count( 'producer_contract_published' ) );
	}

	/**
	 * The bell title and email subject are plain text; the email HTML is escaped.
	 */
	public function test_publish_source_uses_plain_text_title(): void {
		$post = self::factory()->post->create_and_get( array( 'post_title' => "Stu's House: Silhouette & Coelacanth" ) );
		update_post_meta( $post->ID, '_plain_title_submitter', $this->user_id );

		$mail = $this->capture_reminder_mail(
			static function () use ( $post ) {
				ec_users_publish_notify_apply_source(
					'plain-title',
					array(
						'meta_key'       => '_plain_title_submitter',
						'type'           => 'plain_title_published',
						'title_template' => 'Your post "%s" is live',
					),
					$post
				);
			}
		);

		$expected = 'Your post "Stu’s House: Silhouette & Coelacanth" is live';
		$this->assertSame( $expected, $this->notification_row( 'plain_title_published' )['title'] );
		$this->assertCount( 1, $mail );
		$this->assertSame( $expected, $mail[0]['subject'] );
		$this->assertSame( esc_html( $expected ), $mail[0]['context']['subject_html'] );
		$this->assertStringContainsString( '“Stu’s House: Silhouette &amp; Coelacanth”', $mail[0]['context']['body_html'] );
	}

	/**
	 * Failed publish delivery retains the source's attempt-once guard.
	 */
	public function test_publish_source_preserves_attempt_guard_after_failed_receipt(): void {
		$post = self::factory()->post->create_and_get( array( 'post_title' => 'Failed Contract' ) );
		update_post_meta( $post->ID, '_failed_contract_submitter', 999999999 );

		ec_users_publish_notify_apply_source(
			'failed-contract',
			array(
				'meta_key'       => '_failed_contract_submitter',
				'type'           => 'failed_contract_published',
				'title_template' => 'Published: %s',
			),
			$post
		);

		$this->assertNotEmpty( get_post_meta( $post->ID, EC_USERS_PUBLISH_NOTIFIED_META_PREFIX . 'failed-contract', true ) );
		$this->assertSame( 0, $this->notification_count( 'failed_contract_published' ) );
	}

	/**
	 * A failed immediate-email admission releases the receipt for retry.
	 */
	public function test_publish_source_releases_receipt_when_email_cannot_queue(): void {
		wp_update_user(
			array(
				'ID'         => $this->user_id,
				'user_email' => '',
			)
		);
		$post = self::factory()->post->create_and_get( array( 'post_title' => 'Retry Contract' ) );
		update_post_meta( $post->ID, '_retry_contract_submitter', $this->user_id );
		$descriptor = array(
			'meta_key'       => '_retry_contract_submitter',
			'type'           => 'retry_contract_published',
			'title_template' => 'Published: %s',
		);

		ec_users_publish_notify_apply_source(
			'retry-contract',
			$descriptor,
			$post
		);

		$this->assertEmpty( get_post_meta( $post->ID, EC_USERS_PUBLISH_NOTIFIED_META_PREFIX . 'retry-contract', true ) );
		$this->assertSame( 0, $this->notification_count( 'retry_contract_published' ) );

		wp_update_user(
			array(
				'ID'         => $this->user_id,
				'user_email' => 'retry@example.com',
			)
		);
		ec_users_publish_notify_apply_source( 'retry-contract', $descriptor, $post );

		$this->assertNotEmpty( get_post_meta( $post->ID, EC_USERS_PUBLISH_NOTIFIED_META_PREFIX . 'retry-contract', true ) );
		$this->assertSame( 1, $this->notification_count( 'retry_contract_published' ) );
	}

	/**
	 * Fetch one notification contract row.
	 *
	 * @param string $type Notification type.
	 * @return array<string, string>
	 */
	private function notification_row( string $type ): array {
		global $wpdb;

		$table = extrachill_users_notifications_table_name();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT title, producer, idempotency_key, producer_owns_email, emailed_at FROM {$table} WHERE user_id = %d AND type = %s", $this->user_id, $type ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.

		$this->assertIsArray( $row );
		return $row;
	}

	/**
	 * Count recipient notifications of one type.
	 *
	 * @param string $type Notification type.
	 */
	private function notification_count( string $type ): int {
		global $wpdb;

		$table = extrachill_users_notifications_table_name();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND type = %s", $this->user_id, $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
	}
}

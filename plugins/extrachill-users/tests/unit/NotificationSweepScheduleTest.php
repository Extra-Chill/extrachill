<?php
/**
 * Tests for the hourly notification sweeps' WP-Cron schedule.
 *
 * @package ExtraChill\Users
 */
class Test_Notification_Sweep_Schedule extends WP_UnitTestCase {

	/** Remove any schedule left by a test. */
	protected function tearDown(): void {
		foreach ( $this->sweeps() as list( $hook ) ) {
			wp_clear_scheduled_hook( $hook );
			as_unschedule_all_actions( $hook );
		}
		parent::tearDown();
	}

	/** Each sweep hook and the function that schedules it. */
	public function sweeps(): array {
		return array(
			'digest'         => array( 'ec_notifications_email_digest', 'ec_notifications_email_maybe_schedule' ),
			'stale reminder' => array( 'ec_users_resolve_stale_show_reminders', 'ec_users_stale_reminder_sweep_maybe_schedule' ),
		);
	}

	/**
	 * The mail site owns one hourly schedule with Data Machine loaded.
	 *
	 * @dataProvider sweeps
	 */
	public function test_mail_site_schedules_hourly_sweep( string $hook, callable $schedule ): void {
		$this->assertTrue( ec_notifications_email_is_owner_site() );
		wp_clear_scheduled_hook( $hook );

		$schedule();
		$first = wp_next_scheduled( $hook );
		$schedule();

		$this->assertNotFalse( $first );
		$this->assertSame( $first, wp_next_scheduled( $hook ) );
		$this->assertSame( 'hourly', wp_get_schedule( $hook ) );
	}

	/**
	 * Other sites clear stray schedules.
	 *
	 * @dataProvider sweeps
	 */
	public function test_other_site_clears_stray_schedule( string $hook, callable $schedule ): void {
		switch_to_blog( self::factory()->blog->create() );
		wp_schedule_event( time(), 'hourly', $hook );

		$schedule();
		$scheduled = wp_next_scheduled( $hook );
		restore_current_blog();

		$this->assertFalse( $scheduled );
	}

	/**
	 * A sweep cancels the recurrence Data Machine's removed scheduler created.
	 *
	 * @dataProvider sweeps
	 */
	public function test_sweep_cancels_leftover_action_scheduler_recurrence( string $hook ): void {
		extrachill_users_install_notifications_table();
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, $hook, array(), 'data-machine' );
		$this->assertTrue( as_has_scheduled_action( $hook ) );

		do_action( $hook );

		$this->assertFalse( as_has_scheduled_action( $hook ) );
	}
}

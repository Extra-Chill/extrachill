<?php
/**
 * Signup cohort report integration coverage.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

final class SignupCohortsTest extends Extrachill_Analytics_TestCase {

	/** @var int[] Accounts with registration metadata that SQLite may retain. */
	private array $attributed_users = array();

	/** Remove registration metadata not covered by the shared table reset. */
	public function tear_down(): void {
		foreach ( $this->attributed_users as $user_id ) {
			delete_user_meta( $user_id, 'registration_source' );
		}
		parent::tear_down();
	}

	/**
	 * Insert an event with independently controlled identity and bot stamp.
	 *
	 * @param string $type Event type.
	 * @param string $when UTC datetime.
	 * @param array  $data Event payload.
	 * @param string $visitor First-party visitor identity.
	 * @param int    $user_id Authenticated user ID.
	 */
	private function record( string $type, string $when, array $data, string $visitor = '', int $user_id = 0 ): void {
		global $wpdb;
		$this->assertNotFalse(
			$wpdb->insert(
				extrachill_analytics_events_table(),
				array(
					'event_type' => $type,
					'created_at' => $when,
					'event_data' => wp_json_encode( $data ),
					'visitor_id' => $visitor,
					'user_id'    => $user_id > 0 ? $user_id : null,
					'blog_id'    => 1,
				)
			)
		);
	}

	public function test_maturity_logged_out_return_signup_session_and_bot_exclusion(): void {
		$signup = '2026-01-05 10:00:00';
		foreach ( array( 'returns', 'stays', 'robot', 'last-active' ) as $visitor ) {
			$user = self::factory()->user->create( array( 'user_registered' => $signup ) );
			$this->record( 'user_registration', $signup, array(
				'user_id' => $user,
				'source'  => 'local_scene_digest',
				'is_bot'  => 'robot' === $visitor,
			), $visitor );
			if ( 'robot' === $visitor ) {
				$this->attributed_users[] = $user;
				update_user_meta( $user, 'registration_source', 'local_scene_digest' );
			}
			if ( 'last-active' === $visitor ) {
				update_user_meta( $user, 'last_active', strtotime( '2026-01-20 10:00:00 UTC' ) );
			}
		}
		$this->record( 'pageview', '2026-01-12 10:00:00', array( 'utm_medium' => 'email' ), 'returns' );
		$this->record( 'pageview', '2026-01-05 10:30:00', array( 'utm_medium' => 'email' ), 'stays' );
		$this->record( 'pageview', '2026-01-30 10:00:00', array(
			'utm_medium' => 'email',
			'is_bot'     => true,
		), 'stays' );
		$this->record( 'pageview', '2026-01-20 10:00:00', array(), 'robot' );

		$report = extrachill_analytics_compute_signup_cohorts( array(), strtotime( '2026-01-31 UTC' ) );
		$this->assertIsArray( $report );
		$this->assertCount( 1, $report['cohorts'] );
		$cohort = $report['cohorts'][0];
		$this->assertSame( '2026-01-05', $cohort['cohort_week_start'] );
		$this->assertSame( 3, $cohort['cohort_size'] );
		$this->assertSame( array( 0.6667, 0.6667, 0.3333, null ), array( $cohort['d1'], $cohort['d7'], $cohort['d14'], $cohort['d28'] ) );
		$this->assertSame( 1, $cohort['email_utm_returns'] );
		$this->assertSame( array(
			'reached'      => 1,
			'not_reached'  => 2,
			'dropped_here' => 2,
		), $cohort['next_steps']['email_utm_return'] );
		$this->assertSame( 'email_utm_return', $report['biggest_drop_off']['step'] );

		$young = extrachill_analytics_compute_signup_cohorts( array(), strtotime( '2026-01-12 UTC' ) )['cohorts'][0];
		$this->assertSame( array( null, null, null, null ), array( $young['d1'], $young['d7'], $young['d14'], $young['d28'] ) );
	}

	public function test_ordered_artist_steps_and_web_method_filter(): void {
		$signup = '2026-01-05 10:00:00';
		foreach ( array( 'artist', 'standard', 'google' ) as $method ) {
			$user = self::factory()->user->create( array( 'user_registered' => $signup ) );
			$this->record( 'user_registration', $signup, array(
				'source' => 'web',
				'method' => $method,
			), '', $user );
			if ( 'artist' === $method ) {
				$this->record( 'artist_link_page_saved', '2026-01-05 10:01:00', array(), '', $user );
				$this->record( 'artist_profile_created', '2026-01-05 10:02:00', array(), '', $user );
				$this->record( 'artist_profile_first_publish', '2026-01-05 10:03:00', array(), '', $user );
				$this->record( 'artist_link_page_saved', '2026-01-05 10:04:00', array( 'is_bot' => true ), '', $user );
			}
		}
		$report = extrachill_analytics_compute_signup_cohorts( array( 'source' => 'web/artist' ), strtotime( '2026-02-09 UTC' ) );
		$this->assertCount( 1, $report['cohorts'] );
		$steps = $report['cohorts'][0]['next_steps'];
		$this->assertSame( 1, $steps['artist_profile_created']['reached'] );
		$this->assertSame( 1, $steps['artist_profile_first_publish']['reached'] );
		$this->assertSame( 0, $steps['artist_link_page_saved']['reached'] );
		$this->assertSame( 'artist_link_page_saved', $report['biggest_drop_off']['step'] );
		$this->assertSame( 0.0, $report['cohorts'][0]['d28'] );
	}

	public function test_attendance_confirmation_can_reach_step_without_counting_as_return(): void {
		$signup = '2026-01-05 10:00:00';
		$user   = self::factory()->user->create( array( 'user_registered' => $signup ) );
		$this->record( 'user_registration', $signup, array( 'source' => 'event_attendance' ), 'attendee', $user );
		$show = array(
			'user_id'  => $user,
			'event_id' => 12,
			'blog_id'  => 1,
		);
		$this->record( 'attendance_guest_submitted', $signup, $show, 'attendee' );
		$this->record( 'attendance_guest_confirmed', '2026-01-05 10:01:00', array_replace( $show, array( 'event_id' => 13 ) ), 'attendee' );
		$input = array( 'source' => 'event_attendance' );
		$as_of = strtotime( '2026-01-31 UTC' );
		$step  = 'attendance_confirmed_or_pre_show_return';

		$report = extrachill_analytics_compute_signup_cohorts( $input, $as_of );
		$this->assertSame( 0, $report['cohorts'][0]['next_steps'][ $step ]['reached'] );

		$this->record( 'attendance_guest_confirmed', '2026-01-05 10:02:00', $show, 'attendee' );
		$report = extrachill_analytics_compute_signup_cohorts( $input, $as_of );
		$this->assertSame( 1, $report['cohorts'][0]['next_steps'][ $step ]['reached'] );
		$this->assertSame( 0.0, $report['cohorts'][0]['d1'] );
	}

	public function test_saved_rsvp_mark_reaches_step_on_the_default_events_site(): void {
		global $wpdb;
		extrachill_users_install_concert_tracking_table();
		$signup = '2026-01-05 10:00:00';
		$user   = self::factory()->user->create( array( 'user_registered' => $signup ) );
		$this->record( 'user_registration', $signup, array( 'source' => 'event_attendance' ), 'marked', $user );
		$this->record( 'attendance_guest_submitted', $signup, array( 'event_id' => 12 ), 'marked' );
		$input = array( 'source' => 'event_attendance' );
		$as_of = strtotime( '2026-01-31 UTC' );
		$step  = 'attendance_confirmed_or_pre_show_return';

		$report = extrachill_analytics_compute_signup_cohorts( $input, $as_of );
		$this->assertSame( 0, $report['cohorts'][0]['next_steps'][ $step ]['reached'] );

		$wpdb->insert(
			extrachill_users_concert_tracking_table_name(),
			array(
				'user_id'    => $user,
				'event_id'   => 12,
				'blog_id'    => ec_users_get_events_blog_id(),
				'created_at' => '2026-01-05 10:05:00',
			)
		);
		$report = extrachill_analytics_compute_signup_cohorts( $input, $as_of );
		$this->assertSame( 1, $report['cohorts'][0]['next_steps'][ $step ]['reached'] );
	}

	public function test_repeat_submission_requires_two_accepted_submissions(): void {
		$signup = '2026-01-05 10:00:00';
		$user   = self::factory()->user->create( array( 'user_registered' => $signup ) );
		$this->record( 'user_registration', $signup, array( 'source' => 'event_submission' ), 'submitter', $user );
		$this->record( 'event_submission_result', $signup, array( 'outcome' => 'ok' ), 'submitter' );
		$this->record( 'event_submission_result', '2026-01-05 11:00:00', array( 'outcome' => 'invalid_event' ), '', $user );
		$as_of = strtotime( '2026-01-31 UTC' );

		$report = extrachill_analytics_compute_signup_cohorts( array(), $as_of );
		$this->assertSame( 0, $report['cohorts'][0]['next_steps']['second_submission']['reached'] );

		$this->record( 'event_submission_result', '2026-01-06 11:00:00', array( 'outcome' => 'ok' ), '', $user );
		$report = extrachill_analytics_compute_signup_cohorts( array(), $as_of );
		$this->assertSame( 1, $report['cohorts'][0]['next_steps']['second_submission']['reached'] );
		$this->assertNull( $report['biggest_drop_off'] );
	}

	public function test_suspect_and_attributed_account_fallback(): void {
		$signup  = '2026-01-05 10:00:00';
		$suspect = self::factory()->user->create( array(
			'user_registered' => $signup,
			'user_email'      => 'case@mailinator.com',
		) );
		$this->record( 'user_registration', $signup, array(
			'source' => 'web',
			'method' => 'standard',
		), 'suspect', $suspect );
		$fallback                 = self::factory()->user->create( array( 'user_registered' => $signup ) );
		$this->attributed_users[] = $fallback;
		update_user_meta( $fallback, 'registration_source', 'venue_show_updates' );
		$report = extrachill_analytics_compute_signup_cohorts( array(), strtotime( '2026-01-31 UTC' ) );
		$this->assertCount( 1, $report['cohorts'] );
		$this->assertSame( 'venue_show_updates', $report['cohorts'][0]['entry_path'] );
		$this->assertSame( 1, $report['suspect']['cohort_size'] );
		$this->assertSame( 'venue_show_updates', $report['biggest_drop_off']['entry_path'] );

		$this->record( 'pageview', '2026-01-05 09:59:00', array(), 'suspect' );
		$report = extrachill_analytics_compute_signup_cohorts( array(), strtotime( '2026-01-31 UTC' ) );
		$this->assertSame( 0, $report['suspect']['cohort_size'] );
		$this->assertCount( 2, $report['cohorts'] );
	}
}

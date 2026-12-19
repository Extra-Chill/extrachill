<?php
/**
 * Account journey and privacy integration tests against the network events table.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

final class AccountJourneyTest extends Extrachill_Analytics_TestCase {

	private const VISITOR = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

	/** Insert a retained event without depending on the current request classifier. */
	private function event( string $type, string $date, int $blog = 1, ?int $user = null, array $payload = array(), string $visitor = self::VISITOR ): int {
		global $wpdb;
		$this->assertSame(
			1,
			$wpdb->insert(
				extrachill_analytics_events_table(),
				array(
					'event_type' => $type,
					'event_data' => wp_json_encode( $payload ),
					'source_url' => 'https://extrachill.com/landing/?secret=hidden',
					'created_at' => $date,
					'blog_id'    => $blog,
					'user_id'    => $user,
					'visitor_id' => '' !== $visitor ? $visitor : null,
				)
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Split at the registration row even if adjacent events share its timestamp. */
	public function test_signup_split_and_cross_blog_sessions(): void {
		$user  = self::factory()->user->create_and_get();
		$other = self::factory()->user->create();
		$date  = '2026-01-02 10:00:00';
		$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, '2026-01-01 09:00:00', 1, null, array( 'referrer_host' => 'chatgpt.com' ) );
		$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, $date );
		$this->event( EC_ANALYTICS_EVENT_USER_REGISTRATION, $date, 7, null, array(
			'user_id'  => $user->ID,
			'source'   => 'event_attendance',
			'method'   => 'email_only',
			'referrer' => 'https://example.org/path?token=hidden',
		) );
		$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, $date, 7, $user->ID );
		$this->event( EC_ANALYTICS_EVENT_ATTENDANCE_MARKED, '2026-01-02 10:02:00', 7, null, array( 'user_id' => $user->ID ), '' );
		$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, '2026-01-02 10:32:00', 2, $user->ID, array(), '' );
		$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, '2026-01-02 10:40:00', 3, $other );
		$this->event( EC_ANALYTICS_EVENT_NETWORK_CLICK, '2026-01-02 10:45:00', 3, null, array( 'is_bot' => true ) );
		$this->event( EC_ANALYTICS_EVENT_NETWORK_CLICK, '2026-01-02 11:03:00', 4 );
		update_user_meta( $user->ID, 'last_active', strtotime( '2026-01-03 UTC' ) );

		$result = extrachill_analytics_get_account_journey( array( 'user_login' => $user->user_login ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'example.org', $result['registration']['referrer'] );
		$this->assertSame( '2026-01-01 09:00:00', $result['pre_signup']['first_touch'] );
		$this->assertSame( 'https://extrachill.com/landing/', $result['pre_signup']['landing'] );
		$this->assertSame( 'ai', $result['pre_signup']['referrer_class'] );
		$this->assertSame( 2, $result['pre_signup']['visits'] );
		$this->assertSame( array(
			'events'          => 4,
			'pageviews'       => 2,
			'sessions'        => 2,
			'return_sessions' => 1,
		), $result['totals'] );
		$this->assertSame( array( 7, 2 ), $result['timeline'][0]['blog_ids'] );
		$this->assertSame( array( EC_ANALYTICS_EVENT_NETWORK_CLICK => 1 ), $result['timeline'][1]['notable_events'] );
		$this->assertSame( EC_ANALYTICS_EVENT_ATTENDANCE_MARKED, $result['first_action']['event'] );
		$this->assertSame( 'reached', $result['next_step']['status'] );
		$this->assertSame( '2026-01-03 00:00:00', $result['last_active'] );
	}

	/** Artist join milestones advance in order, not just by presence of an event. */
	public function test_artist_join_reports_the_first_missing_milestone(): void {
		$user = self::factory()->user->create_and_get();
		update_user_meta( $user->ID, 'onboarding_from_join', '1' );
		$this->event( EC_ANALYTICS_EVENT_USER_REGISTRATION, '2026-01-01 10:00:00', 1, $user->ID, array( 'source' => 'web' ) );
		$this->event( EC_ANALYTICS_EVENT_ARTIST_PROFILE_FIRST_PUBLISH, '2026-01-01 10:03:00', 4, $user->ID );
		$this->event( EC_ANALYTICS_EVENT_ARTIST_PROFILE_CREATED, '2026-01-01 10:05:00', 4, $user->ID );

		$result = extrachill_analytics_get_account_journey( array( 'user_id' => $user->ID ) );
		$this->assertSame( 'web/unknown', $result['next_step']['entry_path'] );
		$this->assertSame( 'artist_profile_first_publish', $result['next_step']['pending'] );
		$this->assertSame( 'not_reached', $result['next_step']['status'] );
		$this->assertSame( array(
			'artist_profile_created'       => '2026-01-01 10:05:00',
			'artist_profile_first_publish' => null,
			'artist_link_page_saved'       => null,
		), $result['next_step']['milestones'] );
	}

	/** An exact-path override on the shared filter changes both reports. */
	public function test_shared_next_step_filter_overrides_the_artist_funnel_in_both_reports(): void {
		$date   = '2026-01-05 10:00:00';
		$user   = self::factory()->user->create( array( 'user_registered' => $date ) );
		$action = '2026-01-05 10:05:00';
		update_user_meta( $user, 'onboarding_from_join', '1' );
		$this->event( EC_ANALYTICS_EVENT_USER_REGISTRATION, $date, 1, $user, array(
			'source' => 'web',
			'method' => 'google',
		) );
		$this->event( EC_ANALYTICS_EVENT_ONBOARDING_COMPLETED, $action, 4, $user );

		$filter = static function ( array $steps ): array {
			$steps['web/google'] = array(
				'custom_onboarding' => static fn( $signup ) => extrachill_analytics_signup_ordered_events( $signup, array( EC_ANALYTICS_EVENT_ONBOARDING_COMPLETED ) ),
				'custom_pending'    => '__return_false',
				'custom_later'      => '__return_true',
			);
			return $steps;
		};
		add_filter( 'extrachill_analytics_signup_next_steps', $filter );
		try {
			$cohorts = extrachill_analytics_compute_signup_cohorts( array( 'source' => 'web/google' ), strtotime( '2026-01-31 UTC' ) );
			$journey = extrachill_analytics_get_account_journey( array( 'user_id' => $user ) );
		} finally {
			remove_filter( 'extrachill_analytics_signup_next_steps', $filter );
		}

		$cohort = $cohorts['cohorts'][0];
		$this->assertSame( 'web/artist', $cohort['funnel'] );
		$this->assertSame( array( 'custom_onboarding', 'custom_pending', 'custom_later' ), array_keys( $cohort['next_steps'] ) );
		$this->assertSame( 1, $cohort['next_steps']['custom_onboarding']['reached'] );
		$this->assertSame( 0, $cohort['next_steps']['custom_later']['reached'] );
		$this->assertSame( 'custom_pending', $cohorts['biggest_drop_off']['step'] );
		$this->assertSame( array(
			'entry_path' => 'web/google',
			'status'     => 'not_reached',
			'pending'    => 'custom_pending',
			'milestones' => array(
				'custom_onboarding' => $action,
				'custom_pending'    => null,
				'custom_later'      => null,
			),
		), $journey['next_step'] );
	}

	/** Network-wide per-account reports are not in the team or public REST tier. */
	public function test_only_network_operators_can_execute_the_ability(): void {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$input   = array( 'user_id' => $admin );
		$ability = wp_get_ability( 'extrachill/get-account-journey' );
		$this->assertFalse( $ability->get_meta()['show_in_rest'] );
		wp_set_current_user( 0 );
		$this->assertFalse( $ability->check_permissions( $input ) );
		wp_set_current_user( $admin );
		$this->assertFalse( $ability->check_permissions( $input ) );
		grant_super_admin( $admin );
		try {
			$this->assertTrue( $ability->check_permissions( $input ) );
			$result = $ability->execute( $input );
			$this->assertIsArray( $result );
			$this->assertFalse( $result['registration']['event_recorded'] );
			$this->assertSame( 'unattributed', $result['pre_signup']['status'] );
		} finally {
			revoke_super_admin( $admin );
		}
	}

	/** Export/erase both identities, preserving other accounts and unlinked events. */
	public function test_privacy_export_and_batched_erase_preserve_the_registration_link(): void {
		$user   = self::factory()->user->create_and_get();
		$other  = self::factory()->user->create();
		$date   = '2026-01-02 10:00:00';
		$reg    = $this->event( EC_ANALYTICS_EVENT_USER_REGISTRATION, $date, 1, null, array( 'user_id' => $user->ID ) );
		$linked = $this->event( EC_ANALYTICS_EVENT_PAGEVIEW, '2026-01-01 10:00:00' );
		$owned  = $this->event( EC_ANALYTICS_EVENT_PAGEVIEW, $date, 7, $user->ID, array(), '' );
		$shared = $this->event( EC_ANALYTICS_EVENT_PAGEVIEW, $date, 2, $other );
		$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, $date, 1, null, array(), '' );
		for ( $i = 0; $i < EXTRACHILL_ANALYTICS_ACCOUNT_PRIVACY_BATCH; ++$i ) {
			$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, $date );
		}

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$export    = $exporters['extrachill-account-analytics']['callback'];
		$erase     = $erasers['extrachill-account-analytics']['callback'];
		$page_one  = $export( $user->user_email, 1 );
		$page_two  = $export( $user->user_email, 2 );
		$this->assertFalse( $page_one['done'] );
		$this->assertTrue( $page_two['done'] );
		$items = array_column( array_merge( $page_one['data'], $page_two['data'] ), 'item_id' );
		$this->assertCount( EXTRACHILL_ANALYTICS_ACCOUNT_PRIVACY_BATCH + 3, array_unique( $items ) );
		foreach ( array( $reg, $linked, $owned ) as $id ) {
			$this->assertContains( 'analytics-event-' . $id, $items );
		}
		$this->assertNotContains( 'analytics-event-' . $shared, $items );
		$this->assertStringNotContainsString( 'secret=', wp_json_encode( $page_one ) );

		$first = $erase( $user->user_email, 1 );
		$this->assertTrue( $first['items_removed'] );
		$this->assertFalse( $first['done'] );
		$this->assertSame( 1, $this->event_count( EC_ANALYTICS_EVENT_USER_REGISTRATION ) );
		$this->assertFalse( $erase( $user->user_email, 2 )['done'] );
		$this->assertTrue( $erase( $user->user_email, 3 )['done'] );
		$this->assertSame( array(
			'data' => array(),
			'done' => true,
		), $export( $user->user_email, 1 ) );
		$this->assertSame( 2, $this->event_count() );
	}

	/** A shared registration cookie must not be used as proof of anonymous identity. */
	public function test_shared_signup_cookie_is_not_stitched(): void {
		$user  = self::factory()->user->create_and_get();
		$other = self::factory()->user->create();
		$this->event( EC_ANALYTICS_EVENT_PAGEVIEW, '2026-01-01 10:00:00' );
		$this->event( EC_ANALYTICS_EVENT_USER_REGISTRATION, '2026-01-02 10:00:00', 1, $user->ID );
		$this->event( EC_ANALYTICS_EVENT_USER_REGISTRATION, '2026-01-02 10:01:00', 1, $other );
		$result = extrachill_analytics_get_account_journey( array( 'user_id' => $user->ID ) );
		$this->assertSame( 'unattributed', $result['pre_signup']['status'] );
		$this->assertCount( 1, extrachill_analytics_account_exporter( $user->user_email )['data'] );
	}
}

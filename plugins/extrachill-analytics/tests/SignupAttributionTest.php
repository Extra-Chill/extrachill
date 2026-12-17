<?php
/**
 * Integration tests for signup attribution.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/** Exercise attribution against persisted events and WordPress accounts. */
final class SignupAttributionTest extends Extrachill_Analytics_TestCase {

	/**
	 * Write an event a known number of seconds before the fixture clock.
	 *
	 * @param string      $type Event type.
	 * @param string|null $visitor Browser ID.
	 * @param int         $age Age in seconds.
	 * @param array       $data Event payload.
	 * @param string      $url Stored source URL.
	 * @param int|null    $account Authenticated account column.
	 * @param int         $blog_id Event site.
	 */
	private function record( $type, $visitor, $age, array $data = array(), $url = '', $account = null, $blog_id = 1 ): void {
		global $wpdb;
		$this->assertSame(
			1,
			$wpdb->insert(
				extrachill_analytics_events_table(),
				array(
					'event_type' => $type,
					'visitor_id' => $visitor,
					'user_id'    => $account,
					'created_at' => gmdate( 'Y-m-d H:i:s', $this->clock - $age ),
					'event_data' => wp_json_encode( $data ),
					'source_url' => $url,
					'blog_id'    => $blog_id,
				)
			),
			$wpdb->last_error
		);
	}

	/** @var int Fixture clock. */
	private $clock;

	/** Cover cross-site history, ordering, grouping, source filter, and missing IDs. */
	public function test_first_touch_and_aggregate_only_default(): void {
		$this->clock = time();
		$visitor     = wp_generate_uuid4();
		$second      = wp_generate_uuid4();
		$bot         = array( 'is_bot' => true );
		$web         = array(
			'source'  => 'web',
			'method'  => 'standard',
			'user_id' => 42,
		);
		$contest     = array(
			'source' => 'photo_contest',
			'method' => 'email_only',
		);
		$view        = EC_ANALYTICS_EVENT_PAGEVIEW;
		$signup      = EC_ANALYTICS_EVENT_USER_REGISTRATION;
		$day         = DAY_IN_SECONDS;

		$this->record( $view, $visitor, 9 * $day, $bot, '/bot/' );
		$this->record( $view, $visitor, 7 * $day, array( 'referrer_host' => 'www.google.com' ), 'https://events.extrachill.com/shows/?token=omit#fragment', null, 7 );
		$this->record( $view, $visitor, 7 * $day, array(), '/tie-later/' );
		$this->record( $view, $visitor, 2 * $day, array( 'is_bot' => false ), '/before-same-second/' );
		$this->record( $signup, $visitor, 2 * $day, $web, 'https://extrachill.com/join/?token=omit' );
		$this->record( $view, $visitor, 2 * $day, array(), '/after-same-second/' );
		$this->record( $view, $second, 5 * $day, array( 'referrer_host' => 'chatgpt.com' ), '/landing/' );
		$this->record( $signup, $second, 2 * $day, $web, 'https://extrachill.com/join/' );
		$this->record( $signup, null, 2 * $day, $web );
		$this->record( $signup, '', 2 * $day, $contest );
		$this->record( $signup, null, 2 * $day, array( 'method' => 'google' ) + $web );
		$this->record( $signup, $visitor, 2 * $day, $web + $bot );
		$this->record( $signup, $visitor, 4 * $day, $web );
		$this->record( $signup, $visitor, 100, $web );

		$scope  = array(
			'days'         => 2,
			'end_days_ago' => 1,
		);
		$report = extrachill_analytics_ability_get_signup_attribution( $scope );
		$this->assertNotWPError( $report );
		$this->assertArrayNotHasKey( 'details', $report );
		$this->assertSame( 5, $report['totals']['registrations'] );
		$this->assertSame( 3, $report['totals']['unattributed'] );
		$this->assertSame( 2, $report['totals']['attributed'] );
		$this->assertSame( array( 'web', 'photo_contest', 'web' ), array_column( $report['groups'], 'source' ) );
		$this->assertSame( array( 'standard', 'email_only', 'google' ), array_column( $report['groups'], 'method' ) );
		$group = $report['groups'][0];
		$this->assertSame( 'standard', $group['method'] );
		$this->assertSame( 3, $group['count'] );
		$this->assertSame( 4.0, $group['median_days_to_signup'] );
		$this->assertSame( 1.5, $group['median_pre_signup_visits'] );
		$this->assertSame( array(
			'ai'     => 1,
			'search' => 1,
		), $group['top_referrer_classes'] );
		$this->assertSame( array( 'https://extrachill.com/join/' => 2 ), $group['top_signup_pages'] );

		$filtered = extrachill_analytics_ability_get_signup_attribution( $scope + array(
			'source' => 'web',
			'detail' => true,
		) );
		$this->assertNotWPError( $filtered );
		$this->assertCount( 4, $filtered['details'] );
		$first = $filtered['details'][0];
		$this->assertSame( 42, $first['user_id'] );
		$this->assertSame( 'https://events.extrachill.com/shows/', $first['first_landing_url'] );
		$this->assertSame( 'events.extrachill.com', $first['first_landing_host'] );
		$this->assertArrayHasKey( $first['first_touch_surface'], $group['top_first_touch_surfaces'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->clock - 7 * $day ), $first['first_touch_at'] );
		$this->assertSame( 5 * $day, $first['seconds_to_signup'] );
		$this->assertSame( 3, $first['pre_signup_pageviews'] );
		$this->assertSame( 2, $first['pre_signup_visits'] );
		$this->assertArrayNotHasKey( 'visitor_id', $first );
		$this->assertSame( 'unattributed', $filtered['details'][2]['attribution'] );
		$this->assertNull( $filtered['details'][2]['pre_signup_visits'] );
	}

	/** Only flag shaped logins with neither human browsing nor later activity. */
	public function test_suspects_are_separate_and_activity_rescues_accounts(): void {
		$this->clock = time();
		$view        = EC_ANALYTICS_EVENT_PAGEVIEW;
		$signup      = EC_ANALYTICS_EVENT_USER_REGISTRATION;
		$web         = array(
			'source' => 'web',
			'method' => 'google',
		);
		foreach ( array( 'temp-mailer', 'throwaway-visitor', 'promo-account', 'official-artist', 'reader' ) as $index => $login ) {
			$account = self::factory()->user->create( array( 'user_login' => $login ) );
			$visitor = 0 === $index ? null : wp_generate_uuid4();
			if ( 3 === $index ) {
				$this->record( $view, $visitor, 800 );
			}
			$this->record( $signup, $visitor, 600, $web + array( 'user_id' => $account ) );
			if ( 0 === $index ) {
				$this->record( $view, wp_generate_uuid4(), 500, array( 'is_bot' => true ), '', $account );
				$this->record( EC_ANALYTICS_EVENT_EMAIL_SENT, null, 500, array(), '', $account );
				$this->record( EC_ANALYTICS_EVENT_NEWSLETTER_SIGNUP, null, 500, array( 'context' => 'registration' ), '', $account );
			} elseif ( 1 === $index ) {
				$this->record( $view, $visitor, 500 );
			} elseif ( 2 === $index ) {
				$this->record( $view, wp_generate_uuid4(), 500, array(), '', $account );
			}
		}

		$report = extrachill_analytics_ability_get_signup_attribution( array( 'detail' => true ) );
		$this->assertNotWPError( $report );
		$this->assertSame( 1, $report['totals']['suspect'] );
		$this->assertSame( 1, $report['totals']['unattributed'] );
		$this->assertSame( 4, $report['groups'][0]['count'] );
		$this->assertSame( 1, $report['suspect_groups'][0]['count'] );
		$this->assertSame( array( true, false, false, false, false ), array_column( $report['details'], 'suspect' ) );
	}

	/** Restrict the registered ability to report readers. */
	public function test_registered_ability_requires_reports_permission(): void {
		wp_set_current_user( 0 );
		$ability = wp_get_ability( 'extrachill/get-signup-attribution' );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->assertNotTrue( $ability->check_permissions( array( 'detail' => true ) ) );
	}

	/** Classify only recorded first-touch signals and avoid false domain matches. */
	public function test_first_referrer_classes(): void {
		$this->assertSame( 'email-utm', extrachill_analytics_signup_referrer_class( array(
			'utm_medium'    => 'email',
			'referrer_host' => 'google.com',
		), '', array() ) );
		$this->assertSame( 'social', extrachill_analytics_signup_referrer_class( array( 'referrer_host' => 'l.facebook.com' ), '', array() ) );
		$this->assertSame( 'internal', extrachill_analytics_signup_referrer_class( array( 'referrer_host' => 'community.extrachill.com' ), 'extrachill.com', array( 'community.extrachill.com' ) ) );
		$this->assertSame( 'direct', extrachill_analytics_signup_referrer_class( array(), '', array() ) );
		$this->assertSame( 'other', extrachill_analytics_signup_referrer_class( array( 'referrer_host' => 'notfacebook.com' ), '', array() ) );
	}
}

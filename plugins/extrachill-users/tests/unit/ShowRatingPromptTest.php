<?php
/**
 * Post-show "How was it?" email with a one-tap private rating
 * (Extra-Chill/extrachill#2705).
 *
 * @package ExtraChill\Users
 */

use DataMachineEvents\Core\EventDatesTable;

require_once dirname( __DIR__ ) . '/support/fixtures.php';
require_once dirname( __DIR__ ) . '/support/email-queue-double.php';

// Canonical names live in extrachill-analytics. Mirror them so this suite
// also runs against an analytics checkout that predates them.
foreach ( array(
	'EC_ANALYTICS_EVENT_SHOW_RATING_PROMPTED' => 'show_rating_prompted',
	'EC_ANALYTICS_EVENT_SHOW_RATING_SAVED'    => 'show_rating_saved',
) as $ec_constant => $ec_value ) {
	if ( ! defined( $ec_constant ) ) {
		define( $ec_constant, $ec_value );
	}
}

/**
 * Scheduling, delivery, signed links and the save page.
 */
class Test_Show_Rating_Prompt extends WP_UnitTestCase {

	private int $events_blog_id;

	private int $upcoming_id;

	private int $past_id;

	private int $user_id;

	/** @var array<string, WP_Ability|null> Owner registrations moved aside. */
	private array $displaced = array();

	protected function setUp(): void {
		parent::setUp();

		if ( ! wp_has_ability_category( 'extrachill-users' ) ) {
			do_action( 'wp_abilities_api_categories_init' );
		}

		$this->events_blog_id = self::factory()->blog->create();
		$this->user_id        = self::factory()->user->create( array( 'user_email' => 'rater@example.com' ) );
		add_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		if ( ! post_type_exists( 'data_machine_events' ) ) {
			register_post_type( 'data_machine_events', array( 'public' => true ) );
		}

		switch_to_blog( $this->events_blog_id );
		try {
			update_option( 'timezone_string', 'America/New_York' );
			EventDatesTable::create_table();
			$this->upcoming_id = self::factory()->post->create(
				array(
					'post_type'   => 'data_machine_events',
					'post_status' => 'publish',
					'post_title'  => 'Late Night Show',
				)
			);
			EventDatesTable::upsert( $this->upcoming_id, '2099-07-21 20:00:00', null, 'publish' );
			$this->past_id = self::factory()->post->create(
				array(
					'post_type'   => 'data_machine_events',
					'post_status' => 'publish',
					'post_title'  => 'Last Night Show',
				)
			);
			EventDatesTable::upsert( $this->past_id, '2000-07-21 20:00:00', '2000-07-21 23:00:00', 'publish' );
		} finally {
			restore_current_blog();
		}

		extrachill_users_install_notifications_table();
		extrachill_users_install_concert_tracking_table();
		$this->clear_tables();

		$GLOBALS['ec_show_rating_events'] = array();
		$GLOBALS['ec_show_rating_mail']   = array();
		$this->swap(
			'extrachill/track-analytics-event',
			static function ( $input ) {
				$GLOBALS['ec_show_rating_events'][] = $input;
				return count( $GLOBALS['ec_show_rating_events'] );
			},
			array( 'type' => 'integer' )
		);
		$this->swap(
			'datamachine/send-email-queued',
			static function ( $input ) {
				$GLOBALS['ec_show_rating_mail'][] = $input;
				return array( 'success' => true );
			}
		);
	}

	protected function tearDown(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), EC_USERS_SHOW_RATING_PROMPT_GROUP );
		}
		$this->clear_tables();
		remove_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		remove_filter( 'extrachill_users_schedule_show_rating_prompt', '__return_false' );
		foreach ( $this->displaced as $name => $owner ) {
			ec_users_tests_restore_ability( $name, $owner );
		}
		unset( $GLOBALS['ec_show_rating_events'], $GLOBALS['ec_show_rating_mail'] );
		parent::tearDown();
	}

	public function filter_events_blog_id(): int {
		return $this->events_blog_id;
	}

	// ─── Scheduling ──────────────────────────────────────────────────────────

	/** 10:00 in the events site's timezone, the morning after the show ends. */
	public function test_fire_time_is_ten_am_local_the_morning_after(): void {
		$this->assertSame(
			( new DateTimeImmutable( '2099-07-22 10:00:00', new DateTimeZone( 'America/New_York' ) ) )->getTimestamp(),
			ec_users_show_rating_prompt_fire_at( $this->upcoming_id, $this->events_blog_id )
		);

		// A show that runs past midnight still gets that same morning.
		$this->set_dates( $this->upcoming_id, '2099-07-21 21:00:00', '2099-07-22 01:30:00' );
		$this->assertSame(
			( new DateTimeImmutable( '2099-07-22 10:00:00', new DateTimeZone( 'America/New_York' ) ) )->getTimestamp(),
			ec_users_show_rating_prompt_fire_at( $this->upcoming_id, $this->events_blog_id )
		);

		// A multi-day run is prompted after its last day.
		$this->set_dates( $this->upcoming_id, '2099-07-21 12:00:00', '2099-07-23 23:00:00' );
		$this->assertSame(
			( new DateTimeImmutable( '2099-07-24 10:00:00', new DateTimeZone( 'America/New_York' ) ) )->getTimestamp(),
			ec_users_show_rating_prompt_fire_at( $this->upcoming_id, $this->events_blog_id )
		);
	}

	public function test_confirmed_mark_before_the_show_schedules_and_unmark_cancels(): void {
		$this->require_action_scheduler();

		$this->assertTrue( ec_users_mark_event( $this->user_id, $this->upcoming_id, $this->events_blog_id ) );
		$args = ec_users_show_rating_prompt_args( $this->user_id, $this->upcoming_id, $this->events_blog_id );
		$this->assertSame(
			ec_users_show_rating_prompt_fire_at( $this->upcoming_id, $this->events_blog_id ),
			as_next_scheduled_action( EC_USERS_SHOW_RATING_PROMPT_ACTION, $args, EC_USERS_SHOW_RATING_PROMPT_GROUP )
		);

		$this->assertTrue( ec_users_unmark_event( $this->user_id, $this->upcoming_id, $this->events_blog_id ) );
		$this->assertFalse( as_next_scheduled_action( EC_USERS_SHOW_RATING_PROMPT_ACTION, $args, EC_USERS_SHOW_RATING_PROMPT_GROUP ) );
	}

	public function test_mark_made_after_the_show_is_not_scheduled(): void {
		$this->require_action_scheduler();

		$this->assertTrue( ec_users_mark_event( $this->user_id, $this->past_id, $this->events_blog_id ) );
		$this->assertFalse( $this->scheduled( $this->past_id ) );
	}

	public function test_import_is_not_scheduled(): void {
		$this->require_action_scheduler();

		// The concert-history importer turns scheduling off for its batch.
		add_filter( 'extrachill_users_schedule_show_rating_prompt', '__return_false' );
		$this->assertTrue( ec_users_mark_event( $this->user_id, $this->upcoming_id, $this->events_blog_id ) );
		remove_filter( 'extrachill_users_schedule_show_rating_prompt', '__return_false' );

		$this->assertFalse( $this->scheduled( $this->upcoming_id ) );
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/concert-tracking/import/ImportOrchestrator.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local source file in a test.
		$this->assertStringContainsString( "add_filter( 'extrachill_users_schedule_show_rating_prompt', '__return_false' )", $source );
	}

	public function test_opted_out_user_is_not_scheduled(): void {
		$this->require_action_scheduler();

		ec_users_set_notification_emails_disabled( $this->user_id, true );
		$this->assertTrue( ec_users_mark_event( $this->user_id, $this->upcoming_id, $this->events_blog_id ) );
		$this->assertFalse( $this->scheduled( $this->upcoming_id ) );
	}

	public function test_pending_guest_mark_is_not_scheduled(): void {
		$this->require_action_scheduler();

		ec_users_record_pending_attendance_mark( $this->user_id, $this->upcoming_id, $this->events_blog_id );
		$this->assertFalse( $this->scheduled( $this->upcoming_id ) );
	}

	// ─── Delivery ────────────────────────────────────────────────────────────

	public function test_delivery_sends_one_private_rating_email(): void {
		$this->insert_mark( $this->past_id, '2000-07-21 12:00:00' );

		ec_users_deliver_show_rating_prompt( $this->user_id, $this->past_id, $this->events_blog_id );
		ec_users_deliver_show_rating_prompt( $this->user_id, $this->past_id, $this->events_blog_id );

		$this->assertCount( 1, $GLOBALS['ec_show_rating_mail'], 'At most one email per user per event.' );
		$mail = $GLOBALS['ec_show_rating_mail'][0];
		$this->assertSame( 'rater@example.com', $mail['to'] );
		$this->assertSame( 'How was Last Night Show?', $mail['subject'] );
		$this->assertSame( 'Extra Chill', $mail['from_name'] );
		$this->assertSame( 'extrachill/branded', $mail['template'] );
		$body = $mail['context']['body_html'];
		$this->assertStringContainsString( 'Only you can see it.', $body );
		$this->assertStringContainsString( 'Unsubscribe', $body );
		$this->assertStringNotContainsString( 'Set your password', $body );

		$tokens = $this->tokens( $body );
		$this->assertCount( 5, $tokens );
		$ratings = array();
		foreach ( $tokens as $token ) {
			$claims = ec_users_verify_show_rating_token( $token );
			$this->assertIsArray( $claims );
			$ratings[] = $claims['rating'];
		}
		sort( $ratings );
		$this->assertSame( array( 1, 2, 3, 4, 5 ), $ratings );

		$prompted = $this->events_of( EC_ANALYTICS_EVENT_SHOW_RATING_PROMPTED );
		$this->assertSame(
			array(
				array(
					'user_id'  => $this->user_id,
					'event_id' => $this->past_id,
					'blog_id'  => $this->events_blog_id,
				),
			),
			$prompted
		);
		$this->assertSame( 1, $this->notification_count() );
	}

	public function test_unclaimed_account_gets_the_set_password_link(): void {
		update_user_meta( $this->user_id, 'ec_unclaimed', 1 );
		$this->insert_mark( $this->past_id, '2000-07-21 12:00:00' );

		ec_users_deliver_show_rating_prompt( $this->user_id, $this->past_id, $this->events_blog_id );

		$this->assertStringContainsString( '/reset-password?', $GLOBALS['ec_show_rating_mail'][0]['context']['body_html'] );
	}

	public function test_delivery_skips_opted_out_late_unmarked_and_rated(): void {
		// Opted out after scheduling.
		$this->insert_mark( $this->past_id, '2000-07-21 12:00:00' );
		ec_users_set_notification_emails_disabled( $this->user_id, true );
		ec_users_deliver_show_rating_prompt( $this->user_id, $this->past_id, $this->events_blog_id );
		ec_users_set_notification_emails_disabled( $this->user_id, false );

		// Already rated from My Shows.
		ec_users_set_show_rating( $this->user_id, $this->past_id, $this->events_blog_id, 4 );
		ec_users_deliver_show_rating_prompt( $this->user_id, $this->past_id, $this->events_blog_id );
		$this->clear_tables();

		// Marked after the show ended.
		$this->insert_mark( $this->past_id, '2000-07-25 12:00:00' );
		ec_users_deliver_show_rating_prompt( $this->user_id, $this->past_id, $this->events_blog_id );
		$this->clear_tables();

		// Unmarked before the worker ran.
		ec_users_deliver_show_rating_prompt( $this->user_id, $this->past_id, $this->events_blog_id );

		$this->assertSame( array(), $GLOBALS['ec_show_rating_mail'] );
		$this->assertSame( array(), $this->events_of( EC_ANALYTICS_EVENT_SHOW_RATING_PROMPTED ) );
	}

	// ─── Token ───────────────────────────────────────────────────────────────

	public function test_token_encodes_user_event_and_rating(): void {
		$token = ec_users_show_rating_token( $this->user_id, $this->past_id, $this->events_blog_id, 4 );

		$this->assertSame(
			array(
				'user_id'  => $this->user_id,
				'event_id' => $this->past_id,
				'blog_id'  => $this->events_blog_id,
				'rating'   => 4,
			),
			ec_users_verify_show_rating_token( $token )
		);
	}

	public function test_token_expires(): void {
		$token = ec_users_show_rating_token( $this->user_id, $this->past_id, $this->events_blog_id, 4 );

		$this->assertIsArray( ec_users_verify_show_rating_token( $token, time() + EC_USERS_SHOW_RATING_TOKEN_TTL - 60 ) );
		$this->assertWPError( ec_users_verify_show_rating_token( $token, time() + EC_USERS_SHOW_RATING_TOKEN_TTL + 1 ) );
	}

	public function test_tampered_or_foreign_token_is_rejected(): void {
		$token = ec_users_show_rating_token( $this->user_id, $this->past_id, $this->events_blog_id, 1 );
		list( $payload, $signature ) = explode( '.', $token );

		// Swap the rating in the payload but keep the old signature.
		$json    = base64_decode( strtr( $payload, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $payload ) % 4 ) % 4 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- test tampers with the token.
		$forged  = str_replace( '"rating":1', '"rating":5', (string) $json );
		$payload = rtrim( strtr( base64_encode( $forged ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test tampers with the token.
		$this->assertNotSame( $json, $forged );
		$this->assertWPError( ec_users_verify_show_rating_token( $payload . '.' . $signature ) );

		$this->assertWPError( ec_users_verify_show_rating_token( substr( $token, 0, -1 ) . ( 'a' === substr( $token, -1 ) ? 'b' : 'a' ) ) );
		$this->assertWPError( ec_users_verify_show_rating_token( 'not-a-token' ) );

		$foreign = extrachill_sign(
			EC_USERS_GUEST_ATTENDANCE_PURPOSE,
			array(
				'user_id'  => $this->user_id,
				'event_id' => $this->past_id,
				'blog_id'  => $this->events_blog_id,
				'rating'   => 5,
			),
			600
		);
		$this->assertWPError( ec_users_verify_show_rating_token( $foreign ) );

		$out_of_range = extrachill_sign(
			EC_USERS_SHOW_RATING_PURPOSE,
			array(
				'user_id'  => $this->user_id,
				'event_id' => $this->past_id,
				'blog_id'  => $this->events_blog_id,
				'rating'   => 9,
			),
			600
		);
		$this->assertWPError( ec_users_verify_show_rating_token( $out_of_range ) );
	}

	// ─── Save page ───────────────────────────────────────────────────────────

	public function test_get_renders_the_save_page_without_writing(): void {
		$this->insert_mark( $this->past_id, '2000-07-21 12:00:00' );
		$token = ec_users_show_rating_token( $this->user_id, $this->past_id, $this->events_blog_id, 4 );

		$page = ec_users_show_rating_page( $token, false );

		$this->assertSame( 'How was Last Night Show?', $page['title'] );
		$this->assertStringContainsString( '★★★★☆', $page['message'] );
		$this->assertStringContainsString( 'private', $page['message'] );
		$this->assertStringContainsString( '<form method="post"', $page['action_html'] );
		$this->assertStringContainsString( 'Save rating', $page['action_html'] );
		$this->assertStringContainsString( 'button-1', $page['action_html'] );
		$this->assertSame( array(), ec_users_get_show_ratings( $this->user_id, array( $this->past_id ), $this->events_blog_id ) );
		$this->assertSame( array(), $this->events_of( EC_ANALYTICS_EVENT_SHOW_RATING_SAVED ) );
	}

	public function test_post_saves_through_set_show_rating(): void {
		update_user_meta( $this->user_id, 'ec_unclaimed', 1 );
		$this->insert_mark( $this->past_id, '2000-07-21 12:00:00' );
		$token = ec_users_show_rating_token( $this->user_id, $this->past_id, $this->events_blog_id, 4 );

		$page = ec_users_show_rating_page( $token, true );

		$this->assertSame( array( $this->past_id => 4 ), ec_users_get_show_ratings( $this->user_id, array( $this->past_id ), $this->events_blog_id ) );
		$this->assertSame( 'Rating saved', $page['title'] );
		$this->assertStringContainsString( '★★★★☆', $page['message'] );
		$this->assertStringContainsString( 'only you can see it', $page['message'] );
		// Stands on its own: the claim link leads, My Shows is a small secondary link.
		$this->assertStringContainsString( 'Set your password', $page['action_html'] );
		$this->assertStringContainsString( 'class="button-small"', $page['action_html'] );
		$this->assertStringContainsString( '/my-shows/', $page['action_html'] );
		$this->assertLessThan( strpos( $page['action_html'], 'button-small' ), strpos( $page['action_html'], 'Set your password' ) );

		$this->assertSame(
			array(
				array(
					'user_id'  => $this->user_id,
					'event_id' => $this->past_id,
					'blog_id'  => $this->events_blog_id,
					'source'   => 'email',
				),
			),
			$this->events_of( EC_ANALYTICS_EVENT_SHOW_RATING_SAVED )
		);
	}

	public function test_post_cannot_rate_a_removed_show_and_invalid_link_writes_nothing(): void {
		$token = ec_users_show_rating_token( $this->user_id, $this->past_id, $this->events_blog_id, 5 );

		$this->assertSame( 'Rating not saved', ec_users_show_rating_page( $token, true )['title'] );
		$this->assertSame( 'Rating link expired', ec_users_show_rating_page( 'not-a-token', true )['title'] );
		$this->assertSame( array(), $this->events_of( EC_ANALYTICS_EVENT_SHOW_RATING_SAVED ) );
	}

	public function test_my_shows_save_is_counted_with_its_source(): void {
		$this->insert_mark( $this->past_id, '2000-07-21 12:00:00' );

		$this->assertSame( 3, ec_users_set_show_rating( $this->user_id, $this->past_id, $this->events_blog_id, 3 ) );
		$this->assertSame( 0, ec_users_set_show_rating( $this->user_id, $this->past_id, $this->events_blog_id, 0 ) );

		$saved = $this->events_of( EC_ANALYTICS_EVENT_SHOW_RATING_SAVED );
		$this->assertCount( 1, $saved, 'Clearing a rating is not a save.' );
		$this->assertSame( 'my_shows', $saved[0]['source'] );
		$this->assertArrayNotHasKey( 'rating', $saved[0], 'The private rating stays out of analytics.' );
	}

	// ─── Helpers ─────────────────────────────────────────────────────────────

	private function require_action_scheduler(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded in this environment.' );
		}
	}

	/**
	 * Next run of the rating email for one event.
	 *
	 * @param int $event_id Event post ID.
	 * @return int|bool
	 */
	private function scheduled( int $event_id ) {
		return as_next_scheduled_action(
			EC_USERS_SHOW_RATING_PROMPT_ACTION,
			ec_users_show_rating_prompt_args( $this->user_id, $event_id, $this->events_blog_id ),
			EC_USERS_SHOW_RATING_PROMPT_GROUP
		);
	}

	private function set_dates( int $event_id, string $start, ?string $end ): void {
		switch_to_blog( $this->events_blog_id );
		try {
			EventDatesTable::upsert( $event_id, $start, $end, 'publish' );
		} finally {
			restore_current_blog();
		}
	}

	/** Insert a confirmed mark made at a given UTC time, bypassing hooks. */
	private function insert_mark( int $event_id, string $created_at ): void {
		global $wpdb;
		$wpdb->insert(
			extrachill_users_concert_tracking_table_name(),
			array(
				'user_id'    => $this->user_id,
				'event_id'   => $event_id,
				'blog_id'    => $this->events_blog_id,
				'created_at' => $created_at,
			),
			array( '%d', '%d', '%d', '%s' )
		);
	}

	/**
	 * Signed tokens from the star links in an email body.
	 *
	 * @param string $html Email body.
	 * @return string[]
	 */
	private function tokens( string $html ): array {
		preg_match_all( '/href="([^"]*' . EC_USERS_SHOW_RATING_QUERY_VAR . '[^"]*)"/', $html, $matches );
		$tokens = array();
		foreach ( $matches[1] as $url ) {
			$query = array();
			wp_parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $query );
			$tokens[] = (string) ( $query['token'] ?? '' );
		}
		return $tokens;
	}

	/**
	 * Captured analytics payloads of one type.
	 *
	 * @param string $type Event type.
	 * @return array[]
	 */
	private function events_of( string $type ): array {
		$found = array();
		foreach ( $GLOBALS['ec_show_rating_events'] as $event ) {
			if ( $type === $event['event_type'] ) {
				$found[] = $event['event_data'];
			}
		}
		return $found;
	}

	private function notification_count(): int {
		global $wpdb;
		$table = extrachill_users_notifications_table_name();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND type = %s", $this->user_id, EC_USERS_SHOW_RATING_PROMPT_TYPE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from trusted helper.
	}

	/** Swap one ability for a capturing fake, remembering the owner. */
	private function swap( string $name, callable $callback, array $output_schema = array( 'type' => 'object' ) ): void {
		$this->displaced[ $name ] = ec_users_tests_swap_ability(
			$name,
			array(
				'label'               => 'Test ' . $name,
				'description'         => 'Captures show rating side effects.',
				'category'            => 'extrachill-users',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => $output_schema,
				'permission_callback' => '__return_true',
				'execute_callback'    => $callback,
			)
		);
	}

	private function clear_tables(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . extrachill_users_concert_tracking_table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- trusted table helper in a test.
		$wpdb->query( 'DELETE FROM ' . extrachill_users_notifications_table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- trusted table helper in a test.
	}
}

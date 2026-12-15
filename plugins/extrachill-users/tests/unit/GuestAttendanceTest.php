<?php
/**
 * Guest (logged-out) attendance marking (Extra-Chill/extrachill#2293).
 *
 * @package ExtraChill\Users
 */

use DataMachineEvents\Core\EventDatesTable;

require_once dirname( __DIR__ ) . '/support/fixtures.php';
require_once dirname( __DIR__ ) . '/support/email-queue-double.php';

// Canonical names live in extrachill-analytics. Mirror them so this suite
// also runs against an analytics checkout that predates them.
foreach ( array(
	'EC_ANALYTICS_EVENT_ATTENDANCE_MARKED'          => 'attendance_marked',
	'EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED'  => 'attendance_guest_prompted',
	'EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED' => 'attendance_guest_submitted',
	'EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED' => 'attendance_guest_confirmed',
) as $ec_constant => $ec_value ) {
	if ( ! defined( $ec_constant ) ) {
		define( $ec_constant, $ec_value );
	}
}

/**
 * Email-only attendance: pending until confirmed, never counted before.
 */
class Test_Guest_Attendance extends WP_UnitTestCase {

	private int $events_blog_id;

	private int $event_id;

	/** @var array<string, WP_Ability|null> Owner registrations moved aside. */
	private array $displaced = array();

	protected function setUp(): void {
		parent::setUp();

		if ( ! wp_has_ability_category( 'extrachill-users' ) ) {
			do_action( 'wp_abilities_api_categories_init' );
		}
		if ( ! wp_has_ability( 'extrachill/resolve-account-by-email' ) || ! wp_has_ability( 'extrachill/guest-mark-event' ) ) {
			do_action( 'wp_abilities_api_init' );
		}

		$this->events_blog_id = self::factory()->blog->create();
		add_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		add_filter( 'extrachill_users_guest_attendance_digest_city', array( $this, 'filter_digest_city' ) );
		if ( ! post_type_exists( 'data_machine_events' ) ) {
			register_post_type( 'data_machine_events', array( 'public' => true ) );
		}

		switch_to_blog( $this->events_blog_id );
		try {
			EventDatesTable::create_table();
			$this->event_id = self::factory()->post->create(
				array(
					'post_type'   => 'data_machine_events',
					'post_status' => 'publish',
					'post_title'  => 'Guest Show',
				)
			);
			EventDatesTable::upsert( $this->event_id, '2099-07-21 20:00:00', null, 'publish' );
		} finally {
			restore_current_blog();
		}

		extrachill_users_install_concert_tracking_table();
		$this->clear_tracking_table();
		wp_set_current_user( 0 );

		$GLOBALS['ec_guest_attendance_events'] = array();
		$GLOBALS['ec_guest_attendance_mail']   = array();
		$GLOBALS['ec_guest_attendance_digest'] = array();

		$this->swap(
			'extrachill/track-analytics-event',
			static function ( $input ) {
				$GLOBALS['ec_guest_attendance_events'][] = $input;
				return count( $GLOBALS['ec_guest_attendance_events'] );
			},
			array( 'type' => 'integer' )
		);
		$this->swap(
			'datamachine/send-email-queued',
			static function ( $input ) {
				$GLOBALS['ec_guest_attendance_mail'][] = $input;
				return array( 'success' => true );
			}
		);
		$this->swap(
			'extrachill/guest-subscribe-local-scene-digest',
			static function ( $input ) {
				$GLOBALS['ec_guest_attendance_digest'][] = $input;
				return array( 'status' => 'check_inbox' );
			}
		);
	}

	protected function tearDown(): void {
		$this->clear_tracking_table();
		remove_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		remove_filter( 'extrachill_users_guest_attendance_digest_city', array( $this, 'filter_digest_city' ) );
		foreach ( $this->displaced as $name => $owner ) {
			ec_users_tests_restore_ability( $name, $owner );
		}
		unset( $GLOBALS['ec_guest_attendance_events'], $GLOBALS['ec_guest_attendance_mail'], $GLOBALS['ec_guest_attendance_digest'] );
		parent::tearDown();
	}

	public function filter_events_blog_id(): int {
		return $this->events_blog_id;
	}

	public function filter_digest_city(): array {
		return array(
			'slug' => 'charleston',
			'name' => 'Charleston',
		);
	}

	public function test_abilities_are_registered_and_hidden_from_rest(): void {
		foreach ( array( 'extrachill/guest-mark-event', 'extrachill/record-guest-attendance-prompt' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertFalse( (bool) ( $ability->get_meta()['show_in_rest'] ?? false ), $name );
		}
	}

	public function test_new_email_creates_an_unclaimed_account_with_a_pending_mark(): void {
		$result = $this->guest_mark( 'new-guest@gmail.con' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$user = get_user_by( 'email', 'new-guest@gmail.con' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertTrue( ec_users_is_account_unclaimed( $user->ID ) );
		$this->assertSame( EC_USERS_GUEST_ATTENDANCE_SOURCE, get_user_meta( $user->ID, 'registration_source', true ) );
		$this->assertTrue( ec_users_has_pending_attendance_mark( $user->ID, $this->event_id, $this->events_blog_id ) );

		$this->assertCount( 1, $GLOBALS['ec_guest_attendance_mail'] );
		$mail = $GLOBALS['ec_guest_attendance_mail'][0];
		$this->assertSame( 'new-guest@gmail.con', $mail['to'] );
		$this->assertSame( array(), $this->registration_events() );
		$this->assertStringContainsString( EC_USERS_GUEST_ATTENDANCE_QUERY_VAR . '=1', $mail['context']['cta_url'] );
		$this->assertStringContainsString( '/reset-password?', $mail['context']['body_html'] );
	}

	public function test_existing_email_reuses_the_account(): void {
		$existing = self::factory()->user->create( array( 'user_email' => 'member@example.com' ) );

		$this->assertSame( array( 'status' => 'check_inbox' ), $this->guest_mark( 'member@example.com' ) );

		$this->assertSame( $existing, get_user_by( 'email', 'member@example.com' )->ID );
		$this->assertSame( '', (string) get_user_meta( $existing, 'registration_source', true ) );
		$this->assertFalse( ec_users_is_account_unclaimed( $existing ) );
		$this->assertTrue( ec_users_has_pending_attendance_mark( $existing, $this->event_id, $this->events_blog_id ) );
		// A claimed account gets no set-password link.
		$this->assertStringNotContainsString( '/reset-password?', $GLOBALS['ec_guest_attendance_mail'][0]['context']['body_html'] );
	}

	public function test_pending_mark_is_excluded_from_verified_draw(): void {
		$fired = 0;
		$hook  = static function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'ec_users_event_marked', $hook );

		$this->guest_mark( 'pending@example.com' );
		$user_id = get_user_by( 'email', 'pending@example.com' )->ID;

		remove_action( 'ec_users_event_marked', $hook );

		$this->assertTrue( ec_users_has_pending_attendance_mark( $user_id, $this->event_id, $this->events_blog_id ) );
		$this->assertFalse( ec_users_is_event_marked( $user_id, $this->event_id, $this->events_blog_id ) );
		$this->assertSame( 0, ec_users_get_event_mark_count( $this->event_id, $this->events_blog_id ) );
		$this->assertSame( array(), ec_users_get_event_marked_user_ids( $this->event_id, $this->events_blog_id ) );
		$this->assertSame( 0, ec_users_get_user_event_count( $user_id ) );
		$this->assertSame( 0, $fired, 'RSVP passes and other verified-draw listeners must not fire for a pending mark.' );
	}

	public function test_confirm_claims_the_pending_mark(): void {
		$this->guest_mark( 'confirm@example.com' );
		$user_id = get_user_by( 'email', 'confirm@example.com' )->ID;
		$token   = $this->token( $GLOBALS['ec_guest_attendance_mail'][0]['context']['cta_url'] );

		$result = ec_users_confirm_guest_attendance( $token );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['confirmed'] );
		$this->assertSame( $user_id, $result['user_id'] );
		$this->assertStringContainsString( '/reset-password?', $result['claim_url'] );
		$this->assertTrue( ec_users_is_event_marked( $user_id, $this->event_id, $this->events_blog_id ) );
		$this->assertFalse( ec_users_has_pending_attendance_mark( $user_id, $this->event_id, $this->events_blog_id ) );
		$this->assertSame( 1, ec_users_get_event_mark_count( $this->event_id, $this->events_blog_id ) );

		$this->assertTrue( ec_users_is_account_unclaimed( $user_id ) );
		$this->assertCount( 1, $this->registration_events() );
		$this->assertSame(
			array( 'user_id' => $user_id, 'source' => EC_USERS_GUEST_ATTENDANCE_SOURCE, 'method' => 'email_only' ),
			$this->registration_events()[0]['event_data']
		);

		// A replay and subsequent password claim must not count again.
		$replay = ec_users_confirm_guest_attendance( $token );
		$this->assertFalse( $replay['confirmed'] );
		$this->assertSame( 1, ec_users_get_event_mark_count( $this->event_id, $this->events_blog_id ) );
		reset_password( get_userdata( $user_id ), 'Claimed-account-password!123' );
		$this->assertFalse( ec_users_is_account_unclaimed( $user_id ) );
		$this->assertCount( 1, $this->registration_events() );
	}

	public function test_password_claim_counts_before_an_attendance_confirmation(): void {
		$this->guest_mark( 'claim-first@example.com' );
		$user = get_user_by( 'email', 'claim-first@example.com' );
		$this->assertSame( array(), $this->registration_events() );

		reset_password( $user, 'Claimed-account-password!123' );
		$this->assertCount( 1, $this->registration_events() );

		$token = $this->token( $GLOBALS['ec_guest_attendance_mail'][0]['context']['cta_url'] );
		$this->assertTrue( ec_users_confirm_guest_attendance( $token )['confirmed'] );
		$this->assertCount( 1, $this->registration_events() );
	}

	private function registration_events(): array {
		return array_values( array_filter( $GLOBALS['ec_guest_attendance_events'], static fn( $event ) => 'user_registration' === $event['event_type'] ) );
	}

	public function test_replayed_link_does_not_re_add_a_removed_show(): void {
		$this->guest_mark( 'removed@example.com' );
		$user_id = get_user_by( 'email', 'removed@example.com' )->ID;
		$token   = $this->token( $GLOBALS['ec_guest_attendance_mail'][0]['context']['cta_url'] );
		ec_users_confirm_guest_attendance( $token );
		ec_users_unmark_event( $user_id, $this->event_id, $this->events_blog_id );

		$this->assertWPError( ec_users_confirm_guest_attendance( $token ) );
		$this->assertFalse( ec_users_is_event_marked( $user_id, $this->event_id, $this->events_blog_id ) );
	}

	public function test_invalid_token_changes_nothing(): void {
		$this->assertWPError( ec_users_confirm_guest_attendance( 'not-a-token' ) );

		$foreign = extrachill_sign(
			'users.notifications_unsubscribe',
			array(
				'user_id'  => 1,
				'event_id' => $this->event_id,
				'blog_id'  => $this->events_blog_id,
			),
			600
		);
		$this->assertWPError( ec_users_confirm_guest_attendance( $foreign ) );
		$this->assertSame( 0, ec_users_get_event_mark_count( $this->event_id, $this->events_blog_id ) );
	}

	public function test_confirm_page_get_is_scanner_safe_and_post_confirms(): void {
		$this->guest_mark( 'page@example.com' );
		$user_id = get_user_by( 'email', 'page@example.com' )->ID;
		$token   = $this->token( $GLOBALS['ec_guest_attendance_mail'][0]['context']['cta_url'] );

		$get = ec_users_guest_attendance_confirm_page( $token, false );
		$this->assertStringContainsString( '<form method="post"', $get['action_html'] );
		$this->assertStringContainsString( 'button-1', $get['action_html'] );
		$this->assertFalse( ec_users_is_event_marked( $user_id, $this->event_id, $this->events_blog_id ) );
		$this->assertSame( array(), $this->registration_events() );

		$post = ec_users_guest_attendance_confirm_page( $token, true );
		$this->assertStringContainsString( 'Set your password', $post['action_html'] );
		$this->assertTrue( ec_users_is_event_marked( $user_id, $this->event_id, $this->events_blog_id ) );
	}

	public function test_digest_is_requested_only_when_opted_in(): void {
		$this->guest_mark( 'no-digest@example.com' );
		$this->assertSame( array(), $GLOBALS['ec_guest_attendance_digest'] );

		$this->guest_mark( 'digest@example.com', array( 'digest_opt_in' => true ) );
		$this->assertSame(
			array(
				array(
					'location_slug' => 'charleston',
					'scope'         => 'location',
					'email'         => 'digest@example.com',
				),
			),
			$GLOBALS['ec_guest_attendance_digest']
		);
	}

	public function test_digest_is_not_requested_without_a_city_even_when_opted_in(): void {
		remove_filter( 'extrachill_users_guest_attendance_digest_city', array( $this, 'filter_digest_city' ) );
		add_filter( 'extrachill_users_guest_attendance_digest_city', '__return_null' );

		$this->guest_mark( 'cityless@example.com', array( 'digest_opt_in' => true ) );

		remove_filter( 'extrachill_users_guest_attendance_digest_city', '__return_null' );
		$this->assertSame( array(), $GLOBALS['ec_guest_attendance_digest'] );
	}

	public function test_funnel_events_cover_prompt_submit_and_confirm(): void {
		$prompt = wp_get_ability( 'extrachill/record-guest-attendance-prompt' )->execute(
			array(
				'event_id'          => $this->event_id,
				'analytics_context' => 'partner_rsvp',
			)
		);
		$this->assertSame( array( 'status' => 'recorded' ), $prompt );

		$this->guest_mark( 'funnel@example.com', array( 'digest_opt_in' => true ) );
		$user_id = get_user_by( 'email', 'funnel@example.com' )->ID;
		ec_users_confirm_guest_attendance( $this->token( $GLOBALS['ec_guest_attendance_mail'][0]['context']['cta_url'] ) );

		$by_type = array();
		foreach ( $GLOBALS['ec_guest_attendance_events'] as $event ) {
			$by_type[ $event['event_type'] ][] = $event['event_data'];
		}

		$this->assertSame(
			array(
				'event_id' => $this->event_id,
				'blog_id'  => $this->events_blog_id,
				'timing'   => 'upcoming',
				'context'  => 'partner_rsvp',
			),
			$by_type[ EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_PROMPTED ][0]
		);
		$this->assertSame(
			array(
				'user_id'       => $user_id,
				'event_id'      => $this->event_id,
				'blog_id'       => $this->events_blog_id,
				'timing'        => 'upcoming',
				'digest_opt_in' => true,
			),
			$by_type[ EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_SUBMITTED ][0]
		);
		$this->assertSame(
			array(
				'user_id'    => $user_id,
				'event_id'   => $this->event_id,
				'blog_id'    => $this->events_blog_id,
				'timing'     => 'upcoming',
				'first_mark' => true,
			),
			$by_type[ EC_ANALYTICS_EVENT_ATTENDANCE_GUEST_CONFIRMED ][0]
		);

		// No payload carries the email address.
		$this->assertStringNotContainsString( 'funnel@example.com', wp_json_encode( $GLOBALS['ec_guest_attendance_events'] ) );
	}

	public function test_repeat_submit_is_throttled_and_already_confirmed_sends_nothing(): void {
		$this->guest_mark( 'repeat@example.com' );
		$this->guest_mark( 'repeat@example.com' );
		$this->assertCount( 1, $GLOBALS['ec_guest_attendance_mail'] );

		ec_users_confirm_guest_attendance( $this->token( $GLOBALS['ec_guest_attendance_mail'][0]['context']['cta_url'] ) );
		$user_id = get_user_by( 'email', 'repeat@example.com' )->ID;
		delete_transient( ec_users_guest_attendance_resend_key( $user_id, $this->event_id, $this->events_blog_id ) );

		$this->assertSame( array( 'status' => 'check_inbox' ), $this->guest_mark( 'repeat@example.com' ) );
		$this->assertCount( 1, $GLOBALS['ec_guest_attendance_mail'] );
		$this->assertFalse( ec_users_has_pending_attendance_mark( $user_id, $this->event_id, $this->events_blog_id ) );
	}

	public function test_invalid_email_and_unknown_event_are_rejected(): void {
		$this->assertSame( 'invalid_email', $this->guest_mark( 'not-an-email' )->get_error_code() );
		$this->assertWPError( ec_users_guest_mark_event( 'ok@example.com', 999999, 0 ) );
		$this->assertFalse( get_user_by( 'email', 'ok@example.com' ) );
	}

	/** Run the guest mark through the ability, as the REST adapter does. */
	private function guest_mark( string $email, array $extra = array() ) {
		return wp_get_ability( 'extrachill/guest-mark-event' )->execute(
			array_merge(
				array(
					'event_id' => $this->event_id,
					'email'    => $email,
				),
				$extra
			)
		);
	}

	/** Pull the signed token out of a confirm URL. */
	private function token( string $url ): string {
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return (string) ( $query['token'] ?? '' );
	}

	/** Swap one ability for a capturing fake, remembering the owner. */
	private function swap( string $name, callable $callback, array $output_schema = array( 'type' => 'object' ) ): void {
		$this->displaced[ $name ] = ec_users_tests_swap_ability(
			$name,
			array(
				'label'               => 'Test ' . $name,
				'description'         => 'Captures guest attendance side effects.',
				'category'            => 'extrachill-users',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => $output_schema,
				'permission_callback' => '__return_true',
				'execute_callback'    => $callback,
			)
		);
	}

	private function clear_tracking_table(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . extrachill_users_concert_tracking_table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- trusted table helper in a test.
	}
}

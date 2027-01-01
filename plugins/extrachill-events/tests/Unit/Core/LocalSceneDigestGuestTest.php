<?php
/**
 * Email-only Local Scene digest signup (extrachill-events#989).
 *
 * Covers: unknown email gets an unclaimed account and one confirmation
 * email with the claim link but no subscription; confirming subscribes and
 * saves the city only when the account has none; a claimed account gets no
 * claim link; tampered, cross-purpose and expired links are rejected; repeat
 * requests are throttled; the response never leaks anything; every request
 * records its city on the account as pending until confirmed (#465).
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Tests\Support\DigestFixtures;
use WP_Error;
use WP_Term;
use WP_UnitTestCase;
use WP_User;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/DigestFixtures.php';

/** Guest digest signup with real accounts, consent rows and delivered mail. */
class LocalSceneDigestGuestTest extends WP_UnitTestCase {
	use DigestFixtures {
		set_up as private set_up_digest;
		tear_down as private tear_down_digest;
		wpSetUpBeforeClass as private install_digest_tables;
	}

	private WP_Term $city;

	/** @var array<int,array> Input of every queued email. */
	private array $queued_args = array();

	public static function wpSetUpBeforeClass(): void {
		self::install_digest_tables();
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/database/events-db.php';
		extrachill_analytics_events_create_table();
	}

	public function set_up(): void {
		$this->set_up_digest();
		// The managed Events suite mounts Analytics without activating it.
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/event-types.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/email-tracking.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/ses-notifications.php';
		require_once WP_PLUGIN_DIR . '/extrachill-analytics/inc/core/events.php';
		remove_filter( 'wp_mail', 'extrachill_analytics_ses_mail_headers', 100 );
		remove_action( 'wp_mail_succeeded', 'extrachill_analytics_log_email_sent' );
		remove_action( 'wp_mail_failed', 'extrachill_analytics_log_email_failed' );
		remove_action( 'init', 'extrachill_analytics_schedule_email_cleanup' );
		remove_filter( 'wp_privacy_personal_data_exporters', 'extrachill_analytics_register_email_event_exporter' );
		remove_filter( 'wp_privacy_personal_data_erasers', 'extrachill_analytics_register_email_event_eraser' );
		extrachill_analytics_ses_send_receipt();
		$this->city = get_term( $this->create_city( 'Charleston' ) );
		extrachill_events_digest_subscription_context( array() );
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ): void {
				if ( 'datamachine/send-email-queued' === $name ) {
					$this->queued_args[] = $input;
				}
			},
			10,
			2
		);
	}

	/** Create an account that already exists before signup. */
	private function guest( string $email = 'new@example.com' ): int {
		return $this->create_user( 'subscriber', $email );
	}

	/** The account behind the default signup address. */
	private function guest_id(): int {
		$user = get_user_by( 'email', 'new@example.com' );
		$this->assertInstanceOf( WP_User::class, $user );
		return $user->ID;
	}

	/** Create another city. */
	private function add_city( string $slug ): void {
		$this->create_city( ucfirst( $slug ), 'State of ' . $slug );
	}

	/** Store an account's request ledger. */
	private function seed_requests( int $user_id, array $entries ): void {
		update_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, $entries );
	}

	/** When the account was reminded, or null. */
	private function account_reminded_at( int $user_id ): ?int {
		$stored = get_user_meta( $user_id, '_ec_local_scene_digest_reminded_at', true );
		return '' === $stored ? null : (int) $stored;
	}

	/** Every consent an account holds, as entity|taxonomy|slug. */
	private function subscriptions( int $user_id ): array {
		return array_map( static fn( array $row ): string => implode( '|', $row ), extrachill_users_list_entity_subscriptions( $user_id )['subscriptions'] );
	}

	/** Slug of the account's saved Local Scene, or an empty string. */
	private function local_scene( int $user_id ): string {
		return extrachill_users_get_local_scene( $user_id )['slug'] ?? '';
	}

	/** Digest subscription events sent to analytics. */
	private function digest_events(): array {
		return array_values( array_filter( $this->analytics->getArrayCopy(), static fn( array $event ): bool => EC_ANALYTICS_EVENT_LOCAL_SCENE_DIGEST_SUBSCRIBED === $event['event_type'] ) );
	}

	/** A normalized entry with no delivery record, as legacy rows read back. */
	private function legacy_entry( ?int $requested_at, ?int $confirmed_at = null ): array {
		return array(
			'requested_at'           => $requested_at,
			'confirmed_at'           => $confirmed_at,
			'email_status'           => null,
			'email_queued_at'        => null,
			'email_action_id'        => null,
			'email_error'            => null,
			'email_sent_at'          => null,
			'email_message_tag'      => null,
			'email_outcome'          => null,
			'email_outcome_at'       => null,
			'email_permanent_bounce' => null,
			'sends'                  => null,
			'reminded_at'            => null,
		);
	}

	/** Stand in for Extra Chill Analytics: its listener enqueues the visitor-minting tracker. */
	private function hook_analytics_view_tracker(): void {
		add_action(
			'extrachill_events_standalone_page_assets',
			static fn() => wp_enqueue_script( 'extrachill-view-tracking', 'https://example.com/view-tracking.js', array(), '1', true ),
			20
		);
	}

	/** Remove the tracker again so no other test prints it. */
	public function tear_down(): void {
		wp_dequeue_script( 'extrachill-view-tracking' );
		wp_deregister_script( 'extrachill-view-tracking' );
		$this->tear_down_digest();
	}

	/** The confirm link in a delivered email. */
	private function confirm_url( int $index = 0 ): string {
		$mail = $this->deliver_queued_mail();
		$this->assertArrayHasKey( $index, $mail );
		$this->assertSame( 1, preg_match( '/href="([^"]*ec_digest_confirm=1[^"]*)"/', $mail[ $index ]['message'], $matches ) );
		return html_entity_decode( $matches[1], ENT_QUOTES );
	}

	/** Query parameters of the confirm link in a delivered email. */
	private function confirm_params( int $index = 0 ): array {
		wp_parse_str( (string) wp_parse_url( $this->confirm_url( $index ), PHP_URL_QUERY ), $params );
		return $params;
	}

	public function test_unknown_email_gets_one_confirm_email_with_claim_link_and_no_subscription(): void {
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$user_id = $this->guest_id();
		$this->assertTrue( ec_users_is_account_unclaimed( $user_id ) );
		$this->assertSame( 'local_scene_digest', get_user_meta( $user_id, 'registration_source', true ) );
		$this->assertSame( get_term_link( $this->city ), get_user_meta( $user_id, 'registration_page', true ) );
		$mail = $this->deliver_queued_mail();
		$this->assertCount( 1, $mail );
		$this->assertSame( array( 'new@example.com' ), (array) $mail[0]['to'] );
		$this->assertStringContainsString( "this week's shows in Charleston", $mail[0]['subject'] );
		$this->assertStringContainsString( 'Set your password', $mail[0]['message'] );
		$this->assertStringContainsString( '/reset-password', $mail[0]['message'] );
		$this->assertStringStartsWith( add_query_arg( 'ec_digest_confirm', 1, get_term_link( $this->city ) ), $this->confirm_url() );
		$this->assertSame( array(), $this->subscriptions( $user_id ) );
	}

	public function test_term_link_error_omits_registration_page_without_blocking_signup(): void {
		add_filter( 'term_link', static fn() => new WP_Error( 'invalid_term', 'Invalid term.' ) );

		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$this->assertSame( '', get_user_meta( $this->guest_id(), 'registration_page', true ) );
		$this->assertCount( 1, $this->deliver_queued_mail() );
	}

	public function test_confirm_subscribes_saves_city_and_tracks_via_guest(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$result = extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$this->assertTrue( $result['subscribed'] );
		$this->assertTrue( $this->is_subscribed( $this->guest_id(), 'charleston' ) );
		$this->assertSame( 'charleston', $this->local_scene( $this->guest_id() ) );
		$events = $this->digest_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'guest', $events[0]['event_data']['via'] );
		$this->assertSame( 'email_confirm', $events[0]['event_data']['surface'] );
	}

	public function test_confirm_keeps_an_existing_local_scene(): void {
		$user_id = $this->guest();
		$this->add_city( 'austin' );
		$this->assertTrue( extrachill_users_set_local_scene( $user_id, 'austin' ) );
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$this->assertTrue( $this->is_subscribed( $user_id, 'charleston' ) );
		$this->assertSame( 'austin', $this->local_scene( $user_id ) );
	}

	public function test_claimed_account_gets_no_claim_link(): void {
		$this->guest( 'known@example.com' );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'known@example.com' );

		$mail = $this->deliver_queued_mail();
		$this->assertCount( 1, $mail );
		$this->assertStringNotContainsString( 'Set your password', $mail[0]['message'] );
	}

	/** A correctly signed old link gets the invalid page and subscribes nobody. */
	public function test_old_style_confirm_links_are_rejected(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$user_id = $this->guest_id();
		$expires = time() + 60;
		$old     = array(
			'user'      => (string) $user_id,
			'location'  => 'charleston',
			'expires'   => (string) $expires,
			'signature' => hash_hmac( 'sha256', "confirm|$user_id|charleston|$expires", wp_salt( 'auth' ) ),
		);

		$this->assertWPError( extrachill_events_confirm_guest_digest( $old ) );
		foreach ( array( false, true ) as $is_post ) {
			$page = extrachill_events_guest_digest_confirm_page( $old, $is_post );
			$this->assertSame( 'Confirmation link invalid', $page['title'] );
			$this->assertSame( '', $page['action_html'] );
		}
		$this->assertSame( array(), $this->subscriptions( $user_id ) );
	}

	public function test_tampered_cross_purpose_and_expired_links_are_rejected(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params  = $this->confirm_params();
		$user_id = $this->guest_id();

		$other_user          = $params;
		$other_user['token'] = extrachill_sign( 'events.guest_digest_confirm', array(
			'user_id' => $user_id + 1000,
			'slug'    => 'charleston',
		), 3600 );
		$this->assertWPError( extrachill_events_confirm_guest_digest( $other_user ) );

		$bad_sig          = $params;
		$bad_sig['token'] = 'invalid';
		$this->assertWPError( extrachill_events_confirm_guest_digest( $bad_sig ) );

		// An unsubscribe token for the same user and city is not a confirm.
		$unsub          = $params;
		$unsub['token'] = extrachill_sign( 'events.digest_unsubscribe', array(
			'user_id' => $user_id,
			'slug'    => 'charleston',
		), 3600 );
		$this->assertWPError( extrachill_events_confirm_guest_digest( $unsub ) );

		$this->assertIsArray( extrachill_events_verify_guest_digest_confirm( $params ) );
		$this->assertWPError( extrachill_events_verify_guest_digest_confirm( $params, time() + EXTRACHILL_EVENTS_GUEST_DIGEST_CONFIRM_TTL + 1 ) );

		$this->assertSame( array(), $this->subscriptions( $user_id ) );
	}

	public function test_repeat_request_is_throttled_but_answers_the_same(): void {
		$first  = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$second = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->deliver_queued_mail() );
	}

	public function test_response_leaks_nothing_about_the_account(): void {
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$this->assertStringNotContainsString( (string) $this->guest_id(), (string) wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'claim', (string) wp_json_encode( $result ) );
	}

	public function test_non_city_location_and_bad_email_are_rejected_without_mail(): void {
		// A state has one ancestor, so it is not a city.
		$this->assertSame( 'city_not_found', extrachill_events_guest_subscribe_local_scene_digest( 'south-carolina', 'new@example.com' )->get_error_code() );

		$this->assertSame( 'invalid_email', extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'not-an-email' )->get_error_code() );
		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertFalse( get_user_by( 'email', 'new@example.com' ), 'No account is created.' );
		$this->assertSame( array(), extrachill_events_guest_digest_request_user_ids() );
	}

	public function test_venue_guest_signup_is_double_opt_in_and_subscribes_only_the_venue(): void {
		$this->create_venue( 'Lofi Brewing' );

		$result = extrachill_events_guest_subscribe_local_scene_digest( 'lofi-brewing', 'new@example.com', array(), 'venue' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$user_id = $this->guest_id();
		$this->assertSame( 'venue_show_updates', get_user_meta( $user_id, 'registration_source', true ) );
		$mail = $this->deliver_queued_mail()[0];
		$this->assertSame( 'Confirm to get Lofi Brewing show updates', $mail['subject'] );
		$this->assertStringContainsString( 'when Lofi Brewing has shows coming up', $mail['message'] );
		$this->assertSame( array(), $this->subscriptions( $this->guest_id() ), 'Nothing is subscribed before the inbox owner confirms.' );
		$this->assertSame( array(), extrachill_events_get_guest_digest_requests( $user_id ), 'Venue requests stay out of the city request ledger.' );

		$params = $this->confirm_params();
		$page   = extrachill_events_guest_digest_confirm_page( $params, false );
		$this->assertSame( 'Get Lofi Brewing show updates?', $page['title'] );
		$this->assertSame( array(), $this->subscriptions( $this->guest_id() ), 'GET never subscribes.' );

		$done = extrachill_events_guest_digest_confirm_page( $params, true );
		$this->assertStringContainsString( 'Upcoming shows at Lofi Brewing', $done['message'] );
		$this->assertSame( array( 'venue_show_updates|venue|lofi-brewing' ), $this->subscriptions( $user_id ) );
		$this->assertSame( '', $this->local_scene( $user_id ), 'Following a venue never sets the Local Scene.' );
		$this->assertSame( array(), $this->digest_events(), 'City digest analytics are not emitted for venue consent.' );
	}

	public function test_venue_and_city_signups_throttle_independently_and_reject_unknown_venues(): void {
		$this->create_venue( 'Lofi Brewing' );
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_guest_subscribe_local_scene_digest( 'lofi-brewing', 'new@example.com', array(), 'venue' );
		$this->assertCount( 2, $this->deliver_queued_mail() );

		$this->assertSame( 'venue_not_found', extrachill_events_guest_subscribe_local_scene_digest( 'nowhere', 'new@example.com', array(), 'venue' )->get_error_code() );

		// A city confirm token cannot be replayed as venue consent, and vice versa.
		$forged = array(
			'token' => extrachill_sign( 'events.guest_digest_confirm', array(
				'user_id' => $this->guest_id(),
				'slug'    => 'charleston',
				'scope'   => 'venue',
			), 3600 ),
		);
		$this->assertWPError( extrachill_events_confirm_guest_digest( $forged ) );
		$unknown = array(
			'token' => extrachill_sign( 'events.guest_digest_confirm', array(
				'user_id' => $this->guest_id(),
				'slug'    => 'lofi-brewing',
				'scope'   => 'artist',
			), 3600 ),
		);
		$this->assertWPError( extrachill_events_confirm_guest_digest( $unknown ) );
	}

	public function test_request_records_pending_city_without_subscribing_or_setting_scene(): void {
		$before = time();
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$requests = extrachill_events_get_guest_digest_requests( $this->guest_id() );
		$this->assertSame( array( 'charleston' ), array_keys( $requests ) );
		$this->assertGreaterThanOrEqual( $before, $requests['charleston']['requested_at'] );
		$this->assertNull( $requests['charleston']['confirmed_at'] );
		$this->assertSame( array(), $this->subscriptions( $this->guest_id() ) );
		$this->assertSame( '', $this->local_scene( $this->guest_id() ) );
		$this->assertSame( array(), $this->digest_events() );
	}

	public function test_confirm_marks_the_request_confirmed_and_keeps_requested_at(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$requested_at = extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston']['requested_at'];

		extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$entry = extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston'];
		$this->assertSame( $requested_at, $entry['requested_at'] );
		$this->assertIsInt( $entry['confirmed_at'] );
		$this->assertGreaterThanOrEqual( $requested_at, $entry['confirmed_at'] );
	}

	public function test_failed_confirm_leaves_the_request_pending(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params          = $this->confirm_params();
		$params['token'] = 'invalid';

		$this->assertWPError( extrachill_events_confirm_guest_digest( $params ) );
		$this->assertNull( extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston']['confirmed_at'] );
	}

	public function test_repeat_request_inside_throttle_is_recorded_idempotently(): void {
		// Seed an earlier request so a reset of requested_at would be visible.
		$user_id = $this->guest();
		$seed    = array(
			'charleston' => array(
				'requested_at' => 1000,
				'confirmed_at' => null,
			),
		);
		$this->seed_requests( $user_id, $seed );
		set_transient( extrachill_events_guest_digest_resend_key( $user_id, 'charleston' ), 1 );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertSame( $seed, get_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, true ), 'Nothing is rewritten.' );
		$this->assertSame(
			array( 'charleston' => $this->legacy_entry( 1000 ) ),
			extrachill_events_get_guest_digest_requests( $user_id )
		);
	}

	public function test_throttled_first_request_is_still_recorded(): void {
		set_transient( extrachill_events_guest_digest_resend_key( $this->guest(), 'charleston' ), 1 );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertArrayHasKey( 'charleston', extrachill_events_get_guest_digest_requests( $this->guest_id() ) );
	}

	public function test_multiple_cities_are_tracked_independently(): void {
		$this->add_city( 'austin' );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_guest_subscribe_local_scene_digest( 'austin', 'new@example.com' );
		$this->assertCount( 2, $this->deliver_queued_mail() );
		extrachill_events_confirm_guest_digest( $this->confirm_params( 1 ) );

		$requests = extrachill_events_get_guest_digest_requests( $this->guest_id() );
		$this->assertSame( array( 'charleston', 'austin' ), array_keys( $requests ) );
		$this->assertNull( $requests['charleston']['confirmed_at'] );
		$this->assertIsInt( $requests['austin']['confirmed_at'] );
		$this->assertSame( 'austin', $this->local_scene( $this->guest_id() ) );
	}

	public function test_requests_are_bounded_dropping_the_oldest(): void {
		$seed = array();
		for ( $i = 0; $i < EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX; $i++ ) {
			$seed[ 'city-' . $i ] = array(
				'requested_at' => 1000 + $i,
				'confirmed_at' => null,
			);
		}
		$this->seed_requests( $this->guest(), $seed );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$requests = extrachill_events_get_guest_digest_requests( $this->guest_id() );
		$this->assertCount( EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_MAX, $requests );
		$this->assertArrayHasKey( 'charleston', $requests );
		$this->assertArrayNotHasKey( 'city-0', $requests );
		$this->assertArrayHasKey( 'city-1', $requests );
	}

	public function test_analytics_never_carries_the_city(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_confirm_guest_digest( $this->confirm_params() );

		$this->assertStringNotContainsString( 'charleston', (string) wp_json_encode( $this->digest_events() ) );
	}

	public function test_privacy_exporter_and_eraser_cover_the_requests(): void {
		$this->assertArrayHasKey( 'extrachill-events-guest-digest-requests', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'extrachill-events-guest-digest-requests', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );

		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$export = extrachill_events_export_guest_digest_requests( 'new@example.com' );
		$this->assertTrue( $export['done'] );
		$this->assertCount( 1, $export['data'] );
		$this->assertSame( 'charleston', $export['data'][0]['data'][0]['value'] );

		$erase = extrachill_events_erase_guest_digest_requests( 'new@example.com' );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertSame( array(), extrachill_events_get_guest_digest_requests( $this->guest_id() ) );
		$this->assertSame( array(), extrachill_events_export_guest_digest_requests( 'nobody@example.com' )['data'] );
	}

	public function test_pending_requests_are_counted_per_city_across_accounts(): void {
		$this->seed_requests(
			$this->guest(),
			array(
				'charleston' => array(
					'requested_at' => 100,
					'confirmed_at' => null,
				),
				'austin'     => array(
					'requested_at' => 100,
					'confirmed_at' => 200,
				),
				'Denver'     => array( 'requested_at' => 150 ),
			)
		);
		// An account with no role on the Events site still counts.
		$elsewhere = $this->guest( 'elsewhere@example.com' );
		remove_user_from_blog( $elsewhere, get_current_blog_id() );
		$this->seed_requests(
			$elsewhere,
			array(
				'charleston' => array( 'requested_at' => 300 ),
				'boise'      => array( 'confirmed_at' => 400 ),
			)
		);
		update_user_meta( $this->create_user(), 'unrelated_meta', 'x' );
		update_user_meta( $this->create_user(), EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, 'corrupt' );

		$this->assertSame(
			array(
				'charleston' => 2,
				'denver'     => 1,
			),
			extrachill_events_count_pending_guest_digest_requests()
		);
		$this->assertSame( array(), extrachill_events_tally_pending_guest_digest_requests( array() ) );
	}

	public function test_digest_subscriber_counts_use_scope_producer_and_window(): void {
		global $wpdb;
		$fans = array( $this->create_user(), $this->create_user(), $this->create_user() );
		foreach ( $fans as $index => $fan ) {
			$this->subscribe( $fan, 'charleston' );
			if ( $index < 2 ) {
				$this->subscribe( $fan, 'austin' );
			}
		}
		$this->subscribe( $fans[0], 'lofi-brewing', 'venue' );
		$table = extrachill_users_entity_subscriptions_table_name();
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_at = '2026-11-30 23:59:59'", $table ) );
		$wpdb->update(
			$table,
			array( 'created_at' => '2026-12-01 00:00:00' ),
			array(
				'user_id'     => $fans[2],
				'entity_slug' => 'charleston',
			)
		);

		$this->assertSame(
			array(
				'total' => array(
					'austin'     => 2,
					'charleston' => 3,
				),
				'new'   => array( 'charleston' => 1 ),
			),
			extrachill_events_digest_subscriber_counts( 'location', '2026-12-01 00:00:00' )
		);
		$this->assertSame( array( 'lofi-brewing' => 1 ), extrachill_events_digest_subscriber_counts( 'venue' )['total'] );

		// Malformed rows from the subscriptions plugin are dropped.
		$this->assertSame(
			array(
				'austin'     => 2,
				'charleston' => 3,
			),
			extrachill_events_normalize_slug_counts(
				array(
					'charleston' => 3,
					'austin'     => '2',
					''           => 5,
					'empty'      => 0,
				)
			)
		);

		// A reader error degrades to empty maps instead of failing the report.
		remove_filter( 'extrachill_users_entity_subscription_producer_authorized', 'extrachill_events_authorize_local_scene_digest_producer' );
		$this->assertSame(
			array(
				'total' => array(),
				'new'   => array(),
			),
			extrachill_events_digest_subscriber_counts( 'venue' )
		);
	}

	public function test_subscriber_summary_totals_confirmed_cities_and_pending(): void {
		foreach ( range( 1, 3 ) as $number ) {
			$fan = $this->create_user();
			$this->subscribe( $fan, 'charleston' );
			if ( $number < 3 ) {
				$this->subscribe( $fan, 'austin' );
			}
		}
		$this->seed_requests(
			$this->guest(),
			array(
				'charleston' => array( 'requested_at' => 100 ),
				'boise'      => array( 'requested_at' => 100 ),
			)
		);

		$this->assertSame(
			array(
				'total_subscribers'      => 5,
				'cities'                 => 2,
				'pending_guest_requests' => 2,
			),
			extrachill_events_local_scene_digest_subscriber_summary()
		);
	}

	public function test_get_confirm_page_loads_visitor_cookie_mint_without_subscribing(): void {
		$this->hook_analytics_view_tracker();
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params = $this->confirm_params();

		$page = extrachill_events_guest_digest_confirm_page( $params, false );

		$this->assertTrue( $page['page_assets'] );
		$this->assertStringContainsString( '<form method="post"', $page['action_html'] );
		$this->assertStringContainsString( 'name="token" value="' . $params['token'] . '"', $page['action_html'] );

		$html = extrachill_events_build_local_scene_digest_unsubscribe_page( $page['title'], $page['message'], $page['action_html'], extrachill_events_standalone_page_scripts_html() );
		$this->assertMatchesRegularExpression( '#<script[^>]* id="extrachill-view-tracking-js"[^>]*></script>\s*</body>#', $html );

		// GET alone (a link scanner) never subscribes or tracks anything.
		$this->assertSame( array(), $this->subscriptions( $this->guest_id() ) );
		$this->assertSame( array(), $this->digest_events() );
	}

	public function test_post_confirm_subscribes_and_skips_page_assets(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$page = extrachill_events_guest_digest_confirm_page( $this->confirm_params(), true );

		$this->assertSame( "You're in", $page['title'] );
		$this->assertFalse( $page['page_assets'] );
		$this->assertTrue( $this->is_subscribed( $this->guest_id(), 'charleston' ) );
		$this->assertCount( 1, $this->digest_events() );
	}

	public function test_invalid_confirm_link_gets_no_form_assets_or_subscription(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$params          = $this->confirm_params();
		$params['token'] = 'invalid';

		foreach ( array( false, true ) as $is_post ) {
			$page = extrachill_events_guest_digest_confirm_page( $params, $is_post );
			$this->assertSame( 'Confirmation link invalid', $page['title'] );
			$this->assertSame( '', $page['action_html'] );
			$this->assertFalse( $page['page_assets'] );
		}
		$this->assertSame( array(), $this->subscriptions( $this->guest_id() ) );
	}

	public function test_standalone_page_without_assets_prints_no_scripts(): void {
		$this->hook_analytics_view_tracker();

		$html = extrachill_events_build_local_scene_digest_unsubscribe_page( 'Unsubscribe?', 'Message', '<form></form>' );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringEndsWith( '</div></body></html>', $html );
		$this->assertFalse( wp_script_is( 'extrachill-view-tracking', 'enqueued' ) );
	}
	public function test_queue_success_is_recorded_on_the_request_entry(): void {
		$before = time();
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$entry = extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston'];
		$this->assertSame( 'queued', $entry['email_status'] );
		$this->assertSame( $this->queued_mail_ids(), array( $entry['email_action_id'] ) );
		$this->assertGreaterThanOrEqual( $before, $entry['email_queued_at'] );
		$this->assertNull( $entry['email_error'] );
		$this->assertNull( $entry['email_sent_at'] );
		$this->assertSame( 1, $entry['sends'] );
		$this->assertNull( $entry['reminded_at'] );
	}

	public function test_queue_failure_is_recorded_with_its_error_code(): void {
		$this->answer_mail_queue( new WP_Error( 'ability_invalid_input', 'Rejected.' ) );

		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result, 'A failed queue still answers opaquely.' );
		$entry = extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston'];
		$this->assertSame( 'failed', $entry['email_status'] );
		$this->assertSame( 'ability_invalid_input', $entry['email_error'] );
		$this->assertNull( $entry['email_action_id'] );
		$this->assertNull( $entry['sends'] );
		$this->assertFalse( get_transient( extrachill_events_guest_digest_resend_key( $this->guest_id(), 'charleston' ) ), 'A failed send is not throttled.' );
	}

	public function test_result_listener_flips_the_entry_to_sent(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$action_ids = $this->queued_mail_ids();
		$before     = time();

		$this->assertCount( 1, $this->deliver_queued_mail() );

		$entry = extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston'];
		$this->assertSame( 'sent', $entry['email_status'] );
		$this->assertGreaterThanOrEqual( $before, $entry['email_sent_at'] );
		$this->assertSame( $action_ids, array( $entry['email_action_id'] ) );
		$this->assertSame( 1, $entry['sends'] );
	}

	public function test_result_listener_flips_the_entry_to_failed(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		do_action(
			'datamachine_queued_email_result',
			'failed',
			array(
				'purpose' => 'guest_digest_confirm',
				'user_id' => $this->guest_id(),
				'slug'    => 'charleston',
			),
			array( 'error' => 'smtp_rejected' )
		);

		$entry = extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston'];
		$this->assertSame( 'failed', $entry['email_status'] );
		$this->assertSame( 'smtp_rejected', $entry['email_error'] );
		$this->assertNull( $entry['email_sent_at'] );
	}

	public function test_result_listener_ignores_foreign_unknown_and_stale_results(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		$user_id = $this->guest_id();
		$before  = get_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, true );

		$ours = array(
			'purpose' => 'guest_digest_confirm',
			'user_id' => $user_id,
			'slug'    => 'charleston',
		);
		do_action( 'datamachine_queued_email_result', 'sent', array_merge( $ours, array( 'purpose' => 'rsvp_pass' ) ), array() );
		do_action( 'datamachine_queued_email_result', 'sent', array(), array() );
		do_action( 'datamachine_queued_email_result', 'retrying', $ours, array() );
		do_action( 'datamachine_queued_email_result', 'sent', array_merge( $ours, array( 'slug' => 'austin' ) ), array() );
		do_action( 'datamachine_queued_email_result', 'sent', array_merge( $ours, array( 'user_id' => $this->create_user() ) ), array() );
		do_action( 'datamachine_queued_email_result', 'failed', $ours, array( 'action_id' => $before['charleston']['email_action_id'] + 1 ) );

		$this->assertSame( $before, get_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, true ) );
		$this->assertSame( 'queued', extrachill_events_get_guest_digest_requests( $user_id )['charleston']['email_status'] );
	}

	public function test_confirm_email_uses_the_minimal_template_with_a_preheader(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$this->assertSame( 'extrachill/minimal', $this->queued_args[0]['template'] );
		$mail = $this->deliver_queued_mail()[0];
		$this->assertStringContainsString( "Tap Confirm to start getting this week's shows in Charleston.", html_entity_decode( $mail['message'], ENT_QUOTES ) );
		$this->assertSame( "Confirm to get this week's shows in Charleston", $mail['subject'] );
	}

	public function test_venue_confirm_email_is_minimal_and_uncorrelated(): void {
		$this->create_venue( 'Lofi Brewing' );

		extrachill_events_guest_subscribe_local_scene_digest( 'lofi-brewing', 'new@example.com', array(), 'venue' );

		$this->assertSame( 'extrachill/minimal', $this->queued_args[0]['template'] );
		$this->assertArrayNotHasKey( 'correlation', $this->queued_args[0] );
		$this->assertStringContainsString( 'Tap Confirm to get show updates from Lofi Brewing.', $this->deliver_queued_mail()[0]['message'] );
	}

	public function test_typo_domain_signup_is_accepted_as_typed(): void {
		$result = extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'name@yahoo.con' );

		$this->assertSame( array( 'status' => 'check_inbox' ), $result );
		$this->assertInstanceOf( WP_User::class, get_user_by( 'email', 'name@yahoo.con' ) );
		$this->assertSame( array( 'name@yahoo.con' ), (array) $this->deliver_queued_mail()[0]['to'] );
	}

	public function test_legacy_entries_without_delivery_fields_still_normalize(): void {
		$user_id = $this->guest();
		$this->seed_requests(
			$user_id,
			array(
				'charleston' => array(
					'requested_at' => '1000',
					'confirmed_at' => null,
				),
				'austin'     => array(
					'requested_at' => 2000,
					'confirmed_at' => 2070,
					'email_status' => 'bogus',
				),
			)
		);

		$requests = extrachill_events_get_guest_digest_requests( $user_id );

		$this->assertSame( $this->legacy_entry( 1000 ), $requests['charleston'] );
		$this->assertSame( $this->legacy_entry( 2000, 2070 ), $requests['austin'] );

		// Confirming a legacy row keeps its shape and adds only confirmed_at.
		$this->add_city( 'austin' );
		extrachill_events_mark_guest_digest_request_confirmed( $user_id, 'charleston' );
		$entry = extrachill_events_get_guest_digest_requests( $user_id )['charleston'];
		$this->assertSame( 1000, $entry['requested_at'] );
		$this->assertIsInt( $entry['confirmed_at'] );
		$this->assertNull( $entry['email_status'] );
	}

	public function test_reminder_sweep_picks_the_most_recent_due_request_and_stamps_the_account(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		foreach ( array( 'austin', 'denver', 'boston', 'toronto' ) as $slug ) {
			$this->add_city( $slug );
		}
		$this->seed_requests(
			$user_id,
			array(
				'boston'     => array( 'requested_at' => $now - 5 * DAY_IN_SECONDS ),
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
				'austin'     => array( 'requested_at' => $now - HOUR_IN_SECONDS ),
				'denver'     => array( 'requested_at' => $now - 40 * DAY_IN_SECONDS ),
				'toronto'    => array( 'requested_at' => null ),
			)
		);

		$this->assertSame(
			array(
				'reminded' => 1,
				'skipped'  => 0,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);

		$this->assertCount( 1, $this->queued_args );
		$this->assertSame( 'extrachill/minimal', $this->queued_args[0]['template'] );
		$this->assertSame( 'charleston', $this->queued_args[0]['correlation']['slug'] );

		$this->assertSame( $now, $this->account_reminded_at( $user_id ) );
		$requests = extrachill_events_get_guest_digest_requests( $user_id );
		$this->assertSame( $now, $requests['charleston']['reminded_at'] );
		$this->assertSame( 'queued', $requests['charleston']['email_status'] );
		$this->assertSame( 1, $requests['charleston']['sends'] );
		foreach ( array( 'boston', 'austin', 'denver', 'toronto' ) as $slug ) {
			$this->assertNull( $requests[ $slug ]['reminded_at'], $slug );
		}

		$mail = $this->deliver_queued_mail();
		$this->assertCount( 1, $mail );
		$this->assertSame( array( 'new@example.com' ), (array) $mail[0]['to'] );
		$this->assertSame( "Still want this week's shows in Charleston?", $mail[0]['subject'] );
		$this->assertStringStartsWith( add_query_arg( 'ec_digest_confirm', 1, get_term_link( $this->city ) ), $this->confirm_url() );

		// The reminded link confirms like the original.
		$this->assertTrue( extrachill_events_confirm_guest_digest( $this->confirm_params() )['subscribed'] );
	}

	public function test_multi_city_user_gets_exactly_one_reminder_across_sweeps(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		$this->add_city( 'austin' );
		$this->add_city( 'denver' );
		$this->seed_requests(
			$user_id,
			array(
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
				'austin'     => array( 'requested_at' => $now - 3 * DAY_IN_SECONDS ),
				'denver'     => array( 'requested_at' => $now - 4 * DAY_IN_SECONDS ),
			)
		);

		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now )['reminded'] );
		foreach ( array( 1, 2, 7 ) as $days_later ) {
			$this->assertSame(
				array(
					'reminded' => 0,
					'skipped'  => 0,
				),
				extrachill_events_run_guest_digest_reminder_sweep( $now + $days_later * DAY_IN_SECONDS )
			);
		}

		$this->assertCount( 1, $this->deliver_queued_mail() );
		$requests = extrachill_events_get_guest_digest_requests( $user_id );
		$this->assertNull( $requests['austin']['reminded_at'] );
		$this->assertNull( $requests['denver']['reminded_at'] );
	}

	public function test_account_reminded_at_blocks_reminders_even_after_a_new_request(): void {
		$user_id = $this->guest();
		update_user_meta( $user_id, '_ec_local_scene_digest_reminded_at', 1700000000 );
		$this->seed_requests( $user_id, array( 'charleston' => array( 'requested_at' => time() - 2 * DAY_IN_SECONDS ) ) );

		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep()['reminded'] );
		$this->assertSame( array(), $this->deliver_queued_mail() );

		// A later request for another city gets its normal confirm email, never a reminder.
		$this->add_city( 'austin' );
		extrachill_events_guest_subscribe_local_scene_digest( 'austin', 'new@example.com' );
		$this->assertCount( 1, $this->deliver_queued_mail() );
		$this->assertSame( "Confirm to get this week's shows in Austin", $this->sent_mail[0]['subject'] );

		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep( time() + 2 * DAY_IN_SECONDS )['reminded'] );
		$this->assertCount( 1, $this->deliver_queued_mail() );
		$this->assertSame( 1700000000, $this->account_reminded_at( $user_id ) );
	}

	public function test_legacy_per_city_reminder_stamp_also_blocks_the_account(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		$this->add_city( 'athens' );
		$this->seed_requests(
			$user_id,
			array(
				'athens'     => array(
					'requested_at' => $now - 3 * DAY_IN_SECONDS,
					'reminded_at'  => $now - DAY_IN_SECONDS,
				),
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
			)
		);

		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep( $now )['reminded'] );
		$this->assertSame( array(), $this->deliver_queued_mail() );
	}

	public function test_user_confirmed_in_one_city_gets_no_reminder_for_the_others(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		$this->add_city( 'dallas' );
		$this->seed_requests(
			$user_id,
			array(
				'dallas'     => array(
					'requested_at' => $now - 3 * DAY_IN_SECONDS,
					'confirmed_at' => $now - 3 * DAY_IN_SECONDS + 30,
				),
				'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ),
			)
		);
		// Unsubscribed since, so only the confirmation itself blocks.
		$this->assertSame( array(), $this->subscriptions( $this->guest_id() ) );

		$this->assertSame(
			array(
				'reminded' => 0,
				'skipped'  => 1,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);
		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertNull( $this->account_reminded_at( $user_id ) );
	}

	public function test_ses_outcomes_match_and_keep_suppression(): void {
		$email   = 'ses-digest@example.com';
		$user_id = self::factory()->user->create( array( 'user_email' => $email ) );
		$sent    = time();
		update_user_meta( $user_id, EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META, array(
			'charleston' => array(
				'email_status'      => 'sent',
				'email_sent_at'     => $sent,
				'email_message_tag' => str_repeat( 'a', 32 ),
			),
		) );
		$outcome = array(
			'outcome'          => 'bounced',
			'bounce_type'      => 'Transient',
			'recipient_hashes' => array( extrachill_analytics_email_recipient_hash( $email ) ),
			'message_id'       => str_repeat( 'b', 32 ),
			'outcome_at'       => gmdate( 'c', $sent + 60 ),
		);
		do_action( 'extrachill_analytics_email_outcome', $outcome, array( $user_id ) );
		$this->assertNull( extrachill_events_get_guest_digest_requests( $user_id )['charleston']['email_outcome'] );
		$outcome['message_id'] = str_repeat( 'a', 32 );
		do_action( 'extrachill_analytics_email_outcome', $outcome, array( $user_id ) );
		$requests = extrachill_events_get_guest_digest_requests( $user_id );
		$this->assertSame( 'bounced', $requests['charleston']['email_outcome'] );
		$this->assertNull( extrachill_events_guest_digest_reminder_blocked( $user_id, $email, $requests ) );
		$outcome['bounce_type'] = 'Permanent';
		do_action( 'extrachill_analytics_email_outcome', $outcome, array( $user_id ) );
		$outcome['outcome'] = 'delivered';
		do_action( 'extrachill_analytics_email_outcome', $outcome, array( $user_id ) );
		$requests = extrachill_events_get_guest_digest_requests( $user_id );
		$this->assertSame( 'sent', $requests['charleston']['email_status'] );
		$this->assertTrue( $requests['charleston']['email_permanent_bounce'] );
		$this->assertSame( 'suppressed', extrachill_events_guest_digest_reminder_blocked( $user_id, $email, $requests ) );
		$outcome['outcome'] = 'complained';
		do_action( 'extrachill_analytics_email_outcome', $outcome, array( $user_id ) );
		$requests = extrachill_events_get_guest_digest_requests( $user_id );
		$this->assertSame( 'complained', $requests['charleston']['email_outcome'] );
		$this->assertSame( 'suppressed', extrachill_events_guest_digest_reminder_blocked( $user_id, $email, $requests ) );
	}

	public function test_two_cities_get_exact_outcomes_before_and_after_the_worker_result(): void {
		global $wpdb;
		$this->add_city( 'austin' );
		update_site_option( 'extrachill_ses_configuration_set', 'digest-test' );
		$count = 0;
		$after = array();
		add_filter( 'wp_mail', 'extrachill_analytics_ses_mail_headers', 100 );
		add_filter(
			'pre_wp_mail',
			function ( $sent, array $mail ) use ( &$count, &$after, $wpdb ): bool {
				// Simulate the SMTP success callback, which Core skips on pre_wp_mail.
				do_action( 'wp_mail_succeeded', $mail );
				$outcome = array(
					'outcome'          => 'delivered',
					'outcome_at'       => gmdate( 'c' ),
					'message_id'       => extrachill_analytics_ses_sent_id( $mail ),
					'recipient_hashes' => array( extrachill_analytics_email_recipient_hash( 'new@example.com' ) ),
				);
				$this->assertNotSame( '', $outcome['message_id'] );
				if ( 0 === $count++ ) {
					$wpdb->insert( extrachill_analytics_events_table(), array(
						'event_type' => EC_ANALYTICS_EVENT_EMAIL_OUTCOME,
						'event_data' => wp_json_encode( $outcome ),
						'created_at' => gmdate( 'Y-m-d H:i:s' ),
					) );
					do_action( 'extrachill_analytics_email_outcome', $outcome, array( $this->guest_id() ) );
					$this->assertNull( extrachill_events_get_guest_digest_requests( $this->guest_id() )['charleston']['email_outcome'] );
				} else {
					$after = $outcome;
				}
				return true;
			},
			20,
			2
		);
		add_action( 'wp_mail_succeeded', 'extrachill_analytics_log_email_sent' );
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );
		extrachill_events_guest_subscribe_local_scene_digest( 'austin', 'new@example.com' );
		$this->assertCount( 2, $this->deliver_queued_mail() );
		$user_id = $this->guest_id();
		$entries = extrachill_events_get_guest_digest_requests( $user_id );
		$this->assertSame( 'delivered', $entries['charleston']['email_outcome'] );
		$this->assertNull( $entries['austin']['email_outcome'] );
		$this->assertSame( $after['message_id'], $entries['austin']['email_message_tag'] );
		$this->assertNotSame( $entries['charleston']['email_message_tag'], $entries['austin']['email_message_tag'] );
		$this->assertLessThan( 30, abs( $entries['charleston']['email_sent_at'] - $entries['austin']['email_sent_at'] ) );
		do_action( 'extrachill_analytics_email_outcome', $after, array( $user_id ) );
		$this->assertSame( 'delivered', extrachill_events_get_guest_digest_requests( $user_id )['austin']['email_outcome'] );
	}

	public function test_ses_delivery_cannot_overwrite_a_complaint_committed_during_its_write(): void {
		$user_id = $this->guest();
		$tag     = str_repeat( 'a', 32 );
		$this->seed_requests( $user_id, array( 'charleston' => array( 'email_message_tag' => $tag ) ) );
		$outcome = array(
			'outcome'          => 'delivered',
			'outcome_at'       => gmdate( 'c' ),
			'message_id'       => $tag,
			'recipient_hashes' => array( extrachill_analytics_email_recipient_hash( 'new@example.com' ) ),
		);
		$inject  = static function ( $pre, $id, $key ) use ( &$inject, $user_id, $outcome ) {
			if ( $user_id === $id && EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META === $key ) {
				remove_filter( 'update_user_metadata', $inject, 10 );
				do_action( 'extrachill_analytics_email_outcome', array_replace( $outcome, array( 'outcome' => 'complained' ) ), array( $user_id ) );
			}
			return $pre;
		};
		add_filter( 'update_user_metadata', $inject, 10, 3 );
		do_action( 'extrachill_analytics_email_outcome', $outcome, array( $user_id ) );
		remove_filter( 'update_user_metadata', $inject, 10 );
		$this->assertSame( 'complained', extrachill_events_get_guest_digest_requests( $user_id )['charleston']['email_outcome'] );
	}

	public function test_ses_resend_resets_soft_outcomes_and_rejects_an_unrelated_receipt(): void {
		$user_id = $this->guest();
		$token   = extrachill_sign( 'events.guest_digest_confirm', array( 'user_id' => $user_id ), 60 );
		$hash    = extrachill_analytics_email_recipient_hash( 'new@example.com' );
		$tag     = str_repeat( 'c', 32 );
		foreach ( array( 'delivered', 'bounced', 'permanent', 'complained' ) as $kind ) {
			$this->seed_requests( $user_id, array(
				'charleston' => array(
					'email_status'           => 'queued',
					'email_message_tag'      => str_repeat( 'a', 32 ),
					'email_outcome'          => 'permanent' === $kind ? 'bounced' : $kind,
					'email_outcome_at'       => time(),
					'email_permanent_bounce' => 'permanent' === $kind ? true : null,
				),
			) );
			extrachill_analytics_ses_send_receipt( array(
				'message_tag'      => $tag,
				'recipient_hashes' => array( $hash ),
				'message'          => 'https://example.com/?ec_digest_confirm=1&#038;token=' . $token,
			) );
			do_action( 'datamachine_queued_email_result', 'sent', array(
				'purpose'            => 'guest_digest_confirm',
				'user_id'            => $user_id,
				'slug'               => 'charleston',
				'confirm_token_hash' => hash( 'sha256', $token ),
			) );
			$entry = extrachill_events_get_guest_digest_requests( $user_id )['charleston'];
			$this->assertSame( $tag, $entry['email_message_tag'] );
			$this->assertSame( array(
				'permanent'  => 'bounced',
				'complained' => 'complained',
			)[ $kind ] ?? null, $entry['email_outcome'] );
		}

		extrachill_events_record_guest_digest_queue_result( $user_id, 'charleston', array(
			'success'   => true,
			'action_id' => 51,
		) );
		extrachill_analytics_ses_send_receipt( array(
			'message_tag'      => str_repeat( 'd', 32 ),
			'recipient_hashes' => array( $hash ),
			'message'          => '<p>An unrelated message to the same account.</p>',
		) );
		do_action( 'datamachine_queued_email_result', 'sent', array(
			'purpose'            => 'guest_digest_confirm',
			'user_id'            => $user_id,
			'slug'               => 'charleston',
			'confirm_token_hash' => hash( 'sha256', $token ),
		), array( 'action_id' => 51 ) );
		$entry = extrachill_events_get_guest_digest_requests( $user_id )['charleston'];
		$this->assertSame( 'sent', $entry['email_status'] );
		$this->assertNull( $entry['email_message_tag'] );
		$this->assertSame( 'complained', $entry['email_outcome'] );
		$this->assertSame( array(), extrachill_analytics_ses_send_receipt() );
	}

	public function test_failed_send_blocks_the_reminder(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		$this->add_city( 'austin' );
		$this->seed_requests(
			$user_id,
			array(
				'austin'     => array(
					'requested_at' => $now - 3 * DAY_IN_SECONDS,
					'email_status' => 'failed',
					'email_error'  => 'smtp_rejected',
				),
				'charleston' => array(
					'requested_at' => $now - 2 * DAY_IN_SECONDS,
					'email_status' => 'sent',
				),
			)
		);

		$this->assertSame(
			array(
				'reminded' => 0,
				'skipped'  => 1,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);
		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertNull( $this->account_reminded_at( $user_id ) );
	}

	public function test_reminder_body_carries_the_ignore_line(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		$this->seed_requests( $user_id, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );

		extrachill_events_run_guest_digest_reminder_sweep( $now );

		$body = $this->deliver_queued_mail()[0]['message'];
		$this->assertStringContainsString( esc_html( "Ignore this and we won't email you again." ), $body );

		// The first confirm email keeps its own copy.
		$first = extrachill_events_render_guest_digest_email_body( $this->city, 'https://events.example/confirm' );
		$this->assertStringNotContainsString( esc_html( "we won't email you again" ), $first );
	}

	public function test_reminder_sweep_respects_the_filterable_max_age(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		$this->add_city( 'denver' );
		$this->seed_requests( $user_id, array( 'denver' => array( 'requested_at' => $now - 40 * DAY_IN_SECONDS ) ) );

		extrachill_events_run_guest_digest_reminder_sweep( $now );
		$this->assertSame( array(), $this->deliver_queued_mail(), 'Default max age is 30 days.' );

		add_filter( 'extrachill_events_guest_digest_reminder_max_age', static fn() => 50 * DAY_IN_SECONDS );
		extrachill_events_run_guest_digest_reminder_sweep( $now );
		$this->assertCount( 1, $this->deliver_queued_mail() );
		$this->assertSame( "Still want this week's shows in Denver?", $this->sent_mail[0]['subject'] );
	}

	public function test_reminder_sweep_skips_typo_domains_and_accounts_subscribed_to_any_city(): void {
		$now     = 1800000000;
		$user_id = $this->guest();
		$typo_id = $this->guest( 'x@yahoo.con' );
		$this->seed_requests( $typo_id, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		$this->seed_requests( $user_id, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		// Subscribed to a city it never requested as a guest.
		$this->subscribe( $user_id, 'austin' );

		$this->assertSame(
			array(
				'reminded' => 0,
				'skipped'  => 2,
			),
			extrachill_events_run_guest_digest_reminder_sweep( $now )
		);
		$this->assertSame( array(), $this->deliver_queued_mail() );
		$this->assertNull( extrachill_events_get_guest_digest_requests( $typo_id )['charleston']['reminded_at'] );
		$this->assertNull( extrachill_events_get_guest_digest_requests( $user_id )['charleston']['reminded_at'] );
		$this->assertNull( $this->account_reminded_at( $user_id ) );
		$this->assertNull( $this->account_reminded_at( $typo_id ) );
	}

	/** The subscription listing refuses an account that no longer exists; its rows are then read city by city. */
	public function test_subscription_check_falls_back_to_every_requested_city(): void {
		global $wpdb;
		$user_id = $this->guest();
		$this->subscribe( $user_id, 'austin' );
		$wpdb->delete( $wpdb->users, array( 'ID' => $user_id ) );
		clean_user_cache( $user_id );
		$this->assertWPError( extrachill_users_list_entity_subscriptions( $user_id ) );

		$requests = array(
			'charleston' => array(),
			'austin'     => array(),
		);
		$this->assertTrue( extrachill_events_guest_digest_subscribed_to_any_city( $user_id, $requests ) );
		unset( $requests['austin'] );
		$this->assertFalse( extrachill_events_guest_digest_subscribed_to_any_city( $user_id, $requests ) );
	}

	public function test_reminder_sweep_is_bounded_per_run(): void {
		$now      = 1800000000;
		$user_id  = $this->guest();
		$other_id = $this->guest( 'other@example.com' );
		$this->seed_requests( $user_id, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		$this->seed_requests( $other_id, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );

		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now, 1 )['reminded'] );
		$this->assertCount( 1, $this->deliver_queued_mail() );
		$this->assertSame( 1, extrachill_events_run_guest_digest_reminder_sweep( $now, 1 )['reminded'] );
		$this->assertCount( 2, $this->deliver_queued_mail() );
		$this->assertSame( 0, extrachill_events_run_guest_digest_reminder_sweep( $now, 1 )['reminded'] );
		$this->assertSame( array( 'new@example.com', 'other@example.com' ), array_merge( ...array_map( static fn( array $mail ): array => (array) $mail['to'], $this->sent_mail ) ) );
	}

	public function test_privacy_exporter_and_eraser_cover_the_account_reminder_stamp(): void {
		$user_id = $this->guest();
		$now     = 1800000000;
		$this->seed_requests( $user_id, array( 'charleston' => array( 'requested_at' => $now - 2 * DAY_IN_SECONDS ) ) );
		extrachill_events_run_guest_digest_reminder_sweep( $now );

		$items = array_column( extrachill_events_export_guest_digest_requests( 'new@example.com' )['data'], 'data', 'item_id' );
		$this->assertSame( gmdate( 'c', $now ), $items['guest-digest-reminder'][0]['value'] );

		$this->assertTrue( extrachill_events_erase_guest_digest_requests( 'new@example.com' )['items_removed'] );
		$this->assertNull( $this->account_reminded_at( $user_id ) );
		$this->assertSame( array(), extrachill_events_export_guest_digest_requests( 'new@example.com' )['data'] );
	}

	public function test_operator_listing_masks_emails_and_filters_by_status(): void {
		$user_id = $this->guest();
		remove_user_from_blog( $user_id, get_current_blog_id() );
		$this->seed_requests(
			$user_id,
			array(
				'charleston' => array(
					'requested_at' => 1000,
					'email_status' => 'sent',
				),
				'austin'     => array(
					'requested_at' => 2000,
					'confirmed_at' => 2030,
				),
			)
		);

		$rows = extrachill_events_list_guest_digest_requests();
		$this->assertSame( array( 'austin', 'charleston' ), array_column( $rows, 'slug' ) );
		$this->assertSame( 'n***@example.com', $rows[0]['email'] );
		$this->assertStringNotContainsString( 'new@example.com', (string) wp_json_encode( $rows ) );
		$this->assertSame( 'confirmed', $rows[0]['status'] );
		$this->assertSame( 'sent', $rows[1]['email_status'] );
		$this->assertArrayHasKey( 'reminded_at', $rows[1] );

		$this->assertSame( array( 'charleston' ), array_column( extrachill_events_list_guest_digest_requests( 'pending' ), 'slug' ) );
		$this->assertSame( array( 'austin' ), array_column( extrachill_events_list_guest_digest_requests( 'confirmed' ), 'slug' ) );
	}

	public function test_privacy_exporter_includes_delivery_fields(): void {
		extrachill_events_guest_subscribe_local_scene_digest( 'charleston', 'new@example.com' );

		$fields = array_column( extrachill_events_export_guest_digest_requests( 'new@example.com' )['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'queued', $fields['Confirmation email status'] );
		$this->assertSame( (string) $this->queued_mail_ids()[0], $fields['Confirmation email reference'] );
		$this->assertSame( '1', $fields['Confirmation emails queued'] );
		$this->assertSame( '', $fields['Reminder sent'] );
		$this->assertSame( '', $fields['Confirmation email sent'] );
		$this->assertSame( '', $fields['Confirmation email message tag'] );
		$this->assertArrayHasKey( 'Confirmation email queued', $fields );
		$this->assertArrayHasKey( 'Confirmation email error', $fields );
	}
}

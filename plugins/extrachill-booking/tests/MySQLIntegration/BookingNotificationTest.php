<?php
/**
 * Booking notification outbox delivering to the real network notification table.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Tests inspect and age disposable rows directly.

use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingNotificationService;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueMembershipRepository;

require_once __DIR__ . '/BookingStateTestCase.php';

/**
 * Covers recovery, authorization, and structured receipt reconciliation.
 *
 * @group host-sibling-plugins-gap
 */
final class BookingNotificationTest extends BookingStateTestCase {
	private const DELIVERY = '/^INSERT IGNORE INTO \S*ec_notifications /';

	private BookingNotificationService $service;
	private BookingActivityRepository $activity;
	private int $bot_id;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->assertTrue( extrachill_users_install_notifications_table() );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', extrachill_users_notifications_table_name() ) );
		$this->bot_id = self::factory()->user->create();
		add_filter( 'extrachill_network_bot_user_id', fn(): int => $this->bot_id );
		$this->service  = new BookingNotificationService();
		$this->activity = new BookingActivityRepository();
	}

	/** Source recovery creates an idempotent outbox request after emit failure. */
	public function test_recovery_creates_missing_request_once(): void {
		$booking = $this->private_booking();
		$ignored = $this->source(
			$booking,
			'status_changed',
			array(
				'from_status' => 'submitted',
				'to_status'   => 'under_review',
			)
		);
		$source  = $this->source( $booking );

		$this->assertSame(
			array(
				'recovered' => 1,
				'completed' => 1,
			),
			$this->service->reconcile_pending()
		);
		$this->assertSame(
			array(
				'recovered' => 0,
				'completed' => 0,
			),
			$this->service->reconcile_pending()
		);
		$this->assertSame( array( (string) $source['id'] ), array_column( $this->activity_rows( 'notification_requested' ), 'external_id' ) );
		$this->assertSame( array( (string) $ignored['id'] ), array_column( $this->activity_rows( 'notification_source_ignored' ), 'external_id' ) );
		$this->assertCount( 1, $this->notifications() );
	}

	/** Crash recovery recognizes every landed artist follow-through source. */
	public function test_recovery_recognizes_artist_follow_through_sources(): void {
		$booking = $this->private_booking();
		$sources = array(
			BookingNotificationService::TYPE_ARTIST_CORRECTION_REQUESTED   => $this->source( $booking, 'artist_correction_requested', array( 'expected_version' => 1 ) ),
			BookingNotificationService::TYPE_ARTIST_CANCELLATION_REQUESTED => $this->source( $booking, 'artist_cancellation_requested', array( 'expected_version' => 1 ) ),
			BookingNotificationService::TYPE_ARTIST_WITHDREW               => $this->withdrawal( $booking ),
		);
		$this->assertSame( 3, $this->service->reconcile_pending()['recovered'] );
		foreach ( $sources as $type => $source ) {
			$request = $this->activity->find_by_external_id( $booking['id'], 'notification_requested', (string) $source['id'] );
			$this->assertSame( $type, $request['payload']['data']['notification_type'] );
		}
		$this->assertSame( array_keys( $sources ), array_column( $this->notifications(), 'type' ) );
	}

	/** Production reconciliation stores one complete notification through Users. */
	public function test_production_users_receipt_payload_is_idempotent_and_complete(): void {
		$booking = $this->private_booking();
		$source  = $this->source( $booking );
		$request = $this->service->request( BookingNotificationService::TYPE_INQUIRY_SUBMITTED, $source['id'] );
		$result  = $this->service->reconcile( $request['id'] );
		$this->assertNotWPError( $result );
		$this->assertSame( 'notification_delivered', $result['kind'] );

		$stored = $this->notifications();
		$this->assertCount( 1, $stored );
		$this->assertSame( (string) $this->actor_id, $stored[0]['user_id'] );
		$this->assertSame( (string) $this->bot_id, $stored[0]['actor_id'], 'Anonymous sources are attributed to the network bot.' );
		$this->assertSame( (string) $booking['id'], $stored[0]['item_id'] );
		$this->assertSame( 'extrachill-events-booking', $stored[0]['producer'] );
		$this->assertSame( 'notification-request:booking_inquiry_submitted:' . $source['id'], $stored[0]['idempotency_key'] );
		$this->assertSame( ec_events_get_booking_console_url( $this->venue_id, $booking['id'] ), $stored[0]['link'] );
		$this->assertStringContainsString( 'booking_id=' . $booking['id'], $stored[0]['link'] );
		$this->assertSame( '1', $stored[0]['producer_owns_email'] );

		$this->assertSame( $result['id'], $this->service->reconcile( $request['id'] )['id'] );
		$this->assertSame( $stored, $this->notifications() );
	}

	/** Only the producer-emailed inquiry type leaves the generic digest sweep. */
	public function test_only_inquiry_submitted_claims_producer_owned_email(): void {
		$booking = $this->private_booking();
		$types   = array(
			BookingNotificationService::TYPE_INQUIRY_SUBMITTED => $this->source( $booking ),
			BookingNotificationService::TYPE_HOLD_EXPIRED      => $this->source( $booking, 'hold_expired' ),
			BookingNotificationService::TYPE_ARTIST_WITHDREW   => $this->withdrawal( $booking ),
		);
		foreach ( $types as $type => $source ) {
			$this->assertSame( 'notification_delivered', $this->service->reconcile( $this->service->request( $type, $source['id'] )['id'] )['kind'] );
		}
		$this->assertSame(
			array(
				BookingNotificationService::TYPE_INQUIRY_SUBMITTED => '1',
				BookingNotificationService::TYPE_HOLD_EXPIRED      => '0',
				BookingNotificationService::TYPE_ARTIST_WITHDREW   => '0',
			),
			array_column( $this->notifications(), 'producer_owns_email', 'type' )
		);
	}

	/** Partial and zero delivery receipts remain retryable until every user resolves. */
	public function test_partial_and_zero_receipts_retry_safely_to_completion(): void {
		$second = $this->member( true );
		$this->member( false, TeamAuthorization::STATUS_INVITED );
		$this->member( true, TeamAuthorization::STATUS_ACTIVE, self::factory()->term->create( array( 'taxonomy' => 'venue' ) ) );
		$request = $this->inquiry_request();

		$this->fail_query( self::DELIVERY, 2 );
		$zero = $this->service->reconcile( $request['id'] );
		$this->assertSame( 'notification_delivery_attempted', $zero['kind'] );
		$this->assertSame( 2, $zero['payload']['data']['failed_count'] );
		$this->assertSame( array(), $this->notifications() );

		$this->make_retry_due( $request['id'] );
		$this->fail_query( '/^INSERT IGNORE INTO \S*ec_notifications .* VALUES \(' . $second . ', /', 1 );
		$partial = $this->service->reconcile( $request['id'] );
		$this->assertSame( 'notification_delivery_attempted', $partial['kind'] );
		$this->assertSame( array( 1, 0, 1 ), $this->receipt_counts( $partial ) );
		$this->assertSame( array( (string) $this->actor_id ), array_column( $this->notifications(), 'user_id' ) );

		$this->make_retry_due( $request['id'] );
		$complete = $this->service->reconcile( $request['id'] );
		$this->assertSame( 'notification_delivered', $complete['kind'] );
		$this->assertSame( array( 1, 1, 0 ), $this->receipt_counts( $complete ), 'The first recipient must replay as existing.' );
		$stored = $this->notifications();
		$this->assertSame( array( (string) $this->actor_id, (string) $second ), array_column( $stored, 'user_id' ) );
		$this->assertStringStartsWith( 'notification-request:', $stored[1]['idempotency_key'] );
		$this->assertStringNotContainsString( 'Private', wp_json_encode( $stored ) );

		$this->assertSame( $complete['id'], $this->service->reconcile( $request['id'] )['id'] );
		$this->assertSame( 6, $this->sent( self::DELIVERY ), 'Three passes over two recipients; the replay must not deliver.' );
	}

	/** Every operational event selects active owners instead of other members. */
	public function test_recipient_policy_targets_active_owners(): void {
		$this->member( false );
		$this->member( false );
		$booking = $this->private_booking();
		$types   = array(
			BookingNotificationService::TYPE_INQUIRY_SUBMITTED    => $this->source( $booking ),
			BookingNotificationService::TYPE_INFORMATION_RECEIVED => $this->information( $booking ),
			BookingNotificationService::TYPE_HOLD_EXPIRED         => $this->source( $booking, 'hold_expired' ),
		);
		foreach ( $types as $type => $source ) {
			$this->assertSame( 'notification_delivered', $this->service->reconcile( $this->service->request( $type, $source['id'] )['id'] )['kind'] );
		}
		$this->assertSame( array_fill_keys( array_keys( $types ), (string) $this->actor_id ), array_column( $this->notifications(), 'user_id', 'type' ) );
		$this->assertCount( 3, $this->notifications() );
	}

	/** Permanent dependency failures become terminal so later requests can advance. */
	public function test_permanent_failure_is_poisoned_after_bounded_attempts(): void {
		$request = $this->inquiry_request();
		$this->set_venue_access( false );
		for ( $attempt = 0; $attempt < BookingNotificationService::MAX_ATTEMPTS; ++$attempt ) {
			$this->assertNull( $this->activity->notification_terminal( $request['id'] ) );
			$this->assertNotWPError( $this->service->reconcile_pending() );
			$this->make_retry_due( $request['id'] );
		}
		$terminal = $this->activity->notification_terminal( $request['id'] );
		$this->assertSame( 'notification_suppressed', $terminal['kind'] );
		$this->assertSame( 'delivery_poisoned', $terminal['payload']['data']['reason'] );
		$this->assertSame( 'booking_notification_destination_forbidden', $terminal['payload']['data']['error_code'] );
		$this->assertSame( BookingNotificationService::MAX_ATTEMPTS, $terminal['payload']['data']['attempt'] );
		$this->assertSame( array(), $this->notifications() );
	}

	/** A deferred poison request does not block a newer valid notification. */
	public function test_deferred_poison_request_does_not_starve_newer_work(): void {
		$booking = $this->private_booking();
		$old     = $this->service->request( BookingNotificationService::TYPE_INQUIRY_SUBMITTED, $this->source( $booking )['id'] );
		$this->set_venue_access( false );
		$this->service->reconcile_pending();
		$this->assertSame( 1, $this->activity->notification_attempt_count( $old['id'] ) );

		$this->set_venue_access( true );
		$new = $this->service->request( BookingNotificationService::TYPE_INFORMATION_RECEIVED, $this->information( $booking )['id'] );
		$this->service->reconcile_pending();

		$this->assertNull( $this->activity->notification_terminal( $old['id'] ) );
		$this->assertSame( 'notification_delivered', $this->activity->notification_terminal( $new['id'] )['kind'] );
		$this->assertSame( array( BookingNotificationService::TYPE_INFORMATION_RECEIVED ), array_column( $this->notifications(), 'type' ) );
	}

	/** Overlapping workers cannot create duplicate delivery attempts. */
	public function test_request_lock_rejects_overlapping_reconciliation(): void {
		$request = $this->inquiry_request();
		$overlap = null;
		$this->overlap_delivery( $request['id'], $overlap );
		$result = $this->service->reconcile( $request['id'] );

		$this->assertErrorCode( 'booking_notification_request_busy', $overlap );
		$this->assertSame( 'notification_delivered', $result['kind'] );
		$this->assertSame( 0, $this->activity->notification_attempt_count( $request['id'] ) );
		$this->assertCount( 1, $this->notifications() );
	}

	/** Two failing workers produce one monotonic durable attempt. */
	public function test_two_worker_failure_race_records_once_under_lock(): void {
		$request = $this->inquiry_request();
		$overlap = null;
		$this->overlap_delivery( $request['id'], $overlap );
		$this->fail_query( self::DELIVERY );
		$result = $this->service->reconcile( $request['id'] );

		$this->assertErrorCode( 'booking_notification_request_busy', $overlap );
		$this->assertSame( 'notification_delivery_attempted', $result['kind'] );
		$this->assertSame( 1, $this->activity->notification_attempt_count( $request['id'] ) );
		$this->assertSame( array(), $this->notifications() );
	}

	/** A failed owner durably defers before a later worker can succeed. */
	public function test_failure_then_success_race_rechecks_due_and_terminal_state(): void {
		$request = $this->inquiry_request();
		$this->fail_query( self::DELIVERY, 1 );
		$this->assertSame( 'notification_delivery_attempted', $this->service->reconcile( $request['id'] )['kind'] );
		$later = new BookingNotificationService();
		$this->assertErrorCode( 'booking_notification_retry_not_due', $later->reconcile( $request['id'] ) );
		$this->assertSame( array(), $this->notifications() );

		$this->make_retry_due( $request['id'] );
		$success = $later->reconcile( $request['id'] );
		$this->assertSame( 'notification_delivered', $success['kind'] );
		$this->assertSame( $success['id'], $this->service->reconcile( $request['id'] )['id'] );
		$this->assertSame( 1, $this->activity->notification_attempt_count( $request['id'] ) );
		$this->assertCount( 1, $this->notifications() );
	}

	/** Revocation between attempts suppresses the former owner before retry delivery. */
	public function test_revocation_race_reselects_exact_active_recipients(): void {
		$request = $this->inquiry_request();
		$this->fail_query( self::DELIVERY, 1 );
		$this->service->reconcile( $request['id'] );
		$this->make_retry_due( $request['id'] );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$terminal = $this->service->reconcile( $request['id'] );

		$this->assertSame( 'notification_suppressed', $terminal['kind'] );
		$this->assertSame( 'no_active_recipients', $terminal['payload']['data']['reason'] );
		$this->assertSame( 1, $this->sent( self::DELIVERY ), 'Only the attempt before revocation may deliver.' );
		$this->assertSame( array(), $this->notifications() );
	}

	/** Landed event mappings and the unlanded settlement seam accept their sources. */
	public function test_landed_and_future_source_seams_remain_explicit(): void {
		$booking = $this->private_booking();
		$sources = array(
			BookingNotificationService::TYPE_INQUIRY_SUBMITTED    => $this->source( $booking ),
			BookingNotificationService::TYPE_INFORMATION_RECEIVED => $this->information( $booking ),
			BookingNotificationService::TYPE_HOLD_EXPIRED         => $this->source( $booking, 'hold_expired' ),
			BookingNotificationService::TYPE_EVENT_HANDOFF_FAILED => $this->source( $booking, 'event_conversion_failed' ),
			BookingNotificationService::TYPE_SETTLEMENT_READY     => $this->source( $booking, 'settlement_ready' ),
		);
		foreach ( $sources as $type => $source ) {
			$this->assertSame( $type, $this->service->request( $type, $source['id'] )['payload']['data']['notification_type'] );
		}
		$this->assertSame( array_map( 'strval', array_column( $sources, 'id' ) ), array_column( $this->activity_rows( 'notification_requested' ), 'external_id' ) );
	}

	/** Retired assignment outbox rows become terminal without delivery. */
	public function test_retired_assignment_notification_state_is_suppressed(): void {
		$booking = $this->private_booking();
		$source  = $this->source( $booking, 'assignment_changed' );
		$this->assertSame( 0, $this->service->reconcile_pending()['recovered'] );
		$this->assertSame( array( (string) $source['id'] ), array_column( $this->activity_rows( 'notification_source_ignored' ), 'external_id' ) );
		$request  = $this->activity->append(
			array(
				'booking_id'  => $booking['id'],
				'kind'        => 'notification_requested',
				'external_id' => (string) $source['id'],
				'payload'     => array(
					'notification_type'  => 'booking_assignment_changed',
					'source_activity_id' => $source['id'],
				),
			)
		);
		$terminal = $this->service->reconcile( $request['id'] );
		$this->assertSame( 'notification_suppressed', $terminal['kind'] );
		$this->assertSame( 'retired_notification_type', $terminal['payload']['data']['reason'] );
		$this->assertSame( array(), $this->notifications() );
	}

	/** A booking whose contact details must never reach a notification. */
	private function private_booking(): array {
		return $this->booking(
			array(
				'artist_name'   => 'Private Artist',
				'contact_name'  => 'Private Contact',
				'contact_email' => 'private@example.com',
				'contact_phone' => '555-0100',
				'intake'        => array( 'private_note' => 'not for notifications' ),
			)
		);
	}

	private function source( array $booking, string $kind = 'inquiry_submitted', array $payload = array( 'status' => 'submitted' ) ): array {
		$source = $this->activity->append(
			array(
				'booking_id' => $booking['id'],
				'kind'       => $kind,
				'actor_type' => 'anonymous',
				'payload'    => $payload,
			)
		);
		$this->assertNotWPError( $source );
		return $source;
	}

	private function information( array $booking ): array {
		return $this->source(
			$booking,
			'status_changed',
			array(
				'from_status' => 'needs_info',
				'to_status'   => 'submitted',
			)
		);
	}

	private function withdrawal( array $booking ): array {
		return $this->source(
			$booking,
			'artist_withdrawn',
			array(
				'from_status' => 'submitted',
				'to_status'   => 'withdrawn',
			)
		);
	}

	private function inquiry_request(): array {
		$request = $this->service->request( BookingNotificationService::TYPE_INQUIRY_SUBMITTED, $this->source( $this->private_booking() )['id'] );
		$this->assertNotWPError( $request );
		return $request;
	}

	/** Add someone who could open the booking console to a venue. */
	private function member( bool $is_owner, string $status = TeamAuthorization::STATUS_ACTIVE, ?int $venue_id = null ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $user_id )->add_cap( TeamAuthorization::ACCESS_CAPABILITY );
		$this->assertNotWPError(
			( new VenueMembershipRepository() )->create(
				array(
					'venue_term_id'      => $venue_id ?? $this->venue_id,
					'user_id'            => $user_id,
					'is_owner'           => $is_owner,
					'status'             => $status,
					'created_by_user_id' => $this->actor_id,
				)
			)
		);
		return $user_id;
	}

	/** Grant or deny the owner's access to the console the notification links to. */
	private function set_venue_access( bool $allowed ): void {
		if ( $allowed ) {
			remove_filter( 'map_meta_cap', array( $this, 'deny_venue_access' ), 100 );
		} else {
			add_filter( 'map_meta_cap', array( $this, 'deny_venue_access' ), 100, 2 );
		}
		$this->assertSame( $allowed, user_can( $this->actor_id, 'ec_access_venue', $this->venue_id ) );
	}

	/** Capability policy that refuses every venue while membership rows stay active. */
	public function deny_venue_access( array $caps, string $cap ): array {
		return 'ec_access_venue' === $cap ? array( 'do_not_allow' ) : $caps;
	}

	/** Move one request's persisted retry due time into the past. */
	private function make_retry_due( int $request_id ): void {
		global $wpdb;
		$wpdb->update(
			BookingSchema::activity_table(),
			array( 'occurred_at' => '2020-01-01 00:00:00' ),
			array(
				'kind'        => 'notification_delivery_attempted',
				'external_id' => (string) $request_id,
			)
		);
	}

	/** Reconcile the same request from a second MySQL session in the middle of delivery. */
	private function overlap_delivery( int $request_id, &$overlap ): void {
		$this->before_query(
			self::DELIVERY,
			static function () use ( $request_id, &$overlap ): void {
				$session = $GLOBALS['wpdb'];
				$worker  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
				$worker->set_prefix( $session->base_prefix );
				$GLOBALS['wpdb'] = $worker; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A second worker owns its own session.
				try {
					$overlap = ( new BookingNotificationService() )->reconcile( $request_id );
				} finally {
					$GLOBALS['wpdb'] = $session; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the first worker.
					$worker->close();
				}
			}
		);
	}

	/** Inserted, existing and failed recipients of one attempt. */
	private function receipt_counts( array $record ): array {
		$data = $record['payload']['data'];
		return array( $data['inserted_count'], $data['existing_count'], $data['failed_count'] );
	}

	/** Every stored network notification, oldest first. */
	private function notifications(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', extrachill_users_notifications_table_name() ), ARRAY_A );
	}

	/** Every stored activity row of one kind, oldest first. */
	private function activity_rows( string $kind ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE kind = %s ORDER BY id', BookingSchema::activity_table(), $kind ), ARRAY_A );
	}
}

<?php
/**
 * Booking privacy, retention, and diagnostics tests on real booking tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Fixtures write and inspect disposable booking tables directly.

use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingPrivacyService;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TicketSettlementService;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingSettlementFixtures.php';

/** Covers Core privacy integration and the dry-run-first operator contract. */
final class BookingPrivacyTest extends BookingStateTestCase {
	use BookingSettlementFixtures;

	/** Address and account a privacy request is about. */
	private string $email;
	private int $person_id;

	/** Create the account a privacy request is about. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . BookingSchema::communication_state_table() );
		// Production commits its own transactions, so an earlier test's account can outlive it.
		$this->email     = 'person-' . wp_generate_uuid4() . '@example.com';
		$this->person_id = self::factory()->user->create( array( 'user_email' => $this->email ) );
	}

	public function test_retention_defaults_cover_every_status_and_allow_only_complete_overrides(): void {
		$policy = BookingPrivacyService::retention_policy();
		$this->assertSame( 180, $policy['categories']['rejected']['contact_intake_days'] );
		$this->assertSame( 730, $policy['categories']['active']['contact_intake_days'] );
		$this->assertSame( 2555, $policy['financial_audit_days'] );
		$this->assertSame( 1, $policy['attachments']['version'] );
		$this->assertSame( 2555, $policy['attachments']['confirmed_days'] );
		$this->assertSame( array( 'confirmed', 'completed' ), $policy['attachments']['legal_hold_statuses'] );
		$this->assertSame( array(), array_diff( BookingRepository::STATUSES, array_keys( $policy['statuses'] ) ) );

		add_filter(
			'extrachill_events_booking_retention_policy',
			static function ( array $filtered ): array {
				$filtered['categories']['rejected']['contact_intake_days'] = 90;
				return $filtered;
			}
		);
		$this->assertSame( 90, BookingPrivacyService::retention_policy()['categories']['rejected']['contact_intake_days'] );

		add_filter(
			'extrachill_events_booking_retention_policy',
			static function ( array $filtered ): array {
				unset( $filtered['attachments'] );
				return $filtered;
			}
		);
		$this->assertSame( 1, BookingPrivacyService::retention_policy()['attachments']['version'] );
	}

	public function test_exporter_paginates_and_uses_fail_closed_account_and_anonymous_matching(): void {
		$owned = array();
		for ( $id = 1; $id <= BookingPrivacyService::BATCH_SIZE + 1; ++$id ) {
			$owned[] = 'booking-' . $this->inquiry()['public_id'];
		}
		$this->inquiry( array( 'submitter_user_id' => $this->actor_id ) );
		$this->inquiry(
			array(
				'submitter_user_id' => null,
				'contact_email'     => 'stranger@example.com',
			)
		);
		$exporter = apply_filters( 'wp_privacy_personal_data_exporters', array() )['extrachill-events-bookings']['callback'];
		$first    = $exporter( strtoupper( $this->email ), 1 );
		$second   = $exporter( $this->email, 2 );

		$this->assertFalse( $first['done'] );
		$this->assertCount( BookingPrivacyService::BATCH_SIZE, $first['data'] );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 1, $second['data'] );
		$this->assertSame( $owned, array_column( array_merge( $first['data'], $second['data'] ), 'item_id' ), 'Account-owned inquiries never fall back to contact email.' );

		$account = array(
			'email'   => $this->email,
			'user_id' => $this->person_id,
		);
		$this->assertTrue(
			BookingPrivacyService::row_matches_identity(
				array(
					'submitter_user_id' => $this->person_id,
					'contact_email'     => 'other@example.com',
				),
				$account
			)
		);
		$this->assertFalse(
			BookingPrivacyService::row_matches_identity(
				array(
					'submitter_user_id' => $this->actor_id,
					'contact_email'     => $this->email,
				),
				$account
			),
			'Account-owned inquiries never fall back to contact email.'
		);
		$this->assertTrue(
			BookingPrivacyService::row_matches_identity(
				array(
					'submitter_user_id' => null,
					'contact_email'     => $this->email,
				),
				array(
					'email'   => $this->email,
					'user_id' => 0,
				)
			)
		);
		$this->assertCount( 1, $exporter( 'stranger@example.com', 1 )['data'], 'An email without an account matches its anonymous inquiry.' );
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$exporter( 'not-an-email', 1 )
		);
	}

	public function test_exporter_includes_correspondence_without_exposing_other_records(): void {
		$booking = $this->inquiry();
		$other   = $this->inquiry( array( 'submitter_user_id' => $this->actor_id ) );
		$this->message( $booking['id'], 'Private message' );
		$this->message( $other['id'], 'Somebody else entirely' );
		( new BookingActivityRepository() )->append(
			array(
				'booking_id' => $booking['id'],
				'kind'       => 'internal_note',
				'payload'    => array( 'message' => 'Venue staff only' ),
			)
		);

		$result = ( new BookingPrivacyService() )->export( $this->email );
		$this->assertCount( 2, $result['data'] );
		$exported = wp_json_encode( $result['data'] );
		$this->assertStringContainsString( 'Private message', $exported );
		$this->assertStringNotContainsString( 'Somebody else entirely', $exported );
		$this->assertStringNotContainsString( 'Venue staff only', $exported );
	}

	public function test_erasure_is_bounded_idempotent_and_preserves_financial_evidence(): void {
		$booking = $this->linked_booking( $this->person() );
		$this->message( $booking['id'], 'Private message' );
		$this->sales( $booking['id'], 'final-count', '2026-07-01 00:00:00', array( 'gross_minor' => 62500 ) );
		$settlement = $this->finalize_commission( $booking['id'] );
		$this->assertSame( 12500, $settlement['amount_due_minor'] );

		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['extrachill-events-bookings']['callback'];
		$first  = $eraser( $this->email );
		$replay = $eraser( $this->email );

		$this->assertTrue( $first['items_removed'] );
		$this->assertTrue( $first['items_retained'] );
		$this->assertTrue( $first['done'] );
		$this->assertFalse( $replay['items_removed'] );
		$this->assertCount( 1, array_keys( $this->activity_kinds( $booking['id'] ), 'privacy_redaction_applied', true ) );
		$stored = $this->stored_booking( $booking['id'] );
		foreach ( array( 'submitter_user_id', 'contact_name', 'contact_email', 'contact_phone' ) as $field ) {
			$this->assertNull( $stored[ $field ], $field );
		}
		$this->assertSame( array( 'privacy_redacted' => true ), $stored['intake']['data'] );
		$this->assertStringNotContainsString( 'Private message', wp_json_encode( ( new BookingActivityRepository() )->list_for_booking( $booking['id'] ) ) );
		$kept = ( new TicketSettlementService() )->get( $booking['id'], $this->actor_id );
		$this->assertSame( 12500, $kept['amount_due_minor'] );
		$this->assertStringNotContainsString( $this->email, wp_json_encode( $first ) );

		for ( $id = 0; $id <= BookingPrivacyService::BATCH_SIZE; ++$id ) {
			$this->inquiry();
		}
		$this->assertFalse( $eraser( $this->email )['done'], 'One request anonymizes at most one batch.' );
		$this->assertTrue( $eraser( $this->email )['done'] );
		$this->assertSame( array(), ( new BookingPrivacyService() )->export( $this->email )['data'] );
	}

	public function test_cleanup_has_dry_run_apply_parity_bounds_resume_and_status_boundaries(): void {
		$this->aged_inquiry( 'submitted' );
		$first  = $this->aged_inquiry( 'declined' );
		$second = $this->aged_inquiry( 'declined' );
		$recent = $this->inquiry( array(), 'declined' );
		$input  = array(
			'operation'     => 'cleanup',
			'venue_term_id' => $this->venue_id,
			'status'        => 'declined',
			'before'        => '2021-01-01 00:00:00',
			'limit'         => 1,
		);

		$service = new BookingPrivacyService();
		$dry     = $service->operate( $input, $this->actor_id );
		$this->assertSame( 'would_anonymize', $dry['items'][0]['action'] );
		$this->assertSame( $first['public_id'], $dry['items'][0]['booking_ref'] );
		$this->assertSame( $first['id'], $dry['next_after_id'] );
		$this->assertFalse( $dry['done'] );
		$this->assertSame( $this->email, $this->stored_booking( $first['id'] )['contact_email'], 'A dry run changes nothing.' );

		$apply = $service->operate( array_merge( $input, array( 'apply' => true ) ), $this->actor_id );
		$this->assertSame( 'anonymized', $apply['items'][0]['action'] );
		$this->assertSame( $first['public_id'], $apply['items'][0]['booking_ref'] );
		$this->assertSame( $dry['scope'], $apply['scope'] );
		$this->assertSame( 'declined', $dry['scope']['status'] );
		$this->assertNull( $this->stored_booking( $first['id'] )['contact_email'] );
		$this->assertSame( $this->email, $this->stored_booking( $second['id'] )['contact_email'] );

		$resumed = $service->operate( array_merge( $input, array( 'after_id' => $first['id'] ) ), $this->actor_id );
		$this->assertSame( $second['public_id'], $resumed['items'][0]['booking_ref'] );

		$overdue = $service->operate(
			array_merge(
				$input,
				array(
					'before' => '2100-01-01 00:00:00',
					'limit'  => 100,
				)
			),
			$this->actor_id
		);
		$this->assertSame( array( $second['public_id'] ), array_column( $overdue['items'], 'booking_ref' ), 'A later boundary never overrides the retention period.' );
		$this->assertSame( $this->email, $this->stored_booking( $recent['id'] )['contact_email'] );

		unset( $input['status'] );
		$this->assertErrorCode( 'invalid_booking_privacy_operation', $service->operate( $input, $this->actor_id ) );
	}

	public function test_cross_venue_denial_prevents_reads_and_diagnostics_are_redacted(): void {
		$booking = $this->inquiry(
			array(
				'deal'                 => $this->deal(),
				'space_key'            => 'main-room',
				'performance_start_at' => '2032-08-01 20:00:00',
				'performance_end_at'   => '2032-08-01 23:00:00',
			),
			'negotiating'
		);
		$hold    = $this->holds()->create( $booking['id'], $booking['version'], $this->actor_id );
		$this->assertNotWPError( $hold );
		$this->elapse_hold( $hold['hold']['id'] );
		$this->set_booking(
			$booking['id'],
			array(
				'status'     => 'declined',
				'updated_at' => '2020-01-01 00:00:00',
			)
		);
		$intent   = $this->message( $booking['id'], 'Private message' );
		$activity = new BookingActivityRepository();
		$state    = $activity->create_communication_state( $intent );
		$this->assertTrue( $activity->update_communication_state( array_merge( $state, array( 'raw_status' => 'requested' ) ), 'failed', null, null, $intent['id'] ) );
		$this->assertNotWPError(
			$activity->append(
				array(
					'booking_id' => $booking['id'],
					'kind'       => 'event_sync_started',
				)
			)
		);
		$service = new BookingPrivacyService();
		$input   = array(
			'operation'     => 'diagnose',
			'venue_term_id' => self::factory()->term->create( array( 'taxonomy' => 'venue' ) ),
			'status'        => 'declined',
			'before'        => '2030-01-01 00:00:00',
		);

		$this->queries = array();
		$this->assertErrorCode( 'venue_action_forbidden', $service->operate( $input, $this->actor_id ) );
		$this->assertSame( 0, $this->sent( '/ec_booking/' ) );

		$input['venue_term_id'] = $this->venue_id;
		$result                 = $service->operate( $input, $this->actor_id );
		$this->assertNotWPError( $result );
		foreach ( array( 'stale_holds', 'correspondence_automation', 'stuck_event_handoffs', 'overdue_retained_inquiries' ) as $section ) {
			$this->assertSame( array( $booking['public_id'] ), array_column( $result['diagnostics'][ $section ], 'booking_ref' ), $section );
		}
		$exposed = wp_json_encode( $result );
		$this->assertStringNotContainsString( 'contact_email', $exposed );
		$this->assertStringNotContainsString( $this->email, $exposed );
		$this->assertStringNotContainsString( 'message', $exposed );

		foreach ( array( 'h.expires_at', 's.intent_id', 'start.kind', 'public_id AS booking_ref, status' ) as $columns ) {
			$this->clear_interceptors();
			$this->fail_query( '/^SELECT .*' . preg_quote( $columns, '/' ) . '/' );
			$this->assertErrorCode( 'booking_diagnostics_read_failed', $service->operate( $input, $this->actor_id ), 'A failed read must not look like a clean bill of health: ' . $columns );
		}
	}

	/** Contact details the privacy tools must find and remove. */
	private function person(): array {
		return array(
			'submitter_user_id' => $this->person_id,
			'contact_name'      => 'Private Person',
			'contact_email'     => $this->email,
			'contact_phone'     => '555-0100',
			'intake'            => array( 'bio' => 'Private intake' ),
		);
	}

	private function inquiry( array $overrides = array(), string $status = 'submitted' ): array {
		$booking = $this->booking( array_merge( $this->person(), $overrides ), $status );
		$this->assertNotWPError( $booking );
		return $booking;
	}

	/** An inquiry last touched beyond every retention period. */
	private function aged_inquiry( string $status ): array {
		$booking = $this->inquiry( array(), $status );
		$this->set_booking( $booking['id'], array( 'updated_at' => '2020-01-01 00:00:00' ) );
		return $booking;
	}

	/** Record one requested message to the artist. */
	private function message( int $booking_id, string $message ): array {
		$intent = ( new BookingActivityRepository() )->append(
			array(
				'booking_id' => $booking_id,
				'kind'       => 'booking_message_requested',
				'payload'    => array(
					'recipient' => $this->email,
					'message'   => $message,
				),
			)
		);
		$this->assertNotWPError( $intent );
		return $intent;
	}
}

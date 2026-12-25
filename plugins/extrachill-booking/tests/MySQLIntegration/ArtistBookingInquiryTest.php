<?php
/**
 * Artist-side booking inquiry access on the real Events site tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\ArtistBookingInquiryService;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingCommunicationService;
use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingCorrespondenceFixtures.php';

/**
 * Proves artist access never opens the venue-private booking aggregate.
 *
 * @group host-sibling-plugins-gap
 */
final class ArtistBookingInquiryTest extends BookingStateTestCase {
	use BookingCorrespondenceFixtures;

	private const UNKNOWN_ID = '123e4567-e89b-42d3-a456-426614174000';

	public function set_up(): void {
		// Admission refuses to run anywhere but the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
		$this->set_up_correspondence( 'The Room' );
		$this->assertTrue( extrachill_users_install_notifications_table() );
		wp_set_current_user( 0 );
	}

	public function test_anonymous_admission_returns_stable_capability_only_on_exact_replay(): void {
		$ability = wp_get_ability( 'extrachill/create-booking-inquiry' );
		$input   = array(
			'idempotency_key'     => 'anonymous-stable-receipt',
			'venue_term_id'       => $this->venue_id,
			'artist_name'         => 'Anonymous Band',
			'contact_email'       => 'artist@example.test',
			'requested_space_key' => 'main-room',
			'requested_start_at'  => '2030-10-10 19:00:00',
			'requested_end_at'    => '2030-10-10 22:00:00',
			'intake'              => array(),
		);
		$first   = $ability->execute( $input );
		$this->assertNotWPError( $first );
		$this->assertSame( $first, $ability->execute( $input ) );
		$this->assertSame( 64, strlen( $first['capability'] ) );
		$stored = $this->booking_rows();
		$this->assertCount( 1, $stored );
		$this->assertArrayNotHasKey( 'capability', $stored[0] );
		$this->assertNotContains( $first['capability'], $stored[0] );

		$this->assertErrorCode( 'booking_idempotency_conflict', $ability->execute( array_merge( $input, array( 'artist_name' => 'Changed Band' ) ) ) );

		wp_set_current_user( $this->actor_id );
		$authenticated = $ability->execute( array_merge( $input, array( 'idempotency_key' => 'authenticated-receipt' ) ) );
		$this->assertNotWPError( $authenticated );
		$this->assertArrayNotHasKey( 'capability', $authenticated );
		$this->assertCount( 2, $this->booking_rows() );
	}

	public function test_exact_authenticated_and_anonymous_authorization_rejects_guessing(): void {
		$anonymous     = $this->inquiry();
		$token         = ArtistBookingInquiryService::capability_for( $anonymous );
		$service       = $this->service();
		$id            = $anonymous['public_id'];
		$wrong_venue   = $this->venue_id + 1;
		$this->queries = array();
		$this->assertSame( $id, $service->status( $id, $this->venue_id, $token, 0 )['public_id'] );
		$this->assertErrorCode( 'booking_inquiry_forbidden', $service->status( $id, $wrong_venue, $token, 0 ) );
		$this->assertErrorCode( 'booking_inquiry_forbidden', $service->request_correction( $id, $wrong_venue, $token, 0, 1, 'wrong-venue-correction', 'Correction' ) );
		$this->assertErrorCode( 'booking_inquiry_forbidden', $service->withdraw( $id, $wrong_venue, $token, 0, 1, 'wrong-venue-withdrawal' ) );
		$this->assertSame( array(), $this->lock_names() );
		$this->assertSame( array(), $this->activity_rows() );
		$this->assertErrorCode( 'booking_inquiry_forbidden', $service->status( $id, $this->venue_id, str_repeat( '0', 64 ), 0 ) );
		$this->assertErrorCode( 'booking_inquiry_forbidden', $service->status( self::UNKNOWN_ID, $this->venue_id, $token, 0 ) );

		$submitter     = self::factory()->user->create();
		$authenticated = $this->inquiry( array( 'submitter_user_id' => $submitter ) );
		$this->assertSame( $authenticated['public_id'], $service->status( $authenticated['public_id'], $this->venue_id, '', $submitter )['public_id'] );
		$this->assertErrorCode( 'booking_inquiry_forbidden', $service->status( $authenticated['public_id'], $this->venue_id, ArtistBookingInquiryService::capability_for( $authenticated ), $submitter + 1 ) );
	}

	public function test_projection_is_a_strict_allowlist_without_private_or_hash_material(): void {
		$booking   = $this->inquiry(
			array(
				'contact_name'        => 'Private Person',
				'contact_email'       => 'private@example.test',
				'contact_phone'       => '555-0100',
				'requested_space_key' => 'main-room',
				'requested_start_at'  => '2030-10-10 19:00:00',
				'requested_end_at'    => '2030-10-10 22:00:00',
			)
		);
		$projected = $this->service()->status( $booking['public_id'], $this->venue_id, ArtistBookingInquiryService::capability_for( $booking ), 0 );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'venue', 'submitted_at', 'updated_at', 'status', 'status_label', 'version', 'requested_interval', 'requested_space', 'permitted_actions' ), array_keys( $projected ) );
		$this->assertSame( $this->venue_id, $projected['venue_term_id'] );
		$this->assertSame( array( 'name' => 'The Room' ), $projected['venue'] );
		$this->assertSame(
			array(
				'key'   => 'main-room',
				'label' => 'Main Room',
			),
			$projected['requested_space']
		);
		$this->assertSame( array( 'request_correction', 'withdraw' ), $projected['permitted_actions'] );
		$json = wp_json_encode( $projected );
		foreach ( array( 'private@example.test', 'Private Person', '555-0100', 'inquiry_request_hash', $booking['inquiry_request_hash'], 'idempotency', 'deal', 'attachment', 'scheduler', 'recipient' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
	}

	public function test_correction_is_bounded_versioned_idempotent_and_not_a_canonical_mutation(): void {
		$submitter = self::factory()->user->create();
		$booking   = $this->inquiry( array( 'submitter_user_id' => $submitter ) );
		$correct   = fn( int $version, string $key, string $text ) => $this->service()->request_correction( $booking['public_id'], $this->venue_id, '', $submitter, $version, $key, $text );
		$first     = $correct( 1, 'correction-1', 'Please change the requested load-in time.' );
		$this->assertSame( 'correction_requested', $first['operation'] );
		$this->assertSame( $this->venue_id, $first['venue_term_id'] );
		$this->assertSame( $booking, $this->stored_booking( $booking['id'] ) );
		$this->assertSame( $first, $correct( 1, 'correction-1', 'Please change the requested load-in time.' ) );
		$this->assertErrorCode( 'booking_artist_idempotency_conflict', $correct( 1, 'correction-1', 'Different correction.' ) );
		$this->assertErrorCode( 'booking_version_conflict', $correct( 2, 'correction-stale', 'Still stale.' ) );
		$this->assertErrorCode( 'booking_artist_correction_invalid', $correct( 1, 'correction-empty', ' ' ) );

		$this->assertCount( 1, $this->activity_rows( 'artist_correction_requested' ) );
		$this->assertCount( 1, $this->activity_rows( 'notification_requested' ) );
	}

	public function test_withdrawal_limits_stale_versions_hold_release_and_exact_retry(): void {
		foreach ( array( 'submitted', 'needs_info', 'under_review', 'negotiating', 'held' ) as $status ) {
			$live = 0;
			if ( 'held' === $status ) {
				list( $booking, $live ) = $this->held_inquiry();
				$elapsed                = $this->copy_hold( $live, array( 'expires_at' => '2020-01-01 00:00:00' ) );
			} else {
				$booking = $this->inquiry( array(), $status );
			}
			$token         = ArtistBookingInquiryService::capability_for( $booking );
			$withdraw      = fn() => $this->service()->withdraw( $booking['public_id'], $this->venue_id, $token, 0, $booking['version'], 'withdraw-' . $status );
			$this->queries = array();
			$result        = $withdraw();
			$this->assertNotWPError( $result );
			if ( $live ) {
				$this->assertSame( $this->hold_locks(), $this->lock_names() );
				$this->assertWithdrawalInsideLocks();
				$released = $this->stored_hold( $live );
				$this->assertSame( array( 'released', 'artist_withdrawn' ), array( $released['status'], $released['release_reason'] ) );
				$this->assertSame( 'active', $this->stored_hold( $elapsed )['status'] );
			}
			$this->assertSame( 'withdrawn', $result['status'], $status );
			$this->assertSame( $this->venue_id, $result['venue_term_id'] );
			$this->assertSame( $booking['version'] + 1, $result['version'] );
			$stored = $this->stored_booking( $booking['id'] );
			$this->assertSame( array( 'withdrawn', $result['version'] ), array( $stored['status'], $stored['version'] ) );
			$this->assertSame( $result, $withdraw() );
		}

		$stale         = $this->inquiry();
		$this->queries = array();
		$this->assertErrorCode( 'booking_version_conflict', $this->service()->withdraw( $stale['public_id'], $this->venue_id, ArtistBookingInquiryService::capability_for( $stale ), 0, 2, 'withdraw-stale' ) );
		$this->assertSame( array(), $this->lock_names(), 'A stale snapshot must fail before touching advisory locks.' );
	}

	public function test_withdrawal_reloads_non_held_snapshot_and_locks_new_current_hold(): void {
		list( $booking, $hold_id ) = $this->held_inquiry();
		$this->set_booking( $booking['id'], array( 'status' => 'negotiating' ) );
		$this->queries = array();
		$raced         = false;
		$this->before_query(
			"/^SELECT GET_LOCK\\('" . preg_quote( BookingHoldRepository::venue_lock_name( $this->venue_id ), '/' ) . "'/",
			function () use ( $booking, &$raced ): void {
				$raced = true;
				$this->set_booking( $booking['id'], array( 'status' => 'held' ) );
			}
		);
		$result = $this->service()->withdraw( $booking['public_id'], $this->venue_id, ArtistBookingInquiryService::capability_for( $booking ), 0, $booking['version'], 'withdraw-raced-hold' );

		$this->assertTrue( $raced );
		$this->assertNotWPError( $result );
		$this->assertSame( 'withdrawn', $result['status'] );
		$this->assertSame( 'released', $this->stored_hold( $hold_id )['status'] );
		$this->assertSame( $this->hold_locks(), $this->lock_names() );
		$this->assertWithdrawalInsideLocks();
	}

	public function test_confirmed_requests_cancellation_and_terminal_states_are_stable(): void {
		$submitter = self::factory()->user->create();
		$confirmed = $this->inquiry( array( 'submitter_user_id' => $submitter ), 'confirmed' );
		$service   = $this->service();
		$result    = $service->withdraw( $confirmed['public_id'], $this->venue_id, '', $submitter, 1, 'cancel-confirmed' );
		$this->assertSame( 'cancellation_requested', $result['operation'] );
		$this->assertSame( $this->venue_id, $result['venue_term_id'] );
		$this->assertSame( 'confirmed', $this->stored_booking( $confirmed['id'] )['status'] );
		$this->assertSame( $result, $service->withdraw( $confirmed['public_id'], $this->venue_id, '', $submitter, 1, 'cancel-confirmed' ) );
		$this->assertCount( 1, $this->activity_rows( 'artist_cancellation_requested' ) );

		foreach ( array( 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$booking = $this->inquiry( array(), $status );
			$token   = ArtistBookingInquiryService::capability_for( $booking );
			$this->assertErrorCode( 'booking_inquiry_terminal', $service->withdraw( $booking['public_id'], $this->venue_id, $token, 0, 1, 'terminal-' . $status ), $status );
			$this->assertErrorCode( 'booking_inquiry_terminal', $service->request_correction( $booking['public_id'], $this->venue_id, $token, 0, 1, 'correct-terminal-' . $status, 'Correction' ), $status );
			$this->assertSame( array(), $this->activity_kinds( $booking['id'] ) );
		}
	}

	public function test_withdrawal_records_reporting_source_and_retries_suppression_after_commit(): void {
		$this->configure(
			array(
				'correspondence' => array(
					'version'           => 1,
					'reminder_policies' => array(
						'follow_up' => array(
							'version'           => 1,
							'enabled'           => true,
							'delay_minutes'     => 5,
							'expected_statuses' => array( 'submitted' ),
						),
					),
				),
			)
		);
		$booking  = $this->inquiry();
		$reminder = ( new BookingCommunicationService() )->request(
			array(
				'booking_id'      => $booking['id'],
				'idempotency_key' => 'reminder',
				'template'        => 'follow_up',
				'recipient'       => 'artist@example.test',
				'subject'         => 'Following up',
				'message'         => 'Following up.',
				'reply_to'        => 'bookings@extrachill.com',
			),
			$this->actor_id
		);
		$this->assertNotWPError( $reminder );
		$this->assertSame( 'scheduled', $reminder['status'] );
		$withdraw = fn() => $this->service()->withdraw( $booking['public_id'], $this->venue_id, ArtistBookingInquiryService::capability_for( $booking ), 0, 1, 'withdraw-suppression' );

		$this->fail_activity( 'booking_reminder_suppressed' );
		$this->assertErrorCode( 'booking_activity_write_failed', $withdraw() );
		$this->clear_interceptors();
		$this->assertSame( 'withdrawn', $this->stored_booking( $booking['id'] )['status'] );
		$this->assertSame( 'scheduled', $this->communication_row( $reminder['intent_id'] )['status'] );

		$this->assertSame( 'withdrawn', $withdraw()['operation'] );
		$this->assertSame( 'suppressed', $this->communication_row( $reminder['intent_id'] )['status'] );
		foreach ( array( 'booking_reminder_suppressed', 'status_changed', 'artist_withdrawn' ) as $kind ) {
			$this->assertCount( 1, $this->activity_rows( $kind ), $kind );
		}
	}

	public function test_receipt_recovery_hashes_complete_keys_and_rejects_stale_copy(): void {
		$booking  = $this->inquiry(
			array(
				'requested_space_key' => 'main-room',
				'requested_start_at'  => '2030-08-01 20:00:00',
				'requested_end_at'    => '2030-08-01 23:00:00',
			)
		);
		$activity = new BookingActivityRepository();
		$source   = $activity->append(
			array(
				'booking_id'      => $booking['id'],
				'kind'            => 'inquiry_submitted',
				'idempotency_key' => 'inquiry:' . $booking['inquiry_idempotency_key'],
			)
		);
		$this->assertNotWPError( $source );
		$service    = $this->service();
		$recover    = fn( string $email, string $key ) => $service->resend_receipt( $booking['public_id'], $this->venue_id, $email, $key );
		$capability = ArtistBookingInquiryService::capability_for( $booking );

		$wrong_email = $this->assertErrorCode( 'booking_receipt_recovery_forbidden', $recover( 'wrong@example.test', 'recover-wrong' ) );
		$wrong_venue = $this->assertErrorCode( 'booking_receipt_recovery_forbidden', $service->resend_receipt( $booking['public_id'], $this->venue_id + 1, 'artist@example.test', 'recover-wrong-venue' ) );
		$unknown_id  = $this->assertErrorCode( 'booking_receipt_recovery_forbidden', $service->resend_receipt( self::UNKNOWN_ID, $this->venue_id, 'artist@example.test', 'recover-unknown' ) );
		$this->assertSame( $wrong_email->get_error_message(), $unknown_id->get_error_message() );
		$this->assertSame( $wrong_email->get_error_message(), $wrong_venue->get_error_message() );
		$this->assertCount( 0, $this->queued );

		$first_key = str_repeat( 'a', 119 ) . 'x';
		$first     = $recover( 'ARTIST@example.test', $first_key );
		$second    = $recover( 'artist@example.test', str_repeat( 'a', 119 ) . 'y' );
		$this->assertNotWPError( $first );
		$this->assertSame( 'receipt_resend_requested', $first['operation'] );
		$this->assertSame( $this->venue_id, $first['venue_term_id'] );
		$this->assertSame( 'receipt_resend_requested', $second['operation'] );
		$this->assertSame( $first, $recover( 'artist@example.test', $first_key ) );
		$this->assertCount( 2, $this->queued );
		$message = $this->queued[0];
		$this->assertSame( 'artist@example.test', $message['to'] );
		$this->assertStringContainsString( 'Access code: ' . $capability, $message['body'] );
		$this->assertStringContainsString( 'does not indicate', $message['body'] );
		$this->assertStringNotContainsString( 'pending review', $message['body'] );
		$this->assertStringContainsString( 'private booking inquiry access', strtolower( $message['subject'] ) );
		$this->assertSame( '', $message['cc'] );
		$this->assertStringNotContainsString( $capability, $message['subject'] );

		$intents = $this->activity_rows( 'booking_message_requested' );
		$this->assertCount( 2, $intents );
		$this->assertNotSame( $intents[0]['idempotency_key'], $intents[1]['idempotency_key'] );
		$this->assertStringNotContainsString( $first_key, wp_json_encode( $intents ) );
		$this->assertStringNotContainsString( $capability, wp_json_encode( $this->activity_rows() ) );
		$this->assertStringNotContainsString( $capability, wp_json_encode( $this->operator_activity( $booking['id'] ) ) );

		$identity = 'artist-recovery:' . hash_hmac( 'sha256', $first_key, wp_salt( 'auth' ) );
		$this->assertErrorCode( 'booking_message_idempotency_conflict', ( new BookingCommunicationService() )->request_automatic( $booking['id'], $source['id'], 'inquiry_access_recovery', 'Different receipt copy.', $identity ) );
		$this->assertErrorCode( 'booking_artist_idempotency_key_invalid', $recover( 'artist@example.test', ' recover-space ' ) );

		foreach ( array( 'under_review', 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$this->set_booking( $booking['id'], array( 'status' => $status ) );
			$recovered = $recover( 'artist@example.test', 'recover-' . $status );
			$this->assertNotWPError( $recovered, $status );
			$this->assertSame( 'receipt_resend_requested', $recovered['operation'], $status );
		}
		$this->assertCount( 8, $this->queued );
	}

	public function test_operator_activity_exposes_only_explicit_correction_detail(): void {
		$booking = $this->inquiry();
		$stored  = array(
			'artist_correction_requested'   => array(
				'correction'     => 'Please correct the load-in time.',
				'operation_hash' => str_repeat( 'a', 64 ),
				'result'         => array( 'private' => true ),
			),
			'artist_cancellation_requested' => array(
				'correction'     => 'must-not-leak',
				'operation_hash' => str_repeat( 'b', 64 ),
			),
			'artist_withdrawn'              => array(
				'correction'     => 'must-not-leak',
				'actor_identity' => 44,
			),
		);
		foreach ( $stored as $kind => $payload ) {
			$this->assertNotWPError(
				( new BookingActivityRepository() )->append(
					array(
						'booking_id' => $booking['id'],
						'kind'       => $kind,
						'payload'    => $payload,
					)
				)
			);
		}
		$activity = $this->operator_activity( $booking['id'] );
		$rows     = array_column( $activity, null, 'kind' );
		$this->assertSame( 'Please correct the load-in time.', $rows['artist_correction_requested']['artist_request_detail'] );
		$this->assertSame( array( 'id', 'kind', 'occurred_at', 'actor' ), array_keys( $rows['artist_cancellation_requested'] ) );
		$this->assertSame( array( 'id', 'kind', 'occurred_at', 'actor' ), array_keys( $rows['artist_withdrawn'] ) );
		$this->assertSame( array( 'type', 'name' ), array_keys( $rows['artist_withdrawn']['actor'] ) );
		$json = wp_json_encode( $activity );
		foreach ( array( 'operation_hash', 'must-not-leak', 'actor_identity' ) as $private ) {
			$this->assertStringNotContainsString( $private, $json );
		}

		$item = wp_get_ability( 'extrachill/get-venue-booking-activity' )->get_output_schema()['properties']['activity']['items'];
		$this->assertArrayHasKey( 'artist_request_detail', $item['properties'] );
		$this->assertNotContains( 'artist_request_detail', $item['required'] );
		$this->assertFalse( $item['additionalProperties'] );
	}

	public function test_artist_abilities_are_hidden_and_recovery_has_no_forgeable_attestations(): void {
		$names     = array( 'get-artist-booking-inquiry', 'request-artist-booking-correction', 'withdraw-artist-booking-inquiry', 'recover-artist-booking-inquiry-receipt' );
		$abilities = array();
		foreach ( wp_get_abilities() as $name => $ability ) {
			if ( str_contains( $name, 'artist-booking' ) ) {
				$abilities[ $ability->get_name() ] = $ability;
			}
		}
		$this->assertSame( array_map( static fn( string $name ): string => 'extrachill-events/' . $name, $names ), array_keys( $abilities ) );
		list( $status, $correction, $withdrawal, $recovery ) = array_values( $abilities );
		foreach ( $abilities as $name => $ability ) {
			$input = $ability->get_input_schema();
			$this->assertFalse( $ability->get_meta_item( 'show_in_rest' ) );
			$this->assertFalse( $input['additionalProperties'] );
			$this->assertFalse( $ability->get_output_schema()['additionalProperties'] );
			$this->assertArrayNotHasKey( 'contact_verified', $input['properties'] );
			$this->assertArrayNotHasKey( 'rate_limit_consumed', $input['properties'] );
			$this->assertContains( 'venue_term_id', $input['required'], $name );
		}
		$this->assertSame( BookingRepository::STATUSES, $status->get_output_schema()['properties']['status']['enum'] );
		$this->assertContains( 'venue_term_id', $status->get_output_schema()['required'] );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'operation', 'version' ), $correction->get_output_schema()['required'] );
		$this->assertSame( array( 'correction_requested' ), $correction->get_output_schema()['properties']['operation']['enum'] );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'operation', 'version' ), $withdrawal->get_output_schema()['required'] );
		$this->assertSame( array( 'withdrawn', 'cancellation_requested' ), $withdrawal->get_output_schema()['properties']['operation']['enum'] );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'contact_email', 'idempotency_key' ), $recovery->get_input_schema()['required'] );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'operation' ), $recovery->get_output_schema()['required'] );
		$this->assertSame( array( 'receipt_resend_requested' ), $recovery->get_output_schema()['properties']['operation']['enum'] );
		// Anonymous artists may call recovery; the service itself decides whether the contact matches.
		$input = array(
			'public_id'       => self::UNKNOWN_ID,
			'venue_term_id'   => $this->venue_id,
			'contact_email'   => 'artist@example.test',
			'idempotency_key' => 'recover-anonymous',
		);
		$this->assertTrue( $recovery->check_permissions( $input ) );
		$this->assertErrorCode( 'booking_receipt_recovery_forbidden', $recovery->execute( $input ) );
	}

	/** The production service with nothing replaced. */
	private function service(): ArtistBookingInquiryService {
		return new ArtistBookingInquiryService();
	}

	/** A stored anonymous inquiry unless a submitter is given. */
	private function inquiry( array $overrides = array(), string $status = 'submitted' ): array {
		return $this->booking(
			array_merge(
				array(
					'artist_name'             => 'Test Artist',
					'contact_email'           => 'artist@example.test',
					'inquiry_idempotency_key' => 'inquiry-' . wp_generate_uuid4(),
					'inquiry_request_hash'    => hash( 'sha256', wp_generate_uuid4() ),
					'intake'                  => array( 'message' => 'Booking request' ),
				),
				$overrides
			),
			$status
		);
	}

	/** An inquiry the venue moved to held, with its live hold ID. */
	private function held_inquiry(): array {
		$booking = $this->inquiry(
			array(
				'deal'                 => $this->deal(),
				'space_key'            => 'main-room',
				'performance_start_at' => '2030-08-01 20:00:00',
				'performance_end_at'   => '2030-08-01 23:00:00',
			),
			'negotiating'
		);
		$hold    = $this->holds()->create( $booking['id'], 1, $this->actor_id );
		$this->assertNotWPError( $hold );
		$this->assertNotWPError( ( new BookingLifecycle() )->transition( $booking['id'], 'held', 2, $this->actor_id ) );
		return array( $this->stored_booking( $booking['id'] ), $hold['hold']['id'] );
	}

	/** Advisory locks that protect a held room, in acquisition order. */
	private function hold_locks(): array {
		return array(
			BookingHoldRepository::venue_lock_name( $this->venue_id ),
			BookingHoldRepository::venue_space_lock_name( $this->venue_id, 'main-room' ),
		);
	}

	/** The withdrawal transaction starts and commits while both advisory locks are held. */
	private function assertWithdrawalInsideLocks(): void {
		$steps = array_keys( preg_grep( '/^(SELECT GET_LOCK\(|START TRANSACTION$|COMMIT$|SELECT RELEASE_LOCK\()/', $this->queries ) );
		$order = array_map( static fn( string $query ): string => preg_replace( '/\(.*$/s', '', $query ), array_slice( array_values( array_intersect_key( $this->queries, array_flip( $steps ) ) ), 0, 4 ) );
		$this->assertSame( array( 'SELECT GET_LOCK', 'SELECT GET_LOCK', 'START TRANSACTION', 'COMMIT' ), $order );
	}

	/** Activity the venue operator sees through the public ability. */
	private function operator_activity( int $booking_id ): array {
		wp_set_current_user( $this->actor_id );
		$result = wp_get_ability( 'extrachill/get-venue-booking-activity' )->execute( array( 'booking_id' => $booking_id ) );
		wp_set_current_user( 0 );
		$this->assertNotWPError( $result );
		return $result['activity'];
	}

	/** Stored booking rows, oldest first. */
	private function booking_rows(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', BookingSchema::bookings_table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test inspection of disposable rows.
	}
}

<?php
/**
 * Automatic booking replies sent through the real outbox, venue members and email queue.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\ArtistBookingInquiryService;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingCorrespondenceAutomationService;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueBookingConfig;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingCorrespondenceFixtures.php';

/**
 * Covers inquiry receipts, venue emails and date-filled updates after a lifecycle commit.
 *
 * @group host-sibling-plugins-gap
 */
final class BookingCorrespondenceAutomationTest extends BookingStateTestCase {
	use BookingCorrespondenceFixtures;

	/** Second active venue member beside the operator. */
	private int $owner_id;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_correspondence( 'Lo-Fi Brewing' );
		$this->owner_id = $this->member( 'owner@example.com' );
		$this->configure( array( 'correspondence' => array( 'booking_address' => 'booking@lofi.example' ) ) );
		// Automatic replies follow anonymous inquiries and scheduler runs.
		wp_set_current_user( 0 );
	}

	public function test_committed_inquiry_receipt_is_threaded_private_and_replay_safe(): void {
		$booking = $this->inquiry();
		$source  = $this->source( $booking, 'inquiry_submitted' );

		$this->assertCompleted( $source );
		$this->assertCompleted( $source );
		$this->assertCount( 2, $this->queued );
		$receipt = $this->queued[0];
		$this->assertSame( 'artist@example.com', $receipt['to'] );
		$this->assertSame( '', $receipt['cc'] );
		$this->assertSame( 'Extra Chill Bookings', $receipt['from_name'] );
		$this->assertSame( 'booking@lofi.example', $receipt['reply_to'] );
		$this->assertSame( 'Booking inquiry received: Test Band at Lo-Fi Brewing - Aug 1', $receipt['subject'] );
		$this->assertStringNotContainsString( $booking['public_id'], $receipt['subject'] );
		$this->assertStringContainsString( 'pending review', $receipt['body'] );
		$this->assertStringContainsString( 'Thursday, August 1, 2030, 8:00 PM to 11:00 PM EDT (America/New_York)', $receipt['body'] );
		$this->assertStringNotContainsString( ' UTC', $receipt['body'] );
		$this->assertStringContainsString( 'does not place a hold or confirm', $receipt['body'] );
		$this->assertStringContainsString( $booking['public_id'], $receipt['body'] );
		$capability = ArtistBookingInquiryService::capability_for( $booking );
		$this->assertStringContainsString( 'Access code: ' . $capability, $receipt['body'] );
		$this->assertStringNotContainsString( $capability, $receipt['subject'] );
		$this->assertStringNotContainsString( $capability, wp_json_encode( $this->activity_rows() ) );
		$this->assertStringContainsString( 'Powered by Extra Chill', $receipt['body'] );
		$this->assertStringNotContainsString( 'Extra Chill Bot', $receipt['body'] );
		$this->assertStringNotContainsString( 'Chris', $receipt['body'] );
		$this->assertArrayNotHasKey( 'attachments', $receipt );
	}

	/** The venue email carries every operator fact the bell notification omits. */
	public function test_venue_inquiry_email_carries_operator_facts_and_replies_to_the_artist(): void {
		$booking = $this->inquiry( array( 'intake' => array( 'message' => 'We tour through in August and would love a Thursday.' ) ) );
		$this->assertCompleted( $this->source( $booking, 'inquiry_submitted' ) );

		$this->assertCount( 2, $this->queued );
		$venue = $this->queued[1];
		$this->assertSame( 'operator@example.com,owner@example.com', $venue['to'] );
		$this->assertSame( '', $venue['cc'] );
		$this->assertSame( 'artist@example.com', $venue['reply_to'] );
		$this->assertSame( 'Extra Chill Bookings', $venue['from_name'] );
		$this->assertSame( 'New booking inquiry: Test Band at Lo-Fi Brewing - Aug 1', $venue['subject'] );
		$this->assertStringContainsString( 'Artist: Test Band', $venue['body'] );
		$this->assertStringContainsString( 'Contact: Band Manager', $venue['body'] );
		$this->assertStringContainsString( 'Thursday, August 1, 2030, 8:00 PM to 11:00 PM EDT (America/New_York)', $venue['body'] );
		$this->assertStringNotContainsString( ' UTC', $venue['body'] );
		$this->assertStringContainsString( 'Requested space: Main Room', $venue['body'] );
		$this->assertStringContainsString( 'Reference: ' . $booking['public_id'], $venue['body'] );
		$this->assertStringContainsString( 'We tour through in August and would love a Thursday.', $venue['body'] );
		$console = ec_events_get_booking_console_url( $this->venue_id, $booking['id'] );
		foreach ( array( '/venue-settings', 'venue_id=' . $this->venue_id, 'booking_id=' . $booking['id'], '#tab-calendar' ) as $part ) {
			$this->assertStringContainsString( $part, $console );
		}
		$this->assertStringContainsString( $console, $venue['body'] );
		$this->assertStringContainsString( 'Powered by Extra Chill', $venue['body'] );
		$this->assertStringNotContainsString( ArtistBookingInquiryService::capability_for( $booking ), wp_json_encode( $venue ) );
	}

	/** Replays and reconciliation passes reuse the per-template idempotency key. */
	public function test_venue_inquiry_email_is_idempotent_under_replay_and_reconciliation(): void {
		$booking = $this->inquiry();
		$source  = $this->source( $booking, 'inquiry_submitted' );

		$this->assertCompleted( $source );
		$this->assertCompleted( $source );
		$this->assertSame( array( 'completed' => 0 ), ( new BookingCorrespondenceAutomationService() )->reconcile_pending() );
		$this->assertCount( 2, $this->queued );

		$keys = array_column( $this->activity_rows( 'booking_message_requested' ), 'idempotency_key' );
		sort( $keys );
		$this->assertSame(
			array(
				'booking-message-request:automatic:inquiry_receipt:' . $source['id'] . ':' . $booking['id'],
				'booking-message-request:automatic:inquiry_received_venue:' . $source['id'] . ':' . $booking['id'],
			),
			$keys
		);
	}

	/** A crash between the two legs resumes at the venue email, never the receipt. */
	public function test_venue_leg_failure_leaves_the_source_open_without_resending_the_artist_receipt(): void {
		$this->set_membership( TeamAuthorization::STATUS_REVOKED, $this->owner_id );
		$source = $this->source( $this->inquiry(), 'inquiry_submitted' );
		$this->refuse_queue( static fn( array $input ): bool => 'artist@example.com' !== $input['to'] );

		$this->assertErrorCode( 'booking_message_queue_failed', $this->reconcile( $source ) );
		$this->assertSame( array( 'artist@example.com', 'operator@example.com' ), array_column( $this->queued, 'to' ) );
		$this->assertSame( array(), $this->activity_rows( 'booking_correspondence_source_completed' ) );

		$this->accept_queue();
		$this->assertCompleted( $source );
		$this->assertSame( array( 'artist@example.com', 'operator@example.com', 'operator@example.com' ), array_column( $this->queued, 'to' ) );
		$this->assertCount( 1, $this->activity_rows( 'booking_correspondence_source_completed' ) );
	}

	/** Missing venue recipients degrade without failing the inquiry itself. */
	public function test_unavailable_venue_recipients_degrade_without_duplicating_the_artist_receipt(): void {
		$booking = $this->inquiry();
		$source  = $this->source( $booking, 'inquiry_submitted' );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED, $this->owner_id );

		$this->assertErrorCode( 'booking_correspondence_venue_recipients_unavailable', $this->reconcile( $source ) );
		$this->assertCount( 0, $this->queued );
		$this->assertSame( 'submitted', $this->stored_booking( $booking['id'] )['status'] );
	}

	public function test_authenticated_receipt_omits_anonymous_access_code(): void {
		$booking = $this->inquiry( array( 'submitter_user_id' => self::factory()->user->create() ) );
		$this->assertCompleted( $this->source( $booking, 'inquiry_submitted' ) );

		$this->assertCount( 2, $this->queued );
		$this->assertStringNotContainsString( 'Access code:', $this->queued[0]['body'] );
		$this->assertStringNotContainsString( ArtistBookingInquiryService::capability_for( $booking ), wp_json_encode( $this->queued ) );
		$this->assertSame( '', $this->queued[0]['cc'] );
	}

	public function test_capability_receipt_executes_real_queued_email_cc_string_contract(): void {
		$this->assertCompleted( $this->source( $this->inquiry(), 'inquiry_submitted' ) );

		$this->assertSame( 'string', wp_get_ability( 'datamachine/send-email-queued' )->get_input_schema()['properties']['cc']['type'] );
		$this->assertSame( array( '', '' ), array_column( $this->queued, 'cc' ) );
		$mail = array();
		foreach ( $this->activity_rows( 'booking_message_queued' ) as $row ) {
			$mail[] = $this->deliver( (int) $row['external_id'] );
		}
		$this->assertCount( 2, $mail );
		$this->assertSame( array( 'artist@example.com' ), (array) $mail[0]['to'] );
		$this->assertSame( array( 'operator@example.com', 'owner@example.com' ), (array) $mail[1]['to'] );
		$this->assertStringContainsString( 'Access code:', $mail[0]['message'] );
		$this->assertStringNotContainsString( 'Access code:', $mail[1]['message'] );
		$this->assertStringNotContainsString( 'Cc:', implode( "\n", array_merge( (array) $mail[0]['headers'], (array) $mail[1]['headers'] ) ) );
	}

	public function test_failed_queue_retries_from_durable_intent_without_duplicate_request(): void {
		$source = $this->source( $this->inquiry(), 'inquiry_submitted' );
		$this->refuse_queue();
		$this->assertErrorCode( 'booking_message_queue_failed', $this->reconcile( $source ) );

		$this->accept_queue();
		$this->assertCompleted( $source );
		$this->assertCount( 2, $this->activity_rows( 'booking_message_requested' ) );
	}

	public function test_receipt_fails_closed_for_nonexistent_and_ambiguous_venue_times(): void {
		$intervals = array(
			array( '2030-03-10 02:30:00', '2030-03-10 03:30:00' ),
			array( '2030-11-03 01:30:00', '2030-11-03 02:30:00' ),
		);
		foreach ( $intervals as list( $start, $end ) ) {
			$booking = $this->inquiry(
				array(
					'requested_start_at' => $start,
					'requested_end_at'   => $end,
				)
			);
			$this->assertErrorCode( 'booking_correspondence_interval_invalid', $this->reconcile( $this->source( $booking, 'inquiry_submitted' ) ) );
		}
		$this->assertCount( 0, $this->queued );
	}

	public function test_confirmation_notifies_only_current_half_open_same_space_competitors(): void {
		$other_venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		update_term_meta( $other_venue, '_venue_timezone', 'America/Chicago' );
		update_term_meta( $other_venue, VenueBookingConfig::META_KEY, array( 'enabled' => true ) );
		$this->member( 'elsewhere-owner@example.com', TeamAuthorization::STATUS_ACTIVE, $other_venue, true );
		$selected = $this->confirmed_inquiry();
		$overlap  = $this->inquiry(
			array(
				'artist_name'        => 'Overlap',
				'contact_email'      => 'overlap@example.com',
				'requested_start_at' => '2030-08-01 22:00:00',
				'requested_end_at'   => '2030-08-02 00:00:00',
			)
		);
		$this->inquiry(
			array(
				'artist_name'        => 'Adjacent',
				'contact_email'      => 'adjacent@example.com',
				'requested_start_at' => '2030-08-01 23:00:00',
				'requested_end_at'   => '2030-08-02 01:00:00',
			)
		);
		$this->inquiry(
			array(
				'venue_term_id' => $other_venue,
				'artist_name'   => 'Elsewhere',
				'contact_email' => 'elsewhere@example.com',
			)
		);
		$this->inquiry(
			array(
				'artist_name'   => 'Declined',
				'contact_email' => 'declined@example.com',
			),
			'declined'
		);

		$this->assertCompleted( $this->source( $selected, 'deal_confirmed' ) );
		$this->assertCount( 1, $this->queued );
		$update = $this->queued[0];
		$this->assertSame( 'overlap@example.com', $update['to'] );
		$this->assertSame( 'Booking date update: Overlap at Lo-Fi Brewing - Aug 1', $update['subject'] );
		$this->assertStringContainsString( 'has been filled', $update['body'] );
		$this->assertStringContainsString( 'reply to this email with another exact date', $update['body'] );
		$this->assertStringContainsString( 'Thursday, August 1, 2030, 10:00 PM to Friday, August 2, 2030, 12:00 AM EDT (America/New_York)', $update['body'] );
		$this->assertStringNotContainsString( ' UTC', $update['body'] );
		$this->assertStringNotContainsString( 'Selected Artist', $update['body'] );
		$this->assertStringNotContainsString( $selected['public_id'], $update['body'] );
		$this->assertSame( 'submitted', $this->stored_booking( $overlap['id'] )['status'] );
	}

	public function test_partial_competing_fanout_retries_only_the_failed_recipient(): void {
		$selected = $this->confirmed_inquiry();
		$this->inquiry( array( 'contact_email' => 'first@example.com' ) );
		$this->inquiry( array( 'contact_email' => 'second@example.com' ) );
		$source = $this->source( $selected, 'deal_confirmed' );
		$this->refuse_queue( static fn( array $input ): bool => 'second@example.com' === $input['to'] );

		$this->assertErrorCode( 'booking_message_queue_failed', $this->reconcile( $source ) );
		$this->accept_queue();
		$this->assertCompleted( $source );
		$this->assertCompleted( $source );
		$this->assertSame( array( 'first@example.com', 'second@example.com', 'second@example.com' ), array_column( $this->queued, 'to' ) );
		$this->assertCount( 2, $this->activity_rows( 'booking_message_requested' ) );
	}

	/** Process one lifecycle source with nothing replaced. */
	private function reconcile( array $source ) {
		return ( new BookingCorrespondenceAutomationService() )->reconcile_source( $source['id'] );
	}

	private function assertCompleted( array $source ): void {
		$this->assertSame( array( 'completed' => true ), $this->reconcile( $source ) );
	}

	/** An anonymous inquiry for the main room on 1 August 2030. */
	private function inquiry( array $overrides = array(), string $status = 'submitted' ): array {
		return $this->booking(
			array_merge(
				array(
					'contact_name'            => 'Band Manager',
					'contact_email'           => 'artist@example.com',
					'requested_space_key'     => 'main-room',
					'requested_start_at'      => '2030-08-01 20:00:00',
					'requested_end_at'        => '2030-08-01 23:00:00',
					'inquiry_idempotency_key' => 'receipt-' . wp_generate_uuid4(),
					'inquiry_request_hash'    => hash( 'sha256', wp_generate_uuid4() ),
				),
				$overrides
			),
			$status
		);
	}

	/** The confirmed booking that filled 8 PM to 11 PM venue time. */
	private function confirmed_inquiry(): array {
		return $this->inquiry(
			array(
				'artist_name'          => 'Selected Artist',
				'contact_email'        => 'selected@example.com',
				'space_key'            => 'main-room',
				'performance_start_at' => '2030-08-02 00:00:00',
				'performance_end_at'   => '2030-08-02 03:00:00',
			),
			'confirmed'
		);
	}

	/** Record the committed lifecycle event that automatic replies follow. */
	private function source( array $booking, string $kind ): array {
		$source = ( new BookingActivityRepository() )->append(
			array(
				'booking_id'      => $booking['id'],
				'kind'            => $kind,
				'actor_type'      => 'system',
				'idempotency_key' => $kind . ':' . $booking['id'],
				'payload'         => array( 'status' => $booking['status'] ),
			)
		);
		$this->assertNotWPError( $source );
		return $source;
	}
}

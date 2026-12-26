<?php
/**
 * Booking correspondence and reminders on real booking, membership and scheduler tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Tests inspect and damage disposable rows directly.

use DataMachine\Abilities\Publish\SendEmailQueuedAbility;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingCommunicationService;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueBookingConfig;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingCorrespondenceFixtures.php';

/**
 * Covers recipients, consent, idempotency, uncertain outcomes, reminders and reconciliation.
 *
 * @group host-sibling-plugins-gap
 */
final class BookingCommunicationTest extends BookingStateTestCase {
	use BookingCorrespondenceFixtures;

	private const UNLOCKED = 'SELECT id FROM %i WHERE id = %d FOR UPDATE NOWAIT';

	/** Second active venue member, copied on every message beside the operator. */
	private int $owner_id;
	/** Results Data Machine had already fired when the test started. */
	private int $results_before;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_correspondence( 'The Room' );
		$this->owner_id       = $this->member( 'owner@example.com' );
		$this->results_before = did_action( SendEmailQueuedAbility::RESULT_ACTION );
		$this->configure(
			array(
				'correspondence' => array(
					'version'           => 1,
					'booking_address'   => 'venue-booking@example.com',
					'reminder_policies' => array(
						'follow_up' => array(
							'version'           => 1,
							'enabled'           => true,
							'delay_minutes'     => 5,
							'expected_statuses' => array( 'under_review', 'needs_info' ),
						),
					),
				),
			)
		);
	}

	public function test_schema_indexes_durable_communication_state_and_audit_reads(): void {
		$this->assertSame( array( 'booking_id', 'is_communication', 'occurred_at', 'id' ), $this->index_columns( BookingSchema::activity_table(), 'booking_communication_occurred' ) );
		$this->assertSame( array( 'communication_intent_id', 'kind' ), $this->index_columns( BookingSchema::activity_table(), 'communication_intent_kind' ) );
		$this->assertSame( array( 'booking_id', 'status', 'intent_id' ), $this->index_columns( BookingSchema::communication_state_table(), 'booking_status_intent' ) );
	}

	public function test_immediate_request_is_durable_before_safe_data_machine_delegation(): void {
		$booking        = $this->contacted_booking();
		$stored_earlier = null;
		add_action(
			'wp_before_execute_ability',
			function () use ( &$stored_earlier, $booking ): void {
				$stored_earlier = $this->activity_kinds( $booking['id'] );
			}
		);
		$result = $this->request( $booking );

		$this->assertSame( 'queued', $result['status'] );
		$this->assertSame( array( 'booking_message_dispatching', 'booking_message_requested' ), $stored_earlier );
		$this->assertCount( 1, $this->queued );
		$message = $this->queued[0];
		$this->assertSame( 'operator@example.com,owner@example.com', $message['cc'] );
		$this->assertSame( 'Extra Chill Bookings', $message['from_name'] );
		$this->assertSame( 'Booking update', $message['subject'] );
		$this->assertSame( 'venue-booking@example.com', $message['reply_to'] );
		$this->assertStringContainsString( 'Powered by Extra Chill', $message['body'] );
		$this->assertStringNotContainsString( 'Extra Chill Bot', $message['body'] );
		$this->assertStringNotContainsString( 'Chris', $message['body'] );
		foreach ( array( 'attachments', 'credentials', 'in_reply_to', 'references' ) as $absent ) {
			$this->assertArrayNotHasKey( $absent, $message );
		}
		$this->assertArrayNotHasKey( 'message_id', $result );
		$this->assertSame( array( 'booking_message_queued', 'booking_message_dispatching', 'booking_message_requested' ), $this->activity_kinds( $booking['id'] ) );
		$stored = $this->communication_row( $result['intent_id'] );
		$this->assertSame( array( 'queued', null, (string) $result['action_id'] ), array( $stored['status'], $stored['claim_stage'], $stored['action_id'] ) );

		$mail = $this->deliver( $result['action_id'] );
		$this->assertSame( array( 'artist@example.com' ), (array) $mail['to'] );
		$this->assertSame( 'Booking update', $mail['subject'] );
		$this->assertStringContainsString( 'We would like to discuss the date.', $mail['message'] );
		$headers = implode( "\n", (array) $mail['headers'] );
		foreach ( array( 'operator@example.com', 'owner@example.com', 'Reply-To: venue-booking@example.com', 'Extra Chill Bookings', 'text/plain' ) as $expected ) {
			$this->assertStringContainsString( $expected, $headers );
		}
	}

	public function test_default_cc_uses_only_current_explicit_venue_access(): void {
		$booking     = $this->contacted_booking();
		$other_venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		$this->member( 'gardner@example.com' );
		$this->member( 'other-venue@example.com', TeamAuthorization::STATUS_ACTIVE, $other_venue, true );
		$this->member( 'revoked@example.com', TeamAuthorization::STATUS_REVOKED );
		$this->member( 'owner@example.com' );
		$this->member( '' );
		$this->member( 'artist@example.com' );
		$this->team_user( 'team-only@example.com' );

		$this->assertSame( 'queued', $this->request( $booking )['status'] );
		$this->assertSame( 'gardner@example.com,operator@example.com,owner@example.com', $this->queued[0]['cc'] );
	}

	public function test_missing_authorized_venue_recipients_fails_before_queueing(): void {
		$booking = $this->contacted_booking();
		$this->set_membership( TeamAuthorization::STATUS_REVOKED, $this->owner_id );
		$this->set_email( $this->actor_id, '' );

		$this->assertErrorCode( 'booking_correspondence_venue_recipients_unavailable', $this->request( $booking ) );
		$this->assertCount( 0, $this->queued );
		$this->assertSame( array( 'booking_message_requested' ), $this->activity_kinds( $booking['id'] ) );
	}

	public function test_delayed_message_re_resolves_membership_at_dispatch(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED, $this->owner_id );
		$this->member( 'gardner@example.com', TeamAuthorization::STATUS_ACTIVE, null, true );
		wp_set_current_user( 0 );

		$this->assertSame( 'queued', $this->service()->dispatch_reminder( $state['intent_id'] )['status'] );
		$this->assertSame( 'gardner@example.com', $this->queued[0]['cc'] );
	}

	public function test_delayed_message_without_current_venue_recipients_is_durably_suppressed(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED, $this->owner_id );

		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $state['intent_id'] )['status'] );
		$this->assertCount( 0, $this->queued );
		$this->assertSame( 'venue_recipients_unavailable', $this->suppression_reason() );
	}

	/** Operator subjects reach the queue without bypassing template body policy. */
	public function test_operator_subject_overrides_template_without_changing_body_policy(): void {
		$booking = $this->contacted_booking();
		$this->configure_correspondence(
			array(
				'templates' => array(
					'operator_message' => array(
						'version' => 2,
						'subject' => '{{artist_name}} at {{venue_name}} [{{booking_id}}]',
						'body'    => "Hello {{contact_name}},\n\n{{message}}",
					),
				),
				'from_name' => 'The Room Bookings',
				'footer'    => 'Powered by The Room on Extra Chill',
			)
		);
		$variables = array(
			'artist_name'  => 'Test Band',
			'booking_id'   => $booking['public_id'],
			'contact_name' => 'Artist Agent',
			'venue_name'   => 'The Room',
			'message'      => '<b>One pass</b> {{venue_name}}',
		);
		$preview   = ( new VenueBookingConfig() )->preview( $this->venue_id, 'operator_message', 2, $variables );
		$result    = $this->request(
			$booking,
			array(
				'template_version' => 2,
				'subject'          => 'Operator custom subject',
				'message'          => $variables['message'],
			)
		);

		$this->assertSame( 'queued', $result['status'] );
		$message = $this->queued[0];
		$this->assertSame( 'Operator custom subject', $message['subject'] );
		$this->assertSame( $preview['body'], $message['body'] );
		$this->assertSame( 'operator@example.com,owner@example.com', $message['cc'] );
		$this->assertSame( 'The Room Bookings', $message['from_name'] );
		$this->assertStringContainsString( 'Powered by The Room on Extra Chill', $message['body'] );
		$this->assertStringNotContainsString( '<b>', $message['body'] );
		$this->assertStringContainsString( '{{venue_name}}', $message['body'] );
	}

	/** Omitted subjects retain the configured template default. */
	public function test_omitted_subject_uses_the_configured_template_subject(): void {
		$input = $this->input( $this->contacted_booking()['id'] );
		unset( $input['subject'] );

		$this->assertSame( 'queued', $this->service()->request( $input, $this->actor_id )['status'] );
		$this->assertSame( 'Booking update for Test Band', $this->queued[0]['subject'] );
	}

	/** Unsafe or unbounded subjects fail before durable intent creation. */
	public function test_subject_rejects_blank_oversized_and_header_injection_input(): void {
		$booking = $this->contacted_booking();
		foreach ( array( '', str_repeat( 'a', 201 ), "Offer details\r\nBcc: attacker@example.com", '<b>Offer details</b>' ) as $index => $subject ) {
			$result = $this->request(
				$booking,
				array(
					'idempotency_key' => 'invalid-subject-' . $index,
					'subject'         => $subject,
				)
			);
			$this->assertErrorCode( 'booking_message_subject_invalid', $result );
		}
		$this->assertCount( 0, $this->queued );
		$this->assertSame( array(), $this->activity_rows() );
	}

	public function test_legacy_default_receipt_subject_upgrades_without_overwriting_custom_templates(): void {
		$config = ( new VenueBookingConfig() )->get( $this->venue_id );
		$config['correspondence']['templates']['inquiry_receipt']['subject'] = 'Booking inquiry received at {{venue_name}} [{{booking_id}}]';
		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, $config );

		$preview = ( new VenueBookingConfig() )->preview(
			$this->venue_id,
			'inquiry_receipt',
			1,
			array(
				'artist_name'    => 'Test Band',
				'booking_id'     => 'long-public-reference',
				'contact_name'   => 'Artist Agent',
				'requested_date' => 'Aug 1',
				'venue_name'     => 'The Room',
				'message'        => 'Received.',
			)
		);

		$this->assertSame( 'Booking inquiry received: Test Band at The Room - Aug 1', $preview['subject'] );
		$this->assertStringNotContainsString( 'long-public-reference', $preview['subject'] );
		$this->assertArrayNotHasKey( 'cc_address', get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true )['correspondence'] );
	}

	public function test_configured_policy_owns_schedule_and_stale_template_versions_fail_closed(): void {
		$booking = $this->contacted_booking();
		$before  = time();
		$result  = $this->remind(
			$booking,
			array(
				'template_version'  => 1,
				'send_at'           => '2035-01-01 12:00:00',
				'expected_statuses' => array( 'confirmed' ),
			)
		);
		$this->assertSame( 'scheduled', $result['status'] );
		$reminders = $this->reminders();
		$this->assertCount( 1, $reminders );
		$this->assertSame( array( $result['intent_id'] ), $reminders[0]['args'] );
		$this->assertGreaterThanOrEqual( $before + 300, $reminders[0]['time'] );
		$this->assertLessThanOrEqual( time() + 301, $reminders[0]['time'] );
		$this->assertSame( array( 'under_review', 'needs_info' ), $this->intent( $booking['id'] )['payload']['data']['expected_statuses'] );

		$other = $this->contacted_booking( 'other@example.com' );
		$stale = $this->request(
			$other,
			array(
				'recipient'        => 'other@example.com',
				'idempotency_key'  => 'stale',
				'template_version' => 99,
			)
		);
		$this->assertErrorCode( 'booking_correspondence_template_version_conflict', $stale );
		$this->assertSame( array(), $this->activity_kinds( $other['id'] ) );
	}

	public function test_policy_change_suppresses_a_scheduled_reminder(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$this->configure_correspondence(
			array(
				'reminder_policies' => array(
					'follow_up' => array(
						'version'           => 1,
						'enabled'           => false,
						'delay_minutes'     => 5,
						'expected_statuses' => array( 'under_review', 'needs_info' ),
					),
				),
			)
		);

		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $state['intent_id'] )['status'] );
		$this->assertSame( 'reminder_policy_changed', $this->service()->list_for_booking( $booking['id'], $this->actor_id )[0]['state']['reason'] );
		$this->assertCount( 0, $this->queued );
	}

	public function test_retries_are_idempotent_and_conflicting_key_reuse_is_rejected(): void {
		$booking = $this->contacted_booking();
		$first   = $this->request( $booking );

		$this->assertSame( $first, $this->request( $booking ) );
		$this->assertErrorCode( 'booking_message_idempotency_conflict', $this->request( $booking, array( 'message' => 'Different message.' ) ) );
		$this->assertErrorCode( 'booking_message_idempotency_conflict', $this->request( $booking, array( 'subject' => 'Different subject' ) ) );
		$this->assertCount( 1, $this->queued );
		$this->assertCount( 1, $this->activity_rows( 'booking_message_requested' ) );
	}

	public function test_teammate_retry_reuses_the_same_durable_intent(): void {
		$booking = $this->contacted_booking();
		$first   = $this->request( $booking );

		$this->assertSame( $first, $this->service()->request( $this->input( $booking['id'] ), $this->owner_id ) );
		$this->assertCount( 1, $this->queued );
		$public = $this->service()->list_for_booking( $booking['id'], $this->owner_id );
		$this->assertSame( 'message-1', $public[2]['idempotency_key'] );
	}

	public function test_teammate_retry_accepts_a_persisted_actor_scoped_hash(): void {
		$booking = $this->contacted_booking();
		$first   = $this->request( $booking );
		$this->store_request_hash(
			$booking['id'],
			array(
				'actor_id' => $this->actor_id,
				'request'  => $this->pre_subject_request( $booking['id'] ),
			)
		);

		$this->assertSame( $first, $this->service()->request( $this->input( $booking['id'] ), $this->owner_id ) );
		$this->assertCount( 1, $this->queued );
	}

	/** Pre-subject durable intent hashes remain retryable. */
	public function test_retry_accepts_a_persisted_pre_subject_hash(): void {
		$booking = $this->contacted_booking();
		$first   = $this->request( $booking );
		$this->store_request_hash( $booking['id'], $this->pre_subject_request( $booking['id'] ) );

		$this->assertSame( $first, $this->request( $booking ) );
		$this->assertCount( 1, $this->queued );
	}

	public function test_concurrent_retry_observes_dispatch_claim_without_duplicate_queueing(): void {
		$booking   = $this->contacted_booking();
		$reentrant = null;
		add_action(
			'wp_before_execute_ability',
			function () use ( &$reentrant, $booking ): void {
				$reentrant = $this->request( $booking );
			}
		);

		$this->assertSame( 'queued', $this->request( $booking )['status'] );
		$this->assertSame( 'reconciliation_required', $reentrant['status'] );
		$this->assertCount( 1, $this->queued );
	}

	public function test_failed_queue_remains_visible_and_retryable(): void {
		$booking = $this->contacted_booking();
		$this->refuse_queue();
		$this->assertErrorCode( 'booking_message_queue_failed', $this->request( $booking ) );
		$this->assertSame( 'email_queue_failed', $this->stored_data( 'booking_message_failed' )['error'] );
		$this->assertSame( 'failed', $this->communication_row( $this->intent( $booking['id'] )['id'] )['status'] );

		$this->accept_queue();
		$this->assertSame( 'queued', $this->request( $booking )['status'] );
		$this->assertCount( 2, $this->queued );
		$this->assertContains( 'booking_message_failed', $this->activity_kinds( $booking['id'] ) );
	}

	public function test_immediate_retry_limit_rejects_a_fourth_delivery_attempt(): void {
		$booking = $this->contacted_booking();
		$this->refuse_queue();
		for ( $attempt = 1; $attempt <= BookingCommunicationService::MAX_ATTEMPTS; ++$attempt ) {
			$this->assertErrorCode( 'booking_message_queue_failed', $this->request( $booking ) );
		}
		$this->assertErrorCode( 'booking_message_retry_limit_exceeded', $this->request( $booking ) );
		$this->assertCount( BookingCommunicationService::MAX_ATTEMPTS, $this->queued );
		$this->assertCount( BookingCommunicationService::MAX_ATTEMPTS, $this->activity_rows( 'booking_message_dispatching' ) );
		$this->assertCount( BookingCommunicationService::MAX_ATTEMPTS, $this->activity_rows( 'booking_message_failed' ) );
	}

	public function test_reminder_retry_limit_suppresses_a_fourth_schedule_attempt(): void {
		$booking = $this->contacted_booking();
		$calls   = 0;
		$this->intercept_reminder_schedule(
			static function () use ( &$calls ): int {
				++$calls;
				return 0;
			}
		);
		for ( $attempt = 1; $attempt <= BookingCommunicationService::MAX_ATTEMPTS; ++$attempt ) {
			$this->assertErrorCode( 'booking_reminder_schedule_failed', $this->remind( $booking ) );
		}
		$this->assertSame( 'suppressed', $this->remind( $booking )['status'] );
		$this->assertSame( BookingCommunicationService::MAX_ATTEMPTS, $calls );
		$this->assertSame( 'retry_limit_exceeded', $this->suppression_reason() );
	}

	public function test_uncertain_queue_outcome_is_never_replayed_blindly(): void {
		$booking = $this->contacted_booking();
		$this->crash_after_queueing();
		$this->assertErrorCode( 'booking_message_delivery_uncertain', $this->request( $booking ) );
		$this->stop_crashing();

		$this->assertSame( 'reconciliation_required', $this->request( $booking )['status'] );
		$this->assertCount( 1, $this->queued );
		$this->assertCount( 1, $this->scheduled_actions( SendEmailQueuedAbility::WORKER_HOOK ) );
	}

	public function test_crash_persisting_queue_receipt_is_reconciliation_required(): void {
		$booking = $this->contacted_booking();
		$this->fail_activity( 'booking_message_queued' );
		$this->assertErrorCode( 'booking_activity_write_failed', $this->request( $booking ) );
		$this->clear_interceptors();

		$this->assertSame( 'reconciliation_required', $this->request( $booking )['status'] );
		$this->assertCount( 1, $this->queued );
	}

	public function test_success_without_queue_receipt_is_not_replayed(): void {
		$booking = $this->contacted_booking();
		// Data Machine reports success for any non-zero scheduler answer.
		add_filter( 'pre_as_enqueue_async_action', static fn(): int => -1, 20 );
		$this->assertErrorCode( 'booking_message_delivery_uncertain', $this->request( $booking ) );
		$this->assertSame( 'reconciliation_required', $this->request( $booking )['status'] );
		$this->assertCount( 1, $this->queued );
	}

	public function test_sent_result_settles_a_message_whose_receipt_was_lost(): void {
		$booking = $this->contacted_booking();
		$intent  = $this->uncertain_message( $booking );
		$this->assertSame( $this->correlation( $intent['id'] ), $this->queued[0]['correlation'] );
		$action = $this->worker_actions()[0];
		$this->assertStringNotContainsString( 'booking_communication', wp_json_encode( $action['args'] ) );

		$this->deliver( $action['id'] );

		$stored = $this->communication_row( $intent['id'] );
		$this->assertSame( array( 'queued', null, (string) $action['id'] ), array( $stored['status'], $stored['claim_stage'], $stored['action_id'] ) );
		$marker = $this->stored_data( 'booking_message_queued' );
		$this->assertSame( array( true, 'sent' ), array( $marker['reconciled'], $marker['queue_result'] ) );
		$this->assertSame( 'queued', $this->request( $booking )['status'] );
		$this->assertCount( 1, $this->queued );
		$this->assertErrorCode( 'booking_message_reconciliation_not_required', $this->service()->reconcile( $intent['id'], $this->actor_id ) );
	}

	public function test_failed_result_makes_a_lost_message_retryable_within_the_attempt_limit(): void {
		$booking             = $this->contacted_booking();
		$this->mail_accepted = false;
		for ( $attempt = 1; $attempt <= BookingCommunicationService::MAX_ATTEMPTS; ++$attempt ) {
			$intent = $this->uncertain_message( $booking );
			$this->assertSame( $this->correlation( $intent['id'], $attempt ), end( $this->queued )['correlation'] );
			$this->exhaust_delivery();

			$this->assertSame( 'failed', $this->communication_row( $intent['id'] )['status'] );
			$this->assertCount( $attempt, $this->activity_rows( 'booking_message_failed' ) );
			$marker = $this->stored_data( 'booking_message_failed' );
			$this->assertSame( array( true, true, 'failed', $attempt ), array( $marker['retryable'], $marker['reconciled'], $marker['queue_result'], $marker['attempt'] ) );
			$this->assertNotSame( '', $marker['error'] );
		}
		$this->assertErrorCode( 'booking_message_retry_limit_exceeded', $this->request( $booking ) );
		$this->assertCount( BookingCommunicationService::MAX_ATTEMPTS, $this->queued );
		$public = wp_json_encode( $this->service()->list_for_booking( $booking['id'], $this->actor_id ) );
		foreach ( array( 'queue_result', 'reconciled', 'retryable', 'email_send_failed' ) as $private_key ) {
			$this->assertStringNotContainsString( $private_key, $public );
		}
	}

	public function test_result_settles_a_reminder_whose_queue_receipt_was_lost(): void {
		$state = $this->remind( $this->contacted_booking() );
		$this->crash_after_queueing();
		$this->assertErrorCode( 'booking_message_delivery_uncertain', $this->service()->dispatch_reminder( $state['intent_id'] ) );
		$this->stop_crashing();

		$this->deliver( $this->worker_actions()[0]['id'] );
		$this->assertSame( 'queued', $this->communication_row( $state['intent_id'] )['status'] );
	}

	public function test_result_arriving_before_the_receipt_is_stored_is_kept(): void {
		$deliver = function ( string $name ): void {
			if ( 'datamachine/send-email-queued' === $name ) {
				$this->mail_accepted ? $this->deliver( array_slice( $this->worker_actions(), -1 )[0]['id'] ) : $this->exhaust_delivery();
			}
		};
		add_action( 'wp_after_execute_ability', $deliver );

		$this->assertSame( 'queued', $this->request( $this->contacted_booking() )['status'] );
		$this->assertCount( 1, $this->activity_rows( 'booking_message_queued' ) );

		$this->mail_accepted = false;
		$this->assertErrorCode( 'booking_message_queue_failed', $this->request( $this->contacted_booking() ) );
		$this->assertCount( 1, $this->activity_rows( 'booking_message_queued' ) );
		$this->assertCount( 1, $this->activity_rows( 'booking_message_failed' ) );
	}

	public function test_duplicate_results_settle_a_message_once(): void {
		$intent  = $this->uncertain_message( $this->contacted_booking() );
		$results = array();
		add_action(
			SendEmailQueuedAbility::RESULT_ACTION,
			static function ( ...$result ) use ( &$results ): void {
				$results[] = $result;
			},
			10,
			3
		);
		$this->deliver( $this->worker_actions()[0]['id'] );
		$this->assertCount( 1, $results );
		$settled = $this->communication_row( $intent['id'] );
		$rows    = $this->activity_rows();
		$this->assertSame( 'queued', $settled['status'] );

		$this->fire_result( ...$results[0] );
		$this->fire_result( 'failed', $results[0][1] );
		$this->assertSame( $settled, $this->communication_row( $intent['id'] ) );
		$this->assertSame( $rows, $this->activity_rows() );
	}

	public function test_unrelated_results_change_nothing(): void {
		$booking = $this->contacted_booking();
		$intent  = $this->uncertain_message( $booking );
		$other   = ( new BookingActivityRepository() )->append(
			array(
				'booking_id' => $booking['id'],
				'kind'       => 'booking_note_added',
			)
		);
		$rows    = $this->activity_rows();
		$state   = $this->communication_row( $intent['id'] );

		foreach ( array(
			array( 'newsletter_id' => $intent['id'] ),
			array( 'booking_communication_intent_id' => $intent['id'] ),
			$this->correlation( $intent['id'], 2 ),
			$this->correlation( $other['id'] ),
			$this->correlation( $other['id'] + 1000 ),
		) as $correlation ) {
			$this->fire_result( 'sent', $correlation );
			$this->fire_result( 'failed', $correlation );
		}
		$this->fire_result( 'deferred', $this->correlation( $intent['id'] ) );
		$this->assertSame( $rows, $this->activity_rows() );
		$this->assertSame( $state, $this->communication_row( $intent['id'] ) );
	}

	public function test_result_for_an_already_settled_message_changes_nothing(): void {
		$result              = $this->request( $this->contacted_booking() );
		$settled             = $this->communication_row( $result['intent_id'] );
		$this->mail_accepted = false;
		$this->exhaust_delivery();

		$this->assertSame( 1, did_action( SendEmailQueuedAbility::RESULT_ACTION ) - $this->results_before );
		$this->assertSame( $settled, $this->communication_row( $result['intent_id'] ) );
		$this->assertSame( array(), $this->activity_rows( 'booking_message_failed' ) );
	}

	public function test_result_takes_the_membership_and_booking_locks(): void {
		$this->uncertain_message( $this->contacted_booking() );
		$this->queries = array();
		$this->deliver( $this->worker_actions()[0]['id'] );

		$locks = array_values( preg_grep( '/ FOR UPDATE$/', $this->queries ) );
		$this->assertCount( 2, $locks );
		$this->assertStringContainsString( TeamMembershipRepository::table(), $locks[0] );
		$this->assertMatchesRegularExpression( $this->booking_lock_pattern(), $locks[1] );
	}

	public function test_result_that_cannot_be_stored_is_logged_and_leaves_the_claim(): void {
		$intent = $this->uncertain_message( $this->contacted_booking() );
		$logged = array();
		add_action(
			'datamachine_log',
			static function ( $level, $message, $context = array() ) use ( &$logged ): void {
				if ( 'error' === $level ) {
					$logged[] = $context;
				}
			},
			10,
			3
		);
		$this->fail_state_update( 'queued' );
		$this->deliver( $this->worker_actions()[0]['id'] );
		$this->clear_interceptors();

		$this->assertSame( 'booking_communication_state_write_failed', $logged[0]['error'] );
		$this->assertSame( 'dispatching', $this->communication_row( $intent['id'] )['status'] );
		$this->assertSame( array(), $this->activity_rows( 'booking_message_queued' ) );
	}

	public function test_reconciling_a_queued_message_reports_that_no_result_has_arrived(): void {
		$intent = $this->uncertain_message( $this->contacted_booking() );
		$rows   = $this->activity_rows();
		$result = $this->service()->reconcile( $intent['id'], $this->actor_id );

		$this->assertSame( 'reconciliation_required', $result['status'] );
		$this->assertSame( 'not_received', $result['queue_result'] );
		$this->assertStringContainsString( 'No delivery result has arrived', $result['message'] );
		$this->assertSame( $rows, $this->activity_rows() );
	}

	public function test_operator_recovers_only_live_reminder_schedule_evidence(): void {
		$booking = $this->contacted_booking();
		$intent  = $this->uncertain_reminder( $booking );
		$result  = $this->service()->reconcile( $intent['id'], $this->actor_id );
		$this->assertSame( 'scheduled', $result['status'] );
		$this->assertSame( $this->reminders()[0]['id'], $result['action_id'] );
		$this->assertSame( 'pending', $this->stored_data( 'booking_reminder_scheduled' )['scheduler_status'] );
	}

	public function test_reconciliation_does_not_infer_replay_from_absent_or_terminal_evidence(): void {
		foreach ( array( 'none', 'terminal' ) as $evidence ) {
			$booking = $this->contacted_booking();
			$intent  = $this->uncertain_reminder( $booking );
			$action  = array_slice( $this->reminders(), -1 )[0]['id'];
			if ( 'none' === $evidence ) {
				ActionScheduler::store()->delete_action( $action );
			} else {
				ActionScheduler::store()->mark_complete( $action );
			}
			$result = $this->service()->reconcile( $intent['id'], $this->actor_id );
			$this->assertSame( 'reconciliation_required', $result['status'] );
			$this->assertSame( $evidence, $result['scheduler_evidence'] );
		}
		$this->assertSame( array(), $this->activity_rows( 'booking_reminder_scheduled' ) );
	}

	public function test_reconciliation_rejects_ambiguous_reminder_evidence(): void {
		$intent = $this->uncertain_reminder( $this->contacted_booking() );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, BookingCommunicationService::REMINDER_HOOK, array( $intent['id'] ), BookingCommunicationService::SCHEDULER_GROUP );
		$this->assertErrorCode( 'booking_message_reconciliation_ambiguous', $this->service()->reconcile( $intent['id'], $this->actor_id ) );
		$this->assertSame( array(), $this->activity_rows( 'booking_reminder_scheduled' ) );
	}

	public function test_reconciliation_reauthorizes_internal_operator_under_lock(): void {
		$intent = $this->uncertain_reminder( $this->contacted_booking() );
		$this->revoke_before_next_transaction();

		$this->assertErrorCode( 'venue_action_forbidden', $this->service()->reconcile( $intent['id'], $this->actor_id ) );
		$this->assertSame( array(), $this->activity_rows( 'booking_reminder_scheduled' ) );
	}

	public function test_state_read_failure_fails_closed_without_duplicate_delivery(): void {
		$booking = $this->contacted_booking();
		$this->request( $booking );
		$this->fail_query( '/^SELECT \* FROM ' . BookingSchema::activity_table() . ' WHERE booking_id = \d+ AND idempotency_key = /' );
		$this->assertErrorCode( 'booking_activity_read_failed', $this->request( $booking ) );
		$this->assertCount( 1, $this->queued );
	}

	public function test_queued_projection_failure_rolls_back_receipt_and_preserves_claim(): void {
		$booking = $this->contacted_booking();
		$this->fail_state_update( 'queued' );
		$this->assertErrorCode( 'booking_communication_state_write_failed', $this->request( $booking ) );
		$this->clear_interceptors();
		$this->assertSame( array( 'booking_message_dispatching', 'booking_message_requested' ), $this->activity_kinds( $booking['id'] ) );
		$this->assertSame( 'reconciliation_required', $this->request( $booking )['status'] );
		$this->assertCount( 1, $this->queued );
	}

	public function test_failed_projection_failure_rolls_back_failure_marker_and_preserves_claim(): void {
		$booking = $this->contacted_booking();
		$this->refuse_queue();
		$this->fail_state_update( 'failed' );
		$this->assertErrorCode( 'booking_communication_state_write_failed', $this->request( $booking ) );
		$this->assertSame( array( 'booking_message_dispatching', 'booking_message_requested' ), $this->activity_kinds( $booking['id'] ) );
	}

	public function test_locked_reminder_projection_failure_rolls_back_receipt_but_commits_claim(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$this->fail_state_update( 'queued' );
		$this->assertErrorCode( 'booking_communication_state_write_failed', $this->service()->dispatch_reminder( $state['intent_id'] ) );
		$this->clear_interceptors();
		$this->assertSame( array( 'booking_message_dispatching', 'booking_reminder_scheduled', 'booking_reminder_scheduling', 'booking_message_requested' ), $this->activity_kinds( $booking['id'] ) );
		$this->assertSame( 'dispatching', $this->communication_row( $state['intent_id'] )['claim_stage'] );
		$this->assertSame( 'reconciliation_required', $this->service()->dispatch_reminder( $state['intent_id'] )['status'] );
		$this->assertCount( 1, $this->queued );
	}

	public function test_authorization_is_rechecked_under_membership_lock(): void {
		$booking = $this->contacted_booking();
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $this->request( $booking ) );
		$this->assertCount( 0, $this->queued );
		$this->assertSame( array(), $this->activity_rows() );
	}

	public function test_recipient_is_exactly_booking_scoped(): void {
		$booking = $this->contacted_booking();
		$this->contacted_booking( 'other@example.com' );
		$this->assertErrorCode( 'booking_message_recipient_forbidden', $this->request( $booking, array( 'recipient' => 'other@example.com' ) ) );
		$this->assertSame( array(), $this->activity_rows() );
	}

	public function test_scheduled_reminder_is_idempotent_and_stale_status_is_suppressed(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$this->assertSame( 'scheduled', $state['status'] );
		$this->assertSame( $state, $this->remind( $booking ) );
		$this->assertCount( 1, $this->reminders() );

		$this->set_booking( $booking['id'], array( 'status' => 'confirmed' ) );
		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $state['intent_id'] )['status'] );
		$this->assertSame( 'booking_status_changed', $this->suppression_reason() );
		$this->assertCount( 0, $this->queued );
	}

	public function test_reminder_rechecks_raced_booking_change_under_lock(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$raced   = false;
		$this->before_query(
			$this->booking_lock_pattern(),
			function () use ( $booking, &$raced ): void {
				$raced = true;
				$this->set_booking(
					$booking['id'],
					array(
						'status'  => 'needs_info',
						'version' => 2,
					)
				);
			}
		);

		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $state['intent_id'] )['status'] );
		$this->assertTrue( $raced );
		$this->assertSame( 'booking_status_changed', $this->suppression_reason() );
		$this->assertCount( 0, $this->queued );
	}

	public function test_reminder_history_error_under_lock_fails_closed(): void {
		$booking       = $this->contacted_booking();
		$state         = $this->remind( $booking );
		$this->queries = array();
		$this->fail_query( '/^SELECT \* FROM ' . BookingSchema::communication_state_table() . ' /' );

		$this->assertErrorCode( 'booking_communication_state_read_failed', $this->service()->dispatch_reminder( $state['intent_id'] ) );
		$this->assertSame( 1, $this->sent( $this->booking_lock_pattern() ) );
		$this->assertSame( 1, $this->sent( '/^ROLLBACK$/' ) );
		$this->assertCount( 0, $this->queued );
	}

	public function test_reminder_keeps_booking_lock_through_queue_receipt(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$session = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$session->suppress_errors( true );
		$probe  = $session->prepare( self::UNLOCKED, BookingSchema::bookings_table(), $booking['id'] );
		$during = 'queue not reached';
		add_action(
			'wp_before_execute_ability',
			static function () use ( $session, $probe, &$during ): void {
				$during = $session->get_var( $probe );
			}
		);
		$this->assertSame( (string) $booking['id'], $session->get_var( $probe ) );

		$result = $this->service()->dispatch_reminder( $state['intent_id'] );
		$after  = $session->get_var( $probe );
		$session->close();
		$this->assertSame( 'queued', $result['status'] );
		$this->assertNull( $during, 'Another session cannot lock the booking while its reminder is queued.' );
		$this->assertSame( (string) $booking['id'], $after );
	}

	public function test_schedule_failure_is_durable_and_retryable(): void {
		$booking = $this->contacted_booking();
		$refuse  = $this->intercept_reminder_schedule( '__return_zero' );
		$this->assertErrorCode( 'booking_reminder_schedule_failed', $this->remind( $booking ) );
		$this->assertContains( 'booking_message_failed', $this->activity_kinds( $booking['id'] ) );
		$this->assertCount( 0, $this->queued );

		remove_filter( 'pre_as_schedule_single_action', $refuse );
		$this->assertSame( 'scheduled', $this->remind( $booking )['status'] );
		$this->assertCount( 1, $this->reminders() );
	}

	public function test_booking_change_cancels_and_suppresses_pending_reminders(): void {
		$booking  = $this->contacted_booking();
		$reminder = $this->remind( $booking, array( 'idempotency_key' => 'reminder' ) );

		$this->assertTrue( $this->service()->suppress_pending_reminders( $booking['id'], 'booking_status_changed' ) );
		$this->assertSame( array( $reminder['action_id'] ), $this->cancelled() );
		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $reminder['intent_id'] )['status'] );
	}

	public function test_suppression_append_failure_prevents_physical_cancellation(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$this->fail_activity( 'booking_reminder_suppressed' );

		$this->assertErrorCode( 'booking_activity_write_failed', $this->service()->suppress_pending_reminders( $booking['id'], 'booking_status_changed' ) );
		$this->assertSame( array(), $this->cancelled() );
		$this->assertSame( 'scheduled', $this->communication_row( $state['intent_id'] )['status'] );
	}

	public function test_durable_suppression_survives_physical_cancel_failure(): void {
		$booking = $this->contacted_booking();
		$state   = $this->remind( $booking );
		$seen    = array();
		add_action(
			'action_scheduler_canceled_action',
			function () use ( &$seen, $booking ): void {
				$seen = $this->activity_kinds( $booking['id'] );
				throw new RuntimeException( 'Cancel failed.' );
			}
		);
		$this->assertTrue( $this->service()->suppress_pending_reminders( $booking['id'], 'booking_status_changed' ) );
		$this->assertContains( 'booking_reminder_suppressed', $seen );
		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $state['intent_id'] )['status'] );
	}

	public function test_suppression_uses_finite_keyset_batches_and_schedules_continuation(): void {
		$booking = $this->contacted_booking();
		$batch   = BookingCommunicationService::SUPPRESSION_BATCH_SIZE;
		$total   = $batch + 2;
		for ( $index = 0; $index < $total; ++$index ) {
			$this->assertSame( 'scheduled', $this->remind( $booking, array( 'idempotency_key' => 'batch-' . $index ) )['status'] );
		}
		$this->queries = array();

		$this->assertTrue( $this->service()->suppress_pending_reminders( $booking['id'], 'booking_status_changed' ) );
		$this->assertCount( $batch, $this->cancelled() );
		$continuations = $this->scheduled_actions( BookingCommunicationService::SUPPRESSION_HOOK );
		$this->assertCount( 1, $continuations );
		$cursor = (int) $this->intent( $booking['id'], 'batch-' . ( $batch - 1 ) )['id'];
		$this->assertSame( array( $booking['id'], 'booking_status_changed', $cursor ), $continuations[0]['args'] );

		do_action_ref_array( BookingCommunicationService::SUPPRESSION_HOOK, $continuations[0]['args'] );
		$this->assertCount( $total, $this->cancelled() );
		$this->assertCount( 1, $this->scheduled_actions( BookingCommunicationService::SUPPRESSION_HOOK ) );
		foreach ( array( 0, $cursor ) as $after ) {
			$this->assertSame( 1, $this->sent( '/s\.intent_id > ' . $after . ' ORDER BY s\.intent_id ASC LIMIT ' . ( $batch + 1 ) . '$/' ) );
		}
	}

	public function test_contradictory_history_fails_closed_without_requeueing(): void {
		$booking = $this->contacted_booking();
		$state   = $this->request( $booking );
		$this->append(
			$booking['id'],
			'booking_message_failed',
			array(
				'intent_id' => $state['intent_id'],
				'stage'     => 'queue',
				'status'    => 'failed',
			)
		);
		$this->assertErrorCode( 'booking_communication_state_invalid', $this->request( $booking ) );
		$this->assertCount( 1, $this->queued );
	}

	public function test_receipt_reconstruction_rejects_wrong_stage_and_action_identity(): void {
		$cases = array(
			array( 'scheduled', null, 501, '501' ),
			array( 'queued', null, 0, '0' ),
			array( 'queued', null, 501, '502' ),
			array( 'queued', 'sent', 501, '501' ),
		);
		foreach ( $cases as $index => list( $stage, $status, $action_id, $external_id ) ) {
			$booking = $this->contacted_booking();
			$intent  = $this->uncertain_message( $booking );
			$payload = array(
				'intent_id' => $intent['id'],
				'stage'     => $stage,
				'attempt'   => 1,
				'action_id' => $action_id,
			);
			$this->append( $booking['id'], 'booking_message_queued', null === $status ? $payload : $payload + array( 'status' => $status ), $external_id );
			$this->assertErrorCode( 'booking_communication_state_invalid', $this->request( $booking ), 'Malformed case ' . $index );
		}
	}

	public function test_lifecycle_and_contact_changes_suppress_reminders(): void {
		$booking   = $this->contacted_booking();
		$lifecycle = $this->remind( $booking, array( 'idempotency_key' => 'lifecycle' ) );
		$this->assertSame( 'needs_info', $this->ask_for_information( $booking['id'] )['status'] );
		$this->assertSame( 'suppressed', $this->communication_row( $lifecycle['intent_id'] )['status'] );
		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $lifecycle['intent_id'] )['status'] );

		$contact = $this->remind( $booking, array( 'idempotency_key' => 'contact' ) );
		$this->assertSame( 'scheduled', $contact['status'] );
		$this->assertSame( 'new@example.com', $this->correct_contact( $booking['id'], 'new@example.com' )['contact_email'] );
		$this->assertSame( 'suppressed', $this->communication_row( $contact['intent_id'] )['status'] );
		$this->assertSame( 'suppressed', $this->service()->dispatch_reminder( $contact['intent_id'] )['status'] );
		$this->assertCount( 0, $this->queued );
	}

	public function test_lifecycle_and_contact_mutations_propagate_suppression_failure(): void {
		$booking = $this->contacted_booking();
		$this->remind( $booking );
		$this->fail_activity( 'booking_reminder_suppressed' );

		$transition = $this->assertErrorCode( 'booking_activity_write_failed', $this->ask_for_information( $booking['id'] ) );
		$this->assertTrue( $transition->get_error_data()['booking_committed'] );
		$this->assertSame( 'needs_info', $this->stored_booking( $booking['id'] )['status'] );

		$contact = $this->assertErrorCode( 'booking_activity_write_failed', $this->correct_contact( $booking['id'], 'changed@example.com' ) );
		$this->assertTrue( $contact->get_error_data()['booking_committed'] );
		$this->assertSame( 'changed@example.com', $this->stored_booking( $booking['id'] )['contact_email'] );
	}

	public function test_large_history_uses_bounded_state_reads_and_keeps_public_page_at_200_rows(): void {
		global $wpdb;
		$booking = $this->contacted_booking();
		for ( $index = 0; $index < 70; ++$index ) {
			$this->assertSame( 'queued', $this->request( $booking, array( 'idempotency_key' => 'history-' . $index ) )['status'] );
		}
		$pending = array();
		for ( $index = 0; $index < 3; ++$index ) {
			$pending[] = $this->remind( $booking, array( 'idempotency_key' => 'pending-' . $index ) )['intent_id'];
		}
		$note = $wpdb->prepare( "(%d, 'booking_note_added', 'system', 0, %s, '2035-01-01 00:00:00', '2035-01-01 00:00:00')", $booking['id'], '{"version":1,"data":{}}' );
		$this->assertSame( 1000, $wpdb->query( 'INSERT INTO ' . BookingSchema::activity_table() . ' (booking_id, kind, actor_type, is_communication, payload, occurred_at, created_at) VALUES ' . implode( ', ', array_fill( 0, 1000, $note ) ) ) );

		$this->queries = array();
		$this->assertTrue( $this->service()->suppress_pending_reminders( $booking['id'], 'booking_status_changed' ) );
		$this->assertSame( 3, $this->sent( '/^SELECT COUNT\(\*\) FROM ' . BookingSchema::activity_table() . ' WHERE communication_intent_id = /' ) );
		$this->assertLessThanOrEqual( 4, $this->sent( '/^SELECT .* FROM ' . BookingSchema::communication_state_table() . ' /' ) );
		$this->assertCount( 3, $this->cancelled() );

		$public = $this->service()->list_for_booking( $booking['id'], $this->actor_id );
		$this->assertCount( 200, $public );
		$this->assertSame( 1, $this->sent( '/is_communication = 1 ORDER BY occurred_at DESC, id DESC LIMIT 200$/' ) );
		$this->assertSame( $pending[2], $public[0]['state']['intent_id'] );
		$this->assertNotContains( 'booking_note_added', array_column( $public, 'kind' ) );
		$this->assertSame( array( 'activity_id', 'booking_id', 'idempotency_key', 'kind', 'direction', 'channel', 'occurred_at', 'message', 'state' ), array_keys( $public[0] ) );
	}

	public function test_public_presenter_has_exact_allowlisted_shape_without_private_metadata(): void {
		$booking = $this->contacted_booking();
		$this->request( $booking );
		$public    = $this->service()->list_for_booking( $booking['id'], $this->actor_id );
		$request   = $public[2];
		$state     = $public[0];
		$top_level = array( 'activity_id', 'booking_id', 'idempotency_key', 'kind', 'direction', 'channel', 'occurred_at', 'message', 'state' );
		$this->assertSame( $top_level, array_keys( $request ) );
		$this->assertSame( $top_level, array_keys( $state ) );
		$this->assertSame( array( 'template', 'recipient', 'subject', 'message', 'reply_to', 'send_at' ), array_keys( $request['message'] ) );
		$this->assertNull( $request['state'] );
		$this->assertNull( $state['message'] );
		$this->assertSame( 'message-1', $request['idempotency_key'] );
		$this->assertNull( $state['idempotency_key'] );
		$this->assertSame( array( 'intent_id', 'status', 'reason' ), array_keys( $state['state'] ) );
		$encoded = wp_json_encode( $public );
		foreach ( array( 'request_hash', 'booking_version', 'expected_statuses', 'template_version', 'config_revision', 'reminder_policy_version', 'external_id', 'actor_id', 'actor_type', 'created_at', 'mail_site_id', 'from_name', 'identity', '"cc"', 'action_id', 'attempt', 'retryable', 'scheduler_status' ) as $private_key ) {
			$this->assertStringNotContainsString( $private_key, $encoded );
		}
	}

	public function test_read_model_reauthorizes_under_lock_and_abilities_are_strict(): void {
		$booking = $this->contacted_booking();
		$this->request( $booking );
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $this->service()->list_for_booking( $booking['id'], $this->actor_id ) );

		foreach ( array( 'extrachill/send-booking-message', 'extrachill/list-booking-communications', 'extrachill/reconcile-booking-message' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertInstanceOf( WP_Ability::class, $ability, $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'] );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		}
		$items = wp_get_ability( 'extrachill/list-booking-communications' )->get_output_schema()['items'];
		$this->assertFalse( $items['additionalProperties'] );
		$this->assertFalse( $items['properties']['message']['additionalProperties'] );
		$this->assertFalse( $items['properties']['state']['additionalProperties'] );
		$properties = wp_get_ability( 'extrachill/send-booking-message' )->get_input_schema()['properties'];
		foreach ( array( 'attachments', 'from_email', 'in_reply_to' ) as $absent ) {
			$this->assertArrayNotHasKey( $absent, $properties );
		}
	}

	/** The production service with nothing replaced. */
	private function service(): BookingCommunicationService {
		return new BookingCommunicationService();
	}

	private function contacted_booking( string $email = 'artist@example.com' ): array {
		return $this->booking(
			array(
				'contact_name'  => 'Artist Agent',
				'contact_email' => $email,
			),
			'under_review'
		);
	}

	private function input( int $booking_id, array $overrides = array() ): array {
		return array_merge(
			array(
				'booking_id'        => $booking_id,
				'idempotency_key'   => 'message-1',
				'template'          => 'operator_message',
				'recipient'         => 'artist@example.com',
				'subject'           => 'Booking update',
				'message'           => 'We would like to discuss the date.',
				'reply_to'          => 'bookings@extrachill.com',
				'expected_statuses' => array(),
			),
			$overrides
		);
	}

	/** Send an operator message as the venue operator. */
	private function request( array $booking, array $overrides = array() ) {
		return $this->service()->request( $this->input( $booking['id'], $overrides ), $this->actor_id );
	}

	/** Request the follow-up reminder that the venue's policy delays. */
	private function remind( array $booking, array $overrides = array() ) {
		return $this->request( $booking, array_merge( array( 'template' => 'follow_up' ), $overrides ) );
	}

	/** Leave an operator message claimed but with an unknown queue outcome. */
	private function uncertain_message( array $booking ): array {
		$this->crash_after_queueing();
		$this->assertErrorCode( 'booking_message_delivery_uncertain', $this->request( $booking ) );
		$this->stop_crashing();
		return $this->intent( $booking['id'] );
	}

	/** Lose the outcome right after Action Scheduler stored the reminder. */
	private function uncertain_reminder( array $booking ): array {
		$crash = static function (): void {
			throw new Error( 'Crash after an unknowable schedule boundary.' );
		};
		add_action( 'action_scheduler_stored_action', $crash );
		$this->assertErrorCode( 'booking_reminder_schedule_uncertain', $this->remind( $booking ) );
		remove_action( 'action_scheduler_stored_action', $crash );
		return $this->intent( $booking['id'] );
	}

	/** The correlation Booking attaches to one claim of a message. */
	private function correlation( int $intent_id, int $attempt = 1 ): array {
		return array(
			'booking_communication_intent_id' => $intent_id,
			'booking_communication_attempt'   => $attempt,
		);
	}

	/** Report a final outcome the way Data Machine's worker does. */
	private function fire_result( string $status, array $correlation, array $meta = array() ): void {
		do_action( SendEmailQueuedAbility::RESULT_ACTION, $status, $correlation, $meta + array( 'action_id' => 501 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Data Machine's own hook.
	}

	/** Actions waiting for, or finished by, Data Machine's mail worker. */
	private function worker_actions(): array {
		return $this->scheduled_actions( SendEmailQueuedAbility::WORKER_HOOK );
	}

	/** Run the newest queued email and Data Machine's own retries until it gives up. */
	private function exhaust_delivery(): void {
		$runs = 0;
		do {
			$action = array_slice( $this->worker_actions(), -1 )[0];
			if ( 'pending' !== $action['status'] ) {
				break;
			}
			$this->deliver( $action['id'] );
		} while ( ++$runs < 5 );
		$this->assertSame( 3, $runs, 'Data Machine makes three delivery attempts.' );
	}

	/** Answer reminder scheduling in place of Action Scheduler. */
	private function intercept_reminder_schedule( callable $answer ): Closure {
		$filter = static fn( $pre, $time, $hook ) => BookingCommunicationService::REMINDER_HOOK === $hook ? $answer() : $pre;
		add_filter( 'pre_as_schedule_single_action', $filter, 10, 3 );
		return $filter;
	}

	private function reminders(): array {
		return $this->scheduled_actions( BookingCommunicationService::REMINDER_HOOK );
	}

	/** Reminder action IDs Action Scheduler has cancelled. */
	private function cancelled(): array {
		return array_column( array_filter( $this->reminders(), static fn( array $action ): bool => 'canceled' === $action['status'] ), 'id' );
	}

	/** Payload data of the newest stored activity of one kind. */
	private function stored_data( string $kind ): array {
		$rows = $this->activity_rows( $kind );
		return json_decode( end( $rows )['payload'], true )['data'];
	}

	private function suppression_reason(): string {
		return $this->stored_data( 'booking_reminder_suppressed' )['reason'];
	}

	private function fail_state_update( string $status ): void {
		$this->fail_query( '/^UPDATE `' . BookingSchema::communication_state_table() . "` SET `status` = '" . $status . "'/" );
	}

	private function booking_lock_pattern(): string {
		return '/^SELECT \* FROM ' . BookingSchema::bookings_table() . ' WHERE id = \d+ .*FOR UPDATE$/';
	}

	private function configure_correspondence( array $changes ): void {
		$this->configure( array( 'correspondence' => array_merge( get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true )['correspondence'], $changes ) ) );
	}

	private function append( int $booking_id, string $kind, array $payload, ?string $external_id = null ): void {
		$this->assertNotWPError( ( new BookingActivityRepository() )->append( compact( 'booking_id', 'kind', 'payload', 'external_id' ) ) );
	}

	private function ask_for_information( int $booking_id ) {
		return wp_get_ability( 'extrachill/transition-venue-booking' )->execute(
			array(
				'booking_id'       => $booking_id,
				'to_status'        => 'needs_info',
				'expected_version' => 1,
			)
		);
	}

	private function correct_contact( int $booking_id, string $email ) {
		return wp_get_ability( 'extrachill/correct-venue-booking-intake' )->execute(
			array(
				'booking_id'       => $booking_id,
				'expected_version' => 2,
				'contact_email'    => $email,
			)
		);
	}

	/** The canonical request as hashed before operators could write subjects. */
	private function pre_subject_request( int $booking_id ): array {
		$request = array(
			'booking_id'       => $booking_id,
			'idempotency_key'  => 'message-1',
			'template'         => 'operator_message',
			'template_version' => null,
			'recipient'        => 'artist@example.com',
			'message'          => 'We would like to discuss the date.',
			'reply_to'         => 'bookings@extrachill.com',
		);
		ksort( $request );
		return $request;
	}

	/** Replace the stored request hash with one an older release wrote. */
	private function store_request_hash( int $booking_id, array $hashed ): void {
		global $wpdb;
		$intent                          = $this->intent( $booking_id );
		$payload                         = $intent['payload'];
		$payload['data']['request_hash'] = hash_hmac( 'sha256', wp_json_encode( $hashed ), wp_salt( 'auth' ) );
		$this->assertSame( 1, $wpdb->update( BookingSchema::activity_table(), array( 'payload' => wp_json_encode( $payload ) ), array( 'id' => $intent['id'] ) ) );
	}

	/** Columns of one stored index, in order. */
	private function index_columns( string $table, string $index ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ), 4 );
	}
}

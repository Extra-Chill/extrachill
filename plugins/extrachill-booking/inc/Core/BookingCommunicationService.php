<?php
/**
 * Booking-linked communication policy and durable correspondence state.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Records booking correspondence before delegating delivery to Data Machine. */
class BookingCommunicationService {

	public const REMINDER_HOOK          = 'extrachill_events_dispatch_booking_reminder';
	public const SUPPRESSION_HOOK       = 'extrachill_events_continue_booking_reminder_suppression';
	public const QUEUE_RESULT_HOOK      = 'datamachine_queued_email_result';
	public const SCHEDULER_GROUP        = 'extrachill-events-booking-reminders';
	public const SUPPRESSION_BATCH_SIZE = 25;
	public const MAX_ATTEMPTS           = 3;
	public const TEMPLATES              = array( 'operator_message', 'follow_up', 'hold_expiring', 'inquiry_receipt', 'inquiry_access_recovery', 'inquiry_received_venue', 'date_filled' );
	public const TERMINAL_STATUSES      = array( 'declined', 'withdrawn', 'cancelled', 'completed' );

	/** Artist-facing inquiry correspondence delivered privately to the submitter alone. */
	public const ARTIST_INQUIRY_TEMPLATES = array( 'inquiry_receipt', 'inquiry_access_recovery' );
	/** Venue-facing inquiry correspondence delivered to authorized venue recipients. */
	public const VENUE_INQUIRY_TEMPLATE = 'inquiry_received_venue';
	/** Every template whose source is the submitting booking's own inquiry event. */
	public const INQUIRY_TEMPLATES = array( 'inquiry_receipt', 'inquiry_access_recovery', 'inquiry_received_venue' );

	/** @var BookingRepository */
	private $bookings;
	/** @var BookingActivityRepository */
	private $activity;
	/** @var callable Venue capability check; TeamCapabilities::authorize() by default. */
	private $authorization;
	/** @var VenueBookingConfig */
	private $config;
	/** @var callable|null */
	private $queue;
	/** @var callable|null */
	private $schedule;
	/** @var callable|null */
	private $cancel;
	/** @var callable|null */
	private $find_actions;
	/** @var callable|null */
	private $venue_recipients;
	/** @var array */
	private $locked_memberships = array();
	/** @var string|null */
	private $delivery_cc;
	/** @var int|null Claim attempt that the current delivery belongs to. */
	private $delivery_attempt;
	/** @var bool */
	private $transaction_active = false;

	public function __construct( ?BookingRepository $bookings = null, ?BookingActivityRepository $activity = null, ?callable $authorization = null, $queue = null, $schedule = null, $cancel = null, $find_actions = null, ?VenueBookingConfig $config = null, $venue_recipients = null ) {
		$this->bookings         = $bookings ? $bookings : new BookingRepository();
		$this->activity         = $activity ? $activity : new BookingActivityRepository();
		$this->authorization    = $authorization ? $authorization : array( TeamCapabilities::class, 'authorize' );
		$this->config           = $config ? $config : new VenueBookingConfig( $this->authorization );
		$this->queue            = $queue;
		$this->schedule         = $schedule;
		$this->cancel           = $cancel;
		$this->find_actions     = $find_actions;
		$this->venue_recipients = $venue_recipients;
	}

	/** Register the reminder preflight and the listener for Data Machine's delivery results. */
	public static function register(): void {
		add_action( self::REMINDER_HOOK, array( self::class, 'dispatch_scheduled' ), 10, 1 );
		add_action( self::SUPPRESSION_HOOK, array( self::class, 'continue_suppression' ), 10, 3 );
		add_action( self::QUEUE_RESULT_HOOK, array( self::class, 'record_queue_result' ), 10, 3 );
	}

	/** Action Scheduler callback. */
	public static function dispatch_scheduled( int $activity_id ): void {
		$result = ( new self() )->dispatch_reminder( $activity_id );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is consumed by Action Scheduler, not rendered.
		}
	}

	/** Continue a bounded suppression pass outside the lifecycle request. */
	public static function continue_suppression( int $booking_id, string $reason, int $after_intent_id ): void {
		$result = ( new self() )->suppress_pending_reminders( $booking_id, $reason, $after_intent_id );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is consumed by Action Scheduler, not rendered.
		}
	}

	/**
	 * Settle a booking message from Data Machine's final result, and log what could not be stored.
	 *
	 * Runs inside Data Machine's mail worker for every plugin's mail, so it never throws.
	 *
	 * @param mixed $status      Final outcome: `sent` or `failed`.
	 * @param mixed $correlation Values the sender attached when queueing.
	 * @param mixed $meta        Worker action ID, attempt and failure code.
	 */
	public static function record_queue_result( $status, $correlation, $meta = array() ): void {
		$intent_id = is_array( $correlation ) ? ( $correlation['booking_communication_intent_id'] ?? null ) : null;
		$attempt   = is_array( $correlation ) ? ( $correlation['booking_communication_attempt'] ?? null ) : null;
		if ( ! is_int( $intent_id ) || $intent_id < 1 || ! is_int( $attempt ) || $attempt < 1 || ! in_array( $status, array( 'sent', 'failed' ), true ) ) {
			return;
		}
		$result = ( new self() )->settle_queue_result( $intent_id, $attempt, $status, is_array( $meta ) ? $meta : array() );
		if ( is_wp_error( $result ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Booking message result could not be recorded',
				array(
					'intent_id' => $intent_id,
					'result'    => $status,
					'error'     => $result->get_error_code(),
				)
			);
		}
	}

	/** Persist an outbound request, then queue now or schedule a policy preflight. */
	public function request( array $input, int $actor_id ) {
		$normalized = $this->normalize_request( $input );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		$booking = $this->bookings->get( $normalized['booking_id'] );
		if ( ! is_array( $booking ) ) {
			return is_wp_error( $booking ) ? $booking : $this->forbidden();
		}
		$allowed = ( $this->authorization )( 'ec_access_venue', $booking['venue_term_id'], $actor_id );
		if ( true !== $allowed ) {
			return is_wp_error( $allowed ) ? $allowed : $this->forbidden();
		}

		$started = $this->begin_authorized( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$booking = $this->bookings->get_for_update( $normalized['booking_id'] );
		if ( ! is_array( $booking ) ) {
			return $this->rollback( is_wp_error( $booking ) ? $booking : $this->forbidden() );
		}
		if ( empty( $booking['contact_email'] ) || strtolower( $booking['contact_email'] ) !== strtolower( $normalized['recipient'] ) ) {
			return $this->rollback( new \WP_Error( 'booking_message_recipient_forbidden', __( 'The recipient must be the current contact for this booking.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
		}
		if ( in_array( $booking['status'], self::TERMINAL_STATUSES, true ) ) {
			return $this->rollback( new \WP_Error( 'booking_message_status_forbidden', __( 'Messages cannot be sent for a terminal booking.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
		}
		$key      = 'booking-message-request:' . $normalized['idempotency_key'];
		$existing = $this->activity->find_by_idempotency( $booking['id'], $key );
		if ( is_wp_error( $existing ) ) {
			return $this->rollback( $existing );
		}
		$hash = $this->request_hash( $normalized );
		if ( is_array( $existing ) ) {
			$committed = $this->commit();
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
			$stored_hash      = (string) ( $existing['payload']['data']['request_hash'] ?? '' );
			$pre_subject_hash = $this->pre_subject_request_hash( $normalized );
			$legacy_hash      = $this->legacy_request_hash( $normalized, (int) $existing['actor_id'] );
			if ( ! hash_equals( $stored_hash, $hash ) && ! hash_equals( $stored_hash, $pre_subject_hash ) && ! hash_equals( $stored_hash, $legacy_hash ) ) {
				return new \WP_Error( 'booking_message_idempotency_conflict', __( 'This message was already sent, so your edit was not delivered. Send your update as a new message to the artist.', 'extrachill-booking' ), array( 'status' => 409 ) );
			}
			return $this->resume( $existing );
		}
		$prepared = $this->prepare_request( $normalized, $booking );
		if ( is_wp_error( $prepared ) ) {
			return $this->rollback( $prepared );
		}
		$normalized = $prepared;

		$intent = $this->activity->append(
			array(
				'booking_id'      => $booking['id'],
				'kind'            => 'booking_message_requested',
				'actor_type'      => 'user',
				'actor_id'        => $actor_id,
				'direction'       => 'outbound',
				'channel'         => 'email',
				'idempotency_key' => $key,
				'payload'         => array_merge(
					$normalized,
					array(
						'request_hash'    => $hash,
						'booking_version' => (int) $booking['version'],
						'mail_site_id'    => function_exists( 'extrachill_mail_site_id' ) ? extrachill_mail_site_id() : get_current_blog_id(),
					)
				),
			)
		);
		if ( is_wp_error( $intent ) ) {
			return $this->rollback( $intent );
		}
		$initialized = $this->activity->create_communication_state( $intent );
		if ( is_wp_error( $initialized ) ) {
			return $this->rollback( $initialized );
		}
		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : $this->resume( $intent );
	}

	/** Persist deterministic lifecycle correspondence without operator impersonation. */
	public function request_automatic( int $booking_id, int $source_activity_id, string $template, string $message, ?string $recovery_key = null ) {
		$source  = $this->activity->get( $source_activity_id );
		$booking = $this->bookings->get( $booking_id );
		$allowed = array(
			'inquiry_receipt'         => 'inquiry_submitted',
			'inquiry_access_recovery' => 'inquiry_submitted',
			'inquiry_received_venue'  => 'inquiry_submitted',
			'date_filled'             => 'deal_confirmed',
		);
		if ( ! is_array( $source ) || ! is_array( $booking ) || ( $allowed[ $template ] ?? null ) !== $source['kind'] || empty( $booking['contact_email'] ) ) {
			return new \WP_Error( 'booking_automatic_message_invalid', __( 'The automatic booking message is invalid.', 'extrachill-booking' ) );
		}
		if ( in_array( $template, self::INQUIRY_TEMPLATES, true ) && (int) $source['booking_id'] !== $booking_id ) {
			return new \WP_Error( 'booking_automatic_message_invalid', __( 'The automatic booking message is invalid.', 'extrachill-booking' ) );
		}
		$is_recovery  = null !== $recovery_key;
		$recovery_key = $is_recovery ? $recovery_key : '';
		if ( $is_recovery && ( '' === $recovery_key || strlen( $recovery_key ) > 120 || sanitize_text_field( $recovery_key ) !== $recovery_key ) ) {
			return new \WP_Error( 'booking_automatic_message_invalid', __( 'The automatic booking message is invalid.', 'extrachill-booking' ) );
		}
		$key      = sprintf( 'booking-message-request:automatic:%s:%d:%d%s', $template, $source_activity_id, $booking_id, '' === $recovery_key ? '' : ':' . $recovery_key );
		$existing = $this->activity->find_by_idempotency( $booking_id, $key );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( is_array( $existing ) ) {
			if ( $is_recovery ) {
				$data               = $existing['payload']['data'] ?? array();
				$normalized_message = mb_substr( sanitize_textarea_field( $message ), 0, 10000 );
				if ( ! is_array( $data ) || (string) ( $data['template'] ?? '' ) !== $template || (int) ( $data['source_activity_id'] ?? 0 ) !== $source_activity_id || (string) ( $data['recipient'] ?? '' ) !== (string) $booking['contact_email'] || (string) ( $data['message'] ?? '' ) !== $normalized_message ) {
					return new \WP_Error( 'booking_message_idempotency_conflict', __( 'This message was already sent, so your edit was not delivered. Send your update as a new message to the artist.', 'extrachill-booking' ), array( 'status' => 409 ) );
				}
			}
			return $this->resume( $existing );
		}
		$started = $this->begin();
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$booking = $this->bookings->get_for_update( $booking_id );
		$source  = $this->activity->get( $source_activity_id );
		if ( ! is_array( $booking ) || ! is_array( $source ) || empty( $booking['contact_email'] ) || ! $this->automatic_message_applicable( $booking, $source, $template ) ) {
			return $this->rollback( new \WP_Error( 'booking_automatic_message_stale', __( 'The automatic booking message is no longer applicable.', 'extrachill-booking' ) ) );
		}
		$request = $this->prepare_request(
			array(
				'booking_id'       => $booking_id,
				'idempotency_key'  => sprintf( 'automatic:%s:%d:%d%s', $template, $source_activity_id, $booking_id, '' === $recovery_key ? '' : ':' . $recovery_key ),
				'template'         => $template,
				'template_version' => null,
				'recipient'        => $booking['contact_email'],
				'message'          => mb_substr( sanitize_textarea_field( $message ), 0, 10000 ),
				'reply_to'         => $booking['contact_email'],
			),
			$booking
		);
		if ( is_wp_error( $request ) ) {
			return $this->rollback( $request );
		}
		$intent = $this->activity->append(
			array(
				'booking_id'      => $booking_id,
				'kind'            => 'booking_message_requested',
				'actor_type'      => 'system',
				'direction'       => 'outbound',
				'channel'         => 'email',
				'idempotency_key' => $key,
				'payload'         => array_merge(
					$request,
					array(
						'request_hash'       => hash( 'sha256', $key . "\0" . $request['subject'] . "\0" . $request['body'] ),
						'booking_version'    => (int) $booking['version'],
						'source_activity_id' => $source_activity_id,
						'mail_site_id'       => function_exists( 'extrachill_mail_site_id' ) ? extrachill_mail_site_id() : get_current_blog_id(),
					)
				),
			)
		);
		if ( is_wp_error( $intent ) ) {
			return $this->rollback( $intent );
		}
		$state = $this->activity->create_communication_state( $intent );
		if ( is_wp_error( $state ) ) {
			return $this->rollback( $state );
		}
		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : $this->resume( $intent );
	}

	/** Retry the incomplete side effect for one durable intent. */
	private function resume( array $intent ) {
		$state = $this->state_for_intent( $intent );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( in_array( $state['status'], array( 'scheduled', 'queued', 'suppressed', 'cancelled', 'reconciliation_required' ), true ) ) {
			return $state;
		}
		$data = $intent['payload']['data'];
		if ( ! empty( $data['send_at'] ) ) {
			return $this->schedule_intent( $intent );
		}
		return $this->queue_intent( $intent );
	}

	/** Schedule only the booking-policy preflight; email payload stays in the ledger. */
	private function schedule_intent( array $intent ) {
		$claimed = $this->claim_side_effect( $intent, 'scheduling', array( 'requested', 'failed' ) );
		if ( true !== $claimed ) {
			return $claimed;
		}
		$timestamp = strtotime( $intent['payload']['data']['send_at'] . ' UTC' );
		// Action Scheduler reads an unparseable time as "now"; keep that explicit.
		$timestamp = false === $timestamp ? time() : $timestamp;
		try {
			$action_id = $this->schedule
				? call_user_func( $this->schedule, $timestamp, self::REMINDER_HOOK, array( $intent['id'] ), self::SCHEDULER_GROUP )
				: as_schedule_single_action( $timestamp, self::REMINDER_HOOK, array( $intent['id'] ), self::SCHEDULER_GROUP, true );
		} catch ( \Throwable $throwable ) {
			return new \WP_Error( 'booking_reminder_schedule_uncertain', __( 'The booking reminder schedule outcome requires manual reconciliation.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		if ( 0 === $action_id ) {
			$event = $this->append_state( $intent, 'booking_message_failed', 'schedule', array( 'retryable' => true ) );
			return is_wp_error( $event ) ? $event : new \WP_Error( 'booking_reminder_schedule_failed', __( 'The booking reminder could not be scheduled.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		if ( ! is_int( $action_id ) || $action_id < 1 ) {
			return new \WP_Error( 'booking_reminder_schedule_uncertain', __( 'The booking reminder schedule outcome requires manual reconciliation.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		$event = $this->append_state( $intent, 'booking_reminder_scheduled', 'scheduled', array( 'action_id' => (int) $action_id ), (string) $action_id );
		return is_wp_error( $event ) ? $event : $this->state_for_intent( $intent );
	}

	/** Recheck the complete reminder policy while holding the booking row lock. */
	public function dispatch_reminder( int $activity_id ) {
		$this->delivery_cc = null;

		$intent = $this->activity->get( $activity_id );
		if ( ! is_array( $intent ) || 'booking_message_requested' !== $intent['kind'] || empty( $intent['payload']['data']['send_at'] ) ) {
			return new \WP_Error( 'booking_reminder_invalid', __( 'The booking reminder intent is invalid.', 'extrachill-booking' ) );
		}
		$snapshot = $this->bookings->get( (int) $intent['booking_id'] );
		if ( ! is_array( $snapshot ) ) {
			return is_wp_error( $snapshot ) ? $snapshot : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) );
		}
		$started = $this->begin();
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$locked = $this->lock_venue_memberships( (int) $snapshot['venue_term_id'] );
		if ( is_wp_error( $locked ) ) {
			return $this->rollback( $locked );
		}
		$booking = $this->bookings->get_for_update( $intent['booking_id'] );
		if ( ! is_array( $booking ) ) {
			return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
		}
		$state = $this->state_for_intent( $intent );
		if ( is_wp_error( $state ) ) {
			return $this->rollback( $state );
		}
		if ( in_array( $state['status'], array( 'queued', 'suppressed', 'cancelled', 'reconciliation_required' ), true ) ) {
			$committed = $this->commit();
			return is_wp_error( $committed ) ? $committed : $state;
		}
		$data   = $intent['payload']['data'];
		$reason = null;
		$config = $this->config->get( (int) $booking['venue_term_id'] );
		if ( is_wp_error( $config ) ) {
			return $this->rollback( $config );
		}
		$current_template = $config['correspondence']['templates'][ $data['template'] ] ?? null;
		$current_policy   = $config['correspondence']['reminder_policies'][ $data['template'] ] ?? null;
		if ( ! is_array( $current_template ) || ! is_array( $current_policy ) || empty( $current_policy['enabled'] ) || (int) $current_template['version'] !== (int) $data['template_version'] || (int) $current_policy['version'] !== (int) $data['reminder_policy_version'] ) {
			$reason = 'reminder_policy_changed';
		} elseif ( (int) $booking['version'] !== (int) $data['booking_version'] || in_array( $booking['status'], self::TERMINAL_STATUSES, true ) || ! in_array( $booking['status'], $data['expected_statuses'], true ) ) {
			$reason = 'booking_status_changed';
		} elseif ( strtolower( (string) $booking['contact_email'] ) !== strtolower( $data['recipient'] ) ) {
			$reason = 'booking_recipient_changed';
		}
		if ( $reason ) {
			$event = $this->append_state( $intent, 'booking_reminder_suppressed', 'suppressed', array( 'reason' => $reason ) );
			if ( is_wp_error( $event ) ) {
				return $this->rollback( $event );
			}
			$committed = $this->commit();
			return is_wp_error( $committed ) ? $committed : $this->state_for_intent( $intent );
		}
		$cc = $this->resolve_venue_cc( (int) $booking['venue_term_id'], (string) $data['recipient'] );
		if ( is_wp_error( $cc ) ) {
			$event = $this->append_state( $intent, 'booking_reminder_suppressed', 'suppressed', array( 'reason' => 'venue_recipients_unavailable' ) );
			if ( is_wp_error( $event ) ) {
				return $this->rollback( $event );
			}
			$committed = $this->commit();
			return is_wp_error( $committed ) ? $committed : $this->state_for_intent( $intent );
		}
		$this->delivery_cc = $cc;

		$claim = $this->append_state( $intent, 'booking_message_dispatching', 'dispatching', array() );
		if ( is_wp_error( $claim ) ) {
			return $this->rollback( $claim );
		}
		$this->delivery_attempt = (int) $claim['payload']['data']['attempt'];
		return $this->deliver_claimed( $intent, true );
	}

	/** Delegate one prepared request to Data Machine's queued email ability. */
	private function queue_intent( array $intent ) {
		$claimed = $this->claim_side_effect( $intent, 'dispatching', array( 'requested', 'failed', 'scheduled' ) );
		if ( true !== $claimed ) {
			return $claimed;
		}
		return $this->deliver_claimed( $intent );
	}

	/** Call the non-idempotent queue only after a durable claim. */
	private function deliver_claimed( array $intent, bool $commit_transaction = false ) {
		if ( null === $this->delivery_cc ) {
			return new \WP_Error( 'booking_correspondence_venue_recipients_unavailable', __( 'Authorized venue recipients could not be resolved for this booking message.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		$input = $this->queue_input( $intent );
		try {
			if ( $this->queue ) {
				$result = call_user_func( $this->queue, $input );
			} else {
				$result = $this->queue_email( $input );
			}
		} catch ( \Throwable $throwable ) {
			if ( $commit_transaction ) {
				$committed = $this->commit();
				if ( is_wp_error( $committed ) ) {
					return $committed;
				}
			}
			return new \WP_Error( 'booking_message_delivery_uncertain', __( 'The booking message queue outcome requires manual reconciliation.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		if ( is_wp_error( $result ) || ! is_array( $result ) ) {
			if ( $commit_transaction ) {
				$committed = $this->commit();
				if ( is_wp_error( $committed ) ) {
					return $committed;
				}
			}
			return new \WP_Error( 'booking_message_delivery_uncertain', __( 'The booking message queue outcome requires manual reconciliation.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		if ( ! empty( $result['success'] ) && ( ! is_int( $result['action_id'] ?? null ) || $result['action_id'] < 1 ) ) {
			if ( $commit_transaction ) {
				$committed = $this->commit();
				if ( is_wp_error( $committed ) ) {
					return $committed;
				}
			}
			return new \WP_Error( 'booking_message_delivery_uncertain', __( 'The booking message queue outcome requires manual reconciliation.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		if ( empty( $result['success'] ) ) {
			$event = $this->append_state(
				$intent,
				'booking_message_failed',
				'queue',
				array(
					'retryable' => true,
					'error'     => $result['error'] ?? 'invalid_result',
				),
				null,
				null,
				$commit_transaction
			);
			if ( is_wp_error( $event ) ) {
				if ( $commit_transaction && $this->transaction_active ) {
					$committed = $this->commit();
					return is_wp_error( $committed ) ? $committed : $event;
				}
				return $event;
			}
			if ( $commit_transaction ) {
				$committed = $this->commit();
				if ( is_wp_error( $committed ) ) {
					return $committed;
				}
			}
			return new \WP_Error( 'booking_message_queue_failed', __( 'Data Machine did not accept the booking message.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		$event = $this->append_state( $intent, 'booking_message_queued', 'queued', array( 'action_id' => (int) $result['action_id'] ), (string) $result['action_id'], null, $commit_transaction );
		if ( is_wp_error( $event ) ) {
			if ( $commit_transaction && $this->transaction_active ) {
				$committed = $this->commit();
				return is_wp_error( $committed ) ? $committed : $event;
			}
			// The worker can finish, and settle this claim, before its receipt is stored here.
			$state = $this->state_for_intent( $intent );
			if ( is_array( $state ) && 'failed' === $state['status'] ) {
				return new \WP_Error( 'booking_message_queue_failed', __( 'Data Machine could not send the booking message.', 'extrachill-booking' ), array( 'status' => 503 ) );
			}
			return is_array( $state ) && 'queued' === $state['status'] ? $state : $event;
		}
		if ( $commit_transaction ) {
			$committed = $this->commit();
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		}
		return $this->state_for_intent( $intent );
	}

	/** Hand one message to Data Machine and tell a definite refusal from an unknown outcome. */
	private function queue_email( array $input ) {
		$ability = wp_get_ability( 'datamachine/send-email-queued' );
		$send    = static fn() => $ability ? $ability->execute( $input ) : new \WP_Error( 'booking_email_ability_unavailable' );
		// Data Machine requires an issuer, but automatic mail has no user and
		// venue members may not send site mail themselves, so send as the platform.
		$result = function_exists( 'extrachill_mail_run_as_system' ) ? extrachill_mail_run_as_system( $send ) : $send();
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}
		$code    = (string) $result->get_error_code();
		$refused = str_starts_with( $code, 'email_queue_' ) || in_array( $code, array( 'booking_email_ability_unavailable', 'ability_invalid_input', 'ability_invalid_permissions', 'invalid_email_recipient' ), true );
		return $refused ? array(
			'success' => false,
			'error'   => $code,
		) : $result;
	}

	/** Apply one final delivery result to the claim that queued it, if that claim is still open. */
	private function settle_queue_result( int $intent_id, int $attempt, string $status, array $meta ) {
		$intent = $this->activity->get( $intent_id );
		if ( ! is_array( $intent ) || 'booking_message_requested' !== $intent['kind'] ) {
			return is_wp_error( $intent ) ? $intent : true;
		}
		$snapshot = $this->bookings->get( (int) $intent['booking_id'] );
		if ( ! is_array( $snapshot ) ) {
			return is_wp_error( $snapshot ) ? $snapshot : true;
		}
		$started = $this->begin();
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$locked = $this->lock_venue_memberships( (int) $snapshot['venue_term_id'] );
		if ( is_wp_error( $locked ) ) {
			return $this->rollback( $locked );
		}
		$booking = $this->bookings->get_for_update( $intent['booking_id'] );
		if ( ! is_array( $booking ) ) {
			return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
		}
		$state = $this->state_for_intent( $intent );
		if ( is_wp_error( $state ) ) {
			return $this->rollback( $state );
		}
		$claims = $this->activity->communication_attempt_count( $intent['id'], 'booking_message_dispatching' );
		if ( is_wp_error( $claims ) ) {
			return $this->rollback( $claims );
		}
		if ( 'dispatching' !== $state['raw_status'] || $claims !== $attempt ) {
			return $this->commit();
		}
		if ( 'sent' === $status ) {
			$action_id = (int) ( $meta['action_id'] ?? 0 );
			$event     = $this->append_state(
				$intent,
				'booking_message_queued',
				'queued',
				array(
					'action_id'    => $action_id,
					'reconciled'   => true,
					'queue_result' => 'sent',
				),
				(string) $action_id
			);
		} else {
			$event = $this->append_state(
				$intent,
				'booking_message_failed',
				'queue',
				array(
					'retryable'    => true,
					'error'        => (string) ( $meta['error'] ?? 'email_send_failed' ),
					'reconciled'   => true,
					'queue_result' => 'failed',
				)
			);
		}
		return is_wp_error( $event ) ? $this->rollback( $event ) : $this->commit();
	}

	/** Recover a missing reminder receipt from Action Scheduler, or report that a queued message has no result yet. */
	public function reconcile( int $intent_id, int $actor_id ) {
		$intent = $this->activity->get( $intent_id );
		if ( ! is_array( $intent ) || 'booking_message_requested' !== $intent['kind'] ) {
			return $this->forbidden();
		}
		$booking = $this->bookings->get( $intent['booking_id'] );
		if ( ! is_array( $booking ) ) {
			return $this->forbidden();
		}
		$allowed = ( $this->authorization )( 'ec_access_venue', $booking['venue_term_id'], $actor_id );
		if ( true !== $allowed ) {
			return is_wp_error( $allowed ) ? $allowed : $this->forbidden();
		}
		$started = $this->begin_authorized( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$locked = $this->bookings->get_for_update( $intent['booking_id'] );
		if ( ! is_array( $locked ) || (int) $locked['venue_term_id'] !== (int) $booking['venue_term_id'] ) {
			return $this->rollback( $this->forbidden() );
		}
		$state = $this->state_for_intent( $intent );
		if ( is_wp_error( $state ) ) {
			return $this->rollback( $state );
		}
		if ( 'reconciliation_required' !== $state['status'] || ! in_array( $state['claim_stage'] ?? '', array( 'scheduling', 'dispatching' ), true ) ) {
			return $this->rollback( new \WP_Error( 'booking_message_reconciliation_not_required', __( 'This booking message does not require reconciliation.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
		}
		if ( 'dispatching' === $state['claim_stage'] ) {
			$committed             = $this->commit();
			$state['queue_result'] = 'not_received';
			$state['message']      = __( 'No delivery result has arrived for this booking message yet, so it is not resent.', 'extrachill-booking' );
			return is_wp_error( $committed ) ? $committed : $state;
		}
		$evidence = $this->scheduler_evidence( $intent );
		if ( is_wp_error( $evidence ) ) {
			return $this->rollback( $evidence );
		}
		if ( count( $evidence ) > 1 ) {
			return $this->rollback( new \WP_Error( 'booking_message_reconciliation_ambiguous', __( 'Multiple scheduler actions match this booking message claim.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
		}
		if ( empty( $evidence ) ) {
			$committed                   = $this->commit();
			$state['scheduler_evidence'] = 'none';
			return is_wp_error( $committed ) ? $committed : $state;
		}
		$action_id = $evidence[0]['action_id'] ?? null;
		$status    = $evidence[0]['status'] ?? null;
		if ( ! is_int( $action_id ) || $action_id < 1 || ! in_array( $status, array( 'pending', 'in-progress', 'complete', 'failed', 'canceled' ), true ) ) {
			return $this->rollback( new \WP_Error( 'booking_message_reconciliation_evidence_invalid', __( 'Scheduler evidence for this booking message is invalid.', 'extrachill-booking' ) ) );
		}
		if ( ! in_array( $status, array( 'pending', 'in-progress' ), true ) ) {
			$committed                   = $this->commit();
			$state['scheduler_evidence'] = 'terminal';
			$state['evidence_action_id'] = $action_id;
			$state['evidence_status']    = $status;
			return is_wp_error( $committed ) ? $committed : $state;
		}
		$event = $this->append_state(
			$intent,
			'booking_reminder_scheduled',
			'scheduled',
			array(
				'action_id'        => $action_id,
				'reconciled'       => true,
				'scheduler_status' => $status,
			),
			(string) $action_id
		);
		if ( is_wp_error( $event ) ) {
			return $this->rollback( $event );
		}
		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : $this->state_for_intent( $intent );
	}

	/** Authorized correspondence read model for later Roadie and UI consumers. */
	public function list_for_booking( int $booking_id, int $actor_id ) {
		$booking = $this->bookings->get( $booking_id );
		if ( ! is_array( $booking ) ) {
			return $this->forbidden();
		}
		$started = $this->begin_authorized( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$locked = $this->bookings->get_for_update( $booking_id );
		if ( ! is_array( $locked ) || (int) $locked['venue_term_id'] !== (int) $booking['venue_term_id'] ) {
			return $this->rollback( $this->forbidden() );
		}
		$rows = $this->activity->list_communications( $booking_id, 200 );
		if ( is_wp_error( $rows ) ) {
			return $this->rollback( $rows );
		}
		$committed = $this->commit();
		if ( is_wp_error( $committed ) ) {
			return $committed;
		}
		return array_map( array( $this, 'present_communication' ), $rows );
	}

	/** Durably suppress reminders, then best-effort cancel their physical actions. */
	public function suppress_pending_reminders( int $booking_id, string $reason, int $after_intent_id = 0 ) {
		$reason          = mb_substr( sanitize_key( $reason ), 0, 64 );
		$after_intent_id = max( 0, $after_intent_id );
		if ( '' === $reason ) {
			return new \WP_Error( 'booking_reminder_suppression_reason_invalid', __( 'A reminder suppression reason is required.', 'extrachill-booking' ) );
		}
		$started = $this->begin();
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$booking = $this->bookings->get_for_update( $booking_id );
		if ( ! is_array( $booking ) ) {
			return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
		}
		$pending = $this->activity->pending_reminders( $booking_id, $after_intent_id, self::SUPPRESSION_BATCH_SIZE + 1 );
		if ( is_wp_error( $pending ) ) {
			return $this->rollback( $pending );
		}
		$has_more = count( $pending ) > self::SUPPRESSION_BATCH_SIZE;
		$pending  = array_slice( $pending, 0, self::SUPPRESSION_BATCH_SIZE );
		$actions  = array();
		foreach ( $pending as $item ) {
			$event = $this->append_state( $item['intent'], 'booking_reminder_suppressed', 'suppressed', array( 'reason' => $reason ), null, $item['state'] );
			if ( is_wp_error( $event ) ) {
				return $this->rollback( $event );
			}
			if ( ! empty( $item['state']['action_id'] ) ) {
				$actions[] = $item['state']['action_id'];
			}
		}
		$committed = $this->commit();
		if ( is_wp_error( $committed ) ) {
			return $committed;
		}
		foreach ( $actions as $action_id ) {
			try {
				if ( $this->cancel ) {
					call_user_func( $this->cancel, $action_id );
				} elseif ( class_exists( '\ActionScheduler' ) ) {
					\ActionScheduler::store()->cancel_action( $action_id );
				}
			} catch ( \Throwable $throwable ) {
				unset( $throwable );
				// The durable suppression remains authoritative if physical cancellation fails.
			}
		}
		if ( $has_more ) {
			$cursor    = (int) $pending[ count( $pending ) - 1 ]['intent']['id'];
			$continued = $this->schedule_suppression_continuation( $booking_id, $reason, $cursor );
			if ( is_wp_error( $continued ) ) {
				return $continued;
			}
		}
		return true;
	}

	/** Present only correspondence fields intentionally exposed to authorized consumers. */
	public function present_communication( array $activity ): array {
		$data       = is_array( $activity['payload']['data'] ?? null ) ? $activity['payload']['data'] : array();
		$is_request = 'booking_message_requested' === $activity['kind'];
		return array(
			'activity_id'     => (int) $activity['id'],
			'booking_id'      => (int) $activity['booking_id'],
			'idempotency_key' => $is_request ? preg_replace( '/^booking-message-request:/', '', (string) $activity['idempotency_key'] ) : null,
			'kind'            => (string) $activity['kind'],
			'direction'       => (string) $activity['direction'],
			'channel'         => (string) $activity['channel'],
			'occurred_at'     => (string) $activity['occurred_at'],
			'message'         => $is_request ? array(
				'template'  => (string) ( $data['template'] ?? '' ),
				'recipient' => (string) ( $data['recipient'] ?? '' ),
				'subject'   => (string) ( $data['subject'] ?? '' ),
				'message'   => (string) ( $data['message'] ?? '' ),
				'reply_to'  => (string) ( $data['reply_to'] ?? '' ),
				'send_at'   => is_string( $data['send_at'] ?? null ) ? $data['send_at'] : null,
			) : null,
			'state'           => $is_request ? null : array(
				'intent_id' => (int) ( $data['intent_id'] ?? 0 ),
				'status'    => (string) ( $data['status'] ?? $data['stage'] ?? '' ),
				'reason'    => is_string( $data['reason'] ?? null ) ? $data['reason'] : null,
			),
		);
	}

	private function append_state( array $intent, string $kind, string $stage, array $payload, ?string $external_id = null, ?array $known_state = null, bool $commit_inherited_claim_on_projection_failure = false ) {
		$owns_transaction = false;
		if ( ! $this->transaction_active ) {
			$started = $this->begin();
			if ( is_wp_error( $started ) ) {
				return $started;
			}
			$owns_transaction = true;
			$booking          = $this->bookings->get_for_update( $intent['booking_id'] );
			if ( ! is_array( $booking ) ) {
				return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
			}
		}
		$state = null === $known_state ? $this->state_for_intent( $intent ) : $this->validate_state( $intent, $known_state );
		if ( is_wp_error( $state ) ) {
			return $owns_transaction ? $this->rollback( $state ) : $state;
		}
		if ( 'booking_message_failed' === $kind ) {
			$payload['status'] = 'failed';
		}
		$count = $this->activity->communication_attempt_count( $intent['id'], $kind );
		if ( is_wp_error( $count ) ) {
			return $owns_transaction ? $this->rollback( $count ) : $count;
		}
		if ( $count >= self::MAX_ATTEMPTS ) {
			$error = $this->retry_limit_error();
			return $owns_transaction ? $this->rollback( $error ) : $error;
		}
		$attempt = $count + 1;
		$marker  = $this->state_marker(
			array(
				'id'          => 0,
				'kind'        => $kind,
				'external_id' => $external_id,
				'payload'     => array(
					'data' => array_merge(
						array(
							'stage'   => $stage,
							'attempt' => $attempt,
						),
						$payload
					),
				),
			),
			$state['raw_status']
		);
		if ( is_wp_error( $marker ) || ! $this->transition_allowed( $state['raw_status'], $marker['status'] ) ) {
			$error = is_wp_error( $marker ) ? $marker : $this->invalid_state( array( 'id' => $state['updated_activity_id'] ) );
			return $owns_transaction ? $this->rollback( $error ) : $error;
		}
		$savepoint = false;
		if ( ! $owns_transaction ) {
			$savepoint = $this->begin_projection_savepoint();
			if ( is_wp_error( $savepoint ) ) {
				return $savepoint;
			}
		}
		$event = $this->activity->append(
			array(
				'booking_id'      => $intent['booking_id'],
				'kind'            => $kind,
				'actor_type'      => 'system',
				'direction'       => 'outbound',
				'channel'         => 'email',
				'external_id'     => $external_id,
				'idempotency_key' => sprintf( 'booking-message:%d:%s:%d', $intent['id'], $stage, $attempt ),
				'payload'         => array_merge(
					array(
						'intent_id' => $intent['id'],
						'stage'     => $stage,
						'attempt'   => $attempt,
					),
					$payload
				),
			)
		);
		if ( is_wp_error( $event ) ) {
			if ( true === $savepoint ) {
				$this->release_projection_savepoint();
			}
			return $owns_transaction ? $this->rollback( $event ) : $event;
		}
		$claim_stage = in_array( $marker['status'], array( 'dispatching', 'scheduling' ), true ) ? $marker['status'] : null;
		$updated     = $this->activity->update_communication_state( $state, $marker['status'], $claim_stage, $marker['action_id'], $event['id'] );
		if ( is_wp_error( $updated ) ) {
			if ( true === $savepoint ) {
				$rolled_back = $this->rollback_projection_savepoint();
				if ( is_wp_error( $rolled_back ) ) {
					return $this->rollback( $rolled_back );
				}
				if ( $commit_inherited_claim_on_projection_failure ) {
					$committed = $this->commit();
					return is_wp_error( $committed ) ? $committed : $updated;
				}
				return $updated;
			}
			return $this->rollback( $updated );
		}
		if ( true === $savepoint ) {
			$released = $this->release_projection_savepoint();
			if ( is_wp_error( $released ) ) {
				return $this->rollback( $released );
			}
		}
		if ( $owns_transaction ) {
			$committed = $this->commit();
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		}
		return $event;
	}

	private function state_for_intent( array $intent ) {
		$state = $this->activity->communication_state( $intent['id'] );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		return is_array( $state ) ? $this->validate_state( $intent, $state ) : $this->invalid_state( $intent );
	}

	/** Validate the durable projection against its latest indexed audit marker. */
	private function validate_state( array $intent, array $state ) {
		$raw_status = $state['raw_status'] ?? $state['status'] ?? null;
		$claim      = $state['claim_stage'] ?? null;
		$action_id  = $state['action_id'] ?? null;
		$updated_id = (int) ( $state['updated_activity_id'] ?? 0 );
		if ( (int) ( $state['intent_id'] ?? 0 ) !== (int) $intent['id'] || (int) ( $state['booking_id'] ?? 0 ) !== (int) $intent['booking_id'] ) {
			return $this->invalid_state( $intent );
		}
		$allowed = array(
			'requested'   => array( 'scheduling', 'dispatching', 'suppressed', 'cancelled' ),
			'scheduling'  => array( 'scheduled', 'failed' ),
			'scheduled'   => array( 'dispatching', 'suppressed', 'cancelled' ),
			'dispatching' => array( 'queued', 'failed' ),
			'failed'      => array( 'scheduling', 'dispatching', 'suppressed' ),
			'queued'      => array(),
			'suppressed'  => array(),
			'cancelled'   => array(),
		);
		if ( ! is_string( $raw_status ) || ! isset( $allowed[ $raw_status ] ) || ( in_array( $raw_status, array( 'scheduling', 'dispatching' ), true ) ? $claim !== $raw_status : null !== $claim ) || ( in_array( $raw_status, array( 'scheduled', 'queued' ), true ) ? ! is_int( $action_id ) || $action_id < 1 : null !== $action_id ) ) {
			return $this->invalid_state( array( 'id' => $updated_id ) );
		}
		$latest = $this->activity->latest_communication_marker( $intent['id'] );
		if ( is_wp_error( $latest ) ) {
			return $latest;
		}
		if ( 'requested' === $raw_status ) {
			if ( null !== $latest || $updated_id !== (int) $intent['id'] ) {
				return $this->invalid_state( null === $latest ? $intent : $latest );
			}
		} elseif ( ! is_array( $latest ) || (int) $latest['id'] !== $updated_id ) {
			return $this->invalid_state( is_array( $latest ) ? $latest : $intent );
		} else {
			$marker = $this->state_marker( $latest, $raw_status );
			if ( is_wp_error( $marker ) || $marker['status'] !== $raw_status || $marker['action_id'] !== $action_id ) {
				return is_wp_error( $marker ) ? $marker : $this->invalid_state( $latest );
			}
		}
		$state['raw_status'] = $raw_status;
		$state['status']     = in_array( $raw_status, array( 'dispatching', 'scheduling' ), true ) ? 'reconciliation_required' : $raw_status;
		return $state;
	}

	private function transition_allowed( string $current, string $next ): bool {
		$allowed = array(
			'requested'   => array( 'scheduling', 'dispatching', 'suppressed', 'cancelled' ),
			'scheduling'  => array( 'scheduled', 'failed' ),
			'scheduled'   => array( 'dispatching', 'suppressed', 'cancelled' ),
			'dispatching' => array( 'queued', 'failed' ),
			'failed'      => array( 'scheduling', 'dispatching', 'suppressed' ),
			'queued'      => array(),
			'suppressed'  => array(),
			'cancelled'   => array(),
		);
		return isset( $allowed[ $current ] ) && in_array( $next, $allowed[ $current ], true );
	}

	/** Validate one state marker before it can affect reconstructed status. */
	private function state_marker( array $row, string $current ) {
		$data = $row['payload']['data'];
		if ( ! is_array( $data ) ) {
			return $this->invalid_state( $row );
		}
		$kind     = $row['kind'];
		$external = $row['external_id'];
		$stage    = $data['stage'] ?? null;
		$status   = $data['status'] ?? $stage;
		$expected = array(
			'booking_reminder_scheduling' => array( 'scheduling', 'scheduling', false ),
			'booking_reminder_scheduled'  => array( 'scheduled', 'scheduled', true ),
			'booking_message_dispatching' => array( 'dispatching', 'dispatching', false ),
			'booking_message_queued'      => array( 'queued', 'queued', true ),
			'booking_reminder_suppressed' => array( 'suppressed', 'suppressed', false ),
		);
		if ( 'booking_message_failed' === $kind ) {
			$expected_stage = 'scheduling' === $current ? 'schedule' : ( 'dispatching' === $current ? 'queue' : $stage );
			if ( ! in_array( $expected_stage, array( 'schedule', 'queue' ), true ) || $stage !== $expected_stage || 'failed' !== $status || null !== $external || isset( $data['action_id'] ) || ! is_int( $data['attempt'] ?? null ) || $data['attempt'] < 1 || $data['attempt'] > self::MAX_ATTEMPTS ) {
				return $this->invalid_state( $row );
			}
			return array(
				'status'    => 'failed',
				'action_id' => null,
			);
		}
		if ( ! isset( $expected[ $kind ] ) || $stage !== $expected[ $kind ][0] || $status !== $expected[ $kind ][1] || ! is_int( $data['attempt'] ?? null ) || $data['attempt'] < 1 || $data['attempt'] > self::MAX_ATTEMPTS ) {
			return $this->invalid_state( $row );
		}
		$action_id = $data['action_id'] ?? null;
		if ( $expected[ $kind ][2] ) {
			if ( ! is_int( $action_id ) || $action_id < 1 || (string) $action_id !== (string) $external ) {
				return $this->invalid_state( $row );
			}
		} elseif ( null !== $external || null !== $action_id ) {
			return $this->invalid_state( $row );
		}
		return array(
			'status'    => $status,
			'action_id' => $action_id,
		);
	}

	private function invalid_state( array $row ): \WP_Error {
		return new \WP_Error( 'booking_communication_state_invalid', __( 'Booking communication history is contradictory.', 'extrachill-booking' ), array( 'activity_id' => $row['id'] ) );
	}

	/** Find the exact scheduler actions for an unresolved reminder schedule claim. */
	private function scheduler_evidence( array $intent ) {
		$query = array(
			'hook'  => self::REMINDER_HOOK,
			'group' => self::SCHEDULER_GROUP,
			'args'  => array( $intent['id'] ),
		);
		if ( $this->find_actions ) {
			try {
				$result = call_user_func( $this->find_actions, $query, $intent, 'scheduling' );
			} catch ( \Throwable $throwable ) {
				unset( $throwable );
				return new \WP_Error( 'booking_message_reconciliation_query_failed', __( 'Action Scheduler evidence could not be read.', 'extrachill-booking' ), array( 'status' => 503 ) );
			}
			if ( is_wp_error( $result ) || ! is_array( $result ) ) {
				return is_wp_error( $result ) ? $result : new \WP_Error( 'booking_message_reconciliation_evidence_invalid', __( 'Scheduler evidence for this booking message is invalid.', 'extrachill-booking' ) );
			}
			return $result;
		}
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return new \WP_Error( 'booking_message_reconciliation_unavailable', __( 'Action Scheduler evidence is unavailable.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		$evidence = array();
		foreach ( array( 'pending', 'in-progress', 'complete', 'failed', 'canceled' ) as $status ) {
			try {
				/** @var array|null $ids Action Scheduler passes through a null store result when the query fails. */
				$ids = as_get_scheduled_actions(
					array_merge(
						$query,
						array(
							'status'   => $status,
							'per_page' => self::MAX_ATTEMPTS + 1,
						)
					),
					'ids'
				);
			} catch ( \Throwable $throwable ) {
				unset( $throwable );
				return new \WP_Error( 'booking_message_reconciliation_query_failed', __( 'Action Scheduler evidence could not be read.', 'extrachill-booking' ), array( 'status' => 503 ) );
			}
			if ( ! is_array( $ids ) ) {
				return new \WP_Error( 'booking_message_reconciliation_query_failed', __( 'Action Scheduler evidence could not be read.', 'extrachill-booking' ), array( 'status' => 503 ) );
			}
			foreach ( $ids as $action_id ) {
				if ( ! is_numeric( $action_id ) || (int) $action_id < 1 ) {
					return new \WP_Error( 'booking_message_reconciliation_evidence_invalid', __( 'Scheduler evidence for this booking message is invalid.', 'extrachill-booking' ) );
				}
				$evidence[ (int) $action_id ] = array(
					'action_id' => (int) $action_id,
					'status'    => $status,
				);
			}
		}
		return array_values( $evidence );
	}

	private function queue_input( array $intent ): array {
		$data     = $intent['payload']['data'];
		$template = (string) ( $data['template'] ?? '' );
		$body     = $data['body'];
		if ( in_array( $template, self::ARTIST_INQUIRY_TEMPLATES, true ) ) {
			$booking = $this->bookings->get( (int) $intent['booking_id'] );
			if ( is_array( $booking ) && empty( $booking['submitter_user_id'] ) && preg_match( '/^[a-f0-9]{64}$/', (string) ( $booking['inquiry_request_hash'] ?? '' ) ) ) {
				$body .= "\n\nAccess code: " . ArtistBookingInquiryService::capability_for( $booking ) . "\nKeep this access code private. You will need it to manage this inquiry without signing in.";
			}
		}
		$venue_directed = self::VENUE_INQUIRY_TEMPLATE === $template;
		return array(
			// Venue-directed correspondence resolves its authorized recipients at
			// delivery time so member addresses are never persisted in the ledger.
			'to'           => $venue_directed ? $this->delivery_cc : $data['recipient'],
			'cc'           => $venue_directed || in_array( $template, self::ARTIST_INQUIRY_TEMPLATES, true ) ? '' : $this->delivery_cc,
			'subject'      => $data['subject'],
			'body'         => $body,
			'context'      => array(
				'booking_communication_intent_id' => (int) $intent['id'],
			),
			// Data Machine returns these with the final result; see record_queue_result().
			'correlation'  => array(
				'booking_communication_intent_id' => (int) $intent['id'],
				'booking_communication_attempt'   => (int) $this->delivery_attempt,
			),
			'content_type' => 'text/plain',
			'from_name'    => $data['from_name'],
			'reply_to'     => $data['reply_to'],
			'mail_site_id' => (int) $data['mail_site_id'],
		);
	}

	private function schedule_suppression_continuation( int $booking_id, string $reason, int $after_intent_id ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return new \WP_Error( 'booking_reminder_suppression_continuation_unavailable', __( 'Pending reminder suppression could not be continued.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		try {
			/** @var mixed $action_id The scheduler function is supplied by whichever Action Scheduler copy loads first. */
			$action_id = as_schedule_single_action( time() + 1, self::SUPPRESSION_HOOK, array( $booking_id, $reason, $after_intent_id ), self::SCHEDULER_GROUP, true );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			return new \WP_Error( 'booking_reminder_suppression_continuation_failed', __( 'Pending reminder suppression could not be continued.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		return is_int( $action_id ) && $action_id > 0 ? true : new \WP_Error( 'booking_reminder_suppression_continuation_failed', __( 'Pending reminder suppression could not be continued.', 'extrachill-booking' ), array( 'status' => 503 ) );
	}

	private function retry_limit_error(): \WP_Error {
		return new \WP_Error( 'booking_message_retry_limit_exceeded', __( 'This booking message reached its retry limit.', 'extrachill-booking' ), array( 'status' => 409 ) );
	}

	/** Serialize the external side effect and leave a durable retry boundary. */
	private function claim_side_effect( array $intent, string $stage, array $allowed_statuses ) {
		global $wpdb;
		$this->delivery_cc = null;

		$snapshot = $this->bookings->get( (int) $intent['booking_id'] );
		if ( ! is_array( $snapshot ) ) {
			return is_wp_error( $snapshot ) ? $snapshot : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Side-effect claim transaction boundary.
			return new \WP_Error( 'booking_communication_transaction_start_failed', __( 'The booking communication transaction could not start.', 'extrachill-booking' ) );
		}
		$this->transaction_active = true;

		$locked = $this->lock_venue_memberships( (int) $snapshot['venue_term_id'] );
		if ( is_wp_error( $locked ) ) {
			return $this->rollback( $locked );
		}
		$booking = $this->bookings->get_for_update( $intent['booking_id'] );
		if ( ! is_array( $booking ) ) {
			return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
		}
		$state = $this->state_for_intent( $intent );
		if ( is_wp_error( $state ) ) {
			return $this->rollback( $state );
		}
		if ( ! in_array( $state['status'], $allowed_statuses, true ) ) {
			$committed = $this->commit();
			return is_wp_error( $committed ) ? $committed : $state;
		}
		$claim_kind = 'scheduling' === $stage ? 'booking_reminder_scheduling' : 'booking_message_dispatching';
		$attempts   = $this->activity->communication_attempt_count( $intent['id'], $claim_kind );
		if ( is_wp_error( $attempts ) ) {
			return $this->rollback( $attempts );
		}
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			if ( ! empty( $intent['payload']['data']['send_at'] ) ) {
				$event = $this->append_state( $intent, 'booking_reminder_suppressed', 'suppressed', array( 'reason' => 'retry_limit_exceeded' ) );
				if ( is_wp_error( $event ) ) {
					return $this->rollback( $event );
				}
				$committed = $this->commit();
				return is_wp_error( $committed ) ? $committed : $this->state_for_intent( $intent );
			}
			$committed = $this->commit();
			return is_wp_error( $committed ) ? $committed : $this->retry_limit_error();
		}
		$data   = $intent['payload']['data'];
		$reason = null;
		if ( isset( $data['source_activity_id'] ) ) {
			$source = $this->activity->get( (int) $data['source_activity_id'] );
			if ( ! is_array( $source ) || ! $this->automatic_message_applicable( $booking, $source, (string) $data['template'] ) ) {
				$reason = 'booking_status_changed';
			}
		} elseif ( (int) $booking['version'] !== (int) $data['booking_version'] || in_array( $booking['status'], self::TERMINAL_STATUSES, true ) ) {
			$reason = 'booking_status_changed';
		} elseif ( strtolower( (string) $booking['contact_email'] ) !== strtolower( $data['recipient'] ) ) {
			$reason = 'booking_recipient_changed';
		}
		if ( $reason ) {
			$event = $this->append_state( $intent, 'booking_reminder_suppressed', 'suppressed', array( 'reason' => $reason ) );
			if ( is_wp_error( $event ) ) {
				return $this->rollback( $event );
			}
			$committed = $this->commit();
			return is_wp_error( $committed ) ? $committed : $this->state_for_intent( $intent );
		}
		$cc = $this->resolve_venue_cc( (int) $booking['venue_term_id'], (string) $data['recipient'] );
		if ( is_wp_error( $cc ) ) {
			return $this->rollback( $cc );
		}
		$this->delivery_cc = $cc;

		$event = $this->append_state( $intent, $claim_kind, $stage, array() );
		if ( is_wp_error( $event ) ) {
			return $this->rollback( $event );
		}
		$this->delivery_attempt = (int) $event['payload']['data']['attempt'];

		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : true;
	}

	private function normalize_request( array $input ) {
		$booking_id       = absint( $input['booking_id'] ?? 0 );
		$key              = mb_substr( sanitize_text_field( (string) ( $input['idempotency_key'] ?? '' ) ), 0, 120 );
		$template         = sanitize_key( (string) ( $input['template'] ?? '' ) );
		$recipient        = sanitize_email( (string) ( $input['recipient'] ?? '' ) );
		$subject          = null;
		$message          = mb_substr( sanitize_textarea_field( (string) ( $input['message'] ?? '' ) ), 0, 10000 );
		$reply_to         = sanitize_email( (string) ( $input['reply_to'] ?? '' ) );
		$template_version = isset( $input['template_version'] ) ? (int) $input['template_version'] : null;
		if ( array_key_exists( 'subject', $input ) ) {
			$raw_subject = trim( (string) $input['subject'] );
			if ( '' === $raw_subject || mb_strlen( $raw_subject ) > 200 || preg_match( '/[\r\n]/', $raw_subject ) || sanitize_text_field( $raw_subject ) !== $raw_subject ) {
				return new \WP_Error( 'booking_message_subject_invalid', __( 'The booking message subject is invalid.', 'extrachill-booking' ), array( 'status' => 400 ) );
			}
			$subject = $raw_subject;
		}
		if ( $booking_id < 1 || '' === $key || ! in_array( $template, self::TEMPLATES, true ) || '' === $recipient || '' === $message || '' === $reply_to || ( null !== $template_version && $template_version < 1 ) ) {
			return new \WP_Error( 'booking_message_invalid', __( 'The booking message request is invalid.', 'extrachill-booking' ), array( 'status' => 400 ) );
		}
		return array(
			'booking_id'       => $booking_id,
			'idempotency_key'  => $key,
			'template'         => $template,
			'template_version' => $template_version,
			'recipient'        => $recipient,
			'subject'          => $subject,
			'message'          => $message,
			'reply_to'         => $reply_to,
		);
	}

	/** Resolve server-owned variables and venue policy into one durable payload. */
	private function prepare_request( array $request, array $booking ) {
		$venue = get_term( (int) $booking['venue_term_id'], 'venue' );
		if ( ! $venue || is_wp_error( $venue ) ) {
			return new \WP_Error( 'booking_correspondence_venue_unavailable', __( 'The booking venue could not be resolved for correspondence.', 'extrachill-booking' ) );
		}
		$prepared = $this->config->prepare_correspondence(
			(int) $booking['venue_term_id'],
			$request['template'],
			$request['template_version'],
			array(
				'artist_name'    => (string) $booking['artist_name'],
				'booking_id'     => (string) $booking['public_id'],
				'contact_name'   => (string) $booking['contact_name'],
				'requested_date' => $this->requested_date_label( (string) ( $booking['requested_start_at'] ?? '' ) ),
				'venue_name'     => (string) $venue->name,
				'message'        => $request['message'],
			)
		);
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$policy            = $prepared['reminder_policy'];
		$send_at           = null;
		$expected_statuses = array();
		$policy_version    = null;
		if ( is_array( $policy ) && ! empty( $policy['enabled'] ) ) {
			$send_at           = gmdate( 'Y-m-d H:i:s', time() + ( (int) $policy['delay_minutes'] * MINUTE_IN_SECONDS ) );
			$expected_statuses = $policy['expected_statuses'];
			$policy_version    = (int) $policy['version'];
		}
		return array_merge(
			$request,
			array(
				'template_version'        => (int) $prepared['template_version'],
				'config_revision'         => (int) $prepared['config_revision'],
				'subject'                 => null !== ( $request['subject'] ?? null ) ? $request['subject'] : $prepared['subject'],
				'body'                    => $prepared['body'],
				'from_name'               => $prepared['from_name'],
				// Venue-directed correspondence must reply to the artist, never to the
				// venue's own booking address, so an operator reply reaches the artist.
				'reply_to'                => $prepared['booking_address'] && self::VENUE_INQUIRY_TEMPLATE !== $request['template'] ? $prepared['booking_address'] : $request['reply_to'],
				'send_at'                 => $send_at,
				'expected_statuses'       => $expected_statuses,
				'reminder_policy_version' => $policy_version,
			)
		);
	}

	/** Format the venue-local requested date for concise email subjects. */
	private function requested_date_label( string $value ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value ? $date->format( 'M j' ) : '';
	}

	/** Revalidate server-owned automatic correspondence immediately before queueing. */
	private function automatic_message_applicable( array $booking, array $source, string $template ): bool {
		if ( in_array( $template, self::INQUIRY_TEMPLATES, true ) ) {
			return 'inquiry_submitted' === $source['kind'] && (int) $source['booking_id'] === (int) $booking['id'];
		}
		if ( 'date_filled' !== $template || 'deal_confirmed' !== $source['kind'] || in_array( $booking['status'], array( 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ), true ) ) {
			return false;
		}
		$confirmed = $this->bookings->get( (int) $source['booking_id'] );
		return is_array( $confirmed )
			&& 'confirmed' === $confirmed['status']
			&& (int) $confirmed['venue_term_id'] === (int) $booking['venue_term_id']
			&& (string) $confirmed['space_key'] === (string) $booking['requested_space_key']
			&& $this->requested_interval_overlaps_confirmed( $booking, $confirmed );
	}

	/** Compare venue-local requested wall times with canonical UTC performance times. */
	private function requested_interval_overlaps_confirmed( array $booking, array $confirmed ): bool {
		$venue_data = function_exists( 'data_machine_events_get_venue_data' ) ? data_machine_events_get_venue_data( (int) $booking['venue_term_id'] ) : null;
		$name       = is_array( $venue_data ) ? (string) ( $venue_data['timezone'] ?? '' ) : '';
		if ( '' === $name || ! in_array( $name, timezone_identifiers_list(), true ) ) {
			return false;
		}
		try {
			$timezone = new \DateTimeZone( $name );
		} catch ( \Throwable $exception ) {
			return false;
		}
		$requested_start = $this->strict_local_datetime( (string) ( $booking['requested_start_at'] ?? '' ), $timezone );
		$requested_end   = $this->strict_local_datetime( (string) ( $booking['requested_end_at'] ?? '' ), $timezone );
		$confirmed_start = $this->strict_utc_datetime( (string) ( $confirmed['performance_start_at'] ?? '' ) );
		$confirmed_end   = $this->strict_utc_datetime( (string) ( $confirmed['performance_end_at'] ?? '' ) );
		return $requested_start && $requested_end && $confirmed_start && $confirmed_end
			&& $requested_end > $requested_start
			&& $confirmed_end > $confirmed_start
			&& $requested_start->getTimestamp() < $confirmed_end->getTimestamp()
			&& $requested_end->getTimestamp() > $confirmed_start->getTimestamp();
	}

	/** Resolve exactly one UTC instant for a venue-local wall time. */
	private function strict_local_datetime( string $value, \DateTimeZone $timezone ) {
		$wall = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		if ( false === $wall || $wall->format( 'Y-m-d H:i:s' ) !== $value ) {
			return false;
		}
		/** @var array|false $transitions PHP documents false on failure. */
		$transitions = $timezone->getTransitions( $wall->getTimestamp() - DAY_IN_SECONDS, $wall->getTimestamp() + DAY_IN_SECONDS );
		if ( ! is_array( $transitions ) ) {
			return false;
		}
		$candidates = array();
		foreach ( array_unique( array_column( $transitions, 'offset' ) ) as $offset ) {
			$candidate = ( new \DateTimeImmutable( '@' . ( $wall->getTimestamp() - (int) $offset ) ) )->setTimezone( $timezone );
			if ( $candidate->format( 'Y-m-d H:i:s' ) === $value ) {
				$candidates[ $candidate->getTimestamp() ] = $candidate;
			}
		}
		return 1 === count( $candidates ) ? reset( $candidates ) : false;
	}

	/** Parse one canonical UTC performance timestamp exactly. */
	private function strict_utc_datetime( string $value ) {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value ? $date : false;
	}

	private function request_hash( array $request ): string {
		ksort( $request );
		return hash_hmac(
			'sha256',
			(string) wp_json_encode( $request ),
			wp_salt( 'auth' )
		);
	}

	/**
	 * Preserve retries for durable intents written before operator subjects were canonical.
	 *
	 * @param array $request Canonical request data.
	 * @return string Request hash.
	 */
	private function pre_subject_request_hash( array $request ): string {
		unset( $request['subject'] );
		return $this->request_hash( $request );
	}

	/** Preserve retries for durable intents written before actor-independent hashes. */
	private function legacy_request_hash( array $request, int $actor_id ): string {
		unset( $request['subject'] );
		ksort( $request );
		return hash_hmac(
			'sha256',
			(string) wp_json_encode(
				array(
					'actor_id' => $actor_id,
					'request'  => $request,
				)
			),
			wp_salt( 'auth' )
		);
	}

	private function begin_authorized( int $venue_id, int $actor_id ) {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorization transaction boundary.
			return new \WP_Error( 'booking_communication_transaction_start_failed', __( 'The booking communication transaction could not start.', 'extrachill-booking' ) );
		}
		$this->transaction_active = true;

		$locked = $this->lock_venue_memberships( $venue_id );
		if ( is_wp_error( $locked ) ) {
			return $this->rollback( $locked );
		}
		$allowed = ( $this->authorization )( 'ec_access_venue', $venue_id, $actor_id, $locked );
		return true === $allowed ? true : $this->rollback( is_wp_error( $allowed ) ? $allowed : $this->forbidden() );
	}

	/** Lock the exact venue membership set before recipient and booking reads. */
	private function lock_venue_memberships( int $venue_id ) {
		$locked = ( new \ExtraChillEvents\Core\VenueMembershipRepository() )->lock_for_venue( $venue_id );
		if ( is_wp_error( $locked ) ) {
			return new \WP_Error( 'booking_communication_authorization_lock_failed', __( 'Venue booking authority could not be locked.', 'extrachill-booking' ) );
		}
		$locked = array_values( array_filter( $locked, static fn( $member ) => TeamAuthorization::STATUS_ACTIVE === $member['status'] ) );
		if ( count( $locked ) > 100 ) {
			return new \WP_Error( 'booking_correspondence_venue_recipients_invalid', __( 'The venue has too many membership records to resolve booking recipients safely.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		$this->locked_memberships = $locked;
		return $locked;
	}

	/** Resolve authorized venue members without persisting their addresses. */
	private function resolve_venue_cc( int $venue_id, string $primary_recipient ) {
		$resolved = $this->venue_recipients
			? call_user_func( $this->venue_recipients, $venue_id, $this->locked_memberships, $primary_recipient )
			: $this->default_venue_recipients( $venue_id );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		if ( ! is_array( $resolved ) || count( $resolved ) > 100 ) {
			return new \WP_Error( 'booking_correspondence_venue_recipients_invalid', __( 'Authorized venue recipients are invalid for this booking message.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		$primary = strtolower( sanitize_email( $primary_recipient ) );
		$emails  = array();
		foreach ( $resolved as $email ) {
			$email = sanitize_email( (string) $email );
			if ( '' !== $email && strtolower( $email ) !== $primary ) {
				$emails[ strtolower( $email ) ] = $email;
			}
		}
		ksort( $emails, SORT_STRING );
		if ( empty( $emails ) ) {
			return new \WP_Error( 'booking_correspondence_venue_recipients_unavailable', __( 'No authorized venue recipients are available for this booking message.', 'extrachill-booking' ), array( 'status' => 503 ) );
		}
		return implode( ',', array_values( $emails ) );
	}

	/** Resolve active members that retain the venue booking feature gate. */
	private function default_venue_recipients( int $venue_id ): array {
		$emails = array();
		foreach ( $this->locked_memberships as $row ) {
			$user_id = (int) ( $row['user_id'] ?? 0 );
			if ( (int) ( $row['venue_term_id'] ?? 0 ) !== $venue_id || TeamAuthorization::STATUS_ACTIVE !== ( $row['status'] ?? '' ) || true !== ( $this->authorization )( 'ec_access_venue', $venue_id, $user_id, $this->locked_memberships ) ) {
				continue;
			}
			$user  = get_userdata( $user_id );
			$email = $user && isset( $user->user_email ) ? sanitize_email( (string) $user->user_email ) : '';
			if ( '' !== $email ) {
				$emails[] = $email;
			}
		}
		return $emails;
	}

	private function begin() {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reminder policy transaction boundary.
			return new \WP_Error( 'booking_communication_transaction_start_failed', __( 'The booking communication transaction could not start.', 'extrachill-booking' ) );
		}
		$this->transaction_active = true;
		return true;
	}

	private function begin_projection_savepoint() {
		global $wpdb;
		$result = $wpdb->query( 'SAVEPOINT booking_communication_projection' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Keeps an inherited delivery claim while pairing its marker and projection.
		return false === $result ? new \WP_Error( 'booking_communication_savepoint_failed', __( 'Booking communication state could not be protected.', 'extrachill-booking' ) ) : true;
	}

	private function rollback_projection_savepoint() {
		global $wpdb;
		$rolled_back = $wpdb->query( 'ROLLBACK TO SAVEPOINT booking_communication_projection' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes an unprojected marker while retaining the prior durable claim.
		$released    = false === $rolled_back ? false : $wpdb->query( 'RELEASE SAVEPOINT booking_communication_projection' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Ends the marker/projection savepoint.
		return false === $rolled_back || false === $released ? new \WP_Error( 'booking_communication_savepoint_rollback_failed', __( 'Booking communication state rollback is uncertain.', 'extrachill-booking' ) ) : true;
	}

	private function release_projection_savepoint() {
		global $wpdb;
		$result = $wpdb->query( 'RELEASE SAVEPOINT booking_communication_projection' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Ends the successful marker/projection savepoint.
		return false === $result ? new \WP_Error( 'booking_communication_savepoint_release_failed', __( 'Booking communication state commit is uncertain.', 'extrachill-booking' ) ) : true;
	}

	private function commit() {
		global $wpdb;
		$result                   = $wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate transaction boundary.
		$this->transaction_active = false;
		return false === $result ? new \WP_Error( 'booking_communication_commit_uncertain', __( 'The booking communication transaction outcome is uncertain.', 'extrachill-booking' ) ) : true;
	}

	private function rollback( \WP_Error $error ) {
		global $wpdb;
		if ( $this->transaction_active ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate transaction boundary.
			$this->transaction_active = false;
		}
		return $error;
	}

	private function forbidden(): \WP_Error {
		return new \WP_Error( 'venue_action_forbidden', __( 'You are not authorized to perform this venue action.', 'extrachill-booking' ), array( 'status' => 403 ) );
	}
}

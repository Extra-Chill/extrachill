<?php
/**
 * Append-only booking activity repository.
 *
 * Queries use the current Events site's `$wpdb->prefix`; callers must preserve
 * Events-site route affinity.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stores immutable operational activity records. */
class BookingActivityRepository {

	private const PAYLOAD_VERSION = 1;

	/** Append one activity record, returning an idempotent prior record when found. */
	public function append( array $data ) {
		global $wpdb;

		$booking_id = $this->positive_id( $data['booking_id'] ?? null, 'booking_id', false );
		if ( is_wp_error( $booking_id ) ) {
			return $booking_id;
		}
		$booking = ( new BookingRepository() )->get( $booking_id );
		if ( is_wp_error( $booking ) ) {
			return new \WP_Error( 'booking_activity_booking_read_failed', __( 'The activity booking could not be verified.', 'extrachill-booking' ), $booking->get_error_data() );
		}
		if ( null === $booking ) {
			return new \WP_Error( 'booking_activity_orphan', __( 'Activity cannot be appended to a missing booking.', 'extrachill-booking' ) );
		}

		$kind = mb_substr( sanitize_key( (string) ( $data['kind'] ?? '' ) ), 0, 64 );
		if ( '' === $kind ) {
			return new \WP_Error( 'invalid_booking_activity_kind', __( 'Booking activity requires a kind.', 'extrachill-booking' ) );
		}
		$idempotency_key = $this->nullable_text( $data['idempotency_key'] ?? null, 191 );
		if ( null !== $idempotency_key ) {
			$existing = $this->find_by_idempotency( $booking_id, $idempotency_key );
			if ( is_wp_error( $existing ) || is_array( $existing ) ) {
				return $existing;
			}
		}

		$payload = wp_json_encode(
			array(
				'version' => self::PAYLOAD_VERSION,
				'data'    => $data['payload'] ?? array(),
			)
		);
		if ( false === $payload ) {
			return new \WP_Error( 'booking_activity_payload_encode_failed', __( 'Activity payload JSON encoding failed.', 'extrachill-booking' ), array( 'json_error' => json_last_error_msg() ) );
		}
		$occurred_at = $this->datetime( $data['occurred_at'] ?? gmdate( 'Y-m-d H:i:s' ) );
		if ( is_wp_error( $occurred_at ) ) {
			return $occurred_at;
		}
		$actor_id = $this->positive_id( $data['actor_id'] ?? null, 'actor_id', true );
		if ( is_wp_error( $actor_id ) ) {
			return $actor_id;
		}

		$row = array(
			'booking_id'              => $booking_id,
			'kind'                    => $kind,
			'actor_type'              => mb_substr( sanitize_key( (string) ( $data['actor_type'] ?? 'system' ) ), 0, 32 ),
			'actor_id'                => $actor_id,
			'direction'               => $this->nullable_key( $data['direction'] ?? null, 16 ),
			'channel'                 => $this->nullable_key( $data['channel'] ?? null, 32 ),
			'communication_intent_id' => $this->communication_intent_id( $kind, $data['payload'] ?? array() ),
			'is_communication'        => $this->is_communication_kind( $kind ) ? 1 : 0,
			'payload'                 => $payload,
			'external_id'             => $this->nullable_text( $data['external_id'] ?? null, 191 ),
			'idempotency_key'         => $idempotency_key,
			'occurred_at'             => $occurred_at,
			'created_at'              => gmdate( 'Y-m-d H:i:s' ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Private append-only table write.
		if ( false === $wpdb->insert( BookingSchema::activity_table(), $row ) ) {
			if ( null !== $idempotency_key ) {
				$existing = $this->find_by_idempotency( $booking_id, $idempotency_key );
				if ( is_wp_error( $existing ) || is_array( $existing ) ) {
					return $existing;
				}
			}
			return new \WP_Error( 'booking_activity_write_failed', __( 'The booking activity could not be recorded.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return $this->get( (int) $wpdb->insert_id );
	}

	/** Get one activity record by ID. */
	public function get( int $id ) {
		global $wpdb;
		$id = $this->positive_id( $id, 'activity_id', false );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$table = BookingSchema::activity_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted current-prefix table.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_activity_read_failed', __( 'The booking activity could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** List recent activity for one booking. */
	public function list_for_booking( int $booking_id, int $limit = 100, int $offset = 0 ) {
		global $wpdb;
		$booking_id = $this->positive_id( $booking_id, 'booking_id', false );
		if ( is_wp_error( $booking_id ) ) {
			return $booking_id;
		}
		$table  = BookingSchema::activity_table();
		$limit  = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d ORDER BY occurred_at DESC, id DESC LIMIT %d OFFSET %d", $booking_id, $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted current-prefix table.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_activity_list_failed', __( 'Booking activity could not be listed.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$hydrated = array();
		foreach ( (array) $rows as $row ) {
			$item = $this->hydrate( $row );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$hydrated[] = $item;
		}
		return $hydrated;
	}

	/**
	 * List recent activity restricted to validated kinds before pagination.
	 *
	 * @param int   $booking_id Booking ID.
	 * @param array $kinds      Canonical activity kinds.
	 * @param int   $limit      Maximum rows.
	 * @param int   $offset     Row offset.
	 */
	public function list_for_booking_kinds( int $booking_id, array $kinds, int $limit = 100, int $offset = 0 ) {
		global $wpdb;
		$booking_id = $this->positive_id( $booking_id, 'booking_id', false );
		if ( is_wp_error( $booking_id ) ) {
			return $booking_id;
		}
		$kinds = array_values( array_unique( $kinds ) );
		if ( empty( $kinds ) || count( $kinds ) > 100 ) {
			return new \WP_Error( 'invalid_booking_activity_kinds', __( 'At least one valid activity kind is required.', 'extrachill-booking' ) );
		}
		foreach ( $kinds as $kind ) {
			if ( ! is_string( $kind ) || '' === $kind || sanitize_key( $kind ) !== $kind || strlen( $kind ) > 64 ) {
				return new \WP_Error( 'invalid_booking_activity_kinds', __( 'Activity kinds must be canonical keys.', 'extrachill-booking' ) );
			}
		}

		$table        = BookingSchema::activity_table();
		$limit        = max( 1, min( 200, $limit ) );
		$offset       = max( 0, $offset );
		$placeholders = implode( ', ', array_fill( 0, count( $kinds ), '%s' ) );
		$values       = array_merge( array( $booking_id ), $kinds, array( $limit, $offset ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND kind IN ({$placeholders}) ORDER BY occurred_at DESC, id DESC LIMIT %d OFFSET %d", $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table and placeholder count are internal; every value is prepared.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_activity_list_failed', __( 'Booking activity could not be listed.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$hydrated = array();
		foreach ( (array) $rows as $row ) {
			$item = $this->hydrate( $row );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$hydrated[] = $item;
		}
		return $hydrated;
	}

	/** List the bounded public correspondence ledger without reconstructing state. */
	public function list_communications( int $booking_id, int $limit = 200 ) {
		global $wpdb;
		$booking_id = $this->positive_id( $booking_id, 'booking_id', false );
		if ( is_wp_error( $booking_id ) ) {
			return $booking_id;
		}
		$table = BookingSchema::activity_table();
		$limit = max( 1, min( 200, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND is_communication = 1 ORDER BY occurred_at DESC, id DESC LIMIT %d", $booking_id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed, booking-scoped correspondence page.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_communication_state_read_failed', __( 'Booking communication state could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$hydrated = array();
		foreach ( (array) $rows as $row ) {
			$item = $this->hydrate( $row );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$hydrated[] = $item;
		}
		return $hydrated;
	}

	/** Initialize the durable current-state projection for a new intent. */
	public function create_communication_state( array $intent ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$row = array(
			'intent_id'           => (int) $intent['id'],
			'booking_id'          => (int) $intent['booking_id'],
			'status'              => 'requested',
			'claim_stage'         => null,
			'action_id'           => null,
			'updated_activity_id' => (int) $intent['id'],
			'created_at'          => $now,
			'updated_at'          => $now,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional private read-model write.
		if ( false === $wpdb->insert( BookingSchema::communication_state_table(), $row ) ) {
			return new \WP_Error( 'booking_communication_state_write_failed', __( 'Booking communication state could not be initialized.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return $row;
	}

	/** Read one intent's durable state by its primary key. */
	public function communication_state( int $intent_id ) {
		global $wpdb;
		$table = BookingSchema::communication_state_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE intent_id = %d LIMIT 1", $intent_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact indexed state read.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_communication_state_read_failed', __( 'Booking communication state could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		foreach ( array( 'intent_id', 'booking_id', 'updated_activity_id' ) as $field ) {
			$row[ $field ] = (int) $row[ $field ];
		}
		$row['action_id'] = null === $row['action_id'] ? null : (int) $row['action_id'];
		return $row;
	}

	/** Read one keyset page of currently scheduled reminders. */
	public function pending_reminders( int $booking_id, int $after_intent_id, int $limit ) {
		global $wpdb;
		$state_table     = BookingSchema::communication_state_table();
		$activity_table  = BookingSchema::activity_table();
		$after_intent_id = max( 0, $after_intent_id );
		$limit           = max( 1, min( 100, $limit ) );
		$rows            = $wpdb->get_results( $wpdb->prepare( "SELECT a.*, s.status AS communication_status, s.claim_stage AS communication_claim_stage, s.action_id AS communication_action_id, s.updated_activity_id AS communication_updated_activity_id FROM {$state_table} s INNER JOIN {$activity_table} a ON a.id = s.intent_id WHERE s.booking_id = %d AND s.status = 'scheduled' AND s.intent_id > %d ORDER BY s.intent_id ASC LIMIT %d", $booking_id, $after_intent_id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed pending-reminder keyset page joined to exact intents.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_communication_state_read_failed', __( 'Pending booking reminders could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$pending = array();
		foreach ( (array) $rows as $row ) {
			$state = array(
				'intent_id'           => (int) $row['id'],
				'booking_id'          => (int) $row['booking_id'],
				'status'              => $row['communication_status'],
				'claim_stage'         => $row['communication_claim_stage'],
				'action_id'           => null === $row['communication_action_id'] ? null : (int) $row['communication_action_id'],
				'updated_activity_id' => (int) $row['communication_updated_activity_id'],
			);
			unset( $row['communication_status'], $row['communication_claim_stage'], $row['communication_action_id'], $row['communication_updated_activity_id'] );
			$intent = $this->hydrate( $row );
			if ( is_wp_error( $intent ) ) {
				return $intent;
			}
			$pending[] = array(
				'intent' => $intent,
				'state'  => $state,
			);
		}
		return $pending;
	}

	/** Count one marker kind through the intent/kind index. */
	public function communication_attempt_count( int $intent_id, string $kind ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE communication_intent_id = %d AND kind = %s", $intent_id, $kind ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact indexed attempt count.
		if ( '' !== (string) $wpdb->last_error || ! is_numeric( $count ) ) {
			return new \WP_Error( 'booking_communication_state_read_failed', __( 'Booking communication attempts could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return (int) $count;
	}

	/** Return the latest append-only marker for one intent through its index. */
	public function latest_communication_marker( int $intent_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE communication_intent_id = %d ORDER BY id DESC LIMIT 1", $intent_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact indexed projection-consistency check.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_communication_state_read_failed', __( 'Booking communication state could not be verified.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** Advance the current-state projection only from the state just validated. */
	public function update_communication_state( array $current, string $status, ?string $claim_stage, ?int $action_id, int $activity_id ) {
		global $wpdb;
		$updated = $wpdb->update(
			BookingSchema::communication_state_table(),
			array(
				'status'              => $status,
				'claim_stage'         => $claim_stage,
				'action_id'           => $action_id,
				'updated_activity_id' => $activity_id,
				'updated_at'          => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'intent_id'           => (int) $current['intent_id'],
				'booking_id'          => (int) $current['booking_id'],
				'status'              => $current['raw_status'],
				'updated_activity_id' => (int) $current['updated_activity_id'],
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Optimistic transactional projection update.
		if ( 1 !== $updated ) {
			return new \WP_Error( 'booking_communication_state_write_failed', __( 'Booking communication state could not be advanced.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return true;
	}

	/** Reconstruct and validate the complete activity-backed event conversion state. */
	public function event_conversion_state( int $booking_id, string $public_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND (kind IN ('event_conversion_started', 'event_conversion_failed', 'event_converted') OR idempotency_key LIKE %s) ORDER BY id ASC", $booking_id, 'event-conversion:' . $public_id . ':%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Complete narrow conversion history plus colliding keys, never a bounded recent list.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_event_conversion_state_read_failed', __( 'Booking event conversion state could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$source   = 'extrachill-events-booking';
		$identity = hash( 'sha256', $source . "\0" . $public_id );
		$attempts = array();
		foreach ( (array) $rows as $row ) {
			$marker = $this->hydrate( $row );
			if ( is_wp_error( $marker ) ) {
				return $this->conversion_state_error( 'payload', $row['id'] ?? 0 );
			}
			$data    = $marker['payload']['data'];
			$attempt = $data['attempt'] ?? null;
			$kind    = $marker['kind'];
			$key     = sprintf( 'event-conversion:%s:%d:%s', $public_id, (int) $attempt, $kind );
			if ( ! is_int( $attempt ) || $attempt < 1 || ! in_array( $kind, array( 'event_conversion_started', 'event_conversion_failed', 'event_converted' ), true ) || $marker['idempotency_key'] !== $key || ( $data['source'] ?? null ) !== $source || ( $data['source_id'] ?? null ) !== $public_id || ( $data['source_identity'] ?? null ) !== $identity || isset( $attempts[ $attempt ][ $kind ] ) ) {
				return $this->conversion_state_error( 'marker', $marker['id'] );
			}
			if ( 'event_conversion_started' === $kind && ( ! is_int( $data['expected_version'] ?? null ) || $data['expected_version'] < 1 || null !== $marker['external_id'] ) ) {
				return $this->conversion_state_error( 'started', $marker['id'] );
			}
			if ( 'event_conversion_failed' === $kind && ( ! is_string( $data['upstream_code'] ?? null ) || '' === $data['upstream_code'] || ! array_key_exists( 'upstream_data', $data ) || ! is_bool( $data['retryable'] ?? null ) || null !== $marker['external_id'] ) ) {
				return $this->conversion_state_error( 'failed', $marker['id'] );
			}
			if ( 'event_converted' === $kind && ( ! is_int( $data['event_id'] ?? null ) || $data['event_id'] < 1 || (string) $data['event_id'] !== (string) $marker['external_id'] ) ) {
				return $this->conversion_state_error( 'completed', $marker['id'] );
			}
			$attempts[ $attempt ][ $kind ] = $marker;
		}
		if ( empty( $attempts ) ) {
			return array(
				'attempt'   => 0,
				'status'    => 'none',
				'pending'   => false,
				'started'   => null,
				'failed'    => null,
				'completed' => null,
			);
		}
		ksort( $attempts, SORT_NUMERIC );
		$expected_attempt     = 1;
		$latest               = null;
		$previous_terminal_id = 0;
		foreach ( $attempts as $attempt => $markers ) {
			$terminals = (int) isset( $markers['event_conversion_failed'] ) + (int) isset( $markers['event_converted'] );
			$start_id  = (int) ( $markers['event_conversion_started']['id'] ?? 0 );
			$terminal  = $markers['event_conversion_failed'] ?? ( $markers['event_converted'] ?? null );
			if ( $attempt !== $expected_attempt || ! isset( $markers['event_conversion_started'] ) || $terminals > 1 || ( null !== $latest && 'failed' !== $latest['status'] ) || $start_id <= $previous_terminal_id || ( is_array( $terminal ) && (int) $terminal['id'] <= $start_id ) ) {
				return $this->conversion_state_error( 'sequence', $markers['event_conversion_started']['id'] ?? 0 );
			}
			$expected_version = $markers['event_conversion_started']['payload']['data']['expected_version'];
			if ( isset( $markers['event_conversion_failed'] ) && ( $markers['event_conversion_failed']['payload']['data']['booking_version'] ?? null ) !== $expected_version ) {
				return $this->conversion_state_error( 'failed_version', $markers['event_conversion_failed']['id'] );
			}
			if ( isset( $markers['event_converted'] ) && ( $markers['event_converted']['payload']['data']['version'] ?? null ) !== $expected_version + 1 ) {
				return $this->conversion_state_error( 'completed_version', $markers['event_converted']['id'] );
			}
			$latest               = array(
				'attempt'   => $attempt,
				'markers'   => $markers,
				'terminals' => $terminals,
				'status'    => isset( $markers['event_conversion_failed'] ) ? 'failed' : ( isset( $markers['event_converted'] ) ? 'completed' : 'pending' ),
			);
			$previous_terminal_id = is_array( $terminal ) ? (int) $terminal['id'] : 0;
			++$expected_attempt;
		}
		$markers   = $latest['markers'];
		$completed = $markers['event_converted'] ?? null;
		$failed    = $markers['event_conversion_failed'] ?? null;
		return array(
			'attempt'   => $latest['attempt'],
			'status'    => $completed ? 'completed' : ( $failed ? 'failed' : 'pending' ),
			'pending'   => ! $completed && ! $failed,
			'started'   => $markers['event_conversion_started'],
			'failed'    => $failed,
			'completed' => $completed,
		);
	}

	/**
	 * Read the current database error after the latest query.
	 *
	 * Reading through a call keeps each check bound to the query that just ran.
	 *
	 * @phpstan-impure
	 */
	private function last_database_error(): string {
		global $wpdb;
		return (string) $wpdb->last_error;
	}

	/** Return the latest durable booking/event synchronization attempt. */
	public function event_sync_state( int $booking_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$start = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND kind = 'event_sync_started' ORDER BY id DESC LIMIT 1", $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact bounded synchronization state read.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_event_sync_state_read_failed', __( 'Booking event synchronization state could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		if ( ! is_array( $start ) ) {
			return array(
				'pending'  => false,
				'start'    => null,
				'terminal' => null,
			);
		}
		$start = $this->hydrate( $start );
		if ( is_wp_error( $start ) ) {
			return $start;
		}
		$terminal = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND external_id = %s AND kind IN ('event_sync_succeeded', 'event_sync_noop', 'event_sync_conflict', 'event_sync_failed') ORDER BY id DESC LIMIT 1", $booking_id, (string) $start['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact attempt terminal lookup.
		if ( '' !== $this->last_database_error() ) {
			return new \WP_Error( 'booking_event_sync_state_read_failed', __( 'Booking event synchronization state could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$terminal = is_array( $terminal ) ? $this->hydrate( $terminal ) : null;
		$retry    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND external_id = %s AND kind = 'event_sync_retryable' ORDER BY id DESC LIMIT 1", $booking_id, (string) $start['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Latest exact-attempt retry state.
		if ( '' !== $this->last_database_error() ) {
			return new \WP_Error( 'booking_event_sync_state_read_failed', __( 'Booking event synchronization retry state could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$retry = is_array( $retry ) ? $this->hydrate( $retry ) : null;
		if ( is_wp_error( $terminal ) || is_wp_error( $retry ) ) {
			return is_wp_error( $terminal ) ? $terminal : $retry;
		}
		return array(
			'pending'  => null === $terminal,
			'start'    => $start,
			'terminal' => $terminal,
			'retry'    => $retry,
		);
	}

	/** Return the last authoritative event snapshot accepted by this booking. */
	public function latest_event_authority( int $booking_id ) {
		$snapshot = $this->latest_event_snapshot( $booking_id );
		return is_wp_error( $snapshot ) || null === $snapshot ? $snapshot : $snapshot['authority'];
	}

	/** Return the last accepted authority and DME reconciliation fingerprint. */
	public function latest_event_snapshot( int $booking_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND kind IN ('event_sync_succeeded', 'event_sync_noop', 'event_converted') ORDER BY id DESC LIMIT 1", $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded latest authority snapshot read.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_event_sync_state_read_failed', __( 'Booking event synchronization state could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row = $this->hydrate( $row );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$authority   = $row['payload']['data']['authority'] ?? null;
		$fingerprint = (string) ( $row['payload']['data']['fingerprint'] ?? '' );
		return is_array( $authority ) && preg_match( '/^[a-f0-9]{64}$/', $fingerprint )
			? array(
				'authority'   => $authority,
				'fingerprint' => $fingerprint,
				'activity'    => $row,
			)
			: new \WP_Error(
				'booking_event_sync_snapshot_invalid',
				__( 'The booking event synchronization snapshot is incomplete.', 'extrachill-booking' ),
				array(
					'status'     => 409,
					'repairable' => true,
				)
			);
	}

	private function conversion_state_error( string $detail, int $activity_id ): \WP_Error {
		return new \WP_Error(
			'booking_event_conversion_state_invalid',
			__( 'Booking event conversion activity is malformed or inconsistent.', 'extrachill-booking' ),
			array(
				'status'      => 409,
				'repairable'  => true,
				'detail'      => $detail,
				'activity_id' => $activity_id,
			)
		);
	}

	/** Find an existing booking-scoped idempotent activity. */
	public function find_by_idempotency( int $booking_id, string $key ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND idempotency_key = %s LIMIT 1", $booking_id, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Trusted current-prefix table.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_activity_read_failed', __( 'Booking activity idempotency could not be checked.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** Find one booking-scoped activity by exact kind and external receipt. */
	public function find_by_external_id( int $booking_id, string $kind, string $external_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND kind = %s AND external_id = %s ORDER BY id DESC LIMIT 1", $booking_id, sanitize_key( $kind ), $external_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact bounded operation receipt lookup.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_activity_read_failed', __( 'Booking activity could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** List landed source activities that do not yet have outbox requests. */
	public function notification_sources_without_requests( int $limit ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT source.* FROM {$table} source WHERE source.kind IN ('inquiry_submitted', 'assignment_changed', 'status_changed', 'hold_expired', 'event_conversion_failed', 'artist_correction_requested', 'artist_cancellation_requested', 'artist_withdrawn', 'hold_promoted') AND NOT EXISTS (SELECT 1 FROM {$table} request WHERE request.kind IN ('notification_requested', 'notification_source_ignored') AND request.external_id = CAST(source.id AS CHAR)) ORDER BY source.id ASC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Includes all landed notification source kinds.
		return $this->hydrate_rows( $rows, 'booking_notification_source_scan_failed' );
	}

	/** List lifecycle sources whose automatic correspondence is incomplete. */
	public function correspondence_sources_without_completion( int $limit ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT source.* FROM {$table} source WHERE source.kind IN ('inquiry_submitted', 'deal_confirmed', 'hold_promoted') AND NOT EXISTS (SELECT 1 FROM {$table} done WHERE done.kind = 'booking_correspondence_source_completed' AND done.external_id = CAST(source.id AS CHAR)) ORDER BY source.id ASC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded recovery scan over lifecycle sources.
		return $this->hydrate_rows( $rows, 'booking_correspondence_source_scan_failed' );
	}

	/** List pending outbox requests without terminal delivery/suppression records. */
	public function pending_notification_requests( int $limit ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT request.* FROM {$table} request WHERE request.kind = 'notification_requested' AND NOT EXISTS (SELECT 1 FROM {$table} terminal WHERE terminal.kind IN ('notification_delivered', 'notification_suppressed') AND terminal.external_id = CAST(request.id AS CHAR)) AND NOT EXISTS (SELECT 1 FROM {$table} deferred WHERE deferred.kind = 'notification_delivery_attempted' AND deferred.external_id = CAST(request.id AS CHAR) AND deferred.occurred_at > UTC_TIMESTAMP()) ORDER BY request.id ASC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded due-only outbox scan.
		return $this->hydrate_rows( $rows, 'booking_notification_request_scan_failed' );
	}

	/** Read a terminal notification record for one request. */
	public function notification_terminal( int $request_activity_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE external_id = %s AND kind IN ('notification_delivered', 'notification_suppressed') ORDER BY id DESC LIMIT 1", (string) $request_activity_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact request terminal lookup.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_notification_terminal_read_failed', __( 'Booking notification terminal state could not be read.', 'extrachill-booking' ) );
		}
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** Count persisted delivery attempts for one request. */
	public function notification_attempt_count( int $request_activity_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE external_id = %s AND kind = 'notification_delivery_attempted'", (string) $request_activity_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact request attempt count.
		return '' !== (string) $wpdb->last_error || ! is_numeric( $count )
			? new \WP_Error( 'booking_notification_attempt_read_failed', __( 'Booking notification attempts could not be read.', 'extrachill-booking' ) )
			: (int) $count;
	}

	/** Confirm the latest persisted retry due time has elapsed. */
	public function notification_retry_is_due( int $request_activity_id ) {
		global $wpdb;
		$table = BookingSchema::activity_table();
		$due   = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(occurred_at) FROM {$table} WHERE external_id = %s AND kind = 'notification_delivery_attempted'", (string) $request_activity_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact persisted retry schedule.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_notification_retry_schedule_read_failed', __( 'The notification retry schedule could not be read.', 'extrachill-booking' ) );
		}
		return null === $due || '' === $due || (string) $due <= gmdate( 'Y-m-d H:i:s' );
	}

	/** Remove every side effect of one failed inquiry before compensation commits. */
	public function discard_for_booking( int $booking_id ) {
		global $wpdb;
		$deleted = $wpdb->delete( BookingSchema::activity_table(), array( 'booking_id' => $booking_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Failed inquiry compensation only.
		return false === $deleted ? new \WP_Error( 'booking_inquiry_activity_compensation_failed', __( 'Failed inquiry activity could not be removed.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) : true;
	}

	/** Hydrate a query result set or return its database failure. */
	private function hydrate_rows( $rows, string $error_code ) {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return new \WP_Error( $error_code, __( 'Booking notification activity could not be read.', 'extrachill-booking' ) );
		}
		$output = array();
		foreach ( $rows as $row ) {
			$item = $this->hydrate( $row );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			$output[] = $item;
		}
		return $output;
	}

	/** Hydrate one validated activity row. */
	public function hydrate( array $row ) {
		$decoded = json_decode( (string) ( $row['payload'] ?? '' ), true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) || ! array_key_exists( 'version', $decoded ) || ! array_key_exists( 'data', $decoded ) ) {
			return new \WP_Error( 'booking_activity_payload_invalid_json', __( 'Stored activity payload JSON is malformed.', 'extrachill-booking' ), array( 'json_error' => json_last_error_msg() ) );
		}
		if ( ! is_int( $decoded['version'] ) || self::PAYLOAD_VERSION !== $decoded['version'] ) {
			return new \WP_Error( 'booking_activity_payload_version_unsupported', __( 'Stored activity payload version is unsupported.', 'extrachill-booking' ), array( 'version' => $decoded['version'] ) );
		}
		$row['id']         = (int) $row['id'];
		$row['booking_id'] = (int) $row['booking_id'];
		$row['actor_id']   = isset( $row['actor_id'] ) ? (int) $row['actor_id'] : null;
		$row['payload']    = $decoded;
		unset( $row['communication_intent_id'], $row['is_communication'] );
		return $row;
	}

	private function is_communication_kind( string $kind ): bool {
		return 0 === strpos( $kind, 'booking_message_' ) || 0 === strpos( $kind, 'booking_reminder_' );
	}

	private function communication_intent_id( string $kind, array $payload ): ?int {
		if ( ! $this->is_communication_kind( $kind ) || 'booking_message_requested' === $kind ) {
			return null;
		}
		$intent_id = $payload['intent_id'] ?? null;
		return ( is_int( $intent_id ) || ( is_string( $intent_id ) && ctype_digit( $intent_id ) ) ) && (int) $intent_id > 0 ? (int) $intent_id : null;
	}

	private function positive_id( $value, string $field, bool $nullable ) {
		if ( null === $value || '' === $value || 0 === $value || '0' === $value ) {
			return $nullable ? null : new \WP_Error( 'invalid_booking_activity_id', __( 'A positive identifier is required.', 'extrachill-booking' ), array( 'field' => $field ) );
		}
		if ( ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) || (int) $value < 1 ) {
			return new \WP_Error( 'invalid_booking_activity_id', __( 'Identifiers must be positive integers.', 'extrachill-booking' ), array( 'field' => $field ) );
		}
		return (int) $value;
	}

	private function nullable_key( $value, int $length ): ?string {
		$value = mb_substr( sanitize_key( (string) $value ), 0, $length );
		return '' === $value ? null : $value;
	}

	private function nullable_text( $value, int $length ): ?string {
		$value = sanitize_text_field( (string) $value );
		return '' === $value ? null : mb_substr( $value, 0, $length );
	}

	private function datetime( $value ) {
		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $value, new \DateTimeZone( 'UTC' ) );
		return $date && $date->format( 'Y-m-d H:i:s' ) === $value
			? $date->format( 'Y-m-d H:i:s' )
			: new \WP_Error( 'invalid_booking_activity_datetime', __( 'Activity timestamps must use UTC Y-m-d H:i:s format.', 'extrachill-booking' ) );
	}
}

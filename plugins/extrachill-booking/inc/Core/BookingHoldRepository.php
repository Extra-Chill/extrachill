<?php
/**
 * Durable booking holds and venue-space conflict serialization.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Owns hold persistence, expiration, conflicts, and hold-aware transitions. */
class BookingHoldRepository {

	/** Canonical overlaps read per page while checking booking conflicts. */
	private const CANONICAL_OVERLAP_PER_PAGE = 100;

	/** Upper bound on pages read before failing closed. */
	private const CANONICAL_OVERLAP_MAX_PAGES = 10;

	public const STATUSES        = array( 'active', 'backup', 'released', 'expired', 'converted' );
	public const EXPIRY_HOOK     = 'extrachill_events_expire_booking_hold';
	public const SCHEDULER_GROUP = 'extrachill-events-booking-holds';

	/** Shortest per-hold length, matching the venue default hold_ttl_minutes floor. */
	public const MIN_DURATION_MINUTES = 5;

	/** Hold statuses that still have a live expiration clock. */
	public const LIVE_STATUSES = array( 'active', 'backup' );

	/** Booking statuses whose backups can be promoted to the first hold. */
	private const PROMOTABLE_BOOKING_STATUSES = array( 'negotiating', 'held' );

	/** Bounded backup rows evaluated per freed interval. */
	private const BACKUP_BATCH = 100;

	/** @var BookingRepository */
	private $bookings;
	/** @var BookingActivityRepository */
	private $activity;
	/** @var callable Venue capability check; TeamCapabilities::authorize() by default. */
	private $authorization;
	/** @var VenueBookingConfig */
	private $config;
	/** @var bool */
	private $transaction_active = false;
	/** @var array<int, array{hold_id:int, expires_at:string, activity_id:int}> Promotions awaiting post-commit side effects. */
	private $pending_promotions = array();

	public function __construct( ?BookingRepository $bookings = null, ?BookingActivityRepository $activity = null, ?callable $authorization = null, ?VenueBookingConfig $config = null ) {
		$this->bookings      = $bookings ? $bookings : new BookingRepository();
		$this->activity      = $activity ? $activity : new BookingActivityRepository();
		$this->authorization = $authorization ? $authorization : array( TeamCapabilities::class, 'authorize' );
		$this->config        = $config ? $config : new VenueBookingConfig();
	}

	/** Register the cleanup callback outside CLI-only bootstrap paths. */
	public static function register(): void {
		add_action( self::EXPIRY_HOOK, array( self::class, 'expire_scheduled' ), 10, 2 );
	}

	/** Action Scheduler callback. Correctness does not depend on this callback running. */
	public static function expire_scheduled( int $hold_id, int $attempt = 0 ): void {
		$attempt = max( 0, min( 3, $attempt ) );
		$result  = ( new self() )->expire( $hold_id );
		if ( ! is_wp_error( $result ) ) {
			return;
		}
		if ( $attempt < 3 && function_exists( 'as_schedule_single_action' ) ) {
			try {
				$scheduled = as_schedule_single_action( time() + ( MINUTE_IN_SECONDS * ( 2 ** $attempt ) ), self::EXPIRY_HOOK, array( $hold_id, $attempt + 1 ), self::SCHEDULER_GROUP, true );
				if ( ! $scheduled && function_exists( 'do_action' ) ) {
					do_action( 'extrachill_events_booking_hold_schedule_failed', $hold_id, null, new \RuntimeException( 'Booking hold expiration retry was not scheduled.' ) );
				}
			} catch ( \Throwable $throwable ) {
				if ( function_exists( 'do_action' ) ) {
					do_action( 'extrachill_events_booking_hold_schedule_failed', $hold_id, null, $throwable );
				}
			}
		}
		throw new \RuntimeException( 'Booking hold expiration failed.' );
	}

	/** Persist elapsed selected-hold consequences before normal held-state work. */
	public function reconcile_booking( array $booking ) {
		if ( 'held' !== ( $booking['status'] ?? '' ) ) {
			return $booking;
		}
		global $wpdb;
		$table = BookingSchema::holds_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT *, UTC_TIMESTAMP() AS database_now FROM {$table} WHERE booking_id = %d AND venue_term_id = %d AND space_key = %s AND start_at = %s AND end_at = %s AND status = 'active' AND expires_at <= UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1", $booking['id'], $booking['venue_term_id'], $booking['space_key'], $booking['performance_start_at'], $booking['performance_end_at'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Detects only the elapsed exact selected hold by database time.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_reconciliation_failed', __( 'The held booking could not be reconciled.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		if ( ! is_array( $row ) ) {
			return $booking;
		}
		$expired = $this->expire( (int) $row['id'] );
		if ( is_wp_error( $expired ) ) {
			return $expired;
		}
		$refreshed = $this->bookings->get( $booking['id'] );
		return is_array( $refreshed ) ? $refreshed : ( is_wp_error( $refreshed ) ? $refreshed : new \WP_Error( 'booking_not_found', __( 'The booking was not found after reconciliation.', 'extrachill-booking' ) ) );
	}

	/** Reconcile bounded stale batches before status filtering and pagination. */
	public function reconcile_venue( int $venue_id ) {
		global $wpdb;
		$venue_id = absint( $venue_id );
		if ( $venue_id < 1 ) {
			return new \WP_Error( 'invalid_booking_hold_venue', __( 'A venue is required.', 'extrachill-booking' ) );
		}
		$promoted = $this->expire_elapsed_holds_with_backups( $venue_id );
		if ( is_wp_error( $promoted ) ) {
			return $promoted;
		}
		$bookings  = BookingSchema::bookings_table();
		$holds     = BookingSchema::holds_table();
		$processed = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT b.* FROM {$bookings} b INNER JOIN {$holds} h ON h.booking_id = b.id AND h.venue_term_id = b.venue_term_id AND h.space_key = b.space_key AND h.start_at = b.performance_start_at AND h.end_at = b.performance_end_at WHERE b.venue_term_id = %d AND b.status = 'held' AND h.status = 'active' AND h.expires_at <= UTC_TIMESTAMP() ORDER BY b.id ASC LIMIT 100", $venue_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Selects only stale exact held aggregates by database time.
			if ( '' !== (string) $wpdb->last_error ) {
				return new \WP_Error( 'booking_hold_venue_reconciliation_failed', __( 'Held bookings for this venue could not be reconciled.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
			}
			$batch_count = count( (array) $rows );
			foreach ( (array) $rows as $row ) {
				$booking = $this->bookings->hydrate( $row );
				if ( is_wp_error( $booking ) ) {
					return $booking;
				}
				$result = $this->reconcile_booking( $booking );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				++$processed;
			}
			if ( $processed >= 1000 && 100 === $batch_count ) {
				$remaining = $this->venue_has_stale_booking( $venue_id );
				if ( is_wp_error( $remaining ) ) {
					return $remaining;
				}
				if ( $remaining ) {
					return new \WP_Error(
						'booking_hold_venue_reconciliation_limit',
						__( 'More stale held bookings remain for this venue; retry the request.', 'extrachill-booking' ),
						array(
							'status'    => 503,
							'processed' => $processed,
						)
					);
				}
				break;
			}
		} while ( 100 === $batch_count );
		return true;
	}

	/** Reconcile, then read one booking while exact venue authority is locked. */
	public function get_booking_authorized( int $booking_id, int $actor_id ) {
		$booking = $this->bookings->get( $booking_id );
		if ( ! is_array( $booking ) ) {
			return is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) );
		}
		$allowed = $this->authorize_venue_now( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		// Reconciliation is system invariant maintenance with no operator-authored values. It runs before membership locks to preserve advisory -> membership lock order.
		$booking = $this->reconcile_booking( $booking );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		$started = $this->begin_venue_authorized( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$result = $this->bookings->get( $booking_id );
		if ( ! is_array( $result ) ) {
			return $this->rollback( is_wp_error( $result ) ? $result : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
		}
		if ( (int) $result['venue_term_id'] !== (int) $booking['venue_term_id'] ) {
			return $this->rollback( new \WP_Error( 'venue_action_forbidden', __( 'You are not authorized to perform this venue action.', 'extrachill-booking' ), array( 'status' => 403 ) ) );
		}
		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : $result;
	}

	/**
	 * Read booking activity and event state while exact venue authority is locked.
	 *
	 * @param int   $booking_id     Booking ID.
	 * @param int   $actor_id       Acting user ID.
	 * @param array $activity_kinds Activity kinds allowed in the result.
	 */
	public function get_booking_activity_authorized( int $booking_id, int $actor_id, array $activity_kinds ) {
		$booking = $this->bookings->get( $booking_id );
		if ( ! is_array( $booking ) ) {
			return is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) );
		}
		$allowed = $this->authorize_venue_now( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$started = $this->begin_venue_authorized( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$current = $this->bookings->get( $booking_id );
		if ( ! is_array( $current ) ) {
			return $this->rollback( is_wp_error( $current ) ? $current : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
		}
		if ( (int) $current['venue_term_id'] !== (int) $booking['venue_term_id'] ) {
			return $this->rollback( new \WP_Error( 'venue_action_forbidden', __( 'You are not authorized to perform this venue action.', 'extrachill-booking' ), array( 'status' => 403 ) ) );
		}

		$activity   = $this->activity->list_for_booking_kinds( $booking_id, $activity_kinds, 200 );
		$conversion = $this->activity->event_conversion_state( $booking_id, $current['public_id'] );
		$sync       = $this->activity->event_sync_state( $booking_id );
		foreach ( array( $activity, $conversion, $sync ) as $result ) {
			if ( is_wp_error( $result ) ) {
				return $this->rollback( $result );
			}
		}
		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : array(
			'activity'   => $activity,
			'conversion' => $conversion,
			'sync'       => $sync,
		);
	}

	/** Reconcile, then list bookings while exact venue authority is locked. */
	public function list_bookings_authorized( array $filters, int $actor_id ) {
		$venue_id = absint( $filters['venue_term_id'] ?? 0 );
		$allowed  = $this->authorize_venue_now( $venue_id, $actor_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		// System reconciliation stays outside membership transactions; final private output is protected by locked reauthorization below.
		$reconciled = $this->reconcile_venue( $venue_id );
		if ( is_wp_error( $reconciled ) ) {
			return $reconciled;
		}
		$started = $this->begin_venue_authorized( $venue_id, $actor_id );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$result = $this->bookings->list( $filters );
		if ( ! is_array( $result ) ) {
			return $this->rollback( $result );
		}
		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : $result;
	}

	/** Expire elapsed first holds with live backups so their queues advance without the scheduler. */
	private function expire_elapsed_holds_with_backups( int $venue_id ) {
		$backups = $this->live_backups( array( 'venue_term_id' => $venue_id ) );
		if ( is_wp_error( $backups ) ) {
			return $backups;
		}
		$seen = array();
		foreach ( $backups as $backup ) {
			$key = $backup['space_key'] . '|' . $backup['start_at'] . '|' . $backup['end_at'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$elapsed      = $this->elapsed_active_holds_overlapping( $venue_id, (string) $backup['space_key'], (string) $backup['start_at'], (string) $backup['end_at'] );
			if ( is_wp_error( $elapsed ) ) {
				return $elapsed;
			}
			foreach ( $elapsed as $hold ) {
				$expired = $this->expire( (int) $hold['id'] );
				if ( is_wp_error( $expired ) ) {
					return $expired;
				}
			}
		}
		return true;
	}

	/** Check whether stale exact held state remains after the operational cap. */
	private function venue_has_stale_booking( int $venue_id ) {
		global $wpdb;
		$bookings = BookingSchema::bookings_table();
		$holds    = BookingSchema::holds_table();
		$row      = $wpdb->get_var( $wpdb->prepare( "SELECT b.id FROM {$bookings} b INNER JOIN {$holds} h ON h.booking_id = b.id AND h.venue_term_id = b.venue_term_id AND h.space_key = b.space_key AND h.start_at = b.performance_start_at AND h.end_at = b.performance_end_at WHERE b.venue_term_id = %d AND b.status = 'held' AND h.status = 'active' AND h.expires_at <= UTC_TIMESTAMP() LIMIT 1", $venue_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cheap database-time post-cap existence check.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_venue_reconciliation_failed', __( 'Remaining stale held bookings could not be checked.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return null !== $row;
	}

	/** Fresh early authorization before any reconciliation mutation. */
	private function authorize_venue_now( int $venue_id, int $actor_id ) {
		$allowed = ( $this->authorization )( 'ec_access_venue', $venue_id, $actor_id );
		return true === $allowed ? true : ( is_wp_error( $allowed ) ? $allowed : new \WP_Error( 'venue_action_forbidden', __( 'You are not authorized to perform this venue action.', 'extrachill-booking' ), array( 'status' => 403 ) ) );
	}

	/** Select the authoritative performance under the venue-space conflict lock. */
	public function select_performance( int $booking_id, int $expected_version, string $space_key, string $start_at, string $end_at, int $actor_id ) {
		$booking = $this->bookings->get( $booking_id );
		if ( ! is_array( $booking ) ) {
			return is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) );
		}
		$allowed = $this->authorize_venue_now( $booking['venue_term_id'], $actor_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$space_key = mb_substr( sanitize_key( $space_key ), 0, 64 );
		if ( '' === $space_key || ! $this->valid_datetime( $start_at ) || ! $this->valid_datetime( $end_at ) || $end_at <= $start_at ) {
			return new \WP_Error( 'invalid_booking_performance', __( 'A configured space and strict UTC performance range are required.', 'extrachill-booking' ), array( 'status' => 400 ) );
		}
		$venue_id = (int) $booking['venue_term_id'];
		return $this->with_booking_locks(
			(int) $booking['venue_term_id'],
			$space_key,
			function () use ( $booking_id, $expected_version, $space_key, $start_at, $end_at, $actor_id, $venue_id ) {
				$started = $this->begin_authorized( $venue_id, $actor_id );
				if ( is_wp_error( $started ) ) {
					return $started;
				}
				$current = $this->bookings->get( $booking_id );
				if ( ! is_array( $current ) ) {
					return $this->rollback( is_wp_error( $current ) ? $current : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
				}
				if ( (int) $current['version'] !== $expected_version ) {
					return $this->rollback( $this->booking_version_conflict( $current ) );
				}
				if ( ! in_array( $current['status'], array( 'under_review', 'negotiating' ), true ) ) {
					return $this->rollback(
						new \WP_Error(
							'booking_performance_status_forbidden',
							__( 'Performance selection is not allowed in the current booking status.', 'extrachill-booking' ),
							array(
								'status'         => 409,
								'booking_status' => $current['status'],
							)
						)
					);
				}
				global $wpdb;
				$locked_venue = $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->terms} WHERE term_id = %d FOR UPDATE", $current['venue_term_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serializes configured-space reads.
				if ( '' !== (string) $wpdb->last_error || (int) $locked_venue !== (int) $current['venue_term_id'] ) {
					return $this->rollback( new \WP_Error( 'booking_performance_venue_lock_failed', __( 'The venue performance configuration could not be locked.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) );
				}
				wp_cache_delete( $current['venue_term_id'], 'term_meta' );
				$config = $this->config->get( $current['venue_term_id'] );
				if ( is_wp_error( $config ) ) {
					return $this->rollback( $config );
				}
				if ( ! $this->configured_space( $config, $space_key ) ) {
					return $this->rollback( new \WP_Error( 'booking_performance_space_invalid', __( 'The selected booking space is not configured for this venue.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
				}
				$proposed                         = $current;
				$proposed['space_key']            = $space_key;
				$proposed['performance_start_at'] = $start_at;
				$proposed['performance_end_at']   = $end_at;
				$conflict                         = $this->find_conflict( $proposed, 0 );
				if ( is_wp_error( $conflict ) || $conflict ) {
					return $this->rollback( is_wp_error( $conflict ) ? $conflict : $this->conflict_error( $conflict ) );
				}
				if ( $current['space_key'] === $space_key && $current['performance_start_at'] === $start_at && $current['performance_end_at'] === $end_at ) {
					$committed = $this->commit();
					return is_wp_error( $committed ) ? $committed : $current;
				}
				$now    = gmdate( 'Y-m-d H:i:s' );
				$table  = BookingSchema::bookings_table();
				$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET space_key = %s, performance_start_at = %s, performance_end_at = %s, version = version + 1, updated_at = %s WHERE id = %d AND version = %d", $space_key, $start_at, $end_at, $now, $booking_id, $expected_version ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic authoritative selection.
				if ( 1 !== $result ) {
					return $this->rollback( false === $result ? new \WP_Error( 'booking_performance_update_failed', __( 'The performance selection could not be saved.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) : $this->booking_version_conflict( $this->bookings->get( $booking_id ) ) );
				}
				$event = $this->activity->append(
					array(
						'booking_id' => $booking_id,
						'kind'       => 'performance_selected',
						'actor_type' => 'user',
						'actor_id'   => $actor_id,
						'payload'    => array(
							'before'  => array(
								'space_key' => $current['space_key'],
								'start_at'  => $current['performance_start_at'],
								'end_at'    => $current['performance_end_at'],
							),
							'after'   => array(
								'space_key' => $space_key,
								'start_at'  => $start_at,
								'end_at'    => $end_at,
							),
							'version' => $expected_version + 1,
						),
					)
				);
				if ( is_wp_error( $event ) ) {
					return $this->rollback( $event );
				}
				$committed = $this->commit();
				return is_wp_error( $committed ) ? $committed : $this->bookings->get( $booking_id );
			}
		);
	}

	/**
	 * Create a hold entirely from persisted booking selection fields.
	 *
	 * @param int      $booking_id               Booking ID.
	 * @param int      $expected_booking_version Expected booking version.
	 * @param int      $actor_id                 Acting user ID.
	 * @param int|null $duration_minutes         Optional per-hold length; null uses the venue default.
	 * @param bool     $allow_backup             Queue behind another booking's active hold instead of failing.
	 */
	public function create( int $booking_id, int $expected_booking_version, int $actor_id, ?int $duration_minutes = null, bool $allow_backup = false ) {
		$duration = $this->validate_duration( $duration_minutes );
		if ( is_wp_error( $duration ) ) {
			return $duration;
		}
		$booking = $this->bookings->get( $booking_id );
		if ( is_wp_error( $booking ) || ! is_array( $booking ) ) {
			return is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) );
		}
		$booking = $this->reconcile_booking( $booking );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		if ( (int) $booking['version'] !== $expected_booking_version ) {
			return $this->booking_version_conflict( $booking );
		}
		$selection = $this->selection( $booking );
		if ( is_wp_error( $selection ) ) {
			return $selection;
		}
		$venue_id = (int) $booking['venue_term_id'];
		$result   = $this->with_booking_locks(
			$venue_id,
			(string) $booking['space_key'],
			function () use ( $booking_id, $expected_booking_version, $actor_id, $venue_id, $duration_minutes, $allow_backup ) {
				$started = $this->begin_authorized( $venue_id, $actor_id );
				if ( is_wp_error( $started ) ) {
					return $started;
				}
				$booking = $this->bookings->get( $booking_id );
				if ( is_wp_error( $booking ) || ! is_array( $booking ) ) {
					return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
				}
				if ( (int) $booking['version'] !== $expected_booking_version ) {
					return $this->rollback( $this->booking_version_conflict( $booking ) );
				}
				if ( ! in_array( $booking['status'], array( 'negotiating', 'held' ), true ) ) {
					return $this->rollback(
						new \WP_Error(
							'booking_hold_status_forbidden',
							__( 'Holds can only be created for negotiating or held bookings.', 'extrachill-booking' ),
							array(
								'status'         => 409,
								'booking_status' => $booking['status'],
							)
						)
					);
				}
				$selection = $this->selection( $booking );
				if ( is_wp_error( $selection ) ) {
					return $this->rollback( $selection );
				}
				$config = $this->config->get( $booking['venue_term_id'] );
				if ( is_wp_error( $config ) ) {
					return $this->rollback( $config );
				}
				if ( ! $this->configured_space( $config, $booking['space_key'] ) ) {
					return $this->rollback( new \WP_Error( 'booking_hold_space_invalid', __( 'The selected booking space is not configured for this venue.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
				}
				$existing = $this->has_other_matching_active_hold( $booking, 0 );
				if ( is_wp_error( $existing ) ) {
					return $this->rollback( $existing );
				}
				if ( $existing ) {
					return $this->rollback( new \WP_Error( 'booking_hold_already_active', __( 'An exact active hold already exists for this booking selection.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
				}
				$queued = $this->has_matching_backup_hold( $booking );
				if ( is_wp_error( $queued ) ) {
					return $this->rollback( $queued );
				}
				if ( $queued ) {
					return $this->rollback( new \WP_Error( 'booking_hold_already_queued', __( 'This booking is already queued as a backup for this date and space.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
				}
				$status   = 'active';
				$conflict = $this->find_conflict( $booking, 0 );
				if ( is_wp_error( $conflict ) ) {
					return $this->rollback( $conflict );
				}
				if ( $conflict && $allow_backup && 'hold' === ( $conflict['conflict_type'] ?? '' ) ) {
					// Only another booking's active first hold may be queued behind; a filled date never accepts backups.
					$filled = $this->find_conflict( $booking, 0, false );
					if ( is_wp_error( $filled ) ) {
						return $this->rollback( $filled );
					}
					if ( $filled ) {
						return $this->rollback( $this->conflict_error( $filled ) );
					}
					$status   = 'backup';
					$conflict = null;
				}
				if ( $conflict ) {
					return $this->rollback( $this->conflict_error( $conflict ) );
				}

				global $wpdb;
				$minutes = null === $duration_minutes ? (int) $config['hold_ttl_minutes'] : $duration_minutes;
				$clock   = $this->hold_clock( $minutes );
				if ( is_wp_error( $clock ) ) {
					return $this->rollback( $clock );
				}
				$now       = $clock['current_at'];
				$expires   = $clock['expires_at'];
				$bookings  = BookingSchema::bookings_table();
				$increment = $wpdb->query( $wpdb->prepare( "UPDATE {$bookings} SET version = version + 1, updated_at = %s WHERE id = %d AND version = %d", $now, $booking_id, $expected_booking_version ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate optimistic mutation.
				if ( false === $increment ) {
					return $this->rollback( new \WP_Error( 'booking_hold_booking_update_failed', __( 'The booking could not be updated for the hold.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) );
				}
				if ( 0 === $increment ) {
					return $this->rollback( $this->booking_version_conflict( $this->bookings->get( $booking_id ) ) );
				}
				$row = array(
					'booking_id'           => $booking_id,
					'venue_term_id'        => $booking['venue_term_id'],
					'space_key'            => $booking['space_key'],
					'start_at'             => $booking['performance_start_at'],
					'end_at'               => $booking['performance_end_at'],
					'expires_at'           => $expires,
					'status'               => $status,
					'version'              => 1,
					'duration_minutes'     => $minutes,
					'promoted_at'          => null,
					'created_by_user_id'   => $actor_id,
					'created_at'           => $now,
					'updated_at'           => $now,
					'released_at'          => null,
					'released_by_user_id'  => null,
					'release_reason'       => null,
					'expired_at'           => null,
					'converted_at'         => null,
					'converted_by_user_id' => null,
				);
				if ( false === $wpdb->insert( BookingSchema::holds_table(), $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Private hold insert.
					return $this->rollback( new \WP_Error( 'booking_hold_create_failed', __( 'The booking hold could not be created.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) );
				}
				$hold_id  = (int) $wpdb->insert_id;
				$position = null;
				if ( 'backup' === $status ) {
					$position = $this->queue_position( array_merge( $row, array( 'id' => $hold_id ) ) );
					if ( is_wp_error( $position ) ) {
						return $this->rollback( $position );
					}
				}
				$event = $this->activity->append(
					array(
						'booking_id' => $booking_id,
						'kind'       => 'hold_created',
						'actor_type' => 'user',
						'actor_id'   => $actor_id,
						'payload'    => array(
							'hold_id'          => $hold_id,
							'expires_at'       => $expires,
							'status'           => $status,
							'duration_minutes' => $minutes,
							'queue_position'   => $position,
							'version'          => $expected_booking_version + 1,
						),
					)
				);
				if ( is_wp_error( $event ) ) {
					return $this->rollback( $event );
				}
				$hold      = $this->hydrate(
					array_merge(
						$row,
						array(
							'id'             => $hold_id,
							'database_now'   => $now,
							'queue_position' => $position,
						)
					)
				);
				$committed = $this->commit();
				if ( is_wp_error( $committed ) ) {
					return $committed;
				}
				return array(
					'hold'            => $hold,
					'booking_version' => $expected_booking_version + 1,
					'_schedule'       => array( $hold_id, $expires ),
				);
			}
		);
		if ( is_array( $result ) && isset( $result['_schedule'] ) ) {
			$this->schedule( $result['_schedule'][0], $result['_schedule'][1] );
			unset( $result['_schedule'] );
		}
		return $result;
	}

	/** Release one active hold at its optimistic version. Booking version is unchanged. */
	public function release( int $hold_id, int $expected_version, int $actor_id, string $reason ) {
		$reason = mb_substr( sanitize_text_field( $reason ), 0, 255 );
		if ( '' === $reason ) {
			return new \WP_Error( 'booking_hold_release_reason_required', __( 'A release reason is required.', 'extrachill-booking' ), array( 'status' => 400 ) );
		}
		$hold = $this->raw_get( $hold_id );
		if ( is_wp_error( $hold ) || ! is_array( $hold ) ) {
			return is_wp_error( $hold ) ? $hold : new \WP_Error( 'booking_hold_not_found', __( 'The booking hold was not found.', 'extrachill-booking' ) );
		}
		$elapsed = $this->hold_is_elapsed( $hold_id, (string) $hold['status'] );
		if ( is_wp_error( $elapsed ) ) {
			return $elapsed;
		}
		if ( in_array( $hold['status'], self::LIVE_STATUSES, true ) && $elapsed ) {
			$reconciled = $this->reconcile_hold_booking( $hold );
			return is_wp_error( $reconciled ) ? $reconciled : $this->hold_not_active_error();
		}
		$venue_id = (int) $hold['venue_term_id'];
		$result   = $this->with_booking_locks(
			$venue_id,
			(string) $hold['space_key'],
			function () use ( $hold_id, $expected_version, $actor_id, $reason, $venue_id ) {
				$started = $this->begin_authorized( $venue_id, $actor_id );
				if ( is_wp_error( $started ) ) {
					return $started;
				}
				$hold = $this->raw_get( $hold_id );
				if ( is_wp_error( $hold ) || ! is_array( $hold ) ) {
					return $this->rollback( is_wp_error( $hold ) ? $hold : new \WP_Error( 'booking_hold_not_found', __( 'The booking hold was not found.', 'extrachill-booking' ) ) );
				}
				$elapsed = $this->hold_is_elapsed( $hold_id, (string) $hold['status'] );
				if ( is_wp_error( $elapsed ) ) {
					return $this->rollback( $elapsed );
				}
				if ( ! in_array( $hold['status'], self::LIVE_STATUSES, true ) || $elapsed ) {
					return $this->rollback( new \WP_Error( 'booking_hold_reconcile_after_release_lock', 'internal' ) );
				}
				if ( (int) $hold['version'] !== $expected_version ) {
					return $this->rollback(
						new \WP_Error(
							'booking_hold_version_conflict',
							__( 'The booking hold changed since it was read.', 'extrachill-booking' ),
							array(
								'status'          => 409,
								'current_version' => $hold['version'],
							)
						)
					);
				}
				$booking = $this->bookings->get( $hold['booking_id'] );
				if ( ! is_array( $booking ) ) {
					return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
				}
				if ( 'held' === $booking['status'] && $this->hold_matches_booking( $hold, $booking ) ) {
					return $this->rollback( new \WP_Error( 'booking_held_hold_release_forbidden', __( 'Transition the held booking before releasing its selected hold.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
				}
				$released = $this->release_hold( $hold_id, $expected_version, $actor_id, $reason, (string) $hold['status'] );
				if ( is_wp_error( $released ) ) {
					return $this->rollback( $released );
				}
				if ( ! $released ) {
					$latest = $this->raw_get( $hold_id );
					if ( is_wp_error( $latest ) || ! is_array( $latest ) ) {
						return $this->rollback( is_wp_error( $latest ) ? $latest : new \WP_Error( 'booking_hold_not_found', __( 'The booking hold was not found.', 'extrachill-booking' ) ) );
					}
					if ( (int) $latest['version'] !== $expected_version ) {
						return $this->rollback(
							new \WP_Error(
								'booking_hold_version_conflict',
								__( 'The booking hold changed since it was read.', 'extrachill-booking' ),
								array(
									'status'          => 409,
									'current_version' => $latest['version'],
								)
							)
						);
					}
					$elapsed = $this->hold_is_elapsed( $hold_id, (string) $latest['status'] );
					if ( is_wp_error( $elapsed ) ) {
						return $this->rollback( $elapsed );
					}
					if ( ! in_array( $latest['status'], self::LIVE_STATUSES, true ) || $elapsed ) {
						return $this->rollback( new \WP_Error( 'booking_hold_reconcile_after_release_lock', 'internal' ) );
					}
					return $this->rollback( new \WP_Error( 'booking_hold_update_failed', __( 'The booking hold could not be released.', 'extrachill-booking' ) ) );
				}
				$event = $this->activity->append(
					array(
						'booking_id' => $hold['booking_id'],
						'kind'       => 'hold_released',
						'actor_type' => 'user',
						'actor_id'   => $actor_id,
						'payload'    => array(
							'hold_id'     => $hold_id,
							'reason'      => $reason,
							'hold_status' => $hold['status'],
						),
					)
				);
				if ( is_wp_error( $event ) ) {
					return $this->rollback( $event );
				}
				if ( 'active' === $hold['status'] ) {
					$promoted = $this->promote_backups( $hold, 'first_hold_released' );
					if ( is_wp_error( $promoted ) ) {
						return $this->rollback( $promoted );
					}
				}
				$output    = $this->hydrate(
					array_merge(
						$hold,
						array(
							'status'              => 'released',
							'version'             => $expected_version + 1,
							'updated_at'          => gmdate( 'Y-m-d H:i:s' ),
							'released_at'         => gmdate( 'Y-m-d H:i:s' ),
							'released_by_user_id' => $actor_id,
							'release_reason'      => $reason,
						)
					)
				);
				$committed = $this->commit();
				return is_wp_error( $committed ) ? $committed : $output;
			}
		);
		if ( is_wp_error( $result ) && 'booking_hold_reconcile_after_release_lock' === $result->get_error_code() ) {
			$reconciled = $this->reconcile_hold_booking( $hold );
			return is_wp_error( $reconciled ) ? $reconciled : $this->hold_not_active_error();
		}
		return $result;
	}

	/** Get one stable hold record. */
	public function get( int $hold_id ) {
		$hold = $this->raw_get( $hold_id );
		return is_array( $hold ) ? $this->hydrate( $hold ) : $hold;
	}

	/** Read every converted hold matching the booking's authoritative selection. */
	public function converted_for_booking( array $booking ) {
		global $wpdb;
		$table = BookingSchema::holds_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND venue_term_id = %d AND space_key = %s AND start_at = %s AND end_at = %s AND status = 'converted' AND converted_at IS NOT NULL ORDER BY id ASC", $booking['id'], $booking['venue_term_id'], $booking['space_key'], $booking['performance_start_at'], $booking['performance_end_at'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Focused exact converted-selection read.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_converted_hold_read_failed', __( 'The converted booking hold could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return array_map( array( $this, 'hydrate' ), (array) $rows );
	}

	/** Read one stored hold without applying its effective elapsed status. */
	private function raw_get( int $hold_id ) {
		global $wpdb;
		$table = BookingSchema::holds_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT *, UTC_TIMESTAMP() AS database_now FROM {$table} WHERE id = %d LIMIT 1", $hold_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current-prefix private table with authoritative clock.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_read_failed', __( 'The booking hold could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return is_array( $row ) ? $this->hydrate( $row, false ) : null;
	}

	/** List bounded holds after transaction-time exact venue reauthorization. */
	public function list( array $filters, int $actor_id ) {
		global $wpdb;
		$venue_id = absint( $filters['venue_term_id'] ?? 0 );
		if ( $venue_id < 1 ) {
			return new \WP_Error( 'invalid_booking_hold_venue', __( 'A venue is required.', 'extrachill-booking' ) );
		}
		// Advance backup queues whose first hold elapsed before the scheduler ran; system maintenance stays outside the membership transaction.
		$advanced = $this->expire_elapsed_holds_with_backups( $venue_id );
		if ( is_wp_error( $advanced ) ) {
			return $advanced;
		}
		$where  = array( 'venue_term_id = %d' );
		$values = array( $venue_id );
		if ( ! empty( $filters['booking_id'] ) ) {
			$where[]  = 'booking_id = %d';
			$values[] = absint( $filters['booking_id'] );
		}
		$status = $filters['status'] ?? null;
		if ( ! empty( $status ) ) {
			if ( ! in_array( $filters['status'], self::STATUSES, true ) ) {
				return new \WP_Error( 'invalid_booking_hold_status', __( 'The booking hold status is invalid.', 'extrachill-booking' ) );
			}
		}
		foreach ( array(
			'range_start' => 'end_at > %s',
			'range_end'   => 'start_at < %s',
		) as $field => $clause ) {
			if ( ! empty( $filters[ $field ] ) ) {
				if ( ! $this->valid_datetime( $filters[ $field ] ) ) {
					return new \WP_Error( 'invalid_booking_hold_datetime', __( 'Hold range filters must use UTC Y-m-d H:i:s format.', 'extrachill-booking' ), array( 'field' => $field ) );
				}
				$where[]  = $clause;
				$values[] = $filters[ $field ];
			}
		}
		$limit   = max( 1, min( 100, absint( $filters['limit'] ?? 50 ) ) );
		$offset  = max( 0, min( 10000, absint( $filters['offset'] ?? 0 ) ) );
		$started = $this->begin_venue_authorized( $venue_id, $actor_id );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		if ( 'active' === $status ) {
			$where[] = "status = 'active' AND expires_at > UTC_TIMESTAMP()";
		} elseif ( 'backup' === $status ) {
			$where[] = "status = 'backup' AND expires_at > UTC_TIMESTAMP()";
		} elseif ( 'expired' === $status ) {
			$where[] = "(status = 'expired' OR (status IN ('active', 'backup') AND expires_at <= UTC_TIMESTAMP()))";
		} elseif ( ! empty( $status ) ) {
			$where[]  = 'status = %s';
			$values[] = $status;
		}
		$values[] = $limit;
		$values[] = $offset;
		$table    = BookingSchema::holds_table();
		$sql      = "SELECT *, UTC_TIMESTAMP() AS database_now FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clauses are internal.
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Values prepared.
		if ( '' !== (string) $wpdb->last_error ) {
			return $this->rollback( new \WP_Error( 'booking_hold_list_failed', __( 'Booking holds could not be listed.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) );
		}
		$output = array();
		foreach ( (array) $rows as $row ) {
			$hold = $this->hydrate( $row );
			if ( 'backup' === $hold['status'] ) {
				$position = $this->queue_position( $hold );
				if ( is_wp_error( $position ) ) {
					return $this->rollback( $position );
				}
				$hold['queue_position'] = $position;
			}
			$output[] = $hold;
		}
		$committed = $this->commit();
		return is_wp_error( $committed ) ? $committed : $output;
	}

	/** Expire an elapsed active or backup hold idempotently under its venue-space lock. */
	public function expire( int $hold_id ) {
		$hold = $this->raw_get( $hold_id );
		if ( ! is_array( $hold ) || ! in_array( $hold['status'], self::LIVE_STATUSES, true ) ) {
			return is_array( $hold ) ? $this->hydrate( $hold ) : $hold;
		}
		$elapsed = $this->hold_is_elapsed( $hold_id, (string) $hold['status'] );
		if ( is_wp_error( $elapsed ) || ! $elapsed ) {
			return is_wp_error( $elapsed ) ? $elapsed : $this->hydrate( $hold );
		}
		return $this->with_booking_locks(
			(int) $hold['venue_term_id'],
			(string) $hold['space_key'],
			function () use ( $hold_id ) {
				$hold = $this->raw_get( $hold_id );
				if ( ! is_array( $hold ) || ! in_array( $hold['status'], self::LIVE_STATUSES, true ) ) {
					return is_array( $hold ) ? $this->hydrate( $hold ) : $hold;
				}
				$elapsed = $this->hold_is_elapsed( $hold_id, (string) $hold['status'] );
				if ( is_wp_error( $elapsed ) || ! $elapsed ) {
					return is_wp_error( $elapsed ) ? $elapsed : $this->hydrate( $hold );
				}
				global $wpdb;
				$started = $this->begin();
				if ( is_wp_error( $started ) ) {
					return $started;
				}
				$hold = $this->raw_get( $hold_id );
				if ( ! is_array( $hold ) || ! in_array( $hold['status'], self::LIVE_STATUSES, true ) ) {
					$committed = $this->commit();
					return is_wp_error( $committed ) ? $committed : ( is_array( $hold ) ? $this->hydrate( $hold ) : $hold );
				}
				$elapsed = $this->hold_is_elapsed( $hold_id, (string) $hold['status'] );
				if ( is_wp_error( $elapsed ) ) {
					return $this->rollback( $elapsed );
				}
				if ( ! $elapsed ) {
					$committed = $this->commit();
					return is_wp_error( $committed ) ? $committed : $this->hydrate( $hold );
				}
				$booking = $this->bookings->get( $hold['booking_id'] );
				if ( ! is_array( $booking ) ) {
					return $this->rollback( is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) ) );
				}
				$now    = gmdate( 'Y-m-d H:i:s' );
				$result = $this->update_hold( $hold_id, $hold['version'], 'expired', array( 'expired_at' => gmdate( 'Y-m-d H:i:s' ) ) );
				if ( is_wp_error( $result ) ) {
					return $this->rollback( $result );
				}
				$event = $this->activity->append(
					array(
						'booking_id' => $hold['booking_id'],
						'kind'       => 'hold_expired',
						'payload'    => 'backup' === $hold['status'] ? array(
							'hold_id'     => $hold_id,
							'hold_status' => 'backup',
						) : array( 'hold_id' => $hold_id ),
					)
				);
				if ( is_wp_error( $event ) ) {
					return $this->rollback( $event );
				}
				$other_hold = false;
				if ( 'active' === $hold['status'] && 'held' === $booking['status'] && $this->hold_matches_booking( $hold, $booking ) ) {
					$other_hold = $this->has_other_matching_active_hold( $booking, $hold_id );
					if ( is_wp_error( $other_hold ) ) {
						return $this->rollback( $other_hold );
					}
				}
				if ( 'active' === $hold['status'] && 'held' === $booking['status'] && $this->hold_matches_booking( $hold, $booking ) && ! $other_hold ) {
					$table   = BookingSchema::bookings_table();
					$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'negotiating', version = version + 1, updated_at = %s WHERE id = %d AND version = %d AND status = 'held'", $now, $booking['id'], $booking['version'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Expiry preserves the held-state invariant optimistically.
					if ( 1 !== $changed ) {
						return $this->rollback( false === $changed ? new \WP_Error( 'booking_hold_expiry_booking_update_failed', __( 'The held booking could not be reopened after expiry.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) : $this->booking_version_conflict( $this->bookings->get( $booking['id'] ) ) );
					}
					$status_event = $this->activity->append(
						array(
							'booking_id' => $booking['id'],
							'kind'       => 'status_changed',
							'actor_type' => 'system',
							'payload'    => array(
								'from_status' => 'held',
								'to_status'   => 'negotiating',
								'reason'      => 'selected_hold_expired',
								'hold_id'     => $hold_id,
								'version'     => $booking['version'] + 1,
							),
						)
					);
					if ( is_wp_error( $status_event ) ) {
						return $this->rollback( $status_event );
					}
				}
				if ( 'active' === $hold['status'] ) {
					$promoted = $this->promote_backups( $hold, 'first_hold_expired' );
					if ( is_wp_error( $promoted ) ) {
						return $this->rollback( $promoted );
					}
				}
				$output    = $this->hydrate(
					array_merge(
						$hold,
						array(
							'status'     => 'expired',
							'version'    => $hold['version'] + 1,
							'updated_at' => $now,
							'expired_at' => $now,
						)
					)
				);
				$committed = $this->commit();
				if ( is_wp_error( $committed ) ) {
					return $committed;
				}
				BookingNotificationService::emit( BookingNotificationService::TYPE_HOLD_EXPIRED, (int) $event['id'] );
				return $output;
			}
		);
	}

	/** Apply a hold-aware lifecycle transition as one aggregate mutation. */
	public function transition( array $booking, string $to_status, int $expected_version, int $actor_id, ?string $note ) {
		$hold = $this->matching_active_hold( $booking );
		if ( is_wp_error( $hold ) ) {
			return $hold;
		}
		if ( in_array( $to_status, array( 'held', 'confirmed' ), true ) && ! is_array( $hold ) ) {
			return new \WP_Error( 'booking_matching_hold_required', __( 'This transition requires an exact active unexpired hold.', 'extrachill-booking' ), array( 'status' => 409 ) );
		}
		$space_key = is_array( $hold ) ? (string) $hold['space_key'] : (string) $booking['space_key'];
		return $this->with_booking_locks(
			(int) $booking['venue_term_id'],
			$space_key,
			function () use ( $booking, $to_status, $expected_version, $actor_id, $note ) {
				$started = $this->begin_authorized( $booking['venue_term_id'], $actor_id );
				if ( is_wp_error( $started ) ) {
					return $started;
				}
				$current = $this->bookings->get( $booking['id'] );
				if ( ! is_array( $current ) || (int) $current['version'] !== $expected_version ) {
					return $this->rollback( $this->booking_version_conflict( $current ) );
				}
				$hold = $this->matching_active_hold( $current );
				if ( in_array( $to_status, array( 'held', 'confirmed' ), true ) && ! is_array( $hold ) ) {
					return $this->rollback( new \WP_Error( 'booking_matching_hold_required', __( 'This transition requires an exact active unexpired hold.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
				}
				if ( 'confirmed' === $to_status ) {
					if ( empty( $current['deal']['data'] ) ) {
						return $this->rollback( new \WP_Error( 'booking_confirmation_deal_required', __( 'Confirmation requires deal terms.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
					}
					$normalized_deal = BookingMutationService::normalize_deal_document( $current['deal']['data'] );
					if ( is_wp_error( $normalized_deal ) || ! BookingMutationService::documents_equal( $normalized_deal, $current['deal']['data'] ) ) {
						return $this->rollback( new \WP_Error( 'booking_confirmation_deal_invalid', __( 'Confirmation requires a normalized complete draft deal.', 'extrachill-booking' ), array( 'status' => 409 ) ) );
					}
					$conflict = $this->find_conflict( $current, $hold['id'] );
					if ( is_wp_error( $conflict ) ) {
						return $this->rollback( $conflict );
					}
					if ( $conflict ) {
						return $this->rollback( $this->conflict_error( $conflict ) );
					}
				}
				global $wpdb;
				$table = BookingSchema::bookings_table();
				$now   = gmdate( 'Y-m-d H:i:s' );
				if ( 'confirmed' === $to_status ) {
					$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, confirmed_deal_payload = deal_payload, version = version + 1, updated_at = %s WHERE id = %d AND version = %d AND confirmed_deal_payload IS NULL", $to_status, $now, $current['id'], $expected_version ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Freezes the exact stored draft while transitioning.
				} else {
					$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, version = version + 1, updated_at = %s WHERE id = %d AND version = %d", $to_status, $now, $current['id'], $expected_version ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate transition.
				}
				if ( 1 !== $result ) {
					return $this->rollback( false === $result ? new \WP_Error( 'booking_update_failed', __( 'The booking could not be updated.', 'extrachill-booking' ) ) : $this->booking_version_conflict( $this->bookings->get( $current['id'] ) ) );
				}
				if ( 'confirmed' === $to_status ) {
					$converted = $this->convert_hold(
						$hold['id'],
						$hold['version'],
						'converted',
						array(
							'converted_at'         => $now,
							'converted_by_user_id' => $actor_id,
						)
					);
					if ( is_wp_error( $converted ) ) {
						return $this->rollback( $converted );
					}
					$alternatives = $this->live_active_holds_for_booking( (int) $current['id'] );
					$alternatives = is_wp_error( $alternatives ) ? $alternatives : array_values(
						array_filter(
							$alternatives,
							static function ( $alternative ) use ( $hold ) {
								return (int) $alternative['id'] !== (int) $hold['id'];
							}
						)
					);
					$released     = is_wp_error( $alternatives ) ? $alternatives : $this->release_booking_holds( $current['id'], $hold['id'], $actor_id, 'alternative_released_on_confirmation' );
					if ( ! is_wp_error( $released ) ) {
						$released = $this->promote_freed_holds( $alternatives, (string) $current['space_key'], 'alternative_released_on_confirmation' );
					}
					if ( ! is_wp_error( $released ) ) {
						$closed_backups = $this->close_backups_for_confirmation( $current, $actor_id );
						$released       = is_wp_error( $closed_backups ) ? $closed_backups : true;
					}
				} elseif ( ( 'held' === $current['status'] && in_array( $to_status, array( 'negotiating', 'declined', 'withdrawn', 'cancelled' ), true ) ) || ( 'negotiating' === $current['status'] && in_array( $to_status, array( 'declined', 'withdrawn', 'cancelled' ), true ) ) ) {
					$freed    = $this->live_active_holds_for_booking( (int) $current['id'] );
					$released = is_wp_error( $freed ) ? $freed : $this->release_booking_holds( $current['id'], 0, $actor_id, 'released_on_status_change' );
					if ( ! is_wp_error( $released ) && 'negotiating' !== $to_status ) {
						$released = $this->release_backups_for_booking( (int) $current['id'], $actor_id, 'released_on_status_change' );
					}
					if ( ! is_wp_error( $released ) ) {
						$released = $this->promote_freed_holds( $freed, (string) $current['space_key'], 'booking_' . $to_status );
					}
				} else {
					$released = true;
				}
				if ( is_wp_error( $released ) ) {
					return $this->rollback( $released );
				}
				$event = $this->activity->append(
					array(
						'booking_id' => $current['id'],
						'kind'       => 'confirmed' === $to_status ? 'deal_confirmed' : 'status_changed',
						'actor_type' => 'user',
						'actor_id'   => $actor_id,
						'payload'    => array(
							'from_status'    => $current['status'],
							'to_status'      => $to_status,
							'note'           => $note,
							'hold_id'        => is_array( $hold ) ? $hold['id'] : null,
							'confirmed_deal' => 'confirmed' === $to_status ? $current['deal'] : null,
							'version'        => $expected_version + 1,
						) + ( 'confirmed' === $to_status ? array( 'closed_backups' => $closed_backups ?? array() ) : array() ),
					)
				);
				if ( is_wp_error( $event ) ) {
					return $this->rollback( $event );
				}
				$output    = array_merge(
					$current,
					array(
						'status'         => $to_status,
						'version'        => $expected_version + 1,
						'updated_at'     => $now,
						'confirmed_deal' => 'confirmed' === $to_status ? $current['deal'] : $current['confirmed_deal'],
					)
				);
				$committed = $this->commit();
				if ( is_wp_error( $committed ) ) {
					return $committed;
				}
				if ( 'confirmed' === $to_status ) {
					BookingCorrespondenceAutomationService::emit( (int) $event['id'] );
				}
				return $output;
			}
		);
	}

	/**
	 * Whether one booking owns any live active or backup hold.
	 *
	 * @return bool|\WP_Error
	 */
	public function booking_has_live_holds( int $booking_id ) {
		global $wpdb;
		$table = BookingSchema::holds_table();
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE booking_id = %d AND status IN ('active', 'backup') AND expires_at > UTC_TIMESTAMP() LIMIT 1", $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database-time routing probe.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_read_failed', __( 'The booking holds could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return null !== $found;
	}

	/** Re-read artist withdrawal state under venue -> current-space lock order. */
	public function with_artist_withdrawal_lock( array $booking, int $expected_version, callable $callback ) {
		return $this->with_lock(
			self::venue_lock_name( (int) $booking['venue_term_id'] ),
			function () use ( $booking, $expected_version, $callback ) {
				$current = $this->bookings->get( (int) $booking['id'] );
				if ( ! is_array( $current ) ) {
					return is_wp_error( $current ) ? $current : new \WP_Error( 'booking_not_found', __( 'The booking could not be found.', 'extrachill-booking' ), array( 'status' => 404 ) );
				}
				if ( (int) $current['version'] !== $expected_version ) {
					return $this->booking_version_conflict( $current );
				}
				if ( ! in_array( $current['status'], self::PROMOTABLE_BOOKING_STATUSES, true ) ) {
					return $callback( $current );
				}
				$selection = $this->selection( $current );
				if ( is_wp_error( $selection ) && 'negotiating' === $current['status'] ) {
					// Holds require a persisted selection, so an unselected negotiating booking has nothing to release or promote.
					return $callback( $current );
				}
				return is_wp_error( $selection ) ? $selection : $this->with_lock( self::venue_space_lock_name( (int) $current['venue_term_id'], (string) $current['space_key'] ), static fn() => $callback( $current ) );
			}
		);
	}

	/**
	 * Release only live holds inside the artist-withdrawal transaction, then promote freed backups.
	 *
	 * The caller owns the venue -> venue-space locks and the booking transaction, so promotion
	 * commits or rolls back atomically with the withdrawal. Call flush_promotions() after commit.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $space_key  Locked venue space; freed holds elsewhere are not promoted here.
	 */
	public function release_for_artist_withdrawal( int $booking_id, string $space_key = '' ) {
		global $wpdb;
		$freed = $this->live_active_holds_for_booking( $booking_id );
		if ( is_wp_error( $freed ) ) {
			return $freed;
		}
		$now    = gmdate( 'Y-m-d H:i:s' );
		$table  = BookingSchema::holds_table();
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'released', version = version + 1, updated_at = %s, released_at = %s, released_by_user_id = NULL, release_reason = 'artist_withdrawn' WHERE booking_id = %d AND status = 'active' AND expires_at > UTC_TIMESTAMP()", $now, $now, $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Caller owns the venue-space lock and booking transaction; database time preserves elapsed holds.
		if ( false === $result ) {
			return new \WP_Error( 'booking_hold_release_failed', __( 'Booking holds could not be released.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$backups = $this->release_backups_for_booking( $booking_id, 0, 'artist_withdrawn' );
		if ( is_wp_error( $backups ) ) {
			return $backups;
		}
		return '' === $space_key ? true : $this->promote_freed_holds( $freed, $space_key, 'booking_withdrawn' );
	}

	/**
	 * Run post-commit side effects for promotions made inside a caller-owned transaction.
	 *
	 * Reschedules each promoted hold's expiry and requests venue and artist notifications.
	 * Rolled-back transactions must call discard_promotions() instead.
	 */
	public function flush_promotions(): void {
		$pending                  = $this->pending_promotions;
		$this->pending_promotions = array();
		foreach ( $pending as $promotion ) {
			$this->reschedule( $promotion['hold_id'], $promotion['expires_at'] );
			BookingNotificationService::emit( BookingNotificationService::TYPE_HOLD_PROMOTED, $promotion['activity_id'] );
			BookingCorrespondenceAutomationService::emit( $promotion['activity_id'] );
		}
	}

	/** Forget promotions whose transaction rolled back. */
	public function discard_promotions(): void {
		$this->pending_promotions = array();
	}

	/** Return an exact active hold; elapsed rows are opportunistically expired and never block. */
	private function matching_active_hold( array $booking ) {
		global $wpdb;
		$table = BookingSchema::holds_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT *, UTC_TIMESTAMP() AS database_now FROM {$table} WHERE booking_id = %d AND venue_term_id = %d AND space_key = %s AND start_at = %s AND end_at = %s AND status = 'active' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1", $booking['id'], $booking['venue_term_id'], $booking['space_key'], $booking['performance_start_at'], $booking['performance_end_at'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact persisted selection by database time.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_read_failed', __( 'The booking hold could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Return the privacy-safe filled state for one requested local venue interval.
	 *
	 * @param int    $venue_id Venue term ID.
	 * @param string $space_key Configured booking space.
	 * @param string $start_at Venue-local interval start.
	 * @param string $end_at Venue-local interval end.
	 */
	public function public_interval_availability( int $venue_id, string $space_key, string $start_at, string $end_at ) {
		return $this->with_public_interval( $venue_id, $space_key, $start_at, $end_at );
	}

	/**
	 * Execute final public admission while filled-state writers are excluded.
	 *
	 * @param array    $input Public inquiry input.
	 * @param callable $callback Admission callback.
	 */
	public function admit_public_interval( array $input, callable $callback ) {
		$intake = is_array( $input['intake'] ?? null ) ? $input['intake'] : array();
		if ( ! array_key_exists( 'config_revision', $intake ) ) {
			return $callback();
		}
		return $this->with_public_interval(
			absint( $input['venue_term_id'] ?? 0 ),
			(string) ( $input['requested_space_key'] ?? '' ),
			(string) ( $input['requested_start_at'] ?? '' ),
			(string) ( $input['requested_end_at'] ?? '' ),
			$callback
		);
	}

	/**
	 * Check one interval and optionally execute admission before releasing its locks.
	 *
	 * @param int           $venue_id Venue term ID.
	 * @param string        $space_key Configured booking space.
	 * @param string        $start_at Venue-local interval start.
	 * @param string        $end_at Venue-local interval end.
	 * @param callable|null $available_callback Optional admission callback.
	 */
	private function with_public_interval( int $venue_id, string $space_key, string $start_at, string $end_at, ?callable $available_callback = null ) {
		$space_key = mb_substr( sanitize_key( $space_key ), 0, 64 );
		if ( $venue_id < 1 || '' === $space_key || ! $this->valid_datetime( $start_at ) || ! $this->valid_datetime( $end_at ) || $end_at <= $start_at ) {
			return new \WP_Error( 'booking_availability_interval_invalid', __( 'Choose a valid space, start time, and end time.', 'extrachill-booking' ), array( 'status' => 400 ) );
		}

		$config = $this->config->get( $venue_id );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		if ( empty( $config['enabled'] ) || ! $this->configured_space( $config, $space_key ) ) {
			return new \WP_Error( 'booking_availability_unavailable', __( 'Availability cannot be checked for this selection.', 'extrachill-booking' ), array( 'status' => 409 ) );
		}

		$venue_data = function_exists( 'data_machine_events_get_venue_data' ) ? data_machine_events_get_venue_data( $venue_id ) : null;
		try {
			$timezone = new \DateTimeZone( is_array( $venue_data ) ? (string) ( $venue_data['timezone'] ?? '' ) : '' );
		} catch ( \Exception $exception ) {
			return new \WP_Error(
				'booking_availability_unavailable',
				__( 'Availability cannot be checked for this selection.', 'extrachill-booking' ),
				array(
					'status'    => 503,
					'retryable' => true,
				)
			);
		}
		$local_start = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $start_at, $timezone );
		$local_end   = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $end_at, $timezone );
		if ( false === $local_start || false === $local_end || $local_start->format( 'Y-m-d H:i:s' ) !== $start_at || $local_end->format( 'Y-m-d H:i:s' ) !== $end_at || $local_end <= $local_start ) {
			return new \WP_Error( 'booking_availability_interval_invalid', __( 'Choose a valid space, start time, and end time.', 'extrachill-booking' ), array( 'status' => 400 ) );
		}
		if ( $local_start->format( 'Y-m-d' ) < ( new \DateTimeImmutable( 'now', $timezone ) )->format( 'Y-m-d' ) ) {
			return new \WP_Error( 'booking_availability_date_past', __( 'That date has already passed. Choose today or a later date.', 'extrachill-booking' ), array( 'status' => 400 ) );
		}
		$allowed_weekdays = is_array( $config['allowed_weekdays'] ?? null ) ? $config['allowed_weekdays'] : array();
		if ( $allowed_weekdays && ! in_array( (int) $local_start->format( 'N' ), $allowed_weekdays, true ) ) {
			return new \WP_Error(
				'booking_availability_weekday_unavailable',
				__( 'This venue only takes booking inquiries on certain days of the week. Choose another date.', 'extrachill-booking' ),
				array(
					'status'           => 400,
					'allowed_weekdays' => array_values( $allowed_weekdays ),
				)
			);
		}
		$utc     = new \DateTimeZone( 'UTC' );
		$booking = array(
			'id'                   => 0,
			'event_id'             => 0,
			'venue_term_id'        => $venue_id,
			'space_key'            => $space_key,
			'performance_start_at' => $local_start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'performance_end_at'   => $local_end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
		);

		return $this->with_booking_locks(
			$venue_id,
			$space_key,
			function () use ( $booking, $available_callback ) {
				$conflict = $this->find_conflict( $booking, 0, true );
				if ( is_wp_error( $conflict ) ) {
					return $conflict;
				}
				if ( is_array( $conflict ) ) {
					return $available_callback
						? new \WP_Error( 'booking_inquiry_interval_unavailable', __( 'That time was filled while you completed the form. Choose another time and try again.', 'extrachill-booking' ), array( 'status' => 409 ) )
						: array( 'available' => false );
				}
				return $available_callback ? $available_callback() : array( 'available' => true );
			}
		);
	}

	/** Detect hold, confirmed-booking, then canonical published-event conflicts. */
	private function find_conflict( array $booking, int $excluded_hold_id, bool $include_holds = true ) {
		global $wpdb;
		if ( $include_holds ) {
			$holds = BookingSchema::holds_table();
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, booking_id, 'hold' AS conflict_type FROM {$holds} WHERE venue_term_id = %d AND space_key = %s AND status = 'active' AND expires_at > UTC_TIMESTAMP() AND start_at < %s AND end_at > %s AND booking_id <> %d AND id <> %d LIMIT 1", $booking['venue_term_id'], $booking['space_key'], $booking['performance_end_at'], $booking['performance_start_at'], $booking['id'], $excluded_hold_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialized database-time overlap check.
			if ( '' !== (string) $wpdb->last_error ) {
				return new \WP_Error( 'booking_conflict_check_failed', __( 'Booking conflicts could not be checked.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
			}
			if ( is_array( $row ) ) {
				return $row;
			}
		}
		$bookings = BookingSchema::bookings_table();
		$row      = $wpdb->get_row( $wpdb->prepare( "SELECT id, 'confirmed_booking' AS conflict_type FROM {$bookings} WHERE venue_term_id = %d AND space_key = %s AND status = 'confirmed' AND performance_start_at < %s AND performance_end_at > %s AND id <> %d LIMIT 1", $booking['venue_term_id'], $booking['space_key'], $booking['performance_end_at'], $booking['performance_start_at'], $booking['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialized overlap check.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_conflict_check_failed', __( 'Booking conflicts could not be checked.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		if ( is_array( $row ) ) {
			return $row;
		}
		if ( ! function_exists( 'data_machine_events_query_venue_interval_overlaps' ) ) {
			return new \WP_Error(
				'booking_canonical_overlap_contract_unavailable',
				__( 'Canonical event conflicts cannot be checked because the overlap service is unavailable.', 'extrachill-booking' ),
				array(
					'status'    => 503,
					'retryable' => true,
				)
			);
		}
		if ( ! function_exists( 'data_machine_events_get_venue_data' ) ) {
			return new \WP_Error(
				'booking_canonical_overlap_contract_unavailable',
				__( 'Canonical event conflicts cannot be checked because venue data is unavailable.', 'extrachill-booking' ),
				array(
					'status'    => 503,
					'retryable' => true,
				)
			);
		}
		$venue_data = data_machine_events_get_venue_data( (int) $booking['venue_term_id'] );
		try {
			$timezone = new \DateTimeZone( is_array( $venue_data ) ? (string) ( $venue_data['timezone'] ?? '' ) : '' );
		} catch ( \Exception $exception ) {
			return new \WP_Error( 'booking_venue_timezone_invalid', __( 'The venue timezone is missing or invalid, so conflicts cannot be checked safely.', 'extrachill-booking' ), array( 'status' => 409 ) );
		}
		$utc   = new \DateTimeZone( 'UTC' );
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $booking['performance_start_at'], $utc );
		$end   = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $booking['performance_end_at'], $utc );
		if ( false === $start || false === $end || $start->format( 'Y-m-d H:i:s' ) !== $booking['performance_start_at'] || $end->format( 'Y-m-d H:i:s' ) !== $booking['performance_end_at'] ) {
			return new \WP_Error( 'booking_conflict_check_failed', __( 'Canonical event conflicts could not be checked for an invalid booking interval.', 'extrachill-booking' ), array( 'status' => 409 ) );
		}
		$space_count = null;
		for ( $page = 1; $page <= self::CANONICAL_OVERLAP_MAX_PAGES; ++$page ) {
			$events = $this->canonical_overlap_page( $booking, $timezone, $start, $end, $page );
			if ( is_wp_error( $events ) ) {
				return $events;
			}
			foreach ( $events['events'] as $event_id ) {
				$bound_space = $this->canonical_event_space( (int) $booking['venue_term_id'], $event_id );
				if ( is_wp_error( $bound_space ) ) {
					return $bound_space;
				}
				if ( null !== $bound_space ) {
					// A booking-converted event occupies only its own space.
					if ( $bound_space === $booking['space_key'] ) {
						return $this->canonical_conflict( $event_id, 'space' );
					}
					continue;
				}
				// An event with no space binding blocks the whole venue only
				// when the venue has a single space; at multi-space venues it
				// cannot be attributed to the requested room.
				if ( null === $space_count ) {
					$space_count = $this->venue_space_count( (int) $booking['venue_term_id'] );
					if ( is_wp_error( $space_count ) ) {
						return $space_count;
					}
				}
				if ( $space_count <= 1 ) {
					return $this->canonical_conflict( $event_id, 'single_space_venue' );
				}
			}
			if ( ! $events['has_more'] ) {
				return null;
			}
		}
		return new \WP_Error(
			'booking_canonical_overlap_contract_invalid',
			__( 'Canonical event conflict checking returned too many overlapping events to evaluate safely.', 'extrachill-booking' ),
			array(
				'status'    => 502,
				'retryable' => true,
			)
		);
	}

	/**
	 * Read and validate one page of published canonical events overlapping a booking interval.
	 *
	 * @return array{events: int[], has_more: bool}|\WP_Error
	 */
	private function canonical_overlap_page( array $booking, \DateTimeZone $timezone, \DateTimeImmutable $start, \DateTimeImmutable $end, int $page ) {
		$query  = array(
			'venue_id' => (int) $booking['venue_term_id'],
			'start'    => $start->format( 'Y-m-d\TH:i:s\Z' ),
			'end'      => $end->format( 'Y-m-d\TH:i:s\Z' ),
			'exclude'  => (int) $booking['event_id'] > 0 ? array( (int) $booking['event_id'] ) : array(),
			'page'     => $page,
			'per_page' => self::CANONICAL_OVERLAP_PER_PAGE,
			'statuses' => array( 'publish' ),
		);
		$result = data_machine_events_query_venue_interval_overlaps( $query );
		if ( is_wp_error( $result ) ) {
			return new \WP_Error(
				'booking_conflict_check_failed',
				__( 'Canonical event conflicts could not be checked.', 'extrachill-booking' ),
				array(
					'status'        => 503,
					'retryable'     => true,
					'upstream_code' => $result->get_error_code(),
					'upstream_data' => $result->get_error_data(),
				)
			);
		}
		$interval_start = is_string( $result['interval']['start'] ?? null ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $result['interval']['start'] ) : false;
		$interval_end   = is_string( $result['interval']['end'] ?? null ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $result['interval']['end'] ) : false;
		$valid_result   = is_int( $result['venue_id'] ?? null )
			&& $result['venue_id'] === (int) $booking['venue_term_id']
			&& ( $result['timezone'] ?? null ) === $timezone->getName()
			&& false !== $interval_start
			&& false !== $interval_end
			&& $interval_start->format( DATE_RFC3339 ) === $result['interval']['start']
			&& $interval_end->format( DATE_RFC3339 ) === $result['interval']['end']
			&& $interval_start->getTimestamp() === $start->getTimestamp()
			&& $interval_end->getTimestamp() === $end->getTimestamp()
			&& ( $result['page'] ?? null ) === $page
			&& self::CANONICAL_OVERLAP_PER_PAGE === ( $result['per_page'] ?? null )
			&& is_bool( $result['has_more'] ?? null )
			&& isset( $result['events'] )
			&& is_array( $result['events'] )
			&& array_is_list( $result['events'] )
			&& count( $result['events'] ) <= self::CANONICAL_OVERLAP_PER_PAGE
			&& ( ! empty( $result['events'] ) || false === $result['has_more'] );
		if ( ! $valid_result ) {
			return new \WP_Error(
				'booking_canonical_overlap_contract_invalid',
				__( 'Canonical event conflict checking returned an invalid result.', 'extrachill-booking' ),
				array(
					'status'    => 502,
					'retryable' => true,
				)
			);
		}
		$event_ids = array();
		foreach ( $result['events'] as $event ) {
			$event_id    = is_array( $event ) ? ( $event['event_id'] ?? null ) : null;
			$event_start = is_array( $event ) && is_string( $event['start'] ?? null ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $event['start'] ) : false;
			$event_end   = is_array( $event ) && is_string( $event['end'] ?? null ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $event['end'] ) : false;
			if ( ! is_int( $event_id ) || $event_id < 1 || $event_id === (int) $booking['event_id'] || 'publish' !== ( $event['status'] ?? null ) || false === $event_start || false === $event_end || $event_start->format( DATE_RFC3339 ) !== $event['start'] || $event_end->format( DATE_RFC3339 ) !== $event['end'] || $event_start >= $event_end ) {
				return new \WP_Error(
					'booking_canonical_overlap_contract_invalid',
					__( 'Canonical event conflict checking returned an invalid event.', 'extrachill-booking' ),
					array(
						'status'    => 502,
						'retryable' => true,
					)
				);
			}
			$event_ids[] = $event_id;
		}
		return array(
			'events'   => $event_ids,
			'has_more' => $result['has_more'],
		);
	}

	/**
	 * Return the booking space a canonical event was converted from, or null when unbound.
	 *
	 * @return string|null|\WP_Error
	 */
	private function canonical_event_space( int $venue_id, int $event_id ) {
		global $wpdb;
		$bookings = BookingSchema::bookings_table();
		$row      = $wpdb->get_row( $wpdb->prepare( "SELECT space_key FROM {$bookings} WHERE venue_term_id = %d AND event_id = %d LIMIT 1", $venue_id, $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialized canonical event space binding read.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_conflict_check_failed', __( 'Booking conflicts could not be checked.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return is_array( $row ) && is_string( $row['space_key'] ?? null ) && '' !== $row['space_key'] ? $row['space_key'] : null;
	}

	/** Count the configured booking spaces for a venue. */
	private function venue_space_count( int $venue_id ) {
		$config = $this->config->get( $venue_id );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		return count( (array) ( $config['spaces'] ?? array() ) );
	}

	private function canonical_conflict( int $event_id, string $space_policy ): array {
		return array(
			'id'                           => $event_id,
			'event_id'                     => $event_id,
			'conflict_type'                => 'canonical_event',
			'canonical_event_space_policy' => $space_policy,
		);
	}

	private function conflict_error( array $conflict ): \WP_Error {
		return new \WP_Error(
			'booking_time_conflict',
			__( 'The selected venue time is unavailable.', 'extrachill-booking' ),
			array(
				'status'                       => 409,
				'conflict'                     => $conflict,
				'canonical_event_space_policy' => $conflict['canonical_event_space_policy'] ?? 'space_aware',
			)
		);
	}

	private function release_booking_holds( int $booking_id, int $except_id, int $actor_id, string $reason ) {
		global $wpdb;
		$table   = BookingSchema::holds_table();
		$now     = gmdate( 'Y-m-d H:i:s' );
		$expired = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'expired', version = version + 1, updated_at = %s, expired_at = %s WHERE booking_id = %d AND status = 'active' AND expires_at <= UTC_TIMESTAMP() AND id <> %d", $now, $now, $booking_id, $except_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Preserve database-time elapsed alternatives as expired.
		if ( false === $expired ) {
			return new \WP_Error( 'booking_hold_expiry_failed', __( 'Elapsed alternative holds could not be expired.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'released', version = version + 1, updated_at = %s, released_at = %s, released_by_user_id = %d, release_reason = %s WHERE booking_id = %d AND status = 'active' AND expires_at > UTC_TIMESTAMP() AND id <> %d", $now, $now, $actor_id, $reason, $booking_id, $except_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate database-time live alternative release.
		return false === $result ? new \WP_Error( 'booking_hold_release_failed', __( 'Alternative booking holds could not be released.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) : true;
	}

	/**
	 * Push back one active or backup hold's expiration at its optimistic version.
	 *
	 * @param int $hold_id          Hold ID.
	 * @param int $expected_version Expected hold version.
	 * @param int $minutes          Minutes added to the current expiration.
	 * @param int $actor_id         Acting user ID.
	 */
	public function extend( int $hold_id, int $expected_version, int $minutes, int $actor_id ) {
		if ( $minutes < self::MIN_DURATION_MINUTES || $minutes > VenueBookingConfig::HOLD_TTL_MAX_MINUTES ) {
			return $this->duration_error( 'booking_hold_extension_invalid' );
		}
		$hold = $this->raw_get( $hold_id );
		if ( is_wp_error( $hold ) || ! is_array( $hold ) ) {
			return is_wp_error( $hold ) ? $hold : new \WP_Error( 'booking_hold_not_found', __( 'The booking hold was not found.', 'extrachill-booking' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $hold['status'], self::LIVE_STATUSES, true ) ) {
			return $this->hold_not_extendable_error();
		}
		$elapsed = $this->hold_is_elapsed( $hold_id, (string) $hold['status'] );
		if ( is_wp_error( $elapsed ) ) {
			return $elapsed;
		}
		if ( $elapsed ) {
			$reconciled = $this->reconcile_hold_booking( $hold );
			return is_wp_error( $reconciled ) ? $reconciled : $this->hold_not_extendable_error();
		}
		$venue_id = (int) $hold['venue_term_id'];
		$result   = $this->with_booking_locks(
			$venue_id,
			(string) $hold['space_key'],
			function () use ( $hold_id, $expected_version, $minutes, $actor_id, $venue_id ) {
				$started = $this->begin_authorized( $venue_id, $actor_id );
				if ( is_wp_error( $started ) ) {
					return $started;
				}
				$hold = $this->raw_get( $hold_id );
				if ( is_wp_error( $hold ) || ! is_array( $hold ) ) {
					return $this->rollback( is_wp_error( $hold ) ? $hold : new \WP_Error( 'booking_hold_not_found', __( 'The booking hold was not found.', 'extrachill-booking' ), array( 'status' => 404 ) ) );
				}
				if ( (int) $hold['venue_term_id'] !== $venue_id ) {
					return $this->rollback( new \WP_Error( 'venue_action_forbidden', __( 'You are not authorized to perform this venue action.', 'extrachill-booking' ), array( 'status' => 403 ) ) );
				}
				if ( (int) $hold['version'] !== $expected_version ) {
					return $this->rollback( $this->hold_version_conflict( (int) $hold['version'] ) );
				}
				$elapsed = $this->hold_is_elapsed( $hold_id, (string) $hold['status'] );
				if ( is_wp_error( $elapsed ) ) {
					return $this->rollback( $elapsed );
				}
				if ( ! in_array( $hold['status'], self::LIVE_STATUSES, true ) || $elapsed ) {
					return $this->rollback( new \WP_Error( 'booking_hold_reconcile_after_extend_lock', 'internal' ) );
				}
				$clock = $this->hold_clock( VenueBookingConfig::HOLD_TTL_MAX_MINUTES );
				if ( is_wp_error( $clock ) ) {
					return $this->rollback( $clock );
				}
				$utc     = new \DateTimeZone( 'UTC' );
				$current = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $hold['expires_at'], $utc );
				$cap     = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $clock['expires_at'], $utc );
				if ( false === $current || false === $cap ) {
					return $this->rollback( new \WP_Error( 'booking_hold_clock_read_failed', __( 'The booking hold expiration could not be calculated.', 'extrachill-booking' ) ) );
				}
				$extended = $current->modify( '+' . $minutes . ' minutes' );
				if ( $extended > $cap ) {
					return $this->rollback(
						new \WP_Error(
							'booking_hold_extension_exceeds_cap',
							__( 'Holds cannot run more than 14 days from now. Choose a shorter extension.', 'extrachill-booking' ),
							array(
								'status'                => 400,
								'max_extension_minutes' => max( 0, intdiv( $cap->getTimestamp() - $current->getTimestamp(), MINUTE_IN_SECONDS ) ),
							)
						)
					);
				}
				global $wpdb;
				$expires = $extended->format( 'Y-m-d H:i:s' );
				$now     = (string) $clock['current_at'];
				$table   = BookingSchema::holds_table();
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET version = version + 1, updated_at = %s, expires_at = %s WHERE id = %d AND version = %d AND status = %s AND expires_at > UTC_TIMESTAMP()", $now, $expires, $hold_id, $expected_version, $hold['status'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database time closes the extend-at-expiry race.
				if ( false === $updated ) {
					return $this->rollback( new \WP_Error( 'booking_hold_update_failed', __( 'The booking hold could not be extended.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) );
				}
				if ( 1 !== $updated ) {
					return $this->rollback( new \WP_Error( 'booking_hold_reconcile_after_extend_lock', 'internal' ) );
				}
				$event = $this->activity->append(
					array(
						'booking_id' => $hold['booking_id'],
						'kind'       => 'hold_extended',
						'actor_type' => 'user',
						'actor_id'   => $actor_id,
						'payload'    => array(
							'hold_id'             => $hold_id,
							'hold_status'         => $hold['status'],
							'minutes'             => $minutes,
							'previous_expires_at' => $hold['expires_at'],
							'expires_at'          => $expires,
						),
					)
				);
				if ( is_wp_error( $event ) ) {
					return $this->rollback( $event );
				}
				$position = null;
				if ( 'backup' === $hold['status'] ) {
					$position = $this->queue_position( $hold );
					if ( is_wp_error( $position ) ) {
						return $this->rollback( $position );
					}
				}
				$output    = $this->hydrate(
					array_merge(
						$hold,
						array(
							'expires_at'     => $expires,
							'version'        => $expected_version + 1,
							'updated_at'     => $now,
							'database_now'   => $now,
							'queue_position' => $position,
						)
					)
				);
				$committed = $this->commit();
				return is_wp_error( $committed ) ? $committed : $output;
			}
		);
		if ( is_wp_error( $result ) && 'booking_hold_reconcile_after_extend_lock' === $result->get_error_code() ) {
			$reconciled = $this->reconcile_hold_booking( $hold );
			return is_wp_error( $reconciled ) ? $reconciled : $this->hold_not_extendable_error();
		}
		if ( is_array( $result ) ) {
			$this->reschedule( $hold_id, (string) $result['expires_at'] );
		}
		return $result;
	}

	/** Validate an optional per-hold duration against the venue TTL bounds. */
	private function validate_duration( ?int $minutes ) {
		if ( null === $minutes ) {
			return true;
		}
		return $minutes >= self::MIN_DURATION_MINUTES && $minutes <= VenueBookingConfig::HOLD_TTL_MAX_MINUTES ? true : $this->duration_error( 'booking_hold_duration_invalid' );
	}

	private function duration_error( string $code ): \WP_Error {
		return new \WP_Error(
			$code,
			/* translators: 1: minimum minutes, 2: maximum minutes. */
			sprintf( __( 'Hold length must be between %1$d and %2$d minutes.', 'extrachill-booking' ), self::MIN_DURATION_MINUTES, VenueBookingConfig::HOLD_TTL_MAX_MINUTES ),
			array(
				'status' => 400,
				'min'    => self::MIN_DURATION_MINUTES,
				'max'    => VenueBookingConfig::HOLD_TTL_MAX_MINUTES,
			)
		);
	}

	private function hold_not_extendable_error(): \WP_Error {
		return new \WP_Error( 'booking_hold_not_extendable', __( 'Only an active or backup hold that has not expired can be extended.', 'extrachill-booking' ), array( 'status' => 409 ) );
	}

	private function hold_version_conflict( int $current_version ): \WP_Error {
		return new \WP_Error(
			'booking_hold_version_conflict',
			__( 'The booking hold changed since it was read.', 'extrachill-booking' ),
			array(
				'status'          => 409,
				'current_version' => $current_version,
			)
		);
	}

	/**
	 * Read MySQL time and the expiration for a hold of the given length.
	 *
	 * @return array{current_at:string, expires_at:string}|\WP_Error
	 */
	private function hold_clock( int $minutes ) {
		global $wpdb;
		$clock = $wpdb->get_row( $wpdb->prepare( 'SELECT UTC_TIMESTAMP() AS current_at, DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d MINUTE) AS expires_at', $minutes ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL time defines the complete hold lifetime.
		if ( '' !== (string) $wpdb->last_error || ! is_array( $clock ) || empty( $clock['current_at'] ) || empty( $clock['expires_at'] ) ) {
			return new \WP_Error( 'booking_hold_clock_read_failed', __( 'The booking hold expiration could not be calculated.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return $clock;
	}

	/**
	 * Read live (unexpired) backup holds in queue order.
	 *
	 * @param array $filters venue_term_id (required), optional booking_id, space_key, start_at/end_at overlap bounds.
	 * @return array|\WP_Error
	 */
	private function live_backups( array $filters ) {
		global $wpdb;
		$where  = array( 'venue_term_id = %d' );
		$values = array( (int) ( $filters['venue_term_id'] ?? 0 ) );
		if ( ! empty( $filters['booking_id'] ) ) {
			$where  = array( 'booking_id = %d' );
			$values = array( (int) $filters['booking_id'] );
		}
		if ( isset( $filters['space_key'] ) ) {
			$where[]  = 'space_key = %s';
			$values[] = (string) $filters['space_key'];
		}
		$where[] = "status = 'backup' AND expires_at > UTC_TIMESTAMP()";
		if ( isset( $filters['start_at'], $filters['end_at'] ) ) {
			$where[]  = 'start_at < %s AND end_at > %s';
			$values[] = (string) $filters['end_at'];
			$values[] = (string) $filters['start_at'];
		}
		$values[] = self::BACKUP_BATCH;
		$table    = BookingSchema::holds_table();
		$sql      = "SELECT *, UTC_TIMESTAMP() AS database_now FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ASC LIMIT %d'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Clauses are internal.
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Values prepared; bounded queue read by database time.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_backup_read_failed', __( 'Backup holds could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return array_map(
			function ( $row ) {
				return $this->hydrate( $row, false );
			},
			(array) $rows
		);
	}

	/** Read elapsed-but-unreconciled first holds overlapping one interval. */
	private function elapsed_active_holds_overlapping( int $venue_id, string $space_key, string $start_at, string $end_at ) {
		global $wpdb;
		$table = BookingSchema::holds_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE venue_term_id = %d AND space_key = %s AND status = 'active' AND expires_at <= UTC_TIMESTAMP() AND start_at < %s AND end_at > %s ORDER BY id ASC LIMIT %d", $venue_id, $space_key, $end_at, $start_at, self::BACKUP_BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded database-time scan.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_venue_reconciliation_failed', __( 'Elapsed holds with backups could not be reconciled.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return (array) $rows;
	}

	/** Read one booking's live first holds before they are released. */
	private function live_active_holds_for_booking( int $booking_id ) {
		global $wpdb;
		$table = BookingSchema::holds_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE booking_id = %d AND status = 'active' AND expires_at > UTC_TIMESTAMP() ORDER BY id ASC LIMIT %d", $booking_id, self::BACKUP_BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded database-time read under the caller's lock.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_read_failed', __( 'The booking holds could not be read.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return array_map(
			function ( $row ) {
				return $this->hydrate( $row, false );
			},
			(array) $rows
		);
	}

	/** Whether this booking already queues a live backup for its exact selection. */
	private function has_matching_backup_hold( array $booking ) {
		$rows = $this->live_backups( array( 'booking_id' => (int) $booking['id'] ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		foreach ( $rows as $row ) {
			if ( $this->hold_matches_booking( $row, $booking ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return a backup's place in line: 2 means next after the active first hold.
	 *
	 * @param array $hold Backup hold row.
	 * @return int|\WP_Error
	 */
	private function queue_position( array $hold ) {
		$queue = $this->live_backups(
			array(
				'venue_term_id' => (int) $hold['venue_term_id'],
				'space_key'     => (string) $hold['space_key'],
				'start_at'      => (string) $hold['start_at'],
				'end_at'        => (string) $hold['end_at'],
			)
		);
		if ( is_wp_error( $queue ) ) {
			return $queue;
		}
		$ahead = 0;
		foreach ( $queue as $row ) {
			if ( (int) $row['id'] < (int) $hold['id'] ) {
				++$ahead;
			}
		}
		return $ahead + 2;
	}

	/** Release one booking's live backups, for example when the booking closes. */
	private function release_backups_for_booking( int $booking_id, int $actor_id, string $reason ) {
		$backups = $this->live_backups( array( 'booking_id' => $booking_id ) );
		if ( is_wp_error( $backups ) ) {
			return $backups;
		}
		foreach ( $backups as $backup ) {
			$closed = $this->close_backup( $backup, $actor_id, $reason );
			if ( is_wp_error( $closed ) ) {
				return $closed;
			}
		}
		return true;
	}

	/** Mark one backup released and record why. */
	private function close_backup( array $backup, int $actor_id, string $reason ) {
		$now    = gmdate( 'Y-m-d H:i:s' );
		$closed = $this->update_hold(
			(int) $backup['id'],
			(int) $backup['version'],
			'released',
			array(
				'released_at'         => $now,
				'released_by_user_id' => $actor_id > 0 ? $actor_id : null,
				'release_reason'      => $reason,
			)
		);
		if ( is_wp_error( $closed ) ) {
			return $closed;
		}
		$event = $this->activity->append(
			array(
				'booking_id' => $backup['booking_id'],
				'kind'       => 'hold_released',
				'actor_type' => $actor_id > 0 ? 'user' : 'system',
				'actor_id'   => $actor_id > 0 ? $actor_id : null,
				'payload'    => array(
					'hold_id'     => (int) $backup['id'],
					'reason'      => $reason,
					'hold_status' => 'backup',
				),
			)
		);
		return is_wp_error( $event ) ? $event : true;
	}

	/**
	 * Close every other booking's backup queued on a confirmed interval.
	 *
	 * @return array<int, array{hold_id:int, booking_id:int}>|\WP_Error Closed backups for the date_filled email.
	 */
	private function close_backups_for_confirmation( array $booking, int $actor_id ) {
		$own = $this->release_backups_for_booking( (int) $booking['id'], $actor_id, 'alternative_released_on_confirmation' );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$backups = $this->live_backups(
			array(
				'venue_term_id' => (int) $booking['venue_term_id'],
				'space_key'     => (string) $booking['space_key'],
				'start_at'      => (string) $booking['performance_start_at'],
				'end_at'        => (string) $booking['performance_end_at'],
			)
		);
		if ( is_wp_error( $backups ) ) {
			return $backups;
		}
		$closed = array();
		foreach ( $backups as $backup ) {
			$result = $this->close_backup( $backup, $actor_id, 'date_filled' );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$closed[] = array(
				'hold_id'    => (int) $backup['id'],
				'booking_id' => (int) $backup['booking_id'],
			);
		}
		return $closed;
	}

	/** Promote backups behind each freed first hold in the currently locked space. */
	private function promote_freed_holds( $freed, string $locked_space, string $cause ) {
		if ( is_wp_error( $freed ) ) {
			return $freed;
		}
		foreach ( (array) $freed as $hold ) {
			if ( empty( $hold['venue_term_id'] ) || empty( $hold['start_at'] ) || empty( $hold['end_at'] ) || (string) ( $hold['space_key'] ?? '' ) !== $locked_space ) {
				continue;
			}
			$promoted = $this->promote_backups( $hold, $cause );
			if ( is_wp_error( $promoted ) ) {
				return $promoted;
			}
		}
		return true;
	}

	/**
	 * Promote queued backups that no longer conflict after a first hold left the active state.
	 *
	 * Runs inside the caller's venue -> venue-space locked transaction, so each freed hold
	 * promotes its backups exactly once. Backups are evaluated in queue order; a promoted
	 * backup becomes an active hold and therefore blocks later overlapping backups.
	 *
	 * @param array  $freed Hold that just stopped being active.
	 * @param string $cause Machine-readable promotion cause.
	 */
	private function promote_backups( array $freed, string $cause ) {
		global $wpdb;
		$queue = $this->live_backups(
			array(
				'venue_term_id' => (int) $freed['venue_term_id'],
				'space_key'     => (string) $freed['space_key'],
				'start_at'      => (string) $freed['start_at'],
				'end_at'        => (string) $freed['end_at'],
			)
		);
		if ( is_wp_error( $queue ) || empty( $queue ) ) {
			return is_wp_error( $queue ) ? $queue : true;
		}
		$config = $this->config->get( (int) $freed['venue_term_id'] );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		$table = BookingSchema::holds_table();
		foreach ( $queue as $backup ) {
			$booking = $this->bookings->get( (int) $backup['booking_id'] );
			if ( is_wp_error( $booking ) ) {
				return $booking;
			}
			if ( ! is_array( $booking ) || ! in_array( $booking['status'], self::PROMOTABLE_BOOKING_STATUSES, true ) || ! $this->hold_matches_booking( $backup, $booking ) ) {
				$closed = $this->close_backup( $backup, 0, 'booking_no_longer_eligible' );
				if ( is_wp_error( $closed ) ) {
					return $closed;
				}
				continue;
			}
			$conflict = $this->find_conflict( $booking, (int) $backup['id'] );
			if ( is_wp_error( $conflict ) ) {
				return $conflict;
			}
			if ( $conflict ) {
				continue;
			}
			$minutes = (int) ( $backup['duration_minutes'] ?? 0 );
			$clock   = $this->hold_clock( $minutes >= self::MIN_DURATION_MINUTES ? $minutes : (int) $config['hold_ttl_minutes'] );
			if ( is_wp_error( $clock ) ) {
				return $clock;
			}
			$now     = (string) $clock['current_at'];
			$expires = (string) $clock['expires_at'];
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'active', version = version + 1, updated_at = %s, expires_at = %s, promoted_at = %s WHERE id = %d AND version = %d AND status = 'backup'", $now, $expires, $now, $backup['id'], $backup['version'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Optimistic promotion under the venue-space lock.
			if ( 1 !== $updated ) {
				return false === $updated ? new \WP_Error( 'booking_hold_promotion_failed', __( 'The backup hold could not be promoted.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) ) : $this->hold_version_conflict( (int) $backup['version'] );
			}
			$event = $this->activity->append(
				array(
					'booking_id' => $backup['booking_id'],
					'kind'       => 'hold_promoted',
					'actor_type' => 'system',
					'payload'    => array(
						'hold_id'          => (int) $backup['id'],
						'previous_hold_id' => (int) $freed['id'],
						'cause'            => $cause,
						'expires_at'       => $expires,
					),
				)
			);
			if ( is_wp_error( $event ) ) {
				return $event;
			}
			$this->pending_promotions[] = array(
				'hold_id'     => (int) $backup['id'],
				'expires_at'  => $expires,
				'activity_id' => (int) $event['id'],
			);
		}
		return true;
	}

	/** Replace a hold's pending expiry action with one at its new expiration. */
	private function reschedule( int $hold_id, string $expires_at ): void {
		try {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::EXPIRY_HOOK, array( $hold_id, 0 ), self::SCHEDULER_GROUP );
			}
		} catch ( \Throwable $throwable ) {
			if ( function_exists( 'do_action' ) ) {
				do_action( 'extrachill_events_booking_hold_schedule_failed', $hold_id, $expires_at, $throwable );
			}
		}
		$this->schedule( $hold_id, $expires_at );
	}

	private function update_hold( int $hold_id, int $expected_version, string $status, array $fields ) {
		global $wpdb;
		$set    = array( 'status = %s', 'version = version + 1', 'updated_at = %s' );
		$values = array( $status, gmdate( 'Y-m-d H:i:s' ) );
		foreach ( $fields as $field => $value ) {
			$set[] = null === $value ? "{$field} = NULL" : ( is_int( $value ) ? "{$field} = %d" : "{$field} = %s" );
			if ( null !== $value ) {
				$values[] = $value;
			}
		}
		$values[] = $hold_id;
		$values[] = $expected_version;
		$table    = BookingSchema::holds_table();
		$result   = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE id = %d AND version = %d', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dynamic internal fields determine the prepared value count.
		if ( false === $result ) {
			return new \WP_Error( 'booking_hold_update_failed', __( 'The booking hold could not be updated.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return 1 === $result ? true : new \WP_Error( 'booking_hold_version_conflict', __( 'The booking hold changed since it was read.', 'extrachill-booking' ), array( 'status' => 409 ) );
	}

	/** Convert only a lock-current active hold that remains unexpired at database time. */
	private function convert_hold( int $hold_id, int $expected_version, string $status, array $fields ) {
		global $wpdb;
		$set    = array( 'status = %s', 'version = version + 1', 'updated_at = %s' );
		$values = array( $status, gmdate( 'Y-m-d H:i:s' ) );
		foreach ( $fields as $field => $value ) {
			$set[]    = is_int( $value ) ? "{$field} = %d" : "{$field} = %s";
			$values[] = $value;
		}
		$values[] = $hold_id;
		$values[] = $expected_version;
		$table    = BookingSchema::holds_table();
		$result   = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $set ) . " WHERE id = %d AND version = %d AND status = 'active' AND expires_at > UTC_TIMESTAMP()", $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The conversion boundary is enforced by database time.
		if ( false === $result ) {
			return new \WP_Error( 'booking_hold_update_failed', __( 'The booking hold could not be converted.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		if ( 1 === $result ) {
			return true;
		}
		$latest = $this->raw_get( $hold_id );
		if ( is_wp_error( $latest ) ) {
			return $latest;
		}
		if ( is_array( $latest ) && (int) $latest['version'] === $expected_version && 'active' === $latest['status'] ) {
			return new \WP_Error( 'booking_hold_expired_during_confirmation', __( 'The booking hold expired before confirmation completed.', 'extrachill-booking' ), array( 'status' => 409 ) );
		}
		return new \WP_Error( 'booking_hold_version_conflict', __( 'The booking hold changed since it was read.', 'extrachill-booking' ), array( 'status' => 409 ) );
	}

	/** Conditionally release only a still-live, still-unexpired active or backup hold. */
	private function release_hold( int $hold_id, int $expected_version, int $actor_id, string $reason, string $status = 'active' ) {
		global $wpdb;
		$table  = BookingSchema::holds_table();
		$now    = gmdate( 'Y-m-d H:i:s' );
		$status = 'backup' === $status ? 'backup' : 'active';
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'released', version = version + 1, updated_at = %s, released_at = %s, released_by_user_id = %d, release_reason = %s WHERE id = %d AND version = %d AND status = %s AND expires_at > UTC_TIMESTAMP()", $now, $now, $actor_id, $reason, $hold_id, $expected_version, $status ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- DB-side time closes the release-at-expiry race.
		if ( false === $result ) {
			return new \WP_Error( 'booking_hold_update_failed', __( 'The booking hold could not be released.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return 1 === $result;
	}

	private function begin_authorized( int $venue_id, int $actor_id ) {
		$started = $this->begin();
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		return $this->lock_and_authorize_venue( $venue_id, $actor_id );
	}

	private function begin_venue_authorized( int $venue_id, int $actor_id ) {
		$started = $this->begin();
		return is_wp_error( $started ) ? $started : $this->lock_and_authorize_venue( $venue_id, $actor_id );
	}

	private function lock_and_authorize_venue( int $venue_id, int $actor_id ) {
		$locked = ( new \ExtraChillEvents\Core\VenueMembershipRepository() )->lock_for_venue( $venue_id );
		if ( is_wp_error( $locked ) ) {
			return $this->rollback( new \WP_Error( 'booking_hold_authorization_lock_failed', __( 'Venue booking authority could not be locked.', 'extrachill-booking' ), $locked->get_error_data() ) );
		}
		$allowed = ( $this->authorization )( 'ec_access_venue', $venue_id, $actor_id, (array) $locked );
		return true === $allowed ? true : $this->rollback( is_wp_error( $allowed ) ? $allowed : new \WP_Error( 'venue_action_forbidden', __( 'You are not authorized to perform this venue action.', 'extrachill-booking' ), array( 'status' => 403 ) ) );
	}

	private function with_lock( string $name, callable $callback ) {
		global $wpdb;
		if ( ! VenueLock::acquire( $name ) ) {
			return new \WP_Error(
				'booking_hold_lock_not_acquired',
				__( 'The venue-space booking lock could not be acquired.', 'extrachill-booking' ),
				array(
					'status'         => 503,
					'database_error' => $wpdb->last_error,
				)
			);
		}
		$result = null;
		try {
			$result = $callback();
		} catch ( \Throwable $throwable ) {
			$error  = new \WP_Error( 'booking_hold_operation_failed', __( 'The booking hold operation failed unexpectedly.', 'extrachill-booking' ), array( 'exception' => get_class( $throwable ) ) );
			$result = $this->transaction_active ? $this->rollback( $error ) : $error;
		} finally {
			$released = VenueLock::release( $name );
		}
		if ( ! $released ) {
			return new \WP_Error(
				'booking_hold_lock_release_failed',
				__( 'The venue-space booking lock release could not be confirmed.', 'extrachill-booking' ),
				array(
					'database_error'   => $wpdb->last_error,
					'operation_result' => is_wp_error( $result ) ? $result->get_error_code() : 'completed',
				)
			);
		}
		return $result;
	}

	/** Acquire the stable venue domain before its narrower venue-space lock. */
	private function with_booking_locks( int $venue_id, string $space_key, callable $callback ) {
		return $this->with_lock(
			self::venue_lock_name( $venue_id ),
			function () use ( $venue_id, $space_key, $callback ) {
				return $this->with_lock( self::venue_space_lock_name( $venue_id, $space_key ), $callback );
			}
		);
	}

	/** Return the shared advisory-lock name for all booking writes at one venue. */
	public static function venue_lock_name( int $venue_id ): string {
		return VenueLock::name( $venue_id );
	}

	/** Return the shared advisory-lock name for one venue space. */
	public static function venue_space_lock_name( int $venue_id, string $space_key ): string {
		return 'ecbh:' . sha1( BookingSchema::holds_table() . ':' . $venue_id . ':' . $space_key );
	}

	private function selection( array $booking ) {
		if ( empty( $booking['space_key'] ) || empty( $booking['performance_start_at'] ) || empty( $booking['performance_end_at'] ) ) {
			return new \WP_Error( 'booking_hold_selection_required', __( 'Save the set time and space for this booking before holding the date.', 'extrachill-booking' ), array( 'status' => 409 ) );
		}
		if ( $booking['performance_end_at'] <= $booking['performance_start_at'] ) {
			return new \WP_Error( 'invalid_booking_date_range', __( 'The performance end must be later than the performance start.', 'extrachill-booking' ), array( 'status' => 409 ) );
		}
		return true;
	}

	private function configured_space( array $config, string $space_key ): bool {
		foreach ( $config['spaces'] as $space ) {
			if ( $space_key === $space['key'] ) {
				return true;
			}
		}
		return false;
	}

	private function schedule( int $hold_id, string $expires_at ): void {
		try {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				$timestamp = strtotime( $expires_at . ' UTC' );
				if ( false === $timestamp ) {
					throw new \RuntimeException( 'Booking hold expiration time is invalid.' );
				}
				$scheduled = as_schedule_single_action( $timestamp, self::EXPIRY_HOOK, array( $hold_id, 0 ), self::SCHEDULER_GROUP, true );
				if ( ! $scheduled ) {
					throw new \RuntimeException( 'Booking hold expiration was not scheduled.' );
				}
			}
		} catch ( \Throwable $throwable ) {
			if ( function_exists( 'do_action' ) ) {
				do_action( 'extrachill_events_booking_hold_schedule_failed', $hold_id, $expires_at, $throwable );
			}
		}
	}

	private function hydrate( array $row, bool $effective = true ): array {
		$database_now = $row['database_now'] ?? null;
		if ( $effective ) {
			unset( $row['database_now'] );
		}
		foreach ( array( 'id', 'booking_id', 'venue_term_id', 'version', 'created_by_user_id', 'released_by_user_id', 'converted_by_user_id', 'duration_minutes' ) as $field ) {
			$row[ $field ] = isset( $row[ $field ] ) ? (int) $row[ $field ] : null;
		}
		$row['promoted_at'] = $row['promoted_at'] ?? null;
		if ( array_key_exists( 'queue_position', $row ) ) {
			$row['queue_position'] = null === $row['queue_position'] ? null : (int) $row['queue_position'];
		}
		if ( $effective && null !== $database_now && in_array( $row['status'], self::LIVE_STATUSES, true ) && $row['expires_at'] <= $database_now ) {
			$row['status']     = 'expired';
			$row['expired_at'] = null === $row['expired_at'] ? $row['expires_at'] : $row['expired_at'];
		}
		return $row;
	}

	private function reconcile_hold_booking( array $hold ) {
		$expired = $this->expire( (int) $hold['id'] );
		if ( is_wp_error( $expired ) ) {
			return $expired;
		}
		$booking = $this->bookings->get( $hold['booking_id'] );
		if ( ! is_array( $booking ) ) {
			return is_wp_error( $booking ) ? $booking : new \WP_Error( 'booking_not_found', __( 'The booking was not found.', 'extrachill-booking' ) );
		}
		return $booking;
	}

	private function hold_not_active_error(): \WP_Error {
		return new \WP_Error( 'booking_hold_not_active', __( 'Only an active unexpired hold can be released.', 'extrachill-booking' ), array( 'status' => 409 ) );
	}

	private function hold_matches_booking( array $hold, array $booking ): bool {
		return (int) $hold['booking_id'] === (int) $booking['id']
			&& (int) $hold['venue_term_id'] === (int) $booking['venue_term_id']
			&& $hold['space_key'] === $booking['space_key']
			&& $hold['start_at'] === $booking['performance_start_at']
			&& $hold['end_at'] === $booking['performance_end_at'];
	}

	private function has_other_matching_active_hold( array $booking, int $excluded_hold_id ) {
		global $wpdb;
		$table = BookingSchema::holds_table();
		$row   = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE booking_id = %d AND venue_term_id = %d AND space_key = %s AND start_at = %s AND end_at = %s AND status = 'active' AND expires_at > UTC_TIMESTAMP() AND id <> %d LIMIT 1", $booking['id'], $booking['venue_term_id'], $booking['space_key'], $booking['performance_start_at'], $booking['performance_end_at'], $excluded_hold_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact database-time invariant check under the venue-space lock.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_invariant_check_failed', __( 'Other active holds could not be checked safely.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return null !== $row;
	}

	/** Ask MySQL whether one active or backup hold has reached its expiration boundary. */
	private function hold_is_elapsed( int $hold_id, string $status = 'active' ) {
		global $wpdb;
		$table  = BookingSchema::holds_table();
		$status = 'backup' === $status ? 'backup' : 'active';
		$row    = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d AND status = %s AND expires_at <= UTC_TIMESTAMP()", $hold_id, $status ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database time is authoritative for expiration.
		if ( '' !== (string) $wpdb->last_error ) {
			return new \WP_Error( 'booking_hold_expiration_check_failed', __( 'The booking hold expiration could not be checked.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		return null !== $row;
	}

	private function valid_datetime( string $value ): bool {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false !== $date && $date->format( 'Y-m-d H:i:s' ) === $value;
	}

	private function booking_version_conflict( $booking ): \WP_Error {
		return new \WP_Error(
			'booking_version_conflict',
			__( 'Someone else updated this booking first, so nothing here was saved. Reload to see the latest version, then make your change again.', 'extrachill-booking' ),
			array(
				'status'          => 409,
				'current_version' => is_array( $booking ) ? $booking['version'] : null,
			)
		);
	}

	private function begin() {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate transaction boundary.
			return new \WP_Error( 'booking_hold_transaction_start_failed', __( 'The booking hold transaction could not start.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$this->transaction_active = true;
		return true;
	}

	private function commit() {
		global $wpdb;
		$result                   = $wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate transaction.
		$this->transaction_active = false;
		if ( false === $result ) {
			$this->discard_promotions();
			return new \WP_Error( 'booking_hold_transaction_commit_uncertain', __( 'The booking hold transaction outcome could not be confirmed.', 'extrachill-booking' ), array( 'database_error' => $wpdb->last_error ) );
		}
		$this->flush_promotions();
		return true;
	}

	private function rollback( \WP_Error $cause ) {
		global $wpdb;
		$this->discard_promotions();
		if ( ! $this->transaction_active ) {
			return $cause;
		}
		if ( false === $wpdb->query( 'ROLLBACK' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate transaction.
			$this->transaction_active = false;
			return new \WP_Error(
				'booking_hold_transaction_rollback_failed',
				__( 'The booking hold transaction could not be rolled back.', 'extrachill-booking' ),
				array(
					'cause'          => $cause->get_error_code(),
					'database_error' => $wpdb->last_error,
				)
			);
		}
		$this->transaction_active = false;
		return $cause;
	}
}

<?php
/**
 * Shared bookable venue, booking and hold state for tests on real booking tables.
 *
 * Races and database failures are produced on the production queries themselves
 * through WordPress's `query` filter, and time moves by moving the MySQL
 * session clock, so services run unmodified.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Fixtures write and inspect disposable booking tables directly.

require_once __DIR__ . '/BookingMySQLIntegrationTestCase.php';

use DataMachineEvents\Core\EventDatesTable;
use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueBookingConfig;

/** One bookable two-room venue, plus helpers to move time, race and fail real queries. */
abstract class BookingStateTestCase extends BookingMySQLIntegrationTestCase {
	/** @var string[] Queries sent since set-up. */
	protected array $queries = array();
	/** @var array[] Armed query interceptors. */
	private array $interceptors = array();
	private bool $intercepting  = false;
	private ?bool $suppressed   = null;
	private ?wpdb $other_session = null;

	/** Make the shared venue bookable. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		// Production commits its own transactions, so earlier rows outlive their test.
		foreach ( array( BookingSchema::bookings_table(), BookingSchema::activity_table(), BookingSchema::communication_state_table(), BookingSchema::attachments_table(), BookingSchema::holds_table() ) as $table ) {
			$wpdb->query( "DELETE FROM {$table}" );
		}
		$this->queries      = array();
		$this->interceptors = array();
		update_term_meta( $this->venue_id, '_venue_timezone', 'America/New_York' );
		update_term_meta(
			$this->venue_id,
			VenueBookingConfig::META_KEY,
			array(
				'enabled'          => true,
				'hold_ttl_minutes' => 30,
				'spaces'           => array(
					array(
						'key'        => 'main-room',
						'name'       => 'Main Room',
						'is_default' => true,
					),
					array(
						'key'  => 'patio',
						'name' => 'Patio',
					),
				),
			)
		);
		wp_set_current_user( $this->actor_id );
		add_filter( 'query', array( $this, 'intercept_query' ) );
	}

	/** Undo session state that outlives the test's own tables. */
	public function tear_down(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, 'intercept_query' ) );
		$wpdb->query( 'SET timestamp = DEFAULT' );
		$wpdb->get_var( 'SELECT RELEASE_ALL_LOCKS()' );
		if ( null !== $this->suppressed ) {
			$wpdb->suppress_errors( $this->suppressed );
			$this->suppressed = null;
		}
		if ( $this->other_session ) {
			$this->other_session->close();
			$this->other_session = null;
		}
		parent::tear_down();
	}

	/** Record each query and run the interceptors it matches. */
	public function intercept_query( $query ) {
		if ( $this->intercepting ) {
			return $query;
		}
		$this->queries[] = (string) $query;
		foreach ( $this->interceptors as $index => $interceptor ) {
			if ( 1 !== preg_match( $interceptor['pattern'], (string) $query ) ) {
				continue;
			}
			if ( 0 === --$this->interceptors[ $index ]['remaining'] ) {
				unset( $this->interceptors[ $index ] );
			}
			$this->intercepting = true;
			try {
				$replacement = $interceptor['callback']( $query );
			} finally {
				$this->intercepting = false;
			}
			$query = is_string( $replacement ) ? $replacement : $query;
		}
		return $query;
	}

	/** Run something at the moment production is about to send a matching query. */
	protected function before_query( string $pattern, callable $callback, int $times = 1 ): void {
		$this->interceptors[] = array(
			'pattern'   => $pattern,
			'callback'  => $callback,
			'remaining' => $times,
		);
	}

	/** Make MySQL reject matching queries. */
	protected function fail_query( string $pattern, int $times = PHP_INT_MAX ): void {
		$this->before_query( $pattern, fn(): string => $this->rejected_query(), $times );
	}

	/** Commit for real, then lose the acknowledgement. */
	protected function lose_next_commit_acknowledgement(): void {
		$this->before_query(
			'/^COMMIT$/',
			function (): string {
				global $wpdb;
				$wpdb->query( 'COMMIT' );
				return $this->rejected_query();
			}
		);
	}

	private function rejected_query(): string {
		global $wpdb;
		$previous         = $wpdb->suppress_errors( true );
		$this->suppressed = $this->suppressed ?? $previous;
		return 'SELECT * FROM ec_table_that_does_not_exist';
	}

	/** Stop every armed race or failure. */
	protected function clear_interceptors(): void {
		$this->interceptors = array();
	}

	/** Count sent queries matching a pattern. */
	protected function sent( string $pattern ): int {
		return count( preg_grep( $pattern, $this->queries ) );
	}

	/** Names passed to one advisory-lock function, in order. */
	protected function lock_names( string $lock_function = 'GET_LOCK' ): array {
		$names = array();
		foreach ( $this->queries as $query ) {
			if ( 1 === preg_match( '/^SELECT ' . $lock_function . "\('([^']+)'/", $query, $match ) ) {
				$names[] = $match[1];
			}
		}
		return $names;
	}

	/** Hold an advisory lock on another MySQL session and stop production waiting for it. */
	protected function hold_lock_elsewhere( string $name ): void {
		$this->other_session = $this->other_session ?? new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $this->other_session->get_var( $this->other_session->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		$this->before_query( '/^SELECT GET_LOCK\(/', static fn( string $query ): string => (string) preg_replace( '/, \d+\)$/', ', 0)', $query ), PHP_INT_MAX );
	}

	/** Let go of every lock held on the other session. */
	protected function release_locks_elsewhere(): void {
		$this->other_session->get_var( 'SELECT RELEASE_ALL_LOCKS()' );
	}

	/** Whether nobody holds an advisory lock. */
	protected function lock_is_free( string $name ): bool {
		global $wpdb;
		return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) );
	}

	/** Release the lock early so production's own release cannot be confirmed. */
	protected function lose_lock_release( string $name ): void {
		$this->before_query(
			"/^SELECT RELEASE_LOCK\\('" . preg_quote( $name, '/' ) . "'\\)/",
			static function ( string $query ): void {
				$GLOBALS['wpdb']->get_var( $query );
			}
		);
	}

	/** Set the MySQL clock this session reads. */
	protected function set_database_time( string $utc ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SET timestamp = %d', strtotime( $utc . ' UTC' ) ) );
	}

	/** Change fields of the venue's stored booking settings. */
	protected function configure( array $changes ): void {
		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, array_merge( get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true ), $changes ) );
	}

	/** Reduce the venue to its single default space. */
	protected function single_space_venue(): void {
		$this->configure( array( 'spaces' => array_slice( get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true )['spaces'], 0, 1 ) ) );
	}

	/** Write columns of one booking row directly. */
	protected function set_booking( int $booking_id, array $columns ): void {
		global $wpdb;
		$this->assertNotFalse( $wpdb->update( BookingSchema::bookings_table(), $columns, array( 'id' => $booking_id ) ) );
	}

	/** Read one stored hold, without the repository's effective expiry. */
	protected function stored_hold( int $hold_id ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . BookingSchema::holds_table() . ' WHERE id = %d', $hold_id ), ARRAY_A );
	}

	/** Copy one stored hold with changed columns and return the copy's ID. */
	protected function copy_hold( int $hold_id, array $columns ): int {
		global $wpdb;
		$row = array_merge( $this->stored_hold( $hold_id ), $columns );
		unset( $row['id'] );
		$this->assertSame( 1, $wpdb->insert( BookingSchema::holds_table(), $row ) );
		return (int) $wpdb->insert_id;
	}

	/** Make a hold end at exactly the current database second. */
	protected function elapse_hold( int $hold_id ): void {
		global $wpdb;
		$this->assertSame( 1, $wpdb->query( $wpdb->prepare( 'UPDATE ' . BookingSchema::holds_table() . ' SET expires_at = UTC_TIMESTAMP() WHERE id = %d', $hold_id ) ) );
	}

	/** Change the actor's venue membership status. */
	protected function set_membership( string $status, ?int $user_id = null ): void {
		global $wpdb;
		$wpdb->update(
			TeamMembershipRepository::table(),
			array( 'status' => $status ),
			array(
				'team_type' => 'venue',
				'team_id'   => $this->venue_id,
				'user_id'   => $user_id ?? $this->actor_id,
			)
		);
	}

	/** Revoke the actor after any early check but before production locks memberships. */
	protected function revoke_before_next_transaction(): void {
		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );
		$this->before_query( '/^START TRANSACTION$/', fn() => $this->set_membership( TeamAuthorization::STATUS_REVOKED ) );
	}

	/** Publish a canonical event at the venue in venue-local time. */
	protected function canonical_event( string $start, string $end ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'data_machine_events',
				'post_status' => 'publish',
			)
		);
		$this->assertNotWPError( wp_set_object_terms( $event_id, array( $this->venue_id ), 'venue' ) );
		$this->schedule_event( $event_id, $start, $end );
		return $event_id;
	}

	/** Move a canonical event in the event index. */
	protected function schedule_event( int $event_id, string $start, string $end ): void {
		$this->assertTrue( EventDatesTable::upsert( $event_id, $start, $end ) );
	}

	/** A complete draft deal. */
	protected function deal( array $overrides = array() ): array {
		return array_merge(
			array(
				'version'                    => 1,
				'type'                       => 'guarantee',
				'guarantee_cents'            => 100000,
				'revenue_share_basis_points' => 0,
				'revenue_share_basis'        => 'gross_ticket_sales',
				'currency'                   => 'USD',
				'capacity'                   => null,
				'advance_ticket_price_cents' => null,
				'door_ticket_price_cents'    => null,
				'ticket_fee_cents'           => null,
				'tickets_on_sale_at'         => null,
				'ticket_url'                 => null,
				'additional_terms'           => null,
			),
			$overrides
		);
	}

	/** Create a stored booking in any status; production only creates submitted ones. */
	protected function booking( array $data = array(), string $status = 'submitted' ) {
		$booking = ( new BookingRepository() )->create(
			array_merge(
				array(
					'venue_term_id' => $this->venue_id,
					'artist_name'   => 'Test Band',
					'intake'        => array(),
				),
				$data
			)
		);
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		$this->set_booking( $booking['id'], array( 'status' => $status ) );
		return $this->stored_booking( $booking['id'] );
	}

	/** Read one booking through the repository. */
	protected function stored_booking( int $booking_id ): array {
		return ( new BookingRepository() )->get( $booking_id );
	}

	/** Activity kinds recorded for one booking, newest first. */
	protected function activity_kinds( int $booking_id ): array {
		return array_column( ( new BookingActivityRepository() )->list_for_booking( $booking_id ), 'kind' );
	}

	/** The production hold repository with its production authorization. */
	protected function holds(): BookingHoldRepository {
		return new BookingHoldRepository();
	}

	/** Assert the outcome is one WP_Error code, and return the error. */
	protected function assertErrorCode( string $code, $result, string $message = '' ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
		return $result;
	}
}

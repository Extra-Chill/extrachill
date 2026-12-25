<?php
/**
 * Booking hold, conflict, and hold-aware lifecycle tests on real booking tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Assertions inspect disposable booking tables directly.

require_once __DIR__ . '/BookingStateTestCase.php';

use DataMachineEvents\Core\EventDatesTable;
use ExtraChillEvents\Abilities\VenueBookingAbilities;
use ExtraChillEvents\Abilities\VenueBookingHoldAbilities;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueBookingConfig;

/** Holds serialize a venue space, expire on database time, and gate confirmation. */
final class BookingHoldTest extends BookingStateTestCase {
	/** Create a booking with a chosen performance, ready to hold unless a status says otherwise. */
	private function performance( string $start = '2030-08-01 20:00:00', string $end = '2030-08-01 23:00:00', string $space = 'main-room', array $overrides = array() ) {
		$status = $overrides['status'] ?? 'negotiating';
		unset( $overrides['status'] );
		return $this->booking(
			array_merge(
				array(
					'deal'                 => $this->deal(),
					'space_key'            => $space,
					'performance_start_at' => $start,
					'performance_end_at'   => $end,
				),
				$overrides
			),
			$status
		);
	}

	/** Fill the venue with held bookings that each have their own selected hold. */
	private function seed_held_venue( int $count, bool $elapsed ): void {
		global $wpdb;
		$booking = $this->performance( '2032-01-01 20:00:00', '2032-01-01 23:00:00' );
		$hold    = $this->holds()->create( $booking['id'], 1, $this->actor_id );
		( new BookingLifecycle() )->transition( $booking['id'], 'held', 2, $this->actor_id );
		$rows = array(
			BookingSchema::bookings_table() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . BookingSchema::bookings_table() . ' WHERE id = %d', $booking['id'] ), ARRAY_A ),
			BookingSchema::holds_table()    => $this->stored_hold( $hold['hold']['id'] ),
		);

		$rows[ BookingSchema::holds_table() ]['expires_at'] = $elapsed ? $wpdb->get_var( 'SELECT UTC_TIMESTAMP()' ) : '2035-01-01 00:00:00';
		foreach ( $rows as $table => $row ) {
			$wpdb->query( "DELETE FROM {$table}" );
			$tuples = array();
			for ( $id = 1; $id <= $count; ++$id ) {
				$row['id'] = $id;
				if ( isset( $row['public_id'] ) ) {
					$row['public_id'] = sprintf( '123e4567-e89b-42d3-a456-%012d', $id );
				} else {
					$row['booking_id'] = $id;
				}
				$tuples[] = '(' . implode( ',', array_map( static fn( $value ): string => null === $value ? 'NULL' : "'" . esc_sql( (string) $value ) . "'", $row ) ) . ')';
			}
			$this->assertSame( $count, $wpdb->query( "INSERT INTO {$table} (" . implode( ',', array_keys( $row ) ) . ') VALUES ' . implode( ',', $tuples ) ) );
		}
	}

	/** The production repository, recording overlap queries and optionally answering them itself. */
	private function observed_holds(): BookingHoldRepository {
		return new class() extends BookingHoldRepository {
			public array $overlap_queries   = array();
			public ?array $overlap_response = null;

			protected function query_canonical_overlaps( array $query ) {
				$this->overlap_queries[] = $query;
				return $this->overlap_response ?? parent::query_canonical_overlaps( $query );
			}
		};
	}

	private function count_bookings( string $status ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . BookingSchema::bookings_table() . ' WHERE status = %s', $status ) );
	}

	private function count_holds(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . BookingSchema::holds_table() );
	}

	/** Expiry jobs waiting for one hold, as [ hold ID, attempt ] argument lists. */
	private function scheduled_expiries( int $hold_id ): array {
		$found = array();
		foreach ( range( 0, 3 ) as $attempt ) {
			if ( as_has_scheduled_action( BookingHoldRepository::EXPIRY_HOOK, array( $hold_id, $attempt ), BookingHoldRepository::SCHEDULER_GROUP ) ) {
				$found[] = array( $hold_id, $attempt );
			}
		}
		return $found;
	}

	private function require_action_scheduler(): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler ships with Data Machine, which the managed suite loads.' );
		}
	}

	public function test_combined_schema_installs_site_scoped_holds_contract(): void {
		global $wpdb;
		$this->assertSame( '16', BookingSchema::SCHEMA_VERSION );
		$this->assertTrue( BookingSchema::install() );
		$table = BookingSchema::holds_table();
		$this->assertSame( $wpdb->prefix . 'ec_booking_holds', $table );
		$this->assertStringContainsString( 'ENGINE=InnoDB', $wpdb->get_row( "SHOW CREATE TABLE {$table}", ARRAY_N )[1] );
		$index = array_filter( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ), static fn( array $row ): bool => 'venue_space_overlap' === $row['Key_name'] );
		$this->assertSame( array( 'venue_term_id', 'space_key', 'status', 'start_at', 'end_at' ), array_column( $index, 'Column_name' ) );
		$this->assertTrue( BookingSchema::health() );
	}

	public function test_ranges_are_strict_and_half_open_boundaries_do_not_conflict(): void {
		$this->assertErrorCode( 'invalid_booking_date_range', $this->performance( '2030-08-01 20:00:00', '2030-08-01 20:00:00' ) );
		$holds      = $this->holds();
		$first      = $this->performance();
		$first_hold = $holds->create( $first['id'], 1, $this->actor_id );
		$this->assertSame( 2, $first_hold['booking_version'] );
		$this->assertSame( $first['performance_start_at'], $first_hold['hold']['start_at'] );
		$this->assertSame( $first['performance_end_at'], $first_hold['hold']['end_at'] );
		$adjacent = $this->performance( '2030-08-01 23:00:00', '2030-08-02 01:00:00' );
		$this->assertSame( 'active', $holds->create( $adjacent['id'], 1, $this->actor_id )['hold']['status'] );
		$patio = $this->performance( '2030-08-01 23:00:00', '2030-08-02 01:00:00', 'patio' );
		$this->assertSame( 'active', $holds->create( $patio['id'], 1, $this->actor_id )['hold']['status'] );

		$locks = $this->lock_names();
		$this->assertCount( 6, $locks, 'Each hold takes the venue lock, then its space lock.' );
		$this->assertSame( BookingHoldRepository::venue_lock_name( $this->venue_id ), $locks[0], 'Booking writers must acquire the venue lock first.' );
		$this->assertSame( $locks[0], $locks[2], 'The same venue must produce the same outer lock name.' );
		$this->assertSame( $locks[1], $locks[3], 'The same venue-space must produce the same inner lock name.' );
		$this->assertNotSame( $locks[1], $locks[5], 'Different spaces must not share an inner lock.' );
		$this->assertLessThanOrEqual( 64, strlen( $locks[0] ) );

		switch_to_blog( self::factory()->blog->create() );
		$other_venue_lock = BookingHoldRepository::venue_lock_name( $this->venue_id );
		$other_space_lock = BookingHoldRepository::venue_space_lock_name( $this->venue_id, 'main-room' );
		restore_current_blog();
		$this->assertNotSame( $locks[0], $other_venue_lock, 'Different site tables must not share advisory locks.' );
		$this->assertNotSame( $locks[1], $other_space_lock, 'Different site tables must not share advisory locks.' );
	}

	public function test_same_space_conflicts_different_space_succeeds_and_elapsed_never_blocks(): void {
		$holds   = $this->holds();
		$first   = $this->performance();
		$created = $holds->create( $first['id'], 1, $this->actor_id );
		$overlap = $this->performance( '2030-08-01 22:00:00', '2030-08-02 00:00:00' );
		$this->assertErrorCode( 'booking_time_conflict', $holds->create( $overlap['id'], 1, $this->actor_id ) );
		$different = $this->performance( '2030-08-01 22:00:00', '2030-08-02 00:00:00', 'patio' );
		$this->assertSame( 'active', $holds->create( $different['id'], 1, $this->actor_id )['hold']['status'] );

		$this->elapse_hold( $created['hold']['id'] );
		$retry = $holds->create( $overlap['id'], 1, $this->actor_id );
		$this->assertSame( 'active', $retry['hold']['status'], 'An exactly elapsed hold must not block even before cleanup.' );
	}

	/** Public availability ignores private inquiries but closes for venue-created holds. */
	public function test_public_interval_availability_keeps_inquiries_private_and_blocks_active_holds(): void {
		$holds = $this->holds();
		$this->performance( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room', array( 'status' => 'submitted' ) );
		$this->assertSame(
			array( 'available' => true ),
			$holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ),
			'Pending inquiries must remain private and accept competition.'
		);

		$held = $this->performance( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room' );
		$hold = $holds->create( $held['id'], 1, $this->actor_id );

		$this->assertSame(
			array( 'available' => false ),
			$holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' )
		);
		$this->assertSame(
			array( 'available' => true ),
			$holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 17:00:00', '2030-08-01 20:00:00' ),
			'An adjacent same-day interval must remain open.'
		);
		$this->assertSame( array( 'available' ), array_keys( $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ) ) );

		$holds->release( $hold['hold']['id'], 1, $this->actor_id, 'Venue reopened the interval.' );
		$this->assertSame(
			array( 'available' => true ),
			$holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ),
			'Releasing the venue hold must reopen competition.'
		);
	}

	/** Confirmed bookings and canonical events close only overlapping intervals. */
	public function test_public_interval_availability_blocks_confirmed_and_canonical_overlaps(): void {
		$holds     = $this->holds();
		$confirmed = $this->performance( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room', array( 'status' => 'confirmed' ) );

		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 20:30:00', '2030-08-01 22:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'patio', '2030-08-01 20:30:00', '2030-08-01 22:00:00' ) );

		$this->set_booking( $confirmed['id'], array( 'status' => 'cancelled' ) );
		$this->single_space_venue();
		$this->canonical_event( '2030-08-01 21:00:00', '2030-08-01 22:00:00' );
		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 18:00:00', '2030-08-01 21:00:00' ) );
	}

	/** Public availability and final admission reject dates before venue-local today. */
	public function test_public_interval_rejects_dates_before_venue_local_today(): void {
		$holds     = $this->holds();
		$venue_now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'America/New_York' ) );
		$yesterday = $venue_now->modify( '-1 day' )->format( 'Y-m-d' );
		$today     = $venue_now->format( 'Y-m-d' );
		$tomorrow  = $venue_now->modify( '+1 day' )->format( 'Y-m-d' );

		$past = $holds->public_interval_availability( $this->venue_id, 'main-room', $yesterday . ' 00:00:00', $today . ' 00:00:00' );
		$this->assertInstanceOf( WP_Error::class, $past );
		$this->assertErrorCode( 'booking_availability_date_past', $past );
		$this->assertSame( 400, $past->get_error_data()['status'] );

		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', $today . ' 00:00:00', $tomorrow . ' 00:00:00' ), 'Venue-local today remains requestable.' );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );

		$called   = 0;
		$admitted = $holds->admit_public_interval(
			array(
				'venue_term_id'       => $this->venue_id,
				'requested_space_key' => 'main-room',
				'requested_start_at'  => '2020-01-01 00:00:00',
				'requested_end_at'    => '2020-01-02 00:00:00',
				'intake'              => array( 'config_revision' => 1 ),
			),
			static function () use ( &$called ) {
				++$called;
				return 'should-not-run';
			}
		);
		$this->assertErrorCode( 'booking_availability_date_past', $admitted );
		$this->assertSame( 0, $called, 'Final admission must not run for a past date.' );
	}

	/** The allowed-weekdays list normalizes to unique, sorted ISO weekdays and rejects anything else. */
	public function test_allowed_weekdays_normalization(): void {
		$this->assertSame( array(), VenueBookingConfig::normalize_allowed_weekdays( array() ) );
		$this->assertSame( array( 3, 5 ), VenueBookingConfig::normalize_allowed_weekdays( array( 5, 3, 5 ) ) );
		foreach ( array( array( 0 ), array( 8 ), array( '3' ), array( 3.0 ), 'wednesday', array( 1, 2, 3, 4, 5, 6, 7, 1 ) ) as $invalid ) {
			$error = VenueBookingConfig::normalize_allowed_weekdays( $invalid );
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertErrorCode( 'invalid_booking_allowed_weekdays', $error );
		}

		$config = ( new VenueBookingConfig() )->get( $this->venue_id );
		$this->assertSame( array(), $config['allowed_weekdays'], 'Stored configs without the field allow every day.' );
		$this->assertSame( array(), ( new VenueBookingConfig() )->defaults()['allowed_weekdays'] );
		$this->assertSame( array(), ( new VenueBookingConfig() )->get_public_projection( $this->venue_id )['allowed_weekdays'] ?? array() );
	}

	/** A Wednesday-only venue accepts Wednesdays and rejects other days on availability and admission. */
	public function test_public_interval_enforces_allowed_weekdays(): void {
		$holds = $this->holds();
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-03 00:00:00', '2030-08-04 00:00:00' ), 'An empty list allows any weekday.' );

		$this->configure( array( 'allowed_weekdays' => array( 3 ) ) );

		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-07 00:00:00', '2030-08-08 00:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-07 23:30:00', '2030-08-08 02:00:00' ), 'The weekday is read in venue-local time, not UTC.' );

		$saturday = $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-03 00:00:00', '2030-08-04 00:00:00' );
		$this->assertInstanceOf( WP_Error::class, $saturday );
		$this->assertErrorCode( 'booking_availability_weekday_unavailable', $saturday );
		$this->assertSame( 400, $saturday->get_error_data()['status'] );
		$this->assertSame( array( 3 ), $saturday->get_error_data()['allowed_weekdays'] );

		$called   = 0;
		$admitted = $holds->admit_public_interval(
			array(
				'venue_term_id'       => $this->venue_id,
				'requested_space_key' => 'main-room',
				'requested_start_at'  => '2030-08-10 00:00:00',
				'requested_end_at'    => '2030-08-11 00:00:00',
				'intake'              => array( 'config_revision' => 1 ),
			),
			static function () use ( &$called ) {
				++$called;
				return 'should-not-run';
			}
		);
		$this->assertErrorCode( 'booking_availability_weekday_unavailable', $admitted );
		$this->assertSame( 0, $called, 'Final admission must not run for a disallowed weekday.' );
	}

	/** Venue operators can still hold any day by hand at a weekday-restricted venue. */
	public function test_operator_holds_ignore_allowed_weekdays(): void {
		$this->configure( array( 'allowed_weekdays' => array( 3 ) ) );
		$booking = $this->performance( '2030-08-04 00:00:00', '2030-08-04 03:00:00' );
		$hold    = $this->holds()->create( $booking['id'], 1, $this->actor_id );
		$this->assertIsArray( $hold, 'A Saturday-night operator hold must not be weekday-restricted.' );
	}

	/** An unbound published event still blocks the only space of a single-space venue. */
	public function test_unbound_canonical_event_blocks_single_space_venue(): void {
		$holds = $this->holds();
		$this->single_space_venue();
		$this->canonical_event( '2030-08-01 21:00:00', '2030-08-01 22:00:00' );

		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$booking = $this->performance( '2030-08-02 00:00:00', '2030-08-02 03:00:00' );
		$error   = $holds->create( $booking['id'], 1, $this->actor_id );
		$this->assertErrorCode( 'booking_time_conflict', $error );
		$this->assertSame( 'single_space_venue', $error->get_error_data()['canonical_event_space_policy'] );
	}

	/** At a multi-space venue an unbound event (e.g. a scraped karaoke night) cannot fill every room. */
	public function test_unbound_canonical_event_does_not_block_multi_space_venue(): void {
		$holds = $this->holds();
		$this->canonical_event( '2030-08-01 21:00:00', '2030-08-01 22:00:00' );

		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'patio', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$called   = 0;
		$admitted = $holds->admit_public_interval(
			array(
				'venue_term_id'       => $this->venue_id,
				'requested_space_key' => 'patio',
				'requested_start_at'  => '2030-08-01 00:00:00',
				'requested_end_at'    => '2030-08-02 00:00:00',
				'intake'              => array( 'config_revision' => 1 ),
			),
			static function () use ( &$called ) {
				++$called;
				return 'admitted';
			}
		);
		$this->assertSame( 'admitted', $admitted );
		$this->assertSame( 1, $called );
	}

	/** An event converted from a booking blocks only the space it was booked into. */
	public function test_booking_bound_canonical_event_blocks_only_its_space(): void {
		$holds = $this->holds();
		$bound = $this->performance( '2030-08-02 01:00:00', '2030-08-02 02:00:00', 'patio', array( 'status' => 'completed' ) );
		$event_id = $this->canonical_event( '2030-08-01 21:00:00', '2030-08-01 22:00:00' );
		$this->set_booking( $bound['id'], array( 'event_id' => $event_id ) );

		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( $this->venue_id, 'patio', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );

		$patio = $this->performance( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'patio' );
		$error = $holds->create( $patio['id'], 1, $this->actor_id );
		$this->assertErrorCode( 'booking_time_conflict', $error );
		$this->assertSame( 'space', $error->get_error_data()['canonical_event_space_policy'] );
		$this->assertSame( $event_id, $error->get_error_data()['conflict']['event_id'] );
	}

	/** Overlaps beyond the first page are still evaluated before declaring a date open. */
	public function test_canonical_overlaps_are_paged_until_a_blocking_event_is_found(): void {
		$holds = $this->observed_holds();
		$this->single_space_venue();
		for ( $id = 1; $id <= 150; ++$id ) {
			$other = $this->performance( '2031-01-01 00:00:00', '2031-01-01 01:00:00', 'main-room', array( 'status' => 'completed' ) );
			$this->set_booking( $other['id'], array( 'space_key' => 'retired-room' ) );
			$this->set_booking( $other['id'], array( 'event_id' => $this->canonical_event( '2030-08-01 19:00:00', '2030-08-01 20:00:00' ) ) );
		}
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->canonical_event( '2030-08-01 21:00:00', '2030-08-01 22:00:00' );
		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( $this->venue_id, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->assertSame( 2, end( $holds->overlap_queries )['page'] );
	}

	/** Final admission callback runs under the filled-state lock and loses a race clearly. */
	public function test_public_interval_final_admission_revalidates_before_callback(): void {
		$holds = $this->holds();
		$input = array(
			'venue_term_id'       => $this->venue_id,
			'requested_space_key'  => 'main-room',
			'requested_start_at'   => '2030-08-01 20:00:00',
			'requested_end_at'     => '2030-08-01 23:00:00',
			'intake'               => array( 'config_revision' => 1 ),
		);
		$called = 0;
		$this->assertSame( 'accepted', $holds->admit_public_interval( $input, static function () use ( &$called ) {
			++$called;
			return 'accepted';
		} ) );

		$held = $this->performance( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room' );
		$hold     = $holds->create( $held['id'], 1, $this->actor_id );
		$reserved = $holds->admit_public_interval( $input, static function () use ( &$called ) {
			++$called;
			return 'should-not-run';
		} );
		$this->assertErrorCode( 'booking_inquiry_interval_unavailable', $reserved );
		$this->assertSame( 1, $called );

		$holds->release( $hold['hold']['id'], 1, $this->actor_id, 'Released before the show was confirmed.' );
		$this->performance( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room', array( 'status' => 'confirmed' ) );
		$filled = $holds->admit_public_interval( $input, static function () use ( &$called ) {
			++$called;
			return 'should-not-run';
		} );
		$this->assertErrorCode( 'booking_inquiry_interval_unavailable', $filled );
		$this->assertSame( 1, $called );
	}

	public function test_duplicate_exact_active_hold_is_rejected_without_booking_mutation(): void {
		$holds   = $this->holds();
		$booking = $this->performance();
		$holds->create( $booking['id'], 1, $this->actor_id );
		$duplicate = $holds->create( $booking['id'], 2, $this->actor_id );
		$this->assertErrorCode( 'booking_hold_already_active', $duplicate );
		$this->assertSame( 409, $duplicate->get_error_data()['status'] );
		$this->assertSame( 2, $this->stored_booking( $booking['id'] )['version'] );
		$this->assertSame( 1, $this->count_holds() );
	}

	public function test_release_is_optimistic_audited_and_does_not_increment_booking_version(): void {
		$holds   = $this->holds();
		$booking = $this->performance();
		$created = $holds->create( $booking['id'], 1, $this->actor_id );
		$this->assertErrorCode( 'booking_hold_version_conflict', $holds->release( $created['hold']['id'], 2, $this->actor_id, 'changed plans' ) );
		$released = $holds->release( $created['hold']['id'], 1, $this->actor_id, 'changed plans' );
		$this->assertSame( 'released', $released['status'] );
		$this->assertSame( 'changed plans', $released['release_reason'] );
		$this->assertSame( 2, $this->stored_booking( $booking['id'] )['version'], 'Release is hold-local and intentionally leaves the booking version unchanged.' );
		$this->assertSame( 'hold_released', ( new BookingActivityRepository() )->list_for_booking( $booking['id'] )[0]['kind'] );
		$empty      = $this->performance( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$empty_hold = $holds->create( $empty['id'], 1, $this->actor_id );
		$this->assertErrorCode( 'booking_hold_release_reason_required', $holds->release( $empty_hold['hold']['id'], 1, $this->actor_id, '<b></b>' ) );
	}

	public function test_hold_creation_is_restricted_to_operational_statuses(): void {
		$holds = $this->holds();
		foreach ( array( 'submitted', 'needs_info', 'under_review', 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$booking = $this->performance( '2031-01-01 20:00:00', '2031-01-01 23:00:00', 'main-room', array( 'status' => $status ) );
			$result  = $holds->create( $booking['id'], 1, $this->actor_id );
			$this->assertErrorCode( 'booking_hold_status_forbidden', $result, $status );
			$this->assertSame( 409, $result->get_error_data()['status'] );
		}
	}

	public function test_scheduler_cleanup_is_idempotent_and_exact_expiry_is_elapsed(): void {
		$this->require_action_scheduler();
		$holds   = $this->holds();
		$booking = $this->performance();
		$id      = $holds->create( $booking['id'], 1, $this->actor_id )['hold']['id'];
		$this->assertSame( array( array( $id, 0 ) ), $this->scheduled_expiries( $id ) );
		$this->elapse_hold( $id );
		$this->assertSame( 'expired', $holds->expire( $id )['status'] );
		$this->assertSame( 'expired', $holds->expire( $id )['status'] );
		$this->assertSame( 2, $holds->get( $id )['version'] );
	}

	public function test_hold_lifetime_and_effective_expiry_use_database_time(): void {
		$this->set_database_time( '2034-01-01 00:00:00' );
		$holds   = $this->holds();
		$booking = $this->performance( '2034-08-01 20:00:00', '2034-08-01 23:00:00' );
		$created = $holds->create( $booking['id'], 1, $this->actor_id );
		$this->assertSame( '2034-01-01 00:00:00', $created['hold']['created_at'] );
		$this->assertSame( '2034-01-01 00:30:00', $created['hold']['expires_at'] );

		$this->set_database_time( '2034-01-01 00:30:00' );
		$this->assertSame( 'expired', $holds->get( $created['hold']['id'] )['status'] );
		$this->assertErrorCode( 'booking_hold_not_active', $holds->release( $created['hold']['id'], 1, $this->actor_id, 'database expiry' ) );
	}

	public function test_hold_creation_returns_database_clock_errors(): void {
		$holds   = $this->holds();
		$booking = $this->performance( '2034-09-01 20:00:00', '2034-09-01 23:00:00' );
		$this->fail_query( '/^SELECT UTC_TIMESTAMP\(\) AS current_at/' );

		$result = $holds->create( $booking['id'], 1, $this->actor_id );
		$this->assertErrorCode( 'booking_hold_clock_read_failed', $result );
		$this->assertSame( 1, $this->stored_booking( $booking['id'] )['version'] );
	}

	public function test_elapsed_holds_are_effectively_expired_in_get_list_and_release(): void {
		$holds   = $this->holds();
		$booking = $this->performance();
		$created = $holds->create( $booking['id'], 1, $this->actor_id );
		$id      = $created['hold']['id'];
		$this->elapse_hold( $id );
		$this->assertSame( 'expired', $holds->get( $id )['status'] );
		$this->assertSame( $holds->get( $id )['expires_at'], $holds->get( $id )['expired_at'] );
		$this->assertCount(
			0,
			$holds->list(
				array(
					'venue_term_id' => $this->venue_id,
					'status'        => 'active',
				),
				$this->actor_id
			)
		);
		$expired = $holds->list(
			array(
				'venue_term_id' => $this->venue_id,
				'status'        => 'expired',
			),
			$this->actor_id
		);
		$this->assertSame( array( 'expired' ), array_column( $expired, 'status' ) );
		$this->assertSame( 'expired', $holds->list( array( 'venue_term_id' => $this->venue_id ), $this->actor_id )[0]['status'] );
		$this->assertErrorCode( 'booking_hold_not_active', $holds->release( $id, 1, $this->actor_id, 'too late' ) );
		$this->assertSame( 'expired', $this->stored_hold( $id )['status'], 'Release must persist elapsed state before returning not-active.' );
	}

	public function test_expiring_selected_hold_reopens_held_booking_but_alternative_expiry_does_not(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance();
		$selected  = $holds->create( $booking['id'], 1, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $selected['hold']['id'] );
		BookingHoldRepository::expire_scheduled( $selected['hold']['id'] );
		$this->assertSame( 'expired', $holds->get( $selected['hold']['id'] )['status'] );
		$reopened = $this->stored_booking( $booking['id'] );
		$this->assertSame( 'negotiating', $reopened['status'] );
		$this->assertSame( 4, $reopened['version'] );
		$activity = ( new BookingActivityRepository() )->list_for_booking( $booking['id'] );
		$this->assertSame( array( 'notification_requested', 'status_changed', 'hold_expired', 'status_changed', 'hold_created' ), array_column( $activity, 'kind' ) );

		$replacement = $holds->create( $booking['id'], 4, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 5, $this->actor_id );
		$alternative = $this->copy_hold( $replacement['hold']['id'], array( 'space_key' => 'patio' ) );
		$this->elapse_hold( $alternative );
		$this->assertSame( 'expired', $holds->expire( $alternative )['status'] );
		$this->assertSame( 'held', $this->stored_booking( $booking['id'] )['status'] );
	}

	public function test_create_reconciles_elapsed_held_booking_before_replacement(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance();
		$selected  = $holds->create( $booking['id'], 1, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $selected['hold']['id'] );
		$stale = $holds->create( $booking['id'], 3, $this->actor_id );
		$this->assertErrorCode( 'booking_version_conflict', $stale );
		$this->assertSame( 4, $stale->get_error_data()['current_version'] );
		$this->assertSame( 'negotiating', $this->stored_booking( $booking['id'] )['status'] );
		$replacement = $holds->create( $booking['id'], 4, $this->actor_id );
		$this->assertSame( 'active', $replacement['hold']['status'] );
		$this->assertSame( 5, $replacement['booking_version'] );
	}

	public function test_transition_reconciles_elapsed_held_booking_before_validation(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance();
		$selected  = $holds->create( $booking['id'], 1, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $selected['hold']['id'] );
		$result = $lifecycle->transition( $booking['id'], 'confirmed', 3, $this->actor_id );
		$this->assertErrorCode( 'booking_version_conflict', $result );
		$this->assertSame( 4, $result->get_error_data()['current_version'] );
		$this->assertSame( 'negotiating', $this->stored_booking( $booking['id'] )['status'] );
	}

	public function test_authoritative_booking_get_and_list_reconcile_elapsed_held_state(): void {
		$holds         = $this->holds();
		$lifecycle     = new BookingLifecycle();
		$abilities     = new VenueBookingAbilities();

		$first      = $this->performance();
		$first_hold = $holds->create( $first['id'], 1, $this->actor_id );
		$lifecycle->transition( $first['id'], 'held', 2, $this->actor_id );
		$unchanged = $holds->reconcile_booking( $this->stored_booking( $first['id'] ) );
		$this->assertSame( 'held', $unchanged['status'] );
		$this->assertSame( 3, $unchanged['version'] );
		$this->elapse_hold( $first_hold['hold']['id'] );
		$read = $abilities->get_booking( array( 'booking_id' => $first['id'] ) );
		$this->assertSame( 'negotiating', $read['status'] );
		$this->assertSame( 4, $read['version'] );

		$second      = $this->performance( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$second_hold = $holds->create( $second['id'], 1, $this->actor_id );
		$lifecycle->transition( $second['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $second_hold['hold']['id'] );
		$list  = $abilities->list_bookings( array( 'venue_term_id' => $this->venue_id ) );
		$by_id = array_column( $list, null, 'id' );
		$this->assertSame( 'negotiating', $by_id[ $second['id'] ]['status'] );
		$this->assertSame( 4, $by_id[ $second['id'] ]['version'] );
	}

	public function test_booking_list_reconciles_before_status_filter_and_pagination(): void {
		$holds         = $this->holds();
		$lifecycle     = new BookingLifecycle();
		$abilities     = new VenueBookingAbilities();
		$first         = $this->performance( '2031-02-01 20:00:00', '2031-02-01 23:00:00' );
		$first_hold    = $holds->create( $first['id'], 1, $this->actor_id );
		$lifecycle->transition( $first['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $first_hold['hold']['id'] );
		$second      = $this->performance( '2031-03-01 20:00:00', '2031-03-01 23:00:00' );
		$second_hold = $holds->create( $second['id'], 1, $this->actor_id );
		$lifecycle->transition( $second['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $second_hold['hold']['id'] );

		$page_one = $abilities->list_bookings(
			array(
				'venue_term_id' => $this->venue_id,
				'status'        => 'negotiating',
				'limit'         => 1,
				'offset'        => 0,
			)
		);
		$page_two = $abilities->list_bookings(
			array(
				'venue_term_id' => $this->venue_id,
				'status'        => 'negotiating',
				'limit'         => 1,
				'offset'        => 1,
			)
		);
		$this->assertSame( array( $second['id'] ), array_column( $page_one, 'id' ) );
		$this->assertSame( array( $first['id'] ), array_column( $page_two, 'id' ) );
		$this->assertSame(
			array(),
			$abilities->list_bookings(
				array(
					'venue_term_id' => $this->venue_id,
					'status'        => 'held',
				)
			)
		);
	}

	public function test_more_than_five_hundred_valid_held_bookings_do_not_block_listing(): void {
		$this->seed_held_venue( 501, false );
		$abilities                 = new VenueBookingAbilities();
		$result                    = $abilities->list_bookings(
			array(
				'venue_term_id' => $this->venue_id,
				'status'        => 'held',
				'limit'         => 1,
			)
		);
		$this->assertCount( 1, $result );
		$this->assertSame( 'held', $result[0]['status'] );
	}

	public function test_stale_held_batches_make_forward_progress_before_filters(): void {
		$this->seed_held_venue( 101, true );
		$abilities                 = new VenueBookingAbilities();
		$first_page                = $abilities->list_bookings(
			array(
				'venue_term_id' => $this->venue_id,
				'status'        => 'negotiating',
				'limit'         => 100,
				'offset'        => 0,
			)
		);
		$second_page               = $abilities->list_bookings(
			array(
				'venue_term_id' => $this->venue_id,
				'status'        => 'negotiating',
				'limit'         => 100,
				'offset'        => 100,
			)
		);
		$this->assertCount( 100, $first_page );
		$this->assertCount( 1, $second_page );
		$this->assertSame(
			array(),
			$abilities->list_bookings(
				array(
					'venue_term_id' => $this->venue_id,
					'status'        => 'held',
				)
			)
		);
		$this->assertSame( 101, $this->count_bookings( 'negotiating' ) );
	}

	public function test_exact_reconciliation_safety_cap_succeeds_when_no_stale_rows_remain(): void {
		$this->seed_held_venue( 1000, true );
		$this->assertTrue( $this->holds()->reconcile_venue( $this->venue_id ) );
		$this->assertSame( 1000, $this->count_bookings( 'negotiating' ) );
	}

	public function test_over_reconciliation_safety_cap_is_retryable_only_when_stale_remains(): void {
		$this->seed_held_venue( 1001, true );
		$result        = $this->holds()->reconcile_venue( $this->venue_id );
		$this->assertErrorCode( 'booking_hold_venue_reconciliation_limit', $result );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( 1000, $result->get_error_data()['processed'] );
		$this->assertSame( 1, $this->count_bookings( 'held' ) );
	}

	public function test_bind_reconciles_before_expected_version_check(): void {
		$holds      = $this->holds();
		$lifecycle  = new BookingLifecycle();
		$bound      = $this->performance( '2031-05-01 20:00:00', '2031-05-01 23:00:00' );
		$bound_hold = $holds->create( $bound['id'], 1, $this->actor_id );
		$lifecycle->transition( $bound['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $bound_hold['hold']['id'] );
		$bind_result = $lifecycle->bind_artist( $bound['id'], null, null, 3, $this->actor_id );
		$this->assertErrorCode( 'booking_version_conflict', $bind_result );
		$this->assertSame( 4, $bind_result->get_error_data()['current_version'] );
	}

	public function test_elapsed_selected_release_reconciles_before_and_after_lock(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$pre       = $this->performance( '2031-06-01 20:00:00', '2031-06-01 23:00:00' );
		$pre_hold  = $holds->create( $pre['id'], 1, $this->actor_id );
		$lifecycle->transition( $pre['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $pre_hold['hold']['id'] );
		$this->assertErrorCode( 'booking_hold_not_active', $holds->release( $pre_hold['hold']['id'], 1, $this->actor_id, 'elapsed' ) );
		$this->assertSame( 'negotiating', $this->stored_booking( $pre['id'] )['status'] );

		$raced      = $this->performance( '2031-07-01 20:00:00', '2031-07-01 23:00:00' );
		$raced_hold = $holds->create( $raced['id'], 1, $this->actor_id );
		$lifecycle->transition( $raced['id'], 'held', 2, $this->actor_id );
		$this->before_query( '/^START TRANSACTION$/', fn() => $this->elapse_hold( $raced_hold['hold']['id'] ) );
		$this->assertErrorCode( 'booking_hold_not_active', $holds->release( $raced_hold['hold']['id'], 1, $this->actor_id, 'elapsed during lock' ) );
		$this->assertSame( 'negotiating', $this->stored_booking( $raced['id'] )['status'] );

		$write_race      = $this->performance( '2031-07-02 20:00:00', '2031-07-02 23:00:00' );
		$write_race_hold = $holds->create( $write_race['id'], 1, $this->actor_id );
		$this->before_query( '/ec_booking_holds SET status = .released/', fn() => $this->set_database_time( $write_race_hold['hold']['expires_at'] ) );
		$this->assertErrorCode( 'booking_hold_not_active', $holds->release( $write_race_hold['hold']['id'], 1, $this->actor_id, 'elapsed at write' ) );
		$this->assertSame( 'expired', $this->stored_hold( $write_race_hold['hold']['id'] )['status'] );
		$this->assertSame( 'negotiating', $this->stored_booking( $write_race['id'] )['status'] );
	}

	public function test_booking_get_and_list_reauthorize_under_membership_lock(): void {
		$abilities = new VenueBookingAbilities();
		$booking   = $this->performance( '2031-09-01 20:00:00', '2031-09-01 23:00:00' );
		$this->assertSame( $booking['id'], $abilities->get_booking( array( 'booking_id' => $booking['id'] ) )['id'] );

		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $abilities->get_booking( array( 'booking_id' => $booking['id'] ) ) );
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $abilities->list_bookings( array( 'venue_term_id' => $this->venue_id ) ) );
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $abilities->get_booking_activity( array( 'booking_id' => $booking['id'] ) ) );
		$this->assertSame( 4, $this->sent( '/^START TRANSACTION$/' ), 'Each denial must come from the locked check, after the early check passed.' );
	}

	public function test_booking_get_and_list_deny_before_reconciliation_mutation(): void {
		$abilities = new VenueBookingAbilities();
		$booking   = $this->performance( '2031-10-01 20:00:00', '2031-10-01 23:00:00' );
		$hold_id   = $this->holds()->create( $booking['id'], 1, $this->actor_id )['hold']['id'];
		( new BookingLifecycle() )->transition( $booking['id'], 'held', 2, $this->actor_id );
		$this->elapse_hold( $hold_id );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );

		$this->assertErrorCode( 'venue_action_forbidden', $abilities->get_booking( array( 'booking_id' => $booking['id'] ) ) );
		$this->assertSame( 'held', $this->stored_booking( $booking['id'] )['status'] );
		$this->assertSame( 'active', $this->stored_hold( $hold_id )['status'] );

		$this->assertErrorCode( 'venue_action_forbidden', $abilities->list_bookings( array( 'venue_term_id' => $this->venue_id ) ) );
		$this->assertSame( 'held', $this->stored_booking( $booking['id'] )['status'] );
		$this->assertSame( 'active', $this->stored_hold( $hold_id )['status'] );

		$this->assertErrorCode( 'venue_action_forbidden', $abilities->get_booking_activity( array( 'booking_id' => $booking['id'] ) ) );
	}

	public function test_booking_activity_denies_venue_change_across_locked_boundary(): void {
		$booking     = $this->performance();
		$other_venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		$this->before_query( '/^START TRANSACTION$/', fn() => $this->set_booking( $booking['id'], array( 'venue_term_id' => $other_venue ) ) );

		$this->assertErrorCode( 'venue_action_forbidden', ( new VenueBookingAbilities() )->get_booking_activity( array( 'booking_id' => $booking['id'] ) ) );
	}

	public function test_selected_hold_cannot_be_explicitly_released_while_held(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance();
		$created   = $holds->create( $booking['id'], 1, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$result = $holds->release( $created['hold']['id'], 1, $this->actor_id, 'direct release' );
		$this->assertErrorCode( 'booking_held_hold_release_forbidden', $result );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'held', $this->stored_booking( $booking['id'] )['status'] );
	}

	public function test_advisory_lock_failures_release_and_transaction_rollback_are_explicit(): void {
		$holds      = $this->holds();
		$booking    = $this->performance();
		$venue_lock = BookingHoldRepository::venue_lock_name( $this->venue_id );
		$space_lock = BookingHoldRepository::venue_space_lock_name( $this->venue_id, 'main-room' );
		$this->hold_lock_elsewhere( $venue_lock );
		$this->assertErrorCode( 'booking_hold_lock_not_acquired', $holds->create( $booking['id'], 1, $this->actor_id ) );
		$this->assertSame( 0, $this->count_holds() );
		$this->release_locks_elsewhere();
		$this->clear_interceptors();

		$this->fail_query( '/^INSERT INTO `?\w*ec_booking_activity/' );
		$this->assertErrorCode( 'booking_activity_write_failed', $holds->create( $booking['id'], 1, $this->actor_id ) );
		$this->clear_interceptors();
		$this->assertSame( 1, $this->stored_booking( $booking['id'] )['version'] );
		$this->assertSame( 0, $this->count_holds() );
		$this->assertTrue( $this->lock_is_free( $venue_lock ) );
		$this->assertTrue( $this->lock_is_free( $space_lock ) );

		$this->lose_lock_release( $venue_lock );
		$this->assertErrorCode( 'booking_hold_lock_release_failed', $holds->create( $booking['id'], 1, $this->actor_id ) );
	}

	public function test_uncertain_commit_is_not_followed_by_a_false_rollback_claim(): void {
		$booking = $this->performance();
		$this->lose_next_commit_acknowledgement();
		$this->assertErrorCode( 'booking_hold_transaction_commit_uncertain', $this->holds()->create( $booking['id'], 1, $this->actor_id ) );
		$this->assertSame( 0, $this->sent( '/^ROLLBACK$/' ) );
		$this->assertTrue( $this->lock_is_free( BookingHoldRepository::venue_lock_name( $this->venue_id ) ) );
		$this->assertTrue( $this->lock_is_free( BookingHoldRepository::venue_space_lock_name( $this->venue_id, 'main-room' ) ) );
	}

	public function test_scheduler_failure_after_commit_does_not_fail_or_rollback_create(): void {
		$this->require_action_scheduler();
		$booking = $this->performance();
		add_filter(
			'pre_as_schedule_single_action',
			static function (): void {
				throw new RuntimeException( 'Scheduler unavailable.' );
			}
		);
		$diagnostics = did_action( 'extrachill_events_booking_hold_schedule_failed' );
		$result      = $this->holds()->create( $booking['id'], 1, $this->actor_id );
		$this->assertSame( 'active', $result['hold']['status'] );
		$this->assertSame( 2, $result['booking_version'] );
		$this->assertSame( 2, $this->stored_booking( $booking['id'] )['version'] );
		$this->assertSame( 0, $this->sent( '/^ROLLBACK$/' ) );
		$this->assertSame( $diagnostics + 1, did_action( 'extrachill_events_booking_hold_schedule_failed' ) );
	}

	public function test_scheduler_zero_return_is_diagnostic_but_create_remains_committed(): void {
		$this->require_action_scheduler();
		$booking = $this->performance();
		add_filter( 'pre_as_schedule_single_action', '__return_zero' );
		$diagnostics = did_action( 'extrachill_events_booking_hold_schedule_failed' );
		$result      = $this->holds()->create( $booking['id'], 1, $this->actor_id );
		$this->assertSame( 'active', $result['hold']['status'] );
		$this->assertSame( 2, $this->stored_booking( $booking['id'] )['version'] );
		$this->assertSame( $diagnostics + 1, did_action( 'extrachill_events_booking_hold_schedule_failed' ) );
	}

	public function test_failed_scheduled_expiry_retries_and_throws_visible_failure(): void {
		$this->require_action_scheduler();
		$booking = $this->performance();
		$id      = $this->holds()->create( $booking['id'], 1, $this->actor_id )['hold']['id'];
		as_unschedule_all_actions( BookingHoldRepository::EXPIRY_HOOK, array( $id, 0 ), BookingHoldRepository::SCHEDULER_GROUP );
		$this->elapse_hold( $id );
		$this->hold_lock_elsewhere( BookingHoldRepository::venue_lock_name( $this->venue_id ) );
		try {
			BookingHoldRepository::expire_scheduled( $id, 0 );
			$this->fail( 'A failed scheduled expiry must throw.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Booking hold expiration failed.', $exception->getMessage() );
		}
		$this->assertSame( array( array( $id, 1 ) ), $this->scheduled_expiries( $id ) );
	}

	public function test_failed_expiry_retry_zero_return_fires_diagnostic_and_throws(): void {
		$this->require_action_scheduler();
		$booking = $this->performance( '2031-08-01 20:00:00', '2031-08-01 23:00:00' );
		$id      = $this->holds()->create( $booking['id'], 1, $this->actor_id )['hold']['id'];
		as_unschedule_all_actions( BookingHoldRepository::EXPIRY_HOOK, array( $id, 0 ), BookingHoldRepository::SCHEDULER_GROUP );
		$this->elapse_hold( $id );
		$this->hold_lock_elsewhere( BookingHoldRepository::venue_lock_name( $this->venue_id ) );
		add_filter( 'pre_as_schedule_single_action', '__return_zero' );
		$diagnostics = did_action( 'extrachill_events_booking_hold_schedule_failed' );
		try {
			BookingHoldRepository::expire_scheduled( $id, 0 );
			$this->fail( 'A failed expiry with an unscheduled retry must throw.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Booking hold expiration failed.', $exception->getMessage() );
		}
		$this->assertSame( $diagnostics + 1, did_action( 'extrachill_events_booking_hold_schedule_failed' ) );
		$this->assertSame( array(), $this->scheduled_expiries( $id ) );
	}

	public function test_authority_is_rechecked_inside_lock(): void {
		$booking = $this->performance();
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $this->holds()->create( $booking['id'], 1, $this->actor_id ) );
		$this->assertSame( 1, $this->stored_booking( $booking['id'] )['version'] );
	}

	public function test_mutations_deny_lock_current_revoked_membership(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance( '2031-11-01 20:00:00', '2031-11-01 23:00:00' );
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $holds->create( $booking['id'], 1, $this->actor_id ) );

		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );
		$created = $holds->create( $booking['id'], 1, $this->actor_id );
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $holds->release( $created['hold']['id'], 1, $this->actor_id, 'revoked' ) );

		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id ) );

		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );
		$this->assertSame( 'held', $lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id )['status'] );
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $lifecycle->transition( $booking['id'], 'confirmed', 3, $this->actor_id ) );
		$this->assertSame( 'held', $this->stored_booking( $booking['id'] )['status'] );
	}

	public function test_list_reauthorizes_after_lock_and_rolls_back_on_revocation(): void {
		$holds   = $this->holds();
		$booking = $this->performance();
		$holds->create( $booking['id'], 1, $this->actor_id );
		$this->revoke_before_next_transaction();
		$before = $this->sent( '/^ROLLBACK$/' );
		$this->assertErrorCode( 'venue_action_forbidden', $holds->list( array( 'venue_term_id' => $this->venue_id ), $this->actor_id ) );
		$this->assertSame( $before + 1, $this->sent( '/^ROLLBACK$/' ) );
	}

	public function test_confirmed_booking_and_canonical_event_conflicts_use_half_open_local_time(): void {
		$holds     = $this->observed_holds();
		$confirmed = $this->performance( '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'main-room', array( 'status' => 'confirmed' ) );
		$overlap   = $this->performance( '2030-08-01 22:00:00', '2030-08-02 00:00:00' );
		$this->assertSame( 'confirmed_booking', $holds->create( $overlap['id'], 1, $this->actor_id )->get_error_data()['conflict']['conflict_type'] );

		$this->set_booking( $confirmed['id'], array( 'status' => 'cancelled' ) );
		$this->single_space_venue();
		$event_id = $this->canonical_event( '2030-08-01 18:30:00', '2030-08-01 19:30:00' );
		$this->assertSame( 'canonical_event', $holds->create( $overlap['id'], 1, $this->actor_id )->get_error_data()['conflict']['conflict_type'], '22:00 UTC converts to 18:00 EDT.' );
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'draft',
			)
		);
		$this->schedule_event( $event_id, '2030-08-01 18:30:00', '2030-08-01 19:30:00' );
		$this->assertSame( 'active', $holds->create( $overlap['id'], 1, $this->actor_id )['hold']['status'] );

		$repeated_hour = $this->performance( '2030-11-03 06:00:00', '2030-11-03 07:00:00' );
		$repeated      = $this->assertErrorCode( 'booking_conflict_check_failed', $holds->create( $repeated_hour['id'], 1, $this->actor_id ), 'The event index cannot tell the two 01:00 hours apart, so the hold must be refused.' );
		$this->assertSame( 'venue_overlap_unrepresentable_interval', $repeated->get_error_data()['upstream_code'] );
		$this->canonical_event( '2030-11-03 02:05:00', '2030-11-03 02:30:00' );
		$after_fold = $this->performance( '2030-11-03 07:00:00', '2030-11-03 08:00:00' );
		$this->assertSame( 'canonical_event', $holds->create( $after_fold['id'], 1, $this->actor_id )->get_error_data()['conflict']['conflict_type'], '07:00 UTC converts to 02:00 EST after the DST fallback.' );
		$crossing_fold = $this->performance( '2030-11-03 05:45:00', '2030-11-03 06:15:00' );
		$fold_error    = $this->assertErrorCode( 'booking_conflict_check_failed', $holds->create( $crossing_fold['id'], 1, $this->actor_id ) );
		$this->assertSame( 'venue_overlap_unrepresentable_interval', $fold_error->get_error_data()['upstream_code'] );

		$this->assertSame( array( 'publish' ), $holds->overlap_queries[0]['statuses'] );
		$this->assertSame( '2030-08-01T22:00:00Z', $holds->overlap_queries[0]['start'] );
	}

	public function test_canonical_overlap_contract_errors_fail_closed_and_exclusions_remain_half_open(): void {
		$holds   = $this->observed_holds();
		$booking = $this->performance();
		$create  = fn() => $holds->create( $booking['id'], 1, $this->actor_id );
		$this->fail_query( '/' . preg_quote( EventDatesTable::table_name(), '/' ) . '/' );
		$failed = $this->assertErrorCode( 'booking_conflict_check_failed', $create(), 'A failed event index query must not read as an open date.' );
		$this->assertSame(
			array(
				'status'        => 503,
				'retryable'     => true,
				'upstream_code' => 'venue_overlap_query_failed',
				'upstream_data' => array( 'status' => 500 ),
			),
			$failed->get_error_data()
		);
		$this->clear_interceptors();

		$holds->overlap_response = array(
			'venue_id' => (string) $this->venue_id,
			'events'   => array(),
		);
		$this->assertErrorCode( 'booking_canonical_overlap_contract_invalid', $create() );
		$valid                   = array(
			'venue_id' => $this->venue_id,
			'timezone' => 'America/New_York',
			'interval' => array(
				'start' => '2030-08-01T16:00:00-04:00',
				'end'   => '2030-08-01T19:00:00-04:00',
			),
			'events'   => array(),
			'page'     => 1,
			'per_page' => 100,
			'has_more' => false,
		);
		$holds->overlap_response = array_replace_recursive( $valid, array( 'interval' => array( 'start' => '2030-08-01T15:00:00-04:00' ) ) );
		$this->assertErrorCode( 'booking_canonical_overlap_contract_invalid', $create(), 'A response for a different interval must not mean no conflict.' );
		$holds->overlap_response = array_merge( $valid, array( 'has_more' => true ) );
		$this->assertErrorCode( 'booking_canonical_overlap_contract_invalid', $create(), 'An empty page cannot hide an asserted additional overlap.' );
		$holds->overlap_response = null;

		update_term_meta( $this->venue_id, '_venue_timezone', 'Not/AZone' );
		$this->assertErrorCode( 'booking_venue_timezone_invalid', $create() );
		update_term_meta( $this->venue_id, '_venue_timezone', 'America/New_York' );
		$this->single_space_venue();
		$event_id = $this->canonical_event( '2030-08-01 15:00:00', '2030-08-01 16:00:00' );
		$created  = $create();
		$this->assertSame( 'active', $created['hold']['status'], 'An event ending exactly when the hold starts is adjacent.' );
		$holds->release( $created['hold']['id'], 1, $this->actor_id, 'Free the room for its own event.' );

		$excluded = $this->performance();
		$this->schedule_event( $event_id, '2030-08-01 16:30:00', '2030-08-01 17:30:00' );
		$this->assertErrorCode( 'booking_time_conflict', $holds->create( $excluded['id'], 1, $this->actor_id ) );
		$this->set_booking( $excluded['id'], array( 'event_id' => $event_id ) );
		$this->assertSame( 'active', $holds->create( $excluded['id'], 1, $this->actor_id )['hold']['status'], 'The booking-linked canonical event is excluded from self-conflict.' );
		$this->assertSame( array( $event_id ), end( $holds->overlap_queries )['exclude'] );
	}

	public function test_lifecycle_requires_exact_hold_converts_selected_and_releases_alternatives(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance();
		$this->set_booking( $booking['id'], array( 'status' => 'negotiating' ) );
		$this->assertErrorCode( 'booking_matching_hold_required', $lifecycle->transition( $booking['id'], 'held', 1, $this->actor_id ) );
		$created = $holds->create( $booking['id'], 1, $this->actor_id );
		$elapsed = $this->copy_hold( $created['hold']['id'], array( 'space_key' => 'patio' ) );
		$live    = $this->copy_hold( $created['hold']['id'], array( 'space_key' => 'patio' ) );
		$this->elapse_hold( $elapsed );
		$held = $lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$this->assertSame( 'held', $held['status'] );
		$confirmed = $lifecycle->transition( $booking['id'], 'confirmed', 3, $this->actor_id );
		$this->assertSame( 'confirmed', $confirmed['status'] );
		$this->assertSame( 'converted', $holds->get( $created['hold']['id'] )['status'] );
		$this->assertSame( 'expired', $this->stored_hold( $elapsed )['status'] );
		$this->assertSame( 'released', $this->stored_hold( $live )['status'] );

		$other = $this->performance();
		$this->assertErrorCode( 'booking_time_conflict', $holds->create( $other['id'], 1, $this->actor_id ), 'Converted booking remains protected by confirmed-booking overlap.' );
	}

	public function test_confirmation_rolls_back_when_hold_expires_at_conversion_boundary(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance( '2031-12-01 20:00:00', '2031-12-01 23:00:00' );
		$created   = $holds->create( $booking['id'], 1, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$this->before_query( '/ec_booking_holds SET status = .converted/', fn() => $this->set_database_time( $created['hold']['expires_at'] ) );

		$result = $lifecycle->transition( $booking['id'], 'confirmed', 3, $this->actor_id );
		$this->assertErrorCode( 'booking_hold_expired_during_confirmation', $result );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'held', $this->stored_booking( $booking['id'] )['status'] );
		$this->assertSame( 3, $this->stored_booking( $booking['id'] )['version'] );
		$this->assertSame( 'active', $this->stored_hold( $created['hold']['id'] )['status'] );
	}

	public function test_confirmation_propagates_conversion_diagnostic_read_errors(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance( '2032-12-01 20:00:00', '2032-12-01 23:00:00' );
		$created   = $holds->create( $booking['id'], 1, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$this->before_query(
			'/ec_booking_holds SET status = .converted/',
			function () use ( $created ): void {
				$this->set_database_time( $created['hold']['expires_at'] );
				$this->fail_query( '/^SELECT \*, UTC_TIMESTAMP\(\) AS database_now FROM \w+ec_booking_holds WHERE id =/' );
			}
		);

		$result = $lifecycle->transition( $booking['id'], 'confirmed', 3, $this->actor_id );
		$this->assertErrorCode( 'booking_hold_read_failed', $result );
		$this->clear_interceptors();
		$this->assertSame( 'held', $this->stored_booking( $booking['id'] )['status'] );
		$this->assertSame( 3, $this->stored_booking( $booking['id'] )['version'] );
	}

	public function test_leaving_held_releases_remaining_active_holds(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->performance();
		$this->set_booking( $booking['id'], array( 'status' => 'negotiating' ) );
		$created = $holds->create( $booking['id'], 1, $this->actor_id );
		$lifecycle->transition( $booking['id'], 'held', 2, $this->actor_id );
		$result = $lifecycle->transition( $booking['id'], 'negotiating', 3, $this->actor_id );
		$this->assertSame( 'negotiating', $result['status'] );
		$this->assertSame( 'released', $holds->get( $created['hold']['id'] )['status'] );
	}

	public function test_list_is_venue_bounded_and_uses_half_open_range_filters(): void {
		$holds = $this->holds();
		$first = $this->performance();
		$holds->create( $first['id'], 1, $this->actor_id );
		$second = $this->performance( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$holds->create( $second['id'], 1, $this->actor_id );
		$list = $holds->list(
			array(
				'venue_term_id' => $this->venue_id,
				'range_start'   => '2030-08-01 23:00:00',
				'range_end'     => '2030-09-02 00:00:00',
				'limit'         => 1,
			),
			$this->actor_id
		);
		$this->assertCount( 1, $list );
		$this->assertSame( $second['id'], $list[0]['booking_id'] );
		$this->assertSame(
			'invalid_booking_hold_status',
			$holds->list(
				array(
					'venue_term_id' => $this->venue_id,
					'status'        => 'deleted',
				),
				$this->actor_id
			)->get_error_code()
		);
	}

	public function test_abilities_are_strict_rest_visible_and_do_not_enumerate_missing_records(): void {
		foreach ( array( 'extrachill/create-booking-hold', 'extrachill/release-booking-hold', 'extrachill/list-booking-holds' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertInstanceOf( WP_Ability::class, $ability, $name );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ), $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'], $name );
		}
		$this->assertSame( BookingHoldRepository::STATUSES, array_slice( wp_get_ability( 'extrachill/list-booking-holds' )->get_input_schema()['properties']['status']['enum'], 0, 4 ) );

		$checks    = 0;
		$abilities = new VenueBookingHoldAbilities(
			null,
			null,
			static function () use ( &$checks ): bool {
				++$checks;
				return true;
			}
		);
		$this->assertErrorCode( 'venue_action_forbidden', $abilities->can_access_hold( array( 'hold_id' => 999 ) ) );
		$this->assertSame( 0, $checks, 'A missing hold must be refused without revealing which venue was checked.' );
	}
}

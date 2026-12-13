<?php
/**
 * Booking hold, conflict, and hold-aware lifecycle tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\VenueBookingHoldAbilities;
use ExtraChillEvents\Abilities\VenueBookingAbilities;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Core\TeamAuthorization;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/BookingTestHarness.php';

final class BookingHoldTest extends BookingTestCase {

	protected function setUp(): void {
		$GLOBALS['ec_artist_test'] = array(
			'blog_id'       => 7,
			'stack'         => array(),
			'uuid'          => 0,
			'options'       => array(),
			'dbdelta'       => array(),
			'abilities'     => array(),
			'actions'       => array(),
			'fired_actions' => array(),
			'scheduled'     => array(),
			'cache_deletes' => array(),
			'terms'         => array(
				7 => array(
					55 => (object) array(
						'term_id'  => 55,
						'taxonomy' => 'venue',
						'name'     => 'The Room',
					),
				),
			),
			'meta'          => array(
				7 => array(
					55 => array(
						'_venue_timezone'            => 'America/New_York',
						VenueBookingConfig::META_KEY => array(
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
						),
					),
				),
			),
			'posts'         => array(),
			'post_meta'     => array(),
		);
		$GLOBALS['wpdb']           = new BookingWpdb();
	}

	private function booking( string $start = '2030-08-01 20:00:00', string $end = '2030-08-01 23:00:00', string $space = 'main-room', array $overrides = array() ) {
		$booking = ( new BookingRepository() )->create(
			array_merge(
				array(
					'venue_term_id'        => 55,
					'artist_name'          => 'Test Band',
					'intake'               => array(),
					'deal'                 => array(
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
						'ticket_url'                  => null,
						'additional_terms'           => null,
					),
					'space_key'            => $space,
					'performance_start_at' => $start,
					'performance_end_at'   => $end,
				),
				$overrides
			)
		);
		if ( is_array( $booking ) ) {
			$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $booking['id'] ]['status'] = $overrides['status'] ?? 'negotiating';
			$booking['status'] = $overrides['status'] ?? 'negotiating';
		}
		return $booking;
	}

	/** Reduce the fixture venue to its single default space. */
	private function single_space_venue(): void {
		$config           = &$GLOBALS['ec_artist_test']['meta'][7][55][ VenueBookingConfig::META_KEY ];
		$config['spaces'] = array( $config['spaces'][0] );
	}

	private function canonical_event( int $post_id, string $start, string $end ): void {
		$GLOBALS['wpdb']->event_dates[] = array(
			'post_id'        => $post_id,
			'venue_term_id'  => 55,
			'start_datetime' => $start,
			'end_datetime'   => $end,
			'post_status'    => 'publish',
		);
	}

	private function holds(): BookingHoldRepository {
		return new BookingHoldRepository( null, null, new BookingTestAuthorization() );
	}

	private function seed_held_venue( int $count, bool $elapsed ): array {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking( '2032-01-01 20:00:00', '2032-01-01 23:00:00' );
		$hold      = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$booking_row = $GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $booking['id'] ];
		$hold_row    = $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $hold['hold']['id'] ];
		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ] = array();
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ]    = array();
		for ( $id = 1; $id <= $count; ++$id ) {
			$booking_row['id']        = $id;
			$booking_row['public_id'] = sprintf( '123e4567-e89b-42d3-a456-%012d', $id );
			$hold_row['id']           = $id;
			$hold_row['booking_id']   = $id;
			$hold_row['expires_at']   = $elapsed ? gmdate( 'Y-m-d H:i:s' ) : '2035-01-01 00:00:00';
			$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $id ] = $booking_row;
			$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $id ]    = $hold_row;
		}
		return array( $holds, $lifecycle );
	}

	public function test_combined_schema_installs_site_scoped_holds_contract(): void {
		$this->assertSame( '17', BookingSchema::SCHEMA_VERSION );
		$this->assertTrue( BookingSchema::install() );
		$table = BookingSchema::holds_table();
		$this->assertSame( 'wp_7_ec_booking_holds', $table );
		$this->assertSame( 'InnoDB', $GLOBALS['wpdb']->engines[ $table ] );
		$this->assertSame( array( 'venue_term_id', 'space_key', 'status', 'start_at', 'end_at' ), $GLOBALS['wpdb']->schemas[ $table ]['indexes']['venue_space_overlap']['columns'] );
		$this->assertTrue( BookingSchema::health() );
	}

	public function test_ranges_are_strict_and_half_open_boundaries_do_not_conflict(): void {
		$this->assertSame( 'invalid_booking_date_range', $this->booking( '2030-08-01 20:00:00', '2030-08-01 20:00:00' )->get_error_code() );
		$holds = $this->holds();
		$first = $this->booking();
		$first_hold = $holds->create( $first['id'], 1, 12 );
		$this->assertSame( 2, $first_hold['booking_version'] );
		$this->assertSame( $first['performance_start_at'], $first_hold['hold']['start_at'] );
		$this->assertSame( $first['performance_end_at'], $first_hold['hold']['end_at'] );
		$adjacent = $this->booking( '2030-08-01 23:00:00', '2030-08-02 01:00:00' );
		$this->assertSame( 'active', $holds->create( $adjacent['id'], 1, 12 )['hold']['status'] );
		$patio = $this->booking( '2030-08-01 23:00:00', '2030-08-02 01:00:00', 'patio' );
		$this->assertSame( 'active', $holds->create( $patio['id'], 1, 12 )['hold']['status'] );
		$this->assertSame( BookingHoldRepository::venue_lock_name( 55 ), $GLOBALS['wpdb']->lock_names[0][1], 'Booking writers must acquire the venue lock first.' );
		$this->assertSame( $GLOBALS['wpdb']->lock_names[0][1], $GLOBALS['wpdb']->lock_names[4][1], 'The same venue must produce the same outer lock name.' );
		$this->assertSame( $GLOBALS['wpdb']->lock_names[1][1], $GLOBALS['wpdb']->lock_names[5][1], 'The same venue-space must produce the same inner lock name.' );
		$this->assertNotSame( $GLOBALS['wpdb']->lock_names[1][1], $GLOBALS['wpdb']->lock_names[9][1], 'Different spaces must not share an inner lock.' );
		$this->assertLessThanOrEqual( 64, strlen( $GLOBALS['wpdb']->lock_names[0][1] ) );
		$first_lock = $GLOBALS['wpdb']->lock_names[0][1];
		$GLOBALS['wpdb']->prefix = 'wp_8_';
		$other_site = $this->booking( '2030-10-01 20:00:00', '2030-10-01 23:00:00' );
		$holds->create( $other_site['id'], 1, 12 );
		$this->assertNotSame( $first_lock, $GLOBALS['wpdb']->lock_names[12][1], 'Different site tables must not share advisory locks.' );
	}

	public function test_same_space_conflicts_different_space_succeeds_and_elapsed_never_blocks(): void {
		$holds   = $this->holds();
		$first   = $this->booking();
		$created = $holds->create( $first['id'], 1, 12 );
		$overlap = $this->booking( '2030-08-01 22:00:00', '2030-08-02 00:00:00' );
		$this->assertSame( 'booking_time_conflict', $holds->create( $overlap['id'], 1, 12 )->get_error_code() );
		$different = $this->booking( '2030-08-01 22:00:00', '2030-08-02 00:00:00', 'patio' );
		$this->assertSame( 'active', $holds->create( $different['id'], 1, 12 )['hold']['status'] );

		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $created['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$retry = $holds->create( $overlap['id'], 1, 12 );
		$this->assertSame( 'active', $retry['hold']['status'], 'An exactly elapsed hold must not block even before cleanup.' );
	}

	/** Public availability ignores private inquiries but closes for venue-created holds. */
	public function test_public_interval_availability_keeps_inquiries_private_and_blocks_active_holds(): void {
		$holds = $this->holds();
		$this->booking( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room', array( 'status' => 'submitted' ) );
		$this->assertSame(
			array( 'available' => true ),
			$holds->public_interval_availability( 55, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ),
			'Pending inquiries must remain private and accept competition.'
		);

		$held = $this->booking( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room' );
		$hold = $holds->create( $held['id'], 1, 12 );

		$this->assertSame(
			array( 'available' => false ),
			$holds->public_interval_availability( 55, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' )
		);
		$this->assertSame(
			array( 'available' => true ),
			$holds->public_interval_availability( 55, 'main-room', '2030-08-01 17:00:00', '2030-08-01 20:00:00' ),
			'An adjacent same-day interval must remain open.'
		);
		$this->assertSame( array( 'available' ), array_keys( $holds->public_interval_availability( 55, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ) ) );

		$holds->release( $hold['hold']['id'], 1, 12, 'Venue reopened the interval.' );
		$this->assertSame(
			array( 'available' => true ),
			$holds->public_interval_availability( 55, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ),
			'Releasing the venue hold must reopen competition.'
		);
	}

	/** Confirmed bookings and canonical events close only overlapping intervals. */
	public function test_public_interval_availability_blocks_confirmed_and_canonical_overlaps(): void {
		$holds = $this->holds();
		$this->booking( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room', array( 'status' => 'confirmed' ) );

		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 20:30:00', '2030-08-01 22:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'patio', '2030-08-01 20:30:00', '2030-08-01 22:00:00' ) );

		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ] = array();
		$this->single_space_venue();
		$GLOBALS['wpdb']->event_dates[] = array(
			'post_id'        => 901,
			'venue_term_id' => 55,
			'start_datetime' => '2030-08-01 21:00:00',
			'end_datetime'   => '2030-08-01 22:00:00',
			'post_status'    => 'publish',
		);
		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 18:00:00', '2030-08-01 21:00:00' ) );
	}

	/** Public availability and final admission reject dates before venue-local today. */
	public function test_public_interval_rejects_dates_before_venue_local_today(): void {
		$holds     = $this->holds();
		$venue_now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'America/New_York' ) );
		$yesterday = $venue_now->modify( '-1 day' )->format( 'Y-m-d' );
		$today     = $venue_now->format( 'Y-m-d' );
		$tomorrow  = $venue_now->modify( '+1 day' )->format( 'Y-m-d' );

		$past = $holds->public_interval_availability( 55, 'main-room', $yesterday . ' 00:00:00', $today . ' 00:00:00' );
		$this->assertInstanceOf( \WP_Error::class, $past );
		$this->assertSame( 'booking_availability_date_past', $past->get_error_code() );
		$this->assertSame( 400, $past->get_error_data()['status'] );

		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', $today . ' 00:00:00', $tomorrow . ' 00:00:00' ), 'Venue-local today remains requestable.' );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );

		$called   = 0;
		$admitted = $holds->admit_public_interval(
			array(
				'venue_term_id'       => 55,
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
		$this->assertSame( 'booking_availability_date_past', $admitted->get_error_code() );
		$this->assertSame( 0, $called, 'Final admission must not run for a past date.' );
	}

	/** The allowed-weekdays list normalizes to unique, sorted ISO weekdays and rejects anything else. */
	public function test_allowed_weekdays_normalization(): void {
		$this->assertSame( array(), VenueBookingConfig::normalize_allowed_weekdays( array() ) );
		$this->assertSame( array( 3, 5 ), VenueBookingConfig::normalize_allowed_weekdays( array( 5, 3, 5 ) ) );
		foreach ( array( array( 0 ), array( 8 ), array( '3' ), array( 3.0 ), 'wednesday', array( 1, 2, 3, 4, 5, 6, 7, 1 ) ) as $invalid ) {
			$error = VenueBookingConfig::normalize_allowed_weekdays( $invalid );
			$this->assertInstanceOf( \WP_Error::class, $error );
			$this->assertSame( 'invalid_booking_allowed_weekdays', $error->get_error_code() );
		}

		$config = ( new VenueBookingConfig() )->get( 55 );
		$this->assertSame( array(), $config['allowed_weekdays'], 'Stored configs without the field allow every day.' );
		$this->assertSame( array(), ( new VenueBookingConfig() )->defaults()['allowed_weekdays'] );
		$this->assertSame( array(), ( new VenueBookingConfig() )->get_public_projection( 55 )['allowed_weekdays'] ?? array() );
	}

	/** A Wednesday-only venue accepts Wednesdays and rejects other days on availability and admission. */
	public function test_public_interval_enforces_allowed_weekdays(): void {
		$holds = $this->holds();
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-03 00:00:00', '2030-08-04 00:00:00' ), 'An empty list allows any weekday.' );

		$GLOBALS['ec_artist_test']['meta'][7][55][ VenueBookingConfig::META_KEY ]['allowed_weekdays'] = array( 3 );

		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-07 00:00:00', '2030-08-08 00:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-07 23:30:00', '2030-08-08 02:00:00' ), 'The weekday is read in venue-local time, not UTC.' );

		$saturday = $holds->public_interval_availability( 55, 'main-room', '2030-08-03 00:00:00', '2030-08-04 00:00:00' );
		$this->assertInstanceOf( \WP_Error::class, $saturday );
		$this->assertSame( 'booking_availability_weekday_unavailable', $saturday->get_error_code() );
		$this->assertSame( 400, $saturday->get_error_data()['status'] );
		$this->assertSame( array( 3 ), $saturday->get_error_data()['allowed_weekdays'] );

		$called   = 0;
		$admitted = $holds->admit_public_interval(
			array(
				'venue_term_id'       => 55,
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
		$this->assertSame( 'booking_availability_weekday_unavailable', $admitted->get_error_code() );
		$this->assertSame( 0, $called, 'Final admission must not run for a disallowed weekday.' );
	}

	/** Venue operators can still hold any day by hand at a weekday-restricted venue. */
	public function test_operator_holds_ignore_allowed_weekdays(): void {
		$GLOBALS['ec_artist_test']['meta'][7][55][ VenueBookingConfig::META_KEY ]['allowed_weekdays'] = array( 3 );
		$booking = $this->booking( '2030-08-04 00:00:00', '2030-08-04 03:00:00' );
		$hold    = $this->holds()->create( $booking['id'], 1, 12 );
		$this->assertIsArray( $hold, 'A Saturday-night operator hold must not be weekday-restricted.' );
	}

	/** An unbound published event still blocks the only space of a single-space venue. */
	public function test_unbound_canonical_event_blocks_single_space_venue(): void {
		$holds = $this->holds();
		$this->single_space_venue();
		$this->canonical_event( 910, '2030-08-01 21:00:00', '2030-08-01 22:00:00' );

		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$booking = $this->booking( '2030-08-02 00:00:00', '2030-08-02 03:00:00' );
		$error   = $holds->create( $booking['id'], 1, 12 );
		$this->assertSame( 'booking_time_conflict', $error->get_error_code() );
		$this->assertSame( 'single_space_venue', $error->get_error_data()['canonical_event_space_policy'] );
	}

	/** At a multi-space venue an unbound event (e.g. a scraped karaoke night) cannot fill every room. */
	public function test_unbound_canonical_event_does_not_block_multi_space_venue(): void {
		$holds = $this->holds();
		$this->canonical_event( 911, '2030-08-01 21:00:00', '2030-08-01 22:00:00' );

		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'patio', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$called   = 0;
		$admitted = $holds->admit_public_interval(
			array(
				'venue_term_id'       => 55,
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
		$bound = $this->booking( '2030-08-02 01:00:00', '2030-08-02 02:00:00', 'patio', array( 'status' => 'completed' ) );
		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $bound['id'] ]['event_id'] = 912;
		$this->canonical_event( 912, '2030-08-01 21:00:00', '2030-08-01 22:00:00' );

		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( 55, 'patio', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );

		$patio = $this->booking( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'patio' );
		$error = $holds->create( $patio['id'], 1, 12 );
		$this->assertSame( 'booking_time_conflict', $error->get_error_code() );
		$this->assertSame( 'space', $error->get_error_data()['canonical_event_space_policy'] );
		$this->assertSame( 912, $error->get_error_data()['conflict']['event_id'] );
	}

	/** Overlaps beyond the first page are still evaluated before declaring a date open. */
	public function test_canonical_overlaps_are_paged_until_a_blocking_event_is_found(): void {
		$holds = $this->holds();
		$this->single_space_venue();
		for ( $id = 1; $id <= 150; ++$id ) {
			$other = $this->booking( '2031-01-01 00:00:00', '2031-01-01 01:00:00', 'main-room', array( 'status' => 'completed' ) );
			$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $other['id'] ]['space_key'] = 'retired-room';
			$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $other['id'] ]['event_id']  = 2000 + $id;
			$this->canonical_event( 2000 + $id, '2030-08-01 19:00:00', '2030-08-01 20:00:00' );
		}
		$this->assertSame( array( 'available' => true ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->canonical_event( 3000, '2030-08-01 21:00:00', '2030-08-01 22:00:00' );
		$this->assertSame( array( 'available' => false ), $holds->public_interval_availability( 55, 'main-room', '2030-08-01 00:00:00', '2030-08-02 00:00:00' ) );
		$this->assertSame( 2, end( $GLOBALS['ec_artist_test']['overlap_calls'] )['page'] );
	}

	/** Final admission callback runs under the filled-state lock and loses a race clearly. */
	public function test_public_interval_final_admission_revalidates_before_callback(): void {
		$holds = $this->holds();
		$input = array(
			'venue_term_id'        => 55,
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

		$held = $this->booking( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room' );
		$holds->create( $held['id'], 1, 12 );
		$reserved = $holds->admit_public_interval( $input, static function () use ( &$called ) {
			++$called;
			return 'should-not-run';
		} );
		$this->assertSame( 'booking_inquiry_interval_unavailable', $reserved->get_error_code() );
		$this->assertSame( 1, $called );

		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ] = array();
		$this->booking( '2030-08-02 00:00:00', '2030-08-02 03:00:00', 'main-room', array( 'status' => 'confirmed' ) );
		$filled = $holds->admit_public_interval( $input, static function () use ( &$called ) {
			++$called;
			return 'should-not-run';
		} );
		$this->assertSame( 'booking_inquiry_interval_unavailable', $filled->get_error_code() );
		$this->assertSame( 1, $called );
	}

	public function test_duplicate_exact_active_hold_is_rejected_without_booking_mutation(): void {
		$holds   = $this->holds();
		$booking = $this->booking();
		$holds->create( $booking['id'], 1, 12 );
		$duplicate = $holds->create( $booking['id'], 2, 12 );
		$this->assertSame( 'booking_hold_already_active', $duplicate->get_error_code() );
		$this->assertSame( 409, $duplicate->get_error_data()['status'] );
		$this->assertSame( 2, ( new BookingRepository() )->get( $booking['id'] )['version'] );
		$this->assertCount( 1, $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ] );
	}

	public function test_release_is_optimistic_audited_and_does_not_increment_booking_version(): void {
		$holds   = $this->holds();
		$booking = $this->booking();
		$created = $holds->create( $booking['id'], 1, 12 );
		$this->assertSame( 'booking_hold_version_conflict', $holds->release( $created['hold']['id'], 2, 12, 'changed plans' )->get_error_code() );
		$released = $holds->release( $created['hold']['id'], 1, 12, 'changed plans' );
		$this->assertSame( 'released', $released['status'] );
		$this->assertSame( 'changed plans', $released['release_reason'] );
		$this->assertSame( 2, ( new BookingRepository() )->get( $booking['id'] )['version'], 'Release is hold-local and intentionally leaves the booking version unchanged.' );
		$this->assertSame( 'hold_released', ( new BookingActivityRepository() )->list_for_booking( $booking['id'] )[0]['kind'] );
		$empty      = $this->booking( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$empty_hold = $holds->create( $empty['id'], 1, 12 );
		$this->assertSame( 'booking_hold_release_reason_required', $holds->release( $empty_hold['hold']['id'], 1, 12, '<b></b>' )->get_error_code() );
	}

	public function test_hold_creation_is_restricted_to_operational_statuses(): void {
		$holds = $this->holds();
		foreach ( array( 'submitted', 'needs_info', 'under_review', 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$booking = $this->booking( '2031-01-01 20:00:00', '2031-01-01 23:00:00', 'main-room', array( 'status' => $status ) );
			$result  = $holds->create( $booking['id'], 1, 12 );
			$this->assertSame( 'booking_hold_status_forbidden', $result->get_error_code(), $status );
			$this->assertSame( 409, $result->get_error_data()['status'] );
		}
	}

	public function test_scheduler_cleanup_is_idempotent_and_exact_expiry_is_elapsed(): void {
		$holds   = $this->holds();
		$booking = $this->booking();
		$created = $holds->create( $booking['id'], 1, 12 );
		$this->assertCount( 1, $GLOBALS['ec_artist_test']['scheduled'] );
		$this->assertSame( BookingHoldRepository::EXPIRY_HOOK, $GLOBALS['ec_artist_test']['scheduled'][0]['hook'] );
		$this->assertSame( array( $created['hold']['id'], 0 ), $GLOBALS['ec_artist_test']['scheduled'][0]['args'] );
		$id = $created['hold']['id'];
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $id ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame( 'expired', $holds->expire( $id )['status'] );
		$this->assertSame( 'expired', $holds->expire( $id )['status'] );
		$this->assertSame( 2, $holds->get( $id )['version'] );
	}

	public function test_hold_lifetime_and_effective_expiry_use_database_time(): void {
		$GLOBALS['wpdb']->database_now = '2034-01-01 00:00:00';

		$holds   = $this->holds();
		$booking = $this->booking( '2034-08-01 20:00:00', '2034-08-01 23:00:00' );
		$created = $holds->create( $booking['id'], 1, 12 );
		$this->assertSame( '2034-01-01 00:00:00', $created['hold']['created_at'] );
		$this->assertSame( '2034-01-01 00:30:00', $created['hold']['expires_at'] );

		$GLOBALS['wpdb']->database_now = '2034-01-01 00:30:00';
		$this->assertSame( 'expired', $holds->get( $created['hold']['id'] )['status'] );
		$this->assertSame( 'booking_hold_not_active', $holds->release( $created['hold']['id'], 1, 12, 'database expiry' )->get_error_code() );
	}

	public function test_hold_creation_returns_database_clock_errors(): void {
		$holds   = $this->holds();
		$booking = $this->booking( '2034-09-01 20:00:00', '2034-09-01 23:00:00' );
		$GLOBALS['wpdb']->fail_clock_reads = true;

		$result = $holds->create( $booking['id'], 1, 12 );
		$this->assertSame( 'booking_hold_clock_read_failed', $result->get_error_code() );
		$this->assertSame( 1, ( new BookingRepository() )->get( $booking['id'] )['version'] );
	}

	public function test_elapsed_holds_are_effectively_expired_in_get_list_and_release(): void {
		$holds   = $this->holds();
		$booking = $this->booking();
		$created = $holds->create( $booking['id'], 1, 12 );
		$id      = $created['hold']['id'];
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $id ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame( 'expired', $holds->get( $id )['status'] );
		$this->assertSame( $holds->get( $id )['expires_at'], $holds->get( $id )['expired_at'] );
		$this->assertCount(
			0,
			$holds->list(
				array(
					'venue_term_id' => 55,
					'status'        => 'active',
				),
				12
			)
		);
		$expired = $holds->list(
			array(
				'venue_term_id' => 55,
				'status'        => 'expired',
			),
			12
		);
		$this->assertSame( array( 'expired' ), array_column( $expired, 'status' ) );
		$this->assertSame( 'expired', $holds->list( array( 'venue_term_id' => 55 ), 12 )[0]['status'] );
		$this->assertSame( 'booking_hold_not_active', $holds->release( $id, 1, 12, 'too late' )->get_error_code() );
		$this->assertSame( 'expired', $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $id ]['status'], 'Release must persist elapsed state before returning not-active.' );
	}

	public function test_expiring_selected_hold_reopens_held_booking_but_alternative_expiry_does_not(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking();
		$selected  = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $selected['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		BookingHoldRepository::expire_scheduled( $selected['hold']['id'] );
		$this->assertSame( 'expired', $holds->get( $selected['hold']['id'] )['status'] );
		$reopened = ( new BookingRepository() )->get( $booking['id'] );
		$this->assertSame( 'negotiating', $reopened['status'] );
		$this->assertSame( 4, $reopened['version'] );
		$activity = ( new BookingActivityRepository() )->list_for_booking( $booking['id'] );
		$this->assertSame( array( 'status_changed', 'hold_expired', 'status_changed', 'hold_created' ), array_column( $activity, 'kind' ) );

		$replacement = $holds->create( $booking['id'], 4, 12 );
		$lifecycle->transition( $booking['id'], 'held', 5, 12 );
		$alternative               = $replacement['hold'];
		$alternative['id']         = 3;
		$alternative['space_key']  = 'patio';
		$alternative['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][3] = $alternative;
		$holds->expire( 3 );
		$this->assertSame( 'held', ( new BookingRepository() )->get( $booking['id'] )['status'] );
	}

	public function test_create_reconciles_elapsed_held_booking_before_replacement(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking();
		$selected  = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $selected['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$stale = $holds->create( $booking['id'], 3, 12 );
		$this->assertSame( 'booking_version_conflict', $stale->get_error_code() );
		$this->assertSame( 4, $stale->get_error_data()['current_version'] );
		$this->assertSame( 'negotiating', ( new BookingRepository() )->get( $booking['id'] )['status'] );
		$replacement = $holds->create( $booking['id'], 4, 12 );
		$this->assertSame( 'active', $replacement['hold']['status'] );
		$this->assertSame( 5, $replacement['booking_version'] );
	}

	public function test_transition_reconciles_elapsed_held_booking_before_validation(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking();
		$selected  = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $selected['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$result = $lifecycle->transition( $booking['id'], 'confirmed', 3, 12 );
		$this->assertSame( 'booking_version_conflict', $result->get_error_code() );
		$this->assertSame( 4, $result->get_error_data()['current_version'] );
		$this->assertSame( 'negotiating', ( new BookingRepository() )->get( $booking['id'] )['status'] );
	}

	public function test_authoritative_booking_get_and_list_reconcile_elapsed_held_state(): void {
		$holds         = $this->holds();
		$lifecycle     = new BookingLifecycle( null, null, null, null, $holds );
		$authorization = new BookingTestAuthorization();
		$abilities     = new VenueBookingAbilities( new BookingRepository(), $lifecycle, $authorization, $holds );

		$first      = $this->booking();
		$first_hold = $holds->create( $first['id'], 1, 12 );
		$lifecycle->transition( $first['id'], 'held', 2, 12 );
		$unchanged = $holds->reconcile_booking( ( new BookingRepository() )->get( $first['id'] ) );
		$this->assertSame( 'held', $unchanged['status'] );
		$this->assertSame( 3, $unchanged['version'] );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $first_hold['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$read = $abilities->get_booking( array( 'booking_id' => $first['id'] ) );
		$this->assertSame( 'negotiating', $read['status'] );
		$this->assertSame( 4, $read['version'] );

		$second      = $this->booking( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$second_hold = $holds->create( $second['id'], 1, 12 );
		$lifecycle->transition( $second['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $second_hold['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$list  = $abilities->list_bookings( array( 'venue_term_id' => 55 ) );
		$by_id = array_column( $list, null, 'id' );
		$this->assertSame( 'negotiating', $by_id[ $second['id'] ]['status'] );
		$this->assertSame( 4, $by_id[ $second['id'] ]['version'] );
	}

	public function test_booking_list_reconciles_before_status_filter_and_pagination(): void {
		$holds         = $this->holds();
		$lifecycle     = new BookingLifecycle( null, null, null, null, $holds );
		$authorization = new BookingTestAuthorization();
		$abilities     = new VenueBookingAbilities( new BookingRepository(), $lifecycle, $authorization, $holds );
		$first         = $this->booking( '2031-02-01 20:00:00', '2031-02-01 23:00:00' );
		$first_hold    = $holds->create( $first['id'], 1, 12 );
		$lifecycle->transition( $first['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $first_hold['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$second      = $this->booking( '2031-03-01 20:00:00', '2031-03-01 23:00:00' );
		$second_hold = $holds->create( $second['id'], 1, 12 );
		$lifecycle->transition( $second['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $second_hold['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );

		$page_one = $abilities->list_bookings(
			array(
				'venue_term_id' => 55,
				'status'        => 'negotiating',
				'limit'         => 1,
				'offset'        => 0,
			)
		);
		$page_two = $abilities->list_bookings(
			array(
				'venue_term_id' => 55,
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
					'venue_term_id' => 55,
					'status'        => 'held',
				)
			)
		);
	}

	public function test_more_than_five_hundred_valid_held_bookings_do_not_block_listing(): void {
		list( $holds, $lifecycle ) = $this->seed_held_venue( 501, false );
		$abilities                 = new VenueBookingAbilities( new BookingRepository(), $lifecycle, new BookingTestAuthorization(), $holds );
		$result                    = $abilities->list_bookings(
			array(
				'venue_term_id' => 55,
				'status'        => 'held',
				'limit'         => 1,
			)
		);
		$this->assertCount( 1, $result );
		$this->assertSame( 'held', $result[0]['status'] );
	}

	public function test_stale_held_batches_make_forward_progress_before_filters(): void {
		list( $holds, $lifecycle ) = $this->seed_held_venue( 101, true );
		$abilities                 = new VenueBookingAbilities( new BookingRepository(), $lifecycle, new BookingTestAuthorization(), $holds );
		$first_page                = $abilities->list_bookings(
			array(
				'venue_term_id' => 55,
				'status'        => 'negotiating',
				'limit'         => 100,
				'offset'        => 0,
			)
		);
		$second_page               = $abilities->list_bookings(
			array(
				'venue_term_id' => 55,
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
					'venue_term_id' => 55,
					'status'        => 'held',
				)
			)
		);
		$this->assertCount(
			101,
			array_filter(
				$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ],
				static function ( $booking ) {
					return 'negotiating' === $booking['status'];
				}
			)
		);
	}

	public function test_exact_reconciliation_safety_cap_succeeds_when_no_stale_rows_remain(): void {
		list( $holds ) = $this->seed_held_venue( 1000, true );
		$this->assertTrue( $holds->reconcile_venue( 55 ) );
		$this->assertCount(
			1000,
			array_filter(
				$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ],
				static function ( $booking ) {
					return 'negotiating' === $booking['status'];
				}
			)
		);
	}

	public function test_over_reconciliation_safety_cap_is_retryable_only_when_stale_remains(): void {
		list( $holds ) = $this->seed_held_venue( 1001, true );
		$result        = $holds->reconcile_venue( 55 );
		$this->assertSame( 'booking_hold_venue_reconciliation_limit', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( 1000, $result->get_error_data()['processed'] );
		$this->assertCount(
			1,
			array_filter(
				$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ],
				static function ( $booking ) {
					return 'held' === $booking['status'];
				}
			)
		);
	}

	public function test_bind_reconciles_before_expected_version_check(): void {
		$holds      = $this->holds();
		$lifecycle  = new BookingLifecycle( null, null, null, null, $holds );
		$bound      = $this->booking( '2031-05-01 20:00:00', '2031-05-01 23:00:00' );
		$bound_hold = $holds->create( $bound['id'], 1, 12 );
		$lifecycle->transition( $bound['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $bound_hold['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$bind_result = $lifecycle->bind_artist( $bound['id'], null, null, 3, 12 );
		$this->assertSame( 'booking_version_conflict', $bind_result->get_error_code() );
		$this->assertSame( 4, $bind_result->get_error_data()['current_version'] );
	}

	public function test_elapsed_selected_release_reconciles_before_and_after_lock(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$pre       = $this->booking( '2031-06-01 20:00:00', '2031-06-01 23:00:00' );
		$pre_hold  = $holds->create( $pre['id'], 1, 12 );
		$lifecycle->transition( $pre['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $pre_hold['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame( 'booking_hold_not_active', $holds->release( $pre_hold['hold']['id'], 1, 12, 'elapsed' )->get_error_code() );
		$this->assertSame( 'negotiating', ( new BookingRepository() )->get( $pre['id'] )['status'] );

		$raced      = $this->booking( '2031-07-01 20:00:00', '2031-07-01 23:00:00' );
		$raced_hold = $holds->create( $raced['id'], 1, 12 );
		$lifecycle->transition( $raced['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->elapse_hold_after_membership_lock = $raced_hold['hold']['id'];
		$this->assertSame( 'booking_hold_not_active', $holds->release( $raced_hold['hold']['id'], 1, 12, 'elapsed during lock' )->get_error_code() );
		$this->assertSame( 'negotiating', ( new BookingRepository() )->get( $raced['id'] )['status'] );

		$write_race      = $this->booking( '2031-07-02 20:00:00', '2031-07-02 23:00:00' );
		$write_race_hold = $holds->create( $write_race['id'], 1, 12 );
		$GLOBALS['wpdb']->elapse_hold_before_release_update = $write_race_hold['hold']['id'];
		$this->assertSame( 'booking_hold_not_active', $holds->release( $write_race_hold['hold']['id'], 1, 12, 'elapsed at write' )->get_error_code() );
		$this->assertSame( 'expired', $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $write_race_hold['hold']['id'] ]['status'] );
		$this->assertSame( 'negotiating', ( new BookingRepository() )->get( $write_race['id'] )['status'] );
	}

	public function test_booking_get_and_list_reauthorize_under_membership_lock(): void {
		$authorization                          = new BookingTestAuthorization();
		$holds                                  = new BookingHoldRepository( null, null, $authorization );
		$lifecycle                              = new BookingLifecycle( null, null, $authorization, null, $holds );
		$abilities                              = new VenueBookingAbilities( new BookingRepository(), $lifecycle, $authorization, $holds );
		$booking                                = $this->booking( '2031-09-01 20:00:00', '2031-09-01 23:00:00' );
		$GLOBALS['wpdb']->after_membership_lock = static function () use ( $authorization ) {
			unset( $authorization->allowed['12:55'] );
		};
		$get                                    = $abilities->get_booking( array( 'booking_id' => $booking['id'] ) );
		$this->assertSame( 'venue_action_forbidden', $get->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, $get );

		$authorization->allowed['12:55']        = true;
		$GLOBALS['wpdb']->after_membership_lock = static function () use ( $authorization ) {
			unset( $authorization->allowed['12:55'] );
		};
		$list                                   = $abilities->list_bookings( array( 'venue_term_id' => 55 ) );
		$this->assertSame( 'venue_action_forbidden', $list->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, $list );

		$authorization->allowed['12:55']        = true;
		$GLOBALS['wpdb']->after_membership_lock = static function () use ( $authorization ) {
			unset( $authorization->allowed['12:55'] );
		};
		$activity                               = $abilities->get_booking_activity( array( 'booking_id' => $booking['id'] ) );
		$this->assertSame( 'venue_action_forbidden', $activity->get_error_code() );
	}

	public function test_booking_get_and_list_deny_before_reconciliation_mutation(): void {
		$authorization = new BookingTestAuthorization();
		$holds         = new BookingHoldRepository( null, null, $authorization );
		$lifecycle     = new BookingLifecycle( null, null, $authorization, null, $holds );
		$abilities     = new VenueBookingAbilities( new BookingRepository(), $lifecycle, $authorization, $holds );
		$booking       = $this->booking( '2031-10-01 20:00:00', '2031-10-01 23:00:00' );
		$created       = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $created['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		unset( $authorization->allowed['12:55'] );

		$get = $abilities->get_booking( array( 'booking_id' => $booking['id'] ) );
		$this->assertSame( 'venue_action_forbidden', $get->get_error_code() );
		$this->assertSame( 'held', ( new BookingRepository() )->get( $booking['id'] )['status'] );
		$this->assertSame( 'active', $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $created['hold']['id'] ]['status'] );

		$list = $abilities->list_bookings( array( 'venue_term_id' => 55 ) );
		$this->assertSame( 'venue_action_forbidden', $list->get_error_code() );
		$this->assertSame( 'held', ( new BookingRepository() )->get( $booking['id'] )['status'] );
		$this->assertSame( 'active', $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $created['hold']['id'] ]['status'] );

		$activity = $abilities->get_booking_activity( array( 'booking_id' => $booking['id'] ) );
		$this->assertSame( 'venue_action_forbidden', $activity->get_error_code() );
	}

	public function test_booking_activity_denies_venue_change_across_locked_boundary(): void {
		$authorization = new BookingTestAuthorization();
		$holds         = new BookingHoldRepository( null, null, $authorization );
		$abilities     = new VenueBookingAbilities( new BookingRepository(), null, $authorization, $holds );
		$booking       = $this->booking();
		$GLOBALS['wpdb']->after_membership_lock = static function () use ( $booking ) {
			$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $booking['id'] ]['venue_term_id'] = 66;
		};

		$result = $abilities->get_booking_activity( array( 'booking_id' => $booking['id'] ) );
		$this->assertSame( 'venue_action_forbidden', $result->get_error_code() );
	}

	public function test_selected_hold_cannot_be_explicitly_released_while_held(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking();
		$created   = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$result = $holds->release( $created['hold']['id'], 1, 12, 'direct release' );
		$this->assertSame( 'booking_held_hold_release_forbidden', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'held', ( new BookingRepository() )->get( $booking['id'] )['status'] );
	}

	public function test_advisory_lock_failures_release_and_transaction_rollback_are_explicit(): void {
		$holds                            = $this->holds();
		$booking                          = $this->booking();
		$GLOBALS['wpdb']->get_lock_result = 0;
		$this->assertSame( 'booking_hold_lock_not_acquired', $holds->create( $booking['id'], 1, 12 )->get_error_code() );
		$this->assertArrayNotHasKey( BookingSchema::holds_table(), $GLOBALS['wpdb']->rows );

		$GLOBALS['wpdb']->get_lock_result       = 1;
		$GLOBALS['wpdb']->fail_activity_inserts = true;
		$this->assertSame( 'booking_activity_write_failed', $holds->create( $booking['id'], 1, 12 )->get_error_code() );
		$this->assertSame( 1, ( new BookingRepository() )->get( $booking['id'] )['version'] );
		$this->assertSame( 'release', end( $GLOBALS['wpdb']->lock_names )[0] );

		$GLOBALS['wpdb']->fail_activity_inserts = false;
		$GLOBALS['wpdb']->release_lock_result   = 0;
		$this->assertSame( 'booking_hold_lock_release_failed', $holds->create( $booking['id'], 1, 12 )->get_error_code() );
	}

	public function test_uncertain_commit_is_not_followed_by_a_false_rollback_claim(): void {
		$holds                                    = $this->holds();
		$booking                                  = $this->booking();
		$GLOBALS['wpdb']->fail_transaction_commit = true;
		$rollbacks                                = $GLOBALS['wpdb']->rollback_queries;
		$result                                   = $holds->create( $booking['id'], 1, 12 );
		$this->assertSame( 'booking_hold_transaction_commit_uncertain', $result->get_error_code() );
		$this->assertSame( $rollbacks, $GLOBALS['wpdb']->rollback_queries );
		$this->assertSame( 'release', end( $GLOBALS['wpdb']->lock_names )[0] );
	}

	public function test_scheduler_failure_after_commit_does_not_fail_or_rollback_create(): void {
		$holds                                        = $this->holds();
		$booking                                      = $this->booking();
		$GLOBALS['ec_artist_test']['throw_scheduler'] = true;
		$rollbacks                                    = $GLOBALS['wpdb']->rollback_queries;
		$result                                       = $holds->create( $booking['id'], 1, 12 );
		$this->assertSame( 'active', $result['hold']['status'] );
		$this->assertSame( 2, $result['booking_version'] );
		$this->assertSame( $rollbacks, $GLOBALS['wpdb']->rollback_queries );
		$this->assertCount( 1, $GLOBALS['ec_artist_test']['fired_actions']['extrachill_events_booking_hold_schedule_failed'] );
	}

	public function test_scheduler_zero_return_is_diagnostic_but_create_remains_committed(): void {
		$holds                                       = $this->holds();
		$booking                                     = $this->booking();
		$GLOBALS['ec_artist_test']['scheduler_zero'] = true;
		$result                                      = $holds->create( $booking['id'], 1, 12 );
		$this->assertSame( 'active', $result['hold']['status'] );
		$this->assertSame( 2, ( new BookingRepository() )->get( $booking['id'] )['version'] );
		$this->assertCount( 1, $GLOBALS['ec_artist_test']['fired_actions']['extrachill_events_booking_hold_schedule_failed'] );
	}

	public function test_failed_scheduled_expiry_retries_and_throws_visible_failure(): void {
		$holds                                  = $this->holds();
		$booking                                = $this->booking();
		$created                                = $holds->create( $booking['id'], 1, 12 );
		$GLOBALS['ec_artist_test']['scheduled'] = array();
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $created['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['wpdb']->get_lock_result = 0;
		try {
			BookingHoldRepository::expire_scheduled( $created['hold']['id'], 0 );
			$this->fail( 'A failed scheduled expiry must throw.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Booking hold expiration failed.', $exception->getMessage() );
		}
		$this->assertCount( 1, $GLOBALS['ec_artist_test']['scheduled'] );
		$this->assertSame( array( $created['hold']['id'], 1 ), $GLOBALS['ec_artist_test']['scheduled'][0]['args'] );
	}

	public function test_failed_expiry_retry_zero_return_fires_diagnostic_and_throws(): void {
		$holds                                  = $this->holds();
		$booking                                = $this->booking( '2031-08-01 20:00:00', '2031-08-01 23:00:00' );
		$created                                = $holds->create( $booking['id'], 1, 12 );
		$GLOBALS['ec_artist_test']['scheduled'] = array();
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $created['hold']['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['wpdb']->get_lock_result            = 0;
		$GLOBALS['ec_artist_test']['scheduler_zero'] = true;
		try {
			BookingHoldRepository::expire_scheduled( $created['hold']['id'], 0 );
			$this->fail( 'A failed expiry with an unscheduled retry must throw.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Booking hold expiration failed.', $exception->getMessage() );
		}
		$this->assertCount( 1, $GLOBALS['ec_artist_test']['fired_actions']['extrachill_events_booking_hold_schedule_failed'] );
		$this->assertSame( array(), $GLOBALS['ec_artist_test']['scheduled'] );
	}

	public function test_authority_is_rechecked_inside_lock(): void {
		$authorization                          = new BookingTestAuthorization();
		$holds                                  = new BookingHoldRepository( null, null, $authorization );
		$booking                                = $this->booking();
		$GLOBALS['wpdb']->after_membership_lock = static function () use ( $authorization ) {
			unset( $authorization->allowed['12:55'] );
		};
		$this->assertSame( 'venue_action_forbidden', $holds->create( $booking['id'], 1, 12 )->get_error_code() );
		$this->assertSame( 1, ( new BookingRepository() )->get( $booking['id'] )['version'] );
	}

	public function test_mutations_deny_lock_current_revoked_membership(): void {
		$GLOBALS['ec_artist_test']['options'][ BookingSchema::VERSION_OPTION ] = BookingSchema::SCHEMA_VERSION;
		$authorization = new BookingTestAuthorization();
		$authorization->require_locked_membership = true;
		$holds         = new BookingHoldRepository( null, null, $authorization );
		$lifecycle     = new BookingLifecycle( null, null, $authorization, null, $holds );
		$booking       = $this->booking( '2031-11-01 20:00:00', '2031-11-01 23:00:00' );
		$membership_table = ec_team_fake_partition( 'venue' );
		$GLOBALS['wpdb']->rows[ $membership_table ][1] = array(
			'id'                 => 1,
			'venue_term_id'      => 55,
			'user_id'            => 12,
			'is_owner'           => 1,
			'status'             => TeamAuthorization::STATUS_ACTIVE,
			'version'            => 1,
			'created_by_user_id' => 12,
			'created_at'         => '2030-01-01 00:00:00',
			'updated_at'         => '2030-01-01 00:00:00',
			'revoked_at'         => null,
		);
		$revoke = static function () use ( $membership_table ) {
			$GLOBALS['wpdb']->rows[ $membership_table ][1]['status'] = TeamAuthorization::STATUS_REVOKED;
		};
		$GLOBALS['wpdb']->after_membership_lock = $revoke;
		$this->assertSame( 'venue_action_forbidden', $holds->create( $booking['id'], 1, 12 )->get_error_code() );

		$GLOBALS['wpdb']->rows[ $membership_table ][1]['status'] = TeamAuthorization::STATUS_ACTIVE;
		$created = $holds->create( $booking['id'], 1, 12 );
		$GLOBALS['wpdb']->after_membership_lock = $revoke;
		$this->assertSame( 'venue_action_forbidden', $holds->release( $created['hold']['id'], 1, 12, 'revoked' )->get_error_code() );

		$GLOBALS['wpdb']->rows[ $membership_table ][1]['status'] = TeamAuthorization::STATUS_ACTIVE;
		$GLOBALS['wpdb']->after_membership_lock = $revoke;
		$this->assertSame( 'venue_action_forbidden', $lifecycle->transition( $booking['id'], 'held', 2, 12 )->get_error_code() );

		$GLOBALS['wpdb']->rows[ $membership_table ][1]['status'] = TeamAuthorization::STATUS_ACTIVE;
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->after_membership_lock = $revoke;
		$this->assertSame( 'venue_action_forbidden', $lifecycle->transition( $booking['id'], 'confirmed', 3, 12 )->get_error_code() );
	}

	public function test_list_reauthorizes_after_lock_and_rolls_back_on_revocation(): void {
		$authorization = new BookingTestAuthorization();
		$holds         = new BookingHoldRepository( null, null, $authorization );
		$booking       = $this->booking();
		$holds->create( $booking['id'], 1, 12 );
		$GLOBALS['wpdb']->after_membership_lock = static function () use ( $authorization ) {
			unset( $authorization->allowed['12:55'] );
		};
		$before                                 = $GLOBALS['wpdb']->rollback_queries;
		$result                                 = $holds->list( array( 'venue_term_id' => 55 ), 12 );
		$this->assertSame( 'venue_action_forbidden', $result->get_error_code() );
		$this->assertSame( $before + 1, $GLOBALS['wpdb']->rollback_queries );
	}

	public function test_confirmed_booking_and_canonical_event_conflicts_use_half_open_local_time(): void {
		$holds     = $this->holds();
		$confirmed = $this->booking();
		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $confirmed['id'] ]['status'] = 'confirmed';
		$overlap = $this->booking( '2030-08-01 22:00:00', '2030-08-02 00:00:00' );
		$this->assertSame( 'confirmed_booking', $holds->create( $overlap['id'], 1, 12 )->get_error_data()['conflict']['conflict_type'] );

		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $confirmed['id'] ]['status'] = 'cancelled';
		$this->single_space_venue();
		$GLOBALS['wpdb']->event_dates[] = array(
			'post_id'        => 900,
			'venue_term_id'  => 55,
			'post_status'    => 'publish',
			'start_datetime' => '2030-08-01 18:30:00',
			'end_datetime'   => '2030-08-01 19:30:00',
		);
		$this->assertSame( 'canonical_event', $holds->create( $overlap['id'], 1, 12 )->get_error_data()['conflict']['conflict_type'], '22:00 UTC converts to 18:00 EDT.' );
		$GLOBALS['wpdb']->event_dates[0]['post_status'] = 'draft';
		$this->assertSame( 'active', $holds->create( $overlap['id'], 1, 12 )['hold']['status'] );
		$GLOBALS['wpdb']->event_dates = array(
			array(
				'post_id'        => 902,
				'venue_term_id'  => 55,
				'post_status'    => 'publish',
				'start_datetime' => '2030-11-03 01:05:00',
				'end_datetime'   => '2030-11-03 01:30:00',
			),
		);
		$dst                          = $this->booking( '2030-11-03 06:00:00', '2030-11-03 07:00:00' );
		$this->assertSame( 'canonical_event', $holds->create( $dst['id'], 1, 12 )->get_error_data()['conflict']['conflict_type'], '06:00 UTC converts to the repeated 01:00 hour after the DST fallback.' );
		$crossing_fold = $this->booking( '2030-11-03 05:45:00', '2030-11-03 06:15:00' );
		$GLOBALS['ec_artist_test']['overlap_result'] = new WP_Error( 'venue_overlap_unrepresentable_interval', 'The canonical index cannot represent this interval.', array( 'status' => 400 ) );
		$fold_error = $holds->create( $crossing_fold['id'], 1, 12 );
		$this->assertSame( 'booking_conflict_check_failed', $fold_error->get_error_code() );
		$this->assertSame( 'venue_overlap_unrepresentable_interval', $fold_error->get_error_data()['upstream_code'] );

		$this->assertSame( array( 'publish' ), $GLOBALS['ec_artist_test']['overlap_calls'][0]['statuses'] );
		$this->assertSame( '2030-08-01T22:00:00Z', $GLOBALS['ec_artist_test']['overlap_calls'][0]['start'] );
	}

	public function test_canonical_overlap_contract_errors_fail_closed_and_exclusions_remain_half_open(): void {
		$holds   = $this->holds();
		$booking = $this->booking();
		$GLOBALS['ec_artist_test']['overlap_result'] = new WP_Error( 'venue_overlap_query_failed', 'Unavailable.' );
		$this->assertSame( 'booking_conflict_check_failed', $holds->create( $booking['id'], 1, 12 )->get_error_code() );

		$GLOBALS['ec_artist_test']['overlap_result'] = array( 'venue_id' => '55', 'events' => array() );
		$this->assertSame( 'booking_canonical_overlap_contract_invalid', $holds->create( $booking['id'], 1, 12 )->get_error_code() );
		$GLOBALS['ec_artist_test']['overlap_result'] = array(
			'venue_id' => 55,
			'timezone' => 'America/New_York',
			'interval' => array( 'start' => '2030-08-01T15:00:00-04:00', 'end' => '2030-08-01T19:00:00-04:00' ),
			'events'   => array(),
			'page'     => 1,
			'per_page' => 100,
			'has_more' => false,
		);
		$this->assertSame( 'booking_canonical_overlap_contract_invalid', $holds->create( $booking['id'], 1, 12 )->get_error_code(), 'A response for a different interval must not mean no conflict.' );
		$GLOBALS['ec_artist_test']['overlap_result']['interval'] = array( 'start' => '2030-08-01T16:00:00-04:00', 'end' => '2030-08-01T19:00:00-04:00' );
		$GLOBALS['ec_artist_test']['overlap_result']['has_more'] = true;
		$this->assertSame( 'booking_canonical_overlap_contract_invalid', $holds->create( $booking['id'], 1, 12 )->get_error_code(), 'An empty page cannot hide an asserted additional overlap.' );

		unset( $GLOBALS['ec_artist_test']['overlap_result'] );
		$GLOBALS['ec_artist_test']['meta'][7][55]['_venue_timezone'] = 'Not/AZone';
		$this->assertSame( 'booking_venue_timezone_invalid', $holds->create( $booking['id'], 1, 12 )->get_error_code() );
		$GLOBALS['ec_artist_test']['meta'][7][55]['_venue_timezone'] = 'America/New_York';
		$GLOBALS['wpdb']->event_dates = array(
			array(
				'post_id'        => 903,
				'venue_term_id'  => 55,
				'post_status'    => 'publish',
				'start_datetime' => '2030-08-01 15:00:00',
				'end_datetime'   => '2030-08-01 16:00:00',
			),
		);
		$this->assertSame( 'active', $holds->create( $booking['id'], 1, 12 )['hold']['status'], 'An event ending exactly when the hold starts is adjacent.' );

		$excluded = $this->booking( '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'patio' );
		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $excluded['id'] ]['event_id'] = 903;
		$GLOBALS['wpdb']->event_dates[0]['start_datetime'] = '2030-08-01 16:30:00';
		$GLOBALS['wpdb']->event_dates[0]['end_datetime']   = '2030-08-01 17:30:00';
		$this->assertSame( 'active', $holds->create( $excluded['id'], 1, 12 )['hold']['status'], 'The booking-linked canonical event is excluded from self-conflict.' );
		$this->assertSame( array( 903 ), end( $GLOBALS['ec_artist_test']['overlap_calls'] )['exclude'] );
	}

	public function test_lifecycle_requires_exact_hold_converts_selected_and_releases_alternatives(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking();
		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $booking['id'] ]['status'] = 'negotiating';
		$this->assertSame( 'booking_matching_hold_required', $lifecycle->transition( $booking['id'], 'held', 1, 12 )->get_error_code() );
		$created                   = $holds->create( $booking['id'], 1, 12 );
		$alternative               = $created['hold'];
		$alternative['id']         = 2;
		$alternative['space_key']  = 'patio';
		$alternative['version']    = 1;
		$alternative['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][2] = $alternative;
		$held = $lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$this->assertSame( 'held', $held['status'] );
		$confirmed = $lifecycle->transition( $booking['id'], 'confirmed', 3, 12 );
		$this->assertSame( 'confirmed', $confirmed['status'] );
		$this->assertSame( 'converted', $holds->get( $created['hold']['id'] )['status'] );
		$this->assertSame( 'expired', $holds->get( 2 )['status'] );

		$other = $this->booking();
		$this->assertSame( 'booking_time_conflict', $holds->create( $other['id'], 1, 12 )->get_error_code(), 'Converted booking remains protected by confirmed-booking overlap.' );
	}

	public function test_confirmation_rolls_back_when_hold_expires_at_conversion_boundary(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking( '2031-12-01 20:00:00', '2031-12-01 23:00:00' );
		$created   = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->elapse_hold_before_conversion_update = $created['hold']['id'];

		$result = $lifecycle->transition( $booking['id'], 'confirmed', 3, 12 );
		$this->assertSame( 'booking_hold_expired_during_confirmation', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'held', ( new BookingRepository() )->get( $booking['id'] )['status'] );
		$this->assertSame( 3, ( new BookingRepository() )->get( $booking['id'] )['version'] );
		$this->assertSame( 'active', $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $created['hold']['id'] ]['status'] );
	}

	public function test_confirmation_propagates_conversion_diagnostic_read_errors(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking( '2032-12-01 20:00:00', '2032-12-01 23:00:00' );
		$created   = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$GLOBALS['wpdb']->elapse_hold_before_conversion_update = $created['hold']['id'];
		$GLOBALS['wpdb']->fail_read_after_conversion_update    = true;

		$result = $lifecycle->transition( $booking['id'], 'confirmed', 3, 12 );
		$this->assertSame( 'booking_hold_read_failed', $result->get_error_code() );
		$GLOBALS['wpdb']->reads_before_failure = null;
		$this->assertSame( 'held', ( new BookingRepository() )->get( $booking['id'] )['status'] );
		$this->assertSame( 3, ( new BookingRepository() )->get( $booking['id'] )['version'] );
	}

	public function test_leaving_held_releases_remaining_active_holds(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		$booking   = $this->booking();
		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $booking['id'] ]['status'] = 'negotiating';
		$created = $holds->create( $booking['id'], 1, 12 );
		$lifecycle->transition( $booking['id'], 'held', 2, 12 );
		$result = $lifecycle->transition( $booking['id'], 'negotiating', 3, 12 );
		$this->assertSame( 'negotiating', $result['status'] );
		$this->assertSame( 'released', $holds->get( $created['hold']['id'] )['status'] );
	}

	public function test_list_is_venue_bounded_and_uses_half_open_range_filters(): void {
		$holds = $this->holds();
		$first = $this->booking();
		$holds->create( $first['id'], 1, 12 );
		$second = $this->booking( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$holds->create( $second['id'], 1, 12 );
		$list = $holds->list(
			array(
				'venue_term_id' => 55,
				'range_start'   => '2030-08-01 23:00:00',
				'range_end'     => '2030-09-02 00:00:00',
				'limit'         => 1,
			),
			12
		);
		$this->assertCount( 1, $list );
		$this->assertSame( $second['id'], $list[0]['booking_id'] );
		$this->assertSame(
			'invalid_booking_hold_status',
			$holds->list(
				array(
					'venue_term_id' => 55,
					'status'        => 'deleted',
				),
				12
			)->get_error_code()
		);
	}

	public function test_abilities_are_strict_rest_visible_and_do_not_enumerate_missing_records(): void {
		$authorization = new BookingTestAuthorization();
		$abilities     = new VenueBookingHoldAbilities( null, new BookingRepository(), $authorization );
		$abilities->register();
		$registered = $GLOBALS['ec_artist_test']['abilities'];
		$this->assertSame( array( 'extrachill/create-booking-hold', 'extrachill/release-booking-hold', 'extrachill/extend-booking-hold', 'extrachill/list-booking-holds' ), array_keys( $registered ) );
		foreach ( $registered as $definition ) {
			$this->assertTrue( $definition['meta']['show_in_rest'] );
			$this->assertFalse( $definition['input_schema']['additionalProperties'] );
		}
		$this->assertSame( BookingHoldRepository::STATUSES, array_slice( $registered['extrachill/list-booking-holds']['input_schema']['properties']['status']['enum'], 0, count( BookingHoldRepository::STATUSES ) ) );
		$this->assertSame( 'venue_action_forbidden', $abilities->can_access_hold( array( 'hold_id' => 999 ) )->get_error_code() );
		$this->assertSame( array(), $authorization->calls );
	}

	/** Read every activity of one kind for a booking. */
	private function activities( int $booking_id, string $kind ): array {
		return array_values(
			array_filter(
				$GLOBALS['wpdb']->rows[ BookingSchema::activity_table() ] ?? array(),
				static fn( array $row ): bool => (int) $row['booking_id'] === $booking_id && $kind === $row['kind']
			)
		);
	}

	private function activity_data( array $row ): array {
		$payload = is_array( $row['payload'] ) ? $row['payload'] : json_decode( (string) $row['payload'], true );
		return $payload['data'] ?? $payload;
	}

	/** Create one active first hold and two queued backups on the same slot. */
	private function queued_slot( BookingHoldRepository $holds ): array {
		$first   = $this->booking();
		$second  = $this->booking();
		$third   = $this->booking( '2030-08-01 21:00:00', '2030-08-01 22:00:00' );
		$active  = $holds->create( $first['id'], 1, 12 );
		$backup  = $holds->create( $second['id'], 1, 12, 240, true );
		$backup2 = $holds->create( $third['id'], 1, 12, null, true );
		return array( $first, $second, $third, $active['hold'], $backup['hold'], $backup2['hold'] );
	}

	public function test_backup_hold_queues_behind_active_hold_but_second_active_hold_is_rejected(): void {
		$holds = $this->holds();
		list( $first, $second, $third, $active, $backup, $backup2 ) = $this->queued_slot( $holds );

		$this->assertSame( 'active', $active['status'] );
		$this->assertSame( 'backup', $backup['status'] );
		$this->assertSame( 2, $backup['queue_position'] );
		$this->assertSame( 240, $backup['duration_minutes'] );
		$this->assertSame( 'backup', $backup2['status'] );
		$this->assertSame( 3, $backup2['queue_position'] );
		$this->assertSame( 30, $backup2['duration_minutes'], 'Backups default to the venue hold length.' );

		$competing = $this->booking();
		$rejected  = $holds->create( $competing['id'], 1, 12 );
		$this->assertSame( 'booking_time_conflict', $rejected->get_error_code(), 'Without allow_backup a held slot still rejects a second hold.' );
		$this->assertSame( 'hold', $rejected->get_error_data()['conflict']['conflict_type'] );
		$this->assertSame( $active['id'], $rejected->get_error_data()['conflict']['hold_id'] ?? $active['id'], 'Only the active first hold is reported as the conflict.' );
		$this->assertSame( 'booking_hold_already_queued', $holds->create( $second['id'], 2, 12, null, true )->get_error_code() );

		$this->assertSame( 'booking_matching_hold_required', ( new BookingLifecycle( null, null, null, null, $holds ) )->transition( $second['id'], 'held', 2, 12 )->get_error_code(), 'A backup never satisfies the active-hold requirement.' );

		$listed = $holds->list(
			array(
				'venue_term_id' => 55,
				'status'        => 'backup',
			),
			12
		);
		$positions = array_column( $listed, 'queue_position', 'id' );
		ksort( $positions );
		$this->assertSame( array( $backup['id'] => 2, $backup2['id'] => 3 ), $positions );

		$free = $this->booking( '2030-08-03 20:00:00', '2030-08-03 23:00:00' );
		$this->assertSame( 'active', $holds->create( $free['id'], 1, 12, null, true )['hold']['status'], 'allow_backup on a free slot creates an ordinary active hold.' );
	}

	public function test_backups_are_rejected_for_filled_dates(): void {
		$holds     = $this->holds();
		$confirmed = $this->booking();
		$GLOBALS['wpdb']->rows[ BookingSchema::bookings_table() ][ $confirmed['id'] ]['status'] = 'confirmed';
		$other  = $this->booking();
		$result = $holds->create( $other['id'], 1, 12, null, true );
		$this->assertSame( 'booking_time_conflict', $result->get_error_code() );
		$this->assertSame( 'confirmed_booking', $result->get_error_data()['conflict']['conflict_type'] );

		$event_booking = $this->booking( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$holder        = $this->booking( '2030-09-01 20:00:00', '2030-09-01 23:00:00' );
		$holds->create( $holder['id'], 1, 12 );
		$this->single_space_venue();
		$this->canonical_event( 900, '2030-09-01 17:00:00', '2030-09-01 18:00:00' );
		$this->assertSame( 'booking_time_conflict', $holds->create( $event_booking['id'], 1, 12, null, true )->get_error_code(), 'A held slot that is also filled by a published event never accepts backups.' );
	}

	public function test_release_promotes_next_backup_exactly_once_with_fresh_expiry(): void {
		$GLOBALS['wpdb']->database_now = '2030-01-01 00:00:00';
		$holds = $this->holds();
		list( $first, $second, $third, $active, $backup, $backup2 ) = $this->queued_slot( $holds );
		$GLOBALS['ec_artist_test']['scheduled'] = array();
		$GLOBALS['wpdb']->database_now          = '2030-01-01 00:10:00';

		$released = $holds->release( $active['id'], 1, 12, 'artist passed' );
		$this->assertSame( 'released', $released['status'] );

		$promoted = $holds->get( $backup['id'] );
		$this->assertSame( 'active', $promoted['status'] );
		$this->assertSame( 2, $promoted['version'] );
		$this->assertSame( '2030-01-01 04:10:00', $promoted['expires_at'], 'Promotion restarts the hold at its own 240-minute length.' );
		$this->assertSame( '2030-01-01 00:10:00', $promoted['promoted_at'] );
		$this->assertSame( 'backup', $holds->get( $backup2['id'] )['status'] );
		$this->assertSame( 2, $holds->list( array( 'venue_term_id' => 55, 'status' => 'backup' ), 12 )[0]['queue_position'], 'The third hold moves up to second.' );

		$events = $this->activities( (int) $second['id'], 'hold_promoted' );
		$this->assertCount( 1, $events );
		$this->assertSame( $active['id'], $this->activity_data( $events[0] )['previous_hold_id'] );
		$this->assertSame( 'first_hold_released', $this->activity_data( $events[0] )['cause'] );
		$this->assertSame( array( $backup['id'], 0 ), end( $GLOBALS['ec_artist_test']['scheduled'] )['args'] );
		$this->assertSame( strtotime( '2030-01-01 04:10:00 UTC' ), end( $GLOBALS['ec_artist_test']['scheduled'] )['timestamp'] );

		$this->assertSame( 'booking_hold_not_active', $holds->release( $active['id'], 1, 12, 'again' )->get_error_code() );
		$this->assertSame( 'released', $holds->expire( $active['id'] )['status'] );
		$this->assertCount( 1, $this->activities( (int) $second['id'], 'hold_promoted' ), 'Replays never promote twice.' );
		$this->assertCount( 0, $this->activities( (int) $third['id'], 'hold_promoted' ) );
	}

	public function test_expiry_promotes_once_and_reconcile_advances_queue_without_scheduler(): void {
		$holds = $this->holds();
		list( $first, $second, $third, $active, $backup, $backup2 ) = $this->queued_slot( $holds );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $active['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );

		BookingHoldRepository::expire_scheduled( $active['id'] );
		BookingHoldRepository::expire_scheduled( $active['id'] );
		$this->assertSame( 'expired', $holds->get( $active['id'] )['status'] );
		$this->assertSame( 'active', $holds->get( $backup['id'] )['status'] );
		$this->assertCount( 1, $this->activities( (int) $second['id'], 'hold_promoted' ) );
		$this->assertSame( 'first_hold_expired', $this->activity_data( $this->activities( (int) $second['id'], 'hold_promoted' )[0] )['cause'] );

		// The promoted hold now elapses too; listing the venue advances the queue without the scheduler.
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $backup['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$listed = $holds->list( array( 'venue_term_id' => 55 ), 12 );
		$statuses = array_column( $listed, 'status', 'id' );
		$this->assertSame( 'expired', $statuses[ $backup['id'] ] );
		$this->assertSame( 'active', $statuses[ $backup2['id'] ] );
		$this->assertCount( 1, $this->activities( (int) $third['id'], 'hold_promoted' ) );
	}

	public function test_elapsed_backup_expires_without_promoting_anyone(): void {
		$holds = $this->holds();
		list( $first, $second, $third, $active, $backup, $backup2 ) = $this->queued_slot( $holds );
		$GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $backup['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame( 'expired', $holds->expire( $backup['id'] )['status'] );
		$this->assertSame( 'active', $holds->get( $active['id'] )['status'] );
		$this->assertSame( 'backup', $holds->get( $backup2['id'] )['status'] );
		$this->assertSame( 2, $holds->list( array( 'venue_term_id' => 55, 'status' => 'backup' ), 12 )[0]['queue_position'] );
	}

	public function test_declining_or_withdrawing_first_booking_promotes_backup_in_same_transaction(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		list( $first, $second, $third, $active, $backup, $backup2 ) = $this->queued_slot( $holds );
		$lifecycle->transition( $first['id'], 'held', 2, 12 );

		$declined = $lifecycle->transition( $first['id'], 'declined', 3, 12 );
		$this->assertSame( 'declined', $declined['status'] );
		$this->assertSame( 'released', $holds->get( $active['id'] )['status'] );
		$this->assertSame( 'active', $holds->get( $backup['id'] )['status'] );
		$this->assertSame( 'booking_declined', $this->activity_data( $this->activities( (int) $second['id'], 'hold_promoted' )[0] )['cause'] );

		// A negotiating booking that owns the first hold also frees it when withdrawn by the venue.
		$withdrawn = $lifecycle->transition( $second['id'], 'withdrawn', 2, 12 );
		$this->assertSame( 'withdrawn', $withdrawn['status'] );
		$this->assertSame( 'released', $holds->get( $backup['id'] )['status'] );
		$this->assertSame( 'active', $holds->get( $backup2['id'] )['status'] );
		$this->assertCount( 1, $this->activities( (int) $third['id'], 'hold_promoted' ) );

		// Declining a booking whose backup is queued closes the backup instead of promoting it.
		$fourth = $this->booking();
		$queued = $holds->create( $fourth['id'], 1, 12, null, true )['hold'];
		$this->assertSame( 'backup', $queued['status'] );
		$this->assertSame( 'declined', $lifecycle->transition( $fourth['id'], 'declined', 2, 12 )['status'] );
		$this->assertSame( 'released', $holds->get( $queued['id'] )['status'] );
		$this->assertSame( 'active', $holds->get( $backup2['id'] )['status'] );
	}

	public function test_failed_promotion_rolls_back_the_release_and_emits_nothing(): void {
		$holds = $this->holds();
		list( $first, $second, $third, $active, $backup ) = $this->queued_slot( $holds );
		$GLOBALS['ec_artist_test']['scheduled'] = array();
		$GLOBALS['wpdb']->fail_clock_reads      = true;
		$this->assertSame( 'booking_hold_clock_read_failed', $holds->release( $active['id'], 1, 12, 'artist passed' )->get_error_code() );
		$GLOBALS['wpdb']->fail_clock_reads = false;
		$this->assertSame( 'active', $holds->get( $active['id'] )['status'], 'Release and promotion commit or roll back together.' );
		$this->assertSame( 'backup', $holds->get( $backup['id'] )['status'] );
		$this->assertSame( array(), $GLOBALS['ec_artist_test']['scheduled'] );
		$this->assertCount( 0, $this->activities( (int) $second['id'], 'hold_promoted' ) );
	}

	public function test_artist_withdrawal_promotes_backup_inside_withdrawal_lock(): void {
		$holds     = $this->holds();
		$keys      = array(
			'inquiry_idempotency_key' => 'inquiry-' . wp_generate_uuid4(),
			'inquiry_request_hash'    => hash( 'sha256', 'withdrawal' ),
		);
		$first     = $this->booking( '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'main-room', $keys );
		$second    = $this->booking();
		$active    = $holds->create( $first['id'], 1, 12 )['hold'];
		$backup    = $holds->create( $second['id'], 1, 12, null, true )['hold'];
		$current   = ( new BookingRepository() )->get( $first['id'] );
		$service   = new \ExtraChillEvents\Core\ArtistBookingInquiryService( null, null, null, $holds );
		$result    = $service->withdraw( $current['public_id'], 55, \ExtraChillEvents\Core\ArtistBookingInquiryService::capability_for( $current ), 0, $current['version'], 'withdraw-backup' );
		$this->assertSame( 'withdrawn', $result['status'] );
		$this->assertSame( 'released', $holds->get( $active['id'] )['status'] );
		$this->assertSame( 'active', $holds->get( $backup['id'] )['status'] );
		$this->assertSame( 'booking_withdrawn', $this->activity_data( $this->activities( (int) $second['id'], 'hold_promoted' )[0] )['cause'] );
		$acquired = array_values( array_filter( $GLOBALS['wpdb']->lock_names, static fn( array $lock ): bool => 'get' === $lock[0] ) );
		$this->assertContains( BookingHoldRepository::venue_space_lock_name( 55, 'main-room' ), array_column( $acquired, 1 ), 'Promotion runs under the venue-space lock.' );

		$service->withdraw( $current['public_id'], 55, \ExtraChillEvents\Core\ArtistBookingInquiryService::capability_for( $current ), 0, $current['version'], 'withdraw-backup' );
		$this->assertCount( 1, $this->activities( (int) $second['id'], 'hold_promoted' ), 'An idempotent withdrawal replay never promotes twice.' );
	}

	public function test_confirmation_closes_remaining_backups_and_records_them_for_date_filled(): void {
		$holds     = $this->holds();
		$lifecycle = new BookingLifecycle( null, null, null, null, $holds );
		list( $first, $second, $third, $active, $backup, $backup2 ) = $this->queued_slot( $holds );
		$lifecycle->transition( $first['id'], 'held', 2, 12 );
		$confirmed = $lifecycle->transition( $first['id'], 'confirmed', 3, 12 );
		$this->assertSame( 'confirmed', $confirmed['status'] );
		foreach ( array( $backup, $backup2 ) as $closed ) {
			$row = $GLOBALS['wpdb']->rows[ BookingSchema::holds_table() ][ $closed['id'] ];
			$this->assertSame( 'released', $row['status'] );
			$this->assertSame( 'date_filled', $row['release_reason'] );
		}
		$deal = $this->activities( (int) $first['id'], 'deal_confirmed' );
		$this->assertSame(
			array(
				array(
					'hold_id'    => $backup['id'],
					'booking_id' => (int) $second['id'],
				),
				array(
					'hold_id'    => $backup2['id'],
					'booking_id' => (int) $third['id'],
				),
			),
			$this->activity_data( $deal[0] )['closed_backups']
		);
		$this->assertCount( 0, $this->activities( (int) $second['id'], 'hold_promoted' ) );
		$this->assertSame( 'booking_time_conflict', $holds->create( $this->booking()['id'], 1, 12, null, true )->get_error_code(), 'A confirmed date accepts no new backups.' );
	}

	public function test_hold_duration_is_honored_and_validated(): void {
		$GLOBALS['wpdb']->database_now = '2030-01-01 00:00:00';
		$holds  = $this->holds();
		$custom = $holds->create( $this->booking()['id'], 1, 12, 120 );
		$this->assertSame( '2030-01-01 02:00:00', $custom['hold']['expires_at'] );
		$this->assertSame( 120, $custom['hold']['duration_minutes'] );
		$this->assertSame( strtotime( '2030-01-01 02:00:00 UTC' ), $GLOBALS['ec_artist_test']['scheduled'][0]['timestamp'] );

		$default = $holds->create( $this->booking( '2030-08-02 20:00:00', '2030-08-02 23:00:00' )['id'], 1, 12 );
		$this->assertSame( '2030-01-01 00:30:00', $default['hold']['expires_at'], 'The venue hold_ttl_minutes stays the default.' );

		$max = $holds->create( $this->booking( '2030-08-03 20:00:00', '2030-08-03 23:00:00' )['id'], 1, 12, VenueBookingConfig::HOLD_TTL_MAX_MINUTES );
		$this->assertSame( '2030-01-15 00:00:00', $max['hold']['expires_at'] );

		$invalid = $this->booking( '2030-08-04 20:00:00', '2030-08-04 23:00:00' );
		foreach ( array( 4, 0, -5, VenueBookingConfig::HOLD_TTL_MAX_MINUTES + 1 ) as $minutes ) {
			$result = $holds->create( $invalid['id'], 1, 12, $minutes );
			$this->assertSame( 'booking_hold_duration_invalid', $result->get_error_code(), (string) $minutes );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}
		$this->assertSame( 1, ( new BookingRepository() )->get( $invalid['id'] )['version'], 'Invalid durations fail before any write.' );

		$abilities = new VenueBookingHoldAbilities( $holds, new BookingRepository(), new BookingTestAuthorization() );
		$abilities->register();
		$schema = $GLOBALS['ec_artist_test']['abilities']['extrachill/create-booking-hold']['input_schema']['properties'];
		$this->assertSame( BookingHoldRepository::MIN_DURATION_MINUTES, $schema['duration_minutes']['minimum'] );
		$this->assertSame( VenueBookingConfig::HOLD_TTL_MAX_MINUTES, $schema['duration_minutes']['maximum'] );
		$this->assertSame( 'boolean', $schema['allow_backup']['type'] );
	}

	public function test_extend_reschedules_expiry_and_rejects_stale_expired_or_capped_holds(): void {
		$GLOBALS['wpdb']->database_now = '2030-01-01 00:00:00';
		$holds   = $this->holds();
		list( $first, $second, $third, $active, $backup ) = $this->queued_slot( $holds );
		$GLOBALS['ec_artist_test']['scheduled'] = array();

		$extended = $holds->extend( $active['id'], 1, 90, 12 );
		$this->assertSame( '2030-01-01 02:00:00', $extended['expires_at'], 'Extension pushes back the current expiry.' );
		$this->assertSame( 2, $extended['version'] );
		$this->assertSame( array( BookingHoldRepository::EXPIRY_HOOK, array( $active['id'], 0 ), BookingHoldRepository::SCHEDULER_GROUP ), array_values( end( $GLOBALS['ec_artist_test']['unscheduled'] ) ) );
		$this->assertSame( array( $active['id'], 0 ), $GLOBALS['ec_artist_test']['scheduled'][0]['args'] );
		$this->assertSame( strtotime( '2030-01-01 02:00:00 UTC' ), $GLOBALS['ec_artist_test']['scheduled'][0]['timestamp'] );
		$this->assertSame( 90, $this->activity_data( $this->activities( (int) $first['id'], 'hold_extended' )[0] )['minutes'] );

		$stale = $holds->extend( $active['id'], 1, 30, 12 );
		$this->assertSame( 'booking_hold_version_conflict', $stale->get_error_code() );
		$this->assertSame( 2, $stale->get_error_data()['current_version'] );

		$backup_extended = $holds->extend( $backup['id'], 1, 60, 12 );
		$this->assertSame( 'backup', $backup_extended['status'] );
		$this->assertSame( '2030-01-01 05:00:00', $backup_extended['expires_at'] );
		$this->assertSame( 2, $backup_extended['queue_position'] );

		$capped = $holds->extend( $active['id'], 2, VenueBookingConfig::HOLD_TTL_MAX_MINUTES, 12 );
		$this->assertSame( 'booking_hold_extension_exceeds_cap', $capped->get_error_code() );
		$this->assertSame( VenueBookingConfig::HOLD_TTL_MAX_MINUTES - 120, $capped->get_error_data()['max_extension_minutes'] );
		$this->assertSame( 'booking_hold_extension_invalid', $holds->extend( $active['id'], 2, 4, 12 )->get_error_code() );

		$GLOBALS['wpdb']->database_now = '2030-01-01 02:00:00';
		$this->assertSame( 'booking_hold_not_extendable', $holds->extend( $active['id'], 2, 30, 12 )->get_error_code(), 'An elapsed hold cannot be revived.' );
		$this->assertSame( 'expired', $holds->get( $active['id'] )['status'] );
		$this->assertSame( 'active', $holds->get( $backup['id'] )['status'], 'Reconciling the elapsed first hold promotes the backup.' );
		$this->assertSame( 'booking_hold_not_extendable', $holds->extend( $active['id'], 3, 30, 12 )->get_error_code() );
	}

	public function test_extend_ability_is_registered_with_hold_access_and_bounds(): void {
		$abilities = new VenueBookingHoldAbilities( $this->holds(), new BookingRepository(), new BookingTestAuthorization() );
		$abilities->register();
		$definition = $GLOBALS['ec_artist_test']['abilities']['extrachill/extend-booking-hold'];
		$this->assertSame( array( 'hold_id', 'expected_version', 'minutes' ), $definition['input_schema']['required'] );
		$this->assertSame( VenueBookingConfig::HOLD_TTL_MAX_MINUTES, $definition['input_schema']['properties']['minutes']['maximum'] );
		$this->assertSame( array( $abilities, 'can_access_hold' ), $definition['permission_callback'] );
		$this->assertFalse( $definition['meta']['annotations']['readonly'] );
		$this->assertContains( 'queue_position', array_keys( $definition['output_schema']['properties'] ) );
	}
}

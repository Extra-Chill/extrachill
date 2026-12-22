<?php
/**
 * Canonical publication/booking serialization tests.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\BookingEventConversionService;
use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\CanonicalEventPublicationGuard;
use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Abilities\VenueBookingEventAbilities;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';

final class CanonicalEventPublicationGuardTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const DENIED         = 'extrachill_events_canonical_event_publication_denied';
	private const RELEASE_FAILED = 'extrachill_events_canonical_event_booking_lock_release_failed';

	/** @var int Venue whose bookings the guard checks. */
	private int $venue_id;

	/** @var int Second venue in the same timezone. */
	private int $other_venue_id;

	/** @var array[] Venue lock statements sent to MySQL, as `array( 'get'|'release', name )`. */
	private array $locks = array();

	/** @var array[] Arguments of each audit action, by hook. */
	private array $audits = array();

	/** @var bool Send MySQL a broken release statement. */
	private bool $break_release = false;

	public static function wpSetUpBeforeClass(): void {
		self::install_booking_tables();
	}

	public static function wpTearDownAfterClass(): void {
		self::drop_booking_tables();
	}

	public function set_up(): void {
		$this->enter_events_site();
		$this->venue_id       = $this->create_term( 'venue', 'The Room' );
		$this->other_venue_id = $this->create_term( 'venue', 'Other Room' );
		update_term_meta( $this->venue_id, '_venue_timezone', 'America/New_York' );
		update_term_meta( $this->other_venue_id, '_venue_timezone', 'America/New_York' );
		update_term_meta(
			$this->venue_id,
			VenueBookingConfig::META_KEY,
			array(
				'enabled' => true,
				'spaces'  => array(
					array(
						'key'  => 'patio',
						'name' => 'Patio',
					),
					array(
						'key'        => 'main-room',
						'name'       => 'Main Room',
						'is_default' => true,
					),
				),
			)
		);

		$this->locks         = array();
		$this->audits        = array();
		$this->break_release = false;
		add_filter( 'query', array( $this, 'observe_lock' ) );
		foreach ( array( self::DENIED, self::RELEASE_FAILED, 'datamachine_log' ) as $hook ) {
			add_action(
				$hook,
				function ( ...$args ) use ( $hook ): void {
					$this->audits[ $hook ][] = $args;
				},
				10,
				3
			);
		}
	}

	/**
	 * Record venue lock statements on their way to MySQL.
	 *
	 * @param string $query SQL about to run.
	 */
	public function observe_lock( $query ) {
		if ( preg_match( "/(GET|RELEASE)_LOCK\('(ecbv:[^']+)'/", $query, $match ) ) {
			$this->locks[] = array( strtolower( $match[1] ), $match[2] );
			if ( 'RELEASE' === $match[1] && $this->break_release ) {
				return 'SELECT ec_missing_release_function()';
			}
		}
		return $query;
	}

	public function test_no_provider_means_no_conflicts(): void {
		remove_all_filters( 'extrachill_events_venue_interval_conflicts' );
		$this->seed_hold( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' );
		$guard = new CanonicalEventPublicationGuard();
		$this->assertTrue( $guard->acquire_for_publication( $this->venue_id, '2030-08-01 21:00:00', '2030-08-01 22:00:00' ) );
		$guard->release();
	}

	public function test_provider_conflict_blocks_publication_while_locked(): void {
		remove_all_filters( 'extrachill_events_venue_interval_conflicts' );
		$conflict = array(
			'conflict_type' => 'external',
			'id'            => 123,
		);
		add_filter(
			'extrachill_events_venue_interval_conflicts',
			function ( $conflicts, $venue_id, $start_at, $end_at, $context ) use ( $conflict ) {
				$this->assertSame( $this->venue_id, $venue_id );
				$this->assertSame( '2030-08-01 21:00:00', $start_at );
				$this->assertSame( '2030-08-01 22:00:00', $end_at );
				$this->assertSame( 901, $context['post_id'] );
				$this->assertSame( 0, $this->release_count() );
				$this->assertSame( 'get', $this->locks[0][0] );
				$conflicts[] = $conflict;
				return $conflicts;
			},
			10,
			5
		);
		$result = ( new CanonicalEventPublicationGuard() )->acquire_for_publication( $this->venue_id, '2030-08-01 21:00:00', '2030-08-01 22:00:00', 901 );
		$this->assertSame( 'canonical_event_booking_conflict', $result->get_error_code() );
		$this->assertSame( $conflict, $result->get_error_data()['conflict'] );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_acquires_and_releases_one_stable_venue_lock(): void {
		$guard = new CanonicalEventPublicationGuard();

		$this->assertTrue( $guard->acquire_for_publication( $this->venue_id, '2030-08-01 20:00:00', '2030-08-01 23:00:00' ) );
		$guard->release();

		$venue = BookingHoldRepository::venue_lock_name( $this->venue_id );
		$this->assertSame( 'ecbv:' . sha1( BookingSchema::holds_table() . ':' . $this->venue_id ), $venue );
		$this->assertSame(
			array(
				array( 'get', $venue ),
				array( 'release', $venue ),
			),
			$this->locks
		);
	}

	public function test_active_hold_conflict_releases_immediately(): void {
		$this->seed_hold( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' );
		$guard  = new CanonicalEventPublicationGuard();
		$result = $guard->acquire_for_publication( $this->venue_id, '2030-08-01 21:00:00', '2030-08-02 00:00:00' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'canonical_event_booking_conflict', $result->get_error_code() );
		$this->assertSame( 'hold', $result->get_error_data()['conflict']['conflict_type'] );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_confirmed_booking_conflict_is_venue_wide(): void {
		$this->seed_booking( 'patio', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed' );
		$result = ( new CanonicalEventPublicationGuard() )->acquire_for_publication( $this->venue_id, '2030-08-01 20:30:00', '2030-08-01 21:30:00' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'confirmed_booking', $result->get_error_data()['conflict']['conflict_type'] );
		$this->assertSame( 'venue_wide', $result->get_error_data()['canonical_event_space_policy'] );
	}

	public function test_disabled_empty_booking_config_does_not_skip_durable_conflicts(): void {
		update_term_meta(
			$this->venue_id,
			VenueBookingConfig::META_KEY,
			array(
				'enabled' => false,
				'spaces'  => array(),
			)
		);
		$this->seed_booking( 'retired-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed' );

		$result = ( new CanonicalEventPublicationGuard() )->acquire_for_publication( $this->venue_id, '2030-08-01 20:30:00', '2030-08-01 21:30:00' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'canonical_event_booking_conflict', $result->get_error_code() );
	}

	public function test_non_overlapping_publication_retains_locks_until_completion(): void {
		$this->seed_hold( 'main-room', '2030-08-02 20:00:00', '2030-08-02 23:00:00' );
		$guard = new CanonicalEventPublicationGuard();

		$this->assertTrue( $guard->acquire_for_publication( $this->venue_id, '2030-08-01 20:00:00', '2030-08-01 23:00:00' ) );
		$this->assertSame( 0, $this->release_count() );
		$guard->release();
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_dme_conflict_denies_before_write_and_is_audited(): void {
		$this->seed_hold( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' );
		$guard = new CanonicalEventPublicationGuard();

		$this->assertInstanceOf( WP_Error::class, $this->preflight_dme( $guard, $this->dme_input() ) );
		$this->assertArrayHasKey( self::DENIED, $this->audits );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_dme_missing_end_uses_conservative_three_hour_window(): void {
		$this->seed_hold( 'main-room', '2030-08-01 22:00:00', '2030-08-01 23:00:00' );
		$input = $this->dme_input();
		unset( $input['event']['endTime'] );

		$this->assertInstanceOf( WP_Error::class, $this->preflight_dme( new CanonicalEventPublicationGuard(), $input ) );
	}

	public function test_dme_locks_remain_until_taxonomy_completion(): void {
		$guard = new CanonicalEventPublicationGuard();

		$context = $this->dme_context( $this->dme_input() );
		$this->assertTrue( $guard->preflight_dme_persistence( true, $context ) );
		$this->assertSame( 0, $this->release_count() );
		$guard->bind_dme_post_id( 901 );
		$guard->complete_dme_persistence( $context, 901, true );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_second_dme_preflight_rejects_without_releasing_outer_context(): void {
		$guard   = new CanonicalEventPublicationGuard();
		$context = $this->dme_context( $this->dme_input() );
		$this->assertTrue( $guard->preflight_dme_persistence( true, $context ) );

		$nested                  = $context;
		$nested['invocation_id'] = 'nested-invocation';
		$this->assertInstanceOf( WP_Error::class, $guard->preflight_dme_persistence( true, $nested ) );
		$this->assertSame( 0, $this->release_count() );
		$this->assertSame( 'canonical_event_publication_reentrant', $this->audits[ self::DENIED ][0][1]->get_error_code() );
		$guard->complete_dme_persistence( $nested, 0, new WP_Error( 'nested_denied' ) );
		$this->assertSame( 0, $this->release_count(), 'Nested completion must not release the outer invocation.' );
		$guard->complete_dme_persistence( $context, 0, new WP_Error( 'outer_complete' ) );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_sourceless_new_dme_write_consumes_only_first_zero_id_boundary(): void {
		$guard   = new CanonicalEventPublicationGuard();
		$context = $this->dme_context( $this->dme_input() );
		$this->assertTrue( $guard->preflight_dme_persistence( true, $context ) );
		$postarr = array(
			'post_type'   => 'data_machine_events',
			'post_status' => 'publish',
		);

		$this->assertFalse( $guard->preflight_direct_post_insert( false, $postarr ) );
		$this->assertTrue( $guard->preflight_direct_post_insert( false, $postarr ) );
		$this->assertSame( 0, $this->release_count() );
		$guard->complete_dme_persistence( $context, 901, true );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_direct_insert_parses_unslashed_content(): void {
		// wp_insert_post_empty_content receives slashed input. Block JSON with an
		// escaped quote must be read after unslashing, or a valid event is
		// refused as an invalid datetime (data-machine-events#870).
		$content = '<!-- wp:data-machine-events/event-details {"startDate":"2030-08-01","startTime":"16:00","endTime":"19:00","performer":"Christone \\"Kingfish\\" Ingram"} /-->';
		$guard   = new CanonicalEventPublicationGuard();
		$postarr = array(
			'post_type'    => 'data_machine_events',
			'post_status'  => 'publish',
			'post_content' => addslashes( $content ),
			'tax_input'    => array( 'venue' => array( $this->venue_id ) ),
		);

		$this->assertFalse( $guard->preflight_direct_post_insert( false, $postarr ) );
		$guard->release();
	}

	public function test_dme_fence_and_completion_require_bound_post_identity(): void {
		$guard   = new CanonicalEventPublicationGuard();
		$context = $this->dme_context( $this->dme_input() );
		$this->assertTrue( $guard->preflight_dme_persistence( true, $context ) );
		$guard->bind_dme_post_id( 901 );
		$postarr = array(
			'ID'           => 902,
			'post_type'    => 'data_machine_events',
			'post_status'  => 'publish',
			'post_title'   => 'Wrong Event',
			'post_content' => '',
			'post_excerpt' => '',
		);

		$this->assertTrue( $guard->preflight_direct_post_insert( false, $postarr ) );
		$this->assertSame( 0, $this->release_count() );
		$this->assertTrue( $guard->preflight_direct_post_insert( false, array_merge( $postarr, array( 'ID' => 901 ) ) ), 'A poisoned identity must fail closed.' );
		$guard->complete_dme_persistence( $context, 0, new WP_Error( 'identity_mismatch' ) );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_dme_guard_does_not_widen_existing_authorization(): void {
		$guard = new CanonicalEventPublicationGuard();

		$this->assertFalse( $guard->preflight_dme_persistence( false, $this->dme_context( $this->dme_input() ) ) );
		$this->assertSame( array(), $this->locks );
	}

	public function test_spoofed_booking_conversion_source_does_not_exempt_confirmed_booking(): void {
		$this->seed_booking( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed', array( 'public_id' => 'booking-source' ) );
		$input              = $this->dme_input();
		$input['source']    = BookingEventConversionService::SOURCE;
		$input['source_id'] = 'booking-source';
		$guard              = new CanonicalEventPublicationGuard();

		$this->assertInstanceOf( WP_Error::class, $this->preflight_dme( $guard, $input ) );
		$this->assertSame( 'canonical_event_booking_conflict', $this->audits[ self::DENIED ][0][1]->get_error_code() );
	}

	public function test_same_date_end_time_before_start_rolls_forward_one_day(): void {
		// #901: endDate equal to startDate with an endTime at or before startTime
		// is an implicit overnight event (scrapers never bump endDate past
		// midnight). The guard must roll it forward exactly like the no-endDate
		// branch, matching data-machine-events' own overnight rollover.
		$window = $this->publication_window_for(
			array(
				'startDate' => '2030-08-01',
				'startTime' => '22:00',
				'endDate'   => '2030-08-01',
				'endTime'   => '02:00',
			)
		);

		$this->assertIsArray( $window );
		$this->assertSame( '2030-08-02 02:00:00', $window['start_at'] );
		$this->assertSame( '2030-08-02 06:00:00', $window['end_at'] );
	}

	public function test_identical_start_and_end_wall_time_falls_back_to_default_duration(): void {
		// #901: endDate === startDate and endTime === startTime carries no real
		// end at all (a start-time-only scrape that duplicated the start into the
		// end field). Treat it exactly like the missing-end case.
		$window = $this->publication_window_for(
			array(
				'startDate' => '2030-08-01',
				'startTime' => '22:00',
				'endDate'   => '2030-08-01',
				'endTime'   => '22:00',
			)
		);

		$this->assertIsArray( $window );
		$this->assertSame( '2030-08-02 02:00:00', $window['start_at'] );
		$this->assertSame( '2030-08-02 05:00:00', $window['end_at'] );
	}

	public function test_same_date_normal_range_is_unaffected(): void {
		// A genuine same-day range (end strictly after start on the same date)
		// must keep working exactly as before the #901 fix.
		$window = $this->publication_window_for(
			array(
				'startDate' => '2030-08-01',
				'startTime' => '16:00',
				'endDate'   => '2030-08-01',
				'endTime'   => '19:00',
			)
		);

		$this->assertIsArray( $window );
		$this->assertSame( '2030-08-01 20:00:00', $window['start_at'] );
		$this->assertSame( '2030-08-01 23:00:00', $window['end_at'] );
	}

	public function test_genuinely_inverted_multi_day_range_is_still_denied(): void {
		// An endDate strictly before startDate is not an overnight event, it is
		// bad data. The #901 rollover only applies when endDate === startDate;
		// this must keep being denied.
		$result = $this->publication_window_for(
			array(
				'startDate' => '2030-08-02',
				'startTime' => '22:00',
				'endDate'   => '2030-08-01',
				'endTime'   => '02:00',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'canonical_event_datetime_invalid', $result->get_error_code() );
	}

	public function test_same_date_overnight_rollover_across_dst_fallback_expands_all_candidates(): void {
		// DST sanity check: America/New_York falls back at 2030-11-03 02:00 local,
		// so 01:30 is a repeated wall time with two valid UTC instants. The #901
		// rollover must still land on a positive-duration window and must still
		// enumerate both repeated-time candidates, exactly like the existing
		// DST fallback coverage for the no-endDate branch.
		$window = $this->publication_window_for(
			array(
				'startDate' => '2030-11-02',
				'startTime' => '23:00',
				'endDate'   => '2030-11-02',
				'endTime'   => '01:30',
			)
		);

		$this->assertIsArray( $window );
		$this->assertSame( '2030-11-03 03:00:00', $window['start_at'] );
		$this->assertSame( '2030-11-03 06:30:00', $window['end_at'] );
		$this->assertCount( 2, $window['_candidate_intervals'] );
	}

	public function test_dst_fallback_window_covers_both_repeated_wall_time_occurrences(): void {
		$this->seed_hold( 'main-room', '2030-11-03 06:10:00', '2030-11-03 06:20:00' );
		$input                       = $this->dme_input();
		$input['event']['startDate'] = '2030-11-03';
		$input['event']['startTime'] = '01:30';
		$input['event']['endTime']   = '01:45';

		$this->assertInstanceOf( WP_Error::class, $this->preflight_dme( new CanonicalEventPublicationGuard(), $input ) );
	}

	public function test_dst_spring_forward_gap_is_rejected(): void {
		$input                       = $this->dme_input();
		$input['event']['startDate'] = '2030-03-10';
		$input['event']['startTime'] = '02:30';
		$input['event']['endTime']   = '03:30';

		$this->assertInstanceOf( WP_Error::class, $this->preflight_dme( new CanonicalEventPublicationGuard(), $input ) );
		$this->assertSame( array(), $this->locks );
	}

	public function test_missing_timezone_transitions_fail_closed_with_structured_diagnostic(): void {
		update_term_meta( $this->venue_id, '_venue_timezone', '+00:00' );

		$result = $this->preflight_dme( new CanonicalEventPublicationGuard(), $this->dme_input() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'canonical_event_venue_timezone_transitions_unavailable', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( '+00:00', $result->get_error_data()['timezone'] );
		$this->assertSame( array(), $this->locks );
		$logs = $this->audits['datamachine_log'];
		$this->assertSame( 'warning', $logs[0][0] );
		$this->assertSame( 'canonical_event_venue_timezone_transitions_unavailable', $logs[0][2]['error_code'] );
		$this->assertSame( '+00:00', $logs[0][2]['error_data']['timezone'] );
	}

	public function test_release_failure_is_audited_while_every_lock_is_attempted(): void {
		global $wpdb;
		$guard = new CanonicalEventPublicationGuard();
		$this->assertTrue( $guard->acquire_for_publication( $this->venue_id, '2030-08-01 20:00:00', '2030-08-01 23:00:00' ) );
		$venue               = BookingHoldRepository::venue_lock_name( $this->venue_id );
		$this->break_release = true;
		$suppressed          = $wpdb->suppress_errors();

		$guard->release();

		$wpdb->suppress_errors( $suppressed );
		$this->break_release = false;
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $venue ) ), 'The failed release should leave the lock held.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the lock this test stranded.
		$this->assertSame( array( 'get', 'release', 'release' ), array_column( $this->locks, 0 ) );
		$this->assertCount( 1, $this->audits[ self::RELEASE_FAILED ] );
		$audit = $this->audits[ self::RELEASE_FAILED ][0];
		$this->assertSame( $venue, $audit[0] );
		$this->assertStringContainsString( 'ec_missing_release_function', $audit[1] );
		$logs = $this->audits['datamachine_log'];
		$this->assertSame( 'error', $logs[0][0] );
		$this->assertSame( array( 'lock_name', 'database_error' ), array_keys( $logs[0][2] ) );
	}

	public function test_rest_conflict_returns_error_before_persistence(): void {
		$this->seed_booking( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed' );
		$before = $this->event_ids();

		$response = $this->save_through_rest(
			0,
			array(
				'title'   => 'Rest Event',
				'status'  => 'publish',
				'content' => $this->event_content(),
				'venue'   => array( $this->venue_id ),
			)
		);

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'canonical_event_booking_conflict', $response->get_data()['code'] );
		$this->assertSame( $before, $this->event_ids() );
	}

	public function test_rest_venue_only_update_of_published_event_is_preflighted(): void {
		$event_id = $this->published_event( $this->other_venue_id );
		$this->seed_booking( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed' );

		$response = $this->save_through_rest( $event_id, array( 'venue' => array( $this->venue_id ) ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'canonical_event_booking_conflict', $response->get_data()['code'] );
		$this->assertSame( array( $this->other_venue_id ), $this->venues_of( $event_id ) );
	}

	public function test_rest_retained_venue_read_failure_fails_closed(): void {
		$event_id = $this->published_event( $this->venue_id );
		add_filter( 'wp_get_object_terms', static fn() => new WP_Error( 'venue_terms_read_failed', 'simulated venue taxonomy read failure' ) );

		$result = ( new CanonicalEventPublicationGuard() )->preflight_rest_insert( (object) array( 'ID' => $event_id ), $this->rest_request( array() ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'canonical_event_venue_read_failed', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( 'venue_terms_read_failed', $result->get_error_data()['cause'] );
		$this->assertSame( 'simulated venue taxonomy read failure', $result->get_error_data()['database_error'] );
		$this->assertSame( array(), $this->locks );
	}

	public function test_rest_locks_remain_until_after_insert(): void {
		$during = array();
		add_action(
			'rest_after_insert_data_machine_events',
			function ( $post ) use ( &$during ): void {
				$during = array( $this->venues_of( $post->ID ), array_column( $this->locks, 0 ) );
			},
			9
		);

		$response = $this->save_through_rest(
			0,
			array(
				'title'   => 'Rest Event',
				'status'  => 'publish',
				'content' => $this->event_content(),
				'venue'   => array( $this->venue_id ),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( array( $this->venue_id ), array( 'get' ) ), $during, 'The lock should outlive the venue assignment.' );
		$this->assertSame( array( 'get', 'release' ), array_column( $this->locks, 0 ) );
	}

	public function test_rest_callback_error_fallback_releases_exactly_once(): void {
		$guard   = new CanonicalEventPublicationGuard();
		$post    = (object) array(
			'ID'           => 0,
			'post_status'  => 'publish',
			'post_content' => $this->event_content(),
		);
		$request = $this->rest_request( array( 'venue' => array( $this->venue_id ) ) );
		$this->assertSame( $post, $guard->preflight_rest_insert( $post, $request ) );

		$error = new WP_Error( 'rest_persistence_failed', 'REST callback failed.' );
		$this->assertSame( $error, $guard->complete_rest_request( $error, null, $request ) );
		$this->assertSame( 1, $this->release_count() );
		$guard->complete_rest_insert( (object) array( 'ID' => 901 ), $request );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_nested_rest_request_cannot_release_owning_request_lock(): void {
		$guard  = new CanonicalEventPublicationGuard();
		$post   = (object) array(
			'ID'           => 0,
			'post_status'  => 'publish',
			'post_content' => $this->event_content(),
		);
		$owner  = $this->rest_request( array( 'venue' => array( $this->venue_id ) ) );
		$nested = $this->rest_request( array() );
		$this->assertSame( $post, $guard->preflight_rest_insert( $post, $owner ) );

		$response = new WP_Error( 'nested_complete', 'Nested request completed.' );
		$this->assertSame( $response, $guard->complete_rest_request( $response, null, $nested ) );
		$this->assertSame( 0, $this->release_count() );
		$guard->complete_rest_insert( (object) array( 'ID' => 901 ), $nested );
		$this->assertSame( 0, $this->release_count() );
		$guard->complete_rest_insert( (object) array( 'ID' => 901 ), $owner );
		$this->assertSame( 1, $this->release_count() );
	}

	public function test_rest_update_excludes_the_events_own_confirmed_booking(): void {
		$event_id = $this->published_event( $this->venue_id );
		$this->seed_booking( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed', array( 'event_id' => $event_id ) );

		$response = $this->save_through_rest(
			$event_id,
			array(
				'title'   => 'Renamed',
				'content' => $this->event_content(),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Renamed', get_post( $event_id )->post_title );
	}

	public function test_direct_tax_input_locks_remain_through_wp_after_insert_post(): void {
		$during = array();
		add_action(
			'wp_after_insert_post',
			function () use ( &$during ): void {
				$during = array_column( $this->locks, 0 );
			},
			9
		);

		$event_id = wp_insert_post( $this->direct_event(), true );

		$this->assertIsInt( $event_id );
		$this->assertSame( array( 'get' ), $during );
		$this->assertSame( array( 'get', 'release' ), array_column( $this->locks, 0 ) );
	}

	public function test_direct_source_less_insert_ignores_nested_non_event_completion(): void {
		$during = array();
		add_action(
			'save_post_data_machine_events',
			function () use ( &$during ): void {
				$nested_id = wp_insert_post( array( 'post_title' => 'Nested' ), true );
				$this->assertIsInt( $nested_id );
				$during = array_column( $this->locks, 0 );
			}
		);

		$this->assertIsInt( wp_insert_post( $this->direct_event(), true ) );

		$this->assertSame( array( 'get' ), $during, 'The nested post must not release the event lock.' );
		$this->assertSame( array( 'get', 'release' ), array_column( $this->locks, 0 ) );
	}

	public function test_direct_tax_input_conflict_aborts_before_seeded_state_changes(): void {
		$event_id = $this->published_event( $this->other_venue_id );
		$this->seed_booking( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed' );
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$before = get_post( $event_id, ARRAY_A );

		$result = wp_update_post(
			array(
				'ID'         => $event_id,
				'post_title' => 'Changed',
				'tax_input'  => array( 'venue' => array( $this->venue_id ) ),
			),
			true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'canonical_event_booking_conflict', $this->audits[ self::DENIED ][0][1]->get_error_code() );
		clean_post_cache( $event_id );
		$this->assertSame( $before, get_post( $event_id, ARRAY_A ) );
		$this->assertSame( array( $this->other_venue_id ), $this->venues_of( $event_id ) );
	}

	public function test_only_exact_originating_hold_is_exempt(): void {
		$this->seed_hold( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' );
		$guard = new CanonicalEventPublicationGuard();
		$this->assertTrue( $guard->acquire_for_publication( $this->venue_id, '2030-08-01 20:00:00', '2030-08-01 23:00:00', 0, 10 ) );
		$guard->release();

		$second = $this->seed_hold( 'patio', '2030-08-01 21:00:00', '2030-08-01 22:30:00' );
		$result = ( new CanonicalEventPublicationGuard() )->acquire_for_publication( $this->venue_id, '2030-08-01 20:00:00', '2030-08-01 23:00:00', 0, 10 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $second, (int) $result->get_error_data()['conflict']['id'] );
	}

	public function test_event_linked_booking_requires_exact_venue_and_candidate_interval(): void {
		$this->seed_booking( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00', 'confirmed', array( 'event_id' => 901 ) );
		$guard = new CanonicalEventPublicationGuard();
		$this->assertTrue( $guard->acquire_for_publication( $this->venue_id, '2030-08-01 20:00:00', '2030-08-01 23:00:00', 901 ) );
		$guard->release();
		$this->assertInstanceOf( WP_Error::class, ( new CanonicalEventPublicationGuard() )->acquire_for_publication( $this->venue_id, '2030-08-01 20:30:00', '2030-08-01 23:30:00', 901 ) );
		$this->assertInstanceOf( WP_Error::class, ( new CanonicalEventPublicationGuard() )->acquire_for_publication( $this->other_venue_id, '2030-08-01 20:00:00', '2030-08-01 23:00:00', 901 ) );
	}

	public function test_fold_conversion_exemption_accepts_each_occurrence_but_not_altered_interval(): void {
		require_once EXTRACHILL_BOOKING_PLUGIN_DIR . 'inc/Abilities/VenueBookingEventAbilities.php'; // Booking loads it only once its tables exist at boot.
		$reflection  = new ReflectionClass( VenueBookingEventAbilities::class );
		$wrapper     = $reflection->newInstanceWithoutConstructor();
		$property    = $reflection->getProperty( 'active_conversion' );
		$publication = array(
			'venue_id'             => $this->venue_id,
			'start_at'             => '2030-11-03 05:30:00',
			'end_at'               => '2030-11-03 06:45:00',
			'_candidate_intervals' => array(
				array(
					'start_at' => '2030-11-03 05:30:00',
					'end_at'   => '2030-11-03 05:45:00',
				),
				array(
					'start_at' => '2030-11-03 06:30:00',
					'end_at'   => '2030-11-03 06:45:00',
				),
			),
		);
		$input       = array(
			'source'    => BookingEventConversionService::SOURCE,
			'source_id' => 'fold-booking',
		);
		foreach ( $publication['_candidate_intervals'] as $index => $interval ) {
			$property->setValue(
				$wrapper,
				array(
					'id'                   => 40 + $index,
					'public_id'            => 'fold-booking',
					'venue_term_id'        => $this->venue_id,
					'performance_start_at' => $interval['start_at'],
					'performance_end_at'   => $interval['end_at'],
				)
			);
			$this->assertSame( 40 + $index, $wrapper->excluded_booking_id_for_active_conversion( 0, $input, $publication ) );
		}
		$property->setValue(
			$wrapper,
			array(
				'id'                   => 42,
				'public_id'            => 'fold-booking',
				'venue_term_id'        => $this->venue_id,
				'performance_start_at' => '2030-11-03 05:30:00',
				'performance_end_at'   => '2030-11-03 06:00:00',
			)
		);
		$this->assertSame( 0, $wrapper->excluded_booking_id_for_active_conversion( 0, $input, $publication ) );
	}

	public function test_complete_event_update_uses_proposed_values_and_exact_invocation_owner(): void {
		$context = array(
			'invocation_id'      => 'owning-update',
			'post_id'            => 901,
			'post_status'        => 'publish',
			'event'              => array(
				'startDate' => '2030-08-01',
				'startTime' => '16:00',
				'endTime'   => '19:00',
			),
			'next_venue_id'      => $this->venue_id,
			'previous_venue_ids' => array( $this->other_venue_id ),
		);
		$guard   = new CanonicalEventPublicationGuard();

		$this->assertTrue( $guard->preflight_event_update_persistence( true, $context ) );
		$this->assertFalse(
			$guard->preflight_direct_post_insert(
				false,
				array(
					'ID'          => 901,
					'post_type'   => 'data_machine_events',
					'post_status' => 'publish',
				)
			)
		);
		$other = array_merge( $context, array( 'invocation_id' => 'nested-update' ) );
		$guard->complete_event_update_persistence( $other, array() );
		$this->assertSame( 0, $this->release_count() );
		$guard->complete_event_update_persistence( $context, array() );
		$this->assertSame( 1, $this->release_count() );

		$this->seed_hold( 'main-room', '2030-08-01 20:00:00', '2030-08-01 23:00:00' );
		$result = ( new CanonicalEventPublicationGuard() )->preflight_event_update_persistence( true, $context );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'canonical_event_booking_conflict', $result->get_error_code() );
	}

	/** Invoke the private publication_window() directly for datetime-only assertions. */
	private function publication_window_for( array $event ) {
		$guard  = new CanonicalEventPublicationGuard();
		$method = new ReflectionMethod( $guard, 'publication_window' );
		return $method->invoke( $guard, $this->venue_id, $event );
	}

	private function dme_input(): array {
		return array(
			'source'      => 'test-source',
			'source_id'   => 'test-event',
			'post_status' => 'publish',
			'event'       => array(
				'venue'     => 'The Room',
				'startDate' => '2030-08-01',
				'startTime' => '16:00',
				'endTime'   => '19:00',
			),
		);
	}

	private function dme_context( array $input ): array {
		return array(
			'invocation_id'    => 'outer-invocation',
			'venue_term_id'    => $this->venue_id,
			'event'            => $input['event'],
			'post_status'      => $input['post_status'] ?? 'publish',
			'existing_post_id' => 0,
			'source'           => $input['source'] ?? '',
			'source_id'        => $input['source_id'] ?? '',
			'source_identity'  => hash( 'sha256', ( $input['source'] ?? '' ) . "\0" . ( $input['source_id'] ?? '' ) ),
		);
	}

	private function preflight_dme( CanonicalEventPublicationGuard $guard, array $input ) {
		return $guard->preflight_dme_persistence( true, $this->dme_context( $input ) );
	}

	/** Store an active hold for booking 10. */
	private function seed_hold( string $space, string $start, string $end ): int {
		return $this->insert_row(
			BookingSchema::holds_table(),
			array(
				'booking_id'         => 10,
				'venue_term_id'      => $this->venue_id,
				'space_key'          => $space,
				'start_at'           => $start,
				'end_at'             => $end,
				'expires_at'         => '2035-01-01 00:00:00',
				'status'             => 'active',
				'created_by_user_id' => 1,
			)
		);
	}

	/** Store a booking with a performance interval. */
	private function seed_booking( string $space, string $start, string $end, string $status, array $fields = array() ): int {
		return $this->insert_row(
			BookingSchema::bookings_table(),
			array_merge(
				array(
					'public_id'            => wp_generate_uuid4(),
					'venue_term_id'        => $this->venue_id,
					'artist_name'          => 'Test Artist',
					'intake_payload'       => '{}',
					'space_key'            => $space,
					'performance_start_at' => $start,
					'performance_end_at'   => $end,
					'status'               => $status,
				),
				$fields
			)
		);
	}

	private function insert_row( string $table, array $row ): int {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->assertSame(
			1,
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
				$table,
				array_merge(
					$row,
					array(
						'created_at' => $now,
						'updated_at' => $now,
					)
				)
			),
			$wpdb->last_error
		);
		return (int) $wpdb->insert_id;
	}

	/** Event Details block for 16:00-19:00 in New York, 20:00-23:00 UTC. */
	private function event_content(): string {
		return '<!-- wp:data-machine-events/event-details {"startDate":"2030-08-01","startTime":"16:00","endTime":"19:00"} /-->';
	}

	/** Post fields for an event published at the venue with wp_insert_post(). */
	private function direct_event(): array {
		return array(
			'post_type'    => 'data_machine_events',
			'post_status'  => 'publish',
			'post_title'   => 'Direct Event',
			'post_content' => wp_slash( $this->event_content() ),
			'tax_input'    => array( 'venue' => array( $this->venue_id ) ),
		);
	}

	/** Publish an event at a venue, then forget the locks that took. */
	private function published_event( int $venue_id ): int {
		$event_id    = $this->create_event( array( 'post_content' => wp_slash( $this->event_content() ) ), '', array( 'venue' => $venue_id ) );
		$this->locks = array();
		return $event_id;
	}

	/** Every stored event ID. */
	private function event_ids(): array {
		return get_posts(
			array(
				'post_type'   => 'data_machine_events',
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);
	}

	/** Venue term IDs stored for an event. */
	private function venues_of( int $event_id ): array {
		return wp_get_object_terms( $event_id, 'venue', array( 'fields' => 'ids' ) );
	}

	private function rest_request( array $params ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wp/v2/data_machine_events' );
		$request->set_body_params( $params );
		return $request;
	}

	/** Save an event as an administrator through the posts controller; the plugin's own guard runs. */
	private function save_through_rest( int $event_id, array $params ): WP_REST_Response {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$route   = rest_get_route_for_post_type_items( 'data_machine_events' ) . ( $event_id ? '/' . $event_id : '' );
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	private function release_count(): int {
		return count( array_keys( array_column( $this->locks, 0 ), 'release', true ) );
	}
}

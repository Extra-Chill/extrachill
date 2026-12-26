<?php
/**
 * Confirmed bookings published and corrected through the real Data Machine Events abilities.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Tests damage and inspect disposable rows directly.

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingEventFixtures.php';

use DataMachineEvents\Core\Event_Type_Taxonomy;
use DataMachineEvents\Core\EventDatesTable;
use ExtraChillEvents\Abilities\VenueBookingAbilities;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingEventConversionService;
use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;

/**
 * Real booking rows, venue team, event posts and Data Machine Events abilities.
 *
 * @group host-sibling-plugins-gap
 */
final class BookingEventConversionTest extends BookingStateTestCase {
	use BookingEventFixtures;

	private const UPSERT = 'data-machine-events/upsert-event';
	private const UPDATE = 'data-machine-events/update-source-event';

	public function set_up(): void {
		parent::set_up();
		$this->set_up_events();
	}

	public function tear_down(): void {
		$this->restore_abilities();
		parent::tear_down();
	}

	private function state( array $booking ) {
		return ( new BookingActivityRepository() )->event_conversion_state( $booking['id'], $booking['public_id'] );
	}

	private function identity( array $booking ): string {
		return hash( 'sha256', BookingEventConversionService::SOURCE . "\0" . $booking['public_id'] );
	}

	/** Store one conversion marker directly. */
	private function mark( array $booking, string $kind, array $payload = array(), array $row = array() ): void {
		$this->assertIsArray(
			( new BookingActivityRepository() )->append(
				array_merge(
					array(
						'booking_id'      => $booking['id'],
						'kind'            => $kind,
						'idempotency_key' => sprintf( 'event-conversion:%s:1:%s', $booking['public_id'], $kind ),
						'payload'         => array_merge(
							array(
								'attempt'         => 1,
								'source'          => BookingEventConversionService::SOURCE,
								'source_id'       => $booking['public_id'],
								'source_identity' => $this->identity( $booking ),
							),
							$payload
						),
					),
					$row
				)
			)
		);
	}

	/** Have another request claim an event just before this one locks the booking to claim its own. */
	private function claim_before_finalize( array $booking, int $event_id ): void {
		$this->before_query(
			'/^START TRANSACTION$/',
			function () use ( $booking, $event_id ): void {
				$this->set_booking(
					$booking['id'],
					array(
						'event_id' => $event_id,
						'version'  => 2,
					)
				);
				$this->mark(
					$booking,
					'event_converted',
					array(
						'event_id'    => $event_id,
						'version'     => 2,
						'fingerprint' => hash( 'sha256', 'event-' . $event_id ),
					),
					array( 'external_id' => (string) $event_id )
				);
			}
		);
	}

	/** Answer event creation with the real result, changed. */
	private function change_upsert_result( array $changes ): void {
		$this->around_ability( self::UPSERT, static fn( array $input, callable $real ): array => array_replace_recursive( $real( $input ), $changes ) );
	}

	/** Edit the event's details block the way a person would. */
	private function edit_event( int $event_id, string $field, string $from, string $to ): void {
		$content = get_post( $event_id )->post_content;
		$edited  = str_replace( '"' . $field . '":"' . $from . '"', '"' . $field . '":"' . $to . '"', $content, $count );
		$this->assertSame( 1, $count );
		$this->assertSame(
			$event_id,
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $event_id,
						'post_content' => $edited,
					)
				)
			)
		);
	}

	public function test_strict_ability_contract_and_non_enumerating_exact_venue_permission(): void {
		$convert = wp_get_ability( 'extrachill/convert-booking-to-event' );
		$this->assertSame( array( 'booking_id', 'expected_version' ), $convert->get_input_schema()['required'] );
		$this->assertFalse( $convert->get_input_schema()['additionalProperties'] );
		$this->assertFalse( $convert->get_output_schema()['additionalProperties'] );
		$this->assertSame( array( 'created', 'updated', 'no_change', 'existing' ), $convert->get_output_schema()['properties']['event_action']['enum'] );
		$this->assertTrue( $convert->get_meta()['show_in_rest'] );
		$this->assertTrue( $convert->get_meta()['annotations']['idempotent'] );
		$this->assertFalse( $convert->get_meta()['annotations']['destructive'] );
		$sync = wp_get_ability( 'extrachill/reconcile-booking-event' );
		$this->assertSame( array( 'booking_id', 'expected_version' ), $sync->get_input_schema()['required'] );
		$this->assertFalse( $sync->get_input_schema()['additionalProperties'] );
		$this->assertFalse( $sync->get_input_schema()['properties']['changes']['additionalProperties'] );
		$this->assertTrue( $sync->get_meta()['annotations']['idempotent'] );
		$this->assertTrue( $sync->get_meta()['annotations']['destructive'] );

		$booking = $this->confirmed_booking();
		$elsewhere = $this->confirmed_booking( array( 'venue_term_id' => $this->other_venue( false ) ) );
		foreach ( array( $convert, $sync ) as $ability ) {
			$allowed = static fn( int $id ) => $ability->check_permissions(
				array(
					'booking_id'       => $id,
					'expected_version' => 1,
				)
			);
			$this->assertTrue( $allowed( $booking['id'] ) );
			$this->assertErrorCode( 'venue_action_forbidden', $allowed( $elsewhere['id'] ) );
			$this->assertErrorCode( 'venue_action_forbidden', $allowed( 999999999 ) );
		}
	}

	public function test_nested_dme_permission_is_scoped_to_the_active_booking_conversion(): void {
		$booking     = $this->confirmed_booking();
		$publication = array(
			'venue_id' => $booking['venue_term_id'],
			'start_at' => $booking['performance_start_at'],
			'end_at'   => $booking['performance_end_at'],
		);
		$excluded    = static fn( array $input, array $window ) => apply_filters( 'extrachill_events_canonical_event_excluded_booking_id', 0, $input, $window );
		$this->around_ability(
			self::UPSERT,
			function ( array $input, callable $real ) use ( $booking, $publication, $excluded ) {
				$other = array_merge( $input, array( 'source_id' => 'another-booking' ) );
				$this->assertTrue( $this->events->can_upsert_booking_event( false, $input ) );
				$this->assertFalse( $this->events->can_upsert_booking_event( false, $other ) );
				$this->assertSame( $booking['id'], $excluded( $input, $publication ) );
				$this->assertSame( 0, $excluded( $other, $publication ) );
				foreach (
					array(
						'venue_id' => 999,
						'start_at' => '2030-01-01 00:00:00',
						'end_at'   => '2030-01-01 01:00:00',
					) as $field => $value
				) {
					$this->assertSame( 0, $excluded( $input, array_merge( $publication, array( $field => $value ) ) ), $field );
				}
				return $real( $input );
			}
		);

		$result = $this->convert( $booking );

		$this->assertSame( 'data_machine_events', get_post_type( $result['event_id'] ) );
		$this->assertCount( 1, $this->upserts() );
		$input = array(
			'source'    => BookingEventConversionService::SOURCE,
			'source_id' => $booking['public_id'],
		);
		$this->assertFalse( $this->events->can_upsert_booking_event( false, $input ) );
		$this->assertSame( 0, $excluded( $input, $publication ) );
	}

	public function test_success_maps_only_canonical_public_data_and_claims_once(): void {
		$converted = array();
		add_action(
			'extrachill_events_booking_event_converted',
			static function ( ...$arguments ) use ( &$converted ): void {
				$converted[] = $arguments;
			},
			10,
			2
		);
		$booking = $this->confirmed_booking();
		$result  = $this->convert( $booking );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'booking_id', 'booking_version', 'event_id', 'event_url', 'event_action', 'already_converted' ), array_keys( $result ) );
		$this->assertSame( 2, $result['booking_version'] );
		$this->assertSame( 'created', $result['event_action'] );
		$this->assertFalse( $result['already_converted'] );
		$this->assertSame( array( array( $result, $this->actor_id ) ), $converted );
		$venue_name = get_term( $this->venue_id, 'venue' )->name;
		$input      = $this->upserts()[0];
		$this->assertSame( 'extrachill-events-booking', $input['source'] );
		$this->assertSame( $booking['public_id'], $input['source_id'] );
		$this->assertSame( 'publish', $input['post_status'] );
		$this->assertArrayNotHasKey( 'post_author', $input );
		$expected = array(
			'title'            => 'Test Band at ' . $venue_name,
			'performer'        => 'Test Band',
			'performerType'    => 'PerformingGroup',
			'eventType'        => 'Concert',
			'venue'            => $venue_name,
			// Pinned so Data Machine Events never re-resolves the venue by name.
			'venue_term_id'    => $this->venue_id,
			'venueAddress'     => '123 King Street',
			'venueCity'        => 'Charleston',
			'venueState'       => 'SC',
			'venueZip'         => '29401',
			'venueCountry'     => 'US',
			'venuePhone'       => '843-555-0100',
			'venueWebsite'     => 'https://venue.example',
			'venueCoordinates' => '32.7765,-79.9311',
			'venueCapacity'    => '500',
			'venueTimezone'    => 'America/New_York',
			'startDate'        => '2030-03-09',
			'startTime'        => '19:00',
			'endTime'          => '22:00',
			'price'            => '20.00 adv / 25.00 door',
			'priceCurrency'    => 'USD',
			'ticketUrl'        => 'https://tickets.example/test-band',
		);
		foreach ( $expected as $field => $value ) {
			$this->assertSame( $value, $input['event'][ $field ], $field );
		}
		foreach ( array( 'guarantee_cents', 'revenue_share_basis_points', 'ticket_fee_cents', 'additional_terms', 'space_key', 'contact_email', 'intake', 'production' ) as $private ) {
			$this->assertArrayNotHasKey( $private, $input['event'] );
		}

		$event = get_post( $result['event_id'] );
		$this->assertSame( array( 'data_machine_events', 'publish', 'Test Band at ' . $venue_name ), array( $event->post_type, $event->post_status, $event->post_title ) );
		$this->assertSame( array( $this->venue_id ), $this->event_venues( $event->ID ) );
		$this->assertSame( '2030-03-09 19:00:00', EventDatesTable::get( $event->ID )->start_datetime );
		$this->assertSame( 'Test Band', $this->event_attributes( $event->ID )['performer'] );
		foreach ( array( 'Private merch', 'private@example.com', 'main-room', 'hidden' ) as $private ) {
			$this->assertStringNotContainsString( $private, $event->post_content . wp_json_encode( get_post_meta( $event->ID ) ) );
		}
		$this->assertSame( $event->ID, $this->stored_booking( $booking['id'] )['event_id'] );
		$this->assertSame( 2, $this->stored_booking( $booking['id'] )['version'] );
		$this->assertSame( array( 'event_converted', 'event_conversion_started' ), $this->activity_kinds( $booking['id'] ) );
		$marker = $this->booking_activity( $booking['id'], 'event_converted' )[0]['payload']['data'];
		$this->assertSame( $event->ID, $marker['event_id'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $marker['fingerprint'] );
		$this->assertSame( 2, $marker['version'] );
		$this->assertGreaterThanOrEqual( 2, $this->booking_locks() );
	}

	/** @dataProvider defaultVocabularyProvider */
	public function test_intake_format_maps_into_the_default_event_vocabulary( string $intake, string $expected ): void {
		$this->use_event_types( null );
		$booking = $this->confirmed_booking( array( 'intake' => array( 'fields' => array( 'event_type' => $intake ) ) ) );
		$this->assertIsArray( $this->convert( $booking ) );
		$this->assertSame( $expected, $this->upserts()[0]['event']['eventType'] );
	}

	public static function defaultVocabularyProvider(): array {
		return array(
			'concert' => array( 'Concert', 'MusicEvent' ),
			'market'  => array( 'Market', 'Event' ),
		);
	}

	/**
	 * Data Machine Events accepts only the active vocabulary's names, so sending the
	 * Schema.org type to a site with its own vocabulary failed every conversion.
	 */
	public function test_event_type_resolves_to_replaced_site_vocabulary_names(): void {
		$entry = static fn( string $name, string $slug, string $schema, bool $is_default = false ): array => array(
			'name'        => $name,
			'slug'        => $slug,
			'schema_type' => $schema,
			'default'     => $is_default,
		);
		$this->use_event_types( array( $entry( 'Concert', 'concert', 'MusicEvent' ), $entry( 'DJ Set', 'dj-set', 'MusicEvent' ), $entry( 'Karaoke', 'karaoke', 'Event' ), $entry( 'Other', 'other', 'Event', true ) ) );
		foreach ( array( array( array(), 'Concert' ), array( array( 'event_type' => 'Concert' ), 'Concert' ), array( array( 'event_type' => 'Market' ), 'Other' ), array( array( 'event_type' => 'other' ), 'Other' ) ) as list( $fields, $expected ) ) {
			$booking = $this->confirmed_booking( array( 'intake' => array( 'fields' => $fields ) ) );
			$this->assertIsArray( $this->convert( $booking ) );
			$calls = $this->upserts();
			$sent  = end( $calls )['event']['eventType'];
			$this->assertSame( $expected, $sent, wp_json_encode( $fields ) );
			$this->assertContains( $sent, Event_Type_Taxonomy::get_vocabulary_names() );
		}
	}

	public function test_recovers_production_created_event_by_source_identity_without_duplication(): void {
		$booking = $this->confirmed_booking(
			array(
				'performance_start_at' => '2031-01-05 20:00:00',
				'performance_end_at'   => '2031-01-05 23:00:00',
			)
		);
		$this->set_booking( $booking['id'], array( 'version' => 9 ) );
		// An earlier attempt left its event behind as a draft and got no usable answer.
		$this->around_ability(
			self::UPSERT,
			static fn( array $input, callable $real ): array => array_merge( $real( array_merge( $input, array( 'post_status' => 'draft' ) ) ), array( 'success' => false ) )
		);
		$this->assertErrorCode( 'booking_event_upsert_failed', $this->convert( $booking, 9 ) );
		$this->assertSame( 'pending', $this->state( $booking )['status'] );
		$events = get_posts(
			array(
				'post_type'   => 'data_machine_events',
				'post_status' => 'any',
				'tax_query'   => array( array( 'taxonomy' => 'venue', 'terms' => $this->venue_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One disposable venue.
			)
		);
		$this->assertCount( 1, $events );
		$this->assertSame( 'draft', $events[0]->post_status );
		$this->around_ability( self::UPSERT );
		$this->ability_calls = array();

		$this->assertErrorCode( 'booking_version_conflict', $this->convert( $booking, 8 ) );
		$this->assertCount( 0, $this->upserts() );
		$result = $this->convert( $booking, 9 );

		$this->assertIsArray( $result );
		$input = $this->upserts()[0];
		$this->assertSame( array( '2031-01-05', '15:00', 'America/New_York' ), array( $input['event']['startDate'], $input['event']['startTime'], $input['event']['venueTimezone'] ) );
		$this->assertSame( $booking['public_id'], $input['source_id'] );
		$this->assertSame( $events[0]->ID, $result['event_id'] );
		$this->assertSame( 'updated', $result['event_action'] );
		$this->assertSame( 10, $result['booking_version'] );
		$this->assertFalse( $result['already_converted'] );
		$this->assertSame( 'completed', $this->state( $booking )['status'] );
		$this->assertSame( $events[0]->ID, $this->stored_booking( $booking['id'] )['event_id'] );
		$this->assertSame( 'publish', get_post_status( $events[0]->ID ) );
		$this->assertCount(
			1,
			get_objects_in_term( $this->venue_id, 'venue' )
		);

		$retry = $this->convert( $booking, 9 );
		$this->assertTrue( $retry['already_converted'] );
		$this->assertSame( $events[0]->ID, $retry['event_id'] );
		$this->assertCount( 1, $this->upserts() );
	}

	/** @dataProvider priceProvider */
	public function test_public_price_cases( ?int $advance, ?int $door, ?string $expected ): void {
		$booking = $this->converted_booking(
			array(
				'confirmed_deal' => $this->event_deal(
					array(
						'advance_ticket_price_cents' => $advance,
						'door_ticket_price_cents'    => $door,
					)
				),
			)
		);
		$event   = $this->upserts()[0]['event'];
		if ( null === $expected ) {
			$this->assertArrayNotHasKey( 'price', $event );
			$this->assertArrayNotHasKey( 'priceCurrency', $event );
		} else {
			$this->assertSame( $expected, $event['price'] );
		}
		$this->assertSame( (string) $expected, (string) ( $this->event_attributes( $booking['event_id'] )['price'] ?? '' ) );
	}

	public static function priceProvider(): array {
		return array(
			'absent'    => array( null, null, null ),
			'equal'     => array( 2000, 2000, '20.00' ),
			'advance'   => array( 2000, null, '20.00 adv' ),
			'door'      => array( null, 2500, '25.00 door' ),
			'different' => array( 2000, 2500, '20.00 adv / 25.00 door' ),
		);
	}

	/** @dataProvider timezoneProvider */
	public function test_venue_timezone_mapping_handles_overnight_and_dst( string $start, string $end, array $expected ): void {
		$booking = $this->converted_booking(
			array(
				'performance_start_at' => $start,
				'performance_end_at'   => $end,
			)
		);
		foreach ( array( $this->upserts()[0]['event'], $this->event_attributes( $booking['event_id'] ) ) as $event ) {
			$this->assertSame( $expected, array( $event['startDate'], $event['startTime'], $event['endDate'], $event['endTime'] ) );
		}
	}

	public static function timezoneProvider(): array {
		return array(
			'afternoon' => array( '2030-08-21 20:00:00', '2030-08-21 23:00:00', array( '2030-08-21', '16:00', '2030-08-21', '19:00' ) ),
			'overnight' => array( '2030-01-02 04:30:00', '2030-01-02 07:30:00', array( '2030-01-01', '23:30', '2030-01-02', '02:30' ) ),
			'dst start' => array( '2030-03-10 06:30:00', '2030-03-10 07:30:00', array( '2030-03-10', '01:30', '2030-03-10', '03:30' ) ),
		);
	}

	public function test_preflight_fails_closed_for_status_selection_deal_venue_timezone_and_converted_hold(): void {
		global $wpdb;
		$invalid_deal = $this->confirmed_booking();
		$this->set_booking( $invalid_deal['id'], array( 'confirmed_deal_payload' => null ) );
		$multiple = $this->confirmed_booking();
		$this->converted_hold( $multiple );
		foreach (
			array(
				array( $this->confirmed_booking( array(), true, 'held' ), 'booking_event_status_forbidden' ),
				array( $this->confirmed_booking( array( 'space_key' => null ), false ), 'booking_event_selection_incomplete' ),
				array( $invalid_deal, 'booking_event_confirmed_deal_invalid' ),
				array( $this->confirmed_booking( array(), false ), 'booking_event_converted_hold_invalid' ),
				array( $multiple, 'booking_event_converted_hold_invalid' ),
			) as list( $booking, $code )
		) {
			$this->assertErrorCode( $code, $this->convert( $booking ) );
			$this->assertSame( array(), $this->activity_kinds( $booking['id'] ) );
		}

		$booking = $this->confirmed_booking();
		update_term_meta( $this->venue_id, '_venue_timezone', 'Not/AZone' );
		$this->assertErrorCode( 'booking_event_venue_timezone_invalid', $this->convert( $booking ) );
		update_term_meta( $this->venue_id, '_venue_timezone', 'America/New_York' );
		delete_term_meta( $this->venue_id, '_venue_address' );
		$this->assertErrorCode( 'booking_event_venue_incomplete', $this->convert( $booking ) );
		update_term_meta( $this->venue_id, '_venue_address', '123 King Street' );
		// The venue disappears after authorization, before production reads it under lock.
		$this->before_query(
			'/^SELECT .* FROM `?' . BookingSchema::bookings_table() . '`? .*FOR UPDATE/s',
			function () use ( $wpdb ): void {
				$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $this->venue_id ) );
				clean_term_cache( $this->venue_id, 'venue' );
			}
		);
		$this->assertErrorCode( 'booking_event_venue_invalid', $this->convert( $booking ) );
		$this->assertCount( 0, $this->upserts() );
	}

	public function test_rollback_failure_is_explicit(): void {
		$booking = $this->confirmed_booking( array(), true, 'held' );
		$this->fail_query( '/^ROLLBACK$/', 1 );
		$error = $this->assertErrorCode( 'booking_event_transaction_rollback_failed', $this->convert( $booking ) );
		$this->assertSame( 'booking_event_status_forbidden', $error->get_error_data()['cause'] );
	}

	public function test_missing_and_upstream_errors_preserve_retryability_without_booking_mutation(): void {
		$booking = $this->confirmed_booking();
		$this->remove_ability( self::UPSERT );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$error = $this->assertErrorCode( 'booking_event_ability_unavailable', $this->convert( $booking ) );
		$this->assertSame( 503, $error->get_error_data()['status'] );
		$this->assertSame( 'none', $this->state( $booking )['status'] );
		$this->assertFalse( $this->state( $booking )['pending'] );
		$this->restore_ability( self::UPSERT );

		$this->refuse_events( 'upstream_busy', array( 'status' => 503, 'retryable' => true ) );
		$error = $this->assertErrorCode( 'booking_event_upsert_failed', $this->convert( $booking ) );
		$this->assertSame( 'upstream_busy', $error->get_error_data()['upstream_code'] );
		$this->assertTrue( $error->get_error_data()['retryable'] );
		$this->assertSame( 1, $error->get_error_data()['attempt'] );
		$this->assertNull( $this->stored_booking( $booking['id'] )['event_id'] );
		$this->assertSame( array(), get_objects_in_term( $this->venue_id, 'venue' ) );
		$this->assertCount( 1, $this->upserts() );
		$state = $this->state( $booking );
		$this->assertFalse( $state['pending'] );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertSame( 1, $state['attempt'] );
		$this->assertNotNull( $state['started'] );
		$this->assertNull( $state['completed'] );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'event_conversion_started' ) );
	}

	public function test_start_activity_failure_rolls_back_and_prevents_external_call(): void {
		$booking = $this->confirmed_booking();
		$this->reject_activity( 'event_conversion_started' );
		$this->assertErrorCode( 'booking_activity_write_failed', $this->convert( $booking ) );
		$this->assertCount( 0, $this->upserts() );
		$this->assertFalse( $this->state( $booking )['pending'] );
	}

	public function test_missing_ability_does_not_block_cancellation(): void {
		$booking = $this->confirmed_booking();
		$this->remove_ability( self::UPSERT );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$this->assertErrorCode( 'booking_event_ability_unavailable', $this->convert( $booking ) );
		$this->assertSame( 'cancelled', ( new BookingLifecycle() )->transition( $booking['id'], 'cancelled', 1, $this->actor_id )['status'] );
	}

	public function test_pending_invalid_response_blocks_confirmed_cancellation_and_completion_under_lock(): void {
		$booking = $this->confirmed_booking();
		$this->change_upsert_result( array( 'success' => false ) );
		$this->assertErrorCode( 'booking_event_upsert_failed', $this->convert( $booking ) );
		foreach ( array( 'cancelled', 'completed' ) as $status ) {
			$error = $this->assertErrorCode( 'booking_event_conversion_pending', ( new BookingLifecycle() )->transition( $booking['id'], $status, 1, $this->actor_id ), $status );
			$this->assertSame( 409, $error->get_error_data()['status'], $status );
			$this->assertSame( 'confirmed', $this->stored_booking( $booking['id'] )['status'], $status );
		}
		$this->assertGreaterThanOrEqual( 3, $this->booking_locks() );
	}

	public function test_pending_conversion_blocks_artist_binding_without_mutation(): void {
		list( $term_id, $profile_id ) = $this->canonical_artist();
		$booking                      = $this->confirmed_booking();
		$this->change_upsert_result( array( 'success' => false ) );
		$this->convert( $booking );
		$before = $this->activity_kinds( $booking['id'] );
		$this->assertErrorCode( 'booking_event_conversion_pending', ( new BookingLifecycle() )->bind_artist( $booking['id'], $term_id, $profile_id, 1, $this->actor_id ) );
		$current = $this->stored_booking( $booking['id'] );
		$this->assertSame( 1, $current['version'] );
		$this->assertNull( $current['artist_term_id'] );
		$this->assertNull( $current['artist_profile_id'] );
		$this->assertSame( $before, $this->activity_kinds( $booking['id'] ) );
		$this->assertGreaterThanOrEqual( 2, $this->booking_locks() );
	}

	public function test_failed_state_allows_binding_while_completed_state_freezes_artist_identity(): void {
		list( $term_id, $profile_id ) = $this->canonical_artist();
		$lifecycle                    = new BookingLifecycle();
		$failed                       = $this->confirmed_booking();
		$refusal                      = $this->refuse_events( 'failed', array( 'status' => 422 ) );
		$this->convert( $failed );
		$bound = $lifecycle->bind_artist( $failed['id'], $term_id, $profile_id, 1, $this->actor_id );
		$this->assertIsArray( $bound );
		$this->assertSame( array( 2, $term_id, $profile_id ), array( $bound['version'], $bound['artist_term_id'], $bound['artist_profile_id'] ) );
		$this->assertSame( 'failed', $this->state( $failed )['status'] );
		$this->assertFalse( $this->state( $failed )['pending'] );
		$this->accept_events( $refusal );

		$completed = $this->converted_booking();
		$before    = $this->activity_kinds( $completed['id'] );
		$error     = $this->assertErrorCode( 'booking_event_artist_frozen', $lifecycle->bind_artist( $completed['id'], $term_id, $profile_id, 2, $this->actor_id ) );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$current = $this->stored_booking( $completed['id'] );
		$this->assertSame( 2, $current['version'] );
		$this->assertNull( $current['artist_term_id'] );
		$this->assertNull( $current['artist_profile_id'] );
		$this->assertSame( $before, $this->activity_kinds( $completed['id'] ) );
		$this->assertSame( 'completed', $this->state( $completed )['status'] );
		$this->assertFalse( $this->state( $completed )['pending'] );
		$this->assertSame( 'existing', $this->convert( $completed )['event_action'] );
	}

	/** @dataProvider explicitUpstreamErrorProvider */
	public function test_explicit_upstream_errors_finalize_attempt_and_unblock_lifecycle( array $data, bool $retryable ): void {
		$booking = $this->confirmed_booking();
		$this->refuse_events( 'explicit_failure', $data );
		$error = $this->assertErrorCode( 'booking_event_upsert_failed', $this->convert( $booking ) );
		$this->assertSame( $retryable, $error->get_error_data()['retryable'] );
		$state = $this->state( $booking );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertFalse( $state['pending'] );
		$this->assertSame( $retryable, $state['failed']['payload']['data']['retryable'] );
		$this->assertSame( 'cancelled', ( new BookingLifecycle() )->transition( $booking['id'], 'cancelled', 1, $this->actor_id )['status'] );
	}

	public static function explicitUpstreamErrorProvider(): array {
		return array(
			'retryable'    => array(
				array(
					'status'    => 503,
					'retryable' => true,
				),
				true,
			),
			'nonretryable' => array( array( 'status' => 422 ), false ),
		);
	}

	public function test_retry_after_failure_starts_attempt_two_and_succeeds(): void {
		$booking = $this->confirmed_booking();
		$refusal = $this->refuse_events( 'first_failed', array( 'status' => 422 ) );
		$this->convert( $booking );
		$this->accept_events( $refusal );
		$this->change_upsert_result( array( 'success' => false ) );
		$this->convert( $booking );
		$this->assertSame( 2, $this->state( $booking )['attempt'] );
		$this->assertTrue( $this->state( $booking )['pending'] );
		$this->assertErrorCode( 'booking_event_conversion_pending', ( new BookingLifecycle() )->transition( $booking['id'], 'cancelled', 1, $this->actor_id ) );

		$this->around_ability( self::UPSERT );
		$result = $this->convert( $booking );
		// The unverified second attempt really stored the event, so it is reused.
		$this->assertSame( 'no_change', $result['event_action'] );
		$this->assertCount( 1, get_objects_in_term( $this->venue_id, 'venue' ) );
		$this->assertCount( 3, $this->upserts() );
		$state = $this->state( $booking );
		$this->assertSame( 'completed', $state['status'] );
		$this->assertSame( 2, $state['attempt'] );
		$this->assertSame( 2, $state['completed']['payload']['data']['attempt'] );
		$this->assertSame( 'existing', $this->convert( $booking )['event_action'] );
	}

	public function test_failure_marker_transaction_failure_preserves_upstream_and_pending_attempt(): void {
		$booking = $this->confirmed_booking();
		$this->reject_activity( 'event_conversion_failed' );
		$this->refuse_events( 'explicit_failure', array( 'status' => 422 ) );
		$error = $this->assertErrorCode( 'booking_event_failure_finalize_failed', $this->convert( $booking ) );
		$this->assertSame( 'explicit_failure', $error->get_error_data()['upstream_code'] );
		$this->assertSame( 1, $error->get_error_data()['attempt'] );
		$this->assertTrue( $this->state( $booking )['pending'] );
		$this->assertSame( 1, $this->state( $booking )['attempt'] );
	}

	public function test_unverified_upstream_source_venue_and_status_are_retryable_and_never_claimed(): void {
		$booking = $this->confirmed_booking();
		foreach (
			array(
				array( 'success' => false ),
				array( 'source' => array( 'name' => 'wrong-source' ) ),
				array( 'source' => array( 'id' => 'wrong-id' ) ),
				array( 'source' => array( 'identity' => 'wrong-identity' ) ),
				array( 'fingerprint' => 'not-a-canonical-fingerprint' ),
				array( 'normalized' => array( 'venue_id' => 999 ) ),
				array( 'normalized' => array( 'post_status' => 'draft' ) ),
			) as $changes
		) {
			$this->change_upsert_result( $changes );
			$error = $this->assertErrorCode( 'booking_event_upsert_failed', $this->convert( $booking ), wp_json_encode( $changes ) );
			$this->assertSame( 502, $error->get_error_data()['status'] );
			$this->assertTrue( $error->get_error_data()['retryable'] );
			$this->assertNull( $this->stored_booking( $booking['id'] )['event_id'] );
		}
		$this->assertSame( array( 'event_conversion_started' ), $this->activity_kinds( $booking['id'] ) );
		$this->assertSame( 1, $this->state( $booking )['attempt'] );
		$this->assertTrue( $this->state( $booking )['pending'] );
	}

	public function test_malformed_and_colliding_conversion_markers_fail_closed(): void {
		$started = array( 'expected_version' => 1 );
		$booking = $this->confirmed_booking();
		$this->mark( $booking, 'event_conversion_started', array( 'source' => 'wrong' ) + $started );
		$this->assertErrorCode( 'booking_event_conversion_state_invalid', $this->state( $booking ) );

		$booking = $this->confirmed_booking();
		$this->mark( $booking, 'event_conversion_started', $started );
		$this->mark( $booking, 'event_converted', array( 'event_id' => 901 ) );
		$this->assertErrorCode( 'booking_event_conversion_state_invalid', $this->state( $booking ) );

		$booking = $this->confirmed_booking();
		$this->mark( $booking, 'event_conversion_started', $started );
		$this->mark(
			$booking,
			'event_conversion_failed',
			array(
				'upstream_code' => 'failed',
				'retryable'     => false,
			)
		);
		$this->assertErrorCode( 'booking_event_conversion_state_invalid', $this->state( $booking ) );

		$booking = $this->confirmed_booking();
		$this->mark( $booking, 'status_changed', array(), array( 'idempotency_key' => sprintf( 'event-conversion:%s:1:event_conversion_started', $booking['public_id'] ) ) );
		$this->assertTrue( $this->assertErrorCode( 'booking_event_conversion_state_invalid', $this->state( $booking ) )->get_error_data()['repairable'] );
		$this->assertErrorCode( 'booking_event_conversion_state_invalid', $this->convert( $booking ) );
		$this->assertCount( 0, $this->upserts() );
	}

	public function test_immediate_retry_returns_existing_without_dme_call_even_with_stale_version(): void {
		$booking = $this->converted_booking();
		$result  = $this->convert( $booking );
		$this->assertSame( 'existing', $result['event_action'] );
		$this->assertTrue( $result['already_converted'] );
		$this->assertSame( 2, $result['booking_version'] );
		$this->assertCount( 1, $this->upserts() );
		$this->assertCount( 2, $this->activity_kinds( $booking['id'] ) );
		$this->assertSame( 1, $this->state( $booking )['completed']['payload']['data']['attempt'] );
	}

	public function test_external_success_activity_failure_rolls_back_claim_and_retry_reuses_event(): void {
		$booking = $this->confirmed_booking();
		$this->reject_activity( 'event_converted' );
		$this->assertErrorCode( 'booking_activity_write_failed', $this->convert( $booking ) );
		$this->assertNull( $this->stored_booking( $booking['id'] )['event_id'] );
		$this->assertSame( 1, $this->stored_booking( $booking['id'] )['version'] );
		$events = get_objects_in_term( $this->venue_id, 'venue' );
		$this->assertCount( 1, $events );
		$this->clear_interceptors();
		$result = $this->convert( $booking );
		$this->assertSame( 'no_change', $result['event_action'] );
		$this->assertSame( (int) $events[0], $result['event_id'] );
		$this->assertCount( 2, $this->upserts() );
	}

	public function test_locked_authorization_revocation_is_enforced_in_preflight_and_finalize(): void {
		$booking = $this->confirmed_booking();
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $this->convert( $booking ) );
		$this->assertCount( 0, $this->upserts() );

		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );
		$this->around_ability(
			self::UPSERT,
			function ( array $input, callable $real ) {
				$result = $real( $input );
				$this->revoke_before_next_transaction();
				return $result;
			}
		);
		$this->assertErrorCode( 'venue_action_forbidden', $this->convert( $booking ) );
		$this->assertCount( 1, $this->upserts() );
		$this->assertNull( $this->stored_booking( $booking['id'] )['event_id'] );
		$this->assertTrue( $this->state( $booking )['pending'] );
	}

	public function test_same_event_concurrent_finalize_returns_existing_and_different_event_fails(): void {
		$booking = $this->confirmed_booking();
		$race    = function ( callable $winner ) use ( &$booking ): void {
			$this->around_ability(
				self::UPSERT,
				function ( array $input, callable $real ) use ( $winner, &$booking ) {
					$result = $real( $input );
					$this->claim_before_finalize( $booking, $winner( $result['event_id'] ) );
					return $result;
				}
			);
		};
		$race( static fn( int $event_id ): int => $event_id );
		$this->assertSame( 'existing', $this->convert( $booking )['event_action'] );

		$booking = $this->confirmed_booking();
		$other   = $this->canonical_event( '2030-06-01 19:00:00', '2030-06-01 22:00:00' );
		$race( static fn(): int => $other );
		$error = $this->assertErrorCode( 'booking_event_already_linked', $this->convert( $booking ) );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( $other, $this->stored_booking( $booking['id'] )['event_id'] );
	}

	public function test_finalize_commit_uncertainty_never_rolls_back_external_event(): void {
		$booking   = $this->confirmed_booking();
		$rollbacks = 0;
		$event_id  = 0;
		$this->around_ability(
			self::UPSERT,
			function ( array $input, callable $real ) use ( &$rollbacks, &$event_id ) {
				$result    = $real( $input );
				$event_id  = $result['event_id'];
				$rollbacks = $this->sent( '/^ROLLBACK$/' );
				$this->lose_next_commit_acknowledgement();
				return $result;
			}
		);
		$error = $this->assertErrorCode( 'booking_event_finalize_uncertain', $this->convert( $booking ) );
		$this->assertTrue( $error->get_error_data()['retryable'] );
		$this->assertSame( $rollbacks, $this->sent( '/^ROLLBACK$/' ) );
		$this->assertSame( 'publish', get_post_status( $event_id ) );
		$retry = $this->convert( $booking );
		$this->assertSame( array( 'existing', $event_id ), array( $retry['event_action'], $retry['event_id'] ) );
	}

	public function test_existing_event_must_be_a_valid_site_local_dme_post(): void {
		$booking  = $this->converted_booking();
		$event_id = $booking['event_id'];
		$this->set_booking( $booking['id'], array( 'event_id' => self::factory()->post->create() ) );
		$error = $this->assertErrorCode( 'booking_event_existing_invalid', $this->convert( $booking, 999 ) );
		$this->assertContains( 'post_type', $error->get_error_data()['integrity'] );
		$this->set_booking( $booking['id'], array( 'event_id' => $event_id ) );
		$this->assertSame( 'existing', $this->convert( $booking, 999 )['event_action'] );
		$this->assertCount( 1, $this->upserts() );
	}

	public function test_existing_draft_wrong_venue_and_missing_activity_are_rejected(): void {
		global $wpdb;
		$booking = $this->converted_booking();
		foreach ( array( 'draft', 'private' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $booking['event_id'],
					'post_status' => $status,
				)
			);
			$error = $this->assertErrorCode( 'booking_event_existing_invalid', $this->convert( $booking ), $status );
			$this->assertSame( array( 'post_status' ), $error->get_error_data()['integrity'] );
		}
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'publish' ), array( 'ID' => $booking['event_id'] ) );
		clean_post_cache( $booking['event_id'] );
		wp_set_object_terms( $booking['event_id'], array( $this->other_venue() ), 'venue' );
		$error = $this->assertErrorCode( 'booking_event_existing_invalid', $this->convert( $booking ) );
		$this->assertSame( array( 'venue' ), $error->get_error_data()['integrity'] );

		$missing = $this->converted_booking();
		$wpdb->delete( BookingSchema::activity_table(), array( 'booking_id' => $missing['id'] ) );
		$error = $this->assertErrorCode( 'booking_event_existing_invalid', $this->convert( $missing ) );
		$this->assertSame( array( 'event_converted_activity' ), $error->get_error_data()['integrity'] );
		$this->assertTrue( $error->get_error_data()['repairable'] );
	}

	public function test_nested_dme_permission_error_runs_honestly_and_is_wrapped(): void {
		$booking = $this->confirmed_booking();
		add_filter( 'datamachine_events_upsert_event_permission', '__return_false', PHP_INT_MAX );
		$error = $this->assertErrorCode( 'booking_event_upsert_failed', $this->convert( $booking ) );
		$this->assertSame( 422, $error->get_error_data()['status'] );
		$this->assertSame( 'ability_invalid_permissions', $error->get_error_data()['upstream_code'] );
		$this->assertCount( 0, $this->upserts() );
	}

	public function test_reschedule_reconciles_authoritative_fields_once_and_signals_marketing_owner(): void {
		$booking = $this->converted_booking();
		$changes = array(
			'space_key'            => 'main-room',
			'performance_start_at' => '2030-03-11 00:00:00',
			'performance_end_at'   => '2030-03-11 03:00:00',
		);
		$result  = $this->reconcile( $booking, $changes );

		$this->assertIsArray( $result );
		$this->assertSame( 'succeeded', $result['status'] );
		$this->assertSame( 3, $result['booking_version'] );
		$this->assertCount( 1, $this->updates() );
		$stored = $this->event_attributes( $booking['event_id'] );
		foreach ( array( $this->updates()[0], $stored ) as $event ) {
			$this->assertSame( array( 'EventRescheduled', '2030-03-10', '2030-03-09' ), array( $event['eventStatus'], $event['startDate'], $event['previousStartDate'] ) );
		}
		$this->assertSame( '2030-03-10 20:00:00', EventDatesTable::get( $booking['event_id'] )->start_datetime );
		$retry = $this->reconcile( $booking, $changes );
		$this->assertSame( $result, $retry );
		$this->assertCount( 1, $this->updates() );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'event_sync_succeeded' ) );
		$signals = $this->booking_activity( $booking['id'], 'event_marketing_change_signaled' );
		$this->assertCount( 1, $signals );
		$this->assertArrayNotHasKey( 'owner_issue', $signals[0]['payload']['data'] );
	}

	public function test_manual_authoritative_divergence_conflicts_without_overwrite(): void {
		$booking = $this->converted_booking();
		$this->edit_event( $booking['event_id'], 'performer', 'Test Band', 'Manual Billing' );

		$error = $this->assertErrorCode( 'booking_event_manual_divergence', $this->reconcile( $booking, array( 'ticket_url' => 'https://tickets.example/new' ) ) );

		$this->assertArrayHasKey( 'performer', $error->get_error_data()['conflicts'] );
		$this->assertCount( 0, $this->updates() );
		$this->assertSame( 'Manual Billing', $this->event_attributes( $booking['event_id'] )['performer'] );
		$this->assertSame( 'https://tickets.example/new', $this->stored_booking( $booking['id'] )['confirmed_deal']['data']['ticket_url'] );
	}

	public function test_pending_crash_window_retries_same_snapshot_and_rejects_different_writer(): void {
		$booking  = $this->converted_booking();
		$activity = new BookingActivityRepository();
		$snapshot = $activity->latest_event_snapshot( $booking['id'] );
		$request  = array(
			'expected_version' => 2,
			'changes'          => array(),
		);
		$activity->append(
			array(
				'booking_id'      => $booking['id'],
				'kind'            => 'event_sync_started',
				'idempotency_key' => 'event-sync:' . $booking['public_id'] . ':2:1',
				'payload'         => array(
					'attempt'             => 1,
					'booking_version'     => 2,
					'event_id'            => $booking['event_id'],
					'authority'           => $snapshot['authority'],
					'baseline'            => $snapshot['authority'],
					'fingerprint'         => $snapshot['fingerprint'],
					'request'             => $request,
					'request_fingerprint' => hash( 'sha256', wp_json_encode( $request ) ),
				),
			)
		);
		$this->assertErrorCode( 'booking_event_sync_pending', $this->reconcile( $booking, array( 'performer' => 'Different Writer' ) ) );
		$this->assertCount( 0, $this->updates() );
		$this->assertSame( 'no_change', $this->reconcile( $booking )['status'] );
		$this->assertCount( 0, $this->updates() );
		$this->assertFalse( $activity->event_sync_state( $booking['id'] )['pending'] );
	}

	public function test_cancellation_and_wrong_site_identity_use_stable_policy(): void {
		$booking = $this->converted_booking();
		$this->assertSame( 'succeeded', $this->reconcile( $booking, array( 'cancelled' => true ) )['status'] );
		$this->assertSame( 'EventCancelled', $this->updates()[0]['eventStatus'] );
		$this->assertSame( 'EventCancelled', $this->event_attributes( $booking['event_id'] )['eventStatus'] );
		$this->assertSame( 'cancelled', $this->stored_booking( $booking['id'] )['status'] );

		$other    = $this->converted_booking();
		$snapshot = ( new BookingActivityRepository() )->latest_event_snapshot( $other['id'] );
		( new BookingActivityRepository() )->append(
			array(
				'booking_id'      => $other['id'],
				'kind'            => 'event_sync_noop',
				'idempotency_key' => 'event-sync-noop:wrong-linkage',
				'payload'         => array(
					'event_id'    => 999999999,
					'authority'   => $snapshot['authority'],
					'fingerprint' => $snapshot['fingerprint'],
				),
			)
		);
		$this->assertErrorCode( 'booking_event_identity_mismatch', $this->reconcile( $other ) );
	}

	public function test_transition_ability_cancels_through_authorized_sync_wrapper(): void {
		$booking = $this->converted_booking();
		// Run the registered ability on this test's wrapper, whose permission filters are the ones attached.
		$this->around_ability( 'extrachill/reconcile-booking-event', fn( array $input ) => $this->events->reconcile( $input ) );

		$result = ( new VenueBookingAbilities() )->transition_booking(
			array(
				'booking_id'       => $booking['id'],
				'to_status'        => 'cancelled',
				'expected_version' => 2,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'cancelled', $result['status'] );
		$this->assertSame( 3, $result['version'] );
		$this->assertCount( 1, $this->updates() );
		$this->assertSame( 'EventCancelled', $this->event_attributes( $booking['event_id'] )['eventStatus'] );
	}

	public function test_wrong_venue_is_a_field_conflict_not_a_blind_overwrite(): void {
		$booking = $this->converted_booking();
		$wrong   = $this->other_venue();
		wp_set_object_terms( $booking['event_id'], array( $wrong ), 'venue' );
		$error = $this->assertErrorCode( 'booking_event_manual_divergence', $this->reconcile( $booking, array( 'ticket_url' => 'https://tickets.example/corrected' ) ) );
		$this->assertArrayHasKey( 'venue_id', $error->get_error_data()['conflicts'] );
		$this->assertCount( 0, $this->updates() );
		$this->assertSame( array( $wrong ), $this->event_venues( $booking['event_id'] ) );
	}

	public function test_source_update_result_must_match_requested_event_and_previous_fingerprint(): void {
		foreach (
			array(
				'event_id'             => 999999999,
				'previous_fingerprint' => hash( 'sha256', 'wrong' ),
			) as $field => $value
		) {
			$booking = $this->converted_booking();
			$this->around_ability( self::UPDATE, static fn( array $input, callable $real ): array => array_merge( $real( $input ), array( $field => $value ) ) );
			$this->assertErrorCode( 'booking_event_update_failed', $this->reconcile( $booking, array( 'performer' => 'Corrected Artist' ) ), $field );
		}
	}

	public function test_source_owned_update_is_combined_and_scoped_to_active_wrapper(): void {
		$booking   = $this->converted_booking();
		$new_venue = $this->other_venue();
		$this->around_ability(
			self::UPDATE,
			function ( array $input, callable $real ) use ( $booking ) {
				$this->assertTrue( $this->events->can_update_booking_event( false, $input ) );
				$this->assertFalse( $this->events->can_update_booking_event( false, array_merge( $input, array( 'event' => 999 ) ) ) );
				$this->assertFalse( $this->events->can_update_booking_event( false, array_merge( $input, array( 'description' => 'outside the delegated correction' ) ) ) );
				$this->assertSame( BookingEventConversionService::SOURCE, $input['source'] );
				$this->assertSame( $booking['public_id'], $input['source_id'] );
				$this->assertArrayHasKey( 'venue', $input );
				$this->assertArrayHasKey( 'startTime', $input );
				return $real( $input );
			}
		);
		$result = $this->reconcile(
			$booking,
			array(
				'venue_term_id'        => $new_venue,
				'performance_start_at' => '2030-03-11 00:00:00',
				'performance_end_at'   => '2030-03-11 03:00:00',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 'succeeded', $result['status'] );
		$this->assertCount( 1, $this->updates() );
		$this->assertSame( array( $new_venue ), $this->event_venues( $booking['event_id'] ) );
		$this->assertSame( $new_venue, $this->stored_booking( $booking['id'] )['venue_term_id'] );
		$this->assertFalse( $this->events->can_update_booking_event( false, $this->updates()[0] ) );
	}

	public function test_retryable_uncertainty_replays_only_exact_request_with_returned_fingerprint(): void {
		$booking   = $this->converted_booking();
		$committed = '';
		$this->around_ability(
			self::UPDATE,
			static function ( array $input, callable $real ) use ( &$committed ): WP_Error {
				$committed = $real( $input )['fingerprint'];
				return new WP_Error(
					'source_event_commit_uncertain',
					'uncertain',
					array(
						'status'      => 503,
						'retryable'   => true,
						'fingerprint' => $committed,
					)
				);
			}
		);
		$changes = array( 'ticket_url' => 'https://tickets.example/retry' );
		$this->assertErrorCode( 'source_event_commit_uncertain', $this->reconcile( $booking, $changes ) );
		$this->assertErrorCode( 'booking_event_sync_pending', $this->reconcile( $booking, array( 'performer' => 'different' ) ) );
		$this->assertSame( 'no_change', $this->reconcile( $booking, $changes )['status'] );
		$this->assertCount( 1, $this->updates() );
		$this->assertSame( $committed, ( new BookingActivityRepository() )->latest_event_snapshot( $booking['id'] )['fingerprint'] );
	}

	public function test_cancellation_uses_lifecycle_suppression_and_marketing_repair(): void {
		$booking = $this->converted_booking();
		$this->reject_activity( 'event_marketing_change_signaled' );
		$error = $this->assertErrorCode( 'booking_activity_write_failed', $this->reconcile( $booking, array( 'cancelled' => true ) ) );
		$this->assertTrue( $error->get_error_data()['booking_committed'] );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'status_changed' ) );
		$this->clear_interceptors();
		$this->assertSame( 'succeeded', $this->reconcile( $booking, array( 'cancelled' => true ) )['status'] );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'status_changed' ) );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'event_marketing_change_signaled' ) );
	}

	public function test_manual_non_authoritative_edit_refreshes_fingerprint_and_retries_once(): void {
		$booking = $this->converted_booking();
		wp_update_post(
			array(
				'ID'         => $booking['event_id'],
				'post_title' => 'Manual public title',
			)
		);
		$result = $this->reconcile( $booking, array( 'ticket_url' => 'https://tickets.example/manual-safe' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'succeeded', $result['status'] );
		$this->assertCount( 2, $this->updates() );
		$this->assertNotSame( $this->updates()[0]['expected_fingerprint'], $this->updates()[1]['expected_fingerprint'] );
		$this->assertSame( 'https://tickets.example/manual-safe', $this->event_attributes( $booking['event_id'] )['ticketUrl'] );
		$this->assertSame( 'Manual public title', get_post( $booking['event_id'] )->post_title );
	}

	public function test_post_update_verification_retry_preserves_returned_fingerprint(): void {
		$booking     = $this->converted_booking();
		$fingerprint = '';
		$this->around_ability(
			self::UPDATE,
			static function ( array $input, callable $real ) use ( $booking, &$fingerprint ): array {
				$result      = $real( $input );
				$fingerprint = $result['fingerprint'];
				wp_set_object_terms( $booking['event_id'], array(), 'venue' );
				return $result;
			}
		);
		$changes = array( 'ticket_url' => 'https://tickets.example/verified-later' );
		$this->assertErrorCode( 'booking_event_venue_invalid', $this->reconcile( $booking, $changes ) );
		wp_set_object_terms( $booking['event_id'], array( $this->venue_id ), 'venue' );

		$this->assertSame( 'no_change', $this->reconcile( $booking, $changes )['status'] );
		$this->assertCount( 1, $this->updates() );
		$this->assertSame( $fingerprint, ( new BookingActivityRepository() )->latest_event_snapshot( $booking['id'] )['fingerprint'] );
	}

	public function test_venue_lock_race_releases_and_reacquires_actual_old_venue(): void {
		$booking = $this->converted_booking();
		$raced   = $this->other_venue();
		$this->before_query( '/^SELECT GET_LOCK\(/', fn() => $this->set_booking( $booking['id'], array( 'venue_term_id' => $raced ) ) );
		$this->queries = array();
		$this->assertErrorCode( 'booking_event_sync_changes_invalid', $this->reconcile( $booking, array( 'unsupported' => true ) ) );
		$locks = array_map( static fn( int $venue_id ): string => BookingHoldRepository::venue_lock_name( $venue_id ), array( $this->venue_id, $raced ) );
		$this->assertSame( $locks, $this->lock_names() );
		$this->assertSame( $locks, $this->lock_names( 'RELEASE_LOCK' ) );
		$sequence = array();
		foreach ( $this->queries as $query ) {
			if ( preg_match( '/^SELECT (GET|RELEASE)_LOCK\(/', $query, $match ) ) {
				$sequence[] = $match[1];
			}
		}
		$this->assertSame( array( 'GET', 'RELEASE', 'GET', 'RELEASE' ), $sequence );
	}

	public function test_marketing_delivery_replays_after_delivery_marker_failure(): void {
		$booking = $this->converted_booking();
		$calls   = 0;
		add_action(
			'extrachill_events_booking_event_changed',
			static function () use ( &$calls ): void {
				++$calls;
			}
		);
		$this->reject_activity( 'event_marketing_change_delivered' );
		$changes = array( 'ticket_url' => 'https://tickets.example/replay-marketing' );
		$this->assertErrorCode( 'booking_activity_write_failed', $this->reconcile( $booking, $changes ) );
		$this->clear_interceptors();
		$this->assertSame( 'succeeded', $this->reconcile( $booking, $changes )['status'] );
		$this->assertSame( 2, $calls );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'event_marketing_change_delivered' ) );
	}
}

<?php
/**
 * Registered booking inquiry and venue-operator abilities.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Abilities\VenueBookingAbilities;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamCapabilities;

require_once __DIR__ . '/BookingStateTestCase.php';

/** Proves the abilities keep strict schemas, hide private fields and authorize the exact venue. */
final class VenueBookingAbilitiesTest extends BookingStateTestCase {
	private const NAMES = array(
		'extrachill/create-booking-inquiry',
		'extrachill/check-booking-availability',
		'extrachill/list-venue-bookings',
		'extrachill/get-venue-booking',
		'extrachill/get-venue-booking-activity',
		'extrachill/transition-venue-booking',
		'extrachill/bind-venue-booking-artist',
	);

	public function set_up(): void {
		// Admission refuses to run anywhere but the Events site. Core's tear_down() switches back.
		switch_to_blog( 7 );
		parent::set_up();
	}

	public function test_registered_contracts_are_strict_and_hide_public_intake_from_rest(): void {
		$callback   = new ReflectionProperty( WP_Ability::class, 'execute_callback' );
		$registered = array_filter(
			wp_get_abilities(),
			static function ( WP_Ability $ability ) use ( $callback ): bool {
				$execute = $callback->getValue( $ability );
				return is_array( $execute ) && $execute[0] instanceof VenueBookingAbilities;
			}
		);
		$this->assertEqualsCanonicalizing( self::NAMES, array_map( static fn( WP_Ability $ability ): string => $ability->get_name(), array_values( $registered ) ) );

		foreach ( self::NAMES as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'], $name );
			$this->assertFalse( $ability->get_output_schema()['additionalProperties'] ?? false, $name );
			$public = in_array( $name, array( 'extrachill/create-booking-inquiry', 'extrachill/check-booking-availability' ), true );
			$this->assertSame( ! $public, $ability->get_meta()['show_in_rest'], $name );
		}
		foreach ( array( 'extrachill/check-booking-availability', 'extrachill/get-venue-booking-activity' ) as $name ) {
			$this->assertTrue( wp_get_ability( $name )->get_meta()['annotations']['readonly'], $name );
		}
		// Reading a booking expires its lapsed holds.
		foreach ( array( 'extrachill/list-venue-bookings', 'extrachill/get-venue-booking' ) as $name ) {
			$annotations = wp_get_ability( $name )->get_meta()['annotations'];
			$this->assertFalse( $annotations['readonly'], $name );
			$this->assertTrue( $annotations['idempotent'], $name );
			$this->assertFalse( $annotations['destructive'], $name );
		}

		foreach (
			array(
				'extrachill/create-booking-inquiry'        => array( 'idempotency_key', 'venue_term_id', 'intake' ),
				'extrachill/check-booking-availability'    => array( 'venue_term_id', 'requested_space_key', 'requested_start_at', 'requested_end_at' ),
				'extrachill/list-venue-bookings'           => array( 'venue_term_id' ),
				'extrachill/transition-venue-booking'      => array( 'booking_id', 'to_status', 'expected_version' ),
				'extrachill/bind-venue-booking-artist'     => array( 'booking_id', 'expected_version' ),
			) as $name => $required
		) {
			$this->assertSame( $required, wp_get_ability( $name )->get_input_schema()['required'], $name );
		}
		$this->assertSame( BookingLifecycle::STATUSES, wp_get_ability( 'extrachill/transition-venue-booking' )->get_input_schema()['properties']['to_status']['enum'] );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'submitted_at' ), wp_get_ability( 'extrachill/create-booking-inquiry' )->get_output_schema()['required'] );
		$attachments = wp_get_ability( 'extrachill/create-booking-inquiry' )->get_input_schema()['properties']['attachments'];
		$this->assertSame( 5, $attachments['maxItems'] );
		$this->assertSame( array( 'name', 'tmp_name', 'error', 'size', 'purpose' ), $attachments['items']['required'] );
		$this->assertFalse( $attachments['items']['additionalProperties'] );
	}

	public function test_inquiry_receipt_is_minimal_and_stable_after_the_booking_changes(): void {
		global $wpdb;
		$ability = wp_get_ability( 'extrachill/create-booking-inquiry' );
		$input   = array(
			'idempotency_key' => 'public-receipt',
			'venue_term_id'   => $this->venue_id,
			'intake'          => array(),
			'artist_name'     => 'Private Band',
			'contact_email'   => 'private@example.com',
		);
		$receipt = $ability->execute( $input );
		$this->assertNotWPError( $receipt );
		$this->assertSame( array( 'public_id', 'venue_term_id', 'submitted_at' ), array_keys( $receipt ) );

		$booking_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE public_id = %s', BookingSchema::bookings_table(), $receipt['public_id'] ) ); // phpcs:ignore WordPress.DB -- Test inspection of a production-owned table.
		$this->assertSame( 'private@example.com', $this->stored_booking( $booking_id )['contact_email'] );
		$this->set_booking(
			$booking_id,
			array(
				'status'        => 'under_review',
				'contact_email' => 'changed@example.com',
			)
		);
		$this->assertSame( $receipt, $ability->execute( $input ) );
	}

	public function test_activity_projection_drops_private_fields_and_reports_the_settled_sync(): void {
		$booking = $this->booking();
		$this->append( $booking['id'], 'inquiry_submitted', 'private-provider-reference', array( 'actor_id' => $this->actor_id ) );
		$this->append( $booking['id'], 'marketing_operation_submitted', 'excluded-private-reference', array( 'channel' => 'provider' ) );
		// More rows than one page, so exclusion has to happen in the query.
		for ( $excluded = 0; $excluded < 205; ++$excluded ) {
			$this->append( $booking['id'], 'settlement_finalized', 'excluded-settlement-' . $excluded );
		}
		$ability  = wp_get_ability( 'extrachill/get-venue-booking-activity' );
		$activity = $ability->execute( array( 'booking_id' => $booking['id'] ) );
		$this->assertNotWPError( $activity );
		$this->assertSame( array( 'inquiry_submitted' ), array_column( $activity['activity'], 'kind' ) );
		$this->assertSame( array( 'id', 'kind', 'occurred_at', 'actor' ), array_keys( $activity['activity'][0] ) );
		$this->assertStringNotContainsString( 'private-provider-reference', wp_json_encode( $activity ) );
		$this->assertSame( 'none', $activity['conversion']['status'] );
		$this->assertSame( 'none', $activity['sync']['status'] );

		$start = $this->append( $booking['id'], 'event_sync_started' );
		$this->append( $booking['id'], 'event_sync_retryable', (string) $start['id'], array( 'payload' => array( 'code' => 'upstream_timeout' ) ) );
		$this->append( $booking['id'], 'event_sync_succeeded', (string) $start['id'], array( 'payload' => array( 'code' => 'updated' ) ) );
		$settled = $ability->execute( array( 'booking_id' => $booking['id'] ) );
		$this->assertSame( 'succeeded', $settled['sync']['status'] );
		$this->assertFalse( $settled['sync']['retryable'] );
	}

	public function test_operator_projection_omits_admission_internals(): void {
		$inquiry   = ( new BookingLifecycle() )->reserve_inquiry(
			array(
				'idempotency_key' => 'private-key',
				'venue_term_id'   => $this->venue_id,
				'artist_name'     => 'Private Band',
				'intake'          => array(),
			),
			null,
			array(),
			wp_generate_uuid4()
		);
		$internals = array( 'inquiry_idempotency_key', 'inquiry_request_hash', 'admission_owner_token' );
		$presented = ( new VenueBookingAbilities() )->present( $inquiry );
		$this->assertSame( $inquiry['id'], $presented['id'] );
		foreach ( $internals as $field ) {
			$this->assertNotEmpty( $inquiry[ $field ], $field );
			$this->assertArrayNotHasKey( $field, $presented );
		}
	}

	public function test_booking_permission_checks_the_exact_venue_and_never_a_guessed_one(): void {
		$checked   = array();
		$abilities = new VenueBookingAbilities(
			null,
			null,
			static function ( string $capability, int $venue_id ) use ( &$checked ) {
				$checked[] = $venue_id;
				return TeamCapabilities::authorize( $capability, $venue_id );
			}
		);
		$booking   = $this->booking();
		$this->assertTrue( $abilities->can_access_booking( array( 'booking_id' => $booking['id'] ) ) );
		$this->assertSame( array( $this->venue_id ), $checked );
		$this->assertErrorCode( 'venue_action_forbidden', $abilities->can_access_booking( array( 'booking_id' => $booking['id'] + 999 ) ) );
		$this->assertSame( array( $this->venue_id ), $checked, 'Missing bookings must not reach authorization with a guessed venue.' );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertErrorCode( 'venue_action_forbidden', $abilities->can_access_booking( array( 'booking_id' => $booking['id'] ) ) );
	}

	/** Record one activity on a booking. */
	private function append( int $booking_id, string $kind, ?string $external_id = null, array $data = array() ): array {
		$activity = ( new BookingActivityRepository() )->append(
			array_merge(
				array(
					'booking_id'  => $booking_id,
					'kind'        => $kind,
					'actor_type'  => 'user',
					'external_id' => $external_id,
				),
				$data
			)
		);
		$this->assertIsArray( $activity );
		return $activity;
	}
}

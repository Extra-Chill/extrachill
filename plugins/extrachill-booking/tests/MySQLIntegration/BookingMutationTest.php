<?php
/**
 * Booking intake, production, deal, and performance changes on real booking tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

require_once __DIR__ . '/BookingStateTestCase.php';

use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingHoldRepository;
use ExtraChillEvents\Core\BookingLifecycle;
use ExtraChillEvents\Core\BookingMutationService;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueBookingConfig;

/** Covers the venue team's booking edits: allowed statuses, validation, races and failures. */
final class BookingMutationTest extends BookingStateTestCase {
	private function full_deal( array $overrides = array() ): array {
		return $this->deal(
			array_merge(
				array(
					'revenue_share_basis_points' => 1500,
					'capacity'                   => 300,
					'advance_ticket_price_cents' => 2000,
					'door_ticket_price_cents'    => 2500,
					'ticket_fee_cents'           => 300,
					'tickets_on_sale_at'         => '2030-01-01 15:00:00',
					'ticket_url'                 => 'https://tickets.example.com/test-band',
					'additional_terms'           => 'Merch is 100% artist.',
				),
				$overrides
			)
		);
	}

	private function production(): array {
		return array(
			'version'              => 1,
			'support_requirements' => array( 'Local opener' ),
			'support_offers'       => array( 'House drums' ),
			'production_notes'     => 'Six inputs.',
		);
	}

	public function test_schema_and_public_inquiry_separate_requested_from_authoritative_fields(): void {
		$this->assertSame( '16', BookingSchema::SCHEMA_VERSION );
		$this->assertTrue( BookingSchema::install() );
		global $wpdb;
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . BookingSchema::bookings_table() );
		foreach ( array( 'requested_space_key', 'performance_start_at', 'performance_end_at', 'production_payload', 'confirmed_deal_payload' ) as $column ) {
			$this->assertContains( $column, $columns );
		}
		$index = $wpdb->get_results( 'SHOW INDEX FROM ' . BookingSchema::bookings_table() . " WHERE Key_name = 'venue_performance_start'", ARRAY_A );
		$this->assertSame( array( 'venue_term_id', 'performance_start_at' ), array_column( $index, 'Column_name' ) );

		$lifecycle = new BookingLifecycle();
		$created   = $lifecycle->create_inquiry(
			array(
				'idempotency_key'      => 'separation',
				'venue_term_id'        => $this->venue_id,
				'artist_name'          => 'Band',
				'intake'               => array(),
				'requested_space_key'  => 'patio',
				'requested_start_at'   => '2030-02-01 20:00:00',
				'requested_end_at'     => '2030-02-01 23:00:00',
				'space_key'            => 'main-room',
				'performance_start_at' => '2030-03-01 20:00:00',
				'performance_end_at'   => '2030-03-01 23:00:00',
				'deal'                 => $this->full_deal(),
			)
		);
		$this->assertSame( 'patio', $created['requested_space_key'] );
		$this->assertNull( $created['space_key'] );
		$this->assertNull( $created['performance_start_at'] );
		$this->assertNull( $created['deal'] );
	}

	public function test_intake_status_matrix_null_clearing_noop_stale_and_private_activity(): void {
		$service = new BookingMutationService();
		foreach ( array( 'submitted', 'needs_info', 'under_review', 'negotiating' ) as $status ) {
			$booking = $this->booking( array( 'contact_phone' => '843-555-0100' ), $status );
			$result  = $service->correct_intake(
				$booking['id'],
				1,
				array(
					'contact_phone'       => null,
					'requested_space_key' => ' Patio ',
				),
				$this->actor_id
			);
			$this->assertNull( $result['contact_phone'], $status );
			$this->assertSame( 'patio', $result['requested_space_key'], $status );
			$this->assertSame( 2, $result['version'], $status );
			$activity = ( new BookingActivityRepository() )->list_for_booking( $booking['id'] )[0];
			$this->assertSame( 'intake_corrected', $activity['kind'] );
			$this->assertSame( $this->actor_id, $activity['actor_id'] );
			$this->assertArrayHasKey( 'before', $activity['payload']['data'] );
			$this->assertErrorCode( 'booking_version_conflict', $service->correct_intake( $booking['id'], 1, array( 'contact_name' => 'Stale' ), $this->actor_id ) );
			$noop = $service->correct_intake( $booking['id'], 2, array( 'requested_space_key' => 'patio' ), $this->actor_id );
			$this->assertSame( 2, $noop['version'] );
		}
		foreach ( array( 'held', 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$booking = $this->booking( array(), $status );
			$this->assertErrorCode( 'booking_mutation_status_forbidden', $service->correct_intake( $booking['id'], 1, array( 'contact_name' => 'No' ), $this->actor_id ), $status );
		}
		$this->assertErrorCode( 'booking_intake_correction_required', $service->correct_intake( 1, 1, array(), $this->actor_id ) );
	}

	public function test_intake_ranges_validate_final_values_and_activity_failure_rolls_back(): void {
		$service = new BookingMutationService();
		$booking = $this->booking(
			array(
				'requested_start_at' => '2030-02-01 20:00:00',
				'requested_end_at'   => '2030-02-01 23:00:00',
			),
			'under_review'
		);
		$this->assertErrorCode( 'invalid_booking_date_range', $service->correct_intake( $booking['id'], 1, array( 'requested_end_at' => '2030-02-01 19:00:00' ), $this->actor_id ) );
		$this->assertErrorCode( 'invalid_booking_datetime', $service->correct_intake( $booking['id'], 1, array( 'requested_start_at' => 'tomorrow' ), $this->actor_id ) );
		$this->fail_query( '/^INSERT INTO `' . preg_quote( BookingSchema::activity_table(), '/' ) . '`/' );
		$result = $service->correct_intake( $booking['id'], 1, array( 'contact_name' => 'Changed' ), $this->actor_id );
		$this->assertErrorCode( 'booking_activity_write_failed', $result );
		$this->assertNull( ( new BookingRepository() )->get( $booking['id'] )['contact_name'] );
		$this->assertSame( 1, ( new BookingRepository() )->get( $booking['id'] )['version'] );
	}

	public function test_production_and_deal_contracts_statuses_bounds_and_noops(): void {
		$service = new BookingMutationService();
		foreach ( array( 'under_review', 'negotiating', 'held' ) as $status ) {
			$booking = $this->booking( array(), $status );
			$result  = $service->update_production( $booking['id'], 1, $this->production(), $this->actor_id );
			$this->assertSame( $this->production(), $result['production']['data'], $status );
			$this->assertSame( 2, $result['version'] );
			$this->assertSame( 2, $service->update_production( $booking['id'], 2, $this->production(), $this->actor_id )['version'] );
		}
		$this->assertErrorCode( 'invalid_booking_production', BookingMutationService::normalize_production_document( array( 'version' => 1 ) ) );
		$this->assertErrorCode( 'invalid_booking_production', BookingMutationService::normalize_production_document( array( 'version' => 1, 'support_requirements' => array(), 'support_offers' => array() ) ) );
		$this->assertErrorCode( 'invalid_booking_production', BookingMutationService::normalize_production_document( array( 'version' => 1, 'support_requirements' => array( 7 ), 'support_offers' => array(), 'production_notes' => null ) ) );
		$this->assertErrorCode(
			'invalid_booking_production',
			BookingMutationService::normalize_production_document(
				array(
					'version'              => 1,
					'support_requirements' => array_fill( 0, 51, 'x' ),
					'support_offers'       => array(),
					'production_notes'     => null,
				)
			)
		);
		foreach ( array( 'submitted', 'needs_info', 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$booking = $this->booking( array(), $status );
			$this->assertErrorCode( 'booking_mutation_status_forbidden', $service->update_production( $booking['id'], 1, $this->production(), $this->actor_id ), $status );
		}

		foreach ( array( 'negotiating', 'held' ) as $status ) {
			$booking = $this->booking( array(), $status );
			$result  = $service->update_deal( $booking['id'], 1, $this->full_deal(), $this->actor_id );
			$this->assertSame( $this->full_deal(), $result['deal']['data'], $status );
			$this->assertSame( 'deal_draft_updated', ( new BookingActivityRepository() )->list_for_booking( $booking['id'] )[0]['kind'] );
		}
		foreach ( array( 'submitted', 'needs_info', 'under_review', 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$booking = $this->booking( array(), $status );
			$this->assertErrorCode( 'booking_mutation_status_forbidden', $service->update_deal( $booking['id'], 1, $this->full_deal(), $this->actor_id ), $status );
		}
		foreach ( array( array( 'revenue_share_basis_points' => 10001 ), array( 'currency' => 'US1' ), array( 'capacity' => 0 ), array( 'guarantee_cents' => -1 ), array( 'tickets_on_sale_at' => 'soon' ), array( 'ticket_url' => 'javascript:alert(1)' ) ) as $invalid ) {
			$this->assertErrorCode( 'invalid_booking_deal', BookingMutationService::normalize_deal_document( $this->full_deal( $invalid ) ) );
		}
		$this->assertErrorCode( 'invalid_booking_deal', BookingMutationService::normalize_deal_document( $this->full_deal( array( 'currency' => 123 ) ) ) );
		$this->assertErrorCode( 'invalid_booking_deal', ( new BookingRepository() )->create( array( 'venue_term_id' => $this->venue_id, 'artist_name' => 'Bad Deal', 'intake' => array(), 'deal' => array( 'version' => 1 ) ) ) );
	}

	public function test_document_object_order_does_not_create_false_revisions(): void {
		$service = new BookingMutationService();
		$booking = $this->booking( array( 'intake' => array( 'nested' => array( 'one' => 1, 'two' => 2 ) ) ), 'under_review' );
		$noop    = $service->correct_intake( $booking['id'], 1, array( 'intake' => array( 'nested' => array( 'two' => 2, 'one' => 1 ) ) ), $this->actor_id );
		$this->assertSame( 1, $noop['version'] );
		$this->assertSame( array(), ( new BookingActivityRepository() )->list_for_booking( $booking['id'] ) );

		$deal = $this->full_deal();
		$reordered = array_reverse( $deal, true );
		$this->assertTrue( BookingMutationService::documents_equal( BookingMutationService::normalize_deal_document( $reordered ), $reordered ) );
	}

	public function test_locked_reauthorization_and_transaction_failures_are_explicit(): void {
		$service = new BookingMutationService();
		$booking = $this->booking( array(), 'negotiating' );
		$this->revoke_before_next_transaction();
		$this->assertErrorCode( 'venue_action_forbidden', $service->update_deal( $booking['id'], 1, $this->full_deal(), $this->actor_id ) );
		$this->assertSame( 1, $this->sent( '/^START TRANSACTION$/' ), 'Access was lost after the early check, so only the locked check can refuse.' );
		$this->assertSame( 1, $this->stored_booking( $booking['id'] )['version'] );

		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );
		$this->lose_next_commit_acknowledgement();
		$rollbacks = $this->sent( '/^ROLLBACK$/' );
		$this->assertErrorCode( 'booking_mutation_transaction_commit_uncertain', $service->update_production( $booking['id'], 1, $this->production(), $this->actor_id ) );
		$this->assertSame( $rollbacks, $this->sent( '/^ROLLBACK$/' ), 'A commit that may have landed is never rolled back.' );
	}

	public function test_performance_selection_checks_config_conflicts_and_own_alternatives(): void {
		$service = new BookingMutationService();
		foreach ( array( 'under_review', 'negotiating' ) as $status ) {
			$candidate = $this->booking( array(), $status );
			$result    = $service->select_performance( $candidate['id'], 1, 'patio', '2033-04-01 20:00:00', '2033-04-01 23:00:00', $this->actor_id );
			$this->assertSame( 'patio', $result['space_key'], $status );
		}
		foreach ( array( 'submitted', 'needs_info', 'held', 'confirmed', 'declined', 'withdrawn', 'cancelled', 'completed' ) as $status ) {
			$candidate = $this->booking( array(), $status );
			$result    = $service->select_performance( $candidate['id'], 1, 'patio', '2033-05-01 20:00:00', '2033-05-01 23:00:00', $this->actor_id );
			$this->assertErrorCode( 'booking_performance_status_forbidden', $result, $status );
		}
		$booking  = $this->booking( array(), 'under_review' );
		$selected = $service->select_performance( $booking['id'], 1, 'main-room', '2030-04-01 20:00:00', '2030-04-01 23:00:00', $this->actor_id );
		$this->assertSame( 'main-room', $selected['space_key'] );
		$this->assertSame( 2, $selected['version'] );
		$this->assertSame( 2, $service->select_performance( $booking['id'], 2, 'main-room', '2030-04-01 20:00:00', '2030-04-01 23:00:00', $this->actor_id )['version'] );
		$this->assertErrorCode( 'booking_performance_space_invalid', $service->select_performance( $booking['id'], 2, 'closet', '2030-04-02 20:00:00', '2030-04-02 23:00:00', $this->actor_id ) );
		$this->assertErrorCode( 'invalid_booking_performance', $service->select_performance( $booking['id'], 2, 'main-room', '2030-04-02 23:00:00', '2030-04-02 20:00:00', $this->actor_id ) );
		$spaces = get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true )['spaces'];
		$this->before_query(
			'/^SELECT GET_LOCK\(\'' . preg_quote( BookingHoldRepository::venue_lock_name( $this->venue_id ), '/' ) . '/',
			fn() => $this->configure(
				array(
					'spaces' => array(
						array(
							'key'        => 'patio',
							'name'       => 'Patio',
							'is_default' => true,
						),
					),
				)
			)
		);
		$this->assertErrorCode( 'booking_performance_space_invalid', $service->select_performance( $booking['id'], 2, 'main-room', '2030-04-03 20:00:00', '2030-04-03 23:00:00', $this->actor_id ), 'The configured space is reread under the venue lock.' );
		$this->configure( array( 'spaces' => $spaces ) );

		$other = $this->booking(
			array(
				'space_key'            => 'main-room',
				'performance_start_at' => '2030-05-01 20:00:00',
				'performance_end_at'   => '2030-05-01 23:00:00',
			),
			'negotiating'
		);
		$holds = $this->holds();
		$hold  = $holds->create( $other['id'], 1, $this->actor_id );
		$this->assertErrorCode( 'booking_time_conflict', $service->select_performance( $booking['id'], 2, 'main-room', '2030-05-01 21:00:00', '2030-05-01 22:00:00', $this->actor_id ) );
		$this->assertSame( 1, $GLOBALS['wpdb']->update( BookingSchema::holds_table(), array( 'booking_id' => $booking['id'] ), array( 'id' => $hold['hold']['id'] ) ) );
		$this->assertSame( 3, $service->select_performance( $booking['id'], 2, 'main-room', '2030-05-01 21:00:00', '2030-05-01 22:00:00', $this->actor_id )['version'], 'Own alternative holds are excluded.' );

		$this->set_booking( $booking['id'], array( 'status' => 'held' ) );
		$this->assertErrorCode( 'booking_performance_status_forbidden', $service->select_performance( $booking['id'], 3, 'patio', '2030-06-01 20:00:00', '2030-06-01 23:00:00', $this->actor_id ) );
	}

	public function test_confirmation_freezes_exact_draft_and_rejects_later_mutations(): void {
		$holds     = $this->holds();
		$service   = new BookingMutationService();
		$lifecycle = new BookingLifecycle();
		$booking   = $this->booking(
			array(
				'space_key'            => 'main-room',
				'performance_start_at' => '2030-07-01 20:00:00',
				'performance_end_at'   => '2030-07-01 23:00:00',
			),
			'negotiating'
		);
		$draft         = $service->update_deal( $booking['id'], 1, $this->full_deal(), $this->actor_id );
		$hold          = $holds->create( $booking['id'], 2, $this->actor_id );
		$held          = $lifecycle->transition( $booking['id'], 'held', 3, $this->actor_id );
		$confirmed     = $lifecycle->transition( $booking['id'], 'confirmed', $held['version'], $this->actor_id, 'Approved' );
		$this->assertSame( $draft['deal'], $confirmed['confirmed_deal'] );
		$this->assertSame( $draft['deal'], ( new BookingRepository() )->get( $booking['id'] )['confirmed_deal'] );
		$this->assertSame( 'converted', $holds->get( $hold['hold']['id'] )['status'] );
		$confirmations = array_values( array_filter( ( new BookingActivityRepository() )->list_for_booking( $booking['id'] ), static fn( array $activity ): bool => 'deal_confirmed' === $activity['kind'] ) );
		$this->assertCount( 1, $confirmations );
		$this->assertSame( $draft['deal'], $confirmations[0]['payload']['data']['confirmed_deal'] );
		$this->assertErrorCode( 'booking_mutation_status_forbidden', $service->update_deal( $booking['id'], $confirmed['version'], $this->full_deal( array( 'guarantee_cents' => 200000 ) ), $this->actor_id ) );
		$this->assertErrorCode( 'booking_performance_status_forbidden', $service->select_performance( $booking['id'], $confirmed['version'], 'patio', '2030-07-02 20:00:00', '2030-07-02 23:00:00', $this->actor_id ) );
	}

	public function test_mutation_abilities_are_strict_visible_scoped_and_private_receipt_stays_small(): void {
		foreach ( array( 'extrachill/correct-venue-booking-intake', 'extrachill/select-venue-booking-performance', 'extrachill/update-venue-booking-production', 'extrachill/update-venue-booking-deal' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertInstanceOf( WP_Ability::class, $ability, $name );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'] );
			$this->assertFalse( $ability->get_output_schema()['additionalProperties'] );
		}
		$ability = wp_get_ability( 'extrachill/update-venue-booking-deal' );
		$this->assertSame( array( 'booking_id', 'expected_version', 'deal' ), $ability->get_input_schema()['required'] );
		$input = array(
			'booking_id'       => 999999,
			'expected_version' => 1,
			'deal'             => $this->full_deal(),
		);
		$this->assertErrorCode( 'venue_action_forbidden', $ability->check_permissions( $input ), 'A booking that does not exist is indistinguishable from a forbidden one.' );
		$input['booking_id'] = $this->booking( array(), 'negotiating' )['id'];
		$this->assertTrue( $ability->check_permissions( $input ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertErrorCode( 'venue_action_forbidden', $ability->check_permissions( $input ) );
	}
}

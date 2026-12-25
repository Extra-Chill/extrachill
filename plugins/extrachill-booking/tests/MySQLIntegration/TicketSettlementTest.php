<?php
/**
 * Ticket-sales evidence and frozen commissions in real settlement tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Tests inspect and tamper with disposable settlement rows directly.

use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TeamCapabilities;
use ExtraChillEvents\Core\TicketReconciliationService;
use ExtraChillEvents\Core\TicketSettlementService;
use ExtraChillEvents\Core\VenueMembershipRepository;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingSettlementFixtures.php';

/** Covers immutable evidence, deterministic amounts, and one frozen settlement per booking. */
final class TicketSettlementTest extends BookingStateTestCase {
	use BookingSettlementFixtures;

	private TicketSettlementService $service;
	private ?array $rest_requests = null;

	public function set_up(): void {
		parent::set_up();
		$this->service       = new TicketSettlementService();
		$this->rest_requests = $GLOBALS['ec_cross_site_active_rest_requests'] ?? null;
	}

	public function tear_down(): void {
		$GLOBALS['ec_cross_site_active_rest_requests'] = $this->rest_requests;
		parent::tear_down();
	}

	/**
	 * Only a request Shop signed for this operation may record checkout sales.
	 *
	 * @group host-sibling-plugins-gap
	 */
	public function test_checkout_authority_no_booking_recording_and_refund_replays(): void {
		$event_id = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
		$booking  = $this->booking();
		$input    = array(
			'event_id'           => $event_id,
			'external_report_id' => 'cs_paid',
			'order_reference'    => 'cs_paid',
			'period_start'       => '2026-01-01 12:00:00',
			'currency'           => 'usd',
			'tickets_sold'       => 2,
			'gross_minor'        => 2100,
			'fees_minor'         => 200,
		);
		$this->assertErrorCode( 'ticket_service_required', $this->service->record_checkout( $input ) );
		$this->sign_shop_request( 'issue-ticket-passes', array( 'scope' => 'extrachill/events:other' ) );
		$this->assertErrorCode( 'ticket_service_required', $this->service->record_checkout( $input ) );

		$this->sign_shop_request( 'record-checkout-ticket-sales' );
		$this->assertSame( array( 'recorded' => false ), $this->service->record_checkout( $input ) );
		$this->assertNotWPError( ( new BookingRepository() )->claim_event( $booking['id'], $event_id, $booking['version'] ) );
		$this->assertSame( array( 'recorded' => true ), $this->service->record_checkout( $input ) );
		$this->assertSame( array( 'recorded' => true ), $this->service->record_checkout( $input ) );
		$refund = array_merge(
			$input,
			array(
				'external_report_id' => 're_paid',
				'tickets_sold'       => -2,
				'gross_minor'        => -2100,
				'fees_minor'         => -200,
			)
		);
		$this->assertSame( array( 'recorded' => true ), $this->service->record_checkout( $refund ) );
		$this->assertSame( array( 'recorded' => true ), $this->service->record_checkout( $refund ) );

		$reports = $this->service->list_sales( $booking['id'], $this->actor_id );
		$this->assertSame( array( 1900, -1900 ), array_column( $reports, 'net_minor' ) );
		$this->assertSame( array( 0, 0 ), array_column( $reports, 'tax_minor' ) );
		$stored = $this->rows( BookingSchema::sales_reports_table(), $booking['id'] );
		$this->assertSame( array( 'cs_paid', 're_paid' ), array_column( $stored, 'external_report_id' ) );
		$this->assertSame( array( 'extrachill_checkout', 'extrachill_checkout' ), array_column( $stored, 'source_type' ) );
		$this->assertSame( array( '2100', '-2100' ), array_column( $stored, 'gross_minor' ) );
		$this->assertTrue( ( new TicketReconciliationService() )->diagnostics( $booking['id'], $this->actor_id )['ready_for_settlement'] );

		$input['source_type'] = 'extrachill_checkout';
		$this->assertErrorCode( 'ticket_service_required', $this->service->record_sales( $input, $this->actor_id ) );
	}

	public function test_schema_installs_signed_evidence_and_frozen_settlement_contracts(): void {
		$this->assertTrue( BookingSchema::install() );
		$this->assertTrue( BookingSchema::health() );
		$sales = $this->columns( BookingSchema::sales_reports_table() );
		$this->assertMatchesRegularExpression( '/^bigint(\(20\))?$/', $sales['gross_minor'], 'Signed amounts must be storable.' );
		$this->assertMatchesRegularExpression( '/^bigint(\(20\))?$/', $sales['tickets_sold'] );
		$settlements = $this->columns( BookingSchema::settlements_table() );
		foreach ( array( 'booking_version', 'evidence_hash', 'integrity_hash', 'payment_reference' ) as $column ) {
			$this->assertArrayHasKey( $column, $settlements );
		}
		$this->assertTrue( $this->is_unique( BookingSchema::sales_reports_table(), 'provider_external_report' ) );
		$this->assertTrue( $this->is_unique( BookingSchema::settlements_table(), 'booking_id' ) );
	}

	public function test_reports_are_immutable_idempotent_and_corrected_by_signed_observations(): void {
		$booking = $this->linked_booking();
		$input   = $this->report_input( $booking, 'report-1' );
		$first   = $this->record( $input );
		$this->assertSame( $first['id'], $this->record( $input )['id'] );
		$this->assertCount( 1, $this->rows( BookingSchema::sales_reports_table(), $booking['id'] ) );
		$this->assertErrorCode( 'sales_report_idempotency_conflict', $this->service->record_sales( array_merge( $input, array( 'gross_minor' => 99999 ) ), $this->actor_id ) );
		$this->assertSame( '10001', $this->rows( BookingSchema::sales_reports_table(), $booking['id'] )[0]['gross_minor'] );

		$recorded = $this->record(
			array_merge(
				$this->report_input( $booking, 'report-1-correction' ),
				array(
					'corrects_report_id' => $first['id'],
					'tickets_sold'       => -1,
					'tickets_refunded'   => -1,
					'gross_minor'        => -1,
					'fees_minor'         => -20,
					'tax_minor'          => -10,
					'refunds_minor'      => -1000,
					'net_minor'          => -1000,
				)
			)
		);
		$this->assertSame( $first['id'], $recorded['corrects_report_id'] );
		$this->assertSame( -1, $recorded['gross_minor'] );
		$this->assertCount( 2, $this->service->list_sales( $booking['id'], $this->actor_id ) );
		$this->assertSame( array( '10001', '-1' ), array_column( $this->rows( BookingSchema::sales_reports_table(), $booking['id'] ), 'gross_minor' ) );
	}

	public function test_calculation_handles_refunds_corrections_currencies_and_rounding(): void {
		$booking = $this->linked_booking();
		$this->record( $this->report_input( $booking, 'usd-base' ) );
		$this->record(
			array_merge(
				$this->report_input( $booking, 'usd-correction' ),
				array(
					'gross_minor'      => -1,
					'net_minor'        => -1000,
					'tickets_sold'     => -1,
					'tickets_refunded' => 1,
					'refunds_minor'    => 1000,
				)
			)
		);
		$this->record( array_merge( $this->report_input( $booking, 'eur-report' ), array( 'currency' => 'EUR' ) ) );

		$gross = $this->preview( $booking['id'], array( 'adjustment_minor' => -25 ) );
		$this->assertSame( 10000, $gross['basis_amount_minor'] );
		$this->assertSame( 2000, $gross['share_amount_minor'] );
		$this->assertSame( 1975, $gross['amount_due_minor'] );
		$this->assertCount( 2, $gross['included_report_ids'], 'EUR evidence must never be mixed into a USD settlement.' );

		$net = $this->preview( $booking['id'], array( 'basis' => 'net_ticket_sales' ) );
		$this->assertSame( 7000, $net['basis_amount_minor'] );
		$this->assertSame( 1400, $net['amount_due_minor'] );
		$this->assertSame( array(), $this->rows( BookingSchema::settlements_table(), $booking['id'] ), 'A preview must not be stored.' );
		$this->assertSame( 1, TicketSettlementService::basis_points_amount( 1, 5000 ) );
		$this->assertSame( -1, TicketSettlementService::basis_points_amount( -1, 5000 ) );
		$this->assertSame( 1, TicketSettlementService::basis_points_amount( 2, 2500 ) );
		$this->assertErrorCode( 'settlement_amount_out_of_range', TicketSettlementService::basis_points_amount( PHP_INT_MIN, 1 ) );
	}

	public function test_evidence_hash_uses_content_fingerprints_and_detects_tampering(): void {
		$booking  = $this->linked_booking();
		$reports  = array( $this->record( $this->report_input( $booking, 'integrity-1' ) ), $this->record( $this->report_input( $booking, 'integrity-2' ) ) );
		$preview  = $this->preview( $booking['id'] );
		$source   = $this->rows( BookingSchema::ticket_sources_table(), $booking['id'] )[0];
		$expected = array();
		foreach ( $reports as $report ) {
			$expected[] = array(
				'id'           => $report['id'],
				'provenance'   => array(
					'attachment'                 => null,
					'ticket_source_id'           => (int) $source['id'],
					'ticket_source_request_hash' => $source['request_hash'],
				),
				'request_hash' => $report['request_hash'],
				'resolution'   => null,
			);
		}
		$this->assertSame( hash( 'sha256', wp_json_encode( $expected ) ), $preview['evidence_hash'] );

		$sales = BookingSchema::sales_reports_table();
		$this->change( $sales, $reports[0]['id'], array( 'gross_minor' => 999999 ) );
		$this->assertErrorCode( 'sales_report_integrity_failed', $this->calculate( $booking['id'] ) );
		$this->change( $sales, $reports[0]['id'], array( 'gross_minor' => $reports[0]['gross_minor'] ) );

		$settlement = $this->finalize( $preview );
		$this->change( $sales, $reports[0]['id'], array( 'gross_minor' => 999999 ) );
		$this->assertErrorCode( 'sales_report_integrity_failed', $this->service->finalize( $this->finalize_input( $preview ), $this->actor_id ) );
		$this->assertErrorCode( 'sales_report_integrity_failed', $this->void( $booking['id'], $preview['booking_version'] ) );
		$version = $this->complete( $booking['id'] );
		$this->assertErrorCode( 'sales_report_integrity_failed', $this->pay( $booking['id'], $version ) );

		$this->change( $sales, $reports[0]['id'], array( 'gross_minor' => $reports[0]['gross_minor'] ) );
		$this->change( BookingSchema::settlements_table(), $settlement['id'], array( 'evidence_hash' => str_repeat( '0', 64 ) ) );
		$this->assertErrorCode( 'settlement_integrity_failed', $this->service->finalize( $this->finalize_input( $preview ), $this->actor_id ) );
		$this->assertErrorCode( 'settlement_integrity_failed', $this->void( $booking['id'], $version ) );
		$stored = $this->stored_settlement( $booking['id'] );
		$this->assertSame( array( 'finalized', '1' ), array( $stored['status'], $stored['version'] ) );
	}

	public function test_formula_one_settlement_retry_and_terminal_transition_remain_compatible(): void {
		$booking = $this->linked_booking();
		$report  = $this->record( $this->report_input( $booking, 'legacy-formula' ) );
		$preview = $this->preview( $booking['id'] );
		$this->finalize( $preview );
		$this->store_legacy_settlement(
			$booking['id'],
			1,
			array(
				'id'           => $report['id'],
				'request_hash' => $report['request_hash'],
			)
		);

		$retry                    = $this->finalize_input( $preview );
		$retry['formula_version'] = 1;
		unset( $retry['expected_evidence_hash'] );
		$settlement = $this->service->finalize( $retry, $this->actor_id );
		$this->assertNotWPError( $settlement );
		$this->assertSame( 1, $settlement['formula_version'] );
		$voided = $this->void( $booking['id'], $booking['version'] );
		$this->assertNotWPError( $voided );
		$this->assertSame( 1, $voided['formula_version'] );
		$this->assertSame( 'void', $voided['status'] );
		$stored = $this->stored_settlement( $booking['id'] );
		$this->assertSame( array( '1', 'void' ), array( $stored['formula_version'], $stored['status'] ) );
	}

	public function test_formula_two_settlement_retry_remains_compatible(): void {
		$booking = $this->linked_booking();
		$report  = $this->record( $this->report_input( $booking, 'legacy-formula-two' ) );
		$preview = $this->preview( $booking['id'] );
		$this->finalize( $preview );
		$hash = $this->store_legacy_settlement(
			$booking['id'],
			2,
			array(
				'id'           => $report['id'],
				'request_hash' => $report['request_hash'],
				'resolution'   => null,
			)
		);

		$settlement = $this->service->finalize(
			array_merge(
				$this->finalize_input( $preview ),
				array(
					'formula_version'        => 2,
					'expected_evidence_hash' => $hash,
				)
			),
			$this->actor_id
		);
		$this->assertNotWPError( $settlement );
		$this->assertSame( 2, $settlement['formula_version'] );
	}

	public function test_frozen_financial_snapshot_tampering_fails_before_return_or_payment(): void {
		$booking = $this->linked_booking();
		$this->record( $this->report_input( $booking, 'financial-integrity' ) );
		$settlement = $this->finalize( $this->preview( $booking['id'] ) );
		$table      = BookingSchema::settlements_table();
		$mutations  = array(
			'amount_due_minor'   => $settlement['amount_due_minor'] + 1,
			'basis_amount_minor' => $settlement['basis_amount_minor'] + 1,
			'basis_points'       => $settlement['basis_points'] + 1,
			'basis'              => 'net_ticket_sales',
			'adjustment_minor'   => $settlement['adjustment_minor'] + 1,
			'formula_version'    => $settlement['formula_version'] + 1,
			'currency'           => 'EUR',
			'booking_version'    => $settlement['booking_version'] + 1,
		);
		foreach ( $mutations as $field => $tampered ) {
			$this->change( $table, $settlement['id'], array( $field => $tampered ) );
			$this->assertErrorCode( 'settlement_integrity_failed', $this->service->get( $booking['id'], $this->actor_id ), 'Tampered ' . $field . ' was returned.' );
			$this->change( $table, $settlement['id'], array( $field => $settlement[ $field ] ) );
		}
		$this->assertSame( $settlement, $this->service->get( $booking['id'], $this->actor_id ) );

		$version = $this->complete( $booking['id'] );
		$this->change( $table, $settlement['id'], array( 'amount_due_minor' => $settlement['amount_due_minor'] + 1 ) );
		$this->assertErrorCode( 'settlement_integrity_failed', $this->pay( $booking['id'], $version ) );
		$stored = $this->stored_settlement( $booking['id'] );
		$this->assertSame( 'finalized', $stored['status'] );
		$this->assertNull( $stored['payment_reference'] );
	}

	public function test_finalization_rejects_stale_evidence_and_freezes_formula_and_rate(): void {
		$booking = $this->linked_booking();
		$this->record( $this->report_input( $booking, 'first' ) );
		$preview = $this->preview( $booking['id'] );
		$this->record( $this->report_input( $booking, 'late' ) );
		$this->assertErrorCode( 'settlement_evidence_conflict', $this->service->finalize( $this->finalize_input( $preview ), $this->actor_id ) );

		$preview = $this->preview( $booking['id'] );
		$input   = $this->finalize_input( $preview );
		$this->assertErrorCode( 'settlement_formula_version_conflict', $this->service->finalize( array_merge( $input, array( 'formula_version' => 999 ) ), $this->actor_id ) );
		$this->assertSame( array(), $this->rows( BookingSchema::settlements_table(), $booking['id'] ) );
		$settlement = $this->finalize( $preview );
		$this->assertSame( 'finalized', $settlement['status'] );
		$this->assertSame( 2000, $settlement['basis_points'] );
		$this->assertSame( TicketSettlementService::FORMULA_VERSION, $settlement['formula_version'] );
		$this->assertSame( $preview['included_report_ids'], $settlement['included_report_ids'] );
		$stored = $this->stored_settlement( $booking['id'] );
		$this->assertSame( array( '20002', '4000' ), array( $stored['basis_amount_minor'], $stored['amount_due_minor'] ) );
		$this->assertSame( $settlement['id'], $this->finalize( $preview )['id'] );
		$changed_rate = array_merge( $input, array( 'basis_points' => 1500 ) );
		$this->assertErrorCode( 'settlement_already_finalized', $this->service->finalize( $changed_rate, $this->actor_id ) );

		$this->assertErrorCode( 'sales_report_settlement_frozen', $this->service->record_sales( $this->report_input( $booking, 'after-finalization' ), $this->actor_id ) );
		$this->assertSame( $settlement['id'], $this->finalize( $preview )['id'], 'A lost-response retry must ignore later evidence.' );
		$this->assertNotWPError( ( new BookingRepository() )->update( $booking['id'], array( 'artist_name' => 'Revised After Finalization' ), $preview['booking_version'] ) );
		$this->assertSame( $settlement['id'], $this->finalize( $preview )['id'], 'A lost-response retry must ignore later booking revisions.' );
		$this->assertErrorCode( 'settlement_already_finalized', $this->service->finalize( $changed_rate, $this->actor_id ), 'Changed terms must still conflict after later evidence and booking revisions.' );
		$frozen = $this->service->get( $booking['id'], $this->actor_id );
		$this->assertSame( $settlement['included_report_ids'], $frozen['included_report_ids'] );
		$this->assertSame( $settlement['amount_due_minor'], $frozen['amount_due_minor'] );
		$this->assertSame( array( $stored ), $this->rows( BookingSchema::settlements_table(), $booking['id'] ), 'Retries must not touch the frozen row.' );
	}

	public function test_stale_booking_and_terminal_payment_writes_are_rejected_and_audited(): void {
		$booking = $this->linked_booking();
		$this->record( $this->report_input( $booking, 'payment' ) );
		$preview = $this->preview( $booking['id'] );
		$this->assertNotWPError( ( new BookingRepository() )->update( $booking['id'], array( 'artist_name' => 'Changed Artist' ), $preview['booking_version'] ) );
		$this->assertErrorCode( 'settlement_booking_version_conflict', $this->service->finalize( $this->finalize_input( $preview ), $this->actor_id ) );

		$settlement = $this->finalize( $this->preview( $booking['id'] ) );
		$version    = $this->complete( $booking['id'] );
		$paid       = $this->pay( $booking['id'], $version, 1, 'ach-2026-001' );
		$this->assertNotWPError( $paid );
		$this->assertSame( 'paid', $paid['status'] );
		$this->assertSame( 2, $paid['version'] );
		$this->assertSame( $this->actor_id, $paid['paid_by_user_id'] );
		$this->assertSame( 'ach-2026-001', $paid['payment_reference'] );
		$this->assertNotNull( $paid['paid_at'] );
		$this->assertSame( $settlement['amount_due_minor'], $paid['amount_due_minor'] );
		$this->assertErrorCode( 'settlement_version_conflict', $this->pay( $booking['id'], $version, 1, 'duplicate' ) );
		$this->assertErrorCode( 'settlement_status_conflict', $this->void( $booking['id'], $version, 2 ) );
		$stored = $this->stored_settlement( $booking['id'] );
		$this->assertSame( array( 'paid', '2', 'ach-2026-001', null ), array( $stored['status'], $stored['version'], $stored['payment_reference'], $stored['voided_at'] ) );
		$kinds = array_count_values( $this->activity_kinds( $booking['id'] ) );
		$this->assertSame( 1, $kinds['booking_settlement_finalized'] );
		$this->assertSame( 1, $kinds['booking_settlement_paid'] );

		$booking = $this->linked_booking();
		$this->record( $this->report_input( $booking, 'void-evidence' ) );
		$preview = $this->preview( $booking['id'] );
		$this->finalize( $preview );
		$version = $preview['booking_version'] + 1;
		$this->set_booking( $booking['id'], array( 'version' => $version ) );
		$this->assertErrorCode( 'settlement_booking_version_conflict', $this->void( $booking['id'], $preview['booking_version'] ) );
		$voided = $this->void( $booking['id'], $version, 1, 'Certified report withdrawn.' );
		$this->assertNotWPError( $voided );
		$this->assertSame( 'void', $voided['status'] );
		$this->assertSame( $this->actor_id, $voided['voided_by_user_id'] );
		$this->assertSame( 'Certified report withdrawn.', $voided['void_reason'] );
		$this->assertNotNull( $voided['voided_at'] );
		$this->assertSame( 'void', $this->stored_settlement( $booking['id'] )['status'] );
		$this->assertContains( 'booking_settlement_voided', $this->activity_kinds( $booking['id'] ) );
	}

	public function test_payment_revalidates_booking_lifecycle_under_lock(): void {
		$booking = $this->linked_booking();
		$this->record( $this->report_input( $booking, 'race-payment' ) );
		$this->finalize( $this->preview( $booking['id'] ) );
		$this->assertErrorCode( 'settlement_payment_booking_status_conflict', $this->pay( $booking['id'], $booking['version'] ) );

		$version = $this->complete( $booking['id'] );
		$this->before_query(
			'/^START TRANSACTION$/',
			fn() => $this->set_booking(
				$booking['id'],
				array(
					'status'  => 'cancelled',
					'version' => $version + 1,
				)
			)
		);
		$this->assertErrorCode( 'settlement_booking_version_conflict', $this->pay( $booking['id'], $version ) );
		$this->assertSame( 'cancelled', $this->stored_booking( $booking['id'] )['status'] );
		$this->assertSame( 'finalized', $this->service->get( $booking['id'], $this->actor_id )['status'] );
	}

	public function test_finance_authority_and_ability_contracts_are_explicit(): void {
		$this->assertContains( TeamAuthorization::ACTION_MANAGE_FINANCES, TeamAuthorization::actions( 'venue' ) );
		$this->assertSame( array( 'venue', TeamAuthorization::ACTION_MANAGE_FINANCES ), TeamCapabilities::CAPABILITIES['ec_manage_venue_finances'] );
		foreach ( array( 'record-booking-ticket-sales', 'list-booking-ticket-sales', 'calculate-booking-settlement', 'finalize-booking-settlement', 'mark-booking-settlement-paid', 'void-booking-settlement' ) as $name ) {
			$this->assertTrue( $this->ability( $name )->get_meta()['show_in_rest'], $name );
		}
		$this->assertTrue( $this->ability( 'finalize-booking-settlement' )->get_meta()['annotations']['idempotent'] );
		$this->assertSame( array( 'manual' ), $this->ability( 'record-booking-ticket-sales' )->get_input_schema()['properties']['source_type']['enum'] );
		$this->assertContains( 'expected_booking_version', $this->ability( 'mark-booking-settlement-paid' )->get_input_schema()['required'] );

		$booking = $this->linked_booking();
		$record  = $this->execute( 'record-booking-ticket-sales', $this->report_input( $booking, 'ability-execution' ) );
		$list    = $this->execute(
			'list-booking-ticket-sales',
			array(
				'booking_id' => $booking['id'],
				'limit'      => 10,
				'offset'     => 0,
			)
		);
		$this->assertSame( $record['id'], $list[0]['id'] );
		$terms      = array(
			'booking_id'   => $booking['id'],
			'basis'        => 'gross_ticket_sales',
			'basis_points' => 2000,
			'currency'     => 'USD',
		);
		$preview    = $this->execute( 'calculate-booking-settlement', $terms );
		$settlement = $this->execute( 'finalize-booking-settlement', $this->finalize_input( $preview ) );
		$this->assertSame( $preview['booking_version'], $settlement['booking_version'] );
		$paid = $this->execute(
			'mark-booking-settlement-paid',
			array(
				'booking_id'               => $booking['id'],
				'expected_booking_version' => $this->complete( $booking['id'] ),
				'expected_version'         => 1,
				'payment_reference'        => 'ability-payment',
			)
		);
		$this->assertSame( 'paid', $paid['status'] );
		$this->assertSame( 'ability-payment', $this->stored_settlement( $booking['id'] )['payment_reference'] );

		$void = $this->linked_booking();
		$this->execute( 'record-booking-ticket-sales', $this->report_input( $void, 'ability-void-evidence' ) );
		$void_preview = $this->execute( 'calculate-booking-settlement', array_merge( $terms, array( 'booking_id' => $void['id'] ) ) );
		$this->execute( 'finalize-booking-settlement', $this->finalize_input( $void_preview ) );
		$voided = $this->execute(
			'void-booking-settlement',
			array(
				'booking_id'               => $void['id'],
				'expected_booking_version' => $void_preview['booking_version'],
				'expected_version'         => 1,
				'reason'                   => 'Ability void proof.',
			)
		);
		$this->assertSame( 'void', $voided['status'] );

		$other_venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		$member      = self::factory()->user->create();
		$other_owner = self::factory()->user->create();
		$staff       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $staff )->add_cap( TeamAuthorization::ACCESS_CAPABILITY );
		$this->join_venue( $this->venue_id, $member, false );
		$this->join_venue( $other_venue, $other_owner, true );
		foreach (
			array(
				array( 'venue owner', $this->actor_id, true ),
				array( 'venue member', $member, false ),
				array( 'owner of another venue', $other_owner, false ),
				array( 'network staff', $staff, false ),
			) as list( $role, $user_id, $expected )
		) {
			wp_set_current_user( $user_id );
			$this->assertSame( $expected, true === $this->ability( 'finalize-booking-settlement' )->check_permissions( $this->finalize_input( $preview ) ), 'Finance policy mismatch for ' . $role );
		}
	}

	/** Bind a request Network verified as signed by Shop's ticket service. */
	private function sign_shop_request( string $ability, array $claims = array() ): void {
		add_filter( 'extrachill_events_ticket_service_assertion_keys', static fn(): array => array( 'test-key' => str_repeat( 's', 32 ) ) );
		$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/extrachill/' . $ability . '/run' );
		ec_cross_site_set_verified_service_context(
			$request,
			$claims + array(
				'service_id'     => 'extrachill.events.tickets',
				'scope'          => 'extrachill/events:tickets',
				'source_site_id' => (int) ec_get_blog_id( 'shop' ),
				'target_site_id' => (int) ec_get_blog_id( 'events' ),
				'target_host'    => (string) wp_parse_url( ec_get_site_url( 'events' ), PHP_URL_HOST ),
			)
		);
		$GLOBALS['ec_cross_site_active_rest_requests'] = array( $request );
	}

	private function report_input( array $booking, string $external_id ): array {
		$day = 1 + ( hexdec( substr( hash( 'sha256', $external_id ), 0, 4 ) ) % 28 );
		return array(
			'booking_id'         => $booking['id'],
			'ticket_source_id'   => $booking['source_id'],
			'provider'           => 'manual',
			'external_report_id' => $external_id,
			'source_type'        => 'manual',
			'period_start'       => sprintf( '2026-07-%02d 00:00:00', $day ),
			'period_end'         => sprintf( '2026-07-%02d 23:59:59', $day ),
			'tickets_sold'       => 101,
			'tickets_refunded'   => 1,
			'gross_minor'        => 10001,
			'fees_minor'         => 1000,
			'tax_minor'          => 1,
			'refunds_minor'      => 1000,
			'net_minor'          => 8000,
			'currency'           => 'USD',
			'source'             => array( 'certificate' => $external_id ),
		);
	}

	private function record( array $input ): array {
		$report = $this->service->record_sales( $input, $this->actor_id );
		$this->assertNotWPError( $report );
		return $report;
	}

	private function calculate( int $booking_id, array $terms = array() ) {
		return $this->service->calculate(
			array_merge(
				array(
					'booking_id'       => $booking_id,
					'basis'            => 'gross_ticket_sales',
					'basis_points'     => 2000,
					'currency'         => 'USD',
					'adjustment_minor' => 0,
				),
				$terms
			),
			$this->actor_id
		);
	}

	private function preview( int $booking_id, array $terms = array() ): array {
		$preview = $this->calculate( $booking_id, $terms );
		$this->assertNotWPError( $preview );
		return $preview;
	}

	private function finalize( array $preview ): array {
		$settlement = $this->service->finalize( $this->finalize_input( $preview ), $this->actor_id );
		$this->assertNotWPError( $settlement );
		return $settlement;
	}

	private function pay( int $booking_id, int $booking_version, int $version = 1, string $reference = 'must-not-pay' ) {
		return $this->service->mark_paid(
			array(
				'booking_id'               => $booking_id,
				'expected_booking_version' => $booking_version,
				'expected_version'         => $version,
				'payment_reference'        => $reference,
			),
			$this->actor_id
		);
	}

	private function void( int $booking_id, int $booking_version, int $version = 1, string $reason = 'Evidence withdrawn.' ) {
		return $this->service->void(
			array(
				'booking_id'               => $booking_id,
				'expected_booking_version' => $booking_version,
				'expected_version'         => $version,
				'reason'                   => $reason,
			),
			$this->actor_id
		);
	}

	/** Rewrite a settlement as an older formula stored it, and return its evidence hash. */
	private function store_legacy_settlement( int $booking_id, int $formula_version, array $evidence ): string {
		$row                    = $this->stored_settlement( $booking_id );
		$row['formula_version'] = $formula_version;
		$row['evidence_hash']   = hash( 'sha256', wp_json_encode( array( $evidence ) ) );
		$row['integrity_hash']  = ( new ReflectionMethod( TicketSettlementService::class, 'settlement_integrity_hash' ) )->invoke( $this->service, $row );
		$this->change( BookingSchema::settlements_table(), (int) $row['id'], array_intersect_key( $row, array_flip( array( 'formula_version', 'evidence_hash', 'integrity_hash' ) ) ) );
		return $row['evidence_hash'];
	}

	private function stored_settlement( int $booking_id ): array {
		$rows = $this->rows( BookingSchema::settlements_table(), $booking_id );
		$this->assertCount( 1, $rows );
		return $rows[0];
	}

	/** Column types by name. */
	private function columns( string $table ): array {
		global $wpdb;
		return array_column( $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ), 'Type', 'Field' );
	}

	private function is_unique( string $table, string $index ): bool {
		global $wpdb;
		return array( '0' ) === array_unique( $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $index ), 1 ) );
	}

	private function join_venue( int $venue_id, int $user_id, bool $is_owner ): void {
		$this->assertNotWPError(
			( new VenueMembershipRepository() )->create(
				array(
					'venue_term_id'      => $venue_id,
					'user_id'            => $user_id,
					'is_owner'           => $is_owner,
					'status'             => TeamAuthorization::STATUS_ACTIVE,
					'created_by_user_id' => $this->actor_id,
				)
			)
		);
	}

	private function ability( string $name ): WP_Ability {
		$ability = wp_get_ability( 'extrachill/' . $name );
		$this->assertInstanceOf( WP_Ability::class, $ability, $name );
		return $ability;
	}

	/** Run a registered ability with its real permission and schema checks. */
	private function execute( string $name, array $input ): array {
		$output = $this->ability( $name )->execute( $input );
		$this->assertNotWPError( $output );
		return $output;
	}
}

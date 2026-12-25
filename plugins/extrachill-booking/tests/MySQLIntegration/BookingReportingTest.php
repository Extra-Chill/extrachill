<?php
/**
 * Venue booking reports read from real booking, activity, ticket and settlement tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingAttachmentRepository;
use ExtraChillEvents\Core\BookingAttachmentService;
use ExtraChillEvents\Core\BookingReportingService;
use ExtraChillEvents\Core\ShowSettlementService;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TicketReconciliationService;
use ExtraChillEvents\Core\TicketSettlementService;
use ExtraChillEvents\Core\VenueMembershipRepository;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingSettlementFixtures.php';
require_once __DIR__ . '/FaultInjectingPrivateFileProvider.php';

/** Covers bounded projections, honest gaps, and exact venue authority. */
final class BookingReportingTest extends BookingStateTestCase {
	use BookingSettlementFixtures;

	/** Queries that read the reported bookings. */
	private const REPORT_READ = '/^SELECT id, public_id, venue_term_id, status, event_id, created_at, updated_at FROM \w+ec_bookings /';
	private ?FaultInjectingPrivateFileProvider $provider = null;

	/** Remove stored payout evidence. */
	public function tear_down(): void {
		if ( $this->provider ) {
			$this->provider->destroy();
			$this->provider = null;
		}
		parent::tear_down();
	}

	public function test_empty_period_is_explicit_and_unavailable_metrics_are_not_fabricated(): void {
		$report = $this->reports()->operations( $this->input(), $this->actor_id );

		$this->assertSame( 'empty', $report['state'] );
		$this->assertSame( 0, $report['funnel']['inquiries'] );
		$this->assertSame( 'not_recorded', $report['availability']['inquiry_source'] );
		$this->assertSame( 'not_recorded', $report['availability']['first_response_time'] );
		$this->assertNull( $report['funnel']['first_response_seconds'] );
		$this->assertSame( 0, $report['funnel']['time_to_confirmation_seconds']['sample_size'] );
	}

	public function test_operations_derive_stages_holds_evidence_and_marketing_without_private_data(): void {
		$confirmed = $this->linked_booking(
			array(
				'contact_email'        => 'private@example.test',
				'deal'                 => $this->deal(),
				'space_key'            => 'main-room',
				'performance_start_at' => '2032-08-01 20:00:00',
				'performance_end_at'   => '2032-08-01 23:00:00',
			),
			'2032-08-01 20:00:00'
		);
		$declined  = $this->booking();
		$this->set_booking( $confirmed['id'], array( 'status' => 'negotiating' ) );
		$hold = $this->holds()->create( $confirmed['id'], $confirmed['version'], $this->actor_id );
		$this->assertNotWPError( $hold );
		$this->copy_hold( $hold['hold']['id'], array( 'status' => 'converted' ) );
		$this->elapse_hold( $hold['hold']['id'] );
		$this->set_booking(
			$confirmed['id'],
			array(
				'status'     => 'confirmed',
				'created_at' => '2026-07-01 10:00:00',
			)
		);
		$this->set_booking(
			$declined['id'],
			array(
				'status'     => 'declined',
				'created_at' => '2026-07-02 10:00:00',
			)
		);
		$this->activity( $confirmed['id'], 'inquiry_submitted', '2026-07-01 10:00:00' );
		$this->activity( $confirmed['id'], 'status_changed', '2026-07-01 11:00:00', array( 'to_status' => 'negotiating' ) );
		$this->activity( $confirmed['id'], 'deal_confirmed', '2026-07-03 10:00:00' );
		$this->activity( $confirmed['id'], 'event_converted', '2026-07-03 10:01:00' );
		$this->activity( $declined['id'], 'inquiry_submitted', '2026-07-02 10:00:00' );
		$this->activity(
			$declined['id'],
			'status_changed',
			'2026-07-02 11:00:00',
			array(
				'to_status' => 'declined',
				'note'      => 'Routing conflict.',
			)
		);
		$this->activity(
			$confirmed['id'],
			'marketing_operation_submitted',
			'2026-07-03 10:02:00',
			array(
				'status'     => 'executed',
				'projection' => array(
					'classification' => 'success',
					'effect_count'   => 1,
					'share_refs'     => array(
						array(
							'channel'          => 'instagram',
							'platform_post_id' => 'post-1',
						),
					),
				),
			),
			array(
				'channel'     => 'social',
				'external_id' => 'dop_' . str_repeat( 'a', 64 ),
			)
		);
		$original = $this->sales( $confirmed['id'], 'gate-count', '2026-07-01 00:00:00' );
		$this->sales( $confirmed['id'], 'gate-count-corrected', '2026-07-01 00:00:00', array( 'corrects_report_id' => $original['id'] ) );
		$this->assertNotWPError(
			( new TicketReconciliationService() )->resolve(
				array(
					'booking_id'       => $confirmed['id'],
					'report_id'        => $original['id'],
					'expected_version' => 0,
					'decision'         => 'exclude',
					'reason'           => 'Superseded by the corrected count.',
				),
				$this->actor_id
			)
		);

		$report = $this->reports()->operations( $this->input(), $this->actor_id );
		$this->assertSame( 'complete', $report['state'] );
		$this->assertSame( 2, $report['funnel']['inquiries'] );
		$this->assertSame( 1, $report['funnel']['current_stage_counts']['confirmed'] );
		$this->assertSame( 1, $report['funnel']['stage_entry_counts']['confirmed'] );
		$this->assertSame( 1, $report['funnel']['declines']['note_recorded_count'] );
		$this->assertFalse( $report['funnel']['declines']['reason_codes_available'] );
		$this->assertSame( 172800, $report['funnel']['time_to_confirmation_seconds']['average'] );
		$this->assertSame( 1, $report['operations']['holds']['expired'], 'Stored active holds use effective database-time state.' );
		$this->assertSame( 1, $report['operations']['holds']['converted'] );
		$this->assertSame( 1, $report['operations']['ticket_evidence']['corrections_recorded'] );
		$this->assertSame( 1, $report['operations']['ticket_evidence']['latest_explicit_decisions']['exclude'] );
		$this->assertSame( 1, $report['operations']['ticket_evidence']['latest_explicit_decisions']['not_explicitly_resolved'] );
		$this->assertSame( 'post-1', $report['marketing']['operations'][0]['outcome_refs'][0]['id'] );
		$this->assertArrayNotHasKey( 'contact_email', $report );
		$this->assertStringNotContainsString( 'private@example.test', wp_json_encode( $report ) );
	}

	public function test_range_and_cross_venue_authorization_fail_closed_before_reading(): void {
		$manager = self::factory()->user->create();
		get_user_by( 'id', $manager )->add_cap( TeamAuthorization::ACCESS_CAPABILITY );
		$second_venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		foreach ( array( array( $this->venue_id, $manager ), array( $second_venue, $manager ), array( $second_venue, $this->actor_id ) ) as list( $venue_id, $user_id ) ) {
			$this->assertNotWPError(
				( new VenueMembershipRepository() )->create(
					array(
						'venue_term_id'      => $venue_id,
						'user_id'            => $user_id,
						'is_owner'           => true,
						'status'             => TeamAuthorization::STATUS_ACTIVE,
						'created_by_user_id' => $this->actor_id,
					)
				)
			);
		}
		$service = $this->reports();

		$this->assertErrorCode( 'invalid_booking_report_range', $service->operations( $this->input( array( 'to' => '2028-01-01 00:00:00' ) ), $manager ) );
		$aggregate = $this->input( array( 'venue_term_ids' => array( $this->venue_id, $second_venue ) ) );
		$this->assertErrorCode( 'venue_action_forbidden', $service->operations( $aggregate, $manager ) );
		$this->assertSame( 0, $this->sent( self::REPORT_READ ) );

		foreach ( $aggregate['venue_term_ids'] as $venue_id ) {
			$this->assertIsArray( $service->operations( $this->input( array( 'venue_term_ids' => array( $venue_id ) ) ), $manager ), 'The manager may read each venue alone.' );
		}
		$this->queries = array();
		$this->assertIsArray( $service->operations( $aggregate, $this->actor_id ) );
		$this->assertSame( 1, $this->sent( self::REPORT_READ ) );
	}

	public function test_finance_requires_exact_authority_and_reports_incomplete_corrected_and_finalized_states(): void {
		$service  = $this->reports();
		$shows    = $this->shows();
		$booking  = $this->linked_booking( array(), '2026-07-01 20:00:00' );
		$stranger = self::factory()->user->create();
		$this->assertErrorCode( 'venue_action_forbidden', $service->finance( $this->input(), $stranger ) );
		$this->assertSame( 'incomplete', $service->finance( $this->input(), $this->actor_id )['state'] );

		$this->sales( $booking['id'], 'final-count', '2026-07-01 00:00:00' );
		$commission = $this->finalize_commission( $booking['id'] );
		$draft      = $shows->draft( $this->show_terms( $booking['id'], $commission['id'], 'first' ), $this->actor_id );
		$this->assertNotWPError( $draft );
		$drafted = $service->finance( $this->input(), $this->actor_id );
		$this->assertSame( 'incomplete', $drafted['state'] );
		$this->assertSame( 0, $drafted['currencies']['USD']['artist_payout_committed_minor'] );
		$this->assertSame( 0, $drafted['currencies']['USD']['venue_net_after_payout_minor'] );

		$this->set_booking( $booking['id'], array( 'status' => 'completed' ) );
		$this->assertNotWPError(
			( new TicketSettlementService() )->mark_paid(
				array(
					'booking_id'               => $booking['id'],
					'expected_booking_version' => $booking['version'],
					'expected_version'         => $commission['version'],
					'payment_reference'        => 'commission-1',
				),
				$this->actor_id
			)
		);
		$first = $shows->finalize( $this->transition( $booking['id'], $draft, 'finalize-first' ), $this->actor_id );
		$this->assertNotWPError( $first );
		$finalized = $service->finance( $this->input(), $this->actor_id );
		$this->assertSame( 'finalized', $finalized['state'] );
		$this->assertSame( 20000, $finalized['currencies']['USD']['extra_chill_share_paid_minor'] );
		$this->assertSame( 50000, $finalized['currencies']['USD']['artist_payout_committed_minor'] );
		$this->assertSame( 0, $finalized['currencies']['USD']['artist_payout_paid_minor'] );

		$later   = $this->linked_booking( array(), '2026-07-02 20:00:00' );
		$bounded = $service->finance( $this->input( array( 'limit' => 1 ) ), $this->actor_id );
		$this->assertSame( 0, $bounded['coverage']['missing_show_settlements'] );
		$this->assertTrue( $bounded['bounded']['truncated'] );
		$this->assertSame( 'incomplete', $bounded['state'], 'A truncated period is never final, even when every read booking is settled.' );
		$unsettled = $service->finance( $this->input(), $this->actor_id );
		$this->assertFalse( $unsettled['bounded']['truncated'] );
		$this->assertSame( 1, $unsettled['coverage']['missing_show_settlements'] );
		$this->assertSame( 'incomplete', $unsettled['state'] );
		$this->set_booking( $later['id'], array( 'performance_start_at' => '2026-09-01 20:00:00' ) );

		$replacement = $shows->correct(
			array_merge(
				$this->show_terms( $booking['id'], $commission['id'], 'second' ),
				array(
					'expected_revision_id' => $first['id'],
					'expected_version'     => $first['version'],
					'reason'               => 'Corrected statement.',
				)
			),
			$this->actor_id
		);
		$this->assertNotWPError( $replacement );
		$second = $shows->finalize( $this->transition( $booking['id'], $replacement, 'finalize-second' ), $this->actor_id );
		$this->assertNotWPError( $second );
		$this->assertNotWPError(
			$shows->mark_paid(
				array_merge(
					$this->transition( $booking['id'], $second, 'pay-second' ),
					array(
						'payment_reference'              => 'payout-1',
						'payment_date'                   => '2026-07-28',
						'payout_evidence_attachment_ids' => array( $this->payout_receipt( $booking['id'] ) ),
					)
				),
				$this->actor_id
			)
		);
		$corrected = $service->finance( $this->input(), $this->actor_id );
		$this->assertSame( 'corrected', $corrected['state'] );
		$this->assertSame( 50000, $corrected['currencies']['USD']['artist_payout_paid_minor'] );
	}

	public function test_finance_is_incomplete_when_ticket_evidence_exceeds_the_verification_budget(): void {
		$booking = $this->linked_booking( array(), '2026-07-01 20:00:00' );
		for ( $index = 0; $index <= 200; $index++ ) {
			$this->sales( $booking['id'], 'count-' . $index, gmdate( 'Y-m-d H:i:s', strtotime( '2026-06-01 00:00:00 UTC' ) + $index * HOUR_IN_SECONDS ), array( 'gross_minor' => 500 ) );
		}
		$commission = $this->finalize_commission( $booking['id'] );
		$draft      = $this->shows()->draft( array_merge( $this->show_terms( $booking['id'], $commission['id'], 'many' ), array( 'ticket_gross_minor' => 201 * 500 ) ), $this->actor_id );
		$this->assertNotWPError( $draft );
		$this->assertNotWPError( $this->shows()->finalize( $this->transition( $booking['id'], $draft, 'finalize-many' ), $this->actor_id ) );

		$report = $this->reports()->finance( $this->input(), $this->actor_id );
		$this->assertSame( 'incomplete', $report['state'] );
		$this->assertTrue( $report['bounded']['financial_verification_truncated'] );
	}

	public function test_abilities_are_readonly_bounded_and_do_not_accept_caller_identity(): void {
		foreach ( array( 'extrachill/get-venue-booking-performance-report', 'extrachill/get-venue-booking-revenue-report' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertInstanceOf( WP_Ability::class, $ability, $name );
			$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'] );
			$this->assertFalse( $ability->get_meta_item( 'annotations' )['destructive'] );
			$schema = $ability->get_input_schema();
			$this->assertFalse( $schema['additionalProperties'] );
			$this->assertArrayNotHasKey( 'user_id', $schema['properties'] );
			$expected_limit = false !== strpos( $name, 'revenue' ) ? BookingReportingService::MAX_FINANCE_BOOKINGS : BookingReportingService::MAX_BOOKINGS;
			$this->assertSame( $expected_limit, $schema['properties']['limit']['maximum'] );
		}
	}

	/** The production reports with their production authorization and readers. */
	private function reports(): BookingReportingService {
		return new BookingReportingService();
	}

	private function input( array $overrides = array() ): array {
		return array_merge(
			array(
				'venue_term_ids' => array( $this->venue_id ),
				'from'           => '2026-07-01 00:00:00',
				'to'             => '2026-08-01 00:00:00',
				'limit'          => 100,
			),
			$overrides
		);
	}

	private function activity( int $booking_id, string $kind, string $occurred_at, array $payload = array(), array $extra = array() ): void {
		$this->assertNotWPError(
			( new BookingActivityRepository() )->append(
				array_merge(
					array(
						'booking_id'  => $booking_id,
						'kind'        => $kind,
						'occurred_at' => $occurred_at,
						'payload'     => $payload,
					),
					$extra
				)
			)
		);
	}

	/** Terms that pay the artist 50000 and leave the venue 30000 of a 100000 gross. */
	private function show_terms( int $booking_id, int $commission_id, string $key ): array {
		return array(
			'booking_id'                 => $booking_id,
			'commission_settlement_id'   => $commission_id,
			'currency'                   => 'USD',
			'ticket_gross_minor'         => 100000,
			'door_gross_minor'           => 0,
			'fees_minor'                 => 0,
			'taxes_minor'                => 0,
			'refunds_minor'              => 0,
			'venue_expenses_minor'       => 0,
			'production_expenses_minor'  => 0,
			'artist_guarantee_minor'     => 50000,
			'artist_split_basis_points'  => 0,
			'adjustments'                => array(),
			'door_report_attachment_ids' => array(),
			'idempotency_key'            => $key,
		);
	}

	private function transition( int $booking_id, array $revision, string $key ): array {
		return array(
			'booking_id'       => $booking_id,
			'revision_id'      => $revision['id'],
			'expected_version' => $revision['version'],
			'idempotency_key'  => $key,
		);
	}

	/** Show settlements whose evidence lives in disposable private storage. */
	private function shows(): ShowSettlementService {
		return new ShowSettlementService( null, null, null, null, null, $this->files() );
	}

	private function files(): BookingAttachmentService {
		$this->provider = $this->provider ?? new FaultInjectingPrivateFileProvider();
		return new BookingAttachmentService( null, null, null, null, $this->provider );
	}

	private function payout_receipt( int $booking_id ): int {
		$path = wp_tempnam( 'payout-receipt.csv' );
		file_put_contents( $path, "reference,amount\npayout-1,50000\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable test evidence.
		$files      = $this->files();
		$attachment = $files->attach(
			array(
				'booking_id'        => $booking_id,
				'storage_reference' => $this->provider->stage( $path, 'payout-receipt.csv', 'other_private_evidence' ),
				'idempotency_key'   => 'payout-receipt',
				'purpose'           => 'other_private_evidence',
				'uploader_type'     => 'user',
				'uploader_user_id'  => $this->actor_id,
			)
		);
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
		$this->assertNotWPError( $attachment );
		return $attachment['id'];
	}
}

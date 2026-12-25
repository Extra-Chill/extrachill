<?php
/**
 * Ticket attribution, CSV import and reconciliation in real evidence tables.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TicketReconciliationService;
use ExtraChillEvents\Core\TicketSettlementService;
use ExtraChillEvents\Core\VenueMembershipRepository;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingSettlementFixtures.php';
require_once __DIR__ . '/BookingEvidenceFixtures.php';

/** Verifies that unresolved or contradictory evidence never reaches settlement. */
final class TicketReconciliationTest extends BookingStateTestCase {
	use BookingSettlementFixtures;
	use BookingEvidenceFixtures;

	private const CSV_HEADER = "external_report_id,period_start,period_end,tickets_sold,tickets_refunded,gross_minor,fees_minor,tax_minor,refunds_minor,net_minor,currency\n";

	private TicketReconciliationService $reconciliation;
	private TicketSettlementService $settlements;

	public function set_up(): void {
		parent::set_up();
		$this->reconciliation = new TicketReconciliationService( null, null, null, null, $this->files() );
		$this->settlements    = new TicketSettlementService( null, null, null, null, $this->reconciliation );
	}

	public function tear_down(): void {
		$this->destroy_evidence();
		parent::tear_down();
	}

	public function test_schema_upgrades_v12_without_replacing_settlement_tables(): void {
		$booking = $this->evidence_booking();
		$source  = $this->source( $booking['id'] );
		$report  = $this->record( $this->report( $booking['id'], 'before-upgrade', $source['id'], 1 ) );
		$this->finalize_commission( $booking['id'] );
		$tables = array( BookingSchema::ticket_sources_table(), BookingSchema::sales_reports_table(), BookingSchema::settlements_table() );
		$before = array_map( fn( string $table ): array => $this->rows( $table, $booking['id'] ), $tables );

		update_option( BookingSchema::VERSION_OPTION, '12' );
		$this->assertTrue( BookingSchema::maybe_install() );
		$this->assertSame( BookingSchema::SCHEMA_VERSION, get_option( BookingSchema::VERSION_OPTION ) );
		$this->assertTrue( BookingSchema::health() );
		$this->assertSame( $before, array_map( fn( string $table ): array => $this->rows( $table, $booking['id'] ), $tables ), 'An upgrade must keep recorded evidence and settlements.' );
		$this->assertSame( array(), $this->rows( BookingSchema::sales_resolutions_table(), $booking['id'] ) );
		$stored = $this->rows( BookingSchema::sales_reports_table(), $booking['id'] )[0];
		$this->assertSame( (string) $report['id'], $stored['id'] );
		$this->assertArrayHasKey( 'ticket_source_id', $stored );
		$this->assertArrayHasKey( 'evidence_attachment_id', $stored );
		global $wpdb;
		$this->assertSame(
			array( 'booking_id', 'provider', 'external_report_id_hash' ),
			array_column( $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', BookingSchema::sales_reports_table(), 'provider_external_report' ), ARRAY_A ), 'Column_name' ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Inspects the installed index.
		);
	}

	public function test_sources_are_stable_idempotent_redacted_and_venue_scoped(): void {
		$booking = $this->evidence_booking();
		$input   = $this->source_input( $booking['id'], array( 'ticket_url' => 'https://tickets.example.test/private-value/buy?token=private-value&utm_source=extrachill' ) );
		$first   = $this->reconciliation->register_source( $input, $this->actor_id );
		$this->assertNotWPError( $first );
		$this->assertSame( $first, $this->reconciliation->register_source( $input, $this->actor_id ) );
		$this->assertSame( 'https://tickets.example.test', $first['display_url'] );
		$this->assertStringNotContainsString( 'private-value', wp_json_encode( $first ) );

		$changed = array_merge( $input, array( 'ticket_url' => 'https://tickets.example.test/other' ) );
		$this->assertErrorCode( 'ticket_source_idempotency_conflict', $this->reconciliation->register_source( $changed, $this->actor_id ) );
		$this->assertErrorCode( 'venue_action_forbidden', $this->reconciliation->register_source( $input, self::factory()->user->create() ) );
		$stored = $this->rows( BookingSchema::ticket_sources_table(), $booking['id'] );
		$this->assertCount( 1, $stored );
		$this->assertSame( $input['ticket_url'], $stored[0]['canonical_url'] );

		$other = $this->evidence_booking( self::factory()->term->create( array( 'taxonomy' => 'venue' ) ) );
		$this->assertErrorCode( 'venue_action_forbidden', $this->reconciliation->register_source( $this->source_input( $other['id'], array( 'source_key' => 'other' ) ), $this->actor_id ) );
		$this->assertSame( array(), $this->rows( BookingSchema::ticket_sources_table(), $other['id'] ) );
	}

	public function test_opaque_source_and_report_ids_are_lossless_and_byte_bounded(): void {
		$booking = $this->evidence_booking();
		$upper   = $this->source( $booking['id'], array( 'source_key' => 'Opaque ID/Case A' ) );
		$lower   = $this->source( $booking['id'], array( 'source_key' => 'opaque id/case a' ) );
		$this->assertSame( 'Opaque ID/Case A', $upper['source_key'] );
		$this->assertSame( 'opaque id/case a', $lower['source_key'] );
		$this->assertNotSame( $upper['id'], $lower['id'] );

		$first  = $this->record( $this->report( $booking['id'], 'Report/Case A', $upper['id'], 1 ) );
		$second = $this->record( $this->report( $booking['id'], 'report/case a', $upper['id'], 2 ) );
		$this->assertSame( 'Report/Case A', $first['external_report_id'] );
		$this->assertSame( 'report/case a', $second['external_report_id'] );
		$this->assertNotSame( $first['id'], $second['id'] );

		$this->assertErrorCode( 'invalid_opaque_identifier', $this->reconciliation->register_source( $this->source_input( $booking['id'], array( 'source_key' => "identity\ncollapse" ) ), $this->actor_id ) );
		$this->assertErrorCode( 'invalid_opaque_identifier', $this->settlements->record_sales( $this->report( $booking['id'], "report\0id", $upper['id'], 3 ), $this->actor_id ) );
		$this->assertSame( array( 'Opaque ID/Case A', 'opaque id/case a' ), array_column( $this->rows( BookingSchema::ticket_sources_table(), $booking['id'] ), 'source_key' ) );
		$this->assertSame( array( 'Report/Case A', 'report/case a' ), array_column( $this->rows( BookingSchema::sales_reports_table(), $booking['id'] ), 'external_report_id' ) );
	}

	public function test_unattributed_evidence_requires_immutable_resolution_before_settlement(): void {
		$booking = $this->evidence_booking();
		$source  = $this->source( $booking['id'] );
		$input   = $this->report( $booking['id'], 'unattributed', null, 1 );
		$report  = $this->record( $input );
		$this->assertNull( $report['ticket_source_id'] );
		$diagnostics = $this->reconciliation->diagnostics( $booking['id'], $this->actor_id );
		$this->assertSame( array( 'unattributed' ), $diagnostics['reports'][0]['issues'] );
		$this->assertFalse( $diagnostics['ready_for_settlement'] );
		$this->assertErrorCode( 'settlement_reconciliation_required', $this->preview( $booking['id'] ) );
		$wrong_source = $this->source(
			$booking['id'],
			array(
				'provider'   => 'other-provider',
				'source_key' => 'other',
				'ticket_url' => 'https://other.example.test/buy',
			)
		);
		$this->assertErrorCode( 'ticket_source_not_found', $this->resolve( $booking['id'], $report['id'], 0, 'admit', 'Incorrect provider.', $wrong_source['id'] ) );
		$this->assertSame( array(), $this->rows( BookingSchema::sales_resolutions_table(), $booking['id'] ) );

		$resolution = $this->resolve( $booking['id'], $report['id'], 0, 'admit', 'Matched against the signed venue export.', $source['id'] );
		$this->assertNotWPError( $resolution );
		$this->assertSame( 1, $resolution['version'] );
		$this->assertSame( $source['id'], $resolution['ticket_source_id'] );
		$this->assertSame( $resolution, $this->resolve( $booking['id'], $report['id'], 0, 'admit', 'Matched against the signed venue export.', $source['id'] ) );
		$this->assertTrue( $this->reconciliation->diagnostics( $booking['id'], $this->actor_id )['ready_for_settlement'] );
		$this->assertSame( array( $report['id'] ), $this->ready_preview( $booking['id'] )['included_report_ids'] );

		$this->assertErrorCode( 'sales_resolution_version_conflict', $this->resolve( $booking['id'], $report['id'], 0, 'exclude', 'Stale overwrite.' ) );
		$second = $this->resolve( $booking['id'], $report['id'], 1, 'exclude', 'Superseded by certified evidence.' );
		$this->assertNotWPError( $second );
		$this->assertSame( $resolution['id'], $second['supersedes_resolution_id'] );
		$this->assertSame( array( 'admit', 'exclude' ), array_column( $this->rows( BookingSchema::sales_resolutions_table(), $booking['id'] ), 'decision' ) );
		$third = $this->resolve( $booking['id'], $report['id'], 2, 'admit', 'Final finance review restored admission.', $source['id'] );
		$this->assertNotWPError( $third );
		$stale_preview = $this->ready_preview( $booking['id'] );
		$fourth        = $this->resolve( $booking['id'], $report['id'], $third['version'], 'admit', 'Second finance review confirmed admission.', $source['id'] );
		$this->assertNotWPError( $fourth );
		$this->assertErrorCode( 'settlement_evidence_conflict', $this->settlements->finalize( $this->finalize_input( $stale_preview ), $this->actor_id ) );
		$this->assertSame( array(), $this->rows( BookingSchema::settlements_table(), $booking['id'] ) );

		$preview = $this->ready_preview( $booking['id'] );
		$this->assertNotWPError( $this->settlements->finalize( $this->finalize_input( $preview ), $this->actor_id ) );
		$this->assertSame( $report, $this->record( $input ) );
		$this->assertErrorCode( 'sales_report_settlement_frozen', $this->settlements->record_sales( array_merge( $input, array( 'external_report_id' => 'after-settlement' ) ), $this->actor_id ) );
		$this->assertErrorCode( 'sales_resolution_settlement_frozen', $this->resolve( $booking['id'], $report['id'], $fourth['version'], 'exclude', 'Must not alter frozen evidence.' ) );
		$this->assertCount( 1, $this->rows( BookingSchema::sales_reports_table(), $booking['id'] ) );
		$this->assertSame( array( '1', '2', '3', '4' ), array_column( $this->rows( BookingSchema::sales_resolutions_table(), $booking['id'] ), 'version' ) );

		$this->change( BookingSchema::sales_resolutions_table(), $fourth['id'], array( 'request_hash' => str_repeat( '0', 64 ) ) );
		$this->assertErrorCode( 'sales_resolution_integrity_failed', $this->settlements->finalize( $this->finalize_input( $preview ), $this->actor_id ) );
	}

	public function test_all_currencies_must_reconcile_before_one_currency_settles(): void {
		$booking = $this->evidence_booking();
		$source  = $this->source( $booking['id'] );
		$usd     = $this->record( $this->report( $booking['id'], 'usd-clean', $source['id'], 1 ) );
		$eur     = $this->record( array_merge( $this->report( $booking['id'], 'eur-unattributed', null, 2 ), array( 'currency' => 'EUR' ) ) );
		$this->assertErrorCode( 'settlement_reconciliation_required', $this->preview( $booking['id'] ) );
		$this->assertNotWPError( $this->resolve( $booking['id'], $eur['id'], 0, 'exclude' ) );
		$this->assertSame( array( $usd['id'] ), $this->ready_preview( $booking['id'] )['included_report_ids'] );
	}

	public function test_report_identity_is_scoped_to_booking_and_source_authority(): void {
		$first        = $this->evidence_booking();
		$first_source = $this->source( $first['id'] );
		$first_report = $this->record( $this->report( $first['id'], 'account-local-id', $first_source['id'], 1 ) );

		$other_venue = self::factory()->term->create( array( 'taxonomy' => 'venue' ) );
		$this->assertNotWPError(
			( new VenueMembershipRepository() )->create(
				array(
					'venue_term_id'      => $other_venue,
					'user_id'            => $this->actor_id,
					'is_owner'           => true,
					'status'             => TeamAuthorization::STATUS_ACTIVE,
					'created_by_user_id' => $this->actor_id,
				)
			)
		);
		$second        = $this->evidence_booking( $other_venue );
		$second_source = $this->source( $second['id'] );
		$second_report = $this->record( $this->report( $second['id'], 'account-local-id', $second_source['id'], 1 ) );
		$this->assertNotSame( $first_report['id'], $second_report['id'] );
		$this->assertSame( (string) $other_venue, $this->rows( BookingSchema::sales_reports_table(), $second['id'] )[0]['venue_term_id'] );

		$alternate  = $this->source( $first['id'], array( 'source_key' => 'alternate' ) );
		$correction = $this->report( $first['id'], 'cross-source-correction', $alternate['id'], 1 );
		$this->assertErrorCode( 'invalid_sales_report_correction', $this->settlements->record_sales( array_merge( $correction, array( 'corrects_report_id' => $first_report['id'] ) ), $this->actor_id ) );
		$this->assertCount( 1, $this->rows( BookingSchema::sales_reports_table(), $first['id'] ) );
	}

	public function test_stored_evidence_is_rejected_after_booking_identity_changes(): void {
		$booking = $this->evidence_booking();
		$source  = $this->source( $booking['id'] );
		$report  = $this->record( $this->report( $booking['id'], 'identity-change', $source['id'], 1 ) );

		$this->set_booking( $booking['id'], array( 'event_id' => self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) ) ) );
		$this->assertErrorCode( 'ticket_source_booking_changed', $this->reconciliation->list_sources( $booking['id'], $this->actor_id ) );
		$this->assertErrorCode( 'sales_report_booking_changed', $this->settlements->list_sales( $booking['id'], $this->actor_id ) );
		$this->assertErrorCode( 'sales_report_booking_changed', $this->reconciliation->diagnostics( $booking['id'], $this->actor_id ) );
		$this->assertErrorCode( 'sales_report_booking_changed', $this->resolve( $booking['id'], $report['id'], 0, 'exclude', 'Must not reinterpret stale evidence.' ) );
		$this->assertSame( array(), $this->rows( BookingSchema::sales_resolutions_table(), $booking['id'] ) );
	}

	public function test_duplicates_overlaps_contradictions_and_currency_mismatch_are_explicit(): void {
		$booking = $this->evidence_booking();
		$source  = $this->source( $booking['id'] );
		$period  = array( 'period_end' => '2026-07-10 23:59:59' );
		$first   = $this->record( array_merge( $this->report( $booking['id'], 'first', $source['id'], 1 ), $period ) );
		$second  = $this->record( array_merge( $this->report( $booking['id'], 'duplicate', $source['id'], 1 ), $period ) );
		$third   = $this->record( array_merge( $this->report( $booking['id'], 'conflict', $source['id'], 1 ), $period, array( 'fees_minor' => 999 ) ) );
		$fourth  = $this->record( array_merge( $this->report( $booking['id'], 'eur', $source['id'], 20 ), array( 'currency' => 'EUR' ) ) );

		$diagnostics = $this->reconciliation->diagnostics( $booking['id'], $this->actor_id );
		$this->assertContains( 'duplicate', $diagnostics['reports'][0]['issues'] );
		$this->assertContains( 'contradictory', $diagnostics['reports'][0]['issues'] );
		$this->assertContains( 'currency_mismatch', $diagnostics['reports'][3]['issues'] );
		$this->assertSame( 4, $diagnostics['counts']['unresolved'] );

		$this->assertNotWPError( $this->resolve( $booking['id'], $first['id'], 0, 'admit' ) );
		foreach ( array( $second, $third, $fourth ) as $report ) {
			$this->assertNotWPError( $this->resolve( $booking['id'], $report['id'], 0, 'exclude' ) );
		}
		$this->assertTrue( $this->reconciliation->diagnostics( $booking['id'], $this->actor_id )['ready_for_settlement'] );
		$this->assertSame( array( $first['id'] ), $this->ready_preview( $booking['id'] )['included_report_ids'] );
		$this->assertSame( array( 'admit', 'exclude', 'exclude', 'exclude' ), array_column( $this->rows( BookingSchema::sales_resolutions_table(), $booking['id'] ), 'decision' ) );
	}

	public function test_csv_import_uses_private_attachment_and_replays_idempotently(): void {
		$booking    = $this->evidence_booking();
		$source     = $this->source( $booking['id'] );
		$csv        = self::CSV_HEADER
			. 'csv-1,"2026-07-01 00:00:00","2026-07-01 23:59:59",10,1,10000,500,0,1000,8500,USD' . "\n"
			. 'csv-2,"2026-07-02 00:00:00","2026-07-02 23:59:59",5,0,5000,250,0,0,4750,USD' . "\n";
		$attachment = $this->evidence( $booking['id'], $csv, 'canonical.csv' );
		$input      = array(
			'booking_id'       => $booking['id'],
			'attachment_id'    => $attachment['id'],
			'ticket_source_id' => $source['id'],
		);
		$rows       = $this->reconciliation->csv_report_inputs( $input, $this->actor_id );
		$this->assertNotWPError( $rows );
		$this->assertCount( 2, $rows );
		$this->assertSame( $attachment['id'], $rows[0]['evidence_attachment_id'] );
		$this->assertErrorCode( 'sales_csv_import_required', $this->settlements->record_sales( $rows[0], $this->actor_id ) );

		$first = $this->settlements->import_csv( $input, $this->actor_id );
		$this->assertNotWPError( $first );
		$retry = $this->settlements->import_csv( $input, $this->actor_id );
		$this->assertNotWPError( $retry );
		$this->assertSame( array_column( $first, 'id' ), array_column( $retry, 'id' ) );
		$stored = $this->rows( BookingSchema::sales_reports_table(), $booking['id'] );
		$this->assertSame( array( 'csv-1', 'csv-2' ), array_column( $stored, 'external_report_id' ) );
		$this->assertSame( array( 'csv_certified', 'csv_certified' ), array_column( $stored, 'source_type' ) );
		$this->assertSame( array( '8500', '4750' ), array_column( $stored, 'net_minor' ) );
		$this->assertSame( array( (string) $attachment['id'], (string) $attachment['id'] ), array_column( $stored, 'evidence_attachment_id' ) );
		$preview = $this->ready_preview( $booking['id'] );
		$this->assertSame( array_column( $first, 'id' ), $preview['included_report_ids'] );

		$this->provider->delivered_bytes = substr( $csv, 0, -5 );
		$this->assertErrorCode( 'settlement_csv_evidence_invalid', $this->preview( $booking['id'] ) );
		$this->assertErrorCode( 'sales_csv_evidence_mismatch', $this->reconciliation->csv_report_inputs( $input, $this->actor_id ) );
		$this->provider->delivered_bytes = $csv . 'extra';
		$this->assertErrorCode( 'sales_csv_evidence_mismatch', $this->reconciliation->csv_report_inputs( $input, $this->actor_id ) );
		$this->provider->delivered_bytes = null;

		$this->queries = array();
		$settlement    = $this->settlements->finalize( $this->finalize_input( $preview ), $this->actor_id );
		$this->assertNotWPError( $settlement );
		$this->assert_no_nested_transactions();
		$this->change(
			BookingSchema::attachments_table(),
			$attachment['id'],
			array(
				'state'     => 'purged',
				'purged_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assertErrorCode( 'settlement_csv_evidence_invalid', $this->settlements->finalize( $this->finalize_input( $preview ), $this->actor_id ) );
		$this->assertSame( $settlement['id'], $this->settlements->get( $booking['id'], $this->actor_id )['id'], 'Immutable historical reads must not depend on retained private bytes.' );

		$hostile = $this->evidence( $booking['id'], "formula,total\n=HYPERLINK(\"https://evil.test\"),1\n", 'hostile.csv' );
		$this->assertErrorCode( 'sales_csv_header_invalid', $this->reconciliation->csv_report_inputs( array_merge( $input, array( 'attachment_id' => $hostile['id'] ) ), $this->actor_id ) );
		$overlong = $this->evidence( $booking['id'], self::CSV_HEADER . '"' . str_repeat( 'x', 17000 ), 'overlong.csv' );
		$this->assertErrorCode( 'sales_csv_line_too_long', $this->reconciliation->csv_report_inputs( array_merge( $input, array( 'attachment_id' => $overlong['id'] ) ), $this->actor_id ) );
		$this->assertCount( 2, $this->rows( BookingSchema::sales_reports_table(), $booking['id'] ) );
	}

	public function test_abilities_expose_bounded_contracts_and_redact_provenance(): void {
		foreach ( array( 'register-booking-ticket-source', 'list-booking-ticket-sources', 'import-booking-ticket-sales-csv', 'diagnose-booking-ticket-sales', 'resolve-booking-ticket-sales' ) as $name ) {
			$this->assertTrue( $this->ability( $name )->get_meta()['show_in_rest'], $name );
		}
		$this->assertSame( 1000, $this->ability( 'import-booking-ticket-sales-csv' )->get_output_schema()['maxItems'] );
		$this->assertSame( array( 'manual' ), $this->ability( 'record-booking-ticket-sales' )->get_input_schema()['properties']['source_type']['enum'] );
		$this->assertFalse( $this->ability( 'resolve-booking-ticket-sales' )->get_meta()['annotations']['readonly'] );

		$booking = $this->evidence_booking();
		$source  = $this->source( $booking['id'] );
		$input   = array_merge(
			$this->report( $booking['id'], 'redacted', $source['id'], 1 ),
			array(
				'source' => array(
					'certificate' => 'signed',
					'api_key'     => 'must-not-leak',
					'url'         => 'https://private.test/?token=secret',
					'headers'     => array( 'X-Session' => 'private-session' ),
				),
			)
		);
		$report  = $this->record( $input );
		$this->assertSame( array( 'redacted' => true ), $report['source'] );
		$listed = wp_json_encode( $this->settlements->list_sales( $booking['id'], $this->actor_id ) );
		foreach ( array( 'must-not-leak', 'private-session', 'private.test' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $listed );
		}
		$oversized = array_merge(
			$input,
			array(
				'external_report_id' => 'oversized',
				'source'             => array( 'certificate' => str_repeat( 'x', 9000 ) ),
			)
		);
		$this->assertErrorCode( 'sales_report_source_too_large', $this->settlements->record_sales( $oversized, $this->actor_id ) );
		$this->assertCount( 1, $this->rows( BookingSchema::sales_reports_table(), $booking['id'] ) );
		$this->change( BookingSchema::sales_reports_table(), $report['id'], array( 'gross_minor' => 1 ) );
		$this->assertErrorCode( 'sales_report_integrity_failed', $this->reconciliation->diagnostics( $booking['id'], $this->actor_id ) );
	}

	/** A booking with a USD deal, linked to its own event and without ticket sources. */
	private function evidence_booking( ?int $venue_id = null ): array {
		$booking = $this->booking( array( 'venue_term_id' => $venue_id ?? $this->venue_id ) );
		$booking = ( new BookingRepository() )->claim_event( $booking['id'], self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) ), $booking['version'] );
		$this->assertNotWPError( $booking );
		$this->set_booking(
			$booking['id'],
			array(
				'confirmed_deal_payload' => wp_json_encode(
					array(
						'version' => 1,
						'data'    => array( 'currency' => 'USD' ),
					)
				),
			)
		);
		return $this->stored_booking( $booking['id'] );
	}

	private function source_input( int $booking_id, array $overrides = array() ): array {
		return array_merge(
			array(
				'booking_id' => $booking_id,
				'provider'   => 'box-office',
				'source_key' => 'primary',
				'ticket_url' => 'https://tickets.example.test/buy?campaign=private',
			),
			$overrides
		);
	}

	private function source( int $booking_id, array $overrides = array() ): array {
		$source = $this->reconciliation->register_source( $this->source_input( $booking_id, $overrides ), $this->actor_id );
		$this->assertNotWPError( $source );
		return $source;
	}

	/** Sales for one day of July 2026. */
	private function report( int $booking_id, string $external_id, ?int $source_id, int $day ): array {
		return array(
			'booking_id'         => $booking_id,
			'ticket_source_id'   => $source_id,
			'provider'           => 'box-office',
			'external_report_id' => $external_id,
			'source_type'        => 'manual',
			'period_start'       => sprintf( '2026-07-%02d 00:00:00', $day ),
			'period_end'         => sprintf( '2026-07-%02d 23:59:59', $day ),
			'tickets_sold'       => 10,
			'tickets_refunded'   => 1,
			'gross_minor'        => 10000,
			'fees_minor'         => 500,
			'tax_minor'          => 0,
			'refunds_minor'      => 1000,
			'net_minor'          => 8500,
			'currency'           => 'USD',
			'source'             => array( 'certificate' => $external_id ),
		);
	}

	private function record( array $input ): array {
		$report = $this->settlements->record_sales( $input, $this->actor_id );
		$this->assertNotWPError( $report );
		return $report;
	}

	private function preview( int $booking_id ) {
		return $this->settlements->calculate(
			array(
				'booking_id'   => $booking_id,
				'basis'        => 'gross_ticket_sales',
				'basis_points' => 2000,
				'currency'     => 'USD',
			),
			$this->actor_id
		);
	}

	private function ready_preview( int $booking_id ): array {
		$preview = $this->preview( $booking_id );
		$this->assertNotWPError( $preview );
		return $preview;
	}

	private function resolve( int $booking_id, int $report_id, int $expected_version, string $decision, string $reason = 'Operator reviewed conflicting evidence.', ?int $source_id = null ) {
		$input = array(
			'booking_id'       => $booking_id,
			'report_id'        => $report_id,
			'expected_version' => $expected_version,
			'decision'         => $decision,
			'reason'           => $reason,
		);
		if ( null !== $source_id ) {
			$input['ticket_source_id'] = $source_id;
		}
		return $this->reconciliation->resolve( $input, $this->actor_id );
	}

	/** A second START TRANSACTION would silently commit and release the settlement's locks. */
	private function assert_no_nested_transactions(): void {
		$open = false;
		foreach ( preg_grep( '/^(START TRANSACTION|COMMIT|ROLLBACK)$/', $this->queries ) as $boundary ) {
			if ( 'START TRANSACTION' === $boundary ) {
				$this->assertFalse( $open, 'Settlement finalization must not release its locks through a nested attachment transaction.' );
			}
			$open = 'START TRANSACTION' === $boundary;
		}
		$this->assertGreaterThan( 0, $this->sent( '/^START TRANSACTION$/' ) );
	}

	private function ability( string $name ): WP_Ability {
		$ability = wp_get_ability( 'extrachill/' . $name );
		$this->assertInstanceOf( WP_Ability::class, $ability, $name );
		return $ability;
	}
}

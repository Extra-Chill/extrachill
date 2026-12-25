<?php
/**
 * Real ticket evidence and frozen commissions for booking tests.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\TicketReconciliationService;
use ExtraChillEvents\Core\TicketSettlementService;

/** Settlement state recorded through the production services by a BookingStateTestCase. */
trait BookingSettlementFixtures {
	/** Create a booking linked to a published event and a ticket source. */
	private function linked_booking( array $data = array(), string $performance = '2026-07-20 20:00:00' ): array {
		$event_id = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
		$booking  = $this->booking( $data );
		$booking  = ( new BookingRepository() )->claim_event( $booking['id'], $event_id, $booking['version'] );
		$this->assertNotWPError( $booking );
		$this->set_booking( $booking['id'], array( 'performance_start_at' => $performance ) );
		$source = ( new TicketReconciliationService() )->register_source(
			array(
				'booking_id' => $booking['id'],
				'provider'   => 'manual',
				'source_key' => 'primary',
				'ticket_url' => 'https://tickets.example.test/show-' . $booking['id'],
			),
			$this->actor_id
		);
		$this->assertNotWPError( $source );
		return array_merge( $this->stored_booking( $booking['id'] ), array( 'source_id' => $source['id'] ) );
	}

	/** Record one hour of ticket sales. */
	private function sales( int $booking_id, string $report_id, string $period_start, array $overrides = array() ): array {
		$gross  = $overrides['gross_minor'] ?? 100000;
		$source = ( new TicketReconciliationService() )->list_sources( $booking_id, $this->actor_id )[0];
		$report = ( new TicketSettlementService() )->record_sales(
			array_merge(
				array(
					'booking_id'         => $booking_id,
					'ticket_source_id'   => $source['id'],
					'provider'           => 'manual',
					'external_report_id' => $report_id,
					'source_type'        => 'manual',
					'period_start'       => $period_start,
					'period_end'         => gmdate( 'Y-m-d H:i:s', strtotime( $period_start . ' UTC' ) + HOUR_IN_SECONDS - 1 ),
					'tickets_sold'       => 1,
					'tickets_refunded'   => 0,
					'gross_minor'        => $gross,
					'fees_minor'         => 0,
					'tax_minor'          => 0,
					'refunds_minor'      => 0,
					'net_minor'          => $gross,
					'currency'           => 'USD',
					'source'             => array( 'certificate' => $report_id ),
				),
				$overrides
			),
			$this->actor_id
		);
		$this->assertNotWPError( $report );
		return $report;
	}

	/** Freeze Extra Chill's 20% share of a booking's ticket gross. */
	private function finalize_commission( int $booking_id ): array {
		$service = new TicketSettlementService();
		$terms   = array(
			'booking_id'       => $booking_id,
			'basis'            => 'gross_ticket_sales',
			'basis_points'     => 2000,
			'currency'         => 'USD',
			'adjustment_minor' => 0,
		);
		$preview = $service->calculate( $terms, $this->actor_id );
		$this->assertNotWPError( $preview );
		$settlement = $service->finalize( $this->finalize_input( $preview ), $this->actor_id );
		$this->assertNotWPError( $settlement );
		return $settlement;
	}

	/** Finalization input that accepts exactly what a preview calculated. */
	private function finalize_input( array $preview ): array {
		return array(
			'booking_id'               => $preview['booking_id'],
			'expected_booking_version' => $preview['booking_version'],
			'expected_report_ids'      => $preview['included_report_ids'],
			'expected_evidence_hash'   => $preview['evidence_hash'],
			'basis'                    => $preview['basis'],
			'basis_points'             => $preview['basis_points'],
			'currency'                 => $preview['currency'],
			'formula_version'          => $preview['formula_version'],
			'adjustment_minor'         => $preview['adjustment_minor'],
		);
	}

	/** Complete a booking directly and return its new version. */
	private function complete( int $booking_id ): int {
		$version = $this->stored_booking( $booking_id )['version'] + 1;
		$this->set_booking(
			$booking_id,
			array(
				'status'  => 'completed',
				'version' => $version,
			)
		);
		return $version;
	}

	/** Every stored row for one booking, oldest first. */
	private function rows( string $table, int $booking_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE booking_id = %d ORDER BY id', $table, $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Inspects disposable rows.
	}

	/** Write columns of one stored row behind production's back. */
	private function change( string $table, int $id, array $columns ): void {
		global $wpdb;
		$this->assertSame( 1, $wpdb->update( $table, $columns, array( 'id' => $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Tampers with disposable rows.
	}
}

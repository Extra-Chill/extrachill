<?php
/**
 * The qualify-stats report over stored verdicts.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Core\QualifyStatsReport;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\QualifyFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/QualifyFixtures.php';

/** Covers which rows the report counts and how it pages through them. */
class QualifyStatsReportTest extends \WP_UnitTestCase {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}
	use QualifyFixtures;

	public function set_up(): void {
		$this->enter_events_site();
		update_option( 'timezone_string', 'America/New_York' );
	}

	/** A site-local time relative to now. */
	private function local_time( string $change ): string {
		return current_datetime()->modify( $change )->format( 'Y-m-d H:i:s' );
	}

	/** Test snapshot paging honors canonical backfill and equal-local-time ordering. */
	public function test_latest_rows_query_is_snapshot_bounded_and_canonical(): void {
		$url    = 'https://venue.example/events';
		$recent = $this->local_time( '-1 hour' );
		$this->add_verdict( $url, QualifyVerdict::UNSUPPORTED_SOURCE, $recent );
		// The later ID wins the equal-local-time tie; the backfill after it is older and must not replace it.
		$this->add_verdict( $url, QualifyVerdict::EXTRACTION_GAP, $recent );
		$this->add_verdict( $url, QualifyVerdict::QUALIFIED_STRUCTURED, $this->local_time( '-2 hours' ) );

		$report = ( new QualifyStatsReport() )->build( 0 );

		$this->assertSame( 1, $report['days'] );
		$this->assertSame( array( 'extraction_gap' ), array_keys( $report['verdicts'] ) );
		$this->assertSame( 1, $report['verdicts']['extraction_gap']['count'] );
		$this->assertSame( array( 'extraction_gap' ), array_column( QualifyStatsReport::ordered( $report['verdicts'] ), 'verdict' ) );
		$this->assertArrayHasKey( 'extraction_gap', QualifyStatsReport::guidance_index() );
	}

	/** More than one page is read by ID, and a verdict logged meanwhile waits for the next report. */
	public function test_pages_every_row_of_one_snapshot(): void {
		$recent = $this->local_time( '-1 hour' );
		foreach ( range( 1, 251 ) as $number ) {
			$this->add_verdict( "https://venue-$number.example/events", QualifyVerdict::EXTRACTION_GAP, $recent );
		}
		$snapshots = $this->record_queries( 'COALESCE(MAX(id), 0)' );
		$pages     = $this->record_queries( 'ORDER BY v.id ASC' );
		$this->before_query(
			'/ORDER BY v\.id ASC/',
			function () use ( $recent ): void {
				$this->add_verdict( 'https://venue-1.example/events', QualifyVerdict::BOT_BLOCKED, $recent );
				$this->add_verdict( 'https://late.example/events', QualifyVerdict::BOT_BLOCKED, $recent );
			}
		);

		$report = ( new QualifyStatsReport() )->build( 30 );

		$this->assertSame( array( 'extraction_gap' ), array_keys( $report['verdicts'] ) );
		$this->assertSame( 251, $report['verdicts']['extraction_gap']['count'] );
		$this->assertCount( 1, $snapshots );
		$this->assertCount( 2, $pages );
	}

	/** The lookback is measured on the site's clock, not the database's. */
	public function test_cutoff_uses_the_site_timezone(): void {
		$cutoff = new \ReflectionMethod( QualifyStatsReport::class, 'site_local_cutoff' );
		$this->assertSame( '2025-01-02 07:00:00', $cutoff->invoke( new QualifyStatsReport(), 30, strtotime( '2025-02-01 12:00:00 UTC' ) ) );

		$this->add_verdict( 'https://inside.example/', QualifyVerdict::EXTRACTION_GAP, $this->local_time( '-30 days +10 minutes' ) );
		$this->add_verdict( 'https://outside.example/', QualifyVerdict::BOT_BLOCKED, $this->local_time( '-30 days -10 minutes' ) );

		$report = ( new QualifyStatsReport() )->build( 30 );

		$this->assertSame( array( 'extraction_gap' ), array_keys( $report['verdicts'] ) );
	}
}

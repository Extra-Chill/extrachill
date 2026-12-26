<?php
/**
 * Revenue ledger adapter: row mapping, ingest store, paged reads, and ARC reads.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';
require_once __DIR__ . '/class-fake-revenue-ledger.php';
require_once dirname( __DIR__ ) . '/inc/core/content-format-classifier.php';
require_once dirname( __DIR__ ) . '/inc/database/revenue-import-period.php';
require_once dirname( __DIR__ ) . '/inc/database/revenue-ledger.php';
require_once dirname( __DIR__ ) . '/inc/core/mediavine-csv-import.php';
require_once dirname( __DIR__ ) . '/inc/core/revenue-ad-policy.php';
require_once dirname( __DIR__ ) . '/inc/core/revenue-content-attribution.php';
require_once dirname( __DIR__ ) . '/inc/core/abilities/ingest-revenue.php';
require_once dirname( __DIR__ ) . '/inc/core/abilities/get-content-revenue.php';
require_once dirname( __DIR__ ) . '/inc/database/class-extrachill-analytics-revenue-store.php';

/**
 * Covers extrachill-analytics consuming the Data Machine Business revenue ledger.
 */
final class RevenueLedgerTest extends Extrachill_Analytics_TestCase {

	/**
	 * In-memory ledger.
	 *
	 * @var Fake_Revenue_Ledger
	 */
	private $ledger;

	/**
	 * Install the fake ledger abilities.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->ledger = new Fake_Revenue_Ledger();
		$this->ledger->install();
	}

	/**
	 * Remove the fake ledger abilities.
	 */
	public function tear_down(): void {
		$this->ledger->uninstall();
		parent::tear_down();
	}

	/**
	 * A revenue record maps to source-agnostic ledger fields and maps back losslessly.
	 */
	public function test_record_maps_to_ledger_fields_and_back(): void {
		$account = extrachill_analytics_revenue_ledger_account( 1, 'mediavine-revenue-2026-05' );
		$this->assertSame( 'extrachill:blog-1:mediavine-revenue-2026-05', $account );
		$row = extrachill_analytics_revenue_ledger_row_from_record( $this->revenue_record( 'resolved-post', 12.3456, 1500, 42, 7 ) );

		$this->assertSame( 'ad_revenue', $row['kind'] );
		$this->assertSame( '12.345600', $row['amount'] );
		$this->assertSame( 'USD', $row['currency'] );
		$this->assertSame( '2026-05-01', $row['period_start'] );
		$this->assertSame( '2026-05-31', $row['period_end'] );
		$this->assertSame( '/resolved-post/', $row['url'] );
		$this->assertSame( 'post:7:42', $row['object_ref'] );
		$this->assertSame( 7, $row['blog_id'] );
		$this->assertSame( 1500, $row['metrics']['views'] );
		foreach ( array( 'rpm', 'cpm', 'viewability', 'fill_rate', 'impressions_per_pageview' ) as $metric ) {
			$this->assertArrayHasKey( $metric, $row['metrics'] );
		}
		$this->assertSame( 8.23, $row['metrics']['rpm'] );
		$this->assertSame( 'resolved-post', $row['metrics']['slug'] );
		$this->assertSame( '2026-05', $row['metrics']['period_label'] );

		$back = extrachill_analytics_revenue_ledger_record_from_row(
			array_merge(
				$row,
				array(
					'id'      => 9,
					'account' => $account,
				)
			),
			1,
			'mediavine-revenue-2026-05'
		);
		$this->assertSame( 42, $back->post_id );
		$this->assertSame( 7, $back->content_blog_id );
		$this->assertSame( 'resolved-post', $back->slug );
		$this->assertSame( 1500, $back->views );
		$this->assertSame( 12.3456, $back->revenue );
		$this->assertSame( '2026-05', $back->period_label );
		$this->assertSame( 'mediavine-revenue-2026-05', $back->import_batch );

		$unresolved = extrachill_analytics_revenue_ledger_row_from_record( $this->revenue_record( 'old-ghost.html', 1.0, 10 ) );
		$this->assertNull( $unresolved['object_ref'] );
		$this->assertNull( $unresolved['blog_id'] );
	}

	/**
	 * The revenue ARC reads ledger rows through revenue-query, chronologically.
	 */
	public function test_arc_reads_from_ledger_rows(): void {
		$this->store_records( $this->two_month_fixture() );
		$this->ledger->calls = array();

		$response = extrachill_analytics_revenue_timeseries_response( 1, false );

		$this->assertTrue( $response['success'] );
		$this->assertSame( array( '2026-04', '2026-05' ), wp_list_pluck( $response['series'], 'period' ) );
		$this->assertSame( 1, $response['series'][0]['pages'] );
		$this->assertSame( 500, $response['series'][0]['views'] );
		$this->assertSame( 4.0, $response['series'][0]['revenue'] );
		$this->assertSame( 2, $response['series'][1]['pages'] );
		$this->assertSame( 3000, $response['series'][1]['views'] );
		$this->assertSame( 15.5, $response['series'][1]['revenue'] );
		$this->assertSame( 287.5, $response['series'][1]['mom_pct'] );
		$this->assertSame( 19.5, $response['totals']['revenue'] );
		$this->assertSame( 'datamachine/revenue-query', $response['source']['ability'] );
		$this->assertSame( array(), $response['source']['truncated_snapshots'] );

		$abilities = array_unique( array_column( $this->ledger->calls, 0 ) );
		$this->assertSame( array( 'datamachine/revenue-query' ), array_values( $abilities ) );

		// Other blogs' snapshots never leak into the blog's ARC.
		$this->assertSame( array(), extrachill_analytics_revenue_timeseries_response( 7, false )['series'] );
	}

	/**
	 * Row-level reads scope by period label, batch, and window.
	 */
	public function test_get_rows_scopes_by_period_and_batch(): void {
		$this->store_records( $this->two_month_fixture() );

		$may = extrachill_analytics_revenue_get_rows(
			array(
				'blog_id'      => 1,
				'period_label' => '2026-05',
			)
		);
		$this->assertCount( 2, $may );
		$this->assertSame( array( 'resolved-post', 'old-ghost.html' ), wp_list_pluck( $may, 'slug' ) );

		$batch = extrachill_analytics_revenue_get_rows(
			array(
				'blog_id'      => 1,
				'import_batch' => 'mediavine-revenue-2026-04',
			)
		);
		$this->assertSame( array( '2026-04' ), array_values( array_unique( wp_list_pluck( $batch, 'period_label' ) ) ) );

		$window = extrachill_analytics_revenue_get_rows(
			array(
				'blog_id'      => 1,
				'period_start' => '2026-04-01',
				'period_end'   => '2026-04-30',
			)
		);
		$this->assertCount( 1, $window );
	}

	/**
	 * The production ingest store writes the snapshot through revenue-ingest only.
	 */
	public function test_ingest_store_writes_snapshot_to_ledger(): void {
		$store = new Extrachill_Analytics_Revenue_Store( 'replace', 'mediavine' );
		$this->assertTrue( $store->begin() );
		$this->assertSame( array(), $store->get_snapshot( 1, '2026-06', 'mediavine-abc-2026-06' ) );
		$record = array_merge(
			$this->revenue_record( 'june-post', 3.25, 300, 11, 1 ),
			array(
				'period_label' => '2026-06',
				'period_start' => '2026-06-01',
				'period_end'   => '2026-06-30',
				'import_batch' => 'mediavine-abc-2026-06',
			)
		);
		$this->assertTrue( $store->upsert( $record ) );
		$this->assertTrue( $store->commit() );

		$this->assertCount( 1, $this->ledger->rows );
		$this->assertSame( 'extrachill:blog-1:mediavine-abc-2026-06', $this->ledger->rows[0]['account'] );
		$this->assertSame( 'post:1:11', $this->ledger->rows[0]['object_ref'] );

		// Re-writing the snapshot replaces it in place.
		$store->begin();
		$existing = $store->get_snapshot( 1, '2026-06', 'mediavine-abc-2026-06' );
		$this->assertCount( 1, $existing );
		$store->upsert( array_merge( $record, array( 'revenue' => 5.0 ) ) );
		$store->delete_ids( array() );
		$this->assertTrue( $store->commit() );
		$this->assertCount( 1, $this->ledger->rows );
		$this->assertSame( '5.000000', $this->ledger->rows[0]['amount'] );

		// Undated snapshots fail closed: the ledger only stores dated windows.
		$store->begin();
		$store->upsert(
			array_merge(
				$record,
				array(
					'period_start' => '',
					'period_end'   => '',
				)
			)
		);
		$this->assertFalse( $store->commit() );
		$this->assertStringContainsString( 'dated period', $store->last_error() );
	}

	/**
	 * A period with more than 1000 rows is read in full by paging offset.
	 */
	public function test_snapshot_read_pages_past_query_row_limit(): void {
		$records = $this->large_period_fixture( 2345 );
		$this->store_records( $records );
		$this->assertCount( 2345, $this->ledger->rows );
		$this->ledger->calls = array();

		$snapshots = extrachill_analytics_revenue_ledger_snapshots( 1 );

		$this->assertCount( 1, $snapshots );
		$this->assertSame( 2345, $snapshots[0]['matched_rows'] );
		$this->assertSame( 2345, $snapshots[0]['returned_rows'] );
		$this->assertCount( 2345, $snapshots[0]['rows'] );
		$this->assertFalse( $snapshots[0]['truncated'] );
		$this->assertCount( 2345, array_unique( wp_list_pluck( $snapshots[0]['rows'], 'slug' ) ) );

		$offsets = array();
		foreach ( $this->ledger->calls as $call ) {
			if ( ! empty( $call[1]['include_rows'] ) ) {
				$offsets[] = $call[1]['offset'];
			}
		}
		$this->assertSame( array( 0, 1000, 2000 ), $offsets );
	}

	/**
	 * The ARC total for a >1000-row period equals the full sum, not the first page.
	 */
	public function test_arc_totals_equal_full_sum_past_row_limit(): void {
		$records = $this->large_period_fixture( 1537 );
		$this->store_records( $records );

		$expected_revenue = 0.0;
		$expected_views   = 0;
		foreach ( $records as $row ) {
			$expected_revenue += (float) $row['revenue'];
			$expected_views   += (int) $row['views'];
		}

		$response = extrachill_analytics_revenue_timeseries_response( 1, false );

		$this->assertSame( array( '2026-10' ), wp_list_pluck( $response['series'], 'period' ) );
		$this->assertSame( 1537, $response['series'][0]['pages'] );
		$this->assertSame( $expected_views, $response['series'][0]['views'] );
		$this->assertEqualsWithDelta( $expected_revenue, $response['series'][0]['revenue'], 0.01 );
		$this->assertEqualsWithDelta( $expected_revenue, $response['totals']['revenue'], 0.01 );
		$this->assertSame( array(), $response['source']['truncated_snapshots'] );
	}

	/**
	 * A provider that ignores offset terminates and the snapshot stays truncated.
	 */
	public function test_offset_ignoring_provider_terminates_and_flags_truncated(): void {
		$this->store_records( $this->large_period_fixture( 2345 ) );

		foreach ( array( false, true ) as $echo ) {
			$this->ledger->ignore_offset       = true;
			$this->ledger->echo_ignored_offset = $echo;
			$this->ledger->calls               = array();

			$snapshots = extrachill_analytics_revenue_ledger_snapshots( 1 );

			$this->assertCount( 1, $snapshots );
			$this->assertSame( 2345, $snapshots[0]['matched_rows'] );
			$this->assertSame( 1000, $snapshots[0]['returned_rows'] );
			$this->assertTrue( $snapshots[0]['truncated'] );
			// Coverage query + at most ceil(2345 / 1000) + 1 row pages.
			$this->assertLessThanOrEqual( 5, count( $this->ledger->calls ) );

			$response = extrachill_analytics_revenue_timeseries_response( 1, false );
			$this->assertSame( array( 'extrachill:blog-1:mediavine-revenue-2026-10' ), $response['source']['truncated_snapshots'] );
		}
	}

	/**
	 * Store records through the production ingest store, one write per snapshot.
	 *
	 * @param array<int, array> $records Revenue records.
	 */
	private function store_records( array $records ): void {
		$snapshots = array();
		foreach ( $records as $record ) {
			$snapshots[ $record['import_batch'] ][] = $record;
		}
		foreach ( $snapshots as $snapshot ) {
			$store = new Extrachill_Analytics_Revenue_Store( 'replace', 'mediavine' );
			$this->assertTrue( $store->begin() );
			foreach ( $snapshot as $record ) {
				$this->assertTrue( $store->upsert( $record ) );
			}
			$this->assertTrue( $store->commit(), $store->last_error() );
		}
	}

	/**
	 * Fixture: one 2026-10 snapshot with $count distinct URL rows.
	 *
	 * @param int $count Rows.
	 * @return array<int, array>
	 */
	private function large_period_fixture( int $count ): array {
		$rows = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$rows[] = array_merge(
				$this->revenue_record( 'post-' . $i, round( 0.01 + ( $i % 97 ) * 0.0317, 4 ), 10 + ( $i % 13 ) ),
				array(
					'id'           => $i,
					'period_label' => '2026-10',
					'period_start' => '2026-10-01',
					'period_end'   => '2026-10-31',
					'import_batch' => 'mediavine-revenue-2026-10',
				)
			);
		}
		return $rows;
	}

	/**
	 * Fixture: two May rows (one resolved, one unresolved) and one April row.
	 *
	 * @return array<int, array>
	 */
	private function two_month_fixture(): array {
		$april = array_merge(
			$this->revenue_record( 'april-post', 4.0, 500, 5, 1 ),
			array(
				'id'           => 3,
				'period_label' => '2026-04',
				'period_start' => '2026-04-01',
				'period_end'   => '2026-04-30',
				'import_batch' => 'mediavine-revenue-2026-04',
			)
		);
		return array(
			array_merge( $this->revenue_record( 'resolved-post', 12.5, 1500, 42, 7 ), array( 'id' => 1 ) ),
			array_merge( $this->revenue_record( 'old-ghost.html', 3.0, 1500 ), array( 'id' => 2 ) ),
			$april,
		);
	}

	/**
	 * Build one revenue record.
	 *
	 * @param string $slug            Slug.
	 * @param float  $revenue         Revenue.
	 * @param int    $views           Views.
	 * @param int    $post_id         Resolved post id (0 = unresolved).
	 * @param int    $content_blog_id Owning content blog.
	 * @return array
	 */
	private function revenue_record( string $slug, float $revenue, int $views, int $post_id = 0, int $content_blog_id = 0 ): array {
		return array(
			'id'                       => 1,
			'blog_id'                  => '1',
			'slug'                     => $slug,
			'url'                      => '/' . $slug . '/',
			'post_id'                  => $post_id > 0 ? (string) $post_id : null,
			'content_blog_id'          => $content_blog_id > 0 ? (string) $content_blog_id : null,
			'canonical_url'            => $post_id > 0 ? 'https://extrachill.com/' . $slug . '/' : '',
			'views'                    => (string) $views,
			'revenue'                  => (string) $revenue,
			'rpm'                      => '8.2300',
			'cpm'                      => '2.1000',
			'viewability'              => '71.5000',
			'fill_rate'                => '93.0000',
			'impressions_per_pageview' => '3.4000',
			'period_label'             => '2026-05',
			'period_start'             => '2026-05-01',
			'period_end'               => '2026-05-31',
			'import_batch'             => 'mediavine-revenue-2026-05',
			'imported_at'              => '2026-06-02 00:00:00',
		);
	}
}

<?php
/**
 * Revenue diagnostics against the real Data Machine Business revenue ledger.
 *
 * @package ExtraChill\Analytics
 */

use DataMachineBusiness\Abilities\Revenue\RevenueLedger;

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';
require_once __DIR__ . '/class-fake-revenue-ledger-ability.php';

/**
 * Stores Mediavine page revenue through ingestion, then diagnoses it.
 */
final class RevenueLedgerDiagnosticsTest extends Extrachill_Analytics_TestCase {

	/**
	 * Site earning the revenue.
	 *
	 * @var int
	 */
	private $blog_id;

	/**
	 * Posts earning revenue, by slug.
	 *
	 * @var array<string, int>
	 */
	private $posts = array();

	/**
	 * Start each test on a site with an empty ledger, as a super administrator.
	 */
	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		RevenueLedger::create_table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', RevenueLedger::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test cleanup.
		if ( 'WP_SQLite_DB' === get_class( $wpdb ) ) {
			// SQLite has no advisory locks, which ingestion takes per period.
			add_filter( 'query', static fn( $query ) => preg_match( '/^\s*SELECT (GET|RELEASE)_LOCK\(/', $query ) ? 'SELECT 1' : $query );
		}
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		$this->blog_id = $this->create_blog( 'revenue.example.org' );
		switch_to_blog( $this->blog_id );
		foreach ( array( 'one', 'two' ) as $slug ) {
			$this->posts[ $slug ] = self::factory()->post->create( array( 'post_name' => $slug ) );
		}
	}

	/**
	 * Return to the main site.
	 */
	public function tear_down(): void {
		restore_current_blog();
		parent::tear_down();
	}

	/**
	 * One page of Mediavine revenue.
	 *
	 * @param string $slug    Post slug.
	 * @param float  $revenue Revenue.
	 * @param array  $metrics Metric overrides.
	 * @return array
	 */
	private function page( string $slug, float $revenue, array $metrics = array() ): array {
		return array_merge(
			array(
				'slug'                     => '/' . $slug . '/',
				'post_id'                  => $this->posts[ $slug ],
				'views'                    => 100,
				'revenue'                  => $revenue,
				'rpm'                      => $revenue * 10,
				'cpm'                      => 8.0,
				'viewability'              => 70.0,
				'fill_rate'                => 80.0,
				'impressions_per_pageview' => 2.1,
			),
			$metrics
		);
	}

	/**
	 * Ingest one month of Mediavine revenue.
	 *
	 * @param string $period Month (YYYY-MM).
	 * @param array  $pages  Pages.
	 * @param array  $args   Ingestion overrides.
	 * @return string Import batch.
	 */
	private function ingest( string $period, array $pages, array $args = array() ): string {
		$result = extrachill_analytics_revenue_ingest_rows( $pages, array_merge( array( 'period' => $period ), $args ) );
		$this->assertTrue( $result['success'], $result['error'] ?? '' );
		return $result['identity']['import_batch'];
	}

	/**
	 * Diagnose a scope and return one check.
	 *
	 * @param string $name  Check name.
	 * @param array  $scope Diagnostics input.
	 * @return array
	 */
	private function check( string $name, array $scope = array() ): array {
		$result = wp_get_ability( 'extrachill/get-content-revenue-diagnostics' )->execute( $scope );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'], $result['error'] ?? '' );
		return array_column( $result['checks'], null, 'check' )[ $name ];
	}

	/**
	 * Each scope option reconciles, counting only current snapshots inside it.
	 */
	public function test_healthy_mediavine_revenue_reconciles_in_every_scope(): void {
		$this->ingest( '2026-04', array( $this->page( 'one', 1.25 ) ) );
		$this->ingest( '2026-05', array( $this->page( 'one', 900.0 ), $this->page( 'two', 90.0 ) ) );
		// Fetching May again supersedes both rows above.
		$may    = $this->ingest( '2026-05', array( $this->page( 'one', 4.123456 ) ) );
		$manual = $this->ingest(
			'2026-05',
			array( $this->page( 'two', 2.5 ) ),
			array(
				'mode'     => 'additive',
				'snapshot' => 'manual-2026-05',
			)
		);
		// Another blog whose account starts with the same digits.
		$other = wp_get_ability( 'datamachine/revenue-ingest' )->execute(
			array(
				'source'       => 'mediavine',
				'account'      => 'extrachill:blog-' . $this->blog_id . '1:' . $may,
				'start_date'   => '2026-05-01',
				'end_date'     => '2026-05-31',
				'import_batch' => $may,
				'rows'         => array(
					array(
						'kind'     => 'ad_revenue',
						'amount'   => '500.000000',
						'currency' => 'USD',
						'url'      => '/elsewhere/',
					),
				),
			)
		);
		$this->assertIsArray( $other );

		$scopes = array(
			'whole store'      => array( array(), 3, 7.8735 ),
			'blog'             => array( array( 'blog_id' => $this->blog_id ), 3, 7.8735 ),
			'period'           => array( array( 'period' => '2026-05' ), 2, 6.6235 ),
			'window'           => array(
				array(
					'period_start' => '2026-04-01',
					'period_end'   => '2026-04-30',
				),
				1,
				1.25,
			),
			'batch'            => array( array( 'import_batch' => $may ), 1, 4.1235 ),
			'additive batch'   => array( array( 'import_batch' => $manual ), 1, 2.5 ),
			'batch and period' => array(
				array(
					'import_batch' => $may,
					'period'       => '2026-05',
				),
				1,
				4.1235,
			),
		);
		foreach ( $scopes as $name => list( $scope, $rows, $revenue ) ) {
			$check = $this->check( 'totals_reconciliation', $scope );
			$this->assertSame( 'pass', $check['status'], $name . ': ' . implode( ' ', $check['evidence'] ) );
			$this->assertSame( $rows, $check['totals']['independent']['rows'], $name );
			$this->assertSame( $revenue, $check['totals']['independent']['revenue'], $name );
		}
	}

	/**
	 * Row reads that disagree with the stored amounts still fail.
	 */
	public function test_revenue_that_differs_from_the_stored_amounts_fails(): void {
		$this->ingest( '2026-05', array( $this->page( 'one', 4.5 ), $this->page( 'two', 2.5 ) ) );
		add_filter(
			'extrachill_analytics_revenue_ledger_ability',
			static function ( $ability, $name ) {
				if ( 'datamachine/revenue-query' !== $name ) {
					return $ability;
				}
				return new Fake_Revenue_Ledger_Ability(
					static function ( array $input ) {
						$result = wp_get_ability( 'datamachine/revenue-query' )->execute( $input );
						if ( ! empty( $result['rows'] ) ) {
							$result['rows'][0]['amount'] = '3.500000';
						}
						return $result;
					}
				);
			},
			10,
			2
		);

		$check = $this->check( 'totals_reconciliation' );

		$this->assertSame( 'fail', $check['status'] );
		$this->assertSame( 6.0, $check['totals']['row_sum']['revenue'] );
		$this->assertSame( 7.0, $check['totals']['independent']['revenue'] );
		$this->assertSame( $check['totals']['row_sum']['rows'], $check['totals']['independent']['rows'] );
	}

	/**
	 * Merging URL variants that are all at 100% stores a hair more than 100, which is valid.
	 */
	public function test_full_percentages_stored_just_above_100_are_valid(): void {
		global $wpdb;
		$full = array(
			'viewability' => 100.0,
			'fill_rate'   => 100.0,
		);
		$this->ingest(
			'2026-05',
			array(
				$this->page( 'one', 1.0, array( 'views' => 1 ) + $full ),
				$this->page(
					'one',
					1.0,
					array(
						'slug'                     => '/one/?ref=feed',
						'views'                    => 3,
						'impressions_per_pageview' => 1.7,
					) + $full
				),
			)
		);
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT metrics FROM %i', RevenueLedger::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads what ingestion stored.
		$this->assertStringContainsString( '"viewability":100.00000000000001', $stored );

		$this->assertSame( 'pass', $this->check( 'negative_impossible_values' )['status'] );
	}

	/**
	 * Percentages really above 100 still fail.
	 */
	public function test_percentages_above_100_fail(): void {
		$this->ingest( '2026-05', array( $this->page( 'one', 1.0, array( 'viewability' => 100.5 ) ), $this->page( 'two', 1.0, array( 'fill_rate' => 100.5 ) ) ) );

		$check = $this->check( 'negative_impossible_values' );

		$this->assertSame( 'fail', $check['status'] );
		$this->assertCount( 2, $check['totals']['samples'] );
	}
}

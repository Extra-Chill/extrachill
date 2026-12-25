<?php
/**
 * `wp extrachill analytics revenue` from Mediavine's API to the real revenue ledger and back.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use DataMachineBusiness\Abilities\Revenue\RevenueLedger;
use ExtraChill\CLI\Commands\Analytics\RevenueCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\CLI\Tests\Support\TestAbilities;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';
require_once dirname( __DIR__ ) . '/support/TestAbilities.php';

final class RevenueCommandTest extends CommandTestCase {
	use AnalyticsEvents;
	use TestAbilities;

	private const REPORTS     = 'datamachine/mediavine-reports';
	private const INGEST      = 'extrachill/ingest-revenue';
	private const PAGES       = 'extrachill/get-content-revenue-pages';
	private const DIAGNOSTICS = 'extrachill/get-content-revenue-diagnostics';
	private const RELAY_ID    = 'SW50ZXJuYWxTaXRlOjQy'; // Site 42, as Mediavine identifies it.

	/**
	 * Ad source of the diagnosed revenue. The ledger leaves Mediavine page rows out of its
	 * totals, so diagnostics report them as not reconciling however healthy they are.
	 */
	private const OTHER_SOURCE = 'raptive';

	private const MAY = array(
		'start'  => '2026-05-01',
		'end'    => '2026-05-31',
		'period' => '2026-05',
	);

	/** Pages Mediavine reports, by the start date asked for. A string is an API error. */
	private array $mediavine = array();

	/** Start and end of the reports Mediavine says it covered. */
	private array $covered = array( '2026/05/02', '2026/05/30' );

	/** @var array[] Report requests Mediavine received. */
	private array $report_requests = array();

	/** Article earning revenue at /one/. */
	private int $article_id;

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$this->become_administrator();
		RevenueLedger::create_table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', RevenueLedger::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Starts every test with an empty ledger.
		// Revenue belongs to the production hostname.
		add_filter( 'pre_option_home', static fn( $home ) => ms_is_switched() ? $home : 'https://extrachill.com' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->article_id = $this->publish_news( 'one' );
		update_site_option(
			'datamachine_mediavine_config',
			array(
				'email'    => 'ads@example.com',
				'password' => 'not-a-real-password',
				'site_id'  => '42',
			)
		);
		add_filter( 'pre_http_request', array( $this, 'answer_as_mediavine' ), 10, 3 );
		$this->mediavine['2026-05-01'] = array( $this->reported_page( '/one/' ) );
	}

	private function publish_news( string $slug ): int {
		$category = get_term_by( 'slug', 'news', 'category' );
		return self::factory()->post->create(
			array(
				'post_name'     => $slug,
				'post_title'    => 'News ' . $slug,
				'post_category' => array( $category ? $category->term_id : self::factory()->category->create( array( 'slug' => 'news' ) ) ),
			)
		);
	}

	/** One page of Mediavine's report. */
	private function reported_page( string $path, array $metrics = array() ): array {
		return $metrics + array(
			'path'                   => $path,
			'pageviews'              => 100,
			'pageRevenue'            => 4.5,
			'rpm'                    => 45,
			'cpm'                    => 8,
			'viewability'            => 0.7,
			'fillrate'               => 0.8,
			'impressionsPerPageView' => 2.1,
		);
	}

	/** Answer the sign-in and page reports of Mediavine's GraphQL API; every other request fails. */
	public function answer_as_mediavine( $response, array $request, string $url ) {
		unset( $response );
		if ( 'https://api-publishers.mediavine.com/graphql' !== $url ) {
			return new \WP_Error( 'unexpected_request', "Unexpected request to {$url}." );
		}
		$body = json_decode( $request['body'], true );
		if ( 'LoginFormMutation' === $body['operationName'] ) {
			$answer = array(
				'data' => array(
					'unidashSignIn' => array(
						'accessToken' => 'test-token',
						'expiresIn'   => 3600,
					),
				),
			);
		} else {
			$asked                   = $body['variables']['data'];
			$this->report_requests[] = $asked;
			$pages                   = $this->mediavine[ substr( $asked['startDate'], 0, 10 ) ] ?? 'No such report.';
			$answer                  = is_string( $pages )
				? array( 'errors' => array( array( 'message' => $pages ) ) )
				: array(
					'data' => array(
						'pagesSummary' => array(
							'meta'  => array(
								'totalCount'  => count( $pages ),
								'reportStart' => $this->covered[0],
								'reportEnd'   => $this->covered[1],
							),
							'pages' => $pages,
						),
					),
				);
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $answer ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** A revenue subcommand, ready to run. */
	private function command( string $subcommand, array $assoc_args = array() ): \Closure {
		return static fn() => ( new RevenueCommand() )->$subcommand( array(), $assoc_args );
	}

	/** Rows stored in the ledger, oldest first. */
	private function ledger(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', RevenueLedger::table_name() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads what the command stored.
	}

	/** Store last month's revenue, one row per page, as an earlier fetch would have. */
	private function store_last_month( array $rows, string $source = 'mediavine' ): string {
		$start  = gmdate( 'Y-m-01', strtotime( 'first day of last month' ) );
		$period = substr( $start, 0, 7 );
		$result = wp_get_ability( self::INGEST )->execute(
			array(
				'rows'         => $rows,
				'source'       => $source,
				'source_site'  => self::RELAY_ID,
				'period'       => $period,
				'period_start' => $start,
				'period_end'   => gmdate( 'Y-m-t', strtotime( $start ) ),
			)
		);
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'], $result['error'] ?? '' );
		return $period;
	}

	/** One page's revenue as the ingest ability takes it. */
	private function earned( string $slug, array $metrics = array() ): array {
		return $metrics + array(
			'slug'                     => $slug,
			'views'                    => 100,
			'revenue'                  => 4.5,
			'rpm'                      => 45.0,
			'cpm'                      => 8.0,
			'viewability'              => 0.7,
			'fill_rate'                => 0.8,
			'impressions_per_pageview' => 2.1,
		);
	}

	public function test_fetch_dry_run_hands_the_source_rows_and_provenance_to_ingestion(): void {
		$dry_run = self::MAY + array(
			'site-id' => '42',
			'dry-run' => true,
		);

		$this->run_cli( $this->command( 'fetch', $dry_run ) );

		$this->assertSame(
			array(
				array(
					'action'  => 'backfill',
					'periods' => array(
						array(
							'period'     => '2026-05',
							'start_date' => '2026-05-01',
							'end_date'   => '2026-05-31',
						),
					),
					'site_id' => '42',
				),
			),
			$this->ability_inputs( self::REPORTS )
		);
		$this->assertSame( self::RELAY_ID, $this->report_requests[0]['siteId'] );
		$this->assertSame(
			array(
				array(
					'rows'         => array( $this->earned( '/one/' ) ),
					'hostname'     => 'extrachill.com',
					'source'       => 'mediavine',
					'source_site'  => self::RELAY_ID,
					'period'       => '2026-05',
					'period_start' => '2026-05-01',
					'period_end'   => '2026-05-31',
					'mode'         => 'replace',
					'snapshot'     => '',
					'dry_run'      => true,
				),
			),
			$this->ability_inputs( self::INGEST ),
			'The requested window wins over the days Mediavine says it covered.'
		);
		$this->assertStringContainsString( 'rows 1 - resolved 1 - unresolved 0 - inserted 1 - replaced 0 (DRY RUN)', end( $this->cli->output ) );
		$this->assertSame( array(), $this->ledger() );
	}

	public function test_fetching_a_period_again_replaces_its_snapshot(): void {
		$this->run_cli( $this->command( 'fetch', self::MAY ) );
		$first = $this->ledger();
		$this->assertCount( 1, $first );
		$this->assertSame( '4.500000', $first[0]['amount'] );
		$this->assertSame( "post:1:{$this->article_id}", $first[0]['object_ref'] );

		$this->mediavine['2026-05-01'] = array( $this->reported_page( '/one/', array( 'pageRevenue' => 6 ) ) );
		$this->run_cli( $this->command( 'fetch', self::MAY ) );

		$second = $this->ledger();
		$this->assertCount( 1, $second );
		$this->assertSame( '6.000000', $second[0]['amount'] );
		$this->assertSame( $first[0]['account'], $second[0]['account'] );
		$inputs = $this->ability_inputs( self::INGEST );
		unset( $inputs[0]['rows'], $inputs[1]['rows'] );
		$this->assertSame( $inputs[0], $inputs[1] );
		$this->assertStringContainsString( 'Re-fetching a period replaces its deterministic snapshot.', end( $this->cli->output ) );
	}

	public function test_additive_fetch_keeps_the_named_snapshot_beside_the_first(): void {
		$this->run_cli( $this->command( 'fetch', self::MAY ) );
		$this->run_cli(
			$this->command(
				'fetch',
				self::MAY + array(
					'mode'     => 'additive',
					'snapshot' => 'manual-2026-05',
				)
			)
		);

		$input = $this->ability_inputs( self::INGEST )[1];
		$this->assertSame( 'additive', $input['mode'] );
		$this->assertSame( 'manual-2026-05', $input['snapshot'] );
		$accounts = array_column( $this->ledger(), 'account' );
		$this->assertCount( 2, $accounts );
		$this->assertStringEndsWith( ':manual-2026-05', $accounts[1] );
		$this->assertNotSame( $accounts[0], $accounts[1] );
	}

	/** @dataProvider provide_invalid_fetches */
	public function test_fetch_refuses_invalid_input_before_asking_mediavine( array $assoc_args, string $reason ): void {
		$this->assertStringContainsString( $reason, $this->command_error( $this->command( 'fetch', $assoc_args ) ) );
		$this->assertSame( array(), $this->ability_inputs( self::REPORTS ) );
		$this->assertSame( array(), $this->report_requests );
	}

	public static function provide_invalid_fetches(): array {
		return array(
			'empty period label'        => array( array( 'periods' => '[{"period":"","start_date":"2026-05-01","end_date":"2026-05-31"}]' ), 'non-empty period' ),
			'duplicate period label'    => array( array( 'periods' => '[{"period":"2026-05","start_date":"2026-05-01","end_date":"2026-05-31"},{"period":"2026-05","start_date":"2026-06-01","end_date":"2026-06-30"}]' ), 'Duplicate period label: 2026-05.' ),
			'impossible date'           => array( array( 'periods' => '[{"period":"2026-05","start_date":"2026-02-30","end_date":"2026-05-31"}]' ), 'valid start_date and end_date' ),
			'additive without snapshot' => array( self::MAY + array( 'mode' => 'additive' ), '--snapshot is required' ),
		);
	}

	public function test_one_failed_period_stops_the_fetch_before_any_ingestion(): void {
		$this->mediavine['2026-06-01'] = 'Mediavine timeout';

		$error = $this->command_error( $this->command( 'fetch', array( 'periods' => '[{"period":"2026-05","start_date":"2026-05-01","end_date":"2026-05-31"},{"period":"2026-06","start_date":"2026-06-01","end_date":"2026-06-30"}]' ) ) );

		$this->assertStringContainsString( 'no revenue was ingested: 2026-06: ', $error );
		$this->assertStringContainsString( 'Mediavine timeout', $error );
		$this->assertSame( array(), $this->ability_inputs( self::INGEST ) );
		$this->assertSame( array(), $this->ledger() );
	}

	public function test_fetch_uses_the_requested_window_when_mediavine_names_none(): void {
		$this->covered = array( null, null );

		$this->run_cli( $this->command( 'fetch', self::MAY ) );

		$input = $this->ability_inputs( self::INGEST )[0];
		$this->assertSame( array( '2026-05-01', '2026-05-31' ), array( $input['period_start'], $input['period_end'] ) );
		$stored = $this->ledger()[0];
		$this->assertSame( array( '2026-05-01', '2026-05-31' ), array( $stored['period_start'], $stored['period_end'] ) );
	}

	public function test_pages_forwards_its_filters_and_prints_the_pages_as_calculated(): void {
		$this->publish_news( 'two' );
		$this->publish_news( 'three' );
		$period = $this->store_last_month(
			array(
				$this->earned( '/one/' ),
				$this->earned( '/two/', array( 'cpm' => 3.0 ) ),
				$this->earned( '/three/', array( 'views' => 50 ) ),
				$this->earned( '/', array( 'cpm' => 5.0 ) ),
			)
		);

		$this->run_cli(
			$this->command(
				'pages',
				array(
					'period'    => $period,
					'cohort'    => 'all',
					'min-views' => 100,
					'sort-by'   => 'cpm',
					'order'     => 'asc',
					'limit'     => 5,
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'period'       => $period,
					'period_start' => '',
					'period_end'   => '',
					'import_batch' => '',
					'blog_id'      => 0,
					'hostname'     => '',
					'cohort'       => 'all',
					'min_views'    => 100,
					'sort_by'      => 'cpm',
					'order'        => 'asc',
					'limit'        => 5,
				),
			),
			$this->ability_inputs( self::PAGES )
		);
		$rows = $this->cli->tables()[0];
		$this->assertSame( array( '3', '5', '8' ), array_column( $rows, 'cpm' ) );
		$this->assertSame( array( 'resolved', 'unresolved', 'resolved' ), array_column( $rows, 'cohort' ) );
		$this->assertSame( array( '45', '4.5' ), array( $rows[2]['derived_rpm'], $rows[2]['dollars_per_page'] ) );
		$this->assertArrayHasKey( 'benchmark_score', $rows[2] );
	}

	public function test_pages_csv_holds_page_rows_and_json_the_whole_result(): void {
		$this->store_last_month( array( $this->earned( '/one/' ) ) );

		$this->run_cli( $this->command( 'pages', array( 'format' => 'csv' ) ) );
		$csv = $this->cli->csv();
		$this->assertCount( 1, $csv );
		$this->assertSame( array( (string) $this->article_id, 'News one' ), array( $csv[0]['post_id'], $csv[0]['title'] ) );

		$this->run_cli( $this->command( 'pages', array( 'format' => 'json' ) ) );
		$this->assertSame( $this->through_json( $this->ability_results( self::PAGES )[1] ), $this->cli->json() );
	}

	public function test_diagnose_succeeds_when_checks_pass_or_warn(): void {
		$this->store_last_month( array( $this->earned( '/one/' ) ), self::OTHER_SOURCE );
		// Without a working ad integration the policy says no ads ran, which contradicts the revenue.
		$this->run_cli( $this->command( 'diagnose' ) );
		$this->assertStringEndsWith( ' - WARNING', $this->cli->output[0] );
		$this->assertSame( 'warning', array_column( $this->cli->tables()[0], 'status', 'check' )['ad_policy_consistency'] );

		add_filter(
			'extrachill_ad_integration_health',
			static fn() => array(
				'available'         => true,
				'delivery_detected' => true,
			),
			PHP_INT_MAX
		);
		$this->run_cli( $this->command( 'diagnose' ) );
		$this->assertSame( array( 'pass' ), array_values( array_unique( array_column( $this->cli->tables()[0], 'status' ) ) ) );
		$this->assertStringEndsWith( ' - PASS', $this->cli->output[0] );
	}

	public function test_diagnose_csv_holds_one_check_per_row_with_evidence_and_totals_as_json(): void {
		$this->store_last_month( array( $this->earned( '/one/' ) ), self::OTHER_SOURCE );

		$this->run_cli( $this->command( 'diagnose', array( 'format' => 'csv' ) ) );

		$checks = $this->ability_results( self::DIAGNOSTICS )[0]['checks'];
		$rows   = $this->cli->csv();
		$this->assertCount( count( $checks ), $rows );
		foreach ( $checks as $index => $check ) {
			$this->assertSame( $check['check'], $rows[ $index ]['check'] );
			$this->assert_csv_cell( $check['evidence'], $rows[ $index ]['evidence'], 'evidence' );
			$this->assert_csv_cell( $check['totals'], $rows[ $index ]['totals'], 'totals' );
		}
	}

	public function test_diagnose_fails_after_printing_when_a_check_fails(): void {
		$this->store_last_month( array( $this->earned( '/one/', array( 'fill_rate' => 140.0 ) ) ), self::OTHER_SOURCE );

		$error = $this->command_error( $this->command( 'diagnose', array( 'format' => 'json' ) ) );

		$this->assertSame( 'Revenue diagnostics reported failures.', $error );
		$printed = $this->printed_result( self::DIAGNOSTICS );
		$this->assertSame( 'fail', $printed['overall_status'] );
		$this->assertSame( array( 'negative_impossible_values' ), array_keys( array_column( $printed['checks'], 'status', 'check' ), 'fail', true ) );
	}

	public function test_rollup_csv_holds_one_format_per_row(): void {
		$this->store_last_month( array( $this->earned( '/one/' ) ) );

		$this->run_cli( $this->command( 'rollup', array( 'format' => 'csv' ) ) );

		$rows = $this->cli->csv();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'news', '1', '100', '4.5' ), array( $rows[0]['bucket'], $rows[0]['pages'], $rows[0]['views'], $rows[0]['revenue'] ) );
	}

	public function test_arc_csv_holds_one_period_per_row(): void {
		$period = $this->store_last_month( array( $this->earned( '/one/' ) ) );

		$this->run_cli( $this->command( 'arc', array( 'format' => 'csv' ) ) );

		$rows = $this->cli->csv();
		$this->assertCount( 1, $rows );
		$this->assertSame( array( $period, '100', '4.5' ), array( $rows[0]['period'], $rows[0]['views'], $rows[0]['revenue'] ) );
	}

	public function test_pages_names_the_owner_of_a_missing_ability(): void {
		$this->remove_ability( self::PAGES );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assertSame(
			'extrachill/get-content-revenue-pages ability not found. Is Extra Chill Analytics active and up to date?',
			$this->command_error( $this->command( 'pages' ) )
		);
	}
}

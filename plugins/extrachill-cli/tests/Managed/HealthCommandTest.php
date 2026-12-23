<?php
/**
 * `wp extrachill platform health` over the real owner abilities of a multisite network (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use DataMachine\Abilities\Job\JobsSummaryAbility;
use ExtraChill\CLI\Commands\Platform\HealthCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class HealthCommandTest extends CommandTestCase {
	use AnalyticsEvents;
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const GAP          = HealthCommand::GAP;
	private const JOBS         = 'datamachine/get-jobs-summary';
	private const GA           = 'datamachine/google-analytics';
	private const REST_5XX     = 'extrachill/get-rest-5xx-summary';
	private const DIGEST_ROUTE = '/wp-json/wp-abilities/v1/abilities/' . HealthCommand::DIGEST_ABILITY . '/run';

	private const FAILING_ROUTE = '/wp-abilities/v1/abilities/(?P<name>[a-zA-Z0-9\-\/]+?)/run [extrachill/resolve-experiment-assignment]';

	/** Live channel split of events.extrachill.com, 2026-09-16 to 10-14: sessions, engaged, average duration. */
	private const EVENTS_CHANNELS = array(
		'Direct'         => array( 86648, 11414, '6.79216612281876' ),
		'Organic Search' => array( 30445, 18520, '73.310301704582031' ),
		'Unassigned'     => array( 3982, 32, '3.4244342604218985' ),
		'AI Assistant'   => array( 689, 357, '82.128227625544255' ),
	);

	/** What Google Analytics answers. */
	private array $ga_report;

	/** @var string[] "METHOD URL" of each request that left the site. */
	private array $requests = array();

	/** What the Events site answers over HTTP: a body, or an error. */
	private string|\WP_Error $events_site_reply;

	private string $error_log;

	private string $installed_error_log;

	/** The scorecard is read from the main site, as WP-CLI does by default. */
	public function set_up(): void {
		$this->enter_events_site();
		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		$this->become_administrator();

		$this->installed_error_log = (string) ini_get( 'error_log' );
		$this->error_log           = wp_tempnam( 'health-error-log' );
		ini_set( 'error_log', $this->error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The report reads this log, and it must hold only the test's errors.
		delete_site_option( EC_ANALYTICS_REST_5XX_OPTION );

		// Google Analytics lives in Data Machine Business and needs Google credentials.
		$this->ga_report = $this->channel_report( array() );
		$this->replace_ability( self::GA, fn() => $this->ga_report, array( 'input_schema' => $this->ga_schema() ) );

		$this->events_site_reply = new \WP_Error( 'http_request_failed', 'Connection refused' );
		add_filter(
			'pre_http_request',
			function ( $response, $request, $url ) {
				$this->requests[] = $request['method'] . ' ' . $request['headers']['Host'] . ' ' . wp_parse_url( $url, PHP_URL_PATH );
				return is_wp_error( $this->events_site_reply ) ? $this->events_site_reply : array(
					'headers'  => array(),
					'body'     => $this->events_site_reply,
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	/** @after */
	public function restore_error_log(): void {
		ini_set( 'error_log', $this->installed_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the installed value.
		wp_delete_file( $this->error_log );
	}

	/** The input schema Data Machine Business publishes for `aggregate_report`. */
	private function ga_schema(): array {
		$dimensions = array( 'browser', 'country', 'countryId', 'date', 'deviceCategory', 'eventName', 'firstUserDefaultChannelGroup', 'firstUserMedium', 'firstUserSource', 'hostName', 'landingPage', 'month', 'newVsReturning', 'operatingSystem', 'pagePath', 'pageTitle', 'region', 'sessionCampaignName', 'sessionDefaultChannelGroup', 'sessionMedium', 'sessionSource', 'week' );
		$metrics    = array( 'activeUsers', 'averageSessionDuration', 'bounceRate', 'engagedSessions', 'engagementRate', 'eventCount', 'eventsPerSession', 'keyEvents', 'newUsers', 'screenPageViews', 'screenPageViewsPerSession', 'sessionKeyEventRate', 'sessions', 'sessionsPerUser', 'totalUsers', 'userKeyEventRate' );
		$day        = array(
			'type'    => 'string',
			'pattern' => '^\\d{4}-\\d{2}-\\d{2}$',
		);
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'action', 'date_range', 'metrics' ),
			'properties'           => array(
				'action'     => array(
					'type' => 'string',
					'enum' => array( 'aggregate_report' ),
				),
				'date_range' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'start_date', 'end_date' ),
					'properties'           => array(
						'start_date' => $day,
						'end_date'   => $day,
					),
				),
				'dimensions' => array(
					'type'        => 'array',
					'maxItems'    => 3,
					'uniqueItems' => true,
					'items'       => array(
						'type' => 'string',
						'enum' => $dimensions,
					),
				),
				'metrics'    => array(
					'type'        => 'array',
					'minItems'    => 1,
					'maxItems'    => 8,
					'uniqueItems' => true,
					'items'       => array(
						'type' => 'string',
						'enum' => $metrics,
					),
				),
				'filters'    => array(
					'type'     => 'array',
					'maxItems' => 4,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'field_name', 'match_type', 'value' ),
						'properties'           => array(
							'field_name' => array(
								'type' => 'string',
								'enum' => $dimensions,
							),
							'match_type' => array(
								'type' => 'string',
								'enum' => array( 'EXACT', 'CONTAINS', 'BEGINS_WITH', 'ENDS_WITH' ),
							),
							'value'      => array(
								'type'      => 'string',
								'minLength' => 1,
								'maxLength' => 200,
							),
						),
					),
				),
				'limit'      => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);
	}

	/** Report rows as `aggregate_report` returns them: metric values are strings keyed by name. */
	private function channel_rows( array $channels ): array {
		$rows = array();
		foreach ( $channels as $channel => list( $sessions, $engaged, $duration ) ) {
			$rows[] = array(
				'dimensions' => array( 'sessionDefaultChannelGroup' => $channel ),
				'metrics'    => array(
					'sessions'               => (string) $sessions,
					'engagedSessions'        => (string) $engaged,
					'averageSessionDuration' => (string) $duration,
				),
			);
		}
		return $rows;
	}

	private function channel_report( array $channels ): array {
		return array(
			'success' => true,
			'action'  => 'aggregate_report',
			'reports' => array( array( 'rows' => $this->channel_rows( $channels ) ) ),
		);
	}

	private function health( string $format, array $assoc_args = array() ): void {
		$site = get_current_blog_id();
		$this->run_cli( static fn() => ( new HealthCommand() )->health( array(), array( 'format' => $format ) + $assoc_args ) );
		$this->assertSame( $site, get_current_blog_id() );
	}

	/** Run the scorecard as JSON and return the network scope and the site rows by site key. */
	private function scorecard( array $assoc_args = array() ): array {
		$this->health( 'json', $assoc_args );
		$printed = $this->cli->json();
		$this->assertSame( array( 'network', 'sites' ), array_keys( $printed ) );
		$sites = array_column( $printed['sites'], null, 'blog_id' );
		return array(
			'network' => $printed['network'],
			'main'    => $sites[ (int) ec_get_blog_id( 'main' ) ],
			'events'  => $sites[ (int) ec_get_blog_id( 'events' ) ],
		);
	}

	private function table(): string {
		$this->health( 'table' );
		return implode( "\n", $this->cli->output );
	}

	/** Boot Data Machine on the Events site: its repositories keep the table prefix they were built with. */
	private function boot_events_site(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$this->swap_ability( self::JOBS, array( 'execute_callback' => array( new JobsSummaryAbility(), 'execute' ) ) );
	}

	/** Queue jobs on a site: failed ones, and ones processing for longer than the two-hour limit. */
	private function queue_jobs( string $site_key, int $failed, int $stuck ): void {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( (int) ec_get_blog_id( $site_key ) ) . 'datamachine_jobs';
		foreach ( array_merge( array_fill( 0, $failed, 'failed' ), array_fill( 0, $stuck, 'processing' ) ) as $status ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An old job cannot be made through the API.
				$table,
				array(
					'status'     => $status,
					'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				)
			);
		}
	}

	/** Log 85 warnings inside a two-day activity window: 42.5 a day. */
	private function log_php_errors(): void {
		add_filter( 'extrachill_analytics_error_active_window_hours', static fn() => 48 );
		$line = gmdate( '[d-M-Y H:i:s', time() - HOUR_IN_SECONDS ) . " UTC] PHP Warning:  Undefined variable \$venue in /srv/plugins/sample/sample.php on line 12\n";
		file_put_contents( $this->error_log, str_repeat( $line, 85 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test log.
	}

	/** Count failed REST responses in the last hour. */
	private function record_rest_failures( int $times ): void {
		$buckets = array();
		for ( $recorded = 0; $recorded < $times; $recorded++ ) {
			$buckets = extrachill_analytics_rest_5xx_add( $buckets, self::FAILING_ROUTE, 'ability_invalid_output', time() );
		}
		update_site_option( EC_ANALYTICS_REST_5XX_OPTION, $buckets );
	}

	/** Take an ability away. Looking it up is then reported by core. */
	private function uninstall( string $ability ): void {
		$this->remove_ability( $ability );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
	}

	/** Subscribe new members to a city's Local Scene digest. */
	private function subscribe_to_digest( string $city, int $members ): void {
		$scope = extrachill_events_digest_scope( 'location' );
		foreach ( self::factory()->user->create_many( $members ) as $user_id ) {
			$this->assertNotWPError( extrachill_users_subscribe_to_entity( $user_id, $scope['entity'], $scope['taxonomy'], $city ) );
		}
	}

	/** The digest ability is registered only while the Events site boots. */
	private function boot_without_events_plugin(): void {
		$this->remove_ability( HealthCommand::DIGEST_ABILITY );
	}

	private function digest_request(): string {
		return 'GET ' . wp_parse_url( ec_get_site_url( 'events' ), PHP_URL_HOST ) . ' ' . self::DIGEST_ROUTE;
	}

	public function test_json_separates_the_network_error_rate_from_the_main_sites_queue(): void {
		$this->log_php_errors();
		$this->uninstall( self::REST_5XX );
		$this->queue_jobs( 'events', 5, 5 );

		$scorecard = $this->scorecard();

		$this->assertSame(
			array(
				'errors_per_day'   => 42.5,
				'rest_5xx_per_day' => self::GAP,
				'rest_5xx_top'     => self::GAP,
			),
			$scorecard['network']
		);
		$this->assertSame( 0, $scorecard['main']['queue_failed'] );
		$this->assertSame( 0, $scorecard['main']['queue_stuck'] );
		$this->assertSame( array( 'compact' => true ), $this->ability_inputs( self::JOBS )[0] );
		$this->assertSame( self::GAP, $scorecard['events']['queue_failed'], 'A site must not inherit another site\'s queue.' );
		$this->assertSame( self::GAP, $scorecard['events']['queue_stuck'] );
		$this->assertArrayNotHasKey( 'network_errors_per_day', $scorecard['main'] );
		$this->assertArrayNotHasKey( 'errors_per_day', $scorecard['main'] );
	}

	public function test_the_events_site_reports_its_own_queue_on_its_own_row(): void {
		$this->queue_jobs( 'main', 1, 1 );
		$this->queue_jobs( 'events', 4, 2 );
		$this->boot_events_site();

		$scorecard = $this->scorecard();

		$this->assertSame( self::GAP, $scorecard['main']['queue_failed'] );
		$this->assertSame( self::GAP, $scorecard['main']['queue_stuck'] );
		$this->assertSame( 4, $scorecard['events']['queue_failed'] );
		$this->assertSame( 2, $scorecard['events']['queue_stuck'] );
	}

	/** @dataProvider provide_unusable_queue_answers */
	public function test_an_unusable_queue_answer_is_a_gap_and_not_a_healthy_zero( array|\WP_Error $answer ): void {
		$this->boot_events_site();
		$this->swap_ability( self::JOBS, array( 'execute_callback' => static fn() => $answer ) );

		$scorecard = $this->scorecard();

		$this->assertSame( self::GAP, $scorecard['events']['queue_failed'] );
		$this->assertSame( self::GAP, $scorecard['events']['queue_stuck'] );
	}

	public static function provide_unusable_queue_answers(): array {
		return array(
			'partial summary' => array(
				array(
					'success' => true,
					'summary' => array( 'failed_count' => 0 ),
				),
			),
			'owner error'     => array( new \WP_Error( 'job_query_failed', 'Query failed.' ) ),
		);
	}

	public function test_csv_has_one_network_row_and_one_row_per_site(): void {
		$this->log_php_errors();
		$this->queue_jobs( 'main', 3, 1 );

		$this->health( 'csv' );
		$csv = $this->cli->csv();

		$this->assertCount( 1 + count( get_sites( array( 'fields' => 'ids' ) ) ), $csv );
		$this->assertSame( 'network', $csv[0]['scope'] );
		$this->assertSame( '42.5', $csv[0]['network_errors_per_day'] );
		$this->assertSame( '', $csv[0]['site'] );
		$sites = array_column( array_slice( $csv, 1 ), null, 'blog_id' );
		$main  = $sites[ (int) ec_get_blog_id( 'main' ) ];
		$this->assertSame( 'site', $main['scope'] );
		$this->assertSame( '', $main['network_errors_per_day'] );
		$this->assertSame( '3', $main['queue_failed'] );
		$this->assertSame( self::GAP, $sites[ (int) ec_get_blog_id( 'events' ) ]['queue_failed'] );
	}

	public function test_the_table_prints_the_network_error_rate_once(): void {
		$this->log_php_errors();
		$this->uninstall( self::REST_5XX );

		$table = $this->table();

		$this->assertStringContainsString( 'Network-wide', $table );
		$this->assertStringContainsString( 'Errors/day:  42.5', $table );
		$this->assertSame( 1, substr_count( $table, 'Errors/day:' ) );
		$this->assertStringContainsString( 'REST 5xx/day: not instrumented', $table );
	}

	public function test_rest_failures_are_a_network_signal_over_the_last_day(): void {
		$this->record_rest_failures( 15012 );

		$scorecard = $this->scorecard();

		$this->assertEquals( 15012.0, $scorecard['network']['rest_5xx_per_day'] );
		$this->assertSame( self::FAILING_ROUTE . ' ability_invalid_output ×15012', $scorecard['network']['rest_5xx_top'] );
		$this->assertSame(
			array(
				'hours' => 24,
				'limit' => 1,
			),
			$this->ability_inputs( self::REST_5XX )[0]
		);
		$this->assertArrayNotHasKey( 'rest_5xx_per_day', $scorecard['main'] );
		$this->assertStringContainsString( 'REST 5xx/day: 15,012.0 (last 24h)   top: ' . self::FAILING_ROUTE, $this->table() );
	}

	public function test_a_failed_rest_failure_report_is_a_gap(): void {
		$this->swap_ability( self::REST_5XX, array( 'execute_callback' => static fn() => new \WP_Error( 'unavailable', 'Unavailable.' ) ) );

		$this->assertSame( self::GAP, $this->scorecard()['network']['rest_5xx_per_day'] );
	}

	public function test_without_google_analytics_every_traffic_field_is_a_gap(): void {
		$this->uninstall( self::GA );

		$main = $this->scorecard()['main'];

		foreach ( HealthCommand::TRAFFIC_FIELDS as $field ) {
			$this->assertSame( self::GAP, $main[ $field ], $field );
		}
	}

	public function test_channel_rows_sum_to_raw_and_engaged_shares(): void {
		$this->assertSame(
			array(
				'sessions'                => 121764,
				'organic_pct'             => 25.0,
				'direct_pct'              => 71.2,
				'engaged_sessions'        => 30323,
				'engaged_organic_pct'     => 61.1,
				'engaged_direct_pct'      => 37.6,
				'direct_engagement_rate'  => 0.132,
				'direct_avg_duration'     => 6.8,
				'direct_likely_non_human' => true,
			),
			HealthCommand::summarize_channel_rows( $this->channel_rows( self::EVENTS_CHANNELS ) )
		);
	}

	/** @dataProvider provide_direct_traffic */
	public function test_direct_traffic_is_flagged_only_when_large_unengaged_and_short( int $sessions, int $engaged, string $duration, bool $flagged ): void {
		$summary = HealthCommand::summarize_channel_rows( $this->channel_rows( array( 'Direct' => array( $sessions, $engaged, $duration ) ) ) );

		$this->assertSame( $flagged, $summary['direct_likely_non_human'] );
	}

	public static function provide_direct_traffic(): array {
		return array(
			'short but engaged'     => array( 1000, 400, '5.0', false ),
			'long but unengaged'    => array( 1000, 100, '45.0', false ),
			'at both thresholds'    => array( 1000, 200, '10.0', false ),
			'under both thresholds' => array( 1000, 199, '9.9', true ),
			'sample too small'      => array( 99, 5, '3.0', false ),
			'smallest sample'       => array( 100, 5, '3.0', true ),
		);
	}

	public function test_reports_without_direct_traffic_or_rows_have_zero_shares(): void {
		$organic = HealthCommand::summarize_channel_rows( $this->channel_rows( array( 'Organic Search' => array( 10, 5, '60' ) ) ) );
		$this->assertFalse( $organic['direct_likely_non_human'] );
		$this->assertSame( 0.0, $organic['engaged_direct_pct'] );

		$empty = HealthCommand::summarize_channel_rows( array() );
		$this->assertSame( 0, $empty['sessions'] );
		$this->assertSame( 0.0, $empty['engaged_organic_pct'] );
	}

	public function test_traffic_is_requested_per_host_with_explicit_metrics(): void {
		$this->ga_report = $this->channel_report( self::EVENTS_CHANNELS );

		$events = $this->scorecard( array( 'days' => 28 ) )['events'];

		$host   = get_blog_details( (int) ec_get_blog_id( 'events' ) )->domain;
		$inputs = array_values( array_filter( $this->ability_inputs( self::GA ), static fn( $input ) => $host === $input['filters'][0]['value'] ) );
		$this->assertCount( 1, $inputs );
		$input = $inputs[0];
		$this->assertSame( 'aggregate_report', $input['action'] );
		$this->assertSame( array( 'sessions', 'engagedSessions', 'averageSessionDuration' ), $input['metrics'] );
		$this->assertSame( array( 'sessionDefaultChannelGroup' ), $input['dimensions'] );
		$this->assertSame(
			array(
				array(
					'field_name' => 'hostName',
					'match_type' => 'EXACT',
					'value'      => $host,
				),
			),
			$input['filters']
		);
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $input['date_range']['start_date'] );
		$this->assertSame( 28 * DAY_IN_SECONDS, strtotime( $input['date_range']['end_date'] ) - strtotime( $input['date_range']['start_date'] ) );
		$this->assertSame( 30323, $events['engaged_sessions'] );
		$this->assertTrue( $events['direct_likely_non_human'] );
		$this->assertSame( 121764, $events['sessions'] );
	}

	public function test_a_failed_traffic_report_is_zero_and_never_flagged(): void {
		$this->ga_report = array(
			'success' => false,
			'error'   => 'quota',
		);

		$events = $this->scorecard()['events'];

		$this->assertSame( 0, $events['engaged_sessions'] );
		$this->assertFalse( $events['direct_likely_non_human'] );
	}

	public function test_the_table_leads_with_engaged_traffic_and_warns_about_direct(): void {
		$this->ga_report = $this->channel_report( self::EVENTS_CHANNELS );

		$table = $this->table();

		$this->assertStringContainsString( 'Traffic:     30,323 engaged sessions   organic 61.1%   direct 37.6%', $table );
		$this->assertStringContainsString( 'Raw:         121,764 sessions   organic 25.0%   direct 71.2%', $table );
		$this->assertStringContainsString( 'Direct looks non-human: 13.2% engaged, 6.8s avg', $table );
	}

	public function test_csv_has_every_traffic_field_and_leaves_the_network_row_empty(): void {
		$this->ga_report = $this->channel_report( self::EVENTS_CHANNELS );

		$this->health( 'csv' );
		$network = $this->cli->csv()[0];

		foreach ( HealthCommand::TRAFFIC_FIELDS as $field ) {
			$this->assertArrayHasKey( $field, $network );
			$this->assertSame( '', $network[ $field ], $field );
		}
	}

	public function test_an_unreachable_events_site_leaves_the_digest_a_gap(): void {
		$this->boot_without_events_plugin();

		// Looking the ability up on the main site would fail this test: core reports a missing ability.
		$scorecard = $this->scorecard();

		$this->assertSame( self::GAP, $scorecard['events']['digest_subscribers'] );
		$this->assertSame( self::GAP, $scorecard['main']['digest_subscribers'] );
		$this->assertSame( array( $this->digest_request() ), $this->requests );

		$table = $this->table();
		$this->assertStringContainsString( 'Digest subs: not instrumented', $table );
		$this->assertMatchesRegularExpression( '/^GAPS:.*Digest subs/m', $table );
	}

	public function test_the_main_site_reads_the_digest_total_from_the_events_site(): void {
		$this->boot_without_events_plugin();
		$this->events_site_reply = wp_json_encode(
			array(
				'total_subscribers'      => 16,
				'cities'                 => 14,
				'pending_guest_requests' => 13,
			)
		);

		$scorecard = $this->scorecard();
		$this->assertSame( 16, $scorecard['events']['digest_subscribers'] );
		$this->assertSame( self::GAP, $scorecard['main']['digest_subscribers'] );
		$this->assertSame( array( $this->digest_request() ), $this->requests );
		$this->assertArrayNotHasKey( 'digest_subscribers', $scorecard['network'] );

		$this->health( 'csv' );
		$csv   = $this->cli->csv();
		$sites = array_column( array_slice( $csv, 1 ), null, 'blog_id' );
		$this->assertSame( '', $csv[0]['digest_subscribers'] );
		$this->assertSame( self::GAP, $sites[ (int) ec_get_blog_id( 'main' ) ]['digest_subscribers'] );
		$this->assertSame( '16', $sites[ (int) ec_get_blog_id( 'events' ) ]['digest_subscribers'] );

		$table = $this->table();
		$this->assertStringContainsString( 'Digest subs: 16 (network-wide Local Scene digest)', $table );
		$this->assertSame( 1, substr_count( $table, 'Digest subs: ' ) );
		$this->assertDoesNotMatchRegularExpression( '/^GAPS:.*Digest subs/m', $table );
	}

	/** @dataProvider provide_unusable_digest_replies */
	public function test_an_unusable_reply_from_the_events_site_is_a_gap( string $reply ): void {
		$this->boot_without_events_plugin();
		$this->events_site_reply = $reply;

		$this->assertSame( self::GAP, $this->scorecard()['events']['digest_subscribers'] );
		$this->assertCount( 1, $this->requests );
	}

	public static function provide_unusable_digest_replies(): array {
		return array(
			'total as text'  => array( '{"total_subscribers":"16"}' ),
			'raw proxy body' => array( 'Bad Gateway' ),
		);
	}

	public function test_the_events_site_counts_real_digest_subscribers_without_a_request(): void {
		$this->subscribe_to_digest( 'austin', 2 );
		$this->subscribe_to_digest( 'charleston', 1 );
		$this->boot_events_site();

		$this->assertSame( 3, $this->scorecard()['events']['digest_subscribers'] );
		$this->assertSame( array( array() ), $this->ability_inputs( HealthCommand::DIGEST_ABILITY ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_failed_digest_count_is_a_gap_and_not_zero(): void {
		$this->boot_events_site();
		$this->swap_ability( HealthCommand::DIGEST_ABILITY, array( 'execute_callback' => static fn() => new \WP_Error( 'unavailable', 'Unavailable.' ) ) );

		$this->assertSame( self::GAP, $this->scorecard()['events']['digest_subscribers'] );
	}
}

<?php
/**
 * `wp extrachill analytics errors` over a real PHP log, REST failures and access log (#1353, #1655).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\ErrorsCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

// phpcs:disable WordPress.WP.AlternativeFunctions -- Writes the log files the counters read.
final class ErrorsCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const PHP_ERRORS = 'extrachill/get-php-error-summary';
	private const REST       = 'extrachill/get-rest-5xx-summary';
	private const HTTP       = 'extrachill/get-http-5xx-summary';
	private const ROUTE      = '/extrachill-cli-test/v1/broken';

	private string $php_log;

	private string $access_log;

	private string $installed_php_log;

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
		$this->php_log           = (string) tempnam( sys_get_temp_dir(), 'ec-php-log-' );
		$this->access_log        = (string) tempnam( sys_get_temp_dir(), 'ec-access-log-' );
		$this->installed_php_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->php_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The report reads the log PHP writes to.
		add_filter( 'extrachill_analytics_http_5xx_log_path', fn() => $this->access_log, 20 );
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->installed_php_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the environment.
		unlink( $this->php_log );
		unlink( $this->access_log );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Drops the failing test route.
		parent::tear_down();
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new ErrorsCommand() )( array(), $assoc_args ) );
	}

	/** Log a PHP error some seconds ago. */
	private function log_php_error( string $severity, string $message, int $seconds_ago = 60 ): void {
		$time = gmdate( 'd-M-Y H:i:s', time() - $seconds_ago );
		file_put_contents( $this->php_log, "[{$time} UTC] PHP {$severity}:  {$message} in /srv/plugin.php on line 12\n", FILE_APPEND );
	}

	/** Serve a REST request that fails, as many times as asked. */
	private function fail_rest_requests( int $times ): void {
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route(
					'extrachill-cli-test/v1',
					'/broken',
					array(
						'methods'             => 'GET',
						'callback'            => static fn() => new \WP_Error( 'upstream_failed', 'Broken.', array( 'status' => 500 ) ),
						'permission_callback' => '__return_true',
					)
				);
			}
		);
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Boots a server with the test route.
		$server                    = rest_get_server();
		for ( $served = 0; $served < $times; $served++ ) {
			$request = new \WP_REST_Request( 'GET', self::ROUTE );
			// WP_REST_Server::serve_request() applies this filter to every response it sends.
			apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook.
		}
	}

	/** Append gateway timeouts to the access log and let the counter read them. */
	private function log_gateway_timeouts( int $times ): void {
		file_put_contents( $this->access_log, $this->access_line( 200 ) );
		extrachill_analytics_http_5xx_tail();
		file_put_contents( $this->access_log, str_repeat( $this->access_line( 504 ), $times ), FILE_APPEND );
		$this->assertSame( 'ok', extrachill_analytics_http_5xx_tail()['status'] );
	}

	private function access_line( int $status ): string {
		return sprintf( "192.0.2.1 - - [%s] \"GET /some-article/ HTTP/2.0\" %d 568 \"-\" \"Mozilla/5.0\"\n", gmdate( 'd/M/Y:H:i:s +0000' ), $status );
	}

	public function test_table_reports_every_source_even_when_the_php_log_is_empty(): void {
		$this->fail_rest_requests( 3 );
		$this->log_gateway_timeouts( 1200 );

		$this->run_command();

		$this->assertCount( 1, $this->ability_inputs( self::PHP_ERRORS ) );
		$this->assertContains( 'Success: No PHP errors found for the last 7 days.', $this->cli->output );
		$this->assertSame( 168, $this->ability_inputs( self::REST )[0]['hours'], 'The 7-day default is the whole retention.' );
		$this->assertSame( 168, $this->ability_inputs( self::HTTP )[0]['hours'] );
		list( $rest, $http ) = $this->cli->tables();
		$this->assertSame(
			array(
				array(
					'route'         => self::ROUTE,
					'code'          => 'upstream_failed',
					'count'         => '3',
					'per_day'       => '0.4',
					'peak_per_hour' => '3',
				),
			),
			$rest
		);
		$this->assertSame( array( 'path_class', 'status', 'count', 'per_day', 'peak_per_hour' ), array_keys( $http[0] ) );
		$this->assertSame( array( 'page', '504', '1,200' ), array( $http[0]['path_class'], $http[0]['status'], $http[0]['count'] ) );
	}

	public function test_json_without_a_source_reports_php_errors_only(): void {
		$this->fail_rest_requests( 1 );
		$this->log_php_error( 'Warning', 'Undefined variable $setlist' );

		$this->run_command( array( 'format' => 'json' ) );

		$this->assertCount( 1, $this->ability_inputs( self::PHP_ERRORS ) );
		$this->assertSame( array(), $this->ability_inputs( self::REST ) );
		$this->assertSame( array(), $this->ability_inputs( self::HTTP ) );
	}

	public function test_rest_source_reads_one_hour_as_raw_numbers(): void {
		extrachill_analytics_rest_5xx_record( self::ROUTE, 'upstream_failed', time() - 3 * HOUR_IN_SECONDS );
		$this->fail_rest_requests( 2 );

		$this->run_command(
			array(
				'format' => 'json',
				'source' => 'rest',
				'since'  => '1h',
			)
		);

		$this->assertSame( 1, $this->ability_inputs( self::REST )[0]['hours'] );
		$this->assertSame( 2, $this->cli->json()[0]['count'], 'Older failures are outside the window, and counts stay integers.' );
		$this->assertSame( array(), $this->ability_inputs( self::PHP_ERRORS ) );
	}

	public function test_http_source_reads_only_the_access_log_counter(): void {
		$this->fail_rest_requests( 1 );
		$this->log_gateway_timeouts( 1200 );

		$this->run_command(
			array(
				'format' => 'json',
				'source' => 'http',
				'since'  => '2h',
			)
		);

		$this->assertSame( 2, $this->ability_inputs( self::HTTP )[0]['hours'] );
		$this->assertSame(
			array(
				array(
					'path_class'    => 'page',
					'status'        => '504',
					'count'         => 1200,
					'per_day'       => 14400,
					'peak_per_hour' => 1200,
				),
			),
			$this->cli->json()
		);
		$this->assertSame( array(), $this->ability_inputs( self::REST ) );
		$this->assertSame( array(), $this->ability_inputs( self::PHP_ERRORS ) );
	}

	public function test_all_sources_are_refused_outside_a_table(): void {
		$error = $this->command_error(
			static fn() => ( new ErrorsCommand() )(
				array(),
				array(
					'format' => 'csv',
					'source' => 'all',
				)
			)
		);

		$this->assertStringContainsString( '--source=all is table-only', $error );
		$this->assertSame( array(), $this->ability_inputs( self::PHP_ERRORS ) );
	}

	/** @dataProvider provide_windows */
	public function test_since_accepts_minutes_hours_days_and_all_history( string $since, int $seconds ): void {
		$this->run_command(
			array(
				'source' => 'php',
				'since'  => $since,
			)
		);

		$this->assertSame( $seconds, $this->ability_inputs( self::PHP_ERRORS )[0]['seconds'] );
	}

	public static function provide_windows(): array {
		return array(
			'minutes'           => array( '15m', 900 ),
			'one hour'          => array( '1h', 3600 ),
			'hours'             => array( '24h', 86400 ),
			'days'              => array( '7d', 604800 ),
			'days without unit' => array( '3', 259200 ),
			'all'               => array( 'all', 0 ),
			'zero'              => array( '0', 0 ),
			'spaces and case'   => array( ' 15 M ', 900 ),
		);
	}

	public function test_counter_rounds_minutes_up_to_an_hour_and_says_so(): void {
		$this->run_command(
			array(
				'source' => 'rest',
				'since'  => '15m',
			)
		);

		$this->assertSame( 1, $this->ability_inputs( self::REST )[0]['hours'] );
		$this->assertStringContainsString( 'applied window: 1 hours', implode( "\n", $this->cli->output ) );
	}

	public function test_php_source_applies_the_exact_window_and_severity(): void {
		$this->log_php_error( 'Fatal error', 'Uncaught Error: too old', 1800 );
		$this->log_php_error( 'Warning', 'Undefined variable $setlist' );
		$fatal_in_window = array(
			'source'   => 'php',
			'since'    => '15m',
			'severity' => 'fatal',
		);

		$this->run_command( $fatal_in_window );

		$input = $this->ability_inputs( self::PHP_ERRORS )[0];
		$this->assertSame( 900, $input['seconds'] );
		$this->assertSame( 'fatal', $input['severity'] );
		$this->assertContains( 'Success: No PHP errors found for the last 15 minutes.', $this->cli->output );
		$note = $this->ability_results( self::PHP_ERRORS )[0]['window_note'];
		$this->assertNotSame( '', $note );
		$this->assertContains( 'Warning: ' . $note, $this->cli->output );

		$this->log_php_error( 'Fatal error', 'Uncaught Error: no setlist' );
		$this->run_command( $fatal_in_window );

		$rows = $this->cli->tables()[0];
		$this->assertCount( 1, $rows );
		$this->assertSame( 'fatal', $rows[0]['severity'] );
		$this->assertStringContainsString( 'no setlist', $rows[0]['message'] );
	}
}

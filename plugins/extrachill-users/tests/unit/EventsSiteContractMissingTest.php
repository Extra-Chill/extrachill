<?php
/**
 * Events site contract call sites degrade when the contract is not loaded
 * (Extra-Chill/extrachill#2713).
 *
 * extrachill-users can deploy before the extrachill-events / extrachill-network
 * releases that define the Events site contract. Production then fataled on
 * `extrachill_events_event_scene_city()`. The WordPress test runtime always
 * loads the contract and PHP cannot undefine a function, so each case runs
 * the real plugin file in a bare PHP subprocess with minimal WordPress stubs
 * and no contract.
 *
 * @package ExtraChill\Users
 */

/**
 * Events contract missing: no fatal, safe fallbacks.
 */
class Test_Events_Site_Contract_Missing extends WP_UnitTestCase {

	public function test_guest_digest_city_is_null_without_the_events_contract(): void {
		$result = $this->run_isolated(
			'inc/concert-tracking/guest-attendance.php',
			'$out = array(
				"defined" => function_exists( "extrachill_events_event_scene_city" ),
				"city"    => ec_users_guest_attendance_digest_city( 12, 7 ),
			);'
		);

		$this->assertFalse( $result['defined'], 'The contract must be absent in the isolated runtime.' );
		$this->assertNull( $result['city'] );
		$this->assertSame( 1, $result['filter_calls'], 'The digest city filter must still run.' );
		$this->assertNull( $result['filter_input'], 'The filter must receive a null city.' );
	}

	public function test_guest_digest_city_filter_still_supplies_the_city_without_the_events_contract(): void {
		$result = $this->run_isolated(
			'inc/concert-tracking/guest-attendance.php',
			'$GLOBALS["ec_test_filter_value"] = array( "slug" => "Charleston", "name" => "Charleston" );
			$out = array(
				"defined" => function_exists( "extrachill_events_event_scene_city" ),
				"city"    => ec_users_guest_attendance_digest_city( 12, 7 ),
			);'
		);

		$this->assertFalse( $result['defined'] );
		$this->assertSame(
			array(
				'slug' => 'charleston',
				'name' => 'Charleston',
			),
			$result['city']
		);
		$this->assertNull( $result['filter_input'] );
	}

	public function test_reminder_timing_is_unknown_upcoming_without_the_events_contract(): void {
		$result = $this->run_isolated(
			'inc/concert-tracking/notifications.php',
			'$out = array(
				"defined" => function_exists( "extrachill_events_get_event_timing" ),
				"timing"  => ec_users_reminder_event_timing( 12, 7 ),
			);'
		);

		$this->assertFalse( $result['defined'] );
		// Matches the `$unknown` state the caller passes to the contract.
		$this->assertSame( 'upcoming', $result['timing'] );
	}

	/**
	 * Runtime-independent: every events-contract call is behind function_exists().
	 */
	public function test_every_events_contract_call_is_guarded(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array( 'inc/concert-tracking/guest-attendance.php', 'inc/concert-tracking/notifications.php' );
		foreach ( $files as $file ) {
			$source = (string) file_get_contents( $root . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			preg_match_all( '/\\b(extrachill_events_[a-z_]+)\\s*\\(/', $source, $calls );
			foreach ( array_unique( $calls[1] ) as $function ) {
				$this->assertStringContainsString(
					"function_exists( '" . $function . "' )",
					$source,
					$file . ' calls ' . $function . '() without a function_exists() guard.'
				);
			}
			$this->assertNotEmpty( $calls[1], $file . ' should call the events contract.' );
		}
	}

	/**
	 * Run a plugin file and a snippet in a fresh PHP process without WordPress.
	 *
	 * @param string $file    Plugin-relative file to require.
	 * @param string $snippet PHP that assigns `$out` (an array).
	 * @return array Decoded `$out` plus filter-call bookkeeping.
	 */
	private function run_isolated( string $file, string $snippet ): array {
		if ( '' === (string) PHP_BINARY || ! function_exists( 'exec' ) || ! is_executable( PHP_BINARY ) ) {
			$this->markTestSkipped( 'No standalone PHP binary in this runtime; the source-level guard test covers it.' );
		}
		$path   = dirname( __DIR__, 2 ) . '/' . $file;
		$script = '<?php
define( "ABSPATH", "/tmp/" );
define( "HOUR_IN_SECONDS", 3600 );
define( "DAY_IN_SECONDS", 86400 );
define( "WEEK_IN_SECONDS", 604800 );
define( "MINUTE_IN_SECONDS", 60 );
$GLOBALS["ec_test_filter_calls"] = 0;
$GLOBALS["ec_test_filter_input"] = "unset";
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function sanitize_title( $title ) { return strtolower( preg_replace( "/[^A-Za-z0-9]+/", "-", (string) $title ) ); }
function apply_filters( $hook, $value, ...$args ) {
	if ( "extrachill_users_guest_attendance_digest_city" === $hook ) {
		$GLOBALS["ec_test_filter_calls"]++;
		$GLOBALS["ec_test_filter_input"] = $value;
		if ( array_key_exists( "ec_test_filter_value", $GLOBALS ) ) {
			return $GLOBALS["ec_test_filter_value"];
		}
	}
	return $value;
}
require ' . var_export( $path, true ) . ';
' . $snippet . '
$out["filter_calls"] = $GLOBALS["ec_test_filter_calls"];
$out["filter_input"] = $GLOBALS["ec_test_filter_input"];
echo "__RESULT__" . json_encode( $out );
';

		$tmp = wp_tempnam( 'ec-users-contract-missing' );
		file_put_contents( $tmp, $script ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$output = array();
		$code   = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' -n ' . escapeshellarg( $tmp ) . ' 2>&1', $output, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		wp_delete_file( $tmp );

		$joined = implode( "\n", $output );
		$this->assertSame( 0, $code, 'Isolated run must not fatal: ' . $joined );
		$pos = strpos( $joined, '__RESULT__' );
		$this->assertNotFalse( $pos, 'Isolated run produced no result: ' . $joined );

		return json_decode( substr( $joined, $pos + strlen( '__RESULT__' ) ), true );
	}
}

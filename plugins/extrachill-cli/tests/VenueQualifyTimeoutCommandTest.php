<?php
/**
 * Contract tests for the `wp extrachill venues qualify` deadline.
 *
 * The qualify command must pass `timeout_seconds` to extrachill/qualify-venue:
 * the venue expansion per-venue cap by default, the `--timeout` override when
 * given, and nothing at all when `--timeout=0` (uncapped).
 *
 * Run standalone: php tests/VenueQualifyTimeoutCommandTest.php
 */

namespace {
	// Real WordPress is bootstrapped when wp_get_ability exists; the doubles
	// below would collide, so everything lives in a conditional block.
	$venue_qualify_timeout_wp_bootstrapped = function_exists( 'wp_get_ability' );

	if ( ! $venue_qualify_timeout_wp_bootstrapped ) {
	define( 'ABSPATH', __DIR__ . '/' );

	class VenueQualifyTimeoutTestError extends \RuntimeException {}

	class WP_CLI {
		public static $messages = array();
		public static function error( $message ) { throw new VenueQualifyTimeoutTestError( $message ); }
		public static function log( $message ) { self::$messages[] = $message; }
		public static function line( $message ) { self::$messages[] = $message; }
		public static function success( $message ) { self::$messages[] = $message; }
		public static function warning( $message ) { self::$messages[] = $message; }
	}

	class VenueQualifyTimeoutTestAbility {
		public $inputs = array();
		public function execute( $input ) {
			$this->inputs[] = $input;
			return array(
				'qualified'   => false,
				'urls_tested' => array(),
				'warnings'    => array(),
			);
		}
	}

	$GLOBALS['vqt_ability'] = new VenueQualifyTimeoutTestAbility();

	function wp_get_ability( $slug ) { return 'extrachill/qualify-venue' === $slug ? $GLOBALS['vqt_ability'] : null; }
	function is_wp_error( $value ) { return false; }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

	require_once dirname( __DIR__ ) . '/inc/Commands/Events/VenueDiscoveryCommand.php';

	$failures = 0;
	$assert   = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$message}\n" );
		}
	};
	$command  = new \ExtraChill\CLI\Commands\Events\VenueDiscoveryCommand();
	$ability  = $GLOBALS['vqt_ability'];
	$last     = static function () use ( $ability ) { return end( $ability->inputs ); };

	// Default: ExtraChillEvents is not loaded here, so the 60s fallback applies.
	$command->qualify( array( 'https://first-avenue.com' ), array() );
	$assert( 60 === ( $last()['timeout_seconds'] ?? null ), 'defaults timeout_seconds to 60 when no --timeout is given' );
	$assert( 'https://first-avenue.com' === $last()['url'], 'passes the url through' );

	// Override.
	$command->qualify( array( 'https://first-avenue.com' ), array( 'timeout' => '15' ) );
	$assert( 15 === ( $last()['timeout_seconds'] ?? null ), 'passes the --timeout override as timeout_seconds' );

	// 0 = uncapped: no timeout_seconds key at all.
	$command->qualify( array( 'https://first-avenue.com' ), array( 'timeout' => '0' ) );
	$assert( ! array_key_exists( 'timeout_seconds', $last() ), '--timeout=0 omits timeout_seconds (uncapped)' );

	// Non-numeric is rejected before the ability runs.
	$before = count( $ability->inputs );
	$threw  = false;
	try {
		$command->qualify( array( 'https://first-avenue.com' ), array( 'timeout' => 'soon' ) );
	} catch ( VenueQualifyTimeoutTestError $e ) {
		$threw = true;
	}
	$assert( $threw && count( $ability->inputs ) === $before, 'rejects a non-numeric --timeout without calling the ability' );

	// Default follows VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS when loaded.
	require_once __DIR__ . '/VenueExpansionRunnerFixture.php';
	$command->qualify( array( 'https://first-avenue.com' ), array() );
	$assert( 45 === ( $last()['timeout_seconds'] ?? null ), 'defaults to VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS when the class is loaded' );

	// Docblock synopsis documents the option.
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Commands/Events/VenueDiscoveryCommand.php' );
	$assert( false !== strpos( $source, '[--timeout=<seconds>]' ), 'qualify docblock documents [--timeout=<seconds>]' );

	if ( $failures > 0 ) {
		fwrite( STDERR, "{$failures} assertion(s) failed.\n" );
		exit( 1 );
	}

	echo "VenueQualifyTimeoutCommandTest: all assertions passed.\n";
	}
}

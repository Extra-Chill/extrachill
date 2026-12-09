<?php
/**
 * Contract tests for `wp extrachill venues uncovered` (extrachill#2429).
 *
 * Run standalone: php tests/VenueUncoveredCommandTest.php
 */

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\\Utils\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$GLOBALS['vu_cli_tables'][] = array(
				'format' => $format,
				'items'  => $items,
				'fields' => $fields,
			);
		}
	}
}

namespace {
	$venue_uncovered_wp_bootstrapped = function_exists( 'wp_get_ability' );

	if ( ! $venue_uncovered_wp_bootstrapped ) {
		define( 'ABSPATH', __DIR__ . '/' );

		class VenueUncoveredCliTestError extends \RuntimeException {}

		class WP_CLI {
			public static $messages = array();
			public static function error( $message ) { throw new VenueUncoveredCliTestError( $message ); }
			public static function log( $message ) { self::$messages[] = $message; }
			public static function success( $message ) { self::$messages[] = 'Success: ' . $message; }
			public static function warning( $message ) { self::$messages[] = 'Warning: ' . $message; }
		}

		class WP_Error {
			private $message;
			public function __construct( $code, $message ) { $this->message = $message; }
			public function get_error_message() { return $this->message; }
		}

		class VenueUncoveredCliTestAbility {
			public $inputs = array();
			public $result = array();
			public function execute( $input ) { $this->inputs[] = $input; return $this->result; }
		}

		$GLOBALS['vu_cli_abilities'] = array();
		$GLOBALS['vu_cli_blog_id']   = 7;
		$GLOBALS['vu_cli_tables']    = array();

		function wp_get_ability( $slug ) { return $GLOBALS['vu_cli_abilities'][ $slug ] ?? null; }
		function is_wp_error( $value ) { return $value instanceof WP_Error; }
		function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
		function ec_get_blog_id( $key ) { return 'events' === $key ? 7 : 0; }
		function ec_get_site_url( $key ) { return 'https://' . $key . '.extrachill.com'; }
		function get_current_blog_id() { return $GLOBALS['vu_cli_blog_id']; }

		require_once dirname( __DIR__ ) . '/inc/OwnerSiteAbility.php';
		require_once dirname( __DIR__ ) . '/inc/Commands/Events/VenueUncoveredCommand.php';
		require_once dirname( __DIR__ ) . '/inc/CommandRegistry.php';

		$failures = 0;
		$assert   = static function ( $condition, $message ) use ( &$failures ) {
			if ( ! $condition ) {
				++$failures;
				fwrite( STDERR, "FAIL: {$message}\n" );
			}
		};
		$expect_error = static function ( callable $run ) {
			try {
				$run();
			} catch ( VenueUncoveredCliTestError $e ) {
				return $e->getMessage();
			}
			return null;
		};

		$command = '\\ExtraChill\\CLI\\Commands\\Events\\VenueUncoveredCommand';
		$ability = new VenueUncoveredCliTestAbility();
		$GLOBALS['vu_cli_abilities'] = array( 'extrachill/uncovered-venues' => $ability );

		$map = \ExtraChill\CLI\CommandRegistry::map();
		$assert( $command === '\\' . ( $map['extrachill venues uncovered'] ?? '' ), 'registry maps venues uncovered' );

		// Input mapping.
		$assert(
			array( 'lookback_days' => 90, 'min_upcoming' => 1, 'limit' => 50, 'offset' => 0 ) === $command::build_input( array() ),
			'defaults are network-wide with the ability defaults'
		);
		$assert(
			array( 'lookback_days' => 30, 'min_upcoming' => 2, 'limit' => 500, 'offset' => 10, 'location' => 'charleston', 'state' => 'SC', 'country' => 'US' )
				=== $command::build_input( array( 'lookback-days' => '30', 'min-upcoming' => '2', 'limit' => '9999', 'offset' => '10', 'location' => 'charleston', 'state' => 'SC', 'country' => 'US' ) ),
			'flags map onto ability input and limit is clamped'
		);

		$ability->result = array(
			'totals' => array( 'venues_with_upcoming' => 78, 'uncovered' => 1, 'covered' => 77 ),
			'venues' => array(
				array(
					'term_id'                 => 5,
					'name'                    => 'Scottish Rite Auditorium',
					'city'                    => 'Charleston',
					'state'                   => 'SC',
					'upcoming_count'          => 3,
					'manual_upcoming_count'   => 3,
					'instagram'               => 'scottishrite',
					'website'                 => '',
					'latest_automated_import' => null,
					'status'                  => 'flow_inactive',
					'flow_ids'                => array( 600, 601 ),
				),
			),
		);

		// Table output.
		( new $command() )( array(), array( 'location' => 'charleston' ) );
		$assert( 'charleston' === ( $ability->inputs[0]['location'] ?? null ), 'forwards --location' );
		$table = $GLOBALS['vu_cli_tables'][0] ?? array();
		$row   = $table['items'][0] ?? array();
		$assert( 'table' === ( $table['format'] ?? null ), 'defaults to table output' );
		$assert( $command::FIELDS === ( $table['fields'] ?? null ), 'table uses the declared fields' );
		$assert( 'flow_inactive' === ( $row['status'] ?? null ) && '600,601' === ( $row['flow_ids'] ?? null ) && 3 === ( $row['manual_upcoming'] ?? null ), 'table row carries status, flows and counts' );
		$assert( in_array( 'Success: 78 venues with upcoming events, 1 uncovered.', WP_CLI::$messages, true ), 'prints totals' );

		// JSON output passes the ability result through.
		WP_CLI::$messages         = array();
		$GLOBALS['vu_cli_tables'] = array();
		( new $command() )( array(), array( 'format' => 'json' ) );
		$decoded = json_decode( (string) ( WP_CLI::$messages[0] ?? '' ), true );
		$assert( 77 === ( $decoded['totals']['covered'] ?? null ) && 5 === ( $decoded['venues'][0]['term_id'] ?? null ), 'json prints the ability result' );
		$assert( array() === $GLOBALS['vu_cli_tables'], 'json does not print a table' );

		// Empty result.
		WP_CLI::$messages = array();
		$ability->result  = array( 'totals' => array( 'venues_with_upcoming' => 4, 'uncovered' => 0 ), 'venues' => array() );
		( new $command() )( array(), array() );
		$assert( in_array( 'No uncovered venues.', WP_CLI::$messages, true ), 'reports no uncovered venues' );

		// Ability errors.
		$ability->result = new WP_Error( 'location_not_found', 'Location "atlantis" was not found.' );
		$assert( 'Location "atlantis" was not found.' === $expect_error( static fn() => ( new $command() )( array(), array( 'location' => 'atlantis' ) ) ), 'surfaces WP_Error' );

		// Owner site.
		$GLOBALS['vu_cli_blog_id'] = 1;
		$calls                     = count( $ability->inputs );
		$message                   = (string) $expect_error( static fn() => ( new $command() )( array(), array() ) );
		$assert( false !== strpos( $message, '--url=https://events.extrachill.com' ), 'requires the events site' );
		$assert( count( $ability->inputs ) === $calls, 'does not execute off the owner site' );

		if ( $failures ) {
			fwrite( STDERR, "{$failures} failure(s)\n" );
			exit( 1 );
		}

		echo "VenueUncoveredCommandTest: OK\n";
	}
}

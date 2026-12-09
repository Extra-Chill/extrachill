<?php
/**
 * Contract tests for `wp extrachill venues booking-contact` (extrachill#2420).
 *
 * Run standalone: php tests/VenueBookingContactCommandTest.php
 */

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\\Utils\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$GLOBALS['vbc_cli_tables'][] = array(
				'format' => $format,
				'items'  => $items,
				'fields' => $fields,
			);
		}
	}
}

namespace {
	$venue_booking_contact_wp_bootstrapped = function_exists( 'wp_get_ability' );

	if ( ! $venue_booking_contact_wp_bootstrapped ) {
		define( 'ABSPATH', __DIR__ . '/' );

		class VenueBookingContactCliTestError extends \RuntimeException {}

		class WP_CLI {
			public static $messages = array();
			public static function error( $message ) { throw new VenueBookingContactCliTestError( $message ); }
			public static function log( $message ) { self::$messages[] = $message; }
			public static function success( $message ) { self::$messages[] = 'Success: ' . $message; }
			public static function warning( $message ) { self::$messages[] = 'Warning: ' . $message; }
		}

		class WP_Error {
			private $message;
			public function __construct( $code, $message ) { $this->message = $message; }
			public function get_error_message() { return $this->message; }
		}

		class VenueBookingContactCliTestAbility {
			public $inputs = array();
			public $result = array();
			public function execute( $input ) { $this->inputs[] = $input; return $this->result; }
		}

		$GLOBALS['vbc_cli_abilities'] = array();
		$GLOBALS['vbc_cli_blog_id']   = 7;
		$GLOBALS['vbc_cli_tables']    = array();

		function wp_get_ability( $slug ) { return $GLOBALS['vbc_cli_abilities'][ $slug ] ?? null; }
		function is_wp_error( $value ) { return $value instanceof WP_Error; }
		function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
		function ec_get_blog_id( $key ) { return 'events' === $key ? 7 : 0; }
		function ec_get_site_url( $key ) { return 'https://' . $key . '.extrachill.com'; }
		function get_current_blog_id() { return $GLOBALS['vbc_cli_blog_id']; }

		require_once dirname( __DIR__ ) . '/inc/OwnerSiteAbility.php';
		require_once dirname( __DIR__ ) . '/inc/Commands/Events/VenueBookingContactCommand.php';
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
			} catch ( VenueBookingContactCliTestError $e ) {
				return $e->getMessage();
			}
			return null;
		};

		$command  = '\\ExtraChill\\CLI\\Commands\\Events\\VenueBookingContactCommand';
		$discover = new VenueBookingContactCliTestAbility();
		$backfill = new VenueBookingContactCliTestAbility();
		$GLOBALS['vbc_cli_abilities'] = array(
			'extrachill/venue-booking-contact-discover' => $discover,
			'extrachill/venue-booking-contact-backfill' => $backfill,
		);

		$map = \ExtraChill\CLI\CommandRegistry::map();
		$assert( $command === '\\' . ( $map['extrachill venues booking-contact'] ?? '' ), 'registry maps venues booking-contact' );

		// Input mapping.
		$assert(
			array( 'venue' => 'the-room', 'force' => true, 'dry_run' => true ) === $command::discover_input( 'the-room', array( 'dry-run' => true ) ),
			'discover_input always rechecks a named venue and maps --dry-run'
		);
		$assert(
			array( 'limit' => 500, 'force' => true, 'dry_run' => false, 'city' => 'philadelphia' ) === $command::backfill_input( array( 'limit' => '9999', 'force' => true, 'city' => 'philadelphia' ) ),
			'backfill_input clamps limit and forwards --city and --force'
		);
		$assert( array( 'limit' => 25, 'force' => false, 'dry_run' => false ) === $command::backfill_input( array() ), 'backfill defaults' );

		// Single venue.
		$discover->result = array(
			'venue_id' => 12,
			'name'     => 'The Room',
			'status'   => 'found_email',
			'email'    => 'booking@theroom.example',
			'url'      => '',
			'requests' => 1,
			'message'  => '',
		);
		( new $command() )( array( 'the-room' ), array() );
		$assert( array( 'venue' => 'the-room', 'force' => true, 'dry_run' => false ) === $discover->inputs[0], 'single venue forwards input' );
		$row = $GLOBALS['vbc_cli_tables'][0]['items'][0] ?? array();
		$assert( 'found_email' === ( $row['status'] ?? null ) && 'booking@theroom.example' === ( $row['email'] ?? null ), 'table row carries status and email' );
		$assert( in_array( 'Success: 1 checked: 1 found email, 0 found url, 0 none, 0 error.', WP_CLI::$messages, true ), 'single venue prints a summary' );

		// Backfill uses the backfill ability and its summary.
		WP_CLI::$messages          = array();
		$GLOBALS['vbc_cli_tables'] = array();
		$backfill->result          = array(
			'results' => array(
				array( 'venue_id' => 1, 'name' => 'A', 'status' => 'found_url', 'url' => 'https://a.example/booking' ),
				array( 'venue_id' => 2, 'name' => 'B', 'status' => 'none' ),
				array( 'venue_id' => 3, 'name' => 'C', 'status' => 'error', 'message' => 'HTTP 503' ),
			),
			'summary' => array( 'checked' => 3, 'found_email' => 0, 'found_url' => 1, 'none' => 1, 'error' => 1 ),
		);
		( new $command() )( array(), array( 'backfill' => true, 'limit' => '3', 'city' => 'charleston', 'dry-run' => true ) );
		$assert( array( 'limit' => 3, 'force' => false, 'dry_run' => true, 'city' => 'charleston' ) === $backfill->inputs[0], 'backfill forwards limit, city and dry-run' );
		$assert( 3 === count( $GLOBALS['vbc_cli_tables'][0]['items'] ?? array() ), 'backfill prints one row per venue' );
		$assert( in_array( 'Success: 3 checked: 0 found email, 1 found url, 1 none, 1 error (dry run, nothing stored).', WP_CLI::$messages, true ), 'backfill prints the summary' );

		// Local summary counts.
		$summary = $command::summarize( array( array( 'status' => 'found_email' ), array( 'status' => 'no_website' ), array( 'status' => 'error' ) ) );
		$assert( array( 'checked' => 3, 'found_email' => 1, 'found_url' => 0, 'none' => 1, 'error' => 1 ) === $summary, 'summarize counts no_website as none' );

		// Argument errors and ability errors.
		$assert( null !== $expect_error( static fn() => ( new $command() )( array(), array() ) ), 'requires a venue or --backfill' );
		$assert( null !== $expect_error( static fn() => ( new $command() )( array( 'x' ), array( 'backfill' => true ) ) ), 'rejects a venue with --backfill' );
		$discover->result = new WP_Error( 'venue_not_found', 'Venue not found.' );
		$assert( 'Venue not found.' === $expect_error( static fn() => ( new $command() )( array( 'nope' ), array() ) ), 'surfaces WP_Error' );

		// Owner site.
		$GLOBALS['vbc_cli_blog_id'] = 1;
		$calls                      = count( $backfill->inputs );
		$message                    = (string) $expect_error( static fn() => ( new $command() )( array(), array( 'backfill' => true ) ) );
		$assert( false !== strpos( $message, '--url=https://events.extrachill.com' ), 'requires the events site' );
		$assert( count( $backfill->inputs ) === $calls, 'does not execute off the owner site' );

		if ( $failures ) {
			fwrite( STDERR, "{$failures} failure(s)\n" );
			exit( 1 );
		}

		echo "VenueBookingContactCommandTest: OK\n";
	}
}

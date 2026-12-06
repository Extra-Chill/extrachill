<?php
/**
 * Contract tests for `wp extrachill events digest-requests` (extrachill#2268).
 *
 * Run standalone: php tests/EventsDigestRequestsCommandTest.php
 */

// phpcs:disable Universal.Namespaces,Universal.Files.SeparateFunctionsFromOO,Generic.Files.OneObjectStructurePerFile,Generic.CodeAnalysis.UnusedFunctionParameter,WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.AlternativeFunctions -- Standalone test doubles for WP-CLI and WordPress.

namespace {
	// The doubles would collide with a real WordPress bootstrap; declarations
	// stay inside the conditional block so they are not hoisted.
	$digest_requests_wp_bootstrapped = function_exists( 'wp_get_ability' );

	if ( ! $digest_requests_wp_bootstrapped ) {
		define( 'ABSPATH', __DIR__ . '/' );

		class DigestRequestsTestError extends \RuntimeException {}

		class WP_CLI {
			public static $messages  = array();
			public static $formatted = array();
			public static function error( $message ) { throw new DigestRequestsTestError( $message ); }
			public static function log( $message ) { self::$messages[] = $message; }
			public static function success( $message ) { self::$messages[] = 'Success: ' . $message; }
			public static function warning( $message ) { self::$messages[] = 'Warning: ' . $message; }
		}

		class WP_Error {
			private $message;
			public function __construct( $code, $message ) { $this->message = $message; }
			public function get_error_message() { return $this->message; }
		}

		class DigestRequestsTestAbility {
			public $inputs = array();
			public $result = array();
			public function execute( $input ) { $this->inputs[] = $input; return $this->result; }
		}

		$GLOBALS['edr_abilities'] = array();
		$GLOBALS['edr_blog_id']   = 7;

		function wp_get_ability( $slug ) { return $GLOBALS['edr_abilities'][ $slug ] ?? null; }
		function is_wp_error( $value ) { return $value instanceof WP_Error; }
		function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
		function ec_get_blog_id( $key ) { return 'events' === $key ? 7 : 0; }
		function ec_get_site_url( $key ) { return 'https://' . $key . '.extrachill.com'; }
		function get_current_blog_id() { return $GLOBALS['edr_blog_id']; }
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\\Utils\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			\WP_CLI::$formatted[] = compact( 'format', 'items', 'fields' );
		}
	}
}

namespace {
	if ( ! $digest_requests_wp_bootstrapped ) {
		require_once dirname( __DIR__ ) . '/inc/OwnerSiteAbility.php';
		require_once dirname( __DIR__ ) . '/inc/Commands/Events/DigestRequestsCommand.php';
		require_once dirname( __DIR__ ) . '/inc/CommandRegistry.php';

		$failures     = 0;
		$assert       = static function ( $condition, $message ) use ( &$failures ) {
			if ( ! $condition ) {
				++$failures;
				fwrite( STDERR, "FAIL: {$message}\n" );
			}
		};
		$expect_error = static function ( callable $run ) {
			try {
				$run();
			} catch ( DigestRequestsTestError $e ) {
				return $e->getMessage();
			}
			return null;
		};
		$invoke       = static function ( array $assoc_args = array() ) {
			( new \ExtraChill\CLI\Commands\Events\DigestRequestsCommand() )( array(), $assoc_args );
		};

		$ability                  = new DigestRequestsTestAbility();
		$GLOBALS['edr_abilities'] = array( 'extrachill/list-guest-digest-requests' => $ability );
		$ability->result          = array(
			'status'   => 'all',
			'total'    => 1,
			'requests' => array(
				array(
					'user_id'         => 1549,
					'email'           => 'j***@yahoo.con',
					'slug'            => 'fort-lauderdale',
					'status'          => 'pending',
					'requested_at'    => 1764892800,
					'confirmed_at'    => null,
					'email_status'    => 'queued',
					'email_queued_at' => 1764892839,
					'email_action_id' => 86618159,
					'email_error'     => null,
					'email_sent_at'   => null,
					'sends'           => 1,
					'reminded_at'     => null,
				),
			),
		);

		$map = \ExtraChill\CLI\CommandRegistry::map();
		$assert( \ExtraChill\CLI\Commands\Events\DigestRequestsCommand::class === ( $map['extrachill events digest-requests'] ?? null ), 'registry maps events digest-requests' );

		$doc = (string) ( new \ReflectionMethod( \ExtraChill\CLI\Commands\Events\DigestRequestsCommand::class, '__invoke' ) )->getDocComment();
		$assert( false !== strpos( $doc, '@when after_wp_load' ), 'digest-requests runs after WordPress loads' );
		$assert( false !== strpos( $doc, '[--status=<status>]' ) && false !== strpos( $doc, '[--format=<format>]' ), 'digest-requests declares --status and --format' );

		// Default: all rows, table with ISO timestamps and masked email.
		$invoke();
		$assert( array( array( 'status' => 'all' ) ) === $ability->inputs, 'digest-requests forwards the default status' );
		$table = WP_CLI::$formatted[0] ?? array();
		$assert( 'table' === ( $table['format'] ?? '' ), 'digest-requests renders a table' );
		$assert( 'j***@yahoo.con' === ( $table['items'][0]['email'] ?? '' ), 'digest-requests prints the masked email' );
		$assert( '2025-12-05 00:00' === ( $table['items'][0]['requested_at'] ?? '' ), 'digest-requests formats timestamps' );
		$assert( '' === ( $table['items'][0]['confirmed_at'] ?? null ), 'digest-requests blanks null fields' );
		$assert( 'queued' === ( $table['items'][0]['email_status'] ?? '' ), 'digest-requests shows delivery status' );
		$assert( '1 request(s).' === end( WP_CLI::$messages ), 'digest-requests prints the count' );

		// --status and --format=json.
		WP_CLI::$messages = array();
		$invoke( array( 'status' => 'pending', 'format' => 'json' ) );
		$assert( array( 'status' => 'pending' ) === end( $ability->inputs ), 'digest-requests forwards --status' );
		$decoded = json_decode( (string) end( WP_CLI::$messages ), true );
		$assert( 86618159 === ( $decoded[0]['email_action_id'] ?? null ), 'digest-requests json keeps raw rows' );

		// Validation and errors.
		$assert( '--status must be pending, confirmed or all.' === $expect_error( static fn() => $invoke( array( 'status' => 'sent' ) ) ), 'digest-requests rejects an unknown status' );
		$assert( '--format must be table or json.' === $expect_error( static fn() => $invoke( array( 'format' => 'csv' ) ) ), 'digest-requests rejects an unknown format' );
		$ability->result = new WP_Error( 'forbidden', 'Sorry, you are not allowed to do that.' );
		$assert( 'Sorry, you are not allowed to do that.' === $expect_error( static fn() => $invoke() ), 'digest-requests surfaces ability errors' );

		// Owner site guard.
		$GLOBALS['edr_blog_id'] = 1;
		$message                = (string) $expect_error( static fn() => $invoke() );
		$assert( false !== strpos( $message, '--url=https://events.extrachill.com' ), 'digest-requests requires the events site' );

		if ( $failures ) {
			fwrite( STDERR, "{$failures} failure(s)\n" );
			exit( 1 );
		}

		echo "EventsDigestRequestsCommandTest: OK\n";
	}
}

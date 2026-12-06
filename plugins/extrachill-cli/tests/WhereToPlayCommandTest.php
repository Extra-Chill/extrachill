<?php
/**
 * Contract tests for `wp extrachill events where-to-play` (extrachill#2251).
 *
 * Run standalone: php tests/WhereToPlayCommandTest.php
 */

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\\Utils\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$GLOBALS['wtp_cli_tables'][] = array(
				'format' => $format,
				'items'  => $items,
				'fields' => $fields,
			);
		}
	}
}

namespace {
	$where_to_play_wp_bootstrapped = function_exists( 'wp_get_ability' );

	if ( ! $where_to_play_wp_bootstrapped ) {
		define( 'ABSPATH', __DIR__ . '/' );

		class WhereToPlayCliTestError extends \RuntimeException {}

		class WP_CLI {
			public static $messages = array();
			public static function error( $message ) { throw new WhereToPlayCliTestError( $message ); }
			public static function log( $message ) { self::$messages[] = $message; }
			public static function success( $message ) { self::$messages[] = 'Success: ' . $message; }
			public static function warning( $message ) { self::$messages[] = 'Warning: ' . $message; }
		}

		class WP_Error {
			private $message;
			public function __construct( $code, $message ) { $this->message = $message; }
			public function get_error_message() { return $this->message; }
		}

		class WhereToPlayCliTestAbility {
			public $inputs = array();
			public $result = array();
			public function execute( $input ) { $this->inputs[] = $input; return $this->result; }
		}

		$GLOBALS['wtp_cli_abilities'] = array();
		$GLOBALS['wtp_cli_blog_id']   = 7;
		$GLOBALS['wtp_cli_tables']    = array();

		function wp_get_ability( $slug ) { return $GLOBALS['wtp_cli_abilities'][ $slug ] ?? null; }
		function is_wp_error( $value ) { return $value instanceof WP_Error; }
		function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
		function ec_get_blog_id( $key ) { return 'events' === $key ? 7 : 0; }
		function ec_get_site_url( $key ) { return 'https://' . $key . '.extrachill.com'; }
		function get_current_blog_id() { return $GLOBALS['wtp_cli_blog_id']; }

		require_once dirname( __DIR__ ) . '/inc/OwnerSiteAbility.php';
		require_once dirname( __DIR__ ) . '/inc/Commands/Events/WhereToPlayCommand.php';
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
			} catch ( WhereToPlayCliTestError $e ) {
				return $e->getMessage();
			}
			return null;
		};

		$ability = new WhereToPlayCliTestAbility();
		$GLOBALS['wtp_cli_abilities'] = array( 'extrachill/booking-intel-query' => $ability );

		$command = '\\ExtraChill\\CLI\\Commands\\Events\\WhereToPlayCommand';
		$map     = \ExtraChill\CLI\CommandRegistry::map();
		$assert( \ExtraChill\CLI\Commands\Events\WhereToPlayCommand::class === ( $map['extrachill events where-to-play'] ?? null ), 'registry maps events where-to-play' );

		// Input mapping clamps counts to the server cap.
		$assert(
			array(
				'artist'      => 'band',
				'city'        => 'austin',
				'venue_limit' => 10,
				'act_limit'   => 1,
			) === $command::build_input( 'band', 'austin', array( 'venues' => '500', 'acts' => '0' ) ),
			'build_input clamps venues and acts to 1..10'
		);

		$ability->result = array(
			'reference' => array( 'name' => 'Band' ),
			'city'      => array( 'name' => 'Austin' ),
			'venues'    => array(
				array(
					'name'             => 'Small Room',
					'tier'             => 'bar_gig',
					'comparable_bills' => 4,
					'url'              => 'https://events.extrachill.com/venue/small-room/',
					'action'           => array(
						'type' => 'inquiry',
						'url'  => 'https://events.extrachill.com/venue/small-room/?ec_from=where-to-play#booking-inquiry',
					),
				),
			),
			'acts'      => array(
				array(
					'name'          => 'Neighbor',
					'shared_bills'  => 2,
					'shared_rooms'  => 1,
					'local_support' => true,
				),
			),
		);
		( new \ExtraChill\CLI\Commands\Events\WhereToPlayCommand() )( array( 'band', 'austin' ), array() );
		$assert( array( 'artist' => 'band', 'city' => 'austin', 'venue_limit' => 8, 'act_limit' => 8 ) === $ability->inputs[0], 'command forwards defaults' );
		$assert( 2 === count( $GLOBALS['wtp_cli_tables'] ), 'command prints venue and act tables' );
		$venue_row = $GLOBALS['wtp_cli_tables'][0]['items'][0] ?? array();
		$assert( 1 === ( $venue_row['rank'] ?? null ) && 'inquiry' === ( $venue_row['action'] ?? null ), 'venue row carries rank and inquiry action' );
		$assert( ! in_array( 'followers', $GLOBALS['wtp_cli_tables'][0]['fields'], true ), 'no follower column' );
		$assert( 'yes' === ( $GLOBALS['wtp_cli_tables'][1]['items'][0]['local_support'] ?? null ), 'act row flags local support' );

		// Ability errors surface as CLI errors.
		$ability->result = new WP_Error( 'where_to_play_unknown_city', 'We could not find that city on the calendar.' );
		$assert( 'We could not find that city on the calendar.' === $expect_error( static fn() => ( new \ExtraChill\CLI\Commands\Events\WhereToPlayCommand() )( array( 'band', 'nowhere' ), array() ) ), 'command surfaces WP_Error' );
		$assert( null !== $expect_error( static fn() => ( new \ExtraChill\CLI\Commands\Events\WhereToPlayCommand() )( array( 'band' ), array() ) ), 'command requires a city' );

		// Owner site: off the events blog, point at --url instead of executing.
		$GLOBALS['wtp_cli_blog_id'] = 1;
		$calls                      = count( $ability->inputs );
		$message                    = (string) $expect_error( static fn() => ( new \ExtraChill\CLI\Commands\Events\WhereToPlayCommand() )( array( 'band', 'austin' ), array() ) );
		$assert( false !== strpos( $message, '--url=https://events.extrachill.com' ), 'command requires the events site' );
		$assert( count( $ability->inputs ) === $calls, 'command does not execute off the owner site' );

		if ( $failures ) {
			fwrite( STDERR, "{$failures} failure(s)\n" );
			exit( 1 );
		}

		echo "WhereToPlayCommandTest: OK\n";
	}
}

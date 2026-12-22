<?php
/** Focused contract coverage for the Pulse CLI adapter. */

namespace {
	if ( ! defined( 'ABSPATH' ) && ! class_exists( 'WP_CLI', false ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
		define( 'PULSE_CLI_STANDALONE', true );
	}
}

namespace WP_CLI\Utils {
	if ( defined( 'PULSE_CLI_STANDALONE' ) ) {
		function get_flag_value( $args, $flag, $default ) {
			return $args[ $flag ] ?? $default;
		}
	}
}

namespace {
	use ExtraChill\CLI\CommandRegistry;
	use ExtraChill\CLI\Commands\Pulse\PulseCommand;

	if ( class_exists( 'WP_UnitTestCase' ) ) {
		class PulseCommandTest extends WP_UnitTestCase {
			public function test_pulse_command_is_registered(): void {
				require_once dirname( __DIR__ ) . '/inc/Autoloader.php';
				\ExtraChill\CLI\Autoloader::register( dirname( __DIR__ ) . '/' );
				$this->assertSame( PulseCommand::class, CommandRegistry::map()['extrachill pulse'] );
				$this->assertTrue( class_exists( PulseCommand::class ) );
			}
		}
	}

	if ( defined( 'PULSE_CLI_STANDALONE' ) ) {
		class WP_CLI {
			public static array $lines = array();

			public static function line( $message ): void {
				self::$lines[] = json_decode( $message, true, 512, JSON_THROW_ON_ERROR );
			}

			public static function error( $message ): never {
				throw new RuntimeException( $message );
			}
		}

		class Pulse_Test_Ability {
			public function __construct( private string $name ) {}

			public function execute( $input ): array {
				$GLOBALS['pulse_cli_calls'][] = array( $this->name, $input );
				return 'extrachill/pulse-list-sources' === $this->name ? array( 'charts' => array() ) : array( 'dry_run' => $input['dry_run'] );
			}
		}

		function ec_get_blog_id( $key ) { return 'wire' === $key ? 11 : 0; }
		function ec_get_site_url( $key ) { return 'wire' === $key ? 'https://wire.extrachill.com' : ''; }
		function get_current_blog_id() { return $GLOBALS['pulse_cli_blog']; }
		function wp_get_ability( $name ) { return new Pulse_Test_Ability( $name ); }
		function is_wp_error( $result ) { return false; }
		function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

		function pulse_cli_expect( $condition, $message ): void {
			if ( ! $condition ) {
				throw new RuntimeException( $message );
			}
		}

		require_once dirname( __DIR__ ) . '/inc/Autoloader.php';
		\ExtraChill\CLI\Autoloader::register( dirname( __DIR__ ) . '/' );
		pulse_cli_expect( PulseCommand::class === CommandRegistry::map()['extrachill pulse'], 'Pulse must be present in the command registry.' );

		$GLOBALS['pulse_cli_blog']  = 11;
		$GLOBALS['pulse_cli_calls'] = array();
		$command                    = new PulseCommand();
		$command->snapshot( array(), array( 'dry-run' => true ) );
		$command->snapshot( array(), array() );
		$command->sources();
		pulse_cli_expect(
			array(
				array( 'extrachill/pulse-snapshot-charts', array( 'dry_run' => true ) ),
				array( 'extrachill/pulse-snapshot-charts', array( 'dry_run' => false ) ),
				array( 'extrachill/pulse-list-sources', null ),
			) === $GLOBALS['pulse_cli_calls'],
			'Commands must dispatch to their Wire abilities with exactly the mapped input.'
		);
		pulse_cli_expect( array( array( 'dry_run' => true ), array( 'dry_run' => false ), array( 'charts' => array() ) ) === WP_CLI::$lines, 'The CLI must print the ability reports.' );

		$GLOBALS['pulse_cli_blog'] = 1;
		$wrong_site               = null;
		try {
			$command->sources();
		} catch ( RuntimeException $error ) {
			$wrong_site = $error->getMessage();
		}
		pulse_cli_expect( str_contains( $wrong_site ?? '', '--url=https://wire.extrachill.com' ) && 3 === count( $GLOBALS['pulse_cli_calls'] ), 'The wrong site must be rejected before dispatch and provide the owner URL.' );

		fwrite( STDOUT, "Pulse CLI tests passed.\n" );
	}
}

<?php
/**
 * Contract tests for `wp extrachill features`: thin adapters over the
 * extrachill-users feature rollout abilities.
 *
 * Run standalone: php tests/FeaturesCommandTest.php
 */

// phpcs:disable -- Standalone test doubles for WP-CLI, WordPress and abilities.

namespace WP_CLI\Utils {
	if ( ! function_exists( __NAMESPACE__ . '\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$GLOBALS['features_test_formatted'][] = compact( 'format', 'items', 'fields' );
		}
	}
}

namespace {
	use ExtraChill\CLI\CommandRegistry;
	use ExtraChill\CLI\Commands\Platform\FeaturesCommand;

	// Real WordPress (managed PHPUnit harness) already declares these doubles.
	if ( ! function_exists( 'wp_get_ability' ) && ! class_exists( 'WP_Error', false ) ) {

		define( 'ABSPATH', __DIR__ . '/' );

		class FeaturesCommandTestError extends RuntimeException {}

		class WP_CLI {
			public static $messages = array();

			public static function error( $message ) {
				throw new FeaturesCommandTestError( $message );
			}

			public static function success( $message ) {
				self::$messages[] = 'Success: ' . $message;
			}
		}

		class WP_Error {
			private $message;

			public function __construct( $code, $message ) {
				unset( $code );
				$this->message = $message;
			}

			public function get_error_message() {
				return $this->message;
			}
		}

		class FeaturesCommandTestAbility {
			private $name;

			public function __construct( $name ) {
				$this->name = $name;
			}

			public function execute( $input = null ) {
				$GLOBALS['features_test_calls'][] = array( $this->name, $input );
				$response                         = $GLOBALS['features_test_responses'][ $this->name ] ?? array();
				return is_callable( $response ) ? $response( $input ) : $response;
			}
		}

		$GLOBALS['features_test_calls']     = array();
		$GLOBALS['features_test_responses'] = array();
		$GLOBALS['features_test_formatted'] = array();
		$GLOBALS['features_test_missing']   = array();

		function wp_get_ability( $name ) {
			if ( in_array( $name, $GLOBALS['features_test_missing'], true ) ) {
				return null;
			}
			return new FeaturesCommandTestAbility( $name );
		}
		function is_wp_error( $value ) {
			return $value instanceof WP_Error;
		}

		function features_assert( $condition, $message ) {
			if ( ! $condition ) {
				throw new RuntimeException( $message . "\nCalls: " . var_export( $GLOBALS['features_test_calls'], true ) . "\nMessages: " . var_export( WP_CLI::$messages, true ) );
			}
		}
		function features_expect_error( callable $run, $needle, $message ) {
			try {
				$run();
			} catch ( FeaturesCommandTestError $error ) {
				features_assert( false !== strpos( $error->getMessage(), $needle ), $message . ' (got: ' . $error->getMessage() . ')' );
				return;
			}
			throw new RuntimeException( $message . ' (no error raised)' );
		}
		function features_reset() {
			$GLOBALS['features_test_calls']     = array();
			$GLOBALS['features_test_formatted'] = array();
			$GLOBALS['features_test_missing']   = array();
			WP_CLI::$messages                   = array();
		}

		require_once dirname( __DIR__ ) . '/inc/CommandRegistry.php';
		require_once dirname( __DIR__ ) . '/inc/Commands/Platform/FeaturesCommand.php';

		// Registry wiring.
		features_assert( ( CommandRegistry::map()['extrachill features'] ?? null ) === FeaturesCommand::class, 'Registry maps extrachill features' );

		$command = new FeaturesCommand();
		$rows    = array(
			array(
				'feature'        => 'shop',
				'ceiling'        => 'public',
				'default_tier'   => 'public',
				'stored_tier'    => 'team',
				'effective_tier' => 'team',
			),
			array(
				'feature'        => 'brand_socials',
				'ceiling'        => 'admin',
				'default_tier'   => 'admin',
				'stored_tier'    => null,
				'effective_tier' => 'admin',
			),
		);
		$GLOBALS['features_test_responses']['extrachill/list-feature-rollouts'] = array( 'features' => $rows );

		// list: defaults to a table of the ability rows with the documented fields.
		features_reset();
		$command->list_( array(), array() );
		features_assert( array( array( 'extrachill/list-feature-rollouts', null ) ) === $GLOBALS['features_test_calls'], 'list executes the list ability' );
		$formatted = $GLOBALS['features_test_formatted'][0] ?? array();
		features_assert( 'table' === ( $formatted['format'] ?? null ), 'list defaults to table' );
		features_assert( $rows === ( $formatted['items'] ?? null ), 'list passes ability rows unchanged' );
		features_assert( array( 'feature', 'ceiling', 'default_tier', 'stored_tier', 'effective_tier' ) === ( $formatted['fields'] ?? null ), 'list renders the row fields' );

		// list: --format passes through.
		foreach ( array( 'json', 'csv', 'yaml' ) as $format ) {
			features_reset();
			$command->list_( array(), array( 'format' => $format ) );
			features_assert( $format === ( $GLOBALS['features_test_formatted'][0]['format'] ?? null ), "list honours --format={$format}" );
		}

		// list: ability errors become CLI errors.
		features_reset();
		$GLOBALS['features_test_responses']['extrachill/list-feature-rollouts'] = new WP_Error( 'ability_invalid_permissions', 'Ability "extrachill/list-feature-rollouts" does not have necessary permission.' );
		features_expect_error( fn() => $command->list_( array(), array() ), 'does not have necessary permission', 'list surfaces ability errors' );

		// set: passes exact input and reports the updated row.
		features_reset();
		$GLOBALS['features_test_responses']['extrachill/set-feature-rollout'] = static fn( $input ) => array(
			'feature'        => $input['feature'],
			'ceiling'        => 'public',
			'default_tier'   => 'public',
			'stored_tier'    => $input['tier'],
			'effective_tier' => $input['tier'],
		);
		$command->set( array( 'shop', 'team' ), array() );
		features_assert(
			array(
				array(
					'extrachill/set-feature-rollout',
					array(
						'feature' => 'shop',
						'tier'    => 'team',
					),
				),
			) === $GLOBALS['features_test_calls'],
			'set executes the set ability with exact input'
		);
		features_assert( array( 'Success: Feature shop set to team (effective: team, ceiling: public).' ) === WP_CLI::$messages, 'set reports the updated row' );

		// set: above-ceiling, unknown feature and invalid tier errors surface verbatim.
		foreach ( array(
			'Tier "public" exceeds the code ceiling for "brand_socials" (ceiling: admin). Raise the ceiling in code before promoting.',
			'Unknown feature "nope". It is not registered in the feature ceiling registry.',
			'Invalid tier "everyone". Valid tiers: admin, team, public.',
		) as $error_message ) {
			features_reset();
			$GLOBALS['features_test_responses']['extrachill/set-feature-rollout'] = new WP_Error( 'refused', $error_message );
			features_expect_error( fn() => $command->set( array( 'brand_socials', 'public' ), array() ), $error_message, 'set surfaces the ability message' );
			features_assert( array() === WP_CLI::$messages, 'set reports no success on error' );
		}

		// Missing owner plugin.
		features_reset();
		$GLOBALS['features_test_missing'] = array( 'extrachill/set-feature-rollout' );
		features_expect_error( fn() => $command->set( array( 'shop', 'team' ), array() ), 'is not available', 'set errors when the ability is missing' );

		fwrite( STDOUT, "Features command tests passed.\n" );
	}
}

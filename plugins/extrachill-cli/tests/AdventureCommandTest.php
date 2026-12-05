<?php
/** Executable tests for the AI Adventure CLI adapter (extrachill#2235). */

namespace WP_CLI\Utils {
	if ( ! function_exists( __NAMESPACE__ . '\\format_items' ) ) {
		function format_items( $format, $items, $fields ) {
			$GLOBALS['adv_cli_formats'][] = compact( 'format', 'items', 'fields' );
		}
	}
}

namespace {
	use ExtraChill\CLI\Commands\Content\AdventureCommand;

	// Real WordPress (the managed PHPUnit harness loads every *Test.php) already
	// declares WP_CLI, WP_Error, wp_get_ability and is_wp_error, so the doubles
	// below would fatal. Run standalone: php tests/AdventureCommandTest.php.
	$adv_cli_wp_bootstrapped = function_exists( 'wp_get_ability' ) || class_exists( 'WP_Error', false );

	if ( ! $adv_cli_wp_bootstrapped ) {
		define( 'ABSPATH', __DIR__ . '/' );

		class AdvCliError extends \RuntimeException {}

		class WP_CLI {
			public static $messages = array();

			public static function error( $message ) {
				throw new AdvCliError( $message );
			}

			public static function log( $message ) {
				self::$messages[] = $message;
			}

			public static function success( $message ) {
				self::$messages[] = 'Success: ' . $message;
			}
		}

		class WP_Error {
			private $message;

			public function __construct( $code, $message ) {
				$this->message = $message;
			}

			public function get_error_message() {
				return $this->message;
			}
		}

		class AdvCliAbility {
			public $inputs = array();
			public $result = array();

			public function execute( $input ) {
				$this->inputs[] = $input;
				return $this->result;
			}
		}

		$GLOBALS['adv_cli_abilities'] = array();

		function wp_get_ability( $name ) {
			return $GLOBALS['adv_cli_abilities'][ $name ] ?? null;
		}

		function is_wp_error( $value ) {
			return $value instanceof WP_Error;
		}

		function absint( $value ) {
			return abs( (int) $value );
		}

		function wp_json_encode( $value, $flags = 0 ) {
			return json_encode( $value, $flags );
		}

		function adv_cli_assert_same( $expected, $actual, $message ) {
			if ( $expected !== $actual ) {
				throw new \RuntimeException( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
			}
		}

		function adv_cli_reset(): void {
			WP_CLI::$messages             = array();
			$GLOBALS['adv_cli_formats']   = array();
			$GLOBALS['adv_cli_abilities'] = array(
				'extrachill/ai-adventure-create'   => new AdvCliAbility(),
				'extrachill/ai-adventure-get'      => new AdvCliAbility(),
				'extrachill/ai-adventure-update'   => new AdvCliAbility(),
				'extrachill/ai-adventure-validate' => new AdvCliAbility(),
			);
		}

		require_once dirname( __DIR__ ) . '/inc/Commands/Content/AdventureCommand.php';

		$command   = new AdventureCommand();
		$adventure = array(
			'title' => 'Last Call',
			'paths' => array(
				array(
					'label' => 'Bar',
					'steps' => array(
						array(
							'id'       => 'start',
							'label'    => 'Walk in',
							'triggers' => array( array( 'action' => 'Leave', 'destination' => 'end_game' ) ),
						),
					),
				),
			),
		);
		$file = tempnam( sys_get_temp_dir(), 'adv' );
		// Unknown keys in the file are not forwarded to the ability.
		file_put_contents( $file, json_encode( array_merge( $adventure, array( 'post_status' => 'publish' ) ) ) );
		$GLOBALS['wp_filesystem'] = new class() {
			public function get_contents( $path ) {
				return file_get_contents( $path );
			}
		};

		// create: flags map onto the ability input; file keys limited to the shape.
		adv_cli_reset();
		$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-create']->result = array(
			'post_id'    => 7,
			'created'    => true,
			'path_count' => 1,
			'step_count' => 1,
			'edit_url'   => 'https://example.test/edit',
		);
		$command->create( array(), array( 'file' => $file, 'title' => 'Post', 'status' => 'draft', 'post_type' => 'page' ) );
		adv_cli_assert_same(
			array( array_merge( $adventure, array( 'post_title' => 'Post', 'post_status' => 'draft', 'post_type' => 'page' ) ) ),
			$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-create']->inputs,
			'create forwards the adventure shape plus post flags.'
		);

		// update: positional post id, --index, file shape.
		adv_cli_reset();
		$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-update']->result = array(
			'post_id'     => 7,
			'block_index' => 1,
			'path_count'  => 1,
			'step_count'  => 1,
			'edit_url'    => '',
		);
		$command->update( array( '7' ), array( 'file' => $file, 'index' => '1' ) );
		adv_cli_assert_same(
			array( array_merge( $adventure, array( 'post_id' => 7, 'index' => 1 ) ) ),
			$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-update']->inputs,
			'update forwards post_id, index, and the adventure shape.'
		);

		// get --format=json prints only the round-trippable adventure shape.
		adv_cli_reset();
		$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-get']->result = array(
			'post_id'         => 7,
			'index'           => 0,
			'adventure_count' => 1,
			'adventure'       => $adventure,
		);
		$command->get( array( '7' ), array( 'format' => 'json' ) );
		adv_cli_assert_same( $adventure, json_decode( WP_CLI::$messages[0], true ), 'get --format=json prints the adventure shape.' );

		// validate: invalid results render errors and halt.
		adv_cli_reset();
		$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-validate']->result = array(
			'valid'      => false,
			'errors'     => array( array( 'code' => 'unknown_destination', 'field' => 'paths[0]', 'message' => 'Nope.' ) ),
			'path_count' => 1,
			'step_count' => 1,
		);
		try {
			$command->validate( array(), array( 'file' => $file ) );
			throw new \RuntimeException( 'Expected validate to halt on an invalid adventure.' );
		} catch ( AdvCliError $e ) {
			adv_cli_assert_same( 'Adventure is invalid (1 errors).', $e->getMessage(), 'validate halts with an error count.' );
		}
		adv_cli_assert_same( 'unknown_destination', $GLOBALS['adv_cli_formats'][0]['items'][0]['code'], 'validate lists the errors.' );

		// Ability errors and missing abilities surface cleanly.
		adv_cli_reset();
		$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-create']->result = new WP_Error( 'invalid_adventure', 'The adventure is invalid.' );
		try {
			$command->create( array(), array( 'file' => $file ) );
			throw new \RuntimeException( 'Expected create to halt on an ability error.' );
		} catch ( AdvCliError $e ) {
			adv_cli_assert_same( 'The adventure is invalid.', $e->getMessage(), 'Ability errors are surfaced verbatim.' );
		}

		adv_cli_reset();
		$GLOBALS['adv_cli_abilities']['extrachill/ai-adventure-validate'] = null;
		try {
			$command->validate( array(), array( 'file' => $file ) );
			throw new \RuntimeException( 'Expected validate to halt when the ability is missing.' );
		} catch ( AdvCliError $e ) {
			adv_cli_assert_same( true, str_contains( $e->getMessage(), 'extrachill-ai-adventure' ), 'Missing ability names the owner plugin.' );
		}

		unlink( $file );
		fwrite( STDOUT, "AdventureCommand tests passed.\n" );
	}
}

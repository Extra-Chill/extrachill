<?php
/**
 * Adapter tests for `wp extrachill email status|lookup` (extrachill#2417).
 *
 * Run standalone: `php tests/EmailCommandTest.php`.
 */

// phpcs:disable -- Standalone test doubles for WP-CLI, WordPress and abilities.

namespace {
	global $email_command_wp_bootstrapped, $email_command_status, $email_command_lookup, $email_command_formats;
	$email_command_wp_bootstrapped = function_exists( 'get_user_by' );

	if ( ! $email_command_wp_bootstrapped ) {
		define( 'ABSPATH', __DIR__ . '/' );

		class WP_CLI {
			public static $messages = array();
			public static $printed  = array();

			public static function log( $message ) {
				self::$messages[] = $message;
			}

			public static function success( $message ) {
				self::$messages[] = 'Success: ' . $message;
			}

			public static function warning( $message ) {
				self::$messages[] = 'Warning: ' . $message;
			}

			public static function print_value( $value, $assoc_args = array() ) {
				self::$printed[] = array( $value, $assoc_args );
			}

			public static function error( $message ) {
				throw new \RuntimeException( 'wp-cli-error: ' . $message );
			}
		}

		class EmailCommandTestAbility {
			public $result = array();
			public $inputs = array();

			public function execute( $input ) {
				$this->inputs[] = $input;
				return $this->result;
			}
		}

		$email_command_status = new EmailCommandTestAbility();
		$email_command_lookup = new EmailCommandTestAbility();

		function wp_get_ability( $name ) {
			global $email_command_status, $email_command_lookup;
			if ( 'extrachill/get-email-delivery-status' === $name ) {
				return $email_command_status;
			}
			if ( 'extrachill/lookup-email-delivery' === $name ) {
				return $email_command_lookup;
			}
			return null;
		}

		function is_wp_error( $value ) {
			return false;
		}

		function wp_json_encode( $value ) {
			return json_encode( $value );
		}

		function email_command_assert_same( $expected, $actual, $message ) {
			if ( $expected !== $actual ) {
				throw new \RuntimeException( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
			}
		}

		function email_command_errors( callable $callback ) {
			try {
				$callback();
			} catch ( \RuntimeException $e ) {
				return 0 === strpos( $e->getMessage(), 'wp-cli-error:' ) ? $e->getMessage() : '';
			}
			return '';
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! $email_command_wp_bootstrapped ) {
		$email_command_formats = array();

		function format_items( $format, $items, $fields ) {
			global $email_command_formats;
			$email_command_formats[] = compact( 'format', 'items', 'fields' );
		}
	}
}

namespace {
	use ExtraChill\CLI\Commands\Email\EmailCommand;

	if ( ! $email_command_wp_bootstrapped ) {
		require_once dirname( __DIR__ ) . '/inc/Commands/Email/EmailCommand.php';

		global $email_command_status, $email_command_lookup, $email_command_formats;

		$command = new EmailCommand();
		$healthy = array(
			'success'         => true,
			'logging_enabled' => true,
			'hooks'           => array(
				'wp_mail_succeeded' => true,
				'wp_mail_failed'    => true,
			),
			'retention_days'  => 30,
			'last_sent_at'    => '2026-12-09 01:06:56',
			'last_failed_at'  => null,
			'counts'          => array(
				'sent_24h'   => 4,
				'failed_24h' => 0,
				'sent_7d'    => 30,
				'failed_7d'  => 1,
			),
			'cleanup_error'   => null,
			'mailer'          => array(
				'easy_wp_smtp_active' => true,
				'mailer'              => 'smtp',
				'smtp_host'           => 'email-smtp.us-east-1.amazonaws.com',
			),
		);

		// Healthy status renders a table and does not error.
		$email_command_status->result = $healthy;
		email_command_assert_same( '', email_command_errors( static function () use ( $command ) {
			$command->status( array(), array() );
		} ), 'Healthy status must not error.' );
		$table = end( $email_command_formats );
		email_command_assert_same( array( 'field', 'value' ), $table['fields'], 'Status renders field/value rows.' );
		$values = array_column( $table['items'], 'value', 'field' );
		email_command_assert_same( 'yes', $values['logging_enabled'], 'logging_enabled is shown.' );
		email_command_assert_same( '4', $values['sent_24h'], 'Counts are shown.' );
		email_command_assert_same( 'smtp', $values['mailer:mailer'], 'Mailer is shown.' );

		// Disabled logging is a health-check failure, in every format.
		$disabled                     = $healthy;
		$disabled['logging_enabled']  = false;
		$disabled['hooks']['wp_mail_failed'] = false;
		$email_command_status->result = $disabled;
		$error                        = email_command_errors( static function () use ( $command ) {
			$command->status( array(), array() );
		} );
		email_command_assert_same( true, false !== strpos( $error, 'logging is disabled' ), 'Disabled logging must WP_CLI::error.' );
		$table  = end( $email_command_formats );
		$values = array_column( $table['items'], 'value', 'field' );
		email_command_assert_same( 'missing', $values['hook:wp_mail_failed'], 'The missing hook is named before failing.' );

		$error = email_command_errors( static function () use ( $command ) {
			$command->status( array(), array( 'format' => 'json' ) );
		} );
		email_command_assert_same( true, '' !== $error, 'json status also fails when logging is disabled.' );
		email_command_assert_same( 'json', \WP_CLI::$printed[0][1]['format'], 'json status prints the raw ability result first.' );

		// Lookup forwards the address, window, and limit to the ability.
		$email_command_lookup->result = array(
			'retention_days' => 30,
			'events'         => array(
				array(
					'id'         => 9,
					'blog_id'    => 4,
					'event_type' => 'email_sent',
					'context'    => 'data-machine',
					'error_code' => '',
					'created_at' => '2026-12-09 01:06:56',
				),
			),
		);
		$command->lookup( array( 'artist@example.com' ), array(
			'since'  => '2026-12-09',
			'format' => 'json',
		) );
		$input = end( $email_command_lookup->inputs );
		email_command_assert_same( 'artist@example.com', $input['email'], 'The address is forwarded to the ability.' );
		email_command_assert_same( '2026-12-09', $input['since'], '--since is forwarded.' );
		email_command_assert_same( 50, $input['limit'], 'The default limit is 50.' );
		$json = end( $email_command_formats );
		email_command_assert_same( array( 'id', 'blog_id', 'event_type', 'context', 'error_code', 'created_at' ), $json['fields'], 'Lookup columns match the ability contract.' );
		email_command_assert_same( 'data-machine', $json['items'][0]['context'], 'Events are rendered.' );

		// Empty table lookups report success rather than an empty table.
		$email_command_lookup->result = array(
			'retention_days' => 30,
			'events'         => array(),
		);
		\WP_CLI::$messages            = array();
		$before                       = count( $email_command_formats );
		$command->lookup( array( 'nobody@example.com' ), array() );
		email_command_assert_same( $before, count( $email_command_formats ), 'Empty lookups do not render a table.' );
		email_command_assert_same( true, false !== strpos( implode( "\n", \WP_CLI::$messages ), 'No email delivery events' ), 'Empty lookups say so.' );
		email_command_assert_same( false, array_key_exists( 'since', end( $email_command_lookup->inputs ) ), 'An omitted --since is not forwarded.' );

		echo "EmailCommandTest passed\n";
	}
}

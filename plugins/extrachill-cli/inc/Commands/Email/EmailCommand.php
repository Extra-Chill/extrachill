<?php
/**
 * Email Delivery CLI Command
 *
 * Thin adapter over the extrachill-analytics email delivery abilities
 * (`extrachill/get-email-delivery-status`, `extrachill/lookup-email-delivery`).
 * Hashing, queries, and the credential allowlist live in the abilities.
 *
 * @package ExtraChill\CLI\Commands\Email
 */

namespace ExtraChill\CLI\Commands\Email;

use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Implements `wp extrachill email`.
 */
class EmailCommand {

	/**
	 * Lookup row fields in output order.
	 *
	 * @var string[]
	 */
	const LOOKUP_FIELDS = array( 'id', 'blog_id', 'event_type', 'context', 'error_code', 'created_at', 'outcome', 'bounce_type', 'bounce_subtype', 'diagnostic_code', 'outcome_at', 'message_id' );

	/** Meaning of SES delivery for operators. */
	const DELIVERY_NOTE = 'Delivered means accepted by the receiving server, not inbox placement.';

	/**
	 * Show email delivery logging health.
	 *
	 * Reports whether wp_mail outcome logging is wired, recent sent/failed
	 * volume, the last sent/failed timestamps, any stored cleanup error, and
	 * the active mailer. Exits non-zero when logging is disabled, so it works
	 * as a health check. SMTP credentials are never shown.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill email status
	 *     wp extrachill email status --format=json
	 *
	 * @when after_wp_load
	 */
	public function status( $args, $assoc_args ) {
		unset( $args );

		$result = $this->execute( 'extrachill/get-email-delivery-status', array() );
		$format = $assoc_args['format'] ?? 'table';

		if ( 'table' === $format ) {
			$counts = isset( $result['counts'] ) && is_array( $result['counts'] ) ? $result['counts'] : array();
			$mailer = isset( $result['mailer'] ) && is_array( $result['mailer'] ) ? $result['mailer'] : array();
			$hooks  = isset( $result['hooks'] ) && is_array( $result['hooks'] ) ? $result['hooks'] : array();
			$rows   = array(
				array(
					'field' => 'logging_enabled',
					'value' => ! empty( $result['logging_enabled'] ) ? 'yes' : 'no',
				),
			);
			foreach ( $hooks as $hook => $registered ) {
				$rows[] = array(
					'field' => 'hook:' . $hook,
					'value' => $registered ? 'registered' : 'missing',
				);
			}
			foreach ( array( 'retention_days', 'last_sent_at', 'last_failed_at' ) as $key ) {
				$rows[] = array(
					'field' => $key,
					'value' => isset( $result[ $key ] ) ? (string) $result[ $key ] : '-',
				);
			}
			foreach ( $counts as $key => $value ) {
				$rows[] = array(
					'field' => $key,
					'value' => (string) (int) $value,
				);
			}
			$rows[] = array(
				'field' => 'cleanup_error',
				'value' => ! empty( $result['cleanup_error'] ) ? wp_json_encode( $result['cleanup_error'] ) : '-',
			);
			foreach ( $mailer as $key => $value ) {
				$rows[] = array(
					'field' => 'mailer:' . $key,
					'value' => is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : ( null === $value ? '-' : (string) $value ),
				);
			}
			Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
			WP_CLI::log( self::DELIVERY_NOTE );
		} else {
			WP_CLI::print_value( $result, array( 'format' => $format ) );
		}

		if ( empty( $result['logging_enabled'] ) ) {
			WP_CLI::error( 'Email delivery logging is disabled: the analytics wp_mail_succeeded/wp_mail_failed callbacks are not both registered.' );
		}
	}

	/**
	 * Look up email delivery events for one recipient address.
	 *
	 * The address is hashed by the ability and matched against stored
	 * recipient hashes; it is never stored. Only events inside the retention
	 * window are available.
	 *
	 * ## OPTIONS
	 *
	 * <email>
	 * : Recipient email address.
	 *
	 * [--since=<date>]
	 * : Only events at or after this UTC date or datetime (e.g. 2026-12-09).
	 *
	 * [--limit=<limit>]
	 * : Maximum events to return (1-200).
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill email lookup artist@example.com
	 *     wp extrachill email lookup artist@example.com --since=2026-12-09 --format=json
	 *
	 * @when after_wp_load
	 */
	public function lookup( $args, $assoc_args ) {
		$input = array(
			'email' => (string) ( $args[0] ?? '' ),
			'limit' => (int) ( $assoc_args['limit'] ?? 50 ),
		);
		if ( isset( $assoc_args['since'] ) ) {
			$input['since'] = (string) $assoc_args['since'];
		}

		$result = $this->execute( 'extrachill/lookup-email-delivery', $input );
		$events = isset( $result['events'] ) && is_array( $result['events'] ) ? $result['events'] : array();
		$format = $assoc_args['format'] ?? 'table';

		if ( empty( $events ) && 'table' === $format ) {
			WP_CLI::success( sprintf( 'No email delivery events found for that address in the last %d days.', (int) ( $result['retention_days'] ?? 30 ) ) );
			return;
		}

		Utils\format_items( $format, $events, self::LOOKUP_FIELDS );
		if ( 'table' === $format ) {
			WP_CLI::log( self::DELIVERY_NOTE );
		}
	}

	/**
	 * Execute an extrachill-analytics ability, turning failures into CLI errors.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Ability input.
	 * @return array Ability result.
	 */
	private function execute( $name, $input ) {
		$ability = wp_get_ability( $name );
		if ( ! $ability ) {
			WP_CLI::error( sprintf( 'Ability %s is not available. Is extrachill-analytics active?', $name ) );
		}

		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		return is_array( $result ) ? $result : array();
	}
}

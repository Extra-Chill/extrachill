<?php
/**
 * `wp extrachill events digest-requests`
 *
 * Thin adapter over the extrachill/list-guest-digest-requests ability
 * (extrachill-events, extrachill#2268): every guest Local Scene digest request
 * with its confirm-email delivery record. Emails are masked by the ability.
 *
 * @package ExtraChill\CLI\Commands\Events
 */

namespace ExtraChill\CLI\Commands\Events;

use ExtraChill\CLI\OwnerSiteAbility;
use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists guest digest requests with their delivery record.
 */
class DigestRequestsCommand {

	/** Table columns, in order. */
	const FIELDS = array( 'user_id', 'email', 'slug', 'status', 'requested_at', 'confirmed_at', 'email_status', 'sends', 'email_queued_at', 'email_sent_at', 'reminded_at', 'email_error' );

	/** Timestamp columns rendered as ISO 8601 in the table. */
	const TIMESTAMPS = array( 'requested_at', 'confirmed_at', 'email_queued_at', 'email_sent_at', 'reminded_at' );

	/**
	 * List guest weekly-digest requests with their confirm-email delivery.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Which requests to list.
	 * ---
	 * default: all
	 * options:
	 *   - pending
	 *   - confirmed
	 *   - all
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp extrachill events digest-requests --user=admin --url=events.extrachill.com
	 *     wp extrachill events digest-requests --status=pending --format=json --user=admin --url=events.extrachill.com
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ) {
		unset( $args );

		$status = (string) ( $assoc_args['status'] ?? 'all' );
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( ! in_array( $status, array( 'pending', 'confirmed', 'all' ), true ) ) {
			WP_CLI::error( '--status must be pending, confirmed or all.' );
		}
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			WP_CLI::error( '--format must be table or json.' );
		}

		$result = OwnerSiteAbility::get( 'events', 'Events', 'extrachill/list-guest-digest-requests' )->execute( array( 'status' => $status ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$rows = is_array( $result['requests'] ?? null ) ? $result['requests'] : array();

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		if ( empty( $rows ) ) {
			WP_CLI::log( 'No guest digest requests found.' );
			return;
		}

		$table = array();
		foreach ( $rows as $row ) {
			$line = array();
			foreach ( self::FIELDS as $field ) {
				$value          = $row[ $field ] ?? null;
				$line[ $field ] = null === $value ? '' : ( in_array( $field, self::TIMESTAMPS, true ) ? gmdate( 'Y-m-d H:i', (int) $value ) : $value );
			}
			$table[] = $line;
		}

		WP_CLI\Utils\format_items( 'table', $table, self::FIELDS );
		WP_CLI::log( sprintf( '%d request(s).', count( $rows ) ) );
	}
}

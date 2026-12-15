<?php
/**
 * Thin CLI adapter for the Events submission review report.
 *
 * @package ExtraChill\CLI\Commands\Events
 */

namespace ExtraChill\CLI\Commands\Events;

use ExtraChill\CLI\OwnerSiteAbility;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

class SubmissionReviewReportCommand {
	/**
	 * Summarize Events Bot verdicts and submission resolutions.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Look back this many days (1–365).
	 * ---
	 * default: 30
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
	 *     wp extrachill events submissions report --url=events.extrachill.com --user=reviewer --days=30 --format=json
	 *
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ) {
		$days   = filter_var( $assoc_args['days'] ?? '30', FILTER_VALIDATE_INT );
		$format = $assoc_args['format'] ?? 'table';
		if ( false === $days || $days < 1 || $days > 365 ) {
			WP_CLI::error( '--days must be an integer from 1 to 365.' );
		}
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			WP_CLI::error( '--format must be table or json.' );
		}

		$result = OwnerSiteAbility::get( 'events', 'Events', 'extrachill/event-submission-review-report' )->execute( array( 'days' => $days ) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		$rows = array();
		foreach ( $result as $metric => $value ) {
			if ( is_array( $value ) && $value ) {
				foreach ( $value as $label => $count ) {
					$rows[] = array(
						'metric' => $metric,
						'label'  => $label,
						'value'  => $count,
					);
				}
			} else {
				$rows[] = array(
					'metric' => $metric,
					'label'  => '',
					'value'  => is_scalar( $value ) ? $value : '—',
				);
			}
		}
		Utils\format_items( 'table', $rows, array( 'metric', 'label', 'value' ) );
	}
}

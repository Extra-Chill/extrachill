<?php
/**
 * First-touch conversion acquisition CLI adapter.
 *
 * @package ExtraChill\CLI\Commands\Analytics
 */

namespace ExtraChill\CLI\Commands\Analytics;

use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Present the conversion sources ability without recomputing metrics. */
class ConversionSourcesCommand {

	/**
	 * Show first-touch sources and landing paths for distinct converters.
	 *
	 * ## OPTIONS
	 *
	 * <conversion>
	 * : Conversion event type, e.g. form_submit, user_registration, newsletter_signup, or artist_signup_started.
	 *
	 * [--form=<form>]
	 * : Exact form identifier (only for form_submit).
	 *
	 * [--days=<days>]
	 * : Rolling lookback in days (default: 28).
	 *
	 * [--start-date=<date>]
	 * : Inclusive UTC start date (Y-m-d). Supply with --end-date.
	 *
	 * [--end-date=<date>]
	 * : Inclusive UTC end date (Y-m-d). The date pair overrides --days.
	 *
	 * [--blog-id=<id>]
	 * : Limit conversions to this blog. First touch is always network-wide.
	 *
	 * [--top-paths=<n>]
	 * : Maximum landing paths per source (default: 10).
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
	 *     wp extrachill analytics conversion-sources form_submit --form=events_submission_form --days=90
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Command options.
	 * @subcommand __default
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc_args ) {
		$ability = wp_get_ability( 'extrachill/get-conversion-sources' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/get-conversion-sources ability not found. Is extrachill-analytics active?' );
		}

		$result = $ability->execute(
			array(
				'conversion' => $args[0],
				'form'       => $assoc_args['form'] ?? '',
				'days'       => (int) ( $assoc_args['days'] ?? 28 ),
				'start_date' => $assoc_args['start-date'] ?? '',
				'end_date'   => $assoc_args['end-date'] ?? '',
				'blog_id'    => (int) ( $assoc_args['blog-id'] ?? 0 ),
				'top_paths'  => (int) ( $assoc_args['top-paths'] ?? 10 ),
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::print_value( $result, array( 'format' => 'json' ) );
			return;
		}

		$totals = $result['totals'];
		WP_CLI::log( sprintf( 'Attempts: %d (%d without visitor ID); distinct visitors: %d (%d without a first touch).', $totals['attempts'], $totals['attempts_without_identity'], $totals['distinct_visitors'], $totals['visitors_without_first_touch'] ) );
		$rows = array();
		foreach ( $result['sources'] as $source ) {
			$paths = array();
			foreach ( $source['landing_paths'] as $path ) {
				$paths[] = sprintf( '%s (%d)', $path['path'], $path['distinct_visitors'] );
			}
			$source['landing_paths'] = implode( ', ', $paths );
			$rows[]                  = $source;
		}
		Utils\format_items( 'table', $rows, array( 'source', 'distinct_visitors', 'landing_paths' ) );
	}
}

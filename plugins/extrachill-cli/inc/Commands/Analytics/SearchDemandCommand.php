<?php
/**
 * Analytics Search Demand CLI Command
 *
 * Thin wrapper over the extrachill/get-search-demand-gaps ability: zero-result
 * terms from site, calendar and My Shows search, classified as typo,
 * known_place or gap (coverage expansion candidate).
 *
 * @package ExtraChill\CLI\Commands\Analytics
 */

namespace ExtraChill\CLI\Commands\Analytics;

use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SearchDemandCommand {

	/**
	 * Show zero-result search demand classified as typo, known_place or gap.
	 *
	 * Gaps are the expansion worklist: places, artists, venues and festivals
	 * people searched for that we do not cover.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : UTC days to report, including today (1-90).
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--limit=<limit>]
	 * : Maximum terms to show. 0 for unlimited.
	 * ---
	 * default: 0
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
	 *     wp extrachill analytics search-demand
	 *     wp extrachill analytics search-demand --days=7 --format=json
	 *
	 * @subcommand __default
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc_args ) {
		$ability = wp_get_ability( 'extrachill/get-search-demand-gaps' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/get-search-demand-gaps ability not found. Is extrachill-analytics active and up to date?' );
		}

		$result = $ability->execute(
			array(
				'days'  => (int) ( $assoc_args['days'] ?? 30 ),
				'limit' => (int) ( $assoc_args['limit'] ?? 0 ),
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			$json = wp_json_encode( $result );
			if ( false === $json ) {
				WP_CLI::error( 'Could not encode the search demand report as JSON.' );
				return;
			}
			WP_CLI::line( $json );
			return;
		}

		$totals = $result['totals'] ?? array();
		WP_CLI::log(
			sprintf(
				'Search demand — %s — %d zero-result searches, %d terms: %d gap, %d known_place, %d typo',
				$result['period'] ?? '',
				(int) ( $totals['searches'] ?? 0 ),
				(int) ( $totals['terms'] ?? 0 ),
				(int) ( $totals['gap'] ?? 0 ),
				(int) ( $totals['known_place'] ?? 0 ),
				(int) ( $totals['typo'] ?? 0 )
			)
		);

		if ( empty( $result['terms'] ) ) {
			WP_CLI::log( 'No zero-result searches found.' );
			return;
		}

		$rows = array();
		foreach ( $result['terms'] as $term ) {
			$rows[] = array(
				'term'             => $term['term'],
				'classification'   => $term['classification'],
				'count'            => $term['count'],
				'unique_visitors'  => $term['unique_visitors'],
				'sources'          => implode( ',', $term['sources'] ),
				'matched'          => $term['matched']['name'] ?? '',
				'event_count'      => $term['event_count'] ?? '',
				'suggested_action' => $term['suggested_action'],
			);
		}
		Utils\format_items( 'table', $rows, array( 'term', 'classification', 'count', 'unique_visitors', 'sources', 'matched', 'event_count', 'suggested_action' ) );
	}
}

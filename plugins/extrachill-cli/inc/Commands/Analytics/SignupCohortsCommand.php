<?php
/**
 * Display signup cohorts from the analytics report ability.
 *
 * @package ExtraChill\CLI\Commands\Analytics
 */

namespace ExtraChill\CLI\Commands\Analytics;

use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SignupCohortsCommand {

	/**
	 * Show network-wide signup engagement and drop-off by entry path.
	 *
	 * ## OPTIONS
	 *
	 * [--weeks=<weeks>]
	 * : Number of UTC signup weeks (1-52), including the current week.
	 * ---
	 * default: 8
	 * ---
	 *
	 * [--source=<source>]
	 * : Filter by registration source or entry path (e.g. web/google).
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
	 * @subcommand __default
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc_args ) {
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/get-signup-cohorts' ) ) {
			WP_CLI::error( 'extrachill/get-signup-cohorts ability not found. Is extrachill-analytics active?' );
		}
		$weeks = filter_var( $assoc_args['weeks'] ?? 8, FILTER_VALIDATE_INT, array(
			'options' => array(
				'min_range' => 1,
				'max_range' => 52,
			),
		) );
		if ( false === $weeks ) {
			WP_CLI::error( '--weeks must be an integer from 1 to 52.' );
		}
		$result = wp_get_ability( 'extrachill/get-signup-cohorts' )->execute(
			array(
				'weeks'  => $weeks,
				'source' => $assoc_args['source'] ?? '',
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::print_value( $result, array( 'format' => 'json' ) );
			return;
		}

		WP_CLI::log( "Signup cohorts (UTC): {$result['since']} to {$result['as_of']}" );
		$rows = array();
		foreach ( array_merge( $result['cohorts'], $result['suspect']['cohorts'] ) as $cohort ) {
			$cohort['bucket'] = $cohort['suspect'] ? 'suspect' : 'headline';
			$cohort['steps']  = implode(
				'; ',
				array_map(
					static fn( $step, $counts ) => "{$step}: {$counts['reached']} reached / {$counts['not_reached']} not reached",
					array_keys( $cohort['next_steps'] ),
					array_values( $cohort['next_steps'] )
				)
			);
			foreach ( array( 'd1', 'd7', 'd14', 'd28' ) as $mark ) {
				$cohort[ $mark ] = null === $cohort[ $mark ] ? 'n/a' : number_format( 100 * $cohort[ $mark ], 1 ) . '%';
			}
			$rows[] = $cohort;
		}
		if ( $rows ) {
			Utils\format_items( 'table', $rows, array( 'cohort_week_start', 'entry_path', 'funnel', 'bucket', 'cohort_size', 'd1', 'd7', 'd14', 'd28', 'email_utm_returns', 'steps' ) );
		} else {
			WP_CLI::log( 'No signup cohorts in the selected window.' );
		}
		$drop = $result['biggest_drop_off'];
		if ( null !== $drop ) {
			WP_CLI::log( "Biggest drop-off: {$drop['entry_path']} → {$drop['step']} ({$drop['dropped_here']} signups)" );
		}
	}
}

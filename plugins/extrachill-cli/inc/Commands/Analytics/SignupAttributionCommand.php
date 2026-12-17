<?php
/**
 * Signup attribution CLI command.
 *
 * @package ExtraChill\CLI\Commands\Analytics
 */

namespace ExtraChill\CLI\Commands\Analytics;

use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/** Print the signup attribution report. */
class SignupAttributionCommand {

	/**
	 * Show pre-signup browsing attribution across the network.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Number of days in the registration window.
	 * ---
	 * default: 28
	 * ---
	 *
	 * [--end-days-ago=<days>]
	 * : Shift the registration window this many days into the past.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--source=<source>]
	 * : Filter by registration source.
	 *
	 * [--detail]
	 * : Also show individual registrations and their account IDs.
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
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Named options.
	 * @subcommand __default
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc_args ) {
		$ability = wp_get_ability( 'extrachill/get-signup-attribution' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill/get-signup-attribution ability not found. Is extrachill-analytics active?' );
		}

		$result = $ability->execute(
			array(
				'days'         => (int) ( $assoc_args['days'] ?? 28 ),
				'end_days_ago' => (int) ( $assoc_args['end-days-ago'] ?? 0 ),
				'source'       => $assoc_args['source'] ?? '',
				'detail'       => (bool) Utils\get_flag_value( $assoc_args, 'detail', false ),
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::print_value( $result, array( 'format' => 'json' ) );
			return;
		}

		WP_CLI::log( sprintf( 'Signup attribution (UTC): %s to %s (exclusive)', $result['window']['start_at'], $result['window']['end_exclusive'] ) );
		Utils\format_items( 'table', array( $result['totals'] ), array_map( 'strval', array_keys( $result['totals'] ) ) );
		$this->print_groups( 'Headline', $result['groups'] );
		$this->print_groups( 'Suspect (excluded from headline)', $result['suspect_groups'] );
		if ( ! empty( $result['details'] ) ) {
			WP_CLI::log( 'Registration details:' );
			foreach ( $result['details'] as &$row ) {
				$row['suspect'] = $row['suspect'] ? 'yes' : 'no';
			}
			unset( $row );
			Utils\format_items( 'table', $result['details'], array_map( 'strval', array_keys( $result['details'][0] ) ) );
		}
	}

	/**
	 * Render aggregate rows; nested counts are serialized in their cells.
	 *
	 * @param string $label Section heading.
	 * @param array  $groups Source/method summaries.
	 */
	private function print_groups( $label, array $groups ) {
		WP_CLI::log( $label . ':' );
		if ( empty( $groups ) ) {
			WP_CLI::log( '  (no registrations)' );
			return;
		}
		foreach ( $groups as &$group ) {
			foreach ( array( 'top_first_touch_surfaces', 'top_referrer_classes', 'top_signup_pages' ) as $field ) {
				$group[ $field ] = wp_json_encode( $group[ $field ] );
			}
		}
		unset( $group );
		Utils\format_items( 'table', $groups, array_map( 'strval', array_keys( $groups[0] ) ) );
	}
}

<?php
/**
 * Operator CLI adapter for the account journey ability.
 *
 * @package ExtraChill\CLI\Commands\Analytics
 */

namespace ExtraChill\CLI\Commands\Analytics;

use WP_CLI;
use WP_CLI\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AccountJourneyCommand {

	/**
	 * Trace one account's recorded lifecycle across the network.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : Account ID or login. An all-digit argument is treated as an ID.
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
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/get-account-journey' ) ) {
			WP_CLI::error( 'Account journey ability not found. Is extrachill-analytics active and up to date?' );
		}
		$selector = ctype_digit( $args[0] ) ? array( 'user_id' => (int) $args[0] ) : array( 'user_login' => $args[0] );
		$result   = wp_get_ability( 'extrachill/get-account-journey' )->execute( $selector );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::print_value( $result, array( 'format' => 'json' ) );
			return;
		}

		$signup = $result['registration'];
		$entry  = $result['pre_signup'];
		$totals = $result['totals'];
		$next   = $result['next_step'];
		WP_CLI::log( sprintf( 'Account %d — all times UTC', $result['user_id'] ) );
		WP_CLI::log( sprintf( 'First touch: %s (%s) %s; %d visit days / %d pageviews', $entry['first_touch'] ?? $entry['status'], $entry['referrer_class'] ?? 'unknown', $entry['landing'] ?? '', $entry['visits'], $entry['pageviews'] ) );
		WP_CLI::log( sprintf( 'Signup: %s — %s / %s; referrer: %s; trust: %s', $signup['date'], '' !== $signup['source'] ? $signup['source'] : 'unknown', '' !== $signup['method'] ? $signup['method'] : 'unknown', '' !== $signup['referrer'] ? $signup['referrer'] : 'unknown', $signup['trust'] ) );
		if ( $result['first_action'] ) {
			WP_CLI::log( sprintf( 'First notable action: %s (%s)', $result['first_action']['event'], $result['first_action']['date'] ) );
		}
		WP_CLI::log( sprintf( 'Last active: %s; %d sessions (%d returns), %d pageviews, %d events', $result['last_active'] ?? 'not observed', $totals['sessions'], $totals['return_sessions'], $totals['pageviews'], $totals['events'] ) );
		WP_CLI::log( sprintf( 'Next step: %s%s', $next['status'], $next['pending'] ? ' — ' . $next['pending'] : '' ) );

		$rows = array();
		foreach ( $result['timeline'] as $session ) {
			$actions = array();
			foreach ( $session['notable_events'] as $event => $count ) {
				$actions[] = $event . ' ×' . $count;
			}
			$rows[] = array(
				'date'      => $session['date'],
				'surfaces'  => implode( ', ', $session['surfaces'] ),
				'return'    => $session['return'] ? 'yes' : 'no',
				'pageviews' => $session['pageviews'],
				'actions'   => implode( ', ', $actions ),
			);
		}
		if ( $rows ) {
			Utils\format_items( 'table', $rows, array( 'date', 'surfaces', 'return', 'pageviews', 'actions' ) );
		}
	}
}

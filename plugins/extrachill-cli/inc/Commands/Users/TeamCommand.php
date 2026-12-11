<?php
/**
 * Team CLI Command
 *
 * Wraps the team-experience stats ability from extrachill-users.
 *
 * @package ExtraChill\CLI\Commands\Users
 */

namespace ExtraChill\CLI\Commands\Users;

use WP_CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Team-experience CLI command surface.
 */
class TeamCommand {

	/**
	 * Set a user's team tier across the network.
	 *
	 * ## OPTIONS
	 *
	 * <user-id>
	 * : WordPress user ID.
	 *
	 * <tier>
	 * : One of active, pending, alumni, or none.
	 *
	 * @param string[] $args User ID and tier.
	 * @when after_wp_load
	 */
	public function tier( $args ) {
		$ability = wp_has_ability( 'extrachill/manage-team-member' ) ? wp_get_ability( 'extrachill/manage-team-member' ) : null;
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill-users plugin is required (ability not found).' );
		}

		$result = $ability->execute(
			array(
				'user_id' => (int) $args[0],
				'action'  => 'tier',
				'tier'    => $args[1],
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( $result['message'] );
	}

	/**
	 * Run the daily team lifecycle sweep immediately.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show proposed changes without applying them.
	 *
	 * @param string[] $args       Positional arguments (unused).
	 * @param array    $assoc_args Command flags.
	 * @when after_wp_load
	 */
	public function sweep( $args, $assoc_args ) {
		if ( ! function_exists( 'ec_users_sweep_team_tiers' ) ) {
			WP_CLI::error( 'extrachill-users plugin is required (team sweep not found).' );
		}

		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$changes = ec_users_sweep_team_tiers( $dry_run );
		if ( ! $changes ) {
			WP_CLI::log( 'No team tier changes.' );
			return;
		}
		WP_CLI::log( $dry_run ? 'Proposed changes (dry run):' : 'Applied changes:' );
		WP_CLI\Utils\format_items( 'table', $changes, array( 'user_id', 'from', 'to' ) );
	}

	/**
	 * Show team-experience cohort stats.
	 *
	 * Thin wrapper over the extrachill/get-team-experience-stats ability:
	 * current extra_chill_team count, members added/removed in the window,
	 * and the Studio/MCP/submission event counts. All logic lives in the
	 * ability (extrachill-users#127).
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Window in days for the event counts. 0 for all time.
	 * ---
	 * default: 28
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
	 *     wp extrachill users team stats
	 *     wp extrachill users team stats --days=90
	 *     wp extrachill users team stats --format=json
	 *
	 * @when after_wp_load
	 * @subcommand stats
	 */
	public function stats( $args, $assoc_args ) {
		$ability = wp_get_ability( 'extrachill/get-team-experience-stats' );
		if ( ! $ability ) {
			WP_CLI::error( 'extrachill-users plugin is required (ability not found).' );
		}

		$days   = isset( $assoc_args['days'] ) ? (int) $assoc_args['days'] : 28;
		$result = $ability->execute( array( 'days' => $days ) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$format = $assoc_args['format'] ?? 'table';

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		$events = isset( $result['events'] ) && is_array( $result['events'] ) ? $result['events'] : array();

		$rows = array(
			array(
				'Metric' => 'Period',
				'Value'  => (string) ( $result['period'] ?? '' ),
			),
			array(
				'Metric' => 'Team members (current)',
				'Value'  => (string) ( $result['team_member_count'] ?? 0 ),
			),
			array(
				'Metric' => 'Members added (window)',
				'Value'  => (string) ( $result['team_members_added'] ?? 0 ),
			),
			array(
				'Metric' => 'Members removed (window)',
				'Value'  => (string) ( $result['team_members_removed'] ?? 0 ),
			),
		);

		foreach ( $events as $event_type => $count ) {
			$rows[] = array(
				'Metric' => (string) $event_type,
				'Value'  => (string) (int) $count,
			);
		}

		foreach ( array( 'tool_calls_success', 'tool_calls_failure', 'tool_calls_unknown' ) as $metric ) {
			$rows[] = array(
				'Metric' => 'mcp_' . $metric,
				'Value'  => (string) ( $result['mcp_usage'][ $metric ] ?? 0 ),
			);
		}
		foreach ( $result['mcp_usage']['top_abilities'] ?? array() as $ability => $count ) {
			$rows[] = array(
				'Metric' => 'mcp_ability: ' . $ability,
				'Value'  => (string) $count,
			);
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'Metric', 'Value' ) );
	}
}

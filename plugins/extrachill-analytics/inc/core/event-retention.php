<?php
/**
 * Per-event-type retention for diagnostic analytics events.
 *
 * The network events table is append-only and was never pruned, so old
 * diagnostic rows (404s, on-site searches, attack probes, redirect fires,
 * bridge impressions) piled up long after any reader looked at them. This pass
 * deletes rows of the listed diagnostic types once they are older than their
 * retention window. Every type not listed here — pageview, cta_click,
 * share_click, experiment_*, form_submit, calendar_query, outbound_click and
 * any future type — is kept indefinitely.
 *
 * Reader audit (Extra-Chill/extrachill#2271). A type with an all-time reader
 * stays out of the policy:
 * - 404_error: the 404 abilities, purge-404-events and `wp extrachill seo
 *   redirects import` all read a rolling window (default 7–30 days).
 * - search: get-search-gaps (default 28 days) and the is_bot backfill.
 * - search_attack: get-attack-summary and `wp extrachill analytics attacks`
 *   (default 28 days).
 * - redirect_fire: extrachill-seo get-redirect-conversion-stats (default 90
 *   days, no all-time mode) and experiment outcomes (capped at 90 days).
 * - bridge_impression: get-bridge-ctr (default 28 days; `days=0` means "all
 *   available history") and experiment outcomes (capped at 90 days).
 * - outbound_click is NOT pruned: `wp extrachill analytics outbound --days=0`
 *   is a documented all-time exit-click report.
 *
 * The opt-in `days=0` mode on the pruned types' diagnostic reports now covers
 * the retained window rather than the full table history.
 *
 * Deletion is bounded: ids are selected in batches through the
 * (event_type, created_at) index and deleted by primary key, with a per-run row
 * cap so a large backlog drains across several daily runs instead of one long
 * table lock. Scheduling is a Data Machine recurring system task owned by the
 * network main site; `wp extrachill-analytics prune-events` runs the same pass
 * by hand and supports `--dry-run`.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/** Retention window, in days, for diagnostic event types. */
const EXTRACHILL_ANALYTICS_DIAGNOSTIC_RETENTION_DAYS = 90;

/** Rows deleted per batch. */
const EXTRACHILL_ANALYTICS_EVENT_RETENTION_BATCH_SIZE = 1000;

/** Maximum rows deleted per run, across all types. */
const EXTRACHILL_ANALYTICS_EVENT_RETENTION_MAX_ROWS = 200000;

/** Data Machine task type and recurring schedule key. */
const EXTRACHILL_ANALYTICS_EVENT_RETENTION_TASK = 'analytics_event_retention';

/** Data Machine PluginSettings key gating the scheduled pass. */
const EXTRACHILL_ANALYTICS_EVENT_RETENTION_SETTING = 'analytics_event_retention_enabled';

/**
 * Retention policy: event type => retention days.
 *
 * Only the types listed here are ever deleted.
 *
 * @return array<string, int>
 */
function extrachill_analytics_event_retention_policy() {
	return array(
		EC_ANALYTICS_EVENT_404_ERROR         => EXTRACHILL_ANALYTICS_DIAGNOSTIC_RETENTION_DAYS,
		EC_ANALYTICS_EVENT_SEARCH            => EXTRACHILL_ANALYTICS_DIAGNOSTIC_RETENTION_DAYS,
		EC_ANALYTICS_EVENT_SEARCH_ATTACK     => EXTRACHILL_ANALYTICS_DIAGNOSTIC_RETENTION_DAYS,
		EC_ANALYTICS_EVENT_REDIRECT_FIRE     => EXTRACHILL_ANALYTICS_DIAGNOSTIC_RETENTION_DAYS,
		EC_ANALYTICS_EVENT_BRIDGE_IMPRESSION => EXTRACHILL_ANALYTICS_DIAGNOSTIC_RETENTION_DAYS,
	);
}

/**
 * Run the retention pass.
 *
 * @param array $args {
 *     Optional arguments.
 *
 *     @type bool $dry_run    Count eligible rows without deleting. Default false.
 *     @type int  $batch_size Rows deleted per batch. Default 1000.
 *     @type int  $max_rows   Maximum rows deleted this run. Default 200000.
 *     @type int  $now        Reference UTC timestamp. Default time().
 * }
 * @return array{dry_run:bool,batch_size:int,max_rows:int,types:array<string,array>,deleted_total:int,capped:bool}
 * @throws RuntimeException When a database query fails.
 */
function extrachill_analytics_run_event_retention( $args = array() ) {
	global $wpdb;

	$dry_run    = ! empty( $args['dry_run'] );
	$batch_size = max( 1, (int) ( $args['batch_size'] ?? EXTRACHILL_ANALYTICS_EVENT_RETENTION_BATCH_SIZE ) );
	$max_rows   = max( 0, (int) ( $args['max_rows'] ?? EXTRACHILL_ANALYTICS_EVENT_RETENTION_MAX_ROWS ) );
	$now        = isset( $args['now'] ) ? (int) $args['now'] : time();
	$table      = extrachill_analytics_events_table();
	$remaining  = $max_rows;
	$types      = array();
	$total      = 0;
	$capped     = false;

	foreach ( extrachill_analytics_event_retention_policy() as $event_type => $days ) {
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - ( (int) $days * DAY_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Code-defined table name; values are prepared. Retention must read and delete live rows.
		$eligible = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_type = %s AND created_at < %s",
				$event_type,
				$cutoff
			)
		);
		extrachill_analytics_event_retention_check_query();

		$deleted = 0;
		while ( ! $dry_run && $deleted < $eligible && $remaining > 0 ) {
			$ids = array_map(
				'absint',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT id FROM {$table} WHERE event_type = %s AND created_at < %s ORDER BY created_at ASC LIMIT %d",
						$event_type,
						$cutoff,
						min( $batch_size, $remaining )
					)
				)
			);
			extrachill_analytics_event_retention_check_query();
			if ( empty( $ids ) ) {
				break;
			}

			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$removed      = $wpdb->query(
				$wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholder list is built from the id count.
			);
			extrachill_analytics_event_retention_check_query();

			$removed    = max( 0, (int) $removed );
			$deleted   += $removed;
			$remaining -= $removed;
			if ( 0 === $removed ) {
				break;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $dry_run && $deleted < $eligible && $remaining <= 0 ) {
			$capped = true;
		}

		$types[ $event_type ] = array(
			'retention_days' => (int) $days,
			'cutoff'         => $cutoff,
			'eligible'       => $eligible,
			'deleted'        => $deleted,
		);
		$total               += $deleted;
	}

	return array(
		'dry_run'       => $dry_run,
		'batch_size'    => $batch_size,
		'max_rows'      => $max_rows,
		'types'         => $types,
		'deleted_total' => $total,
		'capped'        => $capped,
	);
}

/**
 * Stop the pass when the previous query failed.
 *
 * @throws RuntimeException When wpdb recorded an error.
 */
function extrachill_analytics_event_retention_check_query() {
	global $wpdb;
	if ( '' !== (string) $wpdb->last_error ) {
		throw new RuntimeException( 'Analytics event retention query failed: ' . esc_html( $wpdb->last_error ) );
	}
}

/**
 * Recurring-schedule definition for the retention pass.
 *
 * `network_only` makes Data Machine schedule the daily tick on the network
 * main site (blog 1) only; the events table is network-wide.
 *
 * @return array<string, mixed>
 */
function extrachill_analytics_event_retention_schedule_definition() {
	return array(
		'task_type'       => EXTRACHILL_ANALYTICS_EVENT_RETENTION_TASK,
		'interval'        => 'daily',
		'enabled_setting' => EXTRACHILL_ANALYTICS_EVENT_RETENTION_SETTING,
		'default_enabled' => true,
		'label'           => 'Daily retention for diagnostic analytics events',
		'task_params'     => array( 'source' => 'recurring_schedule' ),
		'network_only'    => true,
	);
}

/**
 * Register the retention pass as a Data Machine system task.
 *
 * Deferred to `plugins_loaded` priority 25 (after Data Machine boots) and
 * guarded on the SystemTask base class, like the fatal-rate alarm.
 */
function extrachill_analytics_register_event_retention_task() {
	if ( ! class_exists( '\\DataMachine\\Engine\\AI\\System\\Tasks\\SystemTask' ) ) {
		return;
	}

	require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/class-event-retention-task.php';

	add_filter(
		'datamachine_tasks',
		function ( array $tasks ): array {
			$tasks[ EXTRACHILL_ANALYTICS_EVENT_RETENTION_TASK ] = \ExtraChill\Analytics\EventRetentionTask::class;
			return $tasks;
		}
	);

	add_filter(
		'datamachine_recurring_schedules',
		function ( array $schedules ): array {
			$schedules[ EXTRACHILL_ANALYTICS_EVENT_RETENTION_TASK ] = extrachill_analytics_event_retention_schedule_definition();
			return $schedules;
		}
	);
}
add_action( 'plugins_loaded', 'extrachill_analytics_register_event_retention_task', 25 );

if ( defined( 'WP_CLI' ) && WP_CLI ) {

	/**
	 * Delete diagnostic analytics events older than their retention window.
	 *
	 * Deletes 404_error, search, search_attack, redirect_fire and
	 * bridge_impression rows older than 90 days. Every other event type is kept.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report eligible row counts per type without deleting.
	 *
	 * [--batch-size=<n>]
	 * : Rows deleted per batch.
	 * ---
	 * default: 1000
	 * ---
	 *
	 * [--max-rows=<n>]
	 * : Maximum rows deleted this run, across all types.
	 * ---
	 * default: 200000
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
	 *     wp extrachill-analytics prune-events --dry-run
	 *     wp extrachill-analytics prune-events --max-rows=500000
	 *
	 * @param array $pos_args   Positional args (unused).
	 * @param array $assoc_args Flags.
	 * @return void
	 */
	function extrachill_analytics_cli_prune_events( $pos_args, $assoc_args ) {
		unset( $pos_args );

		try {
			$result = extrachill_analytics_run_event_retention(
				array(
					'dry_run'    => isset( $assoc_args['dry-run'] ),
					'batch_size' => (int) ( $assoc_args['batch-size'] ?? EXTRACHILL_ANALYTICS_EVENT_RETENTION_BATCH_SIZE ),
					'max_rows'   => (int) ( $assoc_args['max-rows'] ?? EXTRACHILL_ANALYTICS_EVENT_RETENTION_MAX_ROWS ),
				)
			);
		} catch ( RuntimeException $error ) {
			WP_CLI::error( $error->getMessage() );
			return;
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $result ) );
			return;
		}

		$rows = array();
		foreach ( $result['types'] as $event_type => $row ) {
			$rows[] = array_merge( array( 'event_type' => $event_type ), $row );
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'event_type', 'retention_days', 'cutoff', 'eligible', 'deleted' ) );

		if ( $result['dry_run'] ) {
			WP_CLI::success( 'Dry run: nothing deleted.' );
		} elseif ( $result['capped'] ) {
			WP_CLI::success( sprintf( 'Deleted %d rows; per-run cap reached, the next run continues.', $result['deleted_total'] ) );
		} else {
			WP_CLI::success( sprintf( 'Deleted %d rows.', $result['deleted_total'] ) );
		}
	}

	WP_CLI::add_command( 'extrachill-analytics prune-events', 'extrachill_analytics_cli_prune_events' );
}

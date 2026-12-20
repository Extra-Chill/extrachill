<?php
/**
 * Pulse chart configuration, snapshot runner, and entry points.
 *
 * @package ExtraChillNewsWire
 */

namespace ExtraChill\NewsWire\Pulse;

use RuntimeException;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interface-chart-source.php';
require_once __DIR__ . '/class-apple-music-source.php';
require_once __DIR__ . '/class-chart-storage.php';

const WIRE_BLOG_ID = 11;
const CRON_HOOK    = 'ec_pulse_daily_snapshot';

function is_wire_site(): bool {
	return WIRE_BLOG_ID === get_current_blog_id();
}

/** @return array Configured chart definitions, including any invalid entries for reporting. */
function configured_charts(): array {
	if ( ! is_wire_site() ) {
		throw new RuntimeException( 'Pulse configuration is only available on the Wire site.' );
	}

	$charts = get_option( 'ec_pulse_charts', null );
	if ( null !== $charts ) {
		if ( ! is_array( $charts ) || ! array_is_list( $charts ) ) {
			throw new RuntimeException( 'The ec_pulse_charts option must be a list of chart definitions.' );
		}
		return $charts;
	}

	$defaults = array();
	foreach ( array( 'us', 'gb', 'ca', 'au', 'de' ) as $country ) {
		foreach ( array( 'songs', 'albums' ) as $type ) {
			$defaults[] = array(
				'source'  => 'apple-music',
				'chart'   => "most-played-{$country}-{$type}",
				'country' => $country,
				'type'    => $type,
				'limit'   => 100,
			);
		}
	}
	return $defaults;
}

/** Run all charts and retention, isolating a failed fetch or write to its chart. */
function snapshot_charts( array $input = array() ): array|WP_Error {
	if ( ! is_wire_site() ) {
		return new WP_Error( 'pulse_wrong_site', 'Pulse snapshots must run on the Wire site.' );
	}

	$dry_run = ! empty( $input['dry_run'] );
	$today   = current_datetime();
	$date    = $today->format( 'Y-m-d' );
	$storage = new ChartStorage();
	$sources = array( 'apple-music' => new AppleMusicSource() );
	try {
		$charts = configured_charts();
		if ( ! $dry_run ) {
			$storage->ensure_schema();
		}
	} catch ( RuntimeException $error ) {
		return new WP_Error( 'pulse_setup_failed', $error->getMessage() );
	}

	$report = array(
		'snapshot_date'   => $date,
		'dry_run'         => $dry_run,
		'charts'          => array(),
		'pruned'          => 0,
		'retention_error' => null,
	);
	$seen   = array();
	foreach ( $charts as $index => $chart ) {
		$source   = is_array( $chart ) ? ( $chart['source'] ?? null ) : null;
		$chart_id = is_array( $chart ) ? ( $chart['chart'] ?? null ) : null;
		$result   = array(
			'index'   => $index,
			'source'  => is_string( $source ) ? $source : null,
			'chart'   => is_string( $chart_id ) ? $chart_id : null,
			'fetched' => 0,
			'upserts' => 0,
			'error'   => null,
		);

		try {
			if ( ! is_string( $source ) || ! isset( $sources[ $source ] ) || ! is_string( $chart_id ) || ! preg_match( '/^[a-z0-9-]{1,96}$/D', $chart_id ) ) {
				throw new RuntimeException( 'Invalid Pulse source or chart identifier.' );
			}
			if ( isset( $seen[ $source ][ $chart_id ] ) ) {
				throw new RuntimeException( 'Duplicate Pulse chart identifier for this source.' );
			}
			$seen[ $source ][ $chart_id ] = true;
			$rows                         = $sources[ $source ]->fetch( $chart );
			$result['fetched']            = count( $rows );
			if ( ! $dry_run ) {
				$result['upserts'] = $storage->upsert( $source, $chart_id, $date, $rows );
			}
		} catch ( RuntimeException $error ) {
			$result['error'] = $error->getMessage();
		}
		$report['charts'][] = $result;
	}

	if ( ! $dry_run ) {
		try {
			$report['pruned'] = $storage->prune( $today->modify( '-400 days' )->format( 'Y-m-d' ) );
		} catch ( RuntimeException $error ) {
			$report['retention_error'] = $error->getMessage();
		}
	}

	return $report;
}

/** Read-only ability callback; does not fetch feeds or initialize storage. */
function list_sources(): array|WP_Error {
	try {
		return array( 'charts' => configured_charts() );
	} catch ( RuntimeException $error ) {
		return new WP_Error( 'pulse_configuration_error', $error->getMessage() );
	}
}

function can_operate_pulse(): bool {
	return is_wire_site() && ( current_user_can( 'manage_options' ) || ( defined( 'WP_CLI' ) && WP_CLI ) );
}

function register_abilities(): void {
	if ( ! is_wire_site() ) {
		return;
	}

	wp_register_ability(
		'extrachill/pulse-snapshot-charts',
		array(
			'label'               => __( 'Snapshot Pulse Charts', 'extrachill' ),
			'description'         => __( 'Fetch and store today’s public chart entries and prune expired snapshots.', 'extrachill' ),
			'category'            => 'extrachill-news-wire',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array( 'dry_run' => array( 'type' => 'boolean' ) ),
				'additionalProperties' => false,
				'default'              => array( 'dry_run' => false ),
			),
			'execute_callback'    => __NAMESPACE__ . '\\snapshot_charts',
			'permission_callback' => __NAMESPACE__ . '\\can_operate_pulse',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);

	wp_register_ability(
		'extrachill/pulse-list-sources',
		array(
			'label'               => __( 'List Pulse Chart Sources', 'extrachill' ),
			'description'         => __( 'Read the configured Pulse charts without fetching them.', 'extrachill' ),
			'category'            => 'extrachill-news-wire',
			'execute_callback'    => __NAMESPACE__ . '\\list_sources',
			'permission_callback' => __NAMESPACE__ . '\\can_operate_pulse',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_abilities' );

function schedule_snapshot(): void {
	if ( is_wire_site() && ! wp_next_scheduled( CRON_HOOK ) ) {
		wp_schedule_event( time(), 'daily', CRON_HOOK );
	}
}
add_action( 'init', __NAMESPACE__ . '\\schedule_snapshot' );

function unschedule_snapshot( bool $network_deactivating ): void {
	$switched = $network_deactivating && is_multisite() && ! is_wire_site();
	if ( $switched ) {
		switch_to_blog( WIRE_BLOG_ID );
	}
	try {
		if ( is_wire_site() ) {
			wp_clear_scheduled_hook( CRON_HOOK );
		}
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

function run_scheduled_snapshot(): void {
	if ( ! is_wire_site() ) {
		return;
	}

	$report = snapshot_charts();
	if ( is_wp_error( $report ) ) {
		report_scheduled_error( $report->get_error_message() );
		return;
	}
	foreach ( $report['charts'] as $chart ) {
		if ( null !== $chart['error'] ) {
			report_scheduled_error( sprintf( 'Chart #%d (%s/%s): %s', $chart['index'] + 1, $chart['source'], $chart['chart'], $chart['error'] ) );
		}
	}
	if ( null !== $report['retention_error'] ) {
		report_scheduled_error( $report['retention_error'] );
	}
}
add_action( CRON_HOOK, __NAMESPACE__ . '\\run_scheduled_snapshot' );

function report_scheduled_error( string $message ): void {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron has no caller to receive errors.
	error_log( '[Pulse] ' . str_replace( array( "\r", "\n" ), ' ', $message ) );
}

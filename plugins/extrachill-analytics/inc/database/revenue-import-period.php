<?php
/**
 * Revenue import periods.
 *
 * The advisory lock that serializes ingestion of one period, and the resolver
 * that turns an operator-supplied period token into a label and date range.
 * Revenue rows live in the Data Machine Business ledger (see revenue-ledger.php).
 *
 * @package ExtraChill\Analytics
 * @since 0.16.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Acquire a named advisory lock to serialize ingestion for one period.
 *
 * @param string $name    Lock name.
 * @param int    $timeout Seconds to wait (0 = non-blocking).
 * @return bool True if the lock was acquired.
 */
function extrachill_analytics_revenue_lock_acquire( $name, $timeout = 10 ) {
	global $wpdb;
	$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	return '1' === (string) $result;
}

/**
 * Release a previously acquired advisory lock.
 *
 * @param string $name Lock name.
 * @return bool True if released.
 */
function extrachill_analytics_revenue_lock_release( $name ) {
	global $wpdb;
	$result = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	return '1' === (string) $result;
}

/**
 * Resolve an operator-supplied period token into a canonical label + date range.
 *
 * The flat Mediavine pages export has NO date column, so the operator passes the
 * period at import time. Accepts:
 *   - "YYYY-MM"            -> label "YYYY-MM", range = that whole month.
 *   - "YYYY"              -> label "YYYY",    range = that whole year.
 *   - "" (empty)           -> label "all-time", null range (the time-blind flat
 *                             lifetime file — a cumulative total, not a period).
 * Explicit --start/--end always override the derived range; if a label was also
 * given it is kept, else a "start..end" label is synthesized.
 *
 * @param string $period Period token (YYYY-MM, YYYY, or '').
 * @param string $start  Explicit start (Y-m-d) override, or ''.
 * @param string $end    Explicit end (Y-m-d) override, or ''.
 * @return array{label:string,start:string,end:string} Resolved label + range ('' range = none).
 */
function extrachill_analytics_revenue_resolve_period( $period = '', $start = '', $end = '' ) {
	$period = trim( (string) $period );
	$start  = trim( (string) $start );
	$end    = trim( (string) $end );

	$label         = 'all-time';
	$derived_start = '';
	$derived_end   = '';

	if ( preg_match( '/^(\d{4})-(\d{2})$/', $period, $m ) ) {
		$label         = $period;
		$derived_start = sprintf( '%04d-%02d-01', (int) $m[1], (int) $m[2] );
		$month_start   = strtotime( $derived_start );
		$derived_end   = false === $month_start ? '' : gmdate( 'Y-m-t', $month_start );
	} elseif ( preg_match( '/^(\d{4})$/', $period, $m ) ) {
		$label         = $period;
		$derived_start = $m[1] . '-01-01';
		$derived_end   = $m[1] . '-12-31';
	} elseif ( '' !== $period ) {
		// A free-form label (e.g. "2022-peak"); keep it, range comes from start/end.
		$label = sanitize_text_field( $period );
	}

	// Explicit start/end override the derived range.
	$resolved_start = '' !== $start ? $start : $derived_start;
	$resolved_end   = '' !== $end ? $end : $derived_end;

	// If only explicit dates were given (no period token), synthesize a label.
	if ( 'all-time' === $label && ( '' !== $resolved_start || '' !== $resolved_end ) ) {
		$label = trim( $resolved_start . '..' . $resolved_end, '.' );
	}

	return array(
		'label' => $label,
		'start' => $resolved_start,
		'end'   => $resolved_end,
	);
}

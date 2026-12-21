<?php
/**
 * Deploy-gate PHP fatal scan (extrachill#2715). Run through
 * `wp eval-file <this file> reset|scan` by the gate recipe, never deployed.
 *
 * - reset: truncate wp-content/debug.log when the gate's probe phase starts
 *   (after activation, which its own steps already judge).
 * - scan:  fail when debug.log holds any PHP fatal, parse or recoverable
 *   fatal error raised since the reset -- the seed, every probe, and every
 *   request those pages made.
 *
 * Runs under WP-CLI rather than wordpress.run-php: a run-php request looks
 * like an anonymous GET of the primary homepage, which extrachill-cache can
 * answer from its page cache after the probes warmed it, silently skipping
 * this code (see run.mjs cachePurgeStep).
 *
 * The failure message starts with "extrachill-network: " so the gate summary
 * surfaces it as site-level failure detail; quotes and backslashes in the
 * quoted log line are replaced because that summary's grep stops at them.
 *
 * @package ExtraChillNetwork
 */

$ec_gate_log  = WP_CONTENT_DIR . '/debug.log';
$ec_gate_mode = isset( $args[0] ) ? (string) $args[0] : 'scan';

if ( 'reset' === $ec_gate_mode ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- sandbox log file.
	if ( false === file_put_contents( $ec_gate_log, '' ) ) {
		WP_CLI::error( 'extrachill-network: could not reset the gate PHP error log at ' . $ec_gate_log );
	}
	WP_CLI::success( 'Gate PHP error log reset: ' . $ec_gate_log );
	return;
}

if ( 'scan' !== $ec_gate_mode ) {
	WP_CLI::error( 'Unknown gate PHP error log mode: ' . $ec_gate_mode );
}

if ( ! file_exists( $ec_gate_log ) ) {
	WP_CLI::error( 'extrachill-network: the gate PHP error log is missing at ' . $ec_gate_log . '; the reset step did not run, so fatals cannot be ruled out.' );
}

$ec_gate_handle = fopen( $ec_gate_log, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- sandbox log file.
if ( false === $ec_gate_handle ) {
	WP_CLI::error( 'extrachill-network: could not read the gate PHP error log at ' . $ec_gate_log );
}
$ec_gate_lines  = 0;
$ec_gate_fatals = array();
// phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- line reader.
while ( false !== ( $ec_gate_line = fgets( $ec_gate_handle ) ) ) {
	++$ec_gate_lines;
	if ( preg_match( '/PHP (?:Fatal|Parse|Recoverable fatal) error/i', $ec_gate_line ) ) {
		$ec_gate_fatals[] = trim( $ec_gate_line );
	}
}
fclose( $ec_gate_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- sandbox log file.

if ( ! empty( $ec_gate_fatals ) ) {
	$ec_gate_unique = array_values( array_unique( $ec_gate_fatals ) );
	foreach ( $ec_gate_unique as $ec_gate_fatal ) {
		WP_CLI::warning( $ec_gate_fatal );
	}
	WP_CLI::error(
		sprintf(
			'extrachill-network: %d PHP fatal error(s) in the sandbox debug.log during the gate. First: %s',
			count( $ec_gate_fatals ),
			substr( str_replace( array( '"', '\\' ), array( "'", '/' ), $ec_gate_unique[0] ), 0, 240 )
		)
	);
}

WP_CLI::success( sprintf( 'No PHP fatal errors in the gate PHP error log (%d lines scanned).', $ec_gate_lines ) );

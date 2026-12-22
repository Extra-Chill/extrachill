<?php
/**
 * PHP error log for deploy-gate (extrachill#2715) and journey boots
 * (extrachill#2916). Mounted as a mu-plugin; never deployed.
 *
 * WordPress Playground turns PHP error logging off unless WP_DEBUG_LOG is
 * set, so a fatal on a request no probe asserts on (an XHR, a REST call, a
 * fatal after the page started streaming) leaves no trace. Log every
 * request's PHP errors to wp-content/debug.log so the gate's final step
 * (php-error-scan.php) fails on any PHP fatal raised while the gate ran, and
 * each journey can export them as evidence (php-error-export.php).
 *
 * Playground's own mu-plugin loader runs at muplugins_loaded priority 0 and
 * turns logging back off, so the settings are re-applied right after it,
 * before any regular plugin loads.
 *
 * @package ExtraChillNetwork
 */

if ( ! function_exists( 'ec_rig_gate_enable_php_error_log' ) ) {
	/** Send PHP errors to the sandbox's debug.log. */
	function ec_rig_gate_enable_php_error_log() {
		// phpcs:disable WordPress.PHP.IniSet.log_errors_Disallowed,WordPress.PHP.IniSet.Risky -- disposable gate sandbox only.
		ini_set( 'log_errors', '1' );
		ini_set( 'error_log', WP_CONTENT_DIR . '/debug.log' );
		// phpcs:enable
	}
}

ec_rig_gate_enable_php_error_log();
add_action( 'muplugins_loaded', 'ec_rig_gate_enable_php_error_log', 1 );

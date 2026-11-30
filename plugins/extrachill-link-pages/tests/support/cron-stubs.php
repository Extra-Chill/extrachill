<?php
/**
 * Minimal wp-cron stubs backed by $GLOBALS['ec_test']['cron'].
 *
 * @package ExtraChillLinkPages
 */

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) {
		return $GLOBALS['ec_test']['cron'][ $hook . wp_json_encode( $args ) ] ?? false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = array() ) {
		$GLOBALS['ec_test']['cron'][ $hook . wp_json_encode( $args ) ] = $timestamp;
		$GLOBALS['ec_test']['cron_log'][]                              = array( $hook, $recurrence, $args );
		return true;
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		return wp_schedule_event( $timestamp, 'once', $hook, $args );
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		unset( $GLOBALS['ec_test']['cron'][ $hook . wp_json_encode( $args ) ] );
		return 1;
	}
}

<?php
/**
 * Run the Events site's queued owner projection drain (extrachill#3219).
 *
 * Production's WP-Cron builds queued projections, such as the shows on an
 * artist profile, within minutes. The rig has no cron, so every request here
 * runs the drain event, once it is due, before it ends. Nothing is left queued
 * when the browser moves on. A request to another site hands the event to
 * Events through the loopback bridge and waits, because only a real Events
 * request loads the plugin that builds the projections.
 */
defined( 'ABSPATH' ) || exit;

function ec_rig_owner_projections_active(): bool {
	return get_site_option( 'ticket_web_fixture' ) || get_site_option( 'artist_show_fixture' );
}

/** Do what wp-cron.php does with the event: clear it, then fire its hook with no signed-in user. */
function ec_rig_fire_owner_projection_drain( int $timestamp ): void {
	// False means another request already took the event.
	if ( ! wp_unschedule_event( $timestamp, EC_OWNER_PROJECTION_DRAIN_HOOK ) ) {
		return;
	}
	$user = get_current_user_id();
	wp_set_current_user( 0 );
	try {
		do_action( EC_OWNER_PROJECTION_DRAIN_HOOK );
	} finally {
		wp_set_current_user( $user );
	}
}

// Priority 0: before WordPress flushes the response at 1, and after every
// change and fixture callback of the request itself.
add_action( 'shutdown', static function () {
	if ( ! ec_rig_owner_projections_active() || ! defined( 'EC_OWNER_PROJECTION_DRAIN_HOOK' ) ) {
		return;
	}
	$events    = (int) ec_get_blog_id( 'events' );
	$on_events = get_current_blog_id() === $events;
	// A nested request to another site leaves the event to the request waiting on it.
	if ( ! $on_events && defined( 'EC_RIG_LOOPBACK_DEPTH' ) ) {
		return;
	}

	// Another request may have queued or run the event since this one read the cron option.
	wp_cache_flush_runtime();
	switch_to_blog( $events );
	$timestamp = wp_next_scheduled( EC_OWNER_PROJECTION_DRAIN_HOOK );
	restore_current_blog();
	if ( false === $timestamp || $timestamp > time() ) {
		return;
	}

	if ( $on_events ) {
		ec_rig_fire_owner_projection_drain( $timestamp );
		return;
	}
	$response = wp_remote_get( 'http://127.0.0.1/wp-json/ec-rig/v1/owner-projections', array( 'headers' => array( 'Host' => get_site( $events )->domain ) ) );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		trigger_error( 'The rig could not run the Events owner projection drain.', E_USER_WARNING );
	}
}, 0 );

// The Events request that other sites wait on. Its own shutdown runs the drain.
add_action( 'rest_api_init', static function () {
	if ( ec_rig_owner_projections_active() ) {
		register_rest_route( 'ec-rig/v1', '/owner-projections', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => '__return_true' ) );
	}
} );

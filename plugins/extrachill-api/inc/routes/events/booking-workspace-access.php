<?php
/**
 * Whether the current user can open the Events booking workspace.
 *
 * GET /extrachill/v1/events/booking-workspace-access
 *
 * extrachill-booking owns the rule (inc/Core/booking-console.php). Its navigation
 * calls this route from other sites, because only Events holds the data.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_booking_workspace_access_route' );

/** Register the access check on Events, where Booking can answer it. */
function extrachill_api_register_booking_workspace_access_route() {
	if ( ! function_exists( 'ec_events_user_has_managed_identity' ) || get_current_blog_id() !== (int) ec_get_blog_id( 'events' ) ) {
		return;
	}

	register_rest_route(
		'extrachill/v1',
		'/events/booking-workspace-access',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'is_user_logged_in',
			'callback'            => 'extrachill_api_handle_booking_workspace_access',
		)
	);
}

/**
 * Answer for the signed-in user only.
 *
 * @return array{allowed:bool}
 */
function extrachill_api_handle_booking_workspace_access() {
	return array( 'allowed' => ec_events_user_has_managed_identity( get_current_user_id() ) );
}

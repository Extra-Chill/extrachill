<?php
/**
 * Public transport adapter for the signed SES notifications ability.
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_ses_notifications_route' );

/** Register the webhook; authentication requires the raw SNS envelope. */
function extrachill_api_register_ses_notifications_route(): void {
	register_rest_route(
		'extrachill/v1',
		'/analytics/ses-notifications',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_handle_ses_notification',
			'permission_callback' => '__return_true',
		)
	);
}

/** Pass the body unchanged so SNS signature verification can use it. */
function extrachill_api_handle_ses_notification( WP_REST_Request $request ): array|WP_Error {
	$ability = wp_get_ability( 'extrachill/ingest-ses-notification' );
	if ( ! $ability ) {
		return new WP_Error( 'ses_notification_unavailable', __( 'SES notification handler unavailable.', 'extrachill-api' ), array( 'status' => 503 ) );
	}
	return $ability->execute( array( 'body' => $request->get_body() ) );
}

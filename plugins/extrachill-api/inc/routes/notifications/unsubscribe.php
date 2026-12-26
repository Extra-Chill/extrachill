<?php
/**
 * One-click unsubscribe link in unread-notification digest emails.
 *
 * GET /extrachill/v1/notifications/unsubscribe
 *
 * The signed token in the link authorizes the opt-out, so the route is public.
 * extrachill-users owns the links, verification, opt-out and confirmation page
 * (inc/notifications/unsubscribe.php). It runs on every site, and so does this
 * route.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_notification_unsubscribe_route' );

/** Register the public, token-authorized unsubscribe link. */
function extrachill_api_register_notification_unsubscribe_route() {
	register_rest_route(
		'extrachill/v1',
		'/notifications/unsubscribe',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'ec_notifications_handle_unsubscribe',
			'permission_callback' => '__return_true',
			'args'                => array(
				'token' => array(
					'type' => 'string',
				),
				// `uid`, `ts` and `sig` authorize links issued before signed tokens.
				'uid'   => array(
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'ts'    => array(
					'required'          => false,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'sig'   => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);
}

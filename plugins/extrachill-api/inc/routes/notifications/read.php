<?php
/**
 * Notification links that mark one or all notifications read, then redirect.
 *
 * GET /extrachill/v1/notifications/read
 * GET /extrachill/v1/notifications/read-all
 *
 * The signed token in the link authorizes the write, so both routes are public.
 * extrachill-users owns the links, verification, write and redirect
 * (inc/notifications/read-redirect.php). It runs on every site, and so do these
 * routes: links are minted on whichever site renders them.
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_notification_read_routes' );

/** Register the click-to-read and mark-all-read links. */
function extrachill_api_register_notification_read_routes() {
	// `id`, `uid` and `sig` authorize links issued before signed tokens.
	register_rest_route(
		'extrachill/v1',
		'/notifications/read',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'ec_notifications_handle_read_redirect',
			'permission_callback' => '__return_true',
			'args'                => array(
				'token' => array( 'type' => 'string' ),
				'id'    => array(
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'uid'   => array(
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'sig'   => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'to'    => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'esc_url_raw',
				),
			),
		)
	);

	register_rest_route(
		'extrachill/v1',
		'/notifications/read-all',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'ec_notifications_handle_read_all',
			'permission_callback' => '__return_true',
			'args'                => array(
				'token' => array( 'type' => 'string' ),
				'uid'   => array(
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'sig'   => array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'to'    => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => 'esc_url_raw',
				),
			),
		)
	);
}

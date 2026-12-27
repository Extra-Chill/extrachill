<?php
/**
 * GET /extrachill/v1/studio/my-articles
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_studio_my_articles_route' );

/** Register the article inventory proxy when Studio is loaded. */
function extrachill_api_register_studio_my_articles_route() {
	if ( ! function_exists( 'ec_studio_list_my_articles' ) ) {
		return;
	}

	register_rest_route(
		'extrachill/v1',
		'/studio/my-articles',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ec_studio_my_articles_permission_check',
			'callback'            => 'ec_studio_list_my_articles',
			'args'                => array(
				'page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
			),
		)
	);
}

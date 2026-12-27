<?php
/**
 * GET /extrachill/v1/blog/studio-my-articles
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_blog_studio_my_articles_route' );

/** Register the inventory read where Blog is loaded. */
function extrachill_api_register_blog_studio_my_articles_route() {
	if ( ! function_exists( 'ec_blog_read_studio_my_articles' ) ) {
		return;
	}

	register_rest_route(
		'extrachill/v1',
		'/blog/studio-my-articles',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ec_blog_can_read_studio_my_articles',
			'callback'            => 'ec_blog_read_studio_my_articles',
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

<?php
/**
 * Pending team article for Studio's editorial review tab.
 *
 * GET /extrachill/v1/blog/studio-review/{id}
 *
 * extrachill-blog owns the permission check and the rendering
 * (inc/core/studio-review-rest.php).
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_blog_studio_review_route' );

/** Register the review article where Blog, which runs only on the main site, is loaded. */
function extrachill_api_register_blog_studio_review_route() {
	if ( ! function_exists( 'ec_blog_read_studio_review' ) ) {
		return;
	}

	register_rest_route(
		'extrachill/v1',
		'/blog/studio-review/(?P<id>[1-9][0-9]*)',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => 'ec_blog_can_read_studio_review',
			'callback'            => 'ec_blog_read_studio_review',
		)
	);
}

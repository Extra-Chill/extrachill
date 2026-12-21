<?php
/**
 * Main-site rendering endpoint for Studio's editorial review tab.
 *
 * @package ExtraChillBlog
 */

defined( 'ABSPATH' ) || exit;

/** Register the article projection on the owner runtime. */
function ec_blog_register_studio_review_route(): void {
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
add_action( 'rest_api_init', 'ec_blog_register_studio_review_route' );

/** Require main-side editorial access even when called directly. */
function ec_blog_can_read_studio_review(): bool {
	return (int) get_current_blog_id() === (int) ec_get_blog_id( 'main' )
		&& function_exists( 'ec_can_review_submissions' ) && ec_can_review_submissions();
}

/**
 * Render a pending team article with main's content filters and loop context.
 *
 * @param WP_REST_Request $request REST request.
 * @return array|WP_Error Article fields or a not-found error.
 */
function ec_blog_read_studio_review( WP_REST_Request $request ) {
	$id   = (int) $request['id'];
	$post = $id > 0 ? get_post( $id ) : null;
	if ( ! $post instanceof WP_Post || 'pending' !== $post->post_status || 'post' !== $post->post_type
		|| ! array_intersect( ec_blog_review_author_roles(), get_userdata( (int) $post->post_author )->roles ?? array() ) ) {
		return new WP_Error( 'submission_not_found', __( 'Submission not found in the pending queue.', 'extrachill-blog' ), array( 'status' => 404 ) );
	}

	$previous_post = $GLOBALS['post'] ?? null;
	try {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Content filters need the article as loop context.
		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		$content    = wp_kses_post( apply_filters( 'the_content', $post->post_content ) );
		$categories = wp_get_post_categories( $id, array( 'fields' => 'names' ) );
		$tags       = wp_get_post_tags( $id, array( 'fields' => 'names' ) );
		return array(
			'content'        => $content,
			'featured_image' => (string) get_the_post_thumbnail_url( $id, 'large' ),
			'categories'     => is_wp_error( $categories ) ? array() : $categories,
			'tags'           => is_wp_error( $tags ) ? array() : $tags,
		);
	} finally {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the caller's article context.
		$GLOBALS['post'] = $previous_post;
		if ( $previous_post instanceof WP_Post ) {
			setup_postdata( $previous_post );
		}
	}
}

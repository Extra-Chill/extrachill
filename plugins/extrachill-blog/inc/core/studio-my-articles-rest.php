<?php
/**
 * Main-site article inventory for Studio. Routes are registered by extrachill-api.
 *
 * @package ExtraChillBlog
 */

defined( 'ABSPATH' ) || exit;

/** Allow the same audience as the Studio homepage, on the main site only. */
function ec_blog_can_read_studio_my_articles(): bool {
	$studio_id = (int) ec_get_blog_id( 'studio' );
	if ( ! is_user_logged_in() || (int) get_current_blog_id() !== (int) ec_get_blog_id( 'main' ) ) {
		return false;
	}

	return ec_can_review_submissions() || (
		get_site( $studio_id ) && ec_with_blog(
			$studio_id,
			static function (): bool {
				return current_user_can( 'manage_options' )
					|| current_user_can( 'access_studio' ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Studio access granted by extrachill-users.
					|| ec_users_can_review_team_claims();
			}
		)
	);
}

/**
 * Return one page of the current user's primary-author posts. Core's posts
 * collection cannot serve this mixed-status inventory to Studio users without
 * main-site editorial capabilities and does not expose the all-time counter.
 *
 * @param WP_REST_Request $request REST request.
 * @return array Article summaries and whether another page is available.
 */
function ec_blog_read_studio_my_articles( WP_REST_Request $request ): array {
	$user_id  = get_current_user_id();
	$page     = max( 1, (int) $request['page'] );
	$statuses = array(
		'draft'   => __( 'Draft', 'extrachill-blog' ),
		'pending' => __( 'In review', 'extrachill-blog' ),
		'future'  => __( 'Scheduled', 'extrachill-blog' ),
		'publish' => __( 'Published', 'extrachill-blog' ),
	);

	$query = new WP_Query(
		array(
			'post_type'              => 'post',
			'post_status'            => array_keys( $statuses ),
			'author__in'             => array( $user_id ),
			'posts_per_page'         => 20,
			'paged'                  => $page,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => false,
		)
	);

	$articles = array();
	foreach ( $query->posts as $post ) {
		// Keep the ownership and status boundary even if a plugin alters the query.
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || (int) $post->post_author !== $user_id || ! isset( $statuses[ $post->post_status ] ) ) {
			continue;
		}

		$article = array(
			'id'           => $post->ID,
			'title'        => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' ),
			'status_label' => $statuses[ $post->post_status ],
			'date'         => get_the_date( '', $post ),
		);
		if ( 'publish' === $post->post_status ) {
			// Read the same all-time counter as ec_get_post_views(), not the events table.
			$article['views'] = (int) get_post_meta( $post->ID, 'ec_post_views', true );
			$article['url']   = get_permalink( $post );
		}
		$articles[] = $article;
	}

	return array(
		'articles' => $articles,
		'has_more' => $page < $query->max_num_pages,
	);
}

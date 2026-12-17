<?php
/**
 * Record community post creation without collecting post content.
 *
 * @package ExtraChill\Analytics
 */

defined( 'ABSPATH' ) || exit;

/**
 * Record a new bbPress topic or reply by the currently authenticated author.
 *
 * @param int $post_id New post ID.
 */
function extrachill_analytics_track_community_post( $post_id ): void {
	$user_id = get_current_user_id();
	$post    = get_post( $post_id );
	if ( ! $user_id || ! $post || $user_id !== (int) $post->post_author || 'publish' !== $post->post_status ) {
		return;
	}

	extrachill_track_analytics_event(
		'bbp_new_topic' === current_filter() ? EC_ANALYTICS_EVENT_COMMUNITY_TOPIC_CREATED : EC_ANALYTICS_EVENT_COMMUNITY_REPLY_CREATED
	);
}
add_action( 'bbp_new_topic', 'extrachill_analytics_track_community_post' );
add_action( 'bbp_new_reply', 'extrachill_analytics_track_community_post' );

<?php
/**
 * Recent Newsletters Snapshot
 *
 * Keeps a network-readable snapshot of the latest published newsletters so the
 * sidebar on every network site can render them without switching blogs.
 *
 * Stored as a network (site) option rather than a global object-cache entry:
 * the snapshot must survive cache flushes and hosts without a persistent object
 * cache, otherwise every request would fall back to a cross-blog query.
 *
 * @package ExtraChillNewsletter
 * @since 0.11.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/contract.php';

/**
 * Whether the current blog is the newsletter blog.
 *
 * @return bool
 */
function extrachill_newsletter_snapshot_on_newsletter_blog() {
	$newsletter_blog_id = (int) ec_get_blog_id( 'newsletter' );

	return $newsletter_blog_id && get_current_blog_id() === $newsletter_blog_id;
}

/**
 * Refresh the snapshot when a newsletter enters, leaves, or changes while published.
 *
 * @param string  $new_status New post status.
 * @param string  $old_status Old post status.
 * @param mixed   $post       Post object (WP_Post in practice).
 */
function extrachill_newsletter_snapshot_on_transition( $new_status, $old_status, $post ) {
	if ( ! $post instanceof WP_Post || 'newsletter' !== $post->post_type ) {
		return;
	}

	if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
		return;
	}

	if ( ! extrachill_newsletter_snapshot_on_newsletter_blog() ) {
		return;
	}

	extrachill_newsletter_refresh_recent_snapshot();
}
add_action( 'transition_post_status', 'extrachill_newsletter_snapshot_on_transition', 10, 3 );

/**
 * Refresh the snapshot after a newsletter is permanently deleted.
 *
 * @param int          $post_id Post ID.
 * @param WP_Post|null $post    Post object.
 */
function extrachill_newsletter_snapshot_on_delete( $post_id, $post = null ) {
	if ( ! is_object( $post ) || 'newsletter' !== $post->post_type ) {
		return;
	}

	if ( ! extrachill_newsletter_snapshot_on_newsletter_blog() ) {
		return;
	}

	extrachill_newsletter_refresh_recent_snapshot();
}
add_action( 'deleted_post', 'extrachill_newsletter_snapshot_on_delete', 10, 2 );

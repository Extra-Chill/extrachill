<?php
/**
 * Owner change hooks for activity projections.
 *
 * Changes queue an asynchronous refresh in the owner blog: artist keys join
 * the owner's bounded pending set (drained by `ec_drain_owner_projections`),
 * community and Wire changes queue a delayed rebuild. Builds run anonymously, in the
 * owner's runtime, so the change request itself never builds a projection or
 * makes an HTTP request.
 *
 * - Events: saving, trashing, or deleting an event, or changing its artist
 *   terms, refreshes the artist activity projection of every artist on it.
 * - Community: publishing, editing, unpublishing, or moderating a forum topic
 *   or reply, and any change to an approved comment on any site, rebuilds the
 *   community activity projections. The rebuild is delayed a minute so a
 *   burst of changes costs one rebuild.
 * - Wire: publishing, editing, or unpublishing a News Wire story rebuilds the
 *   Wire activity projections, with the same delay.
 *
 * The hourly backstop in owner-projections.php covers anything these miss.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Events post type whose artists own the events projection. */
const EC_OWNER_PROJECTION_EVENT_POST_TYPE = 'data_machine_events';

/** Wire post type whose published stories make up the Wire projection. */
const EC_OWNER_PROJECTION_WIRE_POST_TYPE = 'news_wire';

/**
 * Whether the current blog is the given site.
 *
 * @param string $site_key Site key.
 * @return bool
 */
function ec_owner_projection_on_site( $site_key ) {
	$blog_id = (int) ec_get_blog_id( $site_key );
	return 0 < $blog_id && (int) get_current_blog_id() === $blog_id;
}

/**
 * Queue artist projection refreshes for artist slugs.
 *
 * @param string[] $slugs Artist term slugs.
 * @return void
 */
function ec_owner_projection_refresh_artist_events( array $slugs ) {
	foreach ( array_unique( array_filter( array_map( 'strval', $slugs ) ) ) as $slug ) {
		ec_schedule_owner_projection_refresh( 'events-artist-activity', array( 'term_slug' => $slug ) );
	}
}

/**
 * Artist slugs on an event.
 *
 * @param int $post_id Event post ID.
 * @return string[]
 */
function ec_owner_projection_event_artist_slugs( $post_id ) {
	$slugs = wp_get_object_terms( (int) $post_id, 'artist', array( 'fields' => 'slugs' ) );
	return is_array( $slugs ) ? array_map( 'strval', $slugs ) : array();
}

/**
 * Refresh artist projections after an event is saved or trashed.
 *
 * Runs on `wp_after_insert_post`, after terms are saved (including REST).
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post.
 * @return void
 */
function ec_owner_projection_event_saved( $post_id, $post ) {
	if ( ! ec_owner_projection_on_site( 'events' ) || EC_OWNER_PROJECTION_EVENT_POST_TYPE !== $post->post_type ) {
		return;
	}

	ec_owner_projection_refresh_artist_events( ec_owner_projection_event_artist_slugs( (int) $post_id ) );
}

/**
 * Refresh artist projections before an event is deleted, while its terms remain.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function ec_owner_projection_event_deleted( $post_id ) {
	if ( ! ec_owner_projection_on_site( 'events' ) || EC_OWNER_PROJECTION_EVENT_POST_TYPE !== get_post_type( (int) $post_id ) ) {
		return;
	}

	ec_owner_projection_refresh_artist_events( ec_owner_projection_event_artist_slugs( (int) $post_id ) );
}

/**
 * Refresh artists added to or removed from an event.
 *
 * @param int    $object_id  Object ID.
 * @param array  $terms      Terms passed in. Unused.
 * @param array  $tt_ids     New term taxonomy IDs.
 * @param string $taxonomy   Taxonomy.
 * @param bool   $append     Append mode. Unused.
 * @param array  $old_tt_ids Previous term taxonomy IDs.
 * @return void
 */
function ec_owner_projection_event_terms_set( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
	unset( $terms, $append );
	if ( 'artist' !== $taxonomy || ! ec_owner_projection_on_site( 'events' ) || EC_OWNER_PROJECTION_EVENT_POST_TYPE !== get_post_type( (int) $object_id ) ) {
		return;
	}

	$changed = array_merge(
		array_diff( array_map( 'intval', (array) $tt_ids ), array_map( 'intval', (array) $old_tt_ids ) ),
		array_diff( array_map( 'intval', (array) $old_tt_ids ), array_map( 'intval', (array) $tt_ids ) )
	);

	$slugs = array();
	foreach ( $changed as $tt_id ) {
		$term = get_term_by( 'term_taxonomy_id', (int) $tt_id, 'artist' );
		if ( $term instanceof WP_Term ) {
			$slugs[] = $term->slug;
		}
	}

	ec_owner_projection_refresh_artist_events( $slugs );
}

/**
 * Rebuild community projections when a public forum post changes.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       Post.
 * @return void
 */
function ec_owner_projection_forum_post_transition( $new_status, $old_status, $post ) {
	if ( ! ec_owner_projection_on_site( 'community' ) ) {
		return;
	}

	$forum_types = array(
		function_exists( 'bbp_get_topic_post_type' ) ? bbp_get_topic_post_type() : 'topic',
		function_exists( 'bbp_get_reply_post_type' ) ? bbp_get_reply_post_type() : 'reply',
	);
	if ( ! in_array( $post->post_type, $forum_types, true ) ) {
		return;
	}

	if ( 'publish' === $new_status || 'publish' === $old_status ) {
		ec_schedule_owner_projection_rebuild( 'community-recent-activity' );
	}
}

/**
 * Rebuild Wire projections when a public News Wire story changes.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       Post.
 * @return void
 */
function ec_owner_projection_wire_post_transition( $new_status, $old_status, $post ) {
	if ( ! ec_owner_projection_on_site( 'wire' ) || EC_OWNER_PROJECTION_WIRE_POST_TYPE !== $post->post_type ) {
		return;
	}

	if ( 'publish' === $new_status || 'publish' === $old_status ) {
		ec_schedule_owner_projection_rebuild( 'wire-recent-activity' );
	}
}

/**
 * Rebuild community projections when a new comment is approved.
 *
 * @param int        $comment_id Comment ID.
 * @param WP_Comment $comment    Comment.
 * @return void
 */
function ec_owner_projection_comment_inserted( $comment_id, $comment ) {
	unset( $comment_id );
	if ( '1' === $comment->comment_approved ) {
		ec_schedule_owner_projection_rebuild( 'community-recent-activity' );
	}
}

/**
 * Rebuild community projections when a comment enters or leaves approval.
 *
 * @param string $new_status New status.
 * @param string $old_status Old status.
 * @return void
 */
function ec_owner_projection_comment_transition( $new_status, $old_status ) {
	if ( 'approved' === $new_status || 'approved' === $old_status ) {
		ec_schedule_owner_projection_rebuild( 'community-recent-activity' );
	}
}

/**
 * Rebuild community projections when an approved comment is edited or deleted.
 *
 * @param int $comment_id Comment ID.
 * @return void
 */
function ec_owner_projection_comment_changed( $comment_id ) {
	$comment = get_comment( (int) $comment_id );
	if ( $comment instanceof WP_Comment && '1' === $comment->comment_approved ) {
		ec_schedule_owner_projection_rebuild( 'community-recent-activity' );
	}
}

add_action( 'wp_after_insert_post', 'ec_owner_projection_event_saved', 10, 2 );
add_action( 'before_delete_post', 'ec_owner_projection_event_deleted', 10, 1 );
add_action( 'set_object_terms', 'ec_owner_projection_event_terms_set', 10, 6 );
add_action( 'transition_post_status', 'ec_owner_projection_forum_post_transition', 10, 3 );
add_action( 'transition_post_status', 'ec_owner_projection_wire_post_transition', 10, 3 );
add_action( 'wp_insert_comment', 'ec_owner_projection_comment_inserted', 10, 2 );
add_action( 'transition_comment_status', 'ec_owner_projection_comment_transition', 10, 2 );
add_action( 'edit_comment', 'ec_owner_projection_comment_changed', 10, 1 );
add_action( 'delete_comment', 'ec_owner_projection_comment_changed', 10, 1 );

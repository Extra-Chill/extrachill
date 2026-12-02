<?php
/**
 * Front-end comment ownership and core REST mutation policy.
 *
 * @package ExtraChillUsers
 */

/**
 * Check eligibility for the ownership-based edit grant.
 *
 * @param WP_Comment $comment Comment being edited.
 * @param int        $user_id User requesting access.
 * @return bool
 */
function extrachill_users_comment_is_editable( WP_Comment $comment, int $user_id ): bool {
	if ( ! in_array( (string) $comment->comment_approved, array( '0', '1' ), true ) ) {
		return false;
	}

	/**
	 * Filter the time authors have to edit or trash their own comments.
	 *
	 * @param int        $seconds Time since posting, with zero meaning no limit.
	 * @param WP_Comment $comment The comment being edited.
	 * @param int        $user_id The comment author.
	 */
	$window = max( 0, (int) apply_filters( 'extrachill_users_comment_edit_window', 0, $comment, $user_id ) );
	$posted = strtotime( $comment->comment_date_gmt . ' UTC' );

	return 0 === $window || ( false !== $posted && time() - $posted <= $window );
}

/**
 * Grant authors access without granting access to edit the parent post.
 *
 * @param string[] $caps    Mapped primitive capabilities.
 * @param string   $cap     Requested capability.
 * @param int      $user_id User requesting access.
 * @param array    $args    Capability arguments.
 * @return string[]
 */
function extrachill_users_map_edit_comment( array $caps, string $cap, int $user_id, array $args ): array {
	// Admin and XML-RPC use this capability for unrestricted moderation actions.
	if ( 'edit_comment' !== $cap || ! $user_id || empty( $args[0] ) || is_admin() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || user_can( $user_id, 'moderate_comments' ) ) {
		return $caps;
	}

	$comment = get_comment( (int) $args[0] );
	if ( ! $comment || (int) $comment->user_id !== $user_id || ! in_array( $comment->comment_type, array( '', 'comment' ), true ) ) {
		return $caps;
	}

	return extrachill_users_comment_is_editable( $comment, $user_id ) ? array( 'exist' ) : array( 'do_not_allow' );
}
add_filter( 'map_meta_cap', 'extrachill_users_map_edit_comment', 10, 4 );

/**
 * Restrict owner mutations before the core controller writes anything.
 *
 * Core's wp_update_comment() runs wp_filter_comment(), including the same
 * pre_comment_content KSES and Blocks Everywhere hooks used on submission.
 *
 * @param mixed           $response Existing response or error.
 * @param array           $handler  Matched endpoint handler.
 * @param WP_REST_Request $request  Matched REST request.
 * @return mixed
 */
function extrachill_users_guard_comment_edit( $response, array $handler, WP_REST_Request $request ) {
	$method = $request->get_method();
	if ( is_wp_error( $response ) || ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) || ! preg_match( '#^/wp/v2/comments/\d+/?$#iD', $request->get_route() ) || ! is_user_logged_in() || current_user_can( 'moderate_comments' ) ) {
		return $response;
	}

	$comment = get_comment( (int) $request['id'] );
	if ( ! $comment || get_current_user_id() !== (int) $comment->user_id || ! in_array( $comment->comment_type, array( '', 'comment' ), true ) ) {
		return $response;
	}

	if ( 'DELETE' === $method ) {
		// wp_trash_comment() itself permanently deletes when trash is disabled.
		if ( ! $request['force'] && EMPTY_TRASH_DAYS > 0 ) {
			return $response;
		}

		return new WP_Error( 'extrachill_comment_trash_only', __( 'You can move your comment to the trash, but cannot permanently delete it.', 'extrachill-users' ), array( 'status' => 403 ) );
	}

	// Reject additional REST fields as well as core moderation and meta fields.
	$allowed = array( 'id', 'content', 'context', '_fields', '_embed', '_locale', '_wpnonce', 'rest_route' );
	if ( array_diff( array_keys( $request->get_params() ), $allowed ) ) {
		return new WP_Error( 'extrachill_comment_content_only', __( 'You can only change the content of your comment.', 'extrachill-users' ), array( 'status' => 403 ) );
	}

	return $response;
}
add_filter( 'rest_request_before_callbacks', 'extrachill_users_guard_comment_edit', 10, 3 );

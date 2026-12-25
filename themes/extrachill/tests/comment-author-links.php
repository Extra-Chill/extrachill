<?php
/**
 * Without extrachill-network the theme must not fatal and must not link profiles (#1567).
 *
 * Runs without WordPress because the managed suite always loads that plugin.
 * tests/Managed/CommentAuthorLinksTest.php covers the linked cases.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone CLI test script, not plugin runtime.

define( 'ABSPATH', __DIR__ );

/**
 * Core's default output for an author without a URL.
 *
 * @param object $comment Comment.
 * @return string
 */
function get_comment_author_link( $comment ) {
	return $comment->comment_author;
}

require dirname( __DIR__ ) . '/inc/core/templates/comment-author.php';

$registered = (object) array(
	'user_id'        => '510',
	'comment_author' => 'Zachary Salas',
);
if ( 'Zachary Salas' !== extrachill_comment_author_html( $registered ) ) {
	fwrite( STDERR, "FAIL: without the network plugin, registered authors fall back to the default output\n" );
	exit( 1 );
}

echo "comment author links ok\n";

<?php
/**
 * A submission is safe when Extra Chill Users is not installed.
 *
 * The managed suite always loads Users, so this one case runs with plain PHP.
 * SubmissionNotifyTest covers everything else. Writing the marker would call
 * add_post_meta(), which does not exist here, and fail the script.
 *
 * Run: php tests/submission-notify-without-users-standalone.php
 *
 * @package ExtraChillBlog
 */

// phpcs:disable -- Standalone harness stubs WordPress helpers and writes CLI output directly.

define( 'ABSPATH', __DIR__ );

$callbacks = array();
function add_action( $hook, $callback ) {
	$GLOBALS['callbacks'][ $hook ] = $callback;
}
function is_main_site() {
	return true;
}

require dirname( __DIR__ ) . '/inc/submit/submission-notify.php';

$callbacks['init']();
$callbacks['transition_post_status'](
	'pending',
	'draft',
	(object) array(
		'ID'          => 1,
		'post_author' => '7',
		'post_type'   => 'post',
	)
);

echo "PASS: missing Users substrate is safe and writes no marker\n";

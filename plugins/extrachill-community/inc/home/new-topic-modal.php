<?php
/**
 * New Topic Modal
 *
 * Modal container for the bbPress topic creation form on the community homepage.
 * For logged-in users: displays the full topic form with forum dropdown.
 * For logged-out users: bbPress displays the login/register block.
 *
 * @package ExtraChillCommunity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$discussion_continuation = extrachill_community_can_continue_discussion_composer()
	? extrachill_community_get_discussion_composer_state()
	: null;

// bbPress otherwise treats the homepage as an edit-topic context and denies participants.
$homepage_topic_form_access = static function () {
	return is_user_logged_in()
		&& bbp_is_user_active()
		&& bbp_current_user_can_publish_topics();
};

if ( ! function_exists( 'extrachill_ui_modal' ) ) {
	// The theme owns modal mechanics; without it the trigger's href falls back to the forum form.
	return;
}

ob_start();
?>
<p id="new-topic-modal-description"><?php esc_html_e( 'Publish to the Extra Chill Community.', 'extra-chill-community' ); ?></p>
<?php
add_filter( 'bbp_current_user_can_access_create_topic_form', $homepage_topic_form_access );
try {
	bbp_get_template_part( 'form', 'topic' );
} finally {
	remove_filter( 'bbp_current_user_can_access_create_topic_form', $homepage_topic_form_access );
}
$new_topic_modal_body = (string) ob_get_clean();

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The theme renderer escapes its attributes; the body is bbPress template output.
echo extrachill_ui_modal(
	array(
		'id'            => 'new-topic-modal',
		'title'         => __( 'New Community Post', 'extra-chill-community' ),
		'describedby'   => 'new-topic-modal-description',
		'content'       => $new_topic_modal_body,
		'close_label'   => __( 'Close modal', 'extra-chill-community' ),
		'initial_focus' => 'input[type="text"]:not(:disabled), textarea:not(:disabled)',
		// Reopen a continued discussion draft on load.
		'auto_open'     => (bool) $discussion_continuation,
		// Escape belongs to the Blocks Everywhere editor while it is fullscreen.
		'escape_unless' => '.blocks-everywhere-editor-is-fullscreen',
	)
);

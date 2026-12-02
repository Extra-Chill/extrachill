<?php
/**
 * Keep comment editing controls on the theme's design system (#2117).
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone CLI test script.

$theme_dir = dirname( __DIR__ );
$template  = (string) file_get_contents( $theme_dir . '/inc/single/comments.php' );
$script    = (string) file_get_contents( $theme_dir . '/assets/js/comment-editing.js' );
$style     = (string) file_get_contents( $theme_dir . '/style.css' );

if ( '' === $template || '' === $script || preg_match( '/\bedit_comment_link\s*\(/', $template ) ) {
	fwrite( STDERR, "Comment editing must use the front-end script, not the wp-admin edit link.\n" );
	exit( 1 );
}

// Existing comments, navigation and submission markup are outside the editing UI.
$existing = array(
	'comment',
	'comment-meta',
	'comment-author',
	'vcard',
	'comment-author-link',
	'comment-date-time',
	'comment-awaiting-moderation',
	'comment-content',
	'comments-area',
	'comments-title',
	'comment-navigation',
	'screen-reader-text',
	'nav-previous',
	'nav-next',
	'comment-list',
	'no-comments',
	'comments-login-note',
	'button-primary',
	'button-medium',
);
$editing  = array( 'button-1', 'button-2', 'button-3', 'button-danger', 'button-small', 'notice', 'notice-success', 'notice-error' );

preg_match_all( '/\bclass="([^"<>]*)"/', $template, $template_classes );
preg_match_all( "/'class[a-z_]*'\s*=>\s*'([^']*)'/", $template, $form_classes );
preg_match_all( '/^.*(?:\.className\s*=|\.classList\.|[\'"]class[\'"]).*$/m', $script, $class_lines );
$script_classes = array();
foreach ( $class_lines[0] as $line ) {
	preg_match_all( '/([\'"])([\w-]+(?:\s+[\w-]+)*)\1/', $line, $literals );
	$script_classes = array_merge( $script_classes, array_diff( $literals[2], array( 'class' ) ) );
}

// Explicitly check the editing fragment with no grandfathered classes.
preg_match( '/<div data-comment-editing=.*?<\/article>/s', $template, $editing_fragment );
preg_match_all( '/\bclass="([^"<>]*)"/', $editing_fragment[0] ?? '', $editor_classes );
if ( empty( $editor_classes[1] ) || empty( $script_classes ) ) {
	fwrite( STDERR, "Could not find the comment controls and notice classes.\n" );
	exit( 1 );
}

foreach ( array_merge( $template_classes[1], $form_classes[1], $editor_classes[1], $script_classes ) as $index => $classes ) {
	$allow_existing = $index < count( $template_classes[1] ) + count( $form_classes[1] );
	foreach ( preg_split( '/\s+/', trim( $classes ) ) as $class_name ) {
		if ( $allow_existing && in_array( $class_name, $existing, true ) ) {
			continue;
		}
		if ( ! in_array( $class_name, $editing, true ) || ! preg_match( '/\.' . preg_quote( $class_name, '/' ) . '(?![\w-])/', $style ) ) {
			fwrite( STDERR, "Unexpected comment editing class: {$class_name}.\n" );
			exit( 1 );
		}
	}
}

echo "comment editing classes ok\n";

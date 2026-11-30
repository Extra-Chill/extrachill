<?php
/**
 * Renderer contract for the share button: native sharing, X, the share
 * piece wiring and the class vocabulary.
 *
 * @package ExtraChill
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.EscapeOutput.OutputNotEscaped -- Standalone test doubles and failure reporting.

require __DIR__ . '/support/ui-doubles.php';

/**
 * Query-arg double for the array form of add_query_arg().
 *
 * @param array  $args URL arguments.
 * @param string $url  URL.
 */
function add_query_arg( $args, $url ) {
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
}

/**
 * Tag stripper double.
 *
 * @param string $text Text.
 */
function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Test double.
}

/** Permalink double. */
function get_permalink() {
	return 'https://events.extrachill.com/events/meetup/';
}

/** Title double. */
function get_the_title() {
	return 'Meet &amp; Greet';
}

/** Post id double. */
function get_the_ID() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- Core function double.
	return 42;
}

/** Blog id double. */
function get_current_blog_id() {
	return 7;
}

require dirname( __DIR__ ) . '/inc/components/ui-dropdown.php';
require dirname( __DIR__ ) . '/inc/core/templates/share.php';

ob_start();
extrachill_share_button( array( 'button_size' => 'button-huge' ) );
$html = (string) ob_get_clean();

// Both pieces load: share actions on top of the dropdown disclosure.
ui_test_require( array( 'extrachill/ui/share', 'extrachill/ui/dropdown' ) === $GLOBALS['ui_test_enqueued'], 'The share button enqueues the share and dropdown pieces.' );
ui_test_require( $html === end( $GLOBALS['ui_test_processed'] ), 'Share markup passes through directive processing.' );

$wrapper = ui_test_tag( $html, 'class="ec-mini-dropdown share-dropdown"' );
ui_test_require( '' !== $wrapper && str_contains( $wrapper, 'aria-expanded="false"' ) && str_contains( $wrapper, 'data-wp-interactive="extrachill/ui"' ), 'The share dropdown renders closed under the extrachill/ui store.' );

$context = ui_test_context( $wrapper );
$native  = 'https://events.extrachill.com/events/meetup/?utm_source=native&utm_medium=share&utm_campaign=share';
ui_test_require( 'Meet & Greet' === $context['shareTitle'] && $native === $context['shareUrl'], 'Native share data is the plain title and the attributed URL built in PHP.' );
ui_test_require( str_contains( $context['copyUrl'], 'utm_source=copy_link' ) && '42' === $context['postId'] && '7' === $context['blogId'], 'Copy actions get the copy URL and post/blog ids from context.' );
ui_test_require( false === $context['open'] && false === $context['sharePending'] && 'Copy Link' === $context['copyLinkText'] && 'Copy Markdown' === $context['copyMarkdownText'], 'Initial state is closed, idle and labelled.' );
ui_test_require(
	array(
		'copyLink'     => 'Copy Link',
		'copyMarkdown' => 'Copy Markdown',
		'copied'       => 'Copied!',
		'loading'      => 'Loading...',
	) === $context['labels'],
	'Status labels are server-rendered (translatable).'
);

$toggle = ui_test_tag( $html, 'class="ec-mini-dropdown-toggle button-secondary button-small"' );
ui_test_require( '' !== $toggle && str_contains( $toggle, 'data-wp-on--click="actions.toggleShare"' ) && str_contains( $toggle, 'data-wp-on-document--click="actions.closeDropdownOnOutsideClick"' ), 'The toggle runs native share first and keeps dropdown closing; invalid sizes fall back to small.' );
ui_test_require( str_contains( $html, '<use href="#share"></use></svg> Share</button>' ), 'The toggle keeps its icon and label.' );

ui_test_require( (bool) preg_match( '/<a\b[^>]*data-share-destination="twitter"[^>]*>X<\/a>/', $html ), 'X must stay in the share menu.' );
foreach ( array( 'facebook', 'twitter', 'reddit', 'bluesky', 'email' ) as $destination ) {
	$link = ui_test_tag( $html, 'data-share-destination="' . $destination . '"' );
	ui_test_require( str_contains( $link, 'href="' ) && ! str_contains( $link, 'href="#"' ) && str_contains( $link, 'data-wp-on--click="actions.trackShareDestination"' ), "$destination is a real link that records the pick." );
}
ui_test_require( str_contains( ui_test_tag( $html, 'data-share-destination="email"' ), 'href="mailto:?' ), 'Email stays a mailto: link.' );
$copy_link = ui_test_tag( $html, 'data-share-destination="copy_link"' );
ui_test_require( str_contains( $copy_link, 'data-share-url="https://events.extrachill.com/events/meetup/?utm_source=copy_link' ) && str_contains( $copy_link, 'data-wp-on--click="actions.copyShareLink"' ) && str_contains( $copy_link, 'data-wp-text="context.copyLinkText"' ), 'Copy Link copies the attributed URL and shows its status.' );
ui_test_require( str_contains( ui_test_tag( $html, 'data-share-destination="copy_markdown"' ), 'data-wp-on--click="actions.copyShareMarkdown"' ) && str_contains( $html, 'data-wp-text="context.copyMarkdownText">Copy Markdown</a>' ), 'Copy Markdown is wired with its server-rendered label.' );
ui_test_require( 7 === substr_count( $html, '<li role="menuitem">' ), 'The fallback menu lists every destination.' );

// Native share support lives in the share piece.
$share_script = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/ui/share.js' );
ui_test_require( str_contains( $share_script, 'navigator.share(' ) && str_contains( $share_script, 'toggleShare' ), 'The share piece wires up native sharing.' );

// Pinned design-system classes, plus the wrapper hook used by event and blog layouts.
$share_allowed = array( 'ec-mini-dropdown', 'ec-mini-dropdown-toggle', 'ec-mini-dropdown-menu', 'button-secondary', 'button-small', 'share-dropdown', 'ec-icon' );
preg_match_all( '/\bclass="([^"]+)"/', $html, $share_matches );
$share_classes = preg_split( '/\s+/', trim( implode( ' ', $share_matches[1] ) ), -1, PREG_SPLIT_NO_EMPTY );
$share_unknown = array_diff( $share_classes, $share_allowed );
ui_test_require( ! empty( $share_classes ) && ! $share_unknown, 'Missing or non-design-system share template classes: ' . implode( ', ', $share_unknown ) );

echo "Share button renders X, native sharing and design-system classes through the extrachill/ui share piece.\n";

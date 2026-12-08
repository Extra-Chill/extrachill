<?php
/**
 * Homepage Latest Stories thumbnails per device class (#2375).
 *
 * Desktop renders exactly one (lead) thumbnail so the three homepage columns
 * stay equal height; mobile renders one thumbnail per story with an image.
 * Without the extrachill-cache device helper the template falls back to the
 * desktop markup.
 *
 * Run: php tests/homepage-story-thumbnails-standalone.php
 *
 * @package ExtraChillBlog
 */

// phpcs:disable -- Standalone harness stubs WordPress helpers and writes CLI output directly.

define( 'ABSPATH', __DIR__ );

$GLOBALS['ec_test_thumbs'] = array(
	101 => true,  // Story 1: lead thumbnail.
	102 => true,
	103 => false, // No featured image: never gets a thumbnail.
	104 => true,
);

function extrachill_blog_get_wire_latest( $limit ) {
	return array();
}
function extrachill_blog_get_location_event_counts() {
	return array();
}
function ec_get_site_url( $site_key ) {
	return 'https://' . $site_key . '.extrachill.com';
}
function home_url( $path = '' ) {
	return 'https://extrachill.com' . $path;
}
function esc_html_e( $text ) {
	echo htmlspecialchars( $text, ENT_QUOTES );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES );
}
function do_action() {}
function get_permalink( $id ) {
	return 'https://extrachill.com/story-' . $id . '/';
}
function get_the_title( $id ) {
	return 'Story ' . $id;
}
function get_the_date( $format, $id ) {
	return 'January 1, 2027';
}
function has_post_thumbnail( $id ) {
	return ! empty( $GLOBALS['ec_test_thumbs'][ $id ] );
}
function get_the_post_thumbnail( $id, $size ) {
	return '<img src="https://extrachill.com/img-' . $id . '-' . $size . '.jpg" alt="">';
}

/**
 * Render the grid template with the given posts.
 *
 * @return string HTML.
 */
function ec_test_render_grid() {
	global $latest_blog_posts;
	$latest_blog_posts = array();
	foreach ( array_keys( $GLOBALS['ec_test_thumbs'] ) as $id ) {
		$latest_blog_posts[] = (object) array( 'ID' => $id );
	}
	ob_start();
	require dirname( __DIR__ ) . '/inc/home/templates/section-3x3-grid.php';
	return (string) ob_get_clean();
}

// Child mode: render without the device helper (extrachill-cache inactive).
if ( isset( $argv[1] ) && 'render-without-helper' === $argv[1] ) {
	echo ec_test_render_grid();
	exit( 0 );
}

// Declared conditionally so it is not hoisted into the child render above.
if ( ! function_exists( 'extrachill_cache_device_class' ) ) {
	function extrachill_cache_device_class() {
		return $GLOBALS['ec_test_device'];
	}
}

$failures = 0;
function check( $label, $condition ) {
	global $failures;
	echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$label}\n";
	if ( ! $condition ) {
		++$failures;
	}
}

$GLOBALS['ec_test_device'] = 'desktop';
$desktop                   = ec_test_render_grid();
$GLOBALS['ec_test_device'] = 'mobile';
$mobile                    = ec_test_render_grid();
$fallback                  = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' render-without-helper' );

$expected_desktop_story_one = '<span class="home-3x3-thumb"><img src="https://extrachill.com/img-101-medium.jpg" alt=""></span>';

check( 'desktop renders exactly one thumbnail', 1 === substr_count( $desktop, '<img ' ) );
check( 'desktop thumbnail is the story 1 lead image', false !== strpos( $desktop, $expected_desktop_story_one ) );
check( 'desktop has no compact markup', false === strpos( $desktop, 'compact' ) );
check( 'desktop story cards keep the original class list', 4 === substr_count( $desktop, 'class="home-3x3-card home-3x3-card-link" aria-label="Story ' ) );

check( 'mobile renders one thumbnail per story with an image', 3 === substr_count( $mobile, '<img ' ) );
check( 'mobile keeps the story 1 lead thumbnail', false !== strpos( $mobile, $expected_desktop_story_one ) );
check( 'mobile stories 2+ use compact thumbnails', 2 === substr_count( $mobile, '<span class="home-3x3-thumb home-3x3-thumb-compact">' ) );
check( 'mobile compact thumbnails use the small image size', false !== strpos( $mobile, 'img-102-thumbnail.jpg' ) && false !== strpos( $mobile, 'img-104-thumbnail.jpg' ) );
check( 'mobile story without a featured image gets no thumbnail', false === strpos( $mobile, 'img-103-' ) );
check( 'mobile compact cards carry the layout modifier', 2 === substr_count( $mobile, 'class="home-3x3-card home-3x3-card-link home-3x3-card-compact"' ) );

check( 'without the cache helper the desktop markup renders', '' !== $fallback && $desktop === $fallback );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "All homepage story thumbnail tests passed.\n";
exit( 0 );

<?php
/**
 * Breadcrumbs and the shared back button on News Wire pages.
 *
 * Runs the plugin's filters through the theme's real back button.
 *
 * Run with: php tests/smoke-news-wire-navigation.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$hooks = array();
$view  = '';

function add_filter( $hook, $callback ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function add_action() {}
function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}
function get_site_option( $name, $fallback = false ) { return $fallback; }
function get_current_blog_id() { return 11; }
function is_main_site() { return false; }
function is_front_page() { return 'home' === $GLOBALS['view']; }
function is_post_type_archive() { return in_array( $GLOBALS['view'], array( 'archive', 'filtered' ), true ); }
function is_singular() { return 'story' === $GLOBALS['view']; }
// ?festival= makes the archive a taxonomy query as well.
function is_tax() { return in_array( $GLOBALS['view'], array( 'filtered', 'term' ), true ); }
function get_queried_object() { return (object) array( 'name' => 'Bonnaroo' ); }
function get_the_title() { return 'Lineup announced'; }
function home_url() { return 'https://wire.extrachill.com'; }
function esc_url( $url ) { return $url; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function extrachill_get_site_title() { return 'Extra Chill'; }

$network_path = getenv( 'EXTRACHILL_NETWORK_PATH' );
if ( ! is_string( $network_path ) || '' === $network_path ) {
	$network_path = dirname( __DIR__, 2 ) . '/extrachill-network';
}
require_once rtrim( $network_path, '/' ) . '/inc/core/blog-ids.php';
require dirname( __DIR__ ) . '/includes/core/breadcrumbs.php';
require dirname( __DIR__, 3 ) . '/themes/extrachill/inc/footer/back-to-home-link.php';

function expect_navigation( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** The visible trail as text. */
function trail() {
	$root = apply_filters( 'extrachill_breadcrumbs_root', '' );
	return html_entity_decode( wp_strip( $root . ' › ' . apply_filters( 'extrachill_breadcrumbs_override_trail', '' ) ) );
}
function wp_strip( $html ) { return preg_replace( '/<[^>]+>/', '', $html ); }

/** The schema trail as text. */
function schema() {
	return implode( ' › ', array_column( apply_filters( 'extrachill_seo_breadcrumb_items', array() ), 'name' ) );
}

function back_button() {
	ob_start();
	extrachill_display_back_to_home_link();
	preg_match_all( '/<a href="([^"]+)"[^>]*>([^<]+)</', ob_get_clean(), $links, PREG_SET_ORDER );
	expect_navigation( 1 === count( $links ), 'The theme must render one back button.' );
	return array( $links[0][1], $links[0][2] );
}

$main = ec_get_site_url( 'main' );

foreach ( array( 'archive', 'filtered' ) as $view ) {
	expect_navigation( 'Extra Chill › News Wire' === trail(), "$view: the visible trail must name the News Wire once, got: " . trail() );
	expect_navigation( 'Extra Chill › News Wire' === schema(), "$view: the schema trail must match, got: " . schema() );
	expect_navigation( array( $main, '← Back to Extra Chill' ) === back_button(), "$view: the back button must leave the News Wire." );
}

$view = 'term';
expect_navigation( 'Extra Chill › News Wire › Bonnaroo' === trail(), 'Festival pages must keep their trail.' );
expect_navigation( array( home_url(), '← Back to News Wire' ) === back_button(), 'Festival pages must keep their back button.' );

$view = 'story';
expect_navigation( array( home_url(), '← Back to News Wire' ) === back_button(), 'Stories must link back to the News Wire.' );
$template = file_get_contents( dirname( __DIR__ ) . '/templates/single-news_wire.php' );
expect_navigation( false === strpos( $template, 'Back to News Wire' ), 'The story template must not add a second back button.' );

$view = 'home';
expect_navigation( array( $main, '← Back to Extra Chill' ) === back_button(), 'The wire homepage must link to the main site.' );

print "News Wire navigation smoke test passed.\n";

<?php
/**
 * Smoke test: main-site /festival-wire/* redirects resolve straight to the
 * canonical News Wire URL without relying on the retired post type.
 *
 * Run with: php tests/legacy-wire-redirect-smoke.php
 *
 * @package ExtraChillNetwork
 */

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertions, not HTML output.

define( 'ABSPATH', __DIR__ . '/' );
define( 'OBJECT', 'OBJECT' );

class WP_Post {
	public $post_name;
	public $post_type;
	public $post_status;

	public function __construct( $post_name, $post_type, $post_status = 'publish' ) {
		$this->post_name   = $post_name;
		$this->post_type   = $post_type;
		$this->post_status = $post_status;
	}
}

$GLOBALS['lwr_blog']  = 1;
$GLOBALS['lwr_stack'] = array();
$GLOBALS['lwr_posts'] = array();

function add_action() {}
function ec_get_blog_id( $key ) { return array( 'main' => 1, 'wire' => 11 )[ $key ] ?? null; }
function switch_to_blog( $id ) { $GLOBALS['lwr_stack'][] = $GLOBALS['lwr_blog']; $GLOBALS['lwr_blog'] = $id; }
function restore_current_blog() { $GLOBALS['lwr_blog'] = array_pop( $GLOBALS['lwr_stack'] ); }
function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
function sanitize_title( $value ) { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', $value ), '-' ) ); }
function get_page_by_path( $path, $output, $post_types ) {
	lwr_expect( 11 === $GLOBALS['lwr_blog'], 'Slug lookups must run on the wire blog.' );
	lwr_expect( array( 'news_wire' ) === $post_types, 'Slug lookups must be limited to News Wire.' );
	return $GLOBALS['lwr_posts'][ $path ] ?? null;
}

require dirname( __DIR__ ) . '/inc/core/legacy-path-redirects.php';

function lwr_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$wire = 'https://wire.extrachill.com';

$GLOBALS['lwr_posts']['coachella-sets'] = new WP_Post( 'coachella-sets', 'news_wire' );
$GLOBALS['lwr_posts']['draft-story']    = new WP_Post( 'draft-story', 'news_wire', 'draft' );
lwr_expect( $wire . '/news/coachella-sets/' === ec_resolve_legacy_wire_path( '/festival-wire/coachella-sets/', $wire ), 'Published stories go directly to /news/.' );
lwr_expect( $wire . '/news/coachella-sets/' === ec_resolve_legacy_wire_path( '/festival-wire/coachella-sets-2', $wire . '/' ), 'Stale numeric suffixes still resolve.' );
lwr_expect( $wire . '/news/' === ec_resolve_legacy_wire_path( '/festival-wire/', $wire ), 'The archive goes directly to /news/.' );
lwr_expect( $wire . '/news/page/3/' === ec_resolve_legacy_wire_path( '/festival-wire/page/3/', $wire ), 'Archive pagination is preserved.' );
lwr_expect( null === ec_resolve_legacy_wire_path( '/festival-wire/draft-story/', $wire ), 'Unpublished posts never redirect.' );
lwr_expect( null === ec_resolve_legacy_wire_path( '/festival-wire/missing/', $wire ), 'Unknown slugs never redirect.' );
lwr_expect( null === ec_resolve_legacy_wire_path( '/festival-wire-extra/', $wire ), 'Prefix-only matches do not redirect.' );
lwr_expect( 1 === $GLOBALS['lwr_blog'] && array() === $GLOBALS['lwr_stack'], 'Blog context is restored.' );

print "Legacy wire redirect smoke test passed.\n";

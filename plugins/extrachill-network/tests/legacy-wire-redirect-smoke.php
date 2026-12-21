<?php
/**
 * Smoke test: main-site /festival-wire/* redirects resolve straight to the
 * final wire URL for both festival_wire and migrated news_wire posts, so there
 * is never a redirect chain through the wire site.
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

/**
 * Wire posts table double for the existence check.
 */
class LWR_Fake_Wpdb {
	public $posts           = 'wp_11_posts';
	public $legacy_found    = '1';
	public $blog_at_query   = null;

	public function get_var( $query ) {
		$this->blog_at_query = $GLOBALS['lwr_blog'];
		return str_contains( $query, "post_type = 'festival_wire'" ) && str_contains( $query, "post_status = 'publish'" ) ? $this->legacy_found : 'unexpected';
	}
}

$GLOBALS['lwr_blog']  = 1;
$GLOBALS['lwr_stack'] = array();
$GLOBALS['lwr_posts'] = array();
$GLOBALS['wpdb']      = new LWR_Fake_Wpdb();

function add_action() {}
function add_filter() {}
function get_site_option( $key, $default = false ) { return $default; }
function ec_get_blog_id( $key ) { return array( 'main' => 1, 'wire' => 11 )[ $key ] ?? null; }
function get_current_blog_id() { return $GLOBALS['lwr_blog']; }
function sanitize_title( $slug ) { return strtolower( trim( $slug ) ); }
function switch_to_blog( $id ) { $GLOBALS['lwr_stack'][] = $GLOBALS['lwr_blog']; $GLOBALS['lwr_blog'] = $id; }
function restore_current_blog() { $GLOBALS['lwr_blog'] = array_pop( $GLOBALS['lwr_stack'] ); }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
function get_page_by_path( $path, $output, $post_type ) {
	if ( 11 !== $GLOBALS['lwr_blog'] ) {
		throw new RuntimeException( 'Slug lookups must run on the wire blog.' );
	}
	return $GLOBALS['lwr_posts'][ $post_type ][ $path ] ?? null;
}

require dirname( __DIR__ ) . '/inc/core/blog-ids.php';
require dirname( __DIR__, 2 ) . '/extrachill-news-wire/contract.php';
require dirname( __DIR__ ) . '/inc/core/legacy-path-redirects.php';

function lwr_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$wire = 'https://wire.extrachill.com';

// Unmigrated posts keep their festival-wire URL.
$GLOBALS['lwr_posts']['festival_wire']['bonnaroo-lineup'] = new WP_Post( 'bonnaroo-lineup', 'festival_wire' );
$target = ec_resolve_festival_wire_target( 'bonnaroo-lineup' );
lwr_expect( array( 'slug' => 'bonnaroo-lineup', 'post_type' => 'festival_wire' ) === $target, 'festival_wire posts resolve as festival_wire.' );
lwr_expect( 'https://wire.extrachill.com/festival-wire/bonnaroo-lineup/' === ec_build_legacy_wire_post_url( $wire, $target['post_type'], $target['slug'] ), 'festival_wire posts keep the legacy base.' );
lwr_expect( 'bonnaroo-lineup' === ec_resolve_festival_wire_slug( 'bonnaroo-lineup' ), 'The slug wrapper keeps its contract.' );

// Migrated posts go straight to /news/<slug>/, including cleaned "-2" slugs.
$GLOBALS['lwr_posts']['news_wire']['coachella-sets'] = new WP_Post( 'coachella-sets', 'news_wire' );
$target = ec_resolve_festival_wire_target( 'coachella-sets-2' );
lwr_expect( array( 'slug' => 'coachella-sets', 'post_type' => 'news_wire' ) === $target, 'Migrated posts resolve as news_wire.' );
lwr_expect( 'https://wire.extrachill.com/news/coachella-sets/' === ec_build_legacy_wire_post_url( $wire . '/', $target['post_type'], $target['slug'] ), 'Migrated posts redirect directly to /news/.' );

// Drafts and unknown slugs fall through to a 404.
$GLOBALS['lwr_posts']['news_wire']['draft-story'] = new WP_Post( 'draft-story', 'news_wire', 'draft' );
lwr_expect( null === ec_resolve_festival_wire_target( 'draft-story' ), 'Unpublished posts never redirect.' );
lwr_expect( null === ec_resolve_festival_wire_target( 'missing' ), 'Unknown slugs never redirect.' );
lwr_expect( 1 === $GLOBALS['lwr_blog'] && array() === $GLOBALS['lwr_stack'], 'Blog context is restored.' );

// Archive root follows the canonical wire archive.
lwr_expect( 'https://wire.extrachill.com/festival-wire/' === ec_get_legacy_wire_archive_url( $wire ), 'Archive stays on /festival-wire/ while festival_wire posts remain.' );
lwr_expect( 11 === $GLOBALS['wpdb']->blog_at_query, 'The existence check reads the wire posts table.' );
$GLOBALS['wpdb']->legacy_found = null;
lwr_expect( 'https://wire.extrachill.com/news/' === ec_get_legacy_wire_archive_url( $wire ), 'Archive goes straight to /news/ once migration is done.' );
lwr_expect( 1 === $GLOBALS['lwr_blog'], 'Blog context is restored after the existence check.' );

print "Legacy wire redirect smoke test passed.\n";

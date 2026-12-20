<?php
/**
 * Standalone coverage for the wire-site /festival-wire/ → /news/ redirects.
 *
 * Run with: php tests/smoke-news-wire-redirects.php
 *
 * @package ExtraChillNewsWire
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
 * Existence-check double.
 */
class NWR_Fake_Wpdb {
	public $posts        = 'wp_posts';
	public $legacy_found = '10';

	public function prepare( $query, ...$args ) {
		return str_replace( '%s', "'" . $args[0] . "'", $query );
	}

	public function get_var( $query ) {
		return str_contains( $query, "post_type = 'festival_wire'" ) ? $this->legacy_found : 'unexpected';
	}
}

$GLOBALS['wpdb']      = new NWR_Fake_Wpdb();
$GLOBALS['nwr_posts'] = array();

function add_action() {}
function get_current_blog_id() { return 11; }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function sanitize_title( $value ) { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $value ), '-' ) ); }
function get_page_by_path( $path, $output, $post_type ) { return $GLOBALS['nwr_posts'][ $post_type ][ $path ] ?? null; }
function get_permalink( $post ) { return 'https://wire.extrachill.com/' . ( 'news_wire' === $post->post_type ? 'news' : 'festival-wire' ) . '/' . $post->post_name . '/'; }
function get_post_type_archive_link( $post_type ) { return 'news_wire' === $post_type ? 'https://wire.extrachill.com/news/' : 'https://wire.extrachill.com/festival-wire/'; }

require dirname( __DIR__ ) . '/includes/core/redirects.php';

function nwr_expect( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$GLOBALS['nwr_posts']['festival_wire']['still-legacy'] = new WP_Post( 'still-legacy', 'festival_wire' );
$GLOBALS['nwr_posts']['news_wire']['moved-story']      = new WP_Post( 'moved-story', 'news_wire' );
$GLOBALS['nwr_posts']['news_wire']['draft-story']      = new WP_Post( 'draft-story', 'news_wire', 'draft' );

// Before migration: nothing changes.
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/festival-wire/still-legacy/' ), 'Published festival_wire posts are never redirected.' );
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/festival-wire/' ), 'Archive stays while festival_wire posts remain.' );
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/festival-wire/page/2/' ), 'Archive pagination stays while festival_wire posts remain.' );
nwr_expect( 'https://wire.extrachill.com/festival-wire/' === ec_news_wire_archive_url(), 'Archive links point at festival_wire while it has posts.' );

// Migrated slugs go straight to their final /news/ permalink.
nwr_expect( 'https://wire.extrachill.com/news/moved-story/' === ec_news_wire_resolve_legacy_redirect( '/festival-wire/moved-story/' ), 'Migrated slugs 301 to /news/.' );
nwr_expect( 'https://wire.extrachill.com/news/moved-story/' === ec_news_wire_resolve_legacy_redirect( '/festival-wire/moved-story' ), 'Trailing slash is optional.' );
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/festival-wire/draft-story/' ), 'Unpublished news_wire posts are not redirect targets.' );
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/festival-wire/unknown/' ), 'Unknown slugs 404 naturally.' );
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/festival-wire/a/b/' ), 'Nested paths are not guessed.' );
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/news/moved-story/' ), 'Non-legacy paths are ignored.' );
nwr_expect( null === ec_news_wire_resolve_legacy_redirect( '/festival-wire-extra/' ), 'Prefix-only matches are ignored.' );

// After migration: archive moves to /news/ in one hop.
$GLOBALS['wpdb']->legacy_found = null;
ec_news_wire_has_published_legacy_posts( true );
nwr_expect( 'https://wire.extrachill.com/news/' === ec_news_wire_resolve_legacy_redirect( '/festival-wire/' ), 'Archive 301s to /news/ once empty.' );
nwr_expect( 'https://wire.extrachill.com/news/page/3/' === ec_news_wire_resolve_legacy_redirect( '/festival-wire/page/3/' ), 'Archive pagination keeps its page.' );
nwr_expect( 'https://wire.extrachill.com/news/' === ec_news_wire_archive_url(), 'Archive links point at /news/ once festival_wire is empty.' );

print "News Wire redirects smoke test passed.\n";

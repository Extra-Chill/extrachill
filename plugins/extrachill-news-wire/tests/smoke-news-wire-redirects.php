<?php
/**
 * Standalone coverage for the wire-site /festival-wire/ → /news/ redirects.
 *
 * Run with: php tests/smoke-news-wire-redirects.php
 *
 * @package ExtraChillNewsWire
 */

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertions, not HTML output.

if ( 'cli' !== PHP_SAPI && 'cli-server' !== PHP_SAPI ) {
	exit;
}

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

if ( 'cli-server' === PHP_SAPI ) {
	function is_singular() { return false; }
	function is_404() { return true; }
	function is_user_logged_in() { return isset( $_COOKIE['nwr_logged_in'] ); }
	function esc_url_raw( $value ) { return $value; }
	function wp_unslash( $value ) { return $value; }
	function wp_parse_url( $value, $component ) { return parse_url( $value, $component ); }
	function home_url( $path ) { return 'https://wire.extrachill.com' . $path; }
	function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
	function wp_safe_redirect( $target, $status ) { header( 'Location: ' . $target, true, $status ); }

	// Simulate the headers queued by WordPress before template_redirect.
	http_response_code( 404 );
	header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
	header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
	header( 'Pragma: no-cache' );
	ec_news_wire_legacy_redirect();
	return;
}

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

// The CLI SAPI does not retain headers. Run this file as a router under the
// PHP HTTP server so the assertion sees the real header()/header_remove() calls.
// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Standalone loopback test server.
$server = proc_open( array( PHP_BINARY, '-S', '127.0.0.1:0', __FILE__ ), array( 2 => array( 'pipe', 'w' ) ), $pipes );
nwr_expect( is_resource( $server ), 'Could not start the PHP HTTP test server.' );
try {
	stream_set_timeout( $pipes[2], 5 );
	$startup = fgets( $pipes[2] );
	nwr_expect( is_string( $startup ) && 1 === preg_match( '#http://127\.0\.0\.1:\d+#', $startup, $address ), 'Could not read the loopback server address.' );

	$context = stream_context_create( array( 'http' => array( 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 5 ) ) );
	$headers = get_headers( $address[0] . '/festival-wire/moved-story/', false, $context );
	nwr_expect( is_array( $headers ) && 1 === preg_match( '#^HTTP/\S+ 301\b#', $headers[0] ), 'Migrated 404 must become a 301.' );
	nwr_expect( in_array( 'Location: https://wire.extrachill.com/news/moved-story/', $headers, true ), '301 must point at the migrated permalink.' );
	nwr_expect( array( 'Cache-Control: public, max-age=600' ) === array_values( preg_grep( '/^Cache-Control:/i', $headers ) ), '301 must replace the no-store policy with a single public cache policy.' );
	nwr_expect( array() === preg_grep( '/^(Expires|Pragma):/i', $headers ), '301 must remove the 404 Expires and Pragma headers.' );

	$missing = get_headers( $address[0] . '/festival-wire/unknown/', false, $context );
	nwr_expect( is_array( $missing ) && 1 === preg_match( '#^HTTP/\S+ 404\b#', $missing[0] ) && 1 === count( preg_grep( '/^Cache-Control: .*no-store/i', $missing ) ), 'Unknown legacy paths must keep the uncacheable 404.' );

	$query = get_headers( $address[0] . '/festival-wire/moved-story/?utm_source=sample', false, $context );
	nwr_expect( is_array( $query ) && in_array( 'Location: https://wire.extrachill.com/news/moved-story/?utm_source=sample', $query, true ), 'Redirects must preserve the original query string.' );
	nwr_expect( 1 === count( preg_grep( '/^Cache-Control: .*no-store/i', $query ) ), 'A query reflected into Location must not be made publicly cacheable.' );

	stream_context_set_option( $context, array( 'http' => array( 'header' => 'Cookie: nwr_logged_in=1' ) ) );
	$logged_in = get_headers( $address[0] . '/festival-wire/moved-story/', false, $context );
	nwr_expect( is_array( $logged_in ) && 1 === preg_match( '#^HTTP/\S+ 301\b#', $logged_in[0] ) && 1 === count( preg_grep( '/^Cache-Control: .*no-store/i', $logged_in ) ), 'Logged-in requests must redirect without becoming publicly cacheable.' );
} finally {
	proc_terminate( $server );
	fclose( $pipes[2] );
	proc_close( $server );
}

print "News Wire redirects smoke test passed.\n";

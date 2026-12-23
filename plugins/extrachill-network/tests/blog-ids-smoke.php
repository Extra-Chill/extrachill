<?php

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['ec_test_site_options'] = array();

function get_site_option( $key, $default = false ) {
	return $GLOBALS['ec_test_site_options'][ $key ] ?? $default;
}

function add_filter( $hook, $callback ) {
	$GLOBALS['ec_blog_ids_test_filters'][ $hook ] = $callback;
}

function apply_filters( $hook, $value, ...$args ) {
	if ( isset( $GLOBALS['ec_blog_ids_test_filters'][ $hook ] ) ) {
		return $GLOBALS['ec_blog_ids_test_filters'][ $hook ]( $value, ...$args );
	}
	return $value;
}

$GLOBALS['ec_blog_ids_test_blog_stack'] = array( 1 );
$GLOBALS['ec_blog_ids_test_switches']   = 0;

function get_current_blog_id() {
	return end( $GLOBALS['ec_blog_ids_test_blog_stack'] );
}

function switch_to_blog( $blog_id ) {
	$GLOBALS['ec_blog_ids_test_blog_stack'][] = (int) $blog_id;
	++$GLOBALS['ec_blog_ids_test_switches'];
	return true;
}

function restore_current_blog() {
	array_pop( $GLOBALS['ec_blog_ids_test_blog_stack'] );
	return true;
}

class WP_Post {
	public $post_type = 'post';
	public $post_status = 'publish';
	public $post_author = '42';
	public $post_title = 'Remote article';
	public $post_name = 'remote-article';
}

function get_post( $post_id ) {
	return 7 === get_current_blog_id() && 19 === $post_id ? new WP_Post() : null;
}

function get_permalink( $post ) {
	return get_home_url( get_current_blog_id(), '/' . $post->post_name . '/' );
}

function get_home_url( $blog_id, $path ) {
	return 'https://site-' . $blog_id . '.example' . $path;
}

function url_to_postid( $url ) {
	return get_home_url( get_current_blog_id(), '/remote-article/' ) === $url ? 19 : 0;
}

function get_the_terms( $post_id, $taxonomy ) {
	return 'category' === $taxonomy && get_post( $post_id ) ? array( (object) array( 'term_id' => 12, 'name' => 'Local category' ) ) : false;
}

function wp_get_attachment_image_url( $id, $size ) {
	return 7 === get_current_blog_id() && 23 === $id && 'large' === $size ? 'https://site-7.example/large.jpg' : false;
}

function get_option( $key ) {
	return 'blog_public' === $key && 7 === get_current_blog_id();
}

function get_bloginfo( $key ) {
	return 'Site ' . get_current_blog_id();
}

require_once dirname( __DIR__ ) . '/inc/core/blog-ids.php';

$assert = static function ( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
};

$assert( 13 === ec_get_blog_id( 'link_pages' ), 'Link Pages must resolve to its dedicated blog.' );
$assert( 13 === ec_get_domain_map()['extrachill.link'], 'The apex Link Pages domain must resolve to its dedicated blog.' );
$assert( 'https://extrachill.link' === ec_get_site_url( 'link_pages' ), 'The canonical Link Pages site URL must use the apex domain.' );

// Link Page storage always resolves to the dedicated Link Pages blog.
$assert( 13 === apply_filters( 'ec_link_page_storage_blog_id', 0 ), 'Link Page storage must resolve to the dedicated blog.' );

// ec_with_blog(): runs on the target blog and returns the callback result.
$seen = ec_with_blog(
	7,
	static function () {
		return get_current_blog_id();
	}
);
$assert( 7 === $seen, 'ec_with_blog() must run the callback on the target blog.' );
$assert( 1 === get_current_blog_id(), 'ec_with_blog() must restore the caller blog.' );
$assert( 1 === $GLOBALS['ec_blog_ids_test_switches'], 'ec_with_blog() must switch exactly once for a foreign blog.' );

// No switch when already on the target blog (or for a non-positive ID).
$GLOBALS['ec_blog_ids_test_switches'] = 0;
$assert( 'same' === ec_with_blog( 1, static fn() => 'same' ), 'ec_with_blog() must return the callback result on the current blog.' );
$assert( 'none' === ec_with_blog( 0, static fn() => 'none' ), 'ec_with_blog() must run the callback in place for a non-positive ID.' );
$assert( 0 === $GLOBALS['ec_blog_ids_test_switches'], 'ec_with_blog() must not switch when already on the target blog.' );

// Restores the caller blog even when the callback throws.
$caught = null;
try {
	ec_with_blog(
		4,
		static function () {
			throw new RuntimeException( 'boom' );
		}
	);
} catch ( RuntimeException $e ) {
	$caught = $e->getMessage();
}
$assert( 'boom' === $caught, 'ec_with_blog() must rethrow callback exceptions.' );
$assert( 1 === get_current_blog_id(), 'ec_with_blog() must restore the caller blog when the callback throws.' );
$assert( array( 1 ) === $GLOBALS['ec_blog_ids_test_blog_stack'], 'ec_with_blog() must leave no switch on the stack.' );

$remote_url = 'https://site-7.example/remote-article/';
$assert( 19 === ec_network_url_to_post_id( 7, $remote_url ), 'URL resolution uses the target site.' );
$assert( 0 === ec_network_url_to_post_id( 1, $remote_url ), 'URL resolution cannot return a post from the wrong site.' );
$assert( null === ec_network_post_summary( 1, 19 ), 'A missing post does not produce a summary.' );
$assert(
	array(
		'post_type'   => 'post',
		'post_status' => 'publish',
		'post_author' => 42,
		'post_title'  => 'Remote article',
		'post_name'   => 'remote-article',
		'url'         => $remote_url,
	) === ec_network_post_summary( 7, 19, true ),
	'The remote summary contains only plain values and a target-site permalink.'
);
$assert( array( 12 => 'Local category' ) === ec_network_post_category_names( 7, 19 ), 'Categories come from the target site.' );
$assert( array() === ec_network_post_category_names( 1, 19 ), 'Missing categories return an empty map.' );
$assert( 'https://site-7.example/large.jpg' === ec_network_attachment_image_url( 7, 23, 'large' ), 'Image size is resolved on the attachment site.' );
$assert( '' === ec_network_attachment_image_url( 1, 23, 'large' ), 'A missing attachment returns an empty URL.' );
$assert( array( 'label' => 'Site 7', 'index_url' => 'https://site-7.example/wp-sitemap.xml' ) === ec_network_sitemap_target( 7 ), 'A public site uses its own label and sitemap URL.' );
$assert( array( 'label' => 'Site 1', 'index_url' => '' ) === ec_network_sitemap_target( 1 ), 'A private site has no sitemap target.' );
$assert( array( 1 ) === $GLOBALS['ec_blog_ids_test_blog_stack'], 'Core readers restore the caller context.' );

fwrite( STDOUT, "Blog ID and core site data checks passed.\n" );

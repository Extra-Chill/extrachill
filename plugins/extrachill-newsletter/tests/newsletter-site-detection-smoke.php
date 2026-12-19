<?php
/**
 * Unit checks for newsletter site detection without extrachill-network loaded.
 *
 * @package ExtraChillNewsletter\Tests
 */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );

function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}
function plugin_dir_url( $file ) {
	return 'https://example.test/wp-content/plugins/extrachill-newsletter/';
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function register_activation_hook( ...$args ) {}
function register_deactivation_hook( ...$args ) {}
function is_multisite() {
	return $GLOBALS['newsletter_test_multisite'];
}
function get_current_blog_id() {
	return $GLOBALS['newsletter_test_current_blog_id'];
}
function get_site_by_path( $domain, $path ) {
	if ( ! is_multisite() || function_exists( 'ec_get_blog_id' ) ) {
		throw new RuntimeException( 'Unexpected fallback site lookup.' );
	}
	if ( 'newsletter.extrachill.com' !== $domain || '/' !== $path ) {
		throw new RuntimeException( 'Lookup did not use the canonical newsletter site.' );
	}
	return $GLOBALS['newsletter_test_site'];
}

require_once dirname( __DIR__ ) . '/extrachill-newsletter.php';

$check = static function ( $expected, $label ) {
	if ( $expected !== is_newsletter_site() ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS: ' . $label . "\n";
};

if ( function_exists( 'ec_get_blog_id' ) ) {
	throw new RuntimeException( 'The network helper must not be loaded for the fallback checks.' );
}

$GLOBALS['newsletter_test_multisite']       = true;
$GLOBALS['newsletter_test_current_blog_id'] = 9;
$GLOBALS['newsletter_test_site']            = null;
$check( false, 'Missing network helper and unresolved site return false.' );

$GLOBALS['newsletter_test_site'] = (object) array( 'blog_id' => '23' );
$check( false, 'Resolved newsletter site does not match a different current blog.' );

$GLOBALS['newsletter_test_current_blog_id'] = 23;
$check( true, 'Multisite lookup recognizes the newsletter site with a string blog ID.' );

$GLOBALS['newsletter_test_multisite'] = false;
$check( false, 'Single-site installs without the helper do not attempt the fallback lookup.' );

// Simulate the network plugin loading after the first calls.
if ( ! function_exists( 'ec_get_blog_id' ) ) {
	function ec_get_blog_id( $key ) {
		return 'newsletter' === $key ? 42 : null;
	}
}

$GLOBALS['newsletter_test_multisite'] = true;
$check( false, 'The fallback site is not recognized once the network helper is available.' );

$GLOBALS['newsletter_test_current_blog_id'] = 42;
$check( true, 'The network helper takes precedence once loaded.' );

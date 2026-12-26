<?php
/**
 * Fixture: load the plugin, then activate it, without WordPress.
 *
 * Runs in its own PHP process and prints what loading defined and hooked, and
 * what activation did, as JSON.
 *
 * @package ExtraChillLinkPages
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['state'] = array(
	'post_types'    => array(),
	'registrations' => 0,
	'flushes'       => 0,
	'hooks'         => array(),
);
require_once dirname( __DIR__ ) . '/support/class-wp-error.php';
function is_wp_error( $value ) {
	return $value instanceof WP_Error; }
function plugin_dir_path( $file ) {
	return dirname( $file ) . '/'; }
function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file ); }
function add_action( $hook, $callback, $priority = 10 ) {
	if ( is_string( $callback ) ) {
		$GLOBALS['state']['hooks'][] = array( $hook, $callback, $priority );
	}
}
function add_filter( $hook, $callback, $priority = 10 ) {
	add_action( $hook, $callback, $priority ); }
function do_action() {}
function did_action() {
	return 1; }
function register_activation_hook( $file, $callback ) {
	$GLOBALS['activate'] = $callback; }
function register_deactivation_hook( $file, $callback ) {
	$GLOBALS['deactivate'] = $callback; }
function post_type_exists( $type ) {
	return isset( $GLOBALS['state']['post_types'][ $type ] ); }
function register_post_type( $type, $args ) {
	$GLOBALS['state']['post_types'][ $type ] = $args;
	++$GLOBALS['state']['registrations']; }
function flush_rewrite_rules() {
	++$GLOBALS['state']['flushes']; }
function is_multisite() {
	return false; }
function esc_html( $value ) {
	return $value; }
function wp_die( $message ) {
	throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test exception, never rendered.
}
function get_site_option( $key, $default_value = false ) {
	return $default_value; }
function update_site_option() {
	return true; }
function get_current_blog_id() {
	return 1; }
function get_main_site_id() {
	return 1; }
function get_site( $id ) {
	return (object) array( 'blog_id' => $id ); }
function apply_filters( $hook, $value ) {
	return $value; }
function switch_to_blog() {
	return true; }
function restore_current_blog() {
	return true; }
function __( $text ) {
	return $text; }
function _x( $text ) {
	return $text; }

require_once dirname( __DIR__, 2 ) . '/extrachill-link-pages.php';
$functions = array_values( preg_grep( '/^(ec|extrachill)_/', get_defined_functions()['user'] ) );
$hooks     = $GLOBALS['state']['hooks'];
call_user_func( $GLOBALS['activate'], false );
echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone process; WordPress is not loaded.
	array(
		'functions'     => $functions,
		'hooks'         => $hooks,
		'engine'        => class_exists( 'ExtraChill\\LinkPages\\Owned_Link_Pages', false ),
		'activate'      => $GLOBALS['activate'],
		'deactivate'    => $GLOBALS['deactivate'],
		'validation'    => ec_validate_link_pages_runtime(),
		'ready'         => ec_link_pages_runtime_ready(),
		'error'         => isset( $GLOBALS['ec_link_pages_runtime_error'] ),
		'registrations' => $GLOBALS['state']['registrations'],
		'flushes'       => $GLOBALS['state']['flushes'],
	)
);

<?php
/**
 * Fixture: storage blog resolution before any network configuration exists.
 *
 * Runs in its own PHP process and prints the result as JSON. STORAGE_BLOG_ID
 * boots a multisite with sites 1 and 4 and that EC_LINK_PAGE_STORAGE_BLOG_ID;
 * without it the fixture is a single site, where get_site() does not exist.
 *
 * @package ExtraChillLinkPages
 */

define( 'ABSPATH', __DIR__ . '/' );
$configured = getenv( 'STORAGE_BLOG_ID' );
if ( false !== $configured ) {
	define( 'EC_LINK_PAGE_STORAGE_BLOG_ID', (int) $configured );
	function get_site( $id ) {
		return in_array( $id, array( 1, 4 ), true ) ? (object) array( 'blog_id' => $id ) : null; }
}
$GLOBALS['post_types'] = array();
function is_multisite() {
	return defined( 'EC_LINK_PAGE_STORAGE_BLOG_ID' ); }
function get_current_blog_id() {
	return 1; }
function post_type_exists( $type ) {
	return in_array( $type, $GLOBALS['post_types'], true ); }
function register_post_type( $type ) {
	$GLOBALS['post_types'][] = $type; }
function is_wp_error() {
	return false; }
function __( $text ) {
	return $text; }
function _x( $text ) {
	return $text; }

require_once dirname( __DIR__, 2 ) . '/inc/post-type.php';
ec_register_link_page_post_type();
$validated = array();
foreach ( array( 1, 4, 0, -3 ) as $candidate ) {
	$validated[ $candidate ] = ec_validate_link_page_storage_blog_id( $candidate );
}
echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- standalone process; WordPress is not loaded.
	array(
		'has_get_site'    => function_exists( 'get_site' ),
		'storage_blog_id' => ec_get_link_page_storage_blog_id(),
		'validated'       => $validated,
		'post_types'      => $GLOBALS['post_types'],
	)
);

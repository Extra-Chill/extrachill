<?php
/**
 * Standalone public Link Page shell.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

$link_page = get_queried_object();
if ( ! $link_page || empty( $link_page->ID ) || ec_link_page_post_type( get_current_blog_id() ) !== ( $link_page->post_type ?? null ) ) {
	status_header( 404 );
	return;
}
$link_page_id = (int) $link_page->ID;
$data         = ec_read_link_page_persistence( $link_page_id );
$projection   = ec_get_link_page_public_projection(
	$link_page_id,
	array(
		'method' => sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ),
		'host'   => sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ),
		'uri'    => sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ),
	)
);
if ( is_wp_error( $data ) || is_wp_error( $projection ) ) {
	$runtime_error = is_wp_error( $projection ) ? $projection : $data;
	$error_data    = $runtime_error->get_error_data();
	$not_found     = is_array( $error_data ) && 404 === (int) ( $error_data['status'] ?? 0 );
	status_header( $not_found ? 404 : 500 );
	return;
}
$projection = ec_prepare_link_page_public_render( $projection, $data );
if ( is_wp_error( $projection ) ) {
	status_header( 500 );
	return;
}
ec_enqueue_link_page_feature_assets( $projection );
$is_editor_preview = false;
require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/link-page-document.php';

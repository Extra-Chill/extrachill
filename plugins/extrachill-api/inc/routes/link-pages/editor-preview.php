<?php
/**
 * POST /wp-json/extrachill/v1/link-pages/editor-preview
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

/** Register the read-only draft rendering endpoint. */
function extrachill_api_register_link_page_editor_preview_route() {
	register_rest_route(
		'extrachill/v1',
		'/link-pages/editor-preview',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => 'is_user_logged_in',
			'callback'            => 'extrachill_api_link_page_editor_preview_handler',
		)
	);
}
add_action( 'extrachill_api_register_routes', 'extrachill_api_register_link_page_editor_preview_route' );

/** Forward the draft to the Link Pages ability and keep private HTML out of caches. */
function extrachill_api_link_page_editor_preview_handler( WP_REST_Request $request ) {
	$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/render-link-page-draft' ) : null;
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', 'extrachill-link-pages is required.', array( 'status' => 500 ) );
	}
	$result = $ability->execute( $request->get_json_params() );
	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		if ( ! is_array( $data ) || empty( $data['status'] ) ) {
			$result->add_data( array( 'status' => 400 ) );
		}
		return $result;
	}
	$response = rest_ensure_response( $result );
	$response->header( 'Cache-Control', 'private, no-store' );
	return $response;
}

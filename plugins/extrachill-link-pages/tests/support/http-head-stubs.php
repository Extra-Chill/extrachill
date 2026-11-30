<?php
/**
 * Minimal WordPress HTTP HEAD stubs backed by $GLOBALS['ec_test']['head'].
 *
 * Queue responses as `$GLOBALS['ec_test']['head'][ $url ] = array( 'status' => 302, 'location' => '…' )`.
 * Unqueued URLs answer 200. Each request is recorded in `head_calls`.
 *
 * @package ExtraChillLinkPages
 */

if ( ! function_exists( 'wp_safe_remote_head' ) ) {
	function wp_safe_remote_head( $url, $args = array() ) {
		$GLOBALS['ec_test']['head_calls'][] = array( $url, $args );
		$response                           = $GLOBALS['ec_test']['head'][ $url ] ?? array( 'status' => 200 );
		if ( $response instanceof WP_Error ) {
			return $response;
		}
		return array(
			'response' => array( 'code' => $response['status'] ),
			'headers'  => isset( $response['location'] ) ? array( 'location' => $response['location'] ) : array(),
		);
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : '';
	}
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, $header ) {
		return is_array( $response ) ? ( $response['headers'][ strtolower( $header ) ] ?? '' ) : '';
	}
}

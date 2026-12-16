<?php
/** Test-only REST endpoint; mount only in the loopback smoke test. */
add_action( 'rest_api_init', static function () {
	if ( 'events.example.test' !== $_SERVER['HTTP_HOST'] ) {
		return;
	}
	register_rest_route( 'rig-test/v1', '/marker', array(
		'methods'             => 'POST',
		'permission_callback' => static function ( WP_REST_Request $request ) {
			return '127.0.0.1' === $_SERVER['REMOTE_ADDR'] && 'fixture-secret' === $request->get_header( 'X-Rig-Test' );
		},
		'callback'            => static function ( WP_REST_Request $request ) {
			if ( 'abort' === $request->get_query_params()['q'] ) {
				exit( 1 );
			}
			$marker = $request->get_json_params()['marker'];
			update_option( 'rig_loopback_marker', $marker );
			return new WP_REST_Response( array(
				'blog_id' => get_current_blog_id(),
				'marker'  => $marker,
				'query'   => $request->get_query_params()['q'],
				'parent'  => get_site_option( 'rig_loopback_parent' ),
			), 201, array( 'X-Rig-Test' => 'child' ) );
		},
	) );
} );

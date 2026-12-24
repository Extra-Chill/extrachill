<?php
/** Test-only write endpoint; mount only in the loopback smoke test. */

/** Insert $count rows, reading between writes. Returns every reported error. */
function ec_rig_test_write( $token, $count ) {
	global $wpdb;
	$pdo = $wpdb->dbh->get_connection()->get_pdo();
	$pdo->setAttribute( Pdo\Sqlite::ATTR_EXTENDED_RESULT_CODES, true );
	$wpdb->suppress_errors( true );
	$errors = array();
	for ( $i = 0; $i < $count; $i++ ) {
		foreach ( array( 'write', 'read' ) as $kind ) {
			if ( 'write' === $kind ) {
				$wpdb->insert( 'rig_writes', array( 'token' => "$token:$i" ) );
			} else {
				$wpdb->get_var( 'SELECT COUNT(*) FROM rig_writes' );
			}
			if ( '' !== $wpdb->last_error ) {
				preg_match( '/SQLSTATE[^<\n]+/', $wpdb->last_error, $match );
				$errors[] = "$kind $token:$i " . ( $match[0] ?? $wpdb->last_error );
			}
		}
	}
	return $errors;
}

add_action( 'rest_api_init', static function () {
	register_rest_route( 'rig-test/v1', '/write', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function ( WP_REST_Request $request ) {
			$token  = $request['token'];
			$depth  = (int) $request['depth'];
			$result = array( 'pids' => array( getmypid() ), 'tokens' => array( $token ), 'errors' => ec_rig_test_write( $token, 10 ) );
			if ( $depth > 0 ) {
				// The child writes while this request waits for it.
				$response = wp_remote_post( 'http://127.0.0.1/wp-json/rig-test/v1/write', array(
					'timeout' => 60,
					'headers' => array( 'Host' => 'events.example.test', 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( array( 'token' => "$token.child", 'depth' => $depth - 1 ) ),
				) );
				$child = is_wp_error( $response ) ? null : json_decode( $response['body'], true );
				if ( ! isset( $child['pids'] ) ) {
					$child = array( 'pids' => array(), 'tokens' => array(), 'errors' => array( "loopback $token failed: " . ( is_wp_error( $response ) ? $response->get_error_message() : substr( $response['body'], 0, 300 ) ) ) );
				}
				$result             = array_merge_recursive( $result, $child );
				$result['tokens'][] = "$token.after";
				$result['errors']   = array_merge( $result['errors'], ec_rig_test_write( "$token.after", 10 ) );
			}
			return $result;
		},
	) );
} );

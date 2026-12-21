<?php
/**
 * Record failed sandbox loopback replies for grading.
 *
 * The rig bridge (compat/loopback.php, #2572) serves 127.0.0.1 REST requests.
 * This observer runs after it and only records failures; it never sends.
 */
if ( defined( 'EC_JOURNEY_LOOPBACK_OBSERVER' ) ) {
	return;
}
define( 'EC_JOURNEY_LOOPBACK_OBSERVER', true );

add_action( 'muplugins_loaded', static function () {
	add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
		if ( false === $pre || '127.0.0.1' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
			return $pre;
		}
		$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ), CASE_LOWER );
		$entry   = array(
			'host'   => (string) ( $headers['host'] ?? '' ),
			'path'   => (string) wp_parse_url( $url, PHP_URL_PATH ),
			'method' => strtoupper( (string) ( $args['method'] ?? 'GET' ) ),
		);
		if ( is_wp_error( $pre ) ) {
			$entry += array( 'status' => 0, 'code' => $pre->get_error_code() );
		} else {
			$status = (int) wp_remote_retrieve_response_code( $pre );
			if ( $status < 400 ) {
				return $pre;
			}
			$entry += array( 'status' => $status, 'code' => json_decode( (string) wp_remote_retrieve_body( $pre ), true )['code'] ?? '' );
		}
		$log   = get_site_option( 'ticket_night_loopback_errors', array() );
		$log[] = $entry;
		update_site_option( 'ticket_night_loopback_errors', $log );
		return $pre;
	}, PHP_INT_MAX, 3 );
} );

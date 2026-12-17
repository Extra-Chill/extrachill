<?php
/** Disposable ticket-night transport; remove when the rig owns #2572. */
function ticket_night_loopback( $pre, array $args, string $url ) {
	$parts = wp_parse_url( $url );
	if ( '127.0.0.1' !== ( $parts['host'] ?? '' ) ) {
		return $pre;
	}
	$deny = new WP_Error( 'ticket_night_bridge_denied', 'Unexpected sandbox loopback request.' );
	$headers = array_change_key_case( (array) $args['headers'], CASE_LOWER );
	$host = $headers['host'] ?? '';
	$path = $parts['path'] ?? '';
	$method = strtoupper( $args['method'] );
	$depth = (int) ( $GLOBALS['ticket_night_bridge_depth'] ?? 0 );
	$abilities = array(
		'events.extrachill.com' => 'get-event-ticket-offer|get-commerce-seller|get-ticket-order-status|record-checkout-ticket-sales|issue-ticket-passes|revoke-ticket-passes|restore-ticket-passes|notify-commerce-seller|resend-ticket-pass-emails',
		'shop.extrachill.com'   => 'shop-stripe-status|get-event-ticket-holds|get-event-ticket-order-report|refund-ticket-order|refund-event-ticket-orders',
	);
	$shop_rest = 'shop.extrachill.com' === $host && 'POST' === $method && '/wp-json/extrachill/v1/shop/stripe-webhook' === $path;
	if ( 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['port'] ) || isset( $parts['user'] ) || $depth >= 4
		|| ! in_array( $method, array( 'GET', 'POST', 'DELETE' ), true )
		|| ! ( $shop_rest || ( isset( $abilities[ $host ] ) && preg_match( '#^/wp-json/wp-abilities/v1/abilities/extrachill/(?:' . $abilities[ $host ] . ')/run/?$#D', $path ) ) ) ) {
		return $deny;
	}

	$packet = array(
		'root' => ABSPATH, 'depth' => $depth + 1, 'host' => $host,
		'path' => $path, 'method' => $method, 'query' => $parts['query'] ?? '',
		'headers' => $headers, 'body' => (string) ( $args['body'] ?? '' ),
	);
	$input = tempnam( sys_get_temp_dir(), 'ticket-night-' );
	if ( false === $input ) {
		return new WP_Error( 'ticket_night_bridge_unavailable', 'Could not stage the child PHP request.' );
	}
	try {
		if ( ! function_exists( 'proc_open' ) || ! file_put_contents( $input, wp_json_encode( $packet ) ) ) {
			return new WP_Error( 'ticket_night_bridge_unavailable', 'Child PHP request is unavailable.' );
		}
		// argv contains only our fixed script and the private temporary file path.
		// Playground's proc_open pipe can return before a slow child writes, so the
		// child writes its reply to a private file read after it exits.
		$child = proc_open( array( 'php', __FILE__, $input ), array( 1 => array( 'file', $input . '.stdout', 'w' ), 2 => array( 'file', $input . '.stderr', 'w' ) ), $pipes );
		if ( ! is_resource( $child ) ) {
			return new WP_Error( 'ticket_night_bridge_unavailable', 'Could not start child PHP.' );
		}
		// proc_close waits for the child; WordPress's own HTTP timeout does not apply here.
		$timed_out = false;
		$exit = proc_close( $child );
		$output = (string) @file_get_contents( $input . '.reply' );
		// The child has an independent object cache but writes the same database.
		wp_cache_flush_runtime();
		$reply = json_decode( (string) $output, true );
		if ( $timed_out || 0 !== $exit || ! isset( $reply['response']['code'], $reply['body'] ) ) {
			// Keep the child's failure visible to the grade; the request never falls back to the network.
			$errors = get_site_option( 'ticket_night_loopback_errors', array() );
			$errors[] = array( 'host' => $host, 'path' => $path, 'method' => $method, 'status' => 0, 'code' => 'child_failed', 'exit' => $exit, 'timed_out' => $timed_out, 'reply' => substr( (string) $output, -600 ), 'stdout' => substr( (string) @file_get_contents( $input . '.stdout' ), -600 ), 'stderr' => substr( (string) @file_get_contents( $input . '.stderr' ), -1500 ) );
			update_site_option( 'ticket_night_loopback_errors', array_slice( $errors, -150 ) );
			return new WP_Error( 'ticket_night_bridge_unavailable', 'Child PHP did not return a REST response.' );
		}
		if ( $reply['response']['code'] >= 400 ) {
			// Capture the exact downstream method error, not just the outer webhook status.
			$errors = get_site_option( 'ticket_night_loopback_errors', array() );
			$errors[] = array( 'host' => $host, 'path' => $path, 'method' => $method, 'status' => $reply['response']['code'], 'code' => json_decode( $reply['body'], true )['code'] ?? '' );
			update_site_option( 'ticket_night_loopback_errors', array_slice( $errors, -150 ) );
		}
		return $reply;
	} finally {
		unlink( $input );
		foreach ( array( '.stdout', '.stderr', '.reply' ) as $suffix ) {
			if ( is_file( $input . $suffix ) ) {
				unlink( $input . $suffix );
			}
		}
	}
}

if ( defined( 'ABSPATH' ) ) {
	add_filter( 'pre_http_request', 'ticket_night_loopback', PHP_INT_MAX, 3 );
	return;
}

// Child invocation by proc_open only. WordPress loads mu-plugins via require_once,
// so register the transport as a preinitialized hook before boot.
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 1 );
}
$packet = json_decode( (string) file_get_contents( $argv[1] ), true, 32, JSON_THROW_ON_ERROR );
$GLOBALS['ticket_night_bridge_depth'] = $packet['depth'];
$GLOBALS['ticket_night_reply_file'] = $argv[1] . '.reply';
$_SERVER = array_merge( $_SERVER, array(
	'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $packet['host'], 'SERVER_NAME' => $packet['host'],
	'HTTPS' => 'on', 'SERVER_PORT' => '443', 'REQUEST_METHOD' => $packet['method'],
	'REQUEST_URI' => $packet['path'] . ( '' !== $packet['query'] ? '?' . $packet['query'] : '' ),
	'QUERY_STRING' => $packet['query'], 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php',
) );
foreach ( $packet['headers'] as $name => $value ) {
	$key = strtoupper( str_replace( '-', '_', $name ) );
	if ( ! in_array( $key, array( 'HOST', 'CONTENT_TYPE', 'CONTENT_LENGTH', 'COOKIE', 'AUTHORIZATION', 'STRIPE_SIGNATURE', 'X_WP_NONCE' ), true ) && ! str_starts_with( $key, 'X_EC_' ) ) {
		continue;
	}
	$_SERVER[ 'HTTP_' . $key ] = $value;
	if ( in_array( $key, array( 'CONTENT_TYPE', 'CONTENT_LENGTH' ), true ) ) {
		$_SERVER[ $key ] = $value;
	}
}
parse_str( $packet['query'], $_GET );
parse_str( str_replace( '; ', '&', $packet['headers']['cookie'] ?? '' ), $_COOKIE );
$_REQUEST = $_GET;
$GLOBALS['HTTP_RAW_POST_DATA'] = $packet['body'];
register_shutdown_function( static function () {
	// Diagnostics for a child that exits without a REST response; stdout carries only the reply.
	$trace = array( 'error' => error_get_last(), 'headers' => headers_list(), 'ob' => ob_get_level(), 'served' => ! empty( $GLOBALS['ticket_night_served'] ), 'blog' => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : null, 'actions' => array() );
	foreach ( array( 'muplugins_loaded', 'plugins_loaded', 'init', 'wp_loaded', 'parse_request', 'rest_api_init', 'wp_abilities_api_init' ) as $hook ) {
		$trace['actions'][ $hook ] = function_exists( 'did_action' ) ? did_action( $hook ) : null;
	}
	if ( empty( $GLOBALS['ticket_night_served'] ) ) {
		$buffer = '';
		while ( ob_get_level() > 0 ) {
			$buffer = ob_get_clean() . $buffer;
		}
		$trace['buffer'] = substr( $buffer, 0, 800 );
		$trace['bt'] = $GLOBALS['ticket_night_exit_bt'] ?? null;
	}
	fwrite( STDERR, (string) json_encode( $trace, JSON_PARTIAL_OUTPUT_ON_ERROR ) );
} );
ob_start();
define( 'REST_REQUEST', true );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => 'ticket_night_loopback', 'accepted_args' => 3 );
require $packet['root'] . 'wp-load.php';
add_filter( 'rest_pre_serve_request', static function ( $served, WP_REST_Response $response, WP_REST_Request $request, WP_REST_Server $server ) {
	$GLOBALS['ticket_night_served'] = true;
	// Write the envelope straight to the parent pipe; an unencodable reply fails loudly.
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	$data = $server->response_to_data( $response, false );
	$body = wp_json_encode( $data );
	$headers = array_map( static fn( $value ) => is_scalar( $value ) ? (string) $value : wp_json_encode( $value ), $response->get_headers() );
	$envelope = false === $body ? false : wp_json_encode( array(
		'response' => array( 'code' => $response->get_status(), 'message' => get_status_header_desc( $response->get_status() ) ),
		'headers' => $headers, 'body' => $body, 'cookies' => array(), 'filename' => null,
	) );
	if ( false === $envelope ) {
		fwrite( STDERR, 'ticket-night envelope encoding failed: ' . json_last_error_msg() . ' ' . substr( print_r( $data, true ), 0, 1500 ) );
		exit( 3 );
	}
	file_put_contents( $GLOBALS['ticket_night_reply_file'], $envelope );
	return true;
}, PHP_INT_MAX, 4 );
$bridge_route = substr( $packet['path'], strlen( '/wp-json' ) );
rest_get_server()->serve_request( $bridge_route );
<?php
/**
 * Playground CLI entry point for the rig's loopback bridge. Boot WordPress
 * as the destination site before running the normal REST serving cycle.
 */

if ( 'cli' !== PHP_SAPI || 2 !== ( $argc ?? 0 ) ) {
	exit( 1 );
}
$request = json_decode( file_get_contents( $argv[1] ), true, 512, JSON_THROW_ON_ERROR );
$host    = $request['host'];
$https   = 'https' === $request['scheme'];
$query   = $request['query'];

$_SERVER['HTTP_HOST']       = $host;
$_SERVER['SERVER_NAME']      = $host;
$_SERVER['REMOTE_ADDR']      = '127.0.0.1';
$_SERVER['HTTPS']            = $https ? 'on' : 'off';
$_SERVER['SERVER_PORT']      = $https ? '443' : '80';
$_SERVER['SERVER_PROTOCOL']  = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD']   = $request['method'];
$_SERVER['REQUEST_URI']      = $request['path'] . ( '' === $query ? '' : '?' . $query );
$_SERVER['QUERY_STRING']     = $query;
$_SERVER['SCRIPT_NAME']      = '/index.php';
$_SERVER['PHP_SELF']         = '/index.php';
$_SERVER['SCRIPT_FILENAME']  = '/wordpress/index.php';
$GLOBALS['HTTP_RAW_POST_DATA'] = $request['body'];
parse_str( $query, $_GET );
$_POST = $_COOKIE = $_FILES = array();

foreach ( $request['headers'] as $name => $value ) {
	if ( 'host' === $name ) {
		continue;
	}
	$key = strtoupper( str_replace( '-', '_', $name ) );
	$_SERVER[ in_array( $key, array( 'CONTENT_TYPE', 'CONTENT_LENGTH' ), true ) ? $key : 'HTTP_' . $key ] = $value;
}
foreach ( explode( ';', $request['headers']['cookie'] ?? '' ) as $cookie ) {
	$pair = explode( '=', trim( $cookie ), 2 );
	if ( 2 === count( $pair ) && '' !== $pair[0] && ! isset( $_COOKIE[ $pair[0] ] ) ) {
		$_COOKIE[ $pair[0] ] = rawurldecode( $pair[1] );
	}
}

// Do not include bootstrap notices in the REST body or response envelope.
ob_start();
define( 'EC_RIG_LOOPBACK_DEPTH', $request['depth'] );
require '/wordpress/wp-load.php';
ob_end_clean();
if ( get_current_blog_id() !== $request['blog_id'] ) {
	exit( 1 );
}

define( 'REST_REQUEST', true );
// CLI does not expose the SAPI headers via headers_list(). Capture what the
// REST server sends while leaving authentication and response hooks intact.
class EC_Rig_Loopback_REST_Server extends WP_REST_Server {
	public $response_code = 200;
	public $response_headers = array();

	protected function set_status( $code ) {
		$this->response_code = (int) $code;
		parent::set_status( $code );
	}

	public function send_header( $key, $value ) {
		$this->response_headers[ strtolower( $key ) ] = $value;
		parent::send_header( $key, $value );
	}

	public function remove_header( $key ) {
		unset( $this->response_headers[ strtolower( $key ) ] );
		parent::remove_header( $key );
	}
}
add_filter( 'wp_rest_server_class', static function () { return EC_Rig_Loopback_REST_Server::class; }, PHP_INT_MAX );

ob_start();
$server = rest_get_server();
if ( ! $server instanceof EC_Rig_Loopback_REST_Server ) {
	exit( 1 );
}
$server->serve_request( substr( $request['path'], strlen( '/wp-json' ) ) ?: '/' );
$body = ob_get_clean();
// Reply through a file: the Playground CLI can drop a child's stdout pipe.
$reply = json_encode( array(
	'code'    => $server->response_code,
	'headers' => $server->response_headers,
	'body'    => base64_encode( $body ),
), JSON_THROW_ON_ERROR );
if ( strlen( $reply ) !== file_put_contents( $argv[1] . '.reply', $reply ) ) {
	exit( 1 );
}

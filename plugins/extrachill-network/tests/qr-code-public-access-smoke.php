<?php
/** Standalone public QR access contract: php tests/qr-code-public-access-smoke.php. */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
$GLOBALS['qr_user'] = 0;
$GLOBALS['qr_transients'] = array();

class WP_Error {
	public function __construct( public $code, public $message, public $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_data() { return $this->data; }
}
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function wp_unslash( $value ) { return $value; }
function get_current_user_id() { return $GLOBALS['qr_user']; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function absint( $value ) { return abs( (int) $value ); }
function did_action( $hook ) { return 0; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_temp_dir() { return rtrim( sys_get_temp_dir(), '/' ) . '/'; }
function get_transient( $key ) {
	$entry = $GLOBALS['qr_transients'][ $key ] ?? null;
	return $entry && $entry['until'] > time() ? $entry['value'] : false;
}
function set_transient( $key, $value, $ttl ) {
	$GLOBALS['qr_transients'][ $key ] = array( 'value' => $value, 'until' => time() + $ttl );
	return true;
}
function check( $condition, $message ) {
	echo ( $condition ? 'PASS' : 'FAIL' ) . ': ' . $message . PHP_EOL;
	if ( ! $condition ) { exit( 1 ); }
}

require dirname( __DIR__ ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/inc/Abilities/QRCodeAbility.php';
$ability = new ExtraChillNetwork\Abilities\QRCodeAbility();
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
check( $ability->check_permission(), 'anonymous allowed' );
$result = $ability->execute( array( 'url' => 'https://example.com', 'size' => 100 ) );
check( is_array( $result ) && $result['mime_type'] === 'image/png', 'anonymous generates real PNG' );
foreach ( array( '', 'not a url', 'ftp://example.com', 'javascript:alert(1)', 'data:text/plain,test', '//example.com' ) as $url ) {
	$result = $ability->execute( array( 'url' => $url ) );
	check( is_wp_error( $result ) && $result->get_error_data()['status'] === 400, 'reject invalid/non-http URL: ' . $url );
}
check( is_wp_error( $ability->execute( array( 'url' => 'https://example.com/' . str_repeat( 'x', 2048 ) ) ) ), 'URL length bounded' );
for ( $i = 1; $i < 30; ++$i ) {
	check( is_array( $ability->execute( array( 'url' => 'http://example.com', 'size' => 100 ) ) ), 'within IP limit: ' . ( $i + 1 ) );
}
$result = $ability->execute( array( 'url' => 'https://example.com' ) );
check( is_wp_error( $result ) && $result->get_error_data()['status'] === 429, '31st request returns 429' );
$GLOBALS['qr_user'] = 42;
check( $ability->check_permission(), 'logged-in allowed' );
check( is_wp_error( $ability->execute( array( 'url' => 'https://example.com' ) ) ), 'login does not bypass IP quota' );
$GLOBALS['qr_transients'] = array();
for ( $i = 0; $i < 30; ++$i ) {
	$_SERVER['REMOTE_ADDR'] = '192.0.2.' . ( $i + 2 );
	check( is_array( $ability->execute( array( 'url' => 'https://example.com', 'size' => 100 ) ) ), 'logged-in/Studio response compatible' );
}
$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
$result = $ability->execute( array( 'url' => 'https://example.com' ) );
check( is_wp_error( $result ) && $result->get_error_data()['status'] === 429, 'per-user limit survives IP changes' );
foreach ( $GLOBALS['qr_transients'] as &$entry ) {
	$entry['value']['expires'] = time() - 1;
}
unset( $entry );
check( is_array( $ability->execute( array( 'url' => 'https://example.com', 'size' => 100 ) ) ), 'expired window resets' );
// Operator automation stays unthrottled once this request is a WP-CLI run.
$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
define( 'WP_CLI', true );
for ( $i = 0; $i < 35; ++$i ) {
	$result = $ability->execute( array( 'url' => 'https://example.com', 'size' => 100 ) );
}
check( is_array( $result ), 'WP-CLI is not rate limited' );
// Poster QR filter runs in REST/ability context where wp-admin/includes/file.php is absent.
check( ! function_exists( 'wp_tempnam' ), 'wp_tempnam not preloaded' );
$path = $ability->provide_poster_qr_image( null, 'https://example.com', 190 );
check( is_string( $path ) && is_readable( $path ), 'poster QR filter returns readable temp path without wp_tempnam' );
$info = getimagesize( $path );
check( is_array( $info ) && 'image/png' === $info['mime'] && $info[0] >= 600, 'poster QR temp file is a PNG of at least 600px' );
unlink( $path );
echo "PASS: public QR access smoke complete\n";

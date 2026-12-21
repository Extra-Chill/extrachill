<?php
/**
 * WP Codebox only: never let WordPress HTTP API loopback requests use the
 * network transport. Codebox's mapped-domain fence checks the URL host,
 * not the virtual Host header used by Extra Chill's cross-site transport.
 */

function ec_rig_is_loopback_host( $host ) {
	$host = strtolower( rtrim( $host, '.' ) );
	if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
		return true;
	}

	$ip = @inet_pton( trim( $host, '[]' ) );
	if ( false === $ip ) {
		// Reject ambiguous numeric spellings, e.g. short or integer IPv4.
		return (bool) preg_match( '/^(?:[0-9]+|0x[0-9a-f]+)(?:\.(?:[0-9]+|0x[0-9a-f]+))*$/D', $host );
	}
	if ( str_starts_with( $ip, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
		$ip = substr( $ip, 12 );
	}
	return "\0\0\0\0" === $ip || ( 4 === strlen( $ip ) && "\x7f" === $ip[0] )
		|| inet_pton( '::1' ) === $ip || inet_pton( '::' ) === $ip;
}

function ec_rig_loopback_request( $preempt, $args, $url ) {
	$parts = wp_parse_url( $url );
	if ( false !== $preempt || ! ec_rig_is_loopback_host( rawurldecode( $parts['host'] ?? '' ) ) ) {
		return $preempt;
	}

	$blocked = new WP_Error( 'ec_rig_loopback_blocked', 'The rig only bridges blocking 127.0.0.1 REST requests to a sandbox site.' );
	$path    = $parts['path'] ?? '';
	$scheme  = $parts['scheme'] ?? '';
	$depth   = defined( 'EC_RIG_LOOPBACK_DEPTH' ) ? EC_RIG_LOOPBACK_DEPTH : 0;
	if ( '127.0.0.1' !== $parts['host'] || ! in_array( $scheme, array( 'http', 'https' ), true )
		|| isset( $parts['user'] ) || isset( $parts['pass'] )
		|| ( isset( $parts['port'] ) && ( 'https' === $scheme ? 443 : 80 ) !== $parts['port'] )
		|| ! preg_match( '#^/wp-json(?:/|$)#', $path ) || empty( $args['blocking'] ) || ! empty( $args['stream'] )
		|| ! is_array( $args['headers'] ) || ! empty( $args['reject_unsafe_urls'] )
		|| ! is_multisite() || $depth >= 4 ) {
		return $blocked;
	}

	$headers = array();
	foreach ( $args['headers'] as $key => $value ) {
		if ( ! is_string( $key ) || ! is_string( $value ) || ! preg_match( '/^[a-z0-9-]+$/iD', $key )
			|| preg_match( '/[\r\n\x00]/', $value ) || isset( $headers[ strtolower( $key ) ] ) ) {
			return $blocked;
		}
		$headers[ strtolower( $key ) ] = $value;
	}
	$host = strtolower( $headers['host'] ?? '' );
	$site = $host ? get_site_by_path( $host, '/', 1 ) : null;
	if ( ! $site || $host !== $site->domain || '/' !== $site->path || get_current_network_id() !== (int) $site->network_id
		|| $site->archived || $site->spam || $site->deleted ) {
		// WP_Site exposes these flags as strings ('0' or '1').
		return $blocked;
	}

	$body = $args['body'] ?? '';
	if ( ! is_string( $body ) || ! preg_match( '/^[A-Z]+$/D', $args['method'] ) || ! empty( $args['cookies'] ) ) {
		return $blocked;
	}

	return ec_rig_run_loopback_child( array(
		'host'    => $host,
		'blog_id' => (int) $site->blog_id,
		'method'  => $args['method'],
		'scheme'  => $scheme,
		'path'    => $path,
		'query'   => $parts['query'] ?? '',
		'headers' => $headers,
		'body'    => $body,
		'depth'   => $depth + 1,
	) );
}
add_filter( 'pre_http_request', 'ec_rig_loopback_request', PHP_INT_MAX, 3 );

// Requests follows redirects internally, without re-running pre_http_request.
add_action( 'requests-requests.before_redirect', static function ( $location ) {
	$host = rawurldecode( wp_parse_url( $location, PHP_URL_HOST ) ?? '' );
	if ( ec_rig_is_loopback_host( $host ) ) {
		throw new \WpOrg\Requests\Exception( 'The sandbox blocked an HTTP redirect to loopback.', 'ec_rig_loopback_blocked' );
	}
}, PHP_INT_MAX );

function ec_rig_run_loopback_child( array $request ) {
	$error = new WP_Error( 'ec_rig_loopback_failed', 'The sandbox REST worker did not return a response. No HTTP fallback was attempted.' );
	if ( ! function_exists( 'proc_open' ) ) {
		return $error;
	}

	// The Playground CLI child shares this VFS but does not receive stdin.
	// Keep credentials and request data out of the command line.
	$tmp = tempnam( sys_get_temp_dir(), 'ec-loopback-' );
	if ( false === $tmp ) {
		return $error;
	}

	try {
		$payload = wp_json_encode( $request );
		if ( false === $payload || strlen( $payload ) !== file_put_contents( $tmp, $payload ) ) {
			return $error;
		}
		$process = @proc_open(
			array( 'php', WP_CONTENT_DIR . '/ec-rig-loopback-worker.php', $tmp ),
			array( 1 => array( 'file', $tmp . '.stdout', 'w' ), 2 => array( 'file', $tmp . '.stderr', 'w' ) ),
			$pipes,
			ABSPATH
		);
		if ( ! is_resource( $process ) ) {
			return $error;
		}
		// The worker writes its reply to a private file; see loopback-worker.php.
		$exit   = proc_close( $process );
		// The child writes the same database through its own object cache.
		// Drop this request's runtime cache so later reads see its writes.
		wp_cache_flush_runtime();
		$output = is_file( $tmp . '.reply' ) ? file_get_contents( $tmp . '.reply' ) : false;
		if ( 0 !== $exit || false === $output ) {
			return $error;
		}
		$response = json_decode( $output, true );
		$body = is_string( $response['body'] ?? null ) ? base64_decode( $response['body'], true ) : false;
		if ( ! is_int( $response['code'] ?? null ) || ! is_array( $response['headers'] ?? null ) || false === $body ) {
			return $error;
		}
		return array(
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $response['headers'] ),
			'body'     => $body,
			'response' => array( 'code' => $response['code'], 'message' => get_status_header_desc( $response['code'] ) ),
			'cookies'  => array(),
			'filename' => null,
		);
	} catch ( Throwable $exception ) {
		return $error;
	} finally {
		unlink( $tmp );
		foreach ( array( '.stdout', '.stderr', '.reply' ) as $suffix ) {
			if ( is_file( $tmp . $suffix ) ) {
				unlink( $tmp . $suffix );
			}
		}
	}
}

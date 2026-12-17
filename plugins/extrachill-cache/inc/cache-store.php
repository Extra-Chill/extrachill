<?php
/**
 * Cache store: path resolution, key hashing, read/write/delete of cached
 * page payloads.
 *
 * This module is intentionally free of WordPress-plugin-API dependencies so it
 * can be reached from BOTH entry points:
 *   1. The advanced-cache.php drop-in (runs before WP loads) — SERVE path.
 *   2. The WordPress output-buffer callback — STORE path.
 *
 * Modeled on Breeze:
 *   - breeze_get_cache_base_path()  inc/functions.php:33
 *   - breeze_serve_cache()          inc/cache/execute-cache.php:597
 *   - breeze_cache()                inc/cache/execute-cache.php:291
 * Breeze stored a serialized array( 'body' => ..., 'headers' => ... ) keyed by
 * sha512 of the request URL. We keep the serialized envelope, with optional
 * body compression on disk, and enforce a strict TTL.
 *
 * @package ExtraChillCache
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'EXTRACHILL_CACHE_DROPIN' ) ) {
	exit;
}

if ( ! function_exists( 'extrachill_cache_base_dir' ) ) {
	/**
	 * Absolute base directory for cached payloads.
	 *
	 * When EXTRACHILL_CACHE_DIR is defined (normal plugin load) we use it.
	 * The drop-in defines it itself before including this file so the serve
	 * gate can resolve the same path without loading the plugin bootstrap.
	 *
	 * @return string Base dir WITHOUT trailing slash.
	 */
	function extrachill_cache_base_dir() {
		if ( defined( 'EXTRACHILL_CACHE_DIR' ) ) {
			return rtrim( EXTRACHILL_CACHE_DIR, '/\\' );
		}

		// Fallback mirrors the constant default in extrachill-cache.php.
		return rtrim( WP_CONTENT_DIR, '/\\' ) . '/cache/extrachill-cache';
	}
}

if ( ! function_exists( 'extrachill_cache_blog_dir' ) ) {
	/**
	 * Per-blog cache directory (multisite-aware).
	 *
	 * Breeze partitioned its cache by blog_id (inc/functions.php:33). We do the
	 * same so purging one site never touches another's cache.
	 *
	 * @param int $blog_id Blog ID. 0 = resolve from context.
	 * @return string Directory path WITHOUT trailing slash.
	 */
	function extrachill_cache_blog_dir( $blog_id = 0 ) {
		$base = extrachill_cache_base_dir();

		if ( empty( $blog_id ) ) {
			// In the drop-in layer the caller supplies blog_id explicitly.
			// Inside WP we can resolve it from the current site.
			if ( function_exists( 'get_current_blog_id' ) ) {
				$blog_id = get_current_blog_id();
			}
		}

		$blog_id = abs( (int) $blog_id );
		if ( $blog_id > 0 ) {
			return $base . '/' . $blog_id;
		}

		return $base;
	}
}

if ( ! function_exists( 'extrachill_cache_key' ) ) {
	/**
	 * Hash a normalized cache identity into an on-disk filename stem.
	 *
	 * Breeze hashed the full request URL with sha512 (execute-cache.php:604).
	 * We keep sha512 and fold the device bucket into the identity string so
	 * desktop and mobile variants never collide.
	 *
	 * @param string $url_identity Normalized URL (scheme+host+path+kept query).
	 * @param string $device       'desktop' or 'mobile'.
	 * @return string sha512 hex digest.
	 */
	function extrachill_cache_key( $url_identity, $device = 'desktop' ) {
		$device = ( 'mobile' === $device ) ? 'mobile' : 'desktop';
		return hash( 'sha512', $device . '|' . $url_identity );
	}
}

if ( ! function_exists( 'extrachill_cache_filter_headers' ) ) {
	/**
	 * Keep only response headers that are safe to replay from a shared cache.
	 *
	 * Header names are matched case-insensitively and emitted in allowlist order.
	 * Content-Type and Last-Modified use the final valid value. Distinct repeated
	 * values for Link and policy headers are retained in encounter order; exact
	 * duplicates are discarded.
	 *
	 * @param mixed $headers Header lines or arrays with name/value keys.
	 * @return array<int,array{name:string,value:string}> Safe canonical headers.
	 */
	function extrachill_cache_filter_headers( $headers ) {
		$allowed = array(
			'content-type'                        => 'Content-Type',
			'last-modified'                       => 'Last-Modified',
			'link'                                => 'Link',
			'content-security-policy'             => 'Content-Security-Policy',
			'content-security-policy-report-only' => 'Content-Security-Policy-Report-Only',
			'permissions-policy'                  => 'Permissions-Policy',
			'referrer-policy'                     => 'Referrer-Policy',
			'strict-transport-security'           => 'Strict-Transport-Security',
			'x-content-type-options'              => 'X-Content-Type-Options',
			'x-frame-options'                     => 'X-Frame-Options',
			'cross-origin-embedder-policy'        => 'Cross-Origin-Embedder-Policy',
			'cross-origin-opener-policy'          => 'Cross-Origin-Opener-Policy',
			'cross-origin-resource-policy'        => 'Cross-Origin-Resource-Policy',
			'origin-agent-cluster'                => 'Origin-Agent-Cluster',
		);
		$values  = array_fill_keys( array_keys( $allowed ), array() );

		if ( ! is_array( $headers ) ) {
			return array();
		}

		foreach ( $headers as $header ) {
			if ( is_string( $header ) ) {
				$parts = explode( ':', $header, 2 );
				if ( 2 !== count( $parts ) ) {
					continue;
				}
				$name  = trim( $parts[0] );
				$value = trim( $parts[1] );
			} elseif ( is_array( $header ) && isset( $header['name'], $header['value'] ) ) {
				$name  = trim( (string) $header['name'] );
				$value = trim( (string) $header['value'] );
			} else {
				continue;
			}

			$lower_name = strtolower( $name );
			if (
				'' === $value ||
				! isset( $allowed[ $lower_name ] ) ||
				preg_match( '/[\x00-\x1F\x7F]/', $name . $value )
			) {
				continue;
			}

			if ( 'content-type' === $lower_name || 'last-modified' === $lower_name ) {
				$values[ $lower_name ] = array( $value );
			} elseif ( ! in_array( $value, $values[ $lower_name ], true ) ) {
				$values[ $lower_name ][] = $value;
			}
		}

		$filtered = array();
		foreach ( $allowed as $lower_name => $canonical_name ) {
			foreach ( $values[ $lower_name ] as $value ) {
				$filtered[] = array(
					'name'  => $canonical_name,
					'value' => $value,
				);
			}
		}

		return $filtered;
	}
}

if ( ! function_exists( 'extrachill_cache_file_path' ) ) {
	/**
	 * Full path to the cache file for a given key + blog.
	 *
	 * @param string $key     sha512 key from extrachill_cache_key().
	 * @param int    $blog_id Blog ID.
	 * @return string Absolute file path.
	 */
	function extrachill_cache_file_path( $key, $blog_id = 0 ) {
		return extrachill_cache_blog_dir( $blog_id ) . '/' . $key . '.html';
	}
}

if ( ! function_exists( 'extrachill_cache_url_identity' ) ) {
	/**
	 * Determine whether a query string contains tracking parameters only.
	 *
	 * @param string $query Query string without the leading question mark.
	 * @return bool True when every parameter is safe to discard.
	 */
	function extrachill_cache_query_is_tracking_only( $query ) {
		if ( '' === $query ) {
			return true;
		}

		parse_str( $query, $args );
		if ( empty( $args ) ) {
			return true;
		}

		$tracking_keys = array( 'fbclid', 'gclid', 'dclid', 'msclkid', 'mc_cid', 'mc_eid', '_ga' );
		foreach ( array_keys( $args ) as $key ) {
			$key = (string) $key;
			if ( 0 !== strpos( $key, 'utm_' ) && ! in_array( $key, $tracking_keys, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize a URL into the identity used by the cache key.
	 *
	 * Directory-like paths use a trailing slash; file-like final segments keep
	 * their exact path. Tracking-only query strings collapse to the canonical path. Functional
	 * query strings are retained, although request gates keep them out of the
	 * page cache.
	 *
	 * @param string $url Absolute URL.
	 * @return string Normalized identity, or an empty string when invalid.
	 */
	function extrachill_cache_normalize_url_identity( $url ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Shared with the pre-WordPress drop-in where wp_parse_url() is unavailable.
		$parts = parse_url( $url );
		if ( false === $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$identity = strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] );
		if ( ! empty( $parts['port'] ) ) {
			$identity .= ':' . (int) $parts['port'];
		}
		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		// Inspect the final non-empty segment so file-like paths retain their slash form.
		if ( false === strpos( basename( rtrim( $path, '/' ) ), '.' ) ) {
			$path = rtrim( $path, '/' ) . '/';
		}
		$identity .= $path;

		if ( ! empty( $parts['query'] ) && ! extrachill_cache_query_is_tracking_only( $parts['query'] ) ) {
			$identity .= '?' . $parts['query'];
		}

		return $identity;
	}

	/**
	 * Build a normalized URL identity string for the CURRENT request.
	 *
	 * Modeled on Breeze's breeze_get_url_path() (execute-cache.php:574): scheme
	 * + host + REQUEST_URI. We do NOT include cookies or user info here — this
	 * cache is anonymous-only (see the serve gate's logged-in bypass).
	 *
	 * @return string Normalized identity, or '' if the request can't be keyed.
	 */
	function extrachill_cache_url_identity() {
		if ( empty( $_SERVER['HTTP_HOST'] ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}

		$is_https = ( ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] )
			|| ( ! empty( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] ) );
		$scheme   = $is_https ? 'https://' : 'http://';

		$host = strtolower( (string) $_SERVER['HTTP_HOST'] );
		$uri  = (string) $_SERVER['REQUEST_URI'];

		return extrachill_cache_normalize_url_identity( $scheme . rtrim( $host, '/' ) . $uri );
	}
}

if ( ! function_exists( 'extrachill_cache_delete_url' ) ) {
	/**
	 * Delete desktop and mobile cache variants for one absolute URL.
	 *
	 * Entries are keyed by the scheme of the request that stored them, while
	 * the purging request builds URLs with its own scheme (home_url() follows
	 * is_ssl()). Delete both the http and https variants so a purge issued
	 * from an HTTPS loopback or an HTTP request clears the same page.
	 *
	 * @param string $url     Absolute URL.
	 * @param int    $blog_id Blog ID.
	 * @return int Number of files deleted.
	 */
	function extrachill_cache_delete_url( $url, $blog_id = 0 ) {
		$identity = extrachill_cache_normalize_url_identity( $url );
		if ( '' === $identity ) {
			return 0;
		}

		$identities = array( $identity );
		if ( 0 === strpos( $identity, 'https://' ) ) {
			$identities[] = 'http://' . substr( $identity, 8 );
		} elseif ( 0 === strpos( $identity, 'http://' ) ) {
			$identities[] = 'https://' . substr( $identity, 7 );
		}

		$deleted = 0;
		foreach ( $identities as $scheme_identity ) {
			foreach ( array( 'desktop', 'mobile' ) as $device ) {
				$path = extrachill_cache_file_path( extrachill_cache_key( $scheme_identity, $device ), $blog_id );
				if ( is_file( $path ) && @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- Targeted local cache invalidation; a concurrent miss is harmless.
					++$deleted;
				}
			}
		}

		return $deleted;
	}
}

if ( ! function_exists( 'extrachill_cache_is_mobile_request' ) ) {
	/**
	 * Lightweight desktop/mobile bucketing.
	 *
	 * Breeze pulled in the full Mobile_Detect library (execute-cache.php:73).
	 * We deliberately keep this dependency-free: a coarse UA check is enough to
	 * separate mobile from desktop cache variants. If a UA is ambiguous it
	 * falls into the desktop bucket, which is the safe default.
	 *
	 * @return bool True if the request looks like a mobile device.
	 */
	function extrachill_cache_is_mobile_request() {
		if ( empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return false;
		}

		$ua = (string) $_SERVER['HTTP_USER_AGENT'];

		// Tablets are treated as desktop (matches how Breeze desktop/mobile
		// split behaved for the platform's enabled config).
		if ( preg_match( '/iPad|Tablet/i', $ua ) ) {
			return false;
		}

		return (bool) preg_match( '/Mobile|Android.+Mobile|iPhone|iPod|BlackBerry|Opera Mini|IEMobile/i', $ua );
	}
}

if ( ! function_exists( 'extrachill_cache_device_class' ) ) {
	/**
	 * Shared device class for the current request: 'mobile' or 'desktop'.
	 *
	 * This is the single device check for the network. The page cache keys
	 * stored pages by it (drop-in serve + WP-layer store), so any template that
	 * renders different markup per device MUST branch on this helper — and only
	 * this helper — or a cached variant could be served to the wrong device.
	 * Tablets and ambiguous UAs are 'desktop'.
	 *
	 * Callers outside this plugin should guard with function_exists() and fall
	 * back to desktop behavior.
	 *
	 * @return string 'mobile' or 'desktop'.
	 */
	function extrachill_cache_device_class() {
		return extrachill_cache_is_mobile_request() ? 'mobile' : 'desktop';
	}
}

if ( ! function_exists( 'extrachill_cache_read' ) ) {
	/**
	 * Read a cached payload if present and fresh.
	 *
	 * An entry is fresh while it is younger than $ttl AND, when it carries a
	 * stored per-entry expiry, before that expiry.
	 *
	 * @param string $key     sha512 key.
	 * @param int    $blog_id Blog ID.
	 * @param int    $ttl     TTL in seconds.
	 * @return array|false array( 'body' => string, 'headers' => array ) or false.
	 */
	function extrachill_cache_read( $key, $blog_id = 0, $ttl = 0 ) {
		$path = extrachill_cache_file_path( $key, $blog_id );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reachable from the pre-WP drop-in serve gate where WP_Filesystem is unavailable; a filesystem warning must not surface. The @ guards a benign missing-file check.
		if ( ! @is_file( $path ) ) {
			return false;
		}

		if ( $ttl <= 0 ) {
			$ttl = defined( 'EXTRACHILL_CACHE_TTL' ) ? EXTRACHILL_CACHE_TTL : DAY_IN_SECONDS;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reachable from the pre-WP drop-in serve gate; the @ guards a benign filemtime failure (handled via the false check).
		$mtime = @filemtime( $path );
		if ( false === $mtime || ( time() - $mtime ) > $ttl ) {
			// The file is expired and will never be served again. Delete it now
			// so stale reads do not leave dead weight behind. Reachable from the
			// pre-WP drop-in serve gate, so @-guard the unlink and avoid WP
			// filesystem helpers.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes a stale local cache file; reachable pre-WP where wp_delete_file is unavailable. The @ guards a benign unlink failure.
			@unlink( $path );
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local cache payload from the pre-WP drop-in serve gate where WP_Filesystem is unavailable. The @ guards a benign read failure (handled below).
		$raw = @file_get_contents( $path );
		if ( false === $raw || '' === $raw ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Trusted, self-written cache payload; the @ guards a benign unserialize failure (validated via is_array below).
		$data = @unserialize( $raw, array( 'allowed_classes' => false ) );
		if ( ! is_array( $data ) || empty( $data['body'] ) || ! is_string( $data['body'] ) ) {
			return false;
		}

		// Per-entry expiry (from the response's Cache-Control lifetime at store
		// time) can only shorten the global TTL checked above, never extend it.
		if ( ! empty( $data['expires'] ) && time() >= (int) $data['expires'] ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes an expired local cache file; reachable pre-WP where wp_delete_file is unavailable. The @ guards a benign unlink failure.
			@unlink( $path );
			return false;
		}

		if ( isset( $data['body_encoding'] ) ) {
			if ( 'gzip' !== $data['body_encoding'] || ! function_exists( 'gzdecode' ) ) {
				return false;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A corrupt cache body is a miss, not a client-visible warning.
			$body = @gzdecode( $data['body'] );
			if ( empty( $body ) ) {
				return false;
			}
			$data['body'] = $body;
			unset( $data['body_encoding'] );
		}

		return $data;
	}
}

if ( ! function_exists( 'extrachill_cache_write' ) ) {
	/**
	 * Write a payload to the cache.
	 *
	 * @param string $key     sha512 key.
	 * @param string $body    Rendered HTML.
	 * @param array  $headers Array of array( 'name' => ..., 'value' => ... ).
	 * @param int    $blog_id Blog ID.
	 * @param int    $expires Optional absolute Unix expiry for this entry. 0 = global TTL only.
	 * @return bool True on success.
	 */
	function extrachill_cache_write( $key, $body, $headers = array(), $blog_id = 0, $expires = 0 ) {
		$dir = extrachill_cache_blog_dir( $blog_id );

		if ( ! is_dir( $dir ) ) {
			if ( function_exists( 'wp_mkdir_p' ) ) {
				if ( ! wp_mkdir_p( $dir ) ) {
					return false;
				}
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Fallback dir creation when wp_mkdir_p is unavailable (pre-WP drop-in layer); the @ guards a benign race handled by the trailing is_dir check.
			} elseif ( ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return false;
			}
		}

		// 'expires' is serialized FIRST so GC can read it from the file's
		// leading bytes without loading the body (extrachill_cache_file_expires()).
		$payload = array();
		$expires = (int) $expires;
		if ( $expires > 0 ) {
			$payload['expires'] = $expires;
		}
		if ( function_exists( 'gzencode' ) && function_exists( 'gzdecode' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- On failure keep the original body rather than emitting a warning while storing the response.
			$compressed = @gzencode( $body, 3 );
			// Include serialization overhead for the encoding marker and body length.
			if ( false !== $compressed && strlen( $compressed ) + 32 < strlen( $body ) ) {
				$body                     = $compressed;
				$payload['body_encoding'] = 'gzip';
			}
		}

		$payload['body']    = $body;
		$payload['headers'] = $headers;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Self-written cache payload stored on disk; format parity with the reader (unserialize) is intentional.
		$data = serialize( $payload );

		$path = extrachill_cache_file_path( $key, $blog_id );

		// Atomic-ish write via temp file + rename to avoid serving half-written
		// payloads to a concurrent request.
		$tmp = $path . '.' . getmypid() . '.tmp';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes a local cache payload; reachable from the pre-WP layer where WP_Filesystem is unavailable. The @ guards a benign write failure (handled via the false check).
		if ( strlen( $data ) !== @file_put_contents( $tmp, $data, LOCK_EX ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove any partial file (e.g. after a disk-full write).
			@unlink( $tmp );
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic temp-file rename for the local cache payload; reachable pre-WP where WP_Filesystem is unavailable. The @ guards a benign rename failure (handled below).
		if ( ! @rename( $tmp, $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleans up the local temp file after a failed rename; reachable pre-WP where wp_delete_file is unavailable.
			@unlink( $tmp );
			return false;
		}

		return true;
	}
}

if ( ! function_exists( 'extrachill_cache_response_lifetime' ) ) {
	/**
	 * Derive the shared-cache lifetime a response declares via Cache-Control.
	 *
	 * Producers bound freshness with standard HTTP and never need to know about
	 * this plugin. `s-maxage` (shared caches) wins over `max-age`. `no-store`,
	 * `private`, or a zero lifetime mean the response must not be stored.
	 *
	 * @param mixed $headers Header lines ("Name: value") or name/value arrays.
	 * @return int|false|null Lifetime in seconds, false = do not store, null = no lifetime declared.
	 */
	function extrachill_cache_response_lifetime( $headers ) {
		if ( ! is_array( $headers ) ) {
			return null;
		}

		$max_age  = null;
		$s_maxage = null;

		foreach ( $headers as $header ) {
			if ( is_string( $header ) ) {
				$parts = explode( ':', $header, 2 );
				if ( 2 !== count( $parts ) ) {
					continue;
				}
				list( $name, $value ) = $parts;
			} elseif ( is_array( $header ) && isset( $header['name'], $header['value'] ) ) {
				$name  = (string) $header['name'];
				$value = (string) $header['value'];
			} else {
				continue;
			}

			if ( 'cache-control' !== strtolower( trim( $name ) ) ) {
				continue;
			}

			foreach ( explode( ',', $value ) as $directive ) {
				$directive = strtolower( trim( $directive ) );
				if ( 'no-store' === $directive || 'private' === $directive || 0 === strpos( $directive, 'private=' ) ) {
					return false;
				}
				if ( preg_match( '/^(s-maxage|max-age)\s*=\s*"?(\d+)"?$/', $directive, $matches ) ) {
					$seconds = (int) $matches[2];
					if ( 's-maxage' === $matches[1] ) {
						$s_maxage = null === $s_maxage ? $seconds : min( $s_maxage, $seconds );
					} else {
						$max_age = null === $max_age ? $seconds : min( $max_age, $seconds );
					}
				}
			}
		}

		$lifetime = null !== $s_maxage ? $s_maxage : $max_age;
		if ( null === $lifetime ) {
			return null;
		}

		return $lifetime > 0 ? $lifetime : false;
	}
}

if ( ! function_exists( 'extrachill_cache_store_page' ) ) {
	/**
	 * Persist a rendered page, honouring the response's declared lifetime.
	 *
	 * @param string $key              sha512 key.
	 * @param string $body             Rendered HTML.
	 * @param array  $response_headers Raw response header lines (e.g. headers_list()).
	 * @param int    $blog_id          Blog ID.
	 * @param int    $now              Current Unix time. 0 = time().
	 * @return bool True when stored.
	 */
	function extrachill_cache_store_page( $key, $body, $response_headers, $blog_id = 0, $now = 0 ) {
		$lifetime = extrachill_cache_response_lifetime( $response_headers );
		if ( false === $lifetime ) {
			return false;
		}

		$expires = 0;
		if ( null !== $lifetime ) {
			$now     = $now > 0 ? (int) $now : time();
			$ttl     = defined( 'EXTRACHILL_CACHE_TTL' ) ? (int) EXTRACHILL_CACHE_TTL : 86400;
			$expires = $now + min( $lifetime, $ttl );
		}

		return extrachill_cache_write( $key, $body, extrachill_cache_filter_headers( $response_headers ), $blog_id, $expires );
	}
}

if ( ! function_exists( 'extrachill_cache_file_expires' ) ) {
	/**
	 * Read a cache file's per-entry expiry without loading its body.
	 *
	 * @param string $path Cache file path.
	 * @return int Absolute Unix expiry, or 0 when the entry has none.
	 */
	function extrachill_cache_file_expires( $path ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reads the leading bytes of a local cache file; the @ guards a benign open failure.
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return 0;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded read of a local cache file header.
		$head = (string) fread( $handle, 64 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle opened above.
		fclose( $handle );

		if ( preg_match( '/^a:\d+:\{s:7:"expires";i:(\d+);/', $head, $matches ) ) {
			return (int) $matches[1];
		}

		return 0;
	}
}

if ( ! function_exists( 'extrachill_cache_rrmdir' ) ) {
	/**
	 * Recursively delete a directory's contents (and the directory).
	 *
	 * @param string $dir Directory to remove.
	 * @return void
	 */
	function extrachill_cache_rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Enumerates a local cache directory during purge; the @ guards a benign scandir failure (handled via the false check).
		$items = @scandir( $dir );
		if ( false === $items ) {
			return;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) ) {
				extrachill_cache_rrmdir( $path );
			} else {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Deletes a local cache file during purge; reachable pre-WP where wp_delete_file is unavailable. The @ guards a benign unlink failure.
				@unlink( $path );
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the emptied local cache directory during purge; reachable pre-WP where WP_Filesystem is unavailable. The @ guards a benign rmdir failure.
		@rmdir( $dir );
	}
}

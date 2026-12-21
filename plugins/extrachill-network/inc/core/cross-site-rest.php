<?php
/**
 * Cross-site REST request helper.
 *
 * Dispatches REST requests to other subsites in the network. Attempts
 * in-process dispatch via switch_to_blog() + rest_do_request() first, which
 * avoids spinning up a second PHP-FPM worker for network-shared routes.
 *
 * Two strategies are available:
 *
 * 1. **In-process (default).** switch_to_blog( $target ) then rest_do_request().
 *    Zero HTTP overhead, no auth handshake, no extra FPM worker. Safe for any
 *    route whose handlers depend only on network-shared plugins/abilities and
 *    blog-scoped options/queries — i.e. virtually every extrachill/v1 route.
 *
 * 2. **HTTP loopback (fallback).** wp_remote_request() to https://127.0.0.1
 *    with the target site's Host header. Spins up a fresh PHP-FPM worker that
 *    bootstraps the target site's full plugin stack independently. This is
 *    selected automatically when the source bootstrap lacks a requested
 *    ability, when in-process dispatch returns rest_no_route, or explicitly
 *    through the ec_cross_site_use_http_loopback filter.
 *
 * Auth in the in-process path uses wp_set_current_user() inside the
 * switch_to_blog() block — no HMAC handshake needed because the dispatch
 * never leaves the PHP process.
 *
 * Auth in the HTTP loopback path uses an HMAC-signed X-EC-Internal-User
 * header verified by the target site (see
 * ec_cross_site_authenticate_internal_request).
 *
 * Callers can force HTTP loopback via the `ec_cross_site_use_http_loopback`
 * filter (default: false).
 *
 * @package ExtraChillNetwork
 * @since 1.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve a caller-supplied path to a fully-qualified REST route.
 *
 * Accepts both shapes:
 *   - **Full path with namespace** (preferred): `/wp/v2/posts`,
 *     `/extrachill/v1/blog/transcribe-draft`, `/datamachine/v1/socials`.
 *     Passed through verbatim. Use this for any path outside the
 *     `extrachill/v1` namespace, including core WP routes (`wp/v2/*`).
 *   - **Namespace-relative path** (legacy): `/community/topics`. Prepended
 *     with `/extrachill/v1` for backward compatibility with existing
 *     callers (extrachill-api route-affinity middleware,
 *     extrachill-roadie PlatformTool).
 *
 * Detection: a path is treated as fully-qualified when it matches
 * `^/<segment>/v<N>/...`, e.g. `/wp/v2/posts` or `/extrachill/v1/foo`.
 * Anything else is assumed to be namespace-relative.
 *
 * @since 1.13.0
 *
 * @param string $path Caller-supplied REST path.
 * @return string Fully-qualified REST route starting with the namespace.
 */
function ec_cross_site_rest_resolve_route( string $path ): string {
	if ( preg_match( '#^/[a-z0-9-]+/v\d+/#i', $path ) ) {
		return $path;
	}

	return '/extrachill/v1' . $path;
}

/**
 * Make a REST API request to another subsite.
 *
 * The default path attempts in-process dispatch via switch_to_blog() +
 * rest_do_request(). Ability routes missing their named ability in the source
 * bootstrap dispatch directly over HTTP, while a rest_no_route or
 * ability_not_found result retries over HTTP. Both paths let the target site's active plugins register their
 * canonical runtime. Callers can force HTTP loopback through the
 * `ec_cross_site_use_http_loopback` filter.
 *
 * @param string $site_key Logical site key (e.g. 'community', 'artist', 'events', 'main').
 * @param string $method   HTTP method (GET, POST, PUT, DELETE).
 * @param string $path     REST path. Either fully-qualified (`/wp/v2/posts`,
 *                         `/extrachill/v1/blog/foo`) or namespace-relative
 *                         (`/community/topics` → `/extrachill/v1/community/topics`).
 *                         See `ec_cross_site_rest_resolve_route()` for the rules.
 * @param array  $args     Optional. Request arguments:
 *                         - 'body'    => array|string  Request body for POST/PUT.
 *                         - 'query'   => array         Query parameters for GET.
 *                         - 'headers' => array         Additional headers (HTTP path only).
 *                         - 'timeout' => int           Request timeout (HTTP path only). Default 30 for reads, 15 otherwise.
 *                         - 'user_id' => int           Override user ID for auth. Default: current user.
 *                         - 'service_assertion' => array Explicit service_id and scope for HTTP authority.
 *                         - 'target_runtime' => bool Bootstrap the destination's plugins when crossing sites.
 *                         - 'target_blog_id' => int Dispatch to this site on the current network (HTTP only).
 *                         - 'raw_body' => string Raw upload bytes; supply Content-Type and Content-Disposition in headers.
 *                         - 'rest_response' => bool Include data, status and headers in a success envelope.
 * @return array|string|WP_Error Response data, optional success envelope, or error.
 */
function ec_cross_site_rest_request( string $site_key, string $method, string $path, array $args = array() ) {
	/**
	 * Filters whether to use HTTP loopback for cross-site REST dispatch.
	 *
	 * Default false — in-process dispatch via switch_to_blog() + rest_do_request().
	 * Set to true for routes that genuinely require the target site's full
	 * plugin bootstrap (rare in practice on a network-shared install).
	 *
	 * @param bool   $use_http  Whether to force HTTP loopback. Default false.
	 * @param string $site_key  Logical site key.
	 * @param string $method    HTTP method.
	 * @param string $path      REST path.
	 * @param array  $args      Request arguments.
	 */
	$use_http = isset( $args['target_blog_id'] )
		|| isset( $args['service_assertion'] )
		|| ( ! empty( $args['target_runtime'] ) && (int) get_current_blog_id() !== (int) ec_get_blog_id( $site_key ) )
		|| (bool) apply_filters( 'ec_cross_site_use_http_loopback', false, $site_key, $method, $path, $args );

	if ( $use_http ) {
		return ec_cross_site_rest_request_http( $site_key, $method, $path, $args );
	}

	$route = ec_cross_site_rest_resolve_route( $path );
	if (
		function_exists( 'wp_has_ability' )
		&& preg_match( '#^/wp-abilities/v1/abilities/([a-zA-Z0-9\-/]+)/run/?$#', $route, $matches )
		&& ! wp_has_ability( $matches[1] )
	) {
		// Core registers one generic execution route before plugin abilities are
		// initialized. Avoid invoking that route with the source site's registry:
		// wp_get_ability() emits a notice for a miss before returning its 404.
		return ec_cross_site_rest_request_http( $site_key, $method, $path, $args );
	}

	$result = ec_cross_site_rest_request_in_process( $site_key, $method, $path, $args );

	// switch_to_blog() does not load plugins activated only on the target site.
	// Retry through the target host so its canonical plugin bootstrap owns the
	// route and the abilities behind it.
	if ( ec_cross_site_rest_is_missing_runtime_error( $result ) ) {
		return ec_cross_site_rest_request_http( $site_key, $method, $path, $args );
	}

	return $result;
}

/**
 * Whether an in-process result means the source bootstrap lacks the target runtime.
 *
 * - `rest_no_route`: the route is registered only by a plugin activated on
 *   the target site.
 * - `ability_not_found` / `rest_ability_not_found`: the route is a
 *   network-shared adapter (for example an extrachill-api route), but the
 *   ability it wraps is registered only by a plugin activated on the target
 *   site. Adapters check for the ability before doing any work, so the HTTP
 *   retry cannot repeat a side effect.
 *
 * @param mixed $result In-process dispatch result.
 * @return bool True when the request should be retried over HTTP.
 */
function ec_cross_site_rest_is_missing_runtime_error( $result ): bool {
	if ( ! is_wp_error( $result ) ) {
		return false;
	}

	return in_array( $result->get_error_code(), array( 'rest_no_route', 'ability_not_found', 'rest_ability_not_found' ), true );
}

/**
 * Dispatch a cross-site REST request in-process via switch_to_blog().
 *
 * Sets up the target blog context, authenticates as the requested user,
 * dispatches the request via rest_do_request(), then restores the original
 * blog and user context. No HTTP traffic, no extra FPM worker.
 *
 * Sets $GLOBALS['ec_in_cross_site_dispatch'] = true for the duration of the
 * dispatch. The route-affinity middleware in extrachill-api short-circuits
 * naturally when get_current_blog_id() matches the target after switch_to_blog,
 * so the flag exists primarily for diagnostic/instrumentation use and as a
 * guard hook for any future middleware that needs to detect re-entry.
 *
 * @param string $site_key Logical site key.
 * @param string $method   HTTP method.
 * @param string $path     REST path without namespace.
 * @param array  $args     Request arguments.
 * @return array|string|WP_Error Response data, optional success envelope, or error.
 */
function ec_cross_site_rest_request_in_process( string $site_key, string $method, string $path, array $args = array() ) {
	$target_blog_id = ec_get_blog_id( $site_key );

	if ( ! $target_blog_id ) {
		return new WP_Error(
			'ec_unknown_site',
			sprintf( 'Unknown site key: %s', $site_key ),
			array( 'status' => 400 )
		);
	}

	// Resolve route — accepts both fully-qualified paths (e.g. `/wp/v2/posts`)
	// and namespace-relative paths (e.g. `/community/topics`, prepended with
	// `/extrachill/v1` for backward compat).
	$route = ec_cross_site_rest_resolve_route( $path );

	// Resolve user context BEFORE switching blogs. wp_set_current_user() state
	// is global (not blog-scoped), but capability checks on the target site
	// still need the user record loaded.
	$desired_user_id  = isset( $args['user_id'] ) ? (int) $args['user_id'] : (int) get_current_user_id();
	$original_user_id = (int) get_current_user_id();
	$confirmation     = function_exists( 'ec_human_confirmation_forward_handle' ) ? ec_human_confirmation_forward_handle() : null;

	$method = strtoupper( $method );

	$switched = false;
	if ( (int) get_current_blog_id() !== (int) $target_blog_id ) {
		switch_to_blog( $target_blog_id );
		$switched = true;
	}

	// Mark in-cross-site-dispatch so middleware/hooks can detect re-entry.
	// Using a stack counter so nested dispatches behave correctly.
	if ( ! isset( $GLOBALS['ec_in_cross_site_dispatch'] ) ) {
		$GLOBALS['ec_in_cross_site_dispatch'] = 0;
	}
	++$GLOBALS['ec_in_cross_site_dispatch'];

	// Authenticate as the desired user inside the target blog context.
	// wp_set_current_user() is global — we restore the original below.
	if ( $desired_user_id !== $original_user_id ) {
		wp_set_current_user( $desired_user_id );
	}

	$result = null;
	try {
		$request = new WP_REST_Request( $method, $route );

		// Mark forwarded so any middleware that does its own re-entry guard
		// (e.g. extrachill-api route-affinity) treats this as terminal.
		$request->add_header( 'X-EC-Forwarded', '1' );

		// Query params for GET-style requests.
		if ( ! empty( $args['query'] ) && is_array( $args['query'] ) ) {
			$request->set_query_params( $args['query'] );
		}

		// Body for write methods. Send as JSON-encoded body so REST handlers
		// that read get_json_params() get the same shape they would over HTTP.
		if ( isset( $args['raw_body'] ) && is_string( $args['raw_body'] ) ) {
			foreach ( array( 'Content-Type', 'Content-Disposition' ) as $name ) {
				if ( isset( $args['headers'][ $name ] ) ) {
					$request->set_header( $name, $args['headers'][ $name ] );
				}
			}
			$request->set_body( $args['raw_body'] );
		} elseif ( in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) && isset( $args['body'] ) ) {
			$body = $args['body'];
			if ( is_array( $body ) ) {
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_body( (string) wp_json_encode( $body ) );
			} else {
				$request->set_body( (string) $body );
			}
		}

		if ( null !== $confirmation ) {
			$request->set_header( 'X-EC-Human-Confirmation', $confirmation );
			$response = ec_human_confirmation_with_context( ec_human_confirmation_rehydrate( $confirmation ), static fn () => rest_do_request( $request ) );
		} else {
			$response = rest_do_request( $request );
		}

		if ( $response->is_error() ) {
			$error         = $response->as_error();
			$data          = $error->get_error_data();
			$status        = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
			$error_code    = $error->get_error_code();
			$error_message = $error->get_error_message();

			$result = new WP_Error(
				$error_code ? $error_code : 'ec_cross_site_error',
				$error_message ? $error_message : 'Cross-site request failed',
				array( 'status' => $status ) + ec_cross_site_confirmation_error_data( (string) $error_code, $data )
			);
		} elseif ( ! empty( $args['rest_response'] ) ) {
			$result = array(
				'data'    => $response->get_data(),
				'status'  => $response->get_status(),
				'headers' => $response->get_headers(),
			);
		} else {
			$data = $response->get_data();
			// Normalize to array when possible — matches the HTTP path's
			// json_decode() return shape for caller compatibility.
			$result = is_array( $data ) ? $data : ( null === $data ? array() : $data );
		}
	} finally {
		// Restore user context — wp_set_current_user is global, must be
		// explicitly reverted regardless of switch_to_blog() state.
		if ( $desired_user_id !== $original_user_id ) {
			wp_set_current_user( $original_user_id );
		}

		--$GLOBALS['ec_in_cross_site_dispatch'];
		if ( $GLOBALS['ec_in_cross_site_dispatch'] <= 0 ) {
			unset( $GLOBALS['ec_in_cross_site_dispatch'] );
		}

		if ( $switched ) {
			restore_current_blog();
		}
	}

	return $result;
}

/**
 * Dispatch a cross-site REST request via HTTP loopback (legacy path).
 *
 * Routes through 127.0.0.1 with the correct Host header so nginx dispatches
 * to the right virtual host. The target site bootstraps its own plugin stack
 * in a fresh PHP-FPM worker.
 *
 * Use this only when the target route genuinely requires the target site's
 * full bootstrap (e.g. site-only mu-plugins that don't register after
 * switch_to_blog). Costs an extra FPM worker per call — see issue #11.
 *
 * @param string $site_key Logical site key.
 * @param string $method   HTTP method.
 * @param string $path     REST path without namespace.
 * @param array  $args     Request arguments.
 * @return array|string|WP_Error Response data, optional success envelope, or error.
 */
function ec_cross_site_rest_request_http( string $site_key, string $method, string $path, array $args = array() ) {
	$method    = strtoupper( $method );
	$site_path = '';
	if ( isset( $args['target_blog_id'] ) ) {
		$site = is_multisite() && is_int( $args['target_blog_id'] ) && $args['target_blog_id'] > 0 ? get_site( $args['target_blog_id'] ) : null;
		if ( ! $site || get_current_network_id() !== (int) $site->site_id || ! $site->public || $site->archived || $site->spam || $site->deleted || isset( $args['service_assertion'] ) ) {
			return new WP_Error( 'invalid_blog_id', 'The requested blog is unavailable.', array( 'status' => 400 ) );
		}
		$site_url  = 'https://' . $site->domain;
		$site_path = rtrim( $site->path, '/' );
	} else {
		$site_url = ec_get_site_url( $site_key );
	}

	if ( ! $site_url ) {
		return new WP_Error(
			'ec_unknown_site',
			sprintf( 'Unknown site key: %s', $site_key ),
			array( 'status' => 400 )
		);
	}

	$host = wp_parse_url( $site_url, PHP_URL_HOST );

	if ( ! $host ) {
		return new WP_Error(
			'ec_invalid_site_url',
			sprintf( 'Could not parse host from site URL: %s', $site_url ),
			array( 'status' => 500 )
		);
	}

	// Build the localhost URL — route through 127.0.0.1 via HTTPS.
	// `ec_cross_site_rest_resolve_route()` accepts both fully-qualified paths
	// (`/wp/v2/posts`) and namespace-relative paths (`/community/topics`).
	$rest_path = $site_path . '/wp-json' . ec_cross_site_rest_resolve_route( $path );

	// Append query parameters, including ability input for GET and DELETE.
	if ( ! empty( $args['query'] ) && is_array( $args['query'] ) ) {
		$rest_path .= '?' . http_build_query( $args['query'] );
	}

	$url = 'https://127.0.0.1' . $rest_path;

	// Build headers.
	$headers = array(
		'Host'         => $host,
		'Content-Type' => 'application/json',
		'Accept'       => 'application/json',
	);

	// Auth: determine user ID and build auth headers.
	$user_id      = $args['user_id'] ?? get_current_user_id();
	$auth_headers = isset( $args['target_blog_id'] ) && 0 === $user_id ? array() : ec_cross_site_build_auth_headers( $user_id );
	$headers      = array_merge( $headers, $auth_headers );

	// Merge any additional headers.
	if ( ! empty( $args['headers'] ) && is_array( $args['headers'] ) ) {
		$headers = array_merge( $headers, $args['headers'] );
	}

	if ( isset( $args['service_assertion'] ) ) {
		$service = $args['service_assertion'];
		if ( ! is_array( $service ) || ! isset( $service['service_id'], $service['scope'] ) ) {
			return new WP_Error( 'ec_service_assertion_denied', 'Service assertion could not be created.', array( 'status' => 403 ) );
		}
		$service_headers = ec_cross_site_build_service_assertion_headers(
			$site_key,
			$method,
			$path,
			$args,
			(string) $service['service_id'],
			(string) $service['scope']
		);
		if ( is_wp_error( $service_headers ) ) {
			return $service_headers;
		}
		$headers = array_merge( $headers, $service_headers );
	}

	$confirmation = function_exists( 'ec_human_confirmation_forward_handle' ) ? ec_human_confirmation_forward_handle() : null;
	if ( null !== $confirmation ) {
		$headers['X-EC-Human-Confirmation'] = $confirmation;
	}

	$is_read = 'GET' === $method;
	$route   = ec_cross_site_rest_resolve_route( $path );
	if ( ! $is_read && function_exists( 'wp_get_ability' ) && function_exists( 'wp_has_ability' )
		&& preg_match( '#^/wp-abilities/v1/abilities/([a-zA-Z0-9\-/]+)/run/?$#', $route, $matches )
		&& wp_has_ability( $matches[1] ) ) {
		$ability = wp_get_ability( $matches[1] );
		$is_read = $ability && true === ( $ability->get_meta()['annotations']['readonly'] ?? false );
	}

	/*
	 * Filter ec_cross_site_http_timeout: default HTTP timeout in seconds
	 * (30 for reads, 15 otherwise). Receives $timeout, $site_key, $method,
	 * $path and $is_read (GET or an ability annotated readonly). An explicit
	 * 'timeout' arg takes precedence.
	 */
	$timeout = (float) ( $args['timeout'] ?? apply_filters( 'ec_cross_site_http_timeout', $is_read ? 30.0 : 15.0, $site_key, $method, $path, $is_read ) );

	$request_args = array(
		'method'    => $method,
		'headers'   => $headers,
		'timeout'   => $timeout,
		'sslverify' => false, // Localhost — skip certificate verification.
	);

	if ( null !== $confirmation || ! empty( $args['target_runtime'] ) || isset( $args['target_blog_id'] ) ) {
		$request_args['redirection'] = 0;
	}

	// Attach body for POST/PUT/PATCH/DELETE.
	if ( isset( $args['raw_body'] ) && is_string( $args['raw_body'] ) ) {
		$request_args['body']        = $args['raw_body'];
		$request_args['redirection'] = 0;
	} elseif ( in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) && isset( $args['body'] ) ) {
		$request_args['body'] = (string) wp_json_encode( $args['body'] );
	}

	$response = wp_remote_request( $url, $request_args );

	if ( is_wp_error( $response ) ) {
		$message    = $response->get_error_message();
		$is_timeout = 'cross_site_timeout' === $response->get_error_code()
			|| (bool) preg_match( '/cURL error 28\b|timed?\s*out|timeout/i', $message );

		return new WP_Error(
			$is_timeout ? 'cross_site_timeout' : 'ec_cross_site_request_failed',
			$is_timeout
				? sprintf( 'Cross-site request to %s %s timed out after %s seconds: %s', $site_key, $path, $timeout, $message )
				: sprintf( 'Cross-site request to %s %s failed: %s', $site_key, $path, $message ),
			array(
				'status'   => $is_timeout ? 504 : 502,
				'site_key' => $site_key,
				'path'     => $path,
				'timeout'  => $timeout,
			)
		);
	}

	$status_code = wp_remote_retrieve_response_code( $response );
	$body        = wp_remote_retrieve_body( $response );
	$decoded     = json_decode( $body, true );

	// If the target returned an error status, wrap it.
	if ( $status_code >= 400 ) {
		$error_message   = 'Cross-site request failed';
		$error_code      = 'ec_cross_site_error';
		$error_data      = array(
			'status'   => $status_code,
			'site_key' => $site_key,
			'path'     => $path,
		);
		$has_target_code = false;

		if ( is_array( $decoded ) ) {
			if ( isset( $decoded['code'] ) && is_string( $decoded['code'] ) && strlen( $decoded['code'] ) <= 64 && preg_match( '/^[a-z0-9_-]+$/D', $decoded['code'] ) ) {
				$error_code      = $decoded['code'];
				$has_target_code = true;
			}

			$target_data = $decoded['data'] ?? null;
			$error_data += ec_cross_site_confirmation_error_data( $error_code, $target_data );
			if ( is_array( $target_data ) ) {
				foreach ( array( 'retryable', 'transient' ) as $field ) {
					if ( isset( $target_data[ $field ] ) && is_bool( $target_data[ $field ] ) ) {
						$error_data[ $field ] = $target_data[ $field ];
					}
				}

				// Retry delays are whole seconds, bounded to one day.
				if ( isset( $target_data['retry_after'] ) && ( is_int( $target_data['retry_after'] ) || is_float( $target_data['retry_after'] ) ) ) {
					$retry_after = (float) $target_data['retry_after'];
					if ( is_finite( $retry_after ) && $retry_after > 0 ) {
						$error_data['retry_after'] = (int) ceil( min( 86400.0, $retry_after ) );
					}
				}
			}
		}

		if ( ! $has_target_code ) {
			$error_message = sprintf( 'Cross-site request failed (HTTP %d)', $status_code );
			if ( in_array( $status_code, array( 429, 503 ), true ) ) {
				$error_code              = 429 === $status_code ? 'ec_cross_site_rate_limited' : 'ec_cross_site_unavailable';
				$error_data['retryable'] = true;
				$error_data['transient'] = true;

				// Retry-After may be a delay in seconds or an HTTP date.
				$retry_header = wp_remote_retrieve_header( $response, 'retry-after' );
				if ( is_string( $retry_header ) && '' !== trim( $retry_header ) ) {
					$retry_after = is_numeric( $retry_header ) ? (float) $retry_header : (float) ( strtotime( $retry_header ) - time() );
					if ( is_finite( $retry_after ) && $retry_after > 0 ) {
						$error_data['retry_after'] = (int) ceil( min( 86400.0, $retry_after ) );
					}
				}
			}
		}

		if ( is_array( $decoded ) && isset( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
			$safe_message = ec_cross_site_safe_upstream_message( $decoded['message'] );
			if ( '' !== $safe_message ) {
				$error_message = $safe_message;
			}
		}
		$error_message = sprintf( 'Cross-site request to %s %s failed: %s', $site_key, $path, $error_message );

		return new WP_Error( $error_code, $error_message, $error_data );
	}

	$data = is_array( $decoded ) ? $decoded : $body;
	if ( empty( $args['rest_response'] ) ) {
		return $data;
	}

	// Relay REST pagination, not transport headers (cookies, encoding, etc.).
	$response_headers = array();
	foreach ( array( 'X-WP-Total', 'X-WP-TotalPages', 'Link', 'Location' ) as $name ) {
		$value = wp_remote_retrieve_header( $response, strtolower( $name ) );
		if ( '' !== $value ) {
			$response_headers[ $name ] = is_array( $value ) ? implode( ', ', $value ) : $value;
		}
	}
	return array(
		'data'    => $data,
		'status'  => $status_code,
		'headers' => $response_headers,
	);
}

/**
 * Return an upstream error message that is safe to pass back to the caller.
 *
 * WordPress REST error messages are written for consumers, so they are kept
 * when short, single-line plain text. Anything that looks like it carries a
 * credential (authorization headers, bearer tokens, cookies, passwords,
 * secrets, API keys) or is oversized returns '' so the caller keeps the
 * generic message.
 *
 * @param string $message Upstream error message.
 * @return string Safe message, or '' when it must not be reflected.
 */
function ec_cross_site_safe_upstream_message( string $message ): string {
	$message = trim( wp_strip_all_tags( $message ) );
	if ( '' === $message || strlen( $message ) > 300 || preg_match( '/[\r\n]/', $message ) ) {
		return '';
	}
	if ( preg_match( '/authorization|bearer\s|cookie|passw(or)?d|secret|api[_\s-]?key|private[_\s-]?key|access[_\s-]?token|\bsk-[a-z0-9]/i', $message ) ) {
		return '';
	}
	return $message;
}

/** Preserve only the structured confirmation challenge across the transport. */
function ec_cross_site_confirmation_error_data( string $code, $data ): array {
	return 'human_confirmation_required' === $code && is_array( $data['confirmation'] ?? null )
		? array( 'confirmation' => $data['confirmation'] )
		: array();
}

/**
 * Build auth headers for cross-site requests.
 *
 * Uses two strategies:
 * 1. If the current request has cookies (browser context), forward them.
 * 2. Always include a signed internal user header for server-to-server trust.
 *
 * The target site's `ec_cross_site_authenticate_internal_request` hook
 * validates the HMAC and sets the current user.
 *
 * @param int $user_id User ID to authenticate as.
 * @return array Headers array.
 */
function ec_cross_site_build_auth_headers( int $user_id ): array {
	$headers = array();

	// Strategy 1: Forward cookies from browser requests.
	if ( ! empty( $_SERVER['HTTP_COOKIE'] ) ) {
		$headers['Cookie'] = $_SERVER['HTTP_COOKIE'];
	}

	// Forward the nonce if present in the original request.
	if ( ! empty( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
		$headers['X-WP-Nonce'] = $_SERVER['HTTP_X_WP_NONCE'];
	}

	// Strategy 2: Signed internal user header (works without cookies).
	if ( $user_id > 0 ) {
		$timestamp = time();
		$nonce     = bin2hex( random_bytes( 16 ) );
		$signature = ec_cross_site_sign_request( $user_id, $timestamp, $nonce );

		$headers['X-EC-Internal-Nonce']     = $nonce;
		$headers['X-EC-Internal-User']      = (string) $user_id;
		$headers['X-EC-Internal-Timestamp'] = (string) $timestamp;
		$headers['X-EC-Internal-Signature'] = $signature;
	}

	return $headers;
}

/**
 * Generate an HMAC signature for internal cross-site auth.
 *
 * Uses a purpose-derived network key, never AUTH_SALT directly. Deployments
 * may set EC_CROSS_SITE_INTERNAL_SECRET to independent random secret material.
 * The nonce makes each signed assertion unique, including within one second.
 *
 * @param int $user_id   User ID to sign.
 * @param int $timestamp Unix timestamp.
 * @return string HMAC-SHA256 hex signature.
 */
function ec_cross_site_sign_request( int $user_id, int $timestamp, string $nonce = '' ): string {
	$material = defined( 'EC_CROSS_SITE_INTERNAL_SECRET' ) ? EC_CROSS_SITE_INTERNAL_SECRET : wp_salt( 'auth' );
	$secret   = hash_hmac( 'sha256', 'ec-cross-site-internal-v2', $material, true );
	$payload  = sprintf( 'ec-internal-v2:%d:%d:%s', $user_id, $timestamp, $nonce );

	return hash_hmac( 'sha256', $payload, $secret );
}

/**
 * Verify an HMAC signature from an internal cross-site request.
 *
 * @param int    $user_id   Claimed user ID.
 * @param int    $timestamp Request timestamp.
 * @param string $signature HMAC signature to verify.
 * @return bool True if valid and not expired (5 minute window).
 */
function ec_cross_site_verify_signature( int $user_id, int $timestamp, string $signature, ?string $nonce = null ): bool {
	// Read from the incoming request for existing independent permission checks.
	$nonce = $nonce ?? ( $_SERVER['HTTP_X_EC_INTERNAL_NONCE'] ?? '' );
	if ( $user_id <= 0 || ! is_string( $nonce ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $nonce ) || abs( time() - $timestamp ) > 300 ) {
		return false;
	}

	$expected = ec_cross_site_sign_request( $user_id, $timestamp, $nonce );

	return hash_equals( $expected, $signature );
}

/**
 * Consume an internal assertion atomically in shared network storage.
 *
 * A network option uses a unique option_name in the main site's options table,
 * so simultaneous requests (even to different subsites) cannot both succeed.
 * Markers live until the assertion's entire validity window, including allowed
 * clock skew, has ended.
 *
 * A write that errors is retried, bounded, before the request is denied
 * (extrachill#2666): one marker write runs on every internal request, reads
 * included, so a transient storage error (a MariaDB deadlock or lock wait, a
 * SQLite I/O error under the rig's multi-process sandbox) must not read as a
 * forged or replayed assertion.
 *
 * A write can report an error and still land (SQLite commits the row, then
 * fails syncing the journal). Each consumer therefore stores its own random
 * claim with the expiry ("<expiry>:<claim>"). When a write errors or inserts
 * nothing, the stored value is read back: only this request's own claim
 * admits it. Any other value is a replay and is denied at once, so a retry
 * never admits a second request.
 *
 * @param string $signature Verified signature.
 * @param int    $timestamp Signed timestamp.
 * @return string 'consumed', 'replay' (another request holds the marker) or
 *                'unavailable' (storage kept failing; fail closed).
 */
function ec_cross_site_consume_internal_signature( string $signature, int $timestamp ): string {
	global $wpdb;

	if ( ! ( $wpdb instanceof wpdb ) ) {
		return 'unavailable';
	}

	$table    = $wpdb->get_blog_prefix( get_main_site_id() ) . 'options';
	$name     = '_ec_internal_replay_' . hash( 'sha256', $signature );
	$claim    = sprintf( '%010d', $timestamp + 300 ) . ':' . bin2hex( random_bytes( 16 ) );
	$attempts = 3;
	for ( $attempt = 1; ; ++$attempt ) {
		$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Unique key is the atomic replay boundary.
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s)',
				$table,
				$name,
				$claim,
				'off'
			)
		);
		if ( 1 === $inserted && empty( $wpdb->last_error ) ) {
			break;
		}

		// Errored, or nothing inserted: whose marker is stored, if any?
		$stored     = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must read the replay boundary itself, uncached.
			$wpdb->prepare( 'SELECT `option_value` FROM %i WHERE `option_name` = %s', $table, $name )
		);
		$read_error = ! empty( $wpdb->last_error );
		if ( ! $read_error && is_string( $stored ) ) {
			if ( hash_equals( $stored, $claim ) ) {
				break; // This request's write landed.
			}
			return 'replay';
		}
		// The read failed, or no marker exists despite the write: retry.
		if ( $attempt >= $attempts ) {
			return 'unavailable';
		}
		usleep( 50000 * $attempt );
	}

	// Bounded cleanup of expired markers; never remove a still-valid assertion.
	// Values start with a fixed-width expiry, so a string comparison orders them.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Internal replay marker garbage collection.
		$wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s AND option_value < %s LIMIT 100',
			$table,
			$wpdb->esc_like( '_ec_internal_replay_' ) . '%',
			sprintf( '%010d', time() )
		)
	);

	return 'consumed';
}

/**
 * Authenticate internal cross-site requests.
 *
 * Hooked early into `rest_authentication_errors` to check for the
 * X-EC-Internal-* headers and set the current user if valid.
 *
 * Only trusts requests from localhost (127.0.0.1 / ::1).
 *
 * @param WP_Error|null|true $result Existing auth result.
 * @return WP_Error|null|true Auth result.
 */
function ec_cross_site_authenticate_internal_request( $result ) {
	// Don't override if already authenticated.
	if ( null !== $result ) {
		return $result;
	}

	// Check for internal headers.
	$user_id   = isset( $_SERVER['HTTP_X_EC_INTERNAL_USER'] ) ? (int) $_SERVER['HTTP_X_EC_INTERNAL_USER'] : 0;
	$timestamp = isset( $_SERVER['HTTP_X_EC_INTERNAL_TIMESTAMP'] ) ? (int) $_SERVER['HTTP_X_EC_INTERNAL_TIMESTAMP'] : 0;
	$signature = isset( $_SERVER['HTTP_X_EC_INTERNAL_SIGNATURE'] ) ? sanitize_text_field( $_SERVER['HTTP_X_EC_INTERNAL_SIGNATURE'] ) : '';

	if ( ! $user_id || ! $timestamp || ! $signature ) {
		return $result;
	}

	// Only trust requests from localhost.
	$remote_ip = $_SERVER['REMOTE_ADDR'] ?? '';
	if ( ! in_array( $remote_ip, array( '127.0.0.1', '::1' ), true ) ) {
		return $result;
	}

	// Verify the HMAC signature.
	if ( ! ec_cross_site_verify_signature( $user_id, $timestamp, $signature ) ) {
		return new WP_Error(
			'ec_internal_auth_failed',
			'Internal cross-site authentication failed.',
			array( 'status' => 403 )
		);
	}

	// Verify user exists.
	$user = get_user_by( 'id', $user_id );
	if ( ! $user ) {
		return new WP_Error(
			'ec_internal_user_not_found',
			'Internal auth user not found.',
			array( 'status' => 403 )
		);
	}

	// Consume only after cryptographic and user checks. Plain signature verification
	// remains side-effect-free for downstream permission callbacks.
	$consumed = ec_cross_site_consume_internal_signature( $signature, $timestamp );
	if ( 'unavailable' === $consumed ) {
		// Still denied, but as what it is: storage, not a bad assertion.
		return new WP_Error(
			'ec_internal_auth_unavailable',
			'Internal cross-site authentication is temporarily unavailable.',
			array(
				'status'    => 503,
				'retryable' => true,
			)
		);
	}
	if ( 'consumed' !== $consumed ) {
		return new WP_Error(
			'ec_internal_auth_failed',
			'Internal cross-site authentication failed.',
			array( 'status' => 403 )
		);
	}

	// Set the current user — this request is trusted.
	wp_set_current_user( $user_id );

	return true;
}
add_filter( 'rest_authentication_errors', 'ec_cross_site_authenticate_internal_request', 5 );

<?php
/**
 * REST user-enumeration guard.
 *
 * Core exposes `GET /wp/v2/users` and `GET /wp/v2/users/<id>` to anonymous
 * visitors for any account with published posts, and the response carries
 * `slug` (the login name for most accounts). Scanners use it to resolve user
 * IDs to login names before firing password-reset / brute-force attempts.
 *
 * This guard wraps the READABLE handlers' permission callbacks on those two
 * routes so anonymous requests are refused with a 401 `rest_user_cannot_view`.
 * Routes are NOT unregistered: logged-in requests (any role, cookie or bearer
 * auth) fall through to core's original permission callback unchanged, and
 * `/wp/v2/users/me` is a separate route that is left untouched.
 *
 * Note: the `?author=N` → `/author/<slug>/` redirect is intentionally left
 * open — author archives and bylines publish the same slug publicly, so
 * closing the redirect would not remove the slug from the public surface.
 *
 * @package ExtraChill\Users
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes whose read handlers require an authenticated user.
 *
 * @return string[]
 */
function extrachill_users_rest_guarded_user_routes() {
	return array(
		'/wp/v2/users',
		'/wp/v2/users/(?P<id>[\d]+)',
	);
}

/**
 * Whether a route handler's methods include GET.
 *
 * @param mixed $methods Handler `methods` value (string, list, or method map).
 * @return bool
 */
function extrachill_users_rest_handler_is_readable( $methods ) {
	if ( is_string( $methods ) ) {
		$methods = array_map( 'trim', explode( ',', $methods ) );
	} elseif ( is_array( $methods ) ) {
		// Normalised handlers use a method => true map; raw ones use a list.
		$methods = array_merge( array_keys( $methods ), array_values( $methods ) );
	} else {
		return false;
	}

	foreach ( $methods as $method ) {
		if ( is_string( $method ) && 'GET' === strtoupper( $method ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Wrap read permission callbacks on the core user routes.
 *
 * @param array $endpoints Registered REST endpoints.
 * @return array
 */
function extrachill_users_guard_rest_user_endpoints( $endpoints ) {
	if ( ! is_array( $endpoints ) ) {
		return $endpoints;
	}

	foreach ( extrachill_users_rest_guarded_user_routes() as $route ) {
		if ( empty( $endpoints[ $route ] ) || ! is_array( $endpoints[ $route ] ) ) {
			continue;
		}

		foreach ( $endpoints[ $route ] as $key => $handler ) {
			// Non-numeric keys are route options (e.g. schema), not handlers.
			if ( ! is_int( $key ) || ! is_array( $handler ) ) {
				continue;
			}
			if ( ! extrachill_users_rest_handler_is_readable( $handler['methods'] ?? 'GET' ) ) {
				continue;
			}

			$original = $handler['permission_callback'] ?? null;

			$endpoints[ $route ][ $key ]['permission_callback'] = static function ( $request ) use ( $original ) {
				if ( ! is_user_logged_in() ) {
					return new WP_Error(
						'rest_user_cannot_view',
						__( 'Sorry, you are not allowed to list users.', 'extrachill-users' ),
						array( 'status' => rest_authorization_required_code() )
					);
				}

				if ( is_callable( $original ) ) {
					return call_user_func( $original, $request );
				}

				return true;
			};
		}
	}

	return $endpoints;
}
add_filter( 'rest_endpoints', 'extrachill_users_guard_rest_user_endpoints', 99 );

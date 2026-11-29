<?php
/**
 * Browser access to WooCommerce's Store API from the Extra Chill network.
 *
 * @package ExtraChillShop
 */

use Automattic\WooCommerce\StoreApi\Authentication;
use Automattic\WooCommerce\StoreApi\StoreApi;

defined( 'ABSPATH' ) || exit;

add_action( 'rest_api_init', 'extrachill_shop_register_store_api_cors', 20 );

/** Replace only the CORS sender, leaving WooCommerce authentication and token headers intact. */
function extrachill_shop_register_store_api_cors() {
	if ( ! extrachill_shop_is_store_api_route( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ) || ! class_exists( StoreApi::class ) ) {
		return;
	}

	// WooCommerce installs its sender at rest_api_init priority 11. It can
	// reflect foreign origins (preflight or Cart-Token) and exits on preflight.
	$authentication = StoreApi::container()->get( Authentication::class );
	remove_filter( 'rest_pre_serve_request', array( $authentication, 'send_cors_headers' ), 10 );
	remove_filter( 'rest_pre_serve_request', 'rest_send_cors_headers', 10 );
	add_filter( 'rest_pre_serve_request', 'extrachill_shop_send_store_api_cors', 10, 4 );
}

/**
 * Check the REST route prefix, not the URL path or a substring.
 *
 * @param mixed $route REST route; query vars are not guaranteed strings.
 * @return bool
 */
function extrachill_shop_is_store_api_route( $route ): bool {
	return is_string( $route ) && 0 === stripos( $route, '/wc/store/' );
}

/**
 * Whether the current WooCommerce cart was loaded by the Store API.
 *
 * WooCommerce leaves the cart unset outside cart-loading requests, so check
 * it before reading its context.
 *
 * @return bool
 */
function extrachill_shop_is_store_api_cart(): bool {
	$cart = function_exists( 'WC' ) ? WC()->cart : null;
	return $cart instanceof WC_Cart && 'store-api' === $cart->cart_context;
}

/**
 * Allow only HTTPS origins registered as sites on the current network.
 *
 * @param string $origin Browser Origin header.
 * @return bool
 */
function extrachill_shop_is_network_store_origin( string $origin ): bool {
	if ( ! is_multisite() || ! preg_match( '/\Ahttps:\/\/([a-z0-9.-]+)\z/i', $origin, $matches ) ) {
		return false;
	}

	return (bool) get_sites(
		array(
			'network_id' => get_current_network_id(),
			'domain'     => strtolower( $matches[1] ),
			'archived'   => 0,
			'deleted'    => 0,
			'spam'       => 0,
			'fields'     => 'ids',
			'number'     => 1,
		)
	);
}

/**
 * Send Store API CORS headers, including on a preflight or an error response.
 *
 * @param bool             $served  Whether the response has been served.
 * @param WP_HTTP_Response $result  Response object.
 * @param WP_REST_Request  $request REST request.
 * @param WP_REST_Server   $server  REST server.
 * @return bool
 */
function extrachill_shop_send_store_api_cors( $served, $result, $request, $server ) {
	if ( ! extrachill_shop_is_store_api_route( $request->get_route() ) ) {
		return $served;
	}

	$origin = (string) $request->get_header( 'Origin' );
	$vary   = $result->get_headers()['Vary'] ?? '';
	$server->send_header( 'Vary', $vary ? $vary . ', Origin' : 'Origin' );
	if ( extrachill_shop_is_network_store_origin( $origin ) ) {
		$server->send_header( 'Access-Control-Allow-Origin', $origin );
		$server->send_header( 'Access-Control-Allow-Credentials', 'true' );
		$server->send_header( 'Access-Control-Allow-Methods', 'OPTIONS, GET, POST, PUT, PATCH, DELETE' );
	}

	// Match WooCommerce's preflight body suppression, even with a REST method override.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Exact comparison with a fixed method, never output.
	return $served || ( 'OPTIONS' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && '' !== $origin && $request->get_header( 'Access-Control-Request-Method' ) );
}

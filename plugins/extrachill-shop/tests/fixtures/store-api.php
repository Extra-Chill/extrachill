<?php
/**
 * Store API hook-boundary doubles (the plugin's PHPUnit suite does not boot WooCommerce).
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles.

namespace Automattic\WooCommerce\StoreApi\Exceptions {
	class RouteException extends \RuntimeException {
		public function __construct( private string $error_code, string $message, int $status ) {
			parent::__construct( $message, $status );
		}

		public function getErrorCode() {
			return $this->error_code;
		}
	}
}

namespace Automattic\WooCommerce\StoreApi {
	class Authentication {
		public function init() {
			if ( str_starts_with( $GLOBALS['wp']->query_vars['rest_route'] ?? '', '/wc/store/' ) ) {
				\remove_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );
				\add_filter( 'rest_pre_serve_request', array( $this, 'send_cors_headers' ), 10, 4 );
				\add_filter( 'rest_allowed_cors_headers', static fn( $headers ) => array_merge( $headers, array( 'Cart-Token', 'Nonce' ) ) );
				\add_filter( 'rest_exposed_cors_headers', static fn( $headers ) => array_merge( $headers, array( 'Cart-Token' ) ) );
			}
		}

		public function send_cors_headers() {}
	}

	class StoreApi {
		public static function container() {
			return new class() {
				public function get( $class ) {
					static $authentication;
					return $authentication ??= new $class();
				}
			};
		}
	}
}

namespace {
	function wc_get_product_id_by_sku( $sku ) {
		return (int) array_search( $sku, $GLOBALS['test_product_skus'] ?? array(), true );
	}
	function get_user_by( $field, $value ) {
		return 'login' === $field && 'buyer' === $value ? (object) array( 'user_login' => $value ) : false;
	}
	function is_multisite() {
		return true;
	}
	function get_current_network_id() {
		return 3;
	}
	function get_sites( $args ) {
		return 3 === $args['network_id'] ? ( $GLOBALS['store_api_sites'][ $args['domain'] ] ?? array() ) : array();
	}
	if ( ! class_exists( 'WC_Cart' ) ) {
		// Minimal cart double: the plugin reads the context and items only.
		class WC_Cart {
			public $cart_context = 'shortcode';
			public $items        = array();
			public function get_cart() {
				return $this->items;
			}
		}
	}
}

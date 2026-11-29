<?php
/**
 * Store API hook-boundary doubles (the plugin's PHPUnit suite does not boot WooCommerce).
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles.

namespace Automattic\WooCommerce\StoreApi\Exceptions {
	class RouteException extends \RuntimeException {
		public function __construct( public string $error_code, string $message, int $status ) {
			parent::__construct( $message, $status );
		}
	}
}

namespace Automattic\WooCommerce\StoreApi {
	class Authentication {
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
	function WC() {
		return (object) array( 'cart' => $GLOBALS['store_api_cart'] ?? null );
	}
	function wc_add_notice( $message, $type ) {
		$GLOBALS['store_api_notices'][ $type ][] = $message;
	}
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
	function remove_filter( $hook, $callback, $priority = 10 ) {
		$GLOBALS['test_filters'][ $hook ] = array_filter(
			$GLOBALS['test_filters'][ $hook ] ?? array(),
			static fn( $filter ) => $filter['callback'] !== $callback || $filter['priority'] !== $priority
		);
	}
}

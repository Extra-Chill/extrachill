<?php
/**
 * Narrow checkout boundary doubles; WooCommerce is not loaded by the unit suite.
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles for external APIs.
namespace Automattic\WooCommerce\StoreApi\Exceptions {
	class RouteException extends \RuntimeException {
		public function __construct( public string $error_code, string $message, int $status ) {
			parent::__construct( $message, $status );
		}
	}
}

namespace Automattic\WooCommerce\Blocks {
	class Package {
		public static function container() {
			return new self();
		}

		public function get( $class ) {
			return new $class();
		}
	}
}

namespace Automattic\WooCommerce\Blocks\Domain\Services {
	class CheckoutFields {
		public function get_field_from_object( $key, $order ) {
			return '1' === $order->get_meta( '_wc_other/' . $key );
		}
	}
}

namespace {
	function wp_generate_uuid4() {
		return '44643b55-78b8-4105-9937-fdd427302585';
	}

	function WC() {
		return (object) array(
			'cart'      => $GLOBALS['test_presale_cart'] ?? null,
			'countries' => new class() {
				public function get_shipping_countries() { return array( 'US' => 'United States' ); }
			},
		);
	}

	function get_the_title( $id ) {
		return get_post( $id )->post_title;
	}

	function woocommerce_register_additional_checkout_field( $field ) {
		$GLOBALS['test_presale_field'] = $field;
	}

	class WP_REST_Request {
		public function __construct( private string $method, private array $fields = array() ) {}
		public function get_method() { return $this->method; }
		public function get_param( $key ) { return 'additional_fields' === $key ? $this->fields : null; }
	}

	if ( ! class_exists( 'WC_Order' ) ) {
		class WC_Order {}
	}
	if ( ! class_exists( 'WC_Cart' ) ) {
		class WC_Cart {}
	}


	// Subclass, so it coexists with other tests' WC_Order stand-ins.
	class PresaleTestOrder extends WC_Order {
		public array $meta = array();
		public bool $saved = false;
		public function __construct( private array $items ) {}
		public function get_items() { return $this->items; }
		public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
		public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
		public function save() { $this->saved = true; }
	}
}

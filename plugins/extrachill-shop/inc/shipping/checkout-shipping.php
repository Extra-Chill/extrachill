<?php
/**
 * Checkout Shipping Integration
 *
 * Custom WooCommerce shipping method: one flat rate per order (a cart holds a
 * single seller), free when every item ships free, US-only.
 *
 * @package ExtraChill\Shop
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register custom shipping method.
 */
add_filter( 'woocommerce_shipping_methods', 'extrachill_shop_register_shipping_method' );

function extrachill_shop_register_shipping_method( $methods ) {
	$methods['extrachill_artist_shipping'] = 'ExtraChill_Artist_Shipping_Method';
	return $methods;
}

/**
 * Load shipping method class.
 */
add_action( 'woocommerce_shipping_init', 'extrachill_shop_shipping_method_init' );

function extrachill_shop_shipping_method_init() {
	if ( class_exists( 'ExtraChill_Artist_Shipping_Method' ) ) {
		return;
	}

	require_once __DIR__ . '/class-extrachill-artist-shipping-method.php';
}

/**
 * Whether every product in a list ships free.
 *
 * The one rule behind the cart's shipping rate and Buy now orders. An empty
 * list does not ship free.
 *
 * @param int[] $product_ids Product (parent) IDs.
 * @return bool
 */
function extrachill_shop_products_ship_free( array $product_ids ) {
	$product_ids = array_filter( array_map( 'absint', $product_ids ) );
	if ( ! $product_ids ) {
		return false;
	}
	foreach ( $product_ids as $product_id ) {
		if ( '1' !== get_post_meta( $product_id, '_ships_free', true ) ) {
			return false;
		}
	}
	return true;
}

/**
 * The order-level shipping charge for a list of products, in dollars.
 *
 * A cart or order holds one seller (extrachill_shop_single_seller()), so it
 * ships as one parcel at the flat rate, or free when every item ships free.
 *
 * @param int[] $product_ids Product (parent) IDs.
 * @return float
 */
function extrachill_shop_products_shipping_cost( array $product_ids ) {
	return extrachill_shop_products_ship_free( $product_ids ) ? 0.0 : (float) extrachill_shop_get_flat_rate_per_artist();
}

/**
 * Whether every product on an order ships free.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function extrachill_shop_order_ships_free( $order ) {
	$ids = array();
	foreach ( $order->get_items() as $item ) {
		if ( is_callable( array( $item, 'get_product_id' ) ) ) {
			$ids[] = (int) $item->get_product_id();
		}
	}
	return extrachill_shop_products_ship_free( $ids );
}

/**
 * Check if cart contains only "ships free" products.
 *
 * @return bool True if all cart products have ships_free meta.
 */
function extrachill_shop_cart_ships_free() {
	if ( ! function_exists( 'WC' ) ) {
		return false;
	}
	/** @var WC_Cart|null $cart Null outside a cart-loaded request. */
	$cart = WC()->cart;
	if ( ! $cart ) {
		return false;
	}

	return extrachill_shop_products_ship_free( array_column( $cart->get_cart(), 'product_id' ) );
}

/**
 * Validate shipping address is US-only at checkout.
 */
add_action( 'woocommerce_after_checkout_validation', 'extrachill_shop_validate_us_shipping', 10, 2 );

function extrachill_shop_validate_us_shipping( $data, $errors ) {
	$shipping_country = $data['shipping_country'] ?? $data['billing_country'] ?? '';

	if ( ! empty( $shipping_country ) && 'US' !== $shipping_country ) {
		$errors->add(
			'shipping_country',
			__( 'Sorry, we currently only ship to addresses within the United States.', 'extrachill-shop' )
		);
	}
}

/**
 * Restrict shipping to US only in available countries.
 */
add_filter( 'woocommerce_countries_allowed_countries', 'extrachill_shop_restrict_shipping_countries' );

function extrachill_shop_restrict_shipping_countries( $countries ) {
	return array( 'US' => $countries['US'] ?? 'United States' );
}

/**
 * Restrict shipping zones to US only.
 */
add_filter( 'woocommerce_shipping_countries', 'extrachill_shop_restrict_shipping_countries' );

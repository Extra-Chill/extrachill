<?php
/**
 * Buy now: one product straight to Stripe hosted checkout, no cart.
 *
 * Builds a pending Woo order for the product, adds the shipping line by the
 * same rule as the shipping method, then hands the order to
 * extrachill_shop_start_merch_checkout() so fees, the shipping hold and
 * seller routing stay in one place. Stripe collects the shipping address,
 * which fulfilment copies onto the order (see checkout-handler.php).
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/core/presale.php';

/**
 * Start a Buy now checkout for one product.
 *
 * An in-person checkout (`in_person` true) is for a seller handing the item
 * over at a show: the product must be offered in person, the order charges
 * no shipping, and Stripe collects only email and phone.
 *
 * @param array $input {product, variation?, size?, quantity?, email?, return_url?, in_person?}.
 * @return array{checkout_url: string, session_id: string}|WP_Error
 */
function extrachill_shop_start_buy_now_checkout( array $input ) {
	$order = extrachill_shop_create_buy_now_order( $input );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	$session = extrachill_shop_start_merch_checkout( $order );
	if ( is_wp_error( $session ) ) {
		$order->delete( true );
		$status = in_array( $session->get_error_code(), array( 'seller_payments_unavailable', 'mixed_sellers' ), true ) ? 409 : 502;
		return new WP_Error( $session->get_error_code(), $session->get_error_message(), array( 'status' => $status ) );
	}
	return array(
		'checkout_url' => (string) $session->url,
		'session_id'   => (string) $session->id,
	);
}

/**
 * Build and reserve the same pending Buy now order for hosted or wallet payment.
 *
 * @param array $input  Buy now product selection and optional checkout fields.
 * @param bool  $wallet Whether this order is exclusive to the wallet flow.
 * @return WC_Order|WP_Error
 */
function extrachill_shop_create_buy_now_order( array $input, bool $wallet = false ) {
	$quantity = $input['quantity'] ?? 1;
	if ( ! is_int( $quantity ) || $quantity < 1 || $quantity > 10 ) {
		return new WP_Error( 'invalid_quantity', 'Choose a quantity from 1 to 10.', array( 'status' => 400 ) );
	}
	$email = trim( (string) ( $input['email'] ?? '' ) );
	if ( '' !== $email && ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', 'Enter a valid email address.', array( 'status' => 400 ) );
	}
	$return_url = '';
	if ( isset( $input['return_url'] ) && '' !== trim( (string) $input['return_url'] ) ) {
		$return_url = extrachill_shop_validate_return_url( (string) $input['return_url'] );
		if ( is_wp_error( $return_url ) ) {
			return $return_url;
		}
	}

	$item = extrachill_shop_buy_now_item( (int) ( $input['product'] ?? 0 ), $input );
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	list( $parent, $purchasable ) = $item;

	$in_person = ! empty( $input['in_person'] );
	if ( $in_person && ! extrachill_shop_product_allows_in_person( $parent->get_id() ) ) {
		return new WP_Error( 'in_person_unavailable', 'This product is not sold in person.', array( 'status' => 409 ) );
	}
	if ( extrachill_shop_presale_settings( (int) $parent->get_id() )['presale'] ) {
		return new WP_Error( 'presale_requires_cart', __( 'Add this presale product to your cart to review and accept its shipping terms.', 'extrachill-shop' ), array( 'status' => 400 ) );
	}
	if ( $wallet && ( $in_person || extrachill_shop_product_allows_in_person( $parent->get_id() ) || ! $purchasable->needs_shipping() ) ) {
		return new WP_Error( 'wallet_unavailable', 'Use regular checkout for this product.', array( 'status' => 409 ) );
	}
	if ( ! $purchasable->is_in_stock() || ! $purchasable->has_enough_stock( $quantity ) ) {
		return new WP_Error( 'out_of_stock', 'Not enough of this item is in stock.', array( 'status' => 409 ) );
	}

	$order = wc_create_order(
		array(
			'status'      => 'pending',
			'customer_id' => get_current_user_id(),
			'created_via' => 'extrachill_buy_now',
		)
	);
	if ( is_wp_error( $order ) ) {
		return new WP_Error( 'merch_checkout_failed', 'Checkout failed. Please try again.', array( 'status' => 502 ) );
	}
	$order->add_product( $purchasable, $quantity );
	if ( '' !== $email ) {
		$order->set_billing_email( $email );
	}
	if ( $in_person ) {
		// Handed over at the sale: no shipping line and no address to collect.
		$order->update_meta_data( EXTRACHILL_SHOP_IN_PERSON_ORDER_META, 'yes' );
	} elseif ( $purchasable->needs_shipping() ) {
		$order->update_meta_data( EXTRACHILL_SHOP_COLLECT_SHIPPING_META, 'yes' );
		$cost = extrachill_shop_products_shipping_cost( array( $parent->get_id() ) );
		if ( $cost > 0 ) {
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_method_title( 'Shipping' );
			$shipping->set_method_id( 'extrachill_artist_shipping' );
			$shipping->set_total( (string) $cost );
			$order->add_item( $shipping );
		}
	}
	if ( '' !== $return_url ) {
		$order->update_meta_data( EXTRACHILL_SHOP_RETURN_URL_META, $return_url );
	}
	// ExtraChill_Merch_Gateway::ID; the gateway class loads only with Woo's gateways.
	$order->set_payment_method( 'extrachill_stripe_checkout' );
	$order->set_payment_method_title( $wallet ? 'Express Checkout' : 'Card' );
	if ( $wallet ) {
		$order->update_meta_data( '_extrachill_wallet_order', 'yes' );
	}
	// Stripe charges no tax here; totals are items plus shipping.
	$order->calculate_totals( false );
	$order->save();

	// Hold the stock while the buyer pays, as the Woo checkout does.
	if ( function_exists( 'wc_reserve_stock_for_order' ) ) {
		try {
			wc_reserve_stock_for_order( $order );
		} catch ( \Exception $e ) {
			$order->delete( true );
			return new WP_Error( 'out_of_stock', 'Not enough of this item is in stock.', array( 'status' => 409 ) );
		}
	}

	return $order;
}

/**
 * The product to buy and the purchasable item (the variation for a sized
 * product).
 *
 * @param int   $product_id Product ID.
 * @param array $input      Ability input (`variation` or `size`).
 * @return array{0: WC_Product, 1: WC_Product}|WP_Error
 */
function extrachill_shop_buy_now_item( int $product_id, array $input ) {
	$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
	if ( ! $product || 'publish' !== $product->get_status() || $product->is_type( 'variation' ) ) {
		return new WP_Error( 'product_not_found', 'This product is not available.', array( 'status' => 404 ) );
	}
	if ( in_array( $product_id, extrachill_shop_buy_now_excluded_products(), true ) ) {
		return new WP_Error( 'product_not_available', 'This product cannot be bought here.', array( 'status' => 400 ) );
	}
	$purchasable = $product;
	if ( $product->is_type( 'variable' ) ) {
		$variation_id = extrachill_shop_buy_now_variation_id( $product, $input );
		if ( is_wp_error( $variation_id ) ) {
			return $variation_id;
		}
		$purchasable = wc_get_product( $variation_id );
		if ( ! $purchasable ) {
			return new WP_Error( 'size_not_available', 'That size is not available.', array( 'status' => 400 ) );
		}
	} elseif ( ! empty( $input['variation'] ) || ( isset( $input['size'] ) && '' !== trim( (string) $input['size'] ) ) ) {
		return new WP_Error( 'size_not_available', 'This product does not come in sizes.', array( 'status' => 400 ) );
	}
	if ( ! $purchasable->is_purchasable() ) {
		return new WP_Error( 'product_not_available', 'This product is not available.', array( 'status' => 409 ) );
	}
	return array( $product, $purchasable );
}

/**
 * The variation a variable product's Buy now asks for, by ID or size.
 *
 * @param WC_Product $product Variable product.
 * @param array      $input   Ability input.
 * @return int|WP_Error
 */
function extrachill_shop_buy_now_variation_id( $product, array $input ) {
	$children = array_map( 'intval', (array) $product->get_children() );
	if ( ! empty( $input['variation'] ) ) {
		$variation = (int) $input['variation'];
		return in_array( $variation, $children, true ) ? $variation : new WP_Error( 'size_not_available', 'That size is not available.', array( 'status' => 400 ) );
	}
	$size = sanitize_title( (string) ( $input['size'] ?? '' ) );
	if ( '' === $size ) {
		return new WP_Error( 'size_required', 'Choose a size.', array( 'status' => 400 ) );
	}
	foreach ( $children as $child ) {
		if ( sanitize_title( (string) get_post_meta( $child, 'attribute_pa_size', true ) ) === $size ) {
			return $child;
		}
	}
	return new WP_Error( 'size_not_available', 'That size is not available.', array( 'status' => 400 ) );
}

/**
 * Platform products with their own purchase flows (priority boost needs an
 * event, lifetime membership a user), so Buy now refuses them.
 *
 * @return int[]
 */
function extrachill_shop_buy_now_excluded_products() {
	$ids = array();
	foreach ( array( 'extrachill_shop_get_priority_boost_product_id', 'extrachill_shop_get_lifetime_membership_product_id' ) as $getter ) {
		// Product files load with the plugin, but not in every runtime (tests).
		if ( function_exists( $getter ) ) { // @phpstan-ignore function.alreadyNarrowedType
			$ids[] = (int) $getter();
		}
	}
	return array_values( array_filter( $ids ) );
}

/**
 * Validate a Buy now return URL: http(s) on a network host.
 *
 * @param string $url Page that started the checkout.
 * @return string|WP_Error
 */
function extrachill_shop_validate_return_url( string $url ) {
	$url    = trim( $url );
	$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$hosts  = function_exists( 'ec_get_allowed_redirect_hosts' ) ? (array) ec_get_allowed_redirect_hosts() : array();

	$hosts[] = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$hosts   = array_map( 'strtolower', array_filter( $hosts ) );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || ! in_array( $host, $hosts, true ) || strlen( $url ) > 2000 ) {
		return new WP_Error( 'invalid_return_url', 'The return page must be on Extra Chill.', array( 'status' => 400 ) );
	}
	return $url;
}

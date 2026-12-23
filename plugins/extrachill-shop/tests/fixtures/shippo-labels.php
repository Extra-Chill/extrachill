<?php
/**
 * Shippo doubles and the label code host tests share.
 *
 * @package ExtraChillShop
 */

// phpcs:disable -- Test doubles and WordPress/WooCommerce stubs.
if ( ! function_exists( 'extrachill_shop_is_shippo_configured' ) ) {
	function extrachill_shop_is_shippo_configured() { return true; }
}
if ( ! function_exists( 'extrachill_shop_shippo_quote_label' ) ) {
	/** Captures the shipment; quotes `$GLOBALS['shippo_quote_cost']`, else the test label's cost, else $4.35. */
	function extrachill_shop_shippo_quote_label( $from, $to, $parcel = null ) {
		$GLOBALS['shipping_from']   = $from;
		$GLOBALS['shipping_parcel'] = $parcel;
		return array(
			'rate_id' => 'rate_test',
			'cost'    => (float) ( $GLOBALS['shippo_quote_cost'] ?? $GLOBALS['shippo_label_result']['cost'] ?? 4.35 ),
			'carrier' => 'USPS',
			'service' => 'Ground Advantage',
		);
	}
}
if ( ! function_exists( 'extrachill_shop_shippo_buy_label' ) ) {
	/** Counts purchases; returns `$GLOBALS['shippo_label_result']` when a test sets one. */
	function extrachill_shop_shippo_buy_label( array $quote ) {
		$GLOBALS['shippo_labels_bought'] = ( $GLOBALS['shippo_labels_bought'] ?? 0 ) + 1;
		return $GLOBALS['shippo_label_result'] ?? new WP_Error( 'shippo_test', 'Captured shipment.' );
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return in_array( $capability, $GLOBALS['operator_caps'] ?? array(), true );
	}
}
require_once dirname( __DIR__, 2 ) . '/inc/core/shop-manager.php';
require_once dirname( __DIR__, 2 ) . '/inc/core/order-seller-index.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/shop-list-orders.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/shop-get-shipping-address.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/shop-update-shipping-address.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/shop-create-shipping-label.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/shop-update-order-status.php';

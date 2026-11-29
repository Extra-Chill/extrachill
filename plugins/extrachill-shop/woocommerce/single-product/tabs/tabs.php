<?php
/**
 * Single Product tabs rendered through the theme's `extrachill_ui_tabs()`.
 *
 * This template overrides WooCommerce's default tabs to use the theme's
 * server-rendered responsive tabs (`extrachill/ui` Interactivity store) for
 * visual consistency across the Extra Chill platform.
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package ExtraChillShop
 * @version 9.8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filter tabs and allow third parties to add their own.
 *
 * Each tab is an array containing title, callback and priority.
 *
 * @see woocommerce_default_product_tabs()
 */
$product_tabs = apply_filters( 'woocommerce_product_tabs', array() );

if ( ! empty( $product_tabs ) && function_exists( 'extrachill_ui_tabs' ) ) :
	$extrachill_shop_tabs = array();
	foreach ( $product_tabs as $key => $product_tab ) {
		$extrachill_shop_tabs[] = array(
			'id'       => $key,
			'label'    => wp_strip_all_tags( (string) apply_filters( 'woocommerce_product_' . $key . '_tab_title', $product_tab['title'], $key ) ),
			'callback' => isset( $product_tab['callback'] ) ? $product_tab['callback'] : null,
			'args'     => array( $key, $product_tab ),
		);
	}

	// Labels and attributes are escaped by the helper; panel HTML comes from WooCommerce tab callbacks.
	echo extrachill_ui_tabs( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$extrachill_shop_tabs,
		array(
			'id_prefix' => 'tab-',
			'label'     => __( 'Product information', 'extrachill-shop' ),
		)
	);

	do_action( 'woocommerce_product_after_tabs' );
endif;

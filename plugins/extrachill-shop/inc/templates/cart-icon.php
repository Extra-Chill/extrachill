<?php
/**
 * Cart Icon
 *
 * Hooks into extrachill_header_top_right at priority 25.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

add_action( 'extrachill_header_top_right', 'extrachill_shop_display_cart_icon', 25 );

function extrachill_shop_display_cart_icon() {
	$cart_url = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart' );
	$is_empty = ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty();
	?>
	<div class="cart-icon header-right-icon<?php echo $is_empty ? ' is-empty' : ''; ?>">
		<a href="<?php echo esc_url( $cart_url ); ?>" class="cart-link" title="View Cart">
			<?php echo ec_icon( 'cart', 'cart-top' ); ?>
		</a>
	</div>
	<?php
}

add_filter( 'woocommerce_add_to_cart_fragments', 'extrachill_shop_cart_icon_fragment' );

/**
 * Refresh the header cart icon after an AJAX add to cart, so its empty state
 * clears without a page load.
 *
 * @param array $fragments Selector => HTML replacements.
 * @return array
 */
function extrachill_shop_cart_icon_fragment( $fragments ) {
	ob_start();
	extrachill_shop_display_cart_icon();
	$fragments['#masthead > .cart-icon'] = trim( (string) ob_get_clean() );

	return $fragments;
}

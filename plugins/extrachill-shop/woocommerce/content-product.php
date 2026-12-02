<?php
/**
 * Product Card Template
 *
 * Custom product card for Extra Chill shop with canonical artist badges.
 *
 * @package ExtraChillShop
 * @version 3.6.0
 */

defined( 'ABSPATH' ) || exit;

global $product;

if ( empty( $product ) || ! $product->is_visible() ) {
	return;
}
?>
<li <?php wc_product_class( '', $product ); ?>>
	<div class="product-card-image">
		<a href="<?php echo esc_url( (string) get_permalink() ); ?>">
		<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail' ) ); ?>
		</a>
	</div>

	<div class="product-card-content">
		<?php
		$product_id     = get_the_ID();
		$product_seller = false !== $product_id ? extrachill_shop_get_product_seller( $product_id ) : null;
		$public_seller  = $product_seller ? extrachill_shop_get_public_seller( $product_seller ) : null;
		$badge_class    = $public_seller ? $public_seller['type'] . '-badge' : '';
		if ( $public_seller && 'artist' === $public_seller['type'] ) {
			$badge_class .= ' artist-' . $public_seller['slug'];
			if ( function_exists( 'extrachill_taxonomy_badge_palette_class' ) ) {
				$badge_class .= ' ' . extrachill_taxonomy_badge_palette_class( 'artist', $public_seller['slug'] );
			}
		}
		if ( $public_seller ) :
			?>
		<div class="taxonomy-badges">
			<a href="<?php echo esc_url( extrachill_shop_get_seller_store_url( $public_seller ) ); ?>"
			class="taxonomy-badge <?php echo esc_attr( $badge_class ); ?>">
			<?php echo esc_html( $public_seller['name'] ); ?>
			</a>
		</div>
		<?php endif; ?>

		<h2 class="woocommerce-loop-product__title">
			<a href="<?php echo esc_url( (string) get_permalink() ); ?>">
				<?php echo wp_kses_post( get_the_title() ); ?>
			</a>
		</h2>

		<?php woocommerce_template_loop_rating(); ?>

		<?php
		$price_html = $product->get_price_html();
		if ( $price_html ) :
			?>
		<span class="price"><?php echo wp_kses_post( $price_html ); ?></span>
		<?php endif; ?>

		<?php extrachill_shop_render_presale( (int) $product->get_id() ); ?>
		<?php woocommerce_template_loop_add_to_cart(); ?>
	</div>
</li>

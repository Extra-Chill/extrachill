<?php
/**
 * Product link from a source-managed section snapshot.
 *
 * The link always opens the product page. When the snapshot carries a Store
 * API base and payment method, link-page-product-checkout.js reveals an inline
 * checkout form and falls back to the product page if the Store API fails.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Variables provided by ec_render_link_page_section_with_featured().
 *
 * @var array<string, mixed> $link             Link with non-empty `link_url` and `link_text`.
 * @var array<string, mixed> $product          Sanitized product snapshot.
 * @var bool                 $product_checkout Whether the inline checkout can be offered.
 * @var int                  $link_page_id     Link Page ID.
 */

$ec_form_id = 'extrch-product-checkout-' . absint( $link_page_id ) . '-' . sanitize_key( (string) ( $link['id'] ?? $product['id'] ) );
$ec_label   = '' !== $product['price'] ? $link['link_text'] . ' — ' . $product['price'] : $link['link_text'];
?>
<div class="extrch-link-button-wrapper" data-link-page-product="<?php echo esc_attr( (string) $product['id'] ); ?>">
	<a href="<?php echo esc_url( $link['link_url'] ); ?>" class="extrch-link-page-link" rel="noopener"><?php echo $product['image_url'] ? '<img class="extrch-link-thumbnail" src="' . esc_url( $product['image_url'] ) . '" alt="" loading="lazy">' : ''; ?><span class="extrch-link-page-link-text"><?php echo esc_html( $ec_label ); ?></span></a>
	<?php if ( $product_checkout ) : ?>
		<button type="button" class="extrch-share-trigger extrch-share-item-trigger" aria-label="<?php echo esc_attr( 'Buy ' . $link['link_text'] ); ?>" aria-controls="<?php echo esc_attr( $ec_form_id ); ?>" aria-expanded="false" data-link-page-buy hidden><i class="fas fa-shopping-cart"></i></button>
	<?php endif; ?>
	<button type="button" class="extrch-share-trigger extrch-share-item-trigger" aria-label="Share this link" data-share-type="link" data-share-url="<?php echo esc_url( $link['link_url'] ); ?>" data-share-title="<?php echo esc_attr( $link['link_text'] ); ?>"><i class="fas fa-ellipsis-v"></i></button>
</div>
<?php if ( $product_checkout ) : ?>
<section id="<?php echo esc_attr( $ec_form_id ); ?>" class="extrch-link-page-subscribe-inline-form-container" hidden>
	<h3><?php echo esc_html( $ec_label ); ?></h3>
	<form class="extrch-subscribe-form" data-link-page-checkout data-store-api="<?php echo esc_url( $product['store_api'] ); ?>" data-payment-method="<?php echo esc_attr( $product['payment'] ); ?>" data-product-url="<?php echo esc_url( $link['link_url'] ); ?>" data-product-id="<?php echo esc_attr( (string) $product['checkout_id'] ); ?>">
		<?php if ( $product['options'] ) : ?>
			<div class="form-group">
				<label for="<?php echo esc_attr( $ec_form_id ); ?>-option">Option</label>
				<select name="product_id" id="<?php echo esc_attr( $ec_form_id ); ?>-option" required>
					<?php foreach ( $product['options'] as $ec_option ) : ?>
						<option value="<?php echo esc_attr( (string) $ec_option['id'] ); ?>"><?php echo esc_html( $ec_option['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		<?php endif; ?>
		<?php
		foreach ( array(
			'email'      => array( 'Email address', 'email', 'email' ),
			'first_name' => array( 'First name', 'text', 'given-name' ),
			'last_name'  => array( 'Last name', 'text', 'family-name' ),
			'address_1'  => array( 'Street address', 'text', 'address-line1' ),
			'city'       => array( 'City', 'text', 'address-level2' ),
			'state'      => array( 'State', 'text', 'address-level1' ),
			'postcode'   => array( 'ZIP code', 'text', 'postal-code' ),
		) as $ec_field => $ec_spec ) :
			?>
			<div class="form-group">
				<label class="screen-reader-text" for="<?php echo esc_attr( $ec_form_id . '-' . $ec_field ); ?>"><?php echo esc_html( $ec_spec[0] ); ?></label>
				<input type="<?php echo esc_attr( $ec_spec[1] ); ?>" name="<?php echo esc_attr( $ec_field ); ?>" id="<?php echo esc_attr( $ec_form_id . '-' . $ec_field ); ?>" placeholder="<?php echo esc_attr( $ec_spec[0] ); ?>" autocomplete="<?php echo esc_attr( $ec_spec[2] ); ?>" required>
			</div>
		<?php endforeach; ?>
		<?php if ( '' !== $product['terms_url'] ) : ?>
			<label><input type="checkbox" name="terms" required> I agree to the <a href="<?php echo esc_url( $product['terms_url'] ); ?>" target="_blank" rel="noopener">Terms of Service</a></label>
		<?php endif; ?>
		<button type="submit" class="button-1 button-medium">Checkout</button>
		<div class="extrch-form-message" role="status" aria-live="polite"></div>
	</form>
</section>
<?php endif; ?>

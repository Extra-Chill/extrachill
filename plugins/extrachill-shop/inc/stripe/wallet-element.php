<?php
/**
 * Product-page mount for Stripe Express Checkout.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_after_add_to_cart_form', 'extrachill_shop_render_wallet_element' );

/** Render only on eligible product pages; Stripe.js decides which wallets are available. */
function extrachill_shop_render_wallet_element() {
	global $product;

	if ( ! extrachill_shop_wallet_checkout_enabled() || ! is_product() || ! is_ssl() || ! $product instanceof WC_Product || ! $product->is_type( array( 'simple', 'variable' ) ) || 'USD' !== get_woocommerce_currency() || ! function_exists( 'ec_commerce_credential' ) ) {
		return;
	}
	if ( ! function_exists( 'ec_is_turnstile_configured' ) || ! function_exists( 'ec_enqueue_turnstile_script' ) || ! function_exists( 'ec_get_turnstile_site_key' ) || ! ec_is_turnstile_configured() ) {
		return;
	}
	$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( ! in_array( $host, extrachill_shop_payment_domain_hosts(), true ) ) {
		return;
	}
	$id = $product->get_id();
	if ( extrachill_shop_product_allows_in_person( $id ) || extrachill_shop_presale_settings( $id )['presale'] || in_array( $id, extrachill_shop_buy_now_excluded_products(), true ) ) {
		return;
	}
	$seller  = extrachill_shop_get_product_payout_seller( $id );
	$account = $seller ? extrachill_shop_get_seller_stripe_account( $seller ) : '';
	$key     = ec_commerce_credential( 'stripe', 'publishable_key' );
	if ( ! $account || ! str_starts_with( $key, 'pk_' ) || ! extrachill_shop_seller_can_receive_payments( $seller ) ) {
		return;
	}
	$prices = array();
	$items  = $product instanceof WC_Product_Variable ? $product->get_available_variations( 'objects' ) : array( $product );
	foreach ( $items as $item ) {
		if ( ! $item instanceof WC_Product ) {
			continue;
		}
		if ( $item->needs_shipping() && $item->is_purchasable() && $item->is_in_stock() ) {
			$prices[ $item->get_id() ] = wc_get_price_excluding_tax( $item );
		}
	}
	if ( ! $prices ) {
		return;
	}

	ec_enqueue_turnstile_script();
	wp_enqueue_script( 'extrachill-stripe-js', 'https://js.stripe.com/endive/stripe.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Stripe versions the SDK in its URL.
	wp_enqueue_script( 'extrachill-wallet-checkout', EXTRACHILL_SHOP_PLUGIN_URL . 'assets/js/wallet-checkout.js', array( 'jquery', 'extrachill-stripe-js', 'cloudflare-turnstile' ), EXTRACHILL_SHOP_VERSION, true );
	$config      = array(
		'product'      => $id,
		'productName'  => $product->get_name(),
		'variable'     => $product->is_type( 'variable' ),
		'prices'       => $prices,
		'shipping'     => (int) round( 100 * extrachill_shop_products_shipping_cost( array( $id ) ) ),
		'countries'    => extrachill_shop_shipping_countries(),
		'account'      => $account,
		'key'          => $key,
		'endpoint'     => rest_url( 'extrachill/v1/shop/wallet-checkout' ),
		'siteKey'      => ec_get_turnstile_site_key(),
		'termsVersion' => extrachill_shop_legal_document( 'terms', 'version' ),
		'shippingText' => __( 'Shipping', 'extrachill-shop' ),
		'verifyText'   => __( 'Please wait for security verification, then try again.', 'extrachill-shop' ),
		'errorText'    => __( 'Wallet checkout could not finish. Check for an order confirmation before trying again.', 'extrachill-shop' ),
	);
	$config_json = wp_json_encode( $config );
	if ( false === $config_json ) {
		return;
	}
	?>
	<div data-ec-wallet="<?php echo esc_attr( $config_json ); ?>" hidden>
		<div data-ec-wallet-element></div>
		<p data-ec-wallet-terms hidden>
			<?php
			esc_html_e( 'By paying with a wallet, you agree to the following:', 'extrachill-shop' );
			echo ' ' . wp_kses_post( extrachill_shop_checkout_terms_text() );
			?>
		</p>
		<div data-ec-wallet-verification></div>
		<p data-ec-wallet-status role="status" hidden></p>
	</div>
	<?php
}

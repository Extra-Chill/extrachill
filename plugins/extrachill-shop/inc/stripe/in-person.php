<?php
/**
 * In-person sales: a stable "pay me" link and QR per product.
 *
 * A seller marks a product as handed over in person (product meta
 * EXTRACHILL_SHOP_IN_PERSON_PRODUCT_META). Its pay-me link opens a small Shop
 * page with the product, a size picker for sized products and a Pay button.
 * Paying starts a Buy now checkout with `in_person`
 * (extrachill_shop_start_buy_now_checkout()): no shipping charged, no address
 * collected, Stripe asks only for email and phone, and the order is completed
 * as handed over once paid (see checkout-handler.php).
 *
 * The page only starts a checkout on POST, so link previews and scanners that
 * fetch the URL never create orders or hold stock. The QR image reuses the
 * network `extrachill/generate-qr-code` ability and is served to the
 * product's seller only.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

/** Query arg that opens a product's pay-me page on the Shop site. */
const EXTRACHILL_SHOP_PAY_QUERY_ARG = 'ec_pay';

/** In-person checkouts one client may start per minute. */
const EXTRACHILL_SHOP_IN_PERSON_RATE_LIMIT = 10;

add_action( 'template_redirect', 'extrachill_shop_handle_in_person_page', 1 );
add_action( 'admin_post_ec_shop_pay_qr', 'extrachill_shop_serve_in_person_qr' );

/**
 * A product's stable pay-me link.
 *
 * @param int $product_id Product ID.
 * @return string
 */
function extrachill_shop_in_person_checkout_url( int $product_id ): string {
	return add_query_arg( EXTRACHILL_SHOP_PAY_QUERY_ARG, (string) $product_id, home_url( '/' ) );
}

/**
 * The QR image URL for a product's pay-me link (PNG, seller only; add
 * `&download=1` for an attachment).
 *
 * @param int $product_id Product ID.
 * @return string
 */
function extrachill_shop_in_person_qr_url( int $product_id ): string {
	return add_query_arg( 'product', (string) $product_id, add_query_arg( 'action', 'ec_shop_pay_qr', admin_url( 'admin-post.php' ) ) );
}

/**
 * What the pay-me page shows for a product: its name, price and the sizes
 * in stock. Only published products the seller sells in person have one.
 *
 * @param int $product_id Product ID.
 * @return array{product_id: int, name: string, price: string, sizes: array<int, array{slug: string, name: string}>, action: string}|WP_Error
 */
function extrachill_shop_in_person_page( int $product_id ) {
	$product = $product_id > 0 ? wc_get_product( $product_id ) : null;
	if ( ! $product || 'publish' !== $product->get_status() || $product->is_type( 'variation' ) || ! extrachill_shop_product_allows_in_person( $product_id ) ) {
		return new WP_Error( 'product_not_found', 'This item is not available.', array( 'status' => 404 ) );
	}
	$sizes = array();
	if ( $product->is_type( 'variable' ) ) {
		foreach ( array_map( 'intval', (array) $product->get_children() ) as $child_id ) {
			$child = wc_get_product( $child_id );
			$slug  = (string) get_post_meta( $child_id, 'attribute_pa_size', true );
			if ( ! $child || '' === $slug || ! $child->is_in_stock() || ! $child->is_purchasable() ) {
				continue;
			}
			$term    = get_term_by( 'slug', $slug, 'pa_size' );
			$sizes[] = array(
				'slug' => $slug,
				'name' => $term instanceof WP_Term ? (string) $term->name : strtoupper( $slug ),
			);
		}
		if ( ! $sizes ) {
			return new WP_Error( 'out_of_stock', 'This item is sold out.', array( 'status' => 409 ) );
		}
	} elseif ( ! $product->is_in_stock() ) {
		return new WP_Error( 'out_of_stock', 'This item is sold out.', array( 'status' => 409 ) );
	}
	return array(
		'product_id' => $product_id,
		'name'       => (string) $product->get_name(),
		'price'      => number_format( (float) $product->get_price(), 2 ),
		'sizes'      => $sizes,
		'action'     => extrachill_shop_in_person_checkout_url( $product_id ),
	);
}

/**
 * Start an in-person checkout from the pay-me page, after the per-client
 * limit. The limiter fails closed, like the public Buy now route.
 *
 * @param int    $product_id Product ID.
 * @param array  $form       Submitted `size` and `quantity`.
 * @param string $client     Opaque client key (hashed IP).
 * @return array{checkout_url: string, session_id: string}|WP_Error
 */
function extrachill_shop_start_in_person_checkout( int $product_id, array $form, string $client ) {
	if ( ! function_exists( 'extrachill_rate_limit_admit' ) || '' === $client ) {
		return new WP_Error( 'in_person_admission_unavailable', 'Checkout is temporarily unavailable. Please try again.', array( 'status' => 503 ) );
	}
	$admitted = extrachill_rate_limit_admit( 'shop_in_person:' . $client, EXTRACHILL_SHOP_IN_PERSON_RATE_LIMIT, MINUTE_IN_SECONDS );
	if ( true !== $admitted ) {
		return is_wp_error( $admitted )
			? new WP_Error( 'in_person_admission_unavailable', 'Checkout is temporarily unavailable. Please try again.', array( 'status' => 503 ) )
			: new WP_Error( 'in_person_rate_limited', 'Too many checkouts started. Please wait a minute and try again.', array( 'status' => 429 ) );
	}
	$input = array(
		'product'    => $product_id,
		'quantity'   => max( 1, min( 10, (int) ( $form['quantity'] ?? 1 ) ) ),
		'in_person'  => true,
		'return_url' => extrachill_shop_in_person_checkout_url( $product_id ),
	);

	$size = trim( (string) ( $form['size'] ?? '' ) );
	if ( '' !== $size ) {
		$input['size'] = $size;
	}
	return extrachill_shop_start_buy_now_checkout( $input );
}

/**
 * Serve the pay-me page (`?ec_pay={product}`): show it on GET, start the
 * checkout and send the buyer to Stripe on POST.
 *
 * @hook template_redirect
 */
function extrachill_shop_handle_in_person_page(): void {
	// Public page; the POST only starts a checkout for the buyer submitting it.
	$product_id = isset( $_GET[ EXTRACHILL_SHOP_PAY_QUERY_ARG ] ) ? absint( wp_unslash( $_GET[ EXTRACHILL_SHOP_PAY_QUERY_ARG ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! $product_id ) {
		return;
	}
	nocache_headers();
	$error  = '';
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( 'POST' === $method ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Anonymous buyers; nothing is changed for anyone but the submitter.
		$form = array(
			'size'     => isset( $_POST['size'] ) ? sanitize_text_field( wp_unslash( $_POST['size'] ) ) : '',
			'quantity' => isset( $_POST['quantity'] ) ? absint( wp_unslash( $_POST['quantity'] ) ) : 1,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$result = extrachill_shop_start_in_person_checkout( $product_id, $form, extrachill_shop_in_person_client_key() );
		if ( ! is_wp_error( $result ) ) {
			// Stripe's hosted checkout is off-network, so not wp_safe_redirect().
			wp_redirect( $result['checkout_url'], 303 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}
		$error = $result->get_error_message();
	}
	$page = extrachill_shop_in_person_page( $product_id );
	$data = is_wp_error( $page ) ? $page->get_error_data() : null;
	status_header( is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 200 );
	get_header();
	echo extrachill_shop_in_person_page_html( $page, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the builder.
	get_footer();
	exit;
}

/**
 * The pay-me page body.
 *
 * @param array|WP_Error $page  extrachill_shop_in_person_page() result.
 * @param string         $error Message from a failed Pay attempt.
 * @return string HTML.
 */
function extrachill_shop_in_person_page_html( $page, string $error = '' ): string {
	$html = '<main class="ec-shop-pay" style="max-width: 32rem; margin: 2rem auto; padding: 0 1rem;">';
	if ( is_wp_error( $page ) ) {
		return $html . '<p>' . esc_html( $page->get_error_message() ) . '</p></main>';
	}
	$html .= '<h1>' . esc_html( $page['name'] ) . '</h1>';
	$html .= '<p class="ec-shop-pay__price">$' . esc_html( $page['price'] ) . '</p>';
	if ( '' !== $error ) {
		$html .= '<p class="ec-shop-pay__error" role="alert">' . esc_html( $error ) . '</p>';
	}
	$html .= '<form method="post" action="' . esc_url( $page['action'] ) . '">';
	if ( $page['sizes'] ) {
		$html .= '<p><label for="ec-shop-pay-size">Size</label> <select id="ec-shop-pay-size" name="size" required><option value="">Choose a size</option>';
		foreach ( $page['sizes'] as $size ) {
			$html .= '<option value="' . esc_attr( $size['slug'] ) . '">' . esc_html( $size['name'] ) . '</option>';
		}
		$html .= '</select></p>';
	}
	$html .= '<p><label for="ec-shop-pay-quantity">Quantity</label> <input id="ec-shop-pay-quantity" type="number" name="quantity" value="1" min="1" max="10" inputmode="numeric"></p>';
	$html .= '<p><button type="submit" class="button-primary">Pay now</button></p>';
	$html .= '<p class="ec-shop-pay__note">Picked up in person from the seller. No shipping.</p>';
	return $html . '</form></main>';
}

/**
 * Opaque per-client key for the limiter: the request IP, hashed.
 *
 * @return string '' when the IP is unknown.
 */
function extrachill_shop_in_person_client_key(): string {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? '' : hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
}

/**
 * Permission grant for one QR render. `extrachill/generate-qr-code` is
 * limited to network admins; this lets it encode exactly one pay-me link
 * the caller has already authorized, and nothing else.
 *
 * @param string $url Authorized pay-me link.
 * @return callable Filter for `wp_ability_permission_result`.
 */
function extrachill_shop_in_person_qr_grant( string $url ): callable {
	return static function ( $permission, $ability_name, $input = null ) use ( $url ) {
		if ( 'extrachill/generate-qr-code' !== $ability_name || ! is_array( $input ) || ( $input['url'] ?? null ) !== $url ) {
			return $permission;
		}
		return true;
	};
}

/**
 * Whether the current user may get a product's pay-me QR: the product is
 * sold in person and the user manages its seller.
 *
 * @param int $product_id Product ID.
 * @return bool
 */
function extrachill_shop_can_get_in_person_qr( int $product_id ): bool {
	$seller = extrachill_shop_get_product_seller( $product_id );
	return $seller && extrachill_shop_product_allows_in_person( $product_id ) && true === extrachill_shop_can_manage_seller( get_current_user_id(), $seller );
}

/**
 * Serve a product's pay-me QR (PNG) to its seller.
 *
 * @hook admin_post_ec_shop_pay_qr
 */
function extrachill_shop_serve_in_person_qr(): void {
	// Read-only image for a logged-in seller; authorization below, no state change.
	$product_id = isset( $_GET['product'] ) ? absint( wp_unslash( $_GET['product'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! $product_id || ! extrachill_shop_can_get_in_person_qr( $product_id ) ) {
		status_header( 403 );
		exit;
	}
	$url    = extrachill_shop_in_person_checkout_url( $product_id );
	$grant  = extrachill_shop_in_person_qr_grant( $url );
	$result = null;
	if ( function_exists( 'wp_get_ability' ) ) {
		$ability = wp_get_ability( 'extrachill/generate-qr-code' );
		if ( $ability ) {
			add_filter( 'wp_ability_permission_result', $grant, 10, 3 );
			try {
				$result = $ability->execute(
					array(
						'url'  => $url,
						'size' => 800,
					)
				);
			} finally {
				remove_filter( 'wp_ability_permission_result', $grant, 10 );
			}
		}
	}
	if ( ! is_array( $result ) || empty( $result['image'] ) ) {
		status_header( 503 );
		exit;
	}
	nocache_headers();
	header( 'Content-Type: image/png' );
	if ( isset( $_GET['download'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		header( 'Content-Disposition: attachment; filename="pay-' . $product_id . '.png"' );
	}
	echo base64_decode( (string) $result['image'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary image from the existing QR ability.
	exit;
}

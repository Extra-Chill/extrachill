<?php
/**
 * In-person sales: stable pay-me links and QRs per product and seller.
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

/** Query arg that opens the seller's merch table on the Shop site. */
const EXTRACHILL_SHOP_MERCH_TABLE_QUERY_ARG = 'ec_merch_table';

/** In-person checkouts one client may start per minute. */
const EXTRACHILL_SHOP_IN_PERSON_RATE_LIMIT = 10;

add_action( 'template_redirect', 'extrachill_shop_handle_in_person_page', 1 );
add_action( 'admin_post_ec_shop_pay_qr', 'extrachill_shop_serve_in_person_qr' );
add_action( 'woocommerce_before_thankyou', 'extrachill_shop_render_in_person_confirmation' );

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
 * The seller's stable merch table URL.
 *
 * @param array $seller Typed seller reference.
 * @return string
 */
function extrachill_shop_merch_table_url( array $seller ): string {
	return add_query_arg( EXTRACHILL_SHOP_MERCH_TABLE_QUERY_ARG, rawurlencode( extrachill_shop_seller_ref_key( $seller ) ), home_url( '/' ) );
}

/**
 * The seller-only PNG URL for the merch table QR.
 *
 * @param array $seller Typed seller reference.
 * @return string
 */
function extrachill_shop_merch_table_qr_url( array $seller ): string {
	return add_query_arg( 'seller', rawurlencode( extrachill_shop_seller_ref_key( $seller ) ), add_query_arg( 'action', 'ec_shop_pay_qr', admin_url( 'admin-post.php' ) ) );
}

/**
 * What the pay-me page shows for a product: its name, price and the sizes
 * in stock. Only published products the seller sells in person have one.
 *
 * @param int $product_id Product ID.
 * @return array{product_id: int, name: string, seller_name: string, image_url: string, price: string, sizes: array<int, array{slug: string, name: string}>, action: string}|WP_Error
 */
function extrachill_shop_in_person_page( int $product_id ) {
	$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
	if ( ! $product || 'publish' !== $product->get_status() || '' !== get_post_field( 'post_password', $product_id ) || ! $product->is_type( array( 'simple', 'variable' ) ) || ! extrachill_shop_product_allows_in_person( $product_id ) ) {
		return new WP_Error( 'product_not_found', 'This item is not available.', array( 'status' => 404 ) );
	}
	$sizes  = array();
	$prices = array();
	if ( $product->is_type( 'variable' ) ) {
		foreach ( array_map( 'intval', (array) $product->get_children() ) as $child_id ) {
			$child = wc_get_product( $child_id );
			$slug  = (string) get_post_meta( $child_id, 'attribute_pa_size', true );
			if ( ! $child || '' === $slug || ! $child->is_in_stock() || ! $child->has_enough_stock( 1 ) || ! $child->is_purchasable() ) {
				continue;
			}
			$prices[] = (float) $child->get_price();
			$term     = get_term_by( 'slug', $slug, 'pa_size' );
			$sizes[]  = array(
				'slug' => $slug,
				'name' => $term instanceof WP_Term ? (string) $term->name : strtoupper( $slug ),
			);
		}
	} elseif ( $product->is_in_stock() && $product->has_enough_stock( 1 ) && $product->is_purchasable() ) {
		$prices[] = (float) $product->get_price();
	}
	if ( ! $prices ) {
		return new WP_Error( 'out_of_stock', 'This item is sold out.', array( 'status' => 409 ) );
	}

	$ref    = extrachill_shop_get_product_seller( $product_id );
	$seller = $ref ? extrachill_shop_get_public_seller( $ref ) : null;
	$image  = (int) get_post_thumbnail_id( $product_id );
	$min    = min( $prices );
	$max    = max( $prices );
	$price  = '$' . number_format( $min, 2 );
	if ( $min !== $max ) {
		$price .= '–$' . number_format( $max, 2 );
	}
	return array(
		'product_id'  => $product_id,
		'name'        => (string) $product->get_name(),
		'seller_name' => $seller['name'] ?? '',
		'image_url'   => $image ? (string) wp_get_attachment_image_url( $image, 'medium_large' ) : '',
		'price'       => $price,
		'sizes'       => $sizes,
		'action'      => extrachill_shop_in_person_checkout_url( $product_id ),
	);
}

/**
 * List purchasable in-person items for one seller, independent of manager pagination.
 *
 * @param array $seller Typed seller reference.
 * @return array
 */
function extrachill_shop_merch_table_products( array $seller ): array {
	$meta_query   = extrachill_shop_seller_products_meta_query( $seller );
	$meta_query[] = array(
		'key'   => EXTRACHILL_SHOP_IN_PERSON_PRODUCT_META,
		'value' => '1',
	);

	$products = get_posts(
		array(
			'post_type'    => 'product',
			'post_status'  => 'publish',
			'numberposts'  => -1,
			'fields'       => 'ids',
			'has_password' => false,
			'meta_query'   => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Seller identity and in-person availability are product meta.
		)
	);

	$items = array();
	foreach ( $products as $product_id ) {
		$page = extrachill_shop_in_person_page( (int) $product_id );
		if ( ! is_wp_error( $page ) ) {
			$items[] = $page;
		}
	}
	return $items;
}

/**
 * Build the seller's merch table. Cards link to the existing product checkout form.
 *
 * @param string $seller_name Public seller name.
 * @param array  $items       Available items.
 * @return string HTML.
 */
function extrachill_shop_merch_table_html( string $seller_name, array $items ): string {
	$html = '<section class="ec-shop-pay"><h1>Merch table</h1><p>From ' . esc_html( $seller_name ) . ' · In-person pickup</p>';
	if ( ! $items ) {
		return $html . '<p>No items are available for in-person pickup right now.</p></section>';
	}
	$html .= '<ul class="ec-shop-pay-grid">';
	foreach ( $items as $item ) {
		$html .= '<li><a href="' . esc_url( $item['action'] ) . '">';
		$html .= extrachill_shop_in_person_photo_html( $item['image_url'] );
		$html .= '<strong>' . esc_html( $item['name'] ) . '</strong><br>' . esc_html( $item['price'] ) . '</a></li>';
	}
	return $html . '</ul></section>';
}

/**
 * Product photo (decorative because the item name is adjacent).
 *
 * @param string $url Main image URL.
 * @return string HTML.
 */
function extrachill_shop_in_person_photo_html( string $url ): string {
	return '' === $url ? '' : '<img class="ec-shop-pay-photo" src="' . esc_url( $url ) . '" alt="">';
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
 * Serve the read-only merch table or a product pay-me page. Only POSTs
 * to the product page start checkout and send the buyer to Stripe.
 *
 * @hook template_redirect
 */
function extrachill_shop_handle_in_person_page(): void {
	// Public page; the POST only starts a checkout for the buyer submitting it.
	$product_id = isset( $_GET[ EXTRACHILL_SHOP_PAY_QUERY_ARG ] ) ? absint( wp_unslash( $_GET[ EXTRACHILL_SHOP_PAY_QUERY_ARG ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! $product_id && isset( $_GET[ EXTRACHILL_SHOP_MERCH_TABLE_QUERY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only catalog.
		$seller = extrachill_shop_parse_seller_key( wp_unslash( $_GET[ EXTRACHILL_SHOP_MERCH_TABLE_QUERY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The parser validates the whole key.
		$public = $seller ? extrachill_shop_get_public_seller( $seller ) : null;
		nocache_headers();
		status_header( $public ? 200 : 404 );
		get_header();
		if ( $public ) {
			echo extrachill_shop_merch_table_html( $public['name'], extrachill_shop_merch_table_products( $seller ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the builder.
		} else {
			echo '<p>This merch table is not available.</p>';
		}
		get_footer();
		exit;
	}
	if ( ! $product_id ) {
		return;
	}
	nocache_headers();
	$page   = extrachill_shop_in_person_page( $product_id );
	$error  = '';
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( 'POST' === $method && ! is_wp_error( $page ) ) {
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
	// The theme header already opens the main landmark.
	$html = '<section class="ec-shop-pay">';
	if ( is_wp_error( $page ) ) {
		return $html . '<p>' . esc_html( $page->get_error_message() ) . '</p></section>';
	}
	$html .= '<h1>' . esc_html( $page['name'] ) . '</h1>';
	if ( '' !== $page['seller_name'] ) {
		$html .= '<p>From ' . esc_html( $page['seller_name'] ) . '</p>';
	}
	$html .= extrachill_shop_in_person_photo_html( $page['image_url'] );
	$html .= '<p><strong>' . esc_html( $page['price'] ) . '</strong></p>';
	if ( '' !== $error ) {
		$html .= '<p class="notice notice-error" role="alert">' . esc_html( $error ) . '</p>';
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
	$html .= '<p><button type="submit" class="button-1 button-large">Pay now</button></p>';
	$html .= '<p>Picked up in person from the seller. No shipping.</p>';
	return $html . '</form></section>';
}

/**
 * Add the handoff card to the WooCommerce thank-you screen (block or classic).
 *
 * @param int $order_id Order ID provided by WooCommerce.
 */
function extrachill_shop_render_in_person_confirmation( int $order_id ): void {
	if ( ! function_exists( 'wc_get_order' ) ) {
		return;
	}
	$order = wc_get_order( $order_id );
	$key   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, authorized by the order key.
	if ( ! ( $order instanceof WC_Order ) || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
		return;
	}
	echo extrachill_shop_in_person_confirmation_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the builder.
}

/**
 * Build the handoff card from the stored order, not the Stripe redirect or live product.
 *
 * @param WC_Order $order Order authorized by the thank-you screen.
 * @return string HTML.
 */
function extrachill_shop_in_person_confirmation_html( $order ): string {
	if ( ! extrachill_shop_order_is_in_person( $order ) ) {
		return '';
	}
	$paid_at = $order->get_date_paid();
	if ( ! $order->is_paid() || ! $paid_at ) {
		return $order->has_status( 'pending' )
			? '<p class="notice notice-info" role="status">Waiting for payment confirmation. Refresh this page before collecting your merch.</p>'
			: '';
	}
	$html = '<section class="ec-shop-handoff notice notice-success"><h2>Paid</h2><p>Show this screen to the seller to collect your merch.</p><ul>';
	foreach ( $order->get_items() as $item ) {
		$html .= extrachill_shop_in_person_confirmation_item_html( $item );
	}
	$html .= '</ul><p><strong>' . wp_kses_post( $order->get_formatted_order_total() ) . '</strong></p>';
	$html .= '<p>Order #' . esc_html( (string) $order->get_order_number() ) . ' · <time datetime="' . esc_attr( $paid_at->date( DATE_ATOM ) ) . '">';
	return $html . esc_html( wc_format_datetime( $paid_at, 'M j, Y, g:i:s a T' ) ) . '</time></p></section>';
}

/**
 * Render a receipt line only for an item exposing the required product methods.
 *
 * @param mixed $item Order item returned by WooCommerce or an extension.
 * @return string HTML.
 */
function extrachill_shop_in_person_confirmation_item_html( $item ): string {
	if ( ! is_object( $item ) || ! is_callable( array( $item, 'get_name' ) ) || ! is_callable( array( $item, 'get_quantity' ) ) || ! is_callable( array( $item, 'get_meta' ) ) ) {
		return '';
	}
	$html = '<li><strong>' . esc_html( $item->get_quantity() . ' × ' . $item->get_name() ) . '</strong>';
	$size = (string) $item->get_meta( 'pa_size' );
	if ( '' !== $size ) {
		$term  = get_term_by( 'slug', $size, 'pa_size' );
		$html .= ' · Size: ' . esc_html( $term instanceof WP_Term ? $term->name : strtoupper( $size ) );
	}
	return $html . '</li>';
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
 * Serve a product or merch table QR (PNG) to its seller.
 *
 * @hook admin_post_ec_shop_pay_qr
 */
function extrachill_shop_serve_in_person_qr(): void {
	// Read-only image for a logged-in seller; authorization below, no state change.
	$product_id = isset( $_GET['product'] ) ? absint( wp_unslash( $_GET['product'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$seller     = isset( $_GET['seller'] ) ? extrachill_shop_parse_seller_key( wp_unslash( $_GET['seller'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The parser validates the whole key.
	if ( $product_id && extrachill_shop_can_get_in_person_qr( $product_id ) ) {
		$url      = extrachill_shop_in_person_checkout_url( $product_id );
		$filename = 'pay-' . $product_id . '.png';
	} elseif ( ! $product_id && $seller && true === extrachill_shop_can_manage_seller( get_current_user_id(), $seller ) ) {
		$url      = extrachill_shop_merch_table_url( $seller );
		$filename = 'merch-table-' . $seller['type'] . '-' . $seller['id'] . '.png';
	} else {
		status_header( 403 );
		exit;
	}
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
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
	}
	echo base64_decode( (string) $result['image'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary image from the existing QR ability.
	exit;
}

<?php
/**
 * Ability: extrachill/shop-create-shipping-label
 *
 * Purchase a shipping label for an artist's portion of an order via Shippo.
 * Canonical implementation — the REST route in extrachill-api refactors
 * to a thin shim that delegates here.
 *
 * @package ExtraChillShop
 * @since   0.7.0
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_shop_register_create_shipping_label_ability' );

/**
 * Register the shop-create-shipping-label ability.
 */
function extrachill_shop_register_create_shipping_label_ability(): void {

	wp_register_ability(
		'extrachill/shop-create-shipping-label',
		array(
			'label'               => __( 'Purchase Shipping Label', 'extrachill-shop' ),
			'description'         => __( 'Purchase a USPS shipping label via Shippo for a seller\'s portion of an order. Quotes the cheapest rate for the confirmed parcel (defaults from product weights and dimensions), compares it with the buyer\'s shipping charge, then buys the label, updates order status, and emails it. Pass quote=true to price the label without buying it.', 'extrachill-shop' ),
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'order_id'        => array(
						'type'        => 'integer',
						'description' => 'WooCommerce order ID.',
					),
					'seller'          => extrachill_shop_seller_input_schema(),
					'parcel'          => extrachill_shop_parcel_input_schema(),
					'quote'           => array(
						'type'        => 'boolean',
						'description' => 'Return the cheapest rate for the parcel without buying the label.',
					),
					'confirm_overage' => array(
						'type'        => 'boolean',
						'description' => 'Shop managers only: buy a label that costs more than the shipping the buyer paid. Extra Chill pays the difference.',
					),
				),
				'required'             => array( 'order_id', 'seller' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'               => array( 'type' => 'boolean' ),
					'reprint'               => array( 'type' => 'boolean' ),
					'order_id'              => array( 'type' => 'integer' ),
					'seller'                => extrachill_shop_seller_input_schema(),
					'label_url'             => array( 'type' => 'string' ),
					'tracking_number'       => array( 'type' => 'string' ),
					'tracking_url'          => array( 'type' => 'string' ),
					'carrier'               => array( 'type' => 'string' ),
					'service'               => array( 'type' => 'string' ),
					'cost'                  => array( 'type' => 'number' ),
					'shipping_held'         => array( 'type' => 'number' ),
					'quote'                 => array( 'type' => 'boolean' ),
					'exceeds_shipping'      => array( 'type' => 'boolean' ),
					'can_purchase'          => array( 'type' => 'boolean' ),
					'requires_confirmation' => array( 'type' => 'boolean' ),
					'parcel'                => array( 'type' => 'object' ),
				),
			),
			'execute_callback'    => 'extrachill_shop_ability_create_shipping_label',
			'permission_callback' => 'extrachill_shop_authorize_seller_input',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		)
	);
}

// ─── Execute callback ──────────────────────────────────────────────────────────

/**
 * Purchase a shipping label for a seller's order.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_shop_ability_create_shipping_label( array $input ): array|WP_Error {
	$order_id = (int) ( $input['order_id'] ?? 0 );
	$seller   = extrachill_shop_seller_from_input( $input );
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}
	$user_id = get_current_user_id();

	if ( ! function_exists( 'extrachill_shop_is_shippo_configured' ) || ! extrachill_shop_is_shippo_configured() ) {
		return new WP_Error( 'shippo_not_configured', 'Shipping service is not configured. Please contact support.', array( 'status' => 500 ) );
	}

	if ( ! function_exists( 'wc_get_order' ) ) {
		return new WP_Error( 'woocommerce_missing', 'WooCommerce is not available.', array( 'status' => 500 ) );
	}

	/** @var WC_Order|false $order Label purchases are only made for orders. */
	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return new WP_Error( 'order_not_found', 'Order not found.', array( 'status' => 404 ) );
	}

	if ( ! extrachill_shop_order_has_seller( $order, $seller ) ) {
		return new WP_Error( 'invalid_seller', 'This order does not contain products from your seller.', array( 'status' => 400 ) );
	}

	// No label (new or reprint) while a bank dispute holds the order.
	if ( extrachill_shop_order_is_disputed( $order ) ) {
		return extrachill_shop_order_disputed_error();
	}
	$record = extrachill_shop_get_order_seller_record( $order );

	// Ships-free orders need no label.
	if ( extrachill_shop_items_ship_free_only( $record['items'] ) ) {
		return new WP_Error(
			'ships_free_order',
			'This order contains only "Ships Free" items. No shipping label is needed—ship these items yourself.',
			array( 'status' => 400 )
		);
	}

	// Handed over in person: nothing ships, so no label and no ship-from address.
	if ( function_exists( 'extrachill_shop_order_is_in_person' ) && extrachill_shop_order_is_in_person( $order ) ) {
		return new WP_Error(
			'in_person_order',
			'This order was handed over in person. No shipping label is needed.',
			array( 'status' => 400 )
		);
	}

	// The ship-from address is only needed for labels.
	$from_address = extrachill_shop_get_seller_shipping_address( $seller );
	if ( empty( $from_address['name'] ) || empty( $from_address['street1'] ) ) {
		return new WP_Error(
			'no_shipping_address',
			'Please set up your shipping address in the Shipping tab before printing labels.',
			array( 'status' => 400 )
		);
	}

	// Return existing label if already purchased.
	$shipment = extrachill_shop_get_order_shipment( $order );
	if ( '' !== $shipment['label_url'] ) {
		return array(
			'success'         => true,
			'reprint'         => true,
			'seller'          => $seller,
			'order_id'        => $order_id,
			'label_url'       => $shipment['label_url'],
			'tracking_number' => $shipment['tracking_number'],
			'tracking_url'    => $shipment['tracking_url'],
			'carrier'         => $shipment['carrier'],
			'service'         => $shipment['service'],
			'cost'            => $shipment['cost'],
			'shipping_held'   => $shipment['shipping_held'],
		);
	}

	$can_buy = extrachill_shop_can_buy_label( $order );
	if ( is_wp_error( $can_buy ) ) {
		return $can_buy;
	}

	$shipping = $order->get_address( 'shipping' );
	$billing  = $order->get_address( 'billing' );
	$address  = ! empty( $shipping['address_1'] ) ? $shipping : $billing;

	$to_address = array(
		'name'    => trim( ( $address['first_name'] ?? '' ) . ' ' . ( $address['last_name'] ?? '' ) ),
		'street1' => $address['address_1'] ?? '',
		'street2' => $address['address_2'] ?? '',
		'city'    => $address['city'] ?? '',
		'state'   => $address['state'] ?? '',
		'zip'     => $address['postcode'] ?? '',
		'country' => $address['country'] ?? 'US',
	);

	if ( 'US' !== $to_address['country'] ) {
		return new WP_Error( 'international_not_supported', 'International shipping is not currently supported.', array( 'status' => 400 ) );
	}

	if ( ! function_exists( 'extrachill_shop_shippo_quote_label' ) ) {
		return new WP_Error( 'shippo_not_available', 'Shippo integration is not available.', array( 'status' => 500 ) );
	}

	$parcel = isset( $input['parcel'] ) ? extrachill_shop_normalize_parcel( $input['parcel'] ) : extrachill_shop_order_default_parcel( $order );
	if ( is_wp_error( $parcel ) ) {
		return $parcel;
	}

	$quote = extrachill_shop_shippo_quote_label( $from_address, $to_address, extrachill_shop_shippo_parcel( $parcel ) );
	if ( is_wp_error( $quote ) ) {
		return $quote;
	}

	// The buyer's shipping, already taken in the application fee, pays for the label.
	$hold_minor = extrachill_shop_order_shipping_hold( $order );
	$cost_minor = (int) round( (float) $quote['cost'] * 100 );
	$exceeds    = $cost_minor > $hold_minor;
	$is_manager = current_user_can( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce shop manager capability.

	if ( ! empty( $input['quote'] ) ) {
		return array(
			'success'               => true,
			'quote'                 => true,
			'order_id'              => $order_id,
			'seller'                => $seller,
			'parcel'                => $parcel,
			'carrier'               => $quote['carrier'],
			'service'               => $quote['service'],
			'cost'                  => (float) ( $cost_minor / 100 ),
			'shipping_held'         => (float) ( $hold_minor / 100 ),
			'exceeds_shipping'      => $exceeds,
			'can_purchase'          => ! $exceeds || $is_manager,
			'requires_confirmation' => $exceeds && $is_manager,
		);
	}

	$allowed = extrachill_shop_label_overage_allowed( $cost_minor, $hold_minor, ! empty( $input['confirm_overage'] ) );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$label_result = extrachill_shop_shippo_buy_label( $quote );

	if ( is_wp_error( $label_result ) ) {
		return $label_result;
	}

	$overage_minor = max( 0, $cost_minor - $hold_minor );
	extrachill_shop_update_order_shipment(
		$order,
		array(
			'label_url'       => (string) $label_result['label_url'],
			'tracking_number' => (string) $label_result['tracking_number'],
			'tracking_url'    => (string) ( $label_result['tracking_url'] ?? '' ),
			'carrier'         => (string) $label_result['carrier'],
			'service'         => (string) $label_result['service'],
			'cost'            => (float) $label_result['cost'],
			'rate_id'         => $label_result['rate_id'],
			'transaction_id'  => $label_result['transaction_id'],
			'parcel'          => $parcel,
			'purchased_at'    => current_time( 'mysql' ),
			'purchased_by'    => $user_id,
			'shipping_held'   => (float) ( $hold_minor / 100 ),
			// Postage above the hold, paid by Extra Chill (shop managers only).
			'overage'         => (float) ( $overage_minor / 100 ),
		)
	);

	$note = $overage_minor > 0
		? sprintf(
			'Shipping label purchased by %s. Tracking: %s. Label $%s exceeds the $%s shipping charged; Extra Chill pays the $%s difference.',
			wp_get_current_user()->display_name,
			$label_result['tracking_number'],
			number_format( $cost_minor / 100, 2 ),
			number_format( $hold_minor / 100, 2 ),
			number_format( $overage_minor / 100, 2 )
		)
		: sprintf(
			'Shipping label purchased by %s. Tracking: %s. Label $%s, covered by $%s shipping charged.',
			wp_get_current_user()->display_name,
			$label_result['tracking_number'],
			number_format( $cost_minor / 100, 2 ),
			number_format( $hold_minor / 100, 2 )
		);
	$order->set_status( 'completed', $note );
	$order->save();

	// Send email notification via the centralized ec_send_email() pipeline
	// so the dispatch routes through `extrachill/branded` + the
	// SMTP-configured site. Soft-fails when the helper is unavailable
	// (foundation PRs in extrachill-multisite / data-machine not yet
	// merged) — the label purchase itself must still succeed.
	$user       = get_userdata( $user_id );
	$user_email = $user ? $user->user_email : '';

	if ( $user_email && function_exists( 'ec_send_email' ) ) {
		extrachill_shop_send_shipping_label_email(
			$user_email,
			$order,
			$label_result,
			$record
		);
	}

	return array(
		'success'         => true,
		'order_id'        => $order_id,
		'label_url'       => $label_result['label_url'],
		'tracking_number' => $label_result['tracking_number'],
		'seller'          => $seller,
		'tracking_url'    => $label_result['tracking_url'] ?? '',
		'carrier'         => $label_result['carrier'],
		'service'         => $label_result['service'],
		'cost'            => $label_result['cost'],
		'shipping_held'   => (float) ( $hold_minor / 100 ),
		'parcel'          => $parcel,
	);
}

/**
 * Send a branded shipping-label-ready email to the seller member who purchased the label.
 *
 * Routes through `ec_send_email()` so the dispatch picks up the EC
 * `extrachill/branded` template + `mail_site_id` SMTP routing. Builds
 * the order-specific HTML body (tracking, ship-to address, line items,
 * shop manager CTA) and hands it to the template as `body_html`.
 *
 * Caller MUST guard `function_exists( 'ec_send_email' )` before invoking
 * this — when the foundation helper is missing we want the label purchase
 * to still succeed without delivering an email.
 *
 * @param string   $to_email    Recipient email.
 * @param WC_Order $order       WooCommerce order.
 * @param array    $label_data  Label data from Shippo.
 * @param array    $payout_data Order seller record (`extrachill_shop_get_order_seller_record()`).
 * @return void
 */
function extrachill_shop_send_shipping_label_email( $to_email, $order, $label_data, $payout_data ) {
	$order_number  = $order->get_order_number();
	$subject       = sprintf( 'Shipping Label Ready - Order #%s', $order_number );
	$customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

	$items_html = '';
	if ( ! empty( $payout_data['items'] ) && is_array( $payout_data['items'] ) ) {
		$rows = array();
		foreach ( $payout_data['items'] as $item ) {
			$product_id = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			$name       = $product ? $product->get_name() : 'Product';
			$qty        = isset( $item['quantity'] ) ? (int) $item['quantity'] : 1;
			$rows[]     = sprintf(
				'<li style="margin:0 0 4px 0;">%s <span style="color:#666;">(x%d)</span></li>',
				esc_html( $name ),
				$qty
			);
		}
		if ( ! empty( $rows ) ) {
			$items_html = '<ul style="margin:0 0 16px 20px;padding:0;">' . implode( '', $rows ) . '</ul>';
		}
	}

	$shipping = $order->get_address( 'shipping' );
	$billing  = $order->get_address( 'billing' );
	$address  = ! empty( $shipping['address_1'] ) ? $shipping : $billing;

	$address_lines = array_filter( array(
		$customer_name,
		isset( $address['address_1'] ) ? $address['address_1'] : '',
		isset( $address['address_2'] ) ? $address['address_2'] : '',
		trim( sprintf(
			'%s, %s %s',
			isset( $address['city'] ) ? $address['city'] : '',
			isset( $address['state'] ) ? $address['state'] : '',
			isset( $address['postcode'] ) ? $address['postcode'] : ''
		), ', ' ),
	), static function ( $line ) {
		return '' !== trim( (string) $line );
	} );

	$address_html = '<p style="margin:0 0 16px 0;line-height:1.5;">' . implode( '<br>', array_map( 'esc_html', $address_lines ) ) . '</p>';

	$shop_manager_url = extrachill_shop_get_shop_manager_url( $payout_data['seller'] ?? null );
	$tracking_number  = isset( $label_data['tracking_number'] ) ? (string) $label_data['tracking_number'] : '';
	$label_url        = isset( $label_data['label_url'] ) ? (string) $label_data['label_url'] : '';
	$carrier          = isset( $label_data['carrier'] ) ? (string) $label_data['carrier'] : '';
	$service          = isset( $label_data['service'] ) ? (string) $label_data['service'] : '';

	$body_html  = sprintf(
		'<p style="margin:0 0 16px 0;font-size:16px;line-height:1.6;">Your shipping label for <strong>Order #%s</strong> is ready.</p>',
		esc_html( $order_number )
	);
	$body_html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 16px 0;font-size:15px;line-height:1.6;">';
	$body_html .= sprintf(
		'<tr><td style="padding:4px 16px 4px 0;color:#666;">Tracking</td><td style="padding:4px 0;"><strong>%s</strong></td></tr>',
		esc_html( $tracking_number )
	);
	$body_html .= sprintf(
		'<tr><td style="padding:4px 16px 4px 0;color:#666;">Carrier</td><td style="padding:4px 0;">%s %s</td></tr>',
		esc_html( $carrier ),
		esc_html( $service )
	);
	$body_html .= '</table>';

	if ( '' !== $label_url ) {
		$body_html .= sprintf(
			'<p style="margin:0 0 24px 0;"><a href="%s" style="color:#0073aa;text-decoration:underline;">Download / Print Label (PDF)</a></p>',
			esc_url( $label_url )
		);
	}

	$body_html .= '<h3 style="margin:24px 0 8px 0;font-size:16px;">Ship To</h3>';
	$body_html .= $address_html;

	if ( '' !== $items_html ) {
		$body_html .= '<h3 style="margin:24px 0 8px 0;font-size:16px;">Items</h3>';
		$body_html .= $items_html;
	}

	$preheader = sprintf( 'Tracking %s — label ready to print.', $tracking_number );

	ec_send_email( array(
		'to'      => $to_email,
		'subject' => $subject,
		'context' => array(
			'subject_html'   => esc_html( $subject ),
			'recipient_name' => $customer_name,
			'body_html'      => $body_html,
			'cta_url'        => $shop_manager_url,
			'cta_label'      => 'Open Shop Manager',
			'preheader'      => $preheader,
		),
	) );
}

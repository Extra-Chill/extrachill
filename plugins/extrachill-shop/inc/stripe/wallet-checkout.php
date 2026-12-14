<?php
/**
 * Deferred Express Checkout for shippable Buy now orders.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

const EXTRACHILL_SHOP_WALLET_KIND = 'extrachill_merch_wallet';

add_action( 'extrachill_shop_expire_wallet_order', 'extrachill_shop_expire_wallet_order' );

/** Roll out the wallet UI and public order creation together. Webhooks always run. */
function extrachill_shop_wallet_checkout_enabled(): bool {
	return (bool) apply_filters( 'extrachill_shop_wallet_checkout_enabled', false );
}

/**
 * Create a pending Buy now order only after the wallet returns a full address.
 *
 * @param array $input Validated checkout ability input.
 * @return array|WP_Error
 */
function extrachill_shop_start_wallet_checkout( array $input ) {
	if ( ! extrachill_shop_wallet_checkout_enabled() ) {
		return new WP_Error( 'wallet_unavailable', 'Wallet checkout is not available.', array( 'status' => 503 ) );
	}
	if ( extrachill_shop_legal_document( 'terms', 'version' ) !== $input['terms_version'] ) {
		return new WP_Error( 'wallet_terms_changed', 'Refresh this page to review the latest terms.', array( 'status' => 409 ) );
	}
	$address = array_map( 'sanitize_text_field', $input['address'] );
	$name    = sanitize_text_field( $input['name'] );
	$email   = sanitize_email( $input['email'] );
	if ( ! $name || ! is_email( $email ) || ! in_array( $address['country'], extrachill_shop_shipping_countries(), true ) || ! $address['line1'] || ! $address['city'] || ! $address['state'] || ! $address['postal_code'] || ! WC_Validation::is_postcode( $address['postal_code'], $address['country'] ) ) {
		return new WP_Error( 'wallet_invalid_address', 'Choose a valid shipping address and email in your wallet.', array( 'status' => 400 ) );
	}
	$order = extrachill_shop_create_buy_now_order( $input, true );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	$shipping = array(
		'name'    => $name,
		'address' => $address,
	);
	extrachill_shop_copy_session_buyer_to_order(
		(object) array(
			'customer_details' => (object) array(
				'email' => $email,
				'name'  => $name,
			),
			'shipping_details' => (object) array(
				'name'    => $name,
				'address' => (object) $address,
			),
		),
		$order
	);
	extrachill_shop_record_checkout_terms_acceptance( $order );
	$intent = extrachill_shop_create_wallet_intent( $order, $input, $shipping );
	if ( is_wp_error( $intent ) ) {
		wc_release_stock_for_order( $order );
		$order->delete( true );
		return $intent;
	}
	return array(
		'client_secret' => $intent->client_secret,
		'return_url'    => $order->get_checkout_order_received_url(),
	);
}

/**
 * Create a direct PaymentIntent from authoritative order totals, never the wallet quote.
 *
 * @param WC_Order $order    Pending Buy now order.
 * @param array    $quote    Displayed account and total to verify.
 * @param array    $shipping Wallet shipping details.
 * @return \Stripe\PaymentIntent|WP_Error
 */
function extrachill_shop_create_wallet_intent( $order, array $quote, array $shipping ) {
	$charge = extrachill_shop_prepare_merch_charge( $order );
	if ( is_wp_error( $charge ) ) {
		return $charge;
	}
	$account = $charge['account'];
	if ( ! $account || $account !== $quote['account'] || 'USD' !== $order->get_currency() || $charge['total_minor'] !== $quote['amount'] ) {
		return new WP_Error( 'wallet_quote_changed', 'The order price or seller changed. Refresh this page or use regular checkout.', array( 'status' => 409 ) );
	}
	try {
		$intent = \Stripe\PaymentIntent::create(
			array(
				'amount'                 => $charge['total_minor'],
				'currency'               => 'usd',
				'payment_method_types'   => array( 'card', 'link' ),
				'application_fee_amount' => $charge['fee'],
				'shipping'               => $shipping,
				'metadata'               => array(
					'kind'     => EXTRACHILL_SHOP_WALLET_KIND,
					'order_id' => (string) $order->get_id(),
				),
			),
			array(
				'stripe_account'  => $account,
				'idempotency_key' => 'ec-wallet-' . $order->get_id(),
			)
		);
		extrachill_shop_record_merch_charge( $order, $charge );
		// Bind before giving the secret to Stripe.js. This also lets refunds and
		// disputes find the order if their events beat payment_intent.succeeded.
		$order->update_meta_data( '_extrachill_payment_intent', (string) $intent->id );
		$order->save();
		$hold_minutes = (int) get_option( 'woocommerce_hold_stock_minutes', '60' );
		$expires      = time() + MINUTE_IN_SECONDS * ( $hold_minutes > 0 ? $hold_minutes : 60 );
		$scheduled    = wp_schedule_single_event( $expires, 'extrachill_shop_expire_wallet_order', array( $order->get_id() ), true );
		if ( true !== $scheduled ) {
			// Do not hand out a payable secret if we cannot close abandoned orders.
			return new WP_Error( 'wallet_expiry_failed', 'Wallet checkout unavailable. Please use regular checkout.', array( 'status' => 502 ) );
		}
		return $intent;
	} catch ( \Exception $e ) {
		return new WP_Error( 'wallet_intent_failed', 'Wallet checkout unavailable. Please use regular checkout.', array( 'status' => 502 ) );
	}
}

/**
 * Cancel abandoned intents before marking the corresponding pending order cancelled.
 *
 * @param int $order_id Pending order ID.
 * @throws \RuntimeException Internally, to schedule a retry when Stripe or fulfilment is unavailable.
 */
function extrachill_shop_expire_wallet_order( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! ( $order instanceof WC_Order ) || ! $order->get_meta( '_extrachill_wallet_order' ) || ! $order->has_status( array( 'pending', 'failed' ) ) ) {
		return;
	}
	try {
		if ( ! extrachill_shop_stripe_init() ) {
			throw new \RuntimeException( 'Stripe unavailable.' );
		}
		$options = extrachill_shop_stripe_account_options( $order->get_meta( '_extrachill_stripe_account' ) );
		$intent  = \Stripe\PaymentIntent::retrieve( (string) $order->get_meta( '_extrachill_payment_intent' ), $options );
		if ( 'succeeded' === $intent->status ) {
			$result = extrachill_shop_fulfil_wallet_intent( $intent, $options['stripe_account'] ?? '' );
			if ( is_wp_error( $result ) ) {
				throw new \RuntimeException( 'Wallet fulfilment unavailable.' );
			}
			return;
		}
		if ( 'canceled' !== $intent->status ) {
			$intent = $intent->cancel( array(), $options );
		}
		if ( 'canceled' !== $intent->status ) {
			throw new \RuntimeException( 'Wallet intent still open.' );
		}
		$order->update_status( 'cancelled', 'The Stripe wallet payment expired.' );
		wc_release_stock_for_order( $order );
	} catch ( \Exception $e ) {
		wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'extrachill_shop_expire_wallet_order', array( $order_id ) );
	}
}

/**
 * Serialize completion across Stripe retries and concurrent deliveries.
 *
 * @param object $intent  Stripe PaymentIntent.
 * @param string $account Connected account from the event.
 * @return true|WP_Error
 */
function extrachill_shop_fulfil_wallet_intent( $intent, string $account ) {
	global $wpdb;

	$order_id = (int) ( $intent->metadata->order_id ?? 0 );
	$lock     = 'ec_wallet_' . md5( $wpdb->prefix . ':' . $order_id );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks require a direct connection query.
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
		return new WP_Error( 'wallet_order_busy', 'Wallet order is busy.', array( 'status' => 503 ) );
	}
	try {
		return extrachill_shop_complete_wallet_order( wc_get_order( $order_id ), $intent, $account );
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on this connection.
	}
}

/**
 * Validate intent identity and complete a wallet order at most once under its lock.
 *
 * @param WC_Order|WC_Order_Refund|bool $order   Result of the WooCommerce order lookup.
 * @param object                       $intent  Stripe PaymentIntent.
 * @param string                       $account Connected account.
 * @return true|WP_Error
 */
function extrachill_shop_complete_wallet_order( $order, $intent, string $account ) {
	$intent_id = (string) ( $intent->id ?? '' );
	if ( ! ( $order instanceof WC_Order ) || ! $order->get_meta( '_extrachill_wallet_order' ) || ! $account || $account !== $order->get_meta( '_extrachill_stripe_account' ) || '' === $intent_id || $intent_id !== $order->get_meta( '_extrachill_payment_intent' ) ) {
		return new WP_Error( 'wallet_intent_mismatch', 'Unknown wallet order, intent or account.', array( 'status' => 409 ) );
	}
	if ( 'succeeded' !== ( $intent->status ?? '' ) || strtolower( $order->get_currency() ) !== ( $intent->currency ?? '' ) || (int) round( $order->get_total() * 100 ) !== (int) ( $intent->amount_received ?? -1 ) ) {
		return new WP_Error( 'wallet_amount_mismatch', 'Wallet payment does not match the order total.', array( 'status' => 409 ) );
	}
	if ( $order->get_date_paid() || $order->is_paid() || $order->get_meta( '_extrachill_dispute' ) || $order->has_status( 'refunded' ) ) {
		return true;
	}
	if ( ! $order->payment_complete( $intent_id ) || ! $order->get_date_paid( 'edit' ) ) {
		return new WP_Error( 'wallet_fulfilment_failed', 'Could not complete wallet order.', array( 'status' => 500 ) );
	}
	return true;
}

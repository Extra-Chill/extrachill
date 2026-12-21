<?php
/**
 * Seller-settled ticket payments, recorded as WooCommerce orders
 * (see ticket-orders.php). No cart, products or tax calculation.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

function extrachill_shop_start_ticket_checkout( array $input ) {
	$raw_name = is_string( $input['name'] ?? null ) ? $input['name'] : '';
	$name     = sanitize_text_field( $raw_name );
	if ( ! is_int( $input['quantity'] ?? null ) || $input['quantity'] < 1 || $input['quantity'] > 10 || '' === trim( $name ) || ! is_email( $input['email'] ?? '' ) ) {
		return new WP_Error( 'invalid_ticket_input', 'A name, email and quantity from 1 to 10 are required.', array( 'status' => 400 ) );
	}
	// Match the byte limit in Events' RsvpPassesTable::issue_tickets().
	if ( strlen( $raw_name ) > 100 || strlen( $name ) > 100 ) {
		return new WP_Error( 'invalid_ticket_name', 'Ticket buyer name must be at most 100 bytes.', array( 'status' => 400 ) );
	}
	// Ticket checkout skips the WooCommerce Checkout block, so it asks for the
	// same Terms consent itself and records it on the ticket order.
	if ( true !== ( $input['terms_accepted'] ?? null ) ) {
		return extrachill_shop_ticket_terms_required_error();
	}
	$terms   = array(
		'terms_accepted_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'terms_version'     => extrachill_shop_legal_document( 'terms', 'version' ),
	);
	$buyer   = get_current_user_id();
	$entered = strtoupper( trim( (string) ( $input['code'] ?? '' ) ) );
	$offer   = extrachill_shop_ticket_checkout_offer( (int) $input['event'], $entered, $buyer );
	if ( is_wp_error( $offer ) ) {
		return $offer;
	}
	$priced = extrachill_shop_ticket_checkout_type( $offer, (string) ( $input['ticket_type'] ?? '' ), '' !== $entered );
	if ( is_wp_error( $priced ) ) {
		return $priced; }
	$ticket = $priced['ticket'];
	$code   = $priced['code'];
	// Name the type on the order and receipt unless it is a single-price show's only type.
	$ticket['named'] = count( (array) ( $offer['ticket_types'] ?? array() ) ) > 1 || EXTRACHILL_SHOP_DEFAULT_TICKET_TYPE !== $ticket['id'];
	if ( null !== $offer['remaining'] && $offer['remaining'] < $input['quantity'] ) {
		return new WP_Error( 'ticket_sold_out', 'Not enough tickets remain.', array( 'status' => 409 ) ); }
	if ( null !== $ticket['remaining'] && $ticket['remaining'] < $input['quantity'] ) {
		return new WP_Error( 'ticket_sold_out', sprintf( 'Not enough %s tickets remain.', $ticket['name'] ), array( 'status' => 409 ) ); }
	if ( $code && $code['max_uses'] > 0 && extrachill_shop_ticket_code_uses( (int) $offer['event_id'], $code['code'] ) + $input['quantity'] > $code['max_uses'] ) {
		return extrachill_shop_ticket_code_used_up_error(); }
	// Tickets in other open checkouts are held for them (see the hold check below).
	if ( extrachill_shop_ticket_holds_exceed( $offer, $ticket, $input['quantity'] ) ) {
		return extrachill_shop_tickets_held_error(); }
	$seller = extrachill_shop_validate_seller_ref( $offer['seller'] );
	if ( is_wp_error( $seller ) ) {
		return $seller; }
	$canonical = extrachill_shop_get_canonical_seller( $seller );
	if ( is_wp_error( $canonical ) ) {
		return $canonical; }
	$account = extrachill_shop_get_seller_stripe_account( $seller );
	if ( ! $account || ! extrachill_shop_stripe_init() || ! extrachill_shop_seller_can_receive_payments( $seller ) ) {
		return new WP_Error( 'seller_payments_unavailable', 'Seller cannot receive payments.', array( 'status' => 409 ) ); }
	$unit_price = $ticket['unit_price_minor'];
	if ( ! is_int( $unit_price ) || $unit_price < 1 ) {
		return new WP_Error( 'invalid_ticket_price', 'Invalid ticket price.' );
	}
	$fee_payer = extrachill_shop_get_seller_fee_payer( $seller );
	$amounts   = extrachill_shop_ticket_checkout_amounts( $offer, $seller, $unit_price, $input['quantity'], $fee_payer );
	if ( isset( $input['expected_price'] ) && extrachill_shop_ticket_price_key( $amounts ) !== $input['expected_price'] ) {
		return new WP_Error( 'ticket_price_changed', __( 'The ticket price has changed. Refresh this page to see the new price before you pay.', 'extrachill-shop' ), array( 'status' => 409 ) );
	}

	$expires_at = time() + EXTRACHILL_SHOP_TICKET_HOLD_SECONDS;
	$order      = extrachill_shop_create_ticket_order( array(
		'buyer'      => $buyer,
		'name'       => $name,
		'email'      => $input['email'],
		'seller'     => $seller,
		'account'    => $account,
		'fee_payer'  => $fee_payer,
		'offer'      => $offer,
		'ticket'     => $ticket,
		'code'       => $code ? $code['code'] : '',
		'quantity'   => $input['quantity'],
		'amounts'    => $amounts,
		'terms'      => $terms + array( 'venue_show_updates' => true === ( $input['venue_show_updates'] ?? false ) ? 'yes' : 'no' ),
		'hold_until' => $expires_at,
	) );
	if ( is_wp_error( $order ) ) {
		return new WP_Error( 'ticket_checkout_failed', 'Ticket checkout failed.', array( 'status' => 502 ) ); }
	// The order now holds its tickets. Re-count every hold, this one included:
	// two checkouts racing for the last tickets both see each other's holds
	// once both are saved, so at worst both step back; neither oversells.
	if ( extrachill_shop_ticket_holds_exceed( $offer, $ticket, 0 ) ) {
		$order->delete( true );
		return extrachill_shop_tickets_held_error(); }
	// Same for a capped code: racing checkouts see each other's uses.
	if ( $code && $code['max_uses'] > 0 && extrachill_shop_ticket_code_uses( (int) $offer['event_id'], $code['code'] ) > $code['max_uses'] ) {
		$order->delete( true );
		return extrachill_shop_ticket_code_used_up_error(); }

	$metadata = array(
		'event_id'    => (string) $offer['event_id'],
		'quantity'    => (string) $input['quantity'],
		'name'        => $name,
		'seller_type' => $seller['type'],
		'seller_id'   => (string) $seller['id'],
		'kind'        => EXTRACHILL_SHOP_TICKET_KIND,
		'order_id'    => (string) $order->get_id(),
		'ticket_type' => (string) $ticket['id'],
	) + $terms;
	if ( $code ) {
		$metadata['ticket_code'] = $code['code'];
	}
	if ( $buyer > 0 ) {
		$metadata['buyer_user_id'] = (string) $buyer;
	}
	$items = array(
		array(
			'quantity'   => $input['quantity'],
			'price_data' => array(
				'currency'     => $offer['currency'],
				'unit_amount'  => $unit_price,
				'product_data' => array( 'name' => extrachill_shop_ticket_line_name( $offer, $ticket, $code ) ),
			),
		),
	);
	if ( $amounts['service_fee_minor'] > 0 ) {
		$items[] = array(
			'quantity'   => 1,
			'price_data' => array(
				'currency'     => $offer['currency'],
				'unit_amount'  => $amounts['service_fee_minor'],
				'product_data' => array( 'name' => 'Service fee' ),
			),
		); }
	// The Session ID is not known yet. Sign the order and show so guests can
	// cancel only this attempt, without exposing a buyer identity in the URL.
	// It outlives the hold so a fan returning late still learns it expired.
	$cancel_args = array( 'tickets' => 'cancelled' );
	if ( function_exists( 'extrachill_sign' ) ) {
		$cancel_args['cancel_token'] = extrachill_sign( 'ticket-checkout-cancel', array(
			'order' => $order->get_id(),
			'event' => (int) $offer['event_id'],
		), EXTRACHILL_SHOP_TICKET_HOLD_SECONDS + DAY_IN_SECONDS );
	}
	try {
		$session = \Stripe\Checkout\Session::create( array(
			'mode'                => 'payment',
			'line_items'          => $items,
			'customer_email'      => $input['email'],
			'metadata'            => $metadata,
			'payment_intent_data' => array(
				'application_fee_amount' => $amounts['application_fee_minor'],
				'metadata'               => $metadata,
			),
			'success_url'         => add_query_arg( 'tickets', 'success', $offer['url'] ) . '&session_id={CHECKOUT_SESSION_ID}',
			'cancel_url'          => add_query_arg( $cancel_args, $offer['url'] ),
			// Stripe closes the Session when the hold ends.
			'expires_at'          => $expires_at,
		), array( 'stripe_account' => $account ) );
	} catch ( \Exception $e ) {
		// Nobody ever saw this order; it would only clutter the order list.
		$order->delete( true );
		return new WP_Error( 'ticket_checkout_failed', 'Ticket checkout failed.', array( 'status' => 502 ) ); }
	// The Session ID stays the order reference Events keys the passes by.
	$order->update_meta_data( '_extrachill_checkout_sessions', array( $session->id => $account ) );
	$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFERENCE_META, $session->id );
	$order->save();
	return array(
		'checkout_url' => $session->url,
		'session_id'   => $session->id,
	);
}

/** Read the current public offer from Events, the inventory and code owner. */
function extrachill_shop_ticket_checkout_offer( int $event_id, string $code, int $buyer ) {
	$input = array( 'event' => $event_id );
	if ( '' !== $code ) {
		$input['code'] = $code;
	}
	$offer = extrachill_shop_execute_owner_ability( 'events', 'extrachill/get-event-ticket-offer', 'GET', $input, $buyer );
	if ( is_wp_error( $offer ) ) {
		return $offer;
	}
	if ( empty( $offer['enabled'] ) || empty( $offer['sale_open'] ) ) {
		return new WP_Error( 'ticket_sale_closed', 'Ticket sales are closed.', array( 'status' => 409 ) );
	}
	return $offer;
}

/**
 * The minor-unit amounts for a ticket checkout. The buyer preview, the
 * WooCommerce order and the Stripe line items all come from this one call.
 *
 * The buyer pays the Service fee; the venue nets the subtotal. The
 * application fee depends on who pays processing (see extrachill_commerce_ticket_fee()).
 * Rates resolve for this show and seller: global, then any seller and event override.
 * A code lowers the subtotal, and fees follow what the buyer actually pays.
 *
 * @param array  $offer      Events ticket offer (`event_id`, `currency`).
 * @param array  $seller     Validated seller reference.
 * @param int    $unit_price Unit price in minor units, after any code.
 * @param int    $quantity   Tickets in the order.
 * @param string $fee_payer  Who pays processing; only changes the application fee.
 * @return array
 */
function extrachill_shop_ticket_checkout_amounts( array $offer, array $seller, int $unit_price, int $quantity, string $fee_payer = '' ): array {
	$subtotal = $unit_price * $quantity;
	$fees     = extrachill_commerce_fee( 'extrachill_ticket', $subtotal, $seller, $quantity, $fee_payer, array( 'event_id' => (int) $offer['event_id'] ) );
	return array(
		'subtotal_minor'        => $subtotal,
		'service_fee_minor'     => $fees['buyer_fee'],
		'total_minor'           => $subtotal + $fees['buyer_fee'],
		'application_fee_minor' => $fees['application_fee'],
		'currency'              => $offer['currency'],
		// Who the application fee assumed pays processing: `account` or `platform`.
		'processing_payer'      => extrachill_commerce_processing_payer( $fee_payer ),
	);
}

/** A buyer-facing price version, not an authorization token. */
function extrachill_shop_ticket_price_key( array $amounts ): string {
	return $amounts['currency'] . ':' . $amounts['subtotal_minor'] . ':' . $amounts['service_fee_minor'];
}

/**
 * Public prices for all selectable quantities, without creating a hold or calling Stripe.
 * The processing payer only affects the application fee, which is not returned here.
 */
function extrachill_shop_get_ticket_checkout_prices( array $input ) {
	$entered = strtoupper( trim( (string) ( $input['code'] ?? '' ) ) );
	$offer   = extrachill_shop_ticket_checkout_offer( (int) $input['event'], $entered, 0 );
	if ( is_wp_error( $offer ) ) {
		return $offer;
	}
	$seller = extrachill_shop_validate_seller_ref( $offer['seller'] );
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}
	$prices = array();
	$types  = $offer['ticket_types'] ?? array( array( 'id' => EXTRACHILL_SHOP_DEFAULT_TICKET_TYPE ) );
	foreach ( $types as $type ) {
		$priced = extrachill_shop_ticket_checkout_type( $offer, (string) $type['id'], '' !== $entered );
		if ( is_wp_error( $priced ) || $priced['ticket']['unit_price_minor'] < 1 ) {
			continue;
		}
		$ticket = $priced['ticket'];
		$limit  = min( 10, $offer['remaining'] ?? 10, $ticket['remaining'] ?? 10 );
		for ( $quantity = 1; $quantity <= $limit; ++$quantity ) {
			$amounts  = extrachill_shop_ticket_checkout_amounts( $offer, $seller, $ticket['unit_price_minor'], $quantity );
			$prices[] = array(
				'ticket_type'       => $ticket['id'],
				'quantity'          => $quantity,
				'subtotal_minor'    => $amounts['subtotal_minor'],
				'service_fee_minor' => $amounts['service_fee_minor'],
				'total_minor'       => $amounts['total_minor'],
				'price_key'         => extrachill_shop_ticket_price_key( $amounts ),
			);
		}
	}
	return array(
		'currency' => $offer['currency'],
		'prices'   => $prices,
	);
}

/**
 * Verify that the bearer of the Stripe return link can close this attempt.
 *
 * @param array $input Cancellation input.
 * @return int Authorized order ID, or zero.
 */
function extrachill_shop_ticket_cancel_order_id( array $input ): int {
	$token  = $input['token'] ?? null;
	$claims = is_string( $token ) && function_exists( 'extrachill_verify' ) ? extrachill_verify( 'ticket-checkout-cancel', $token ) : null;
	$event  = (int) ( $claims['event'] ?? 0 );
	return $event > 0 && (int) ( $input['event'] ?? 0 ) === $event ? (int) ( $claims['order'] ?? 0 ) : 0;
}

/**
 * Cancel the signed attempt only after Stripe confirms it can no longer be paid.
 *
 * @param array $input Cancellation input.
 * @return array{cancelled:bool}|WP_Error
 */
function extrachill_shop_cancel_ticket_checkout( array $input ) {
	$order_id = extrachill_shop_ticket_cancel_order_id( $input );
	if ( $order_id <= 0 ) {
		return new WP_Error( 'invalid_ticket_cancel', 'This checkout link is no longer valid.', array( 'status' => 403 ) );
	}
	return extrachill_shop_with_ticket_order_lock( $order_id, static function () use ( $order_id, $input ) {
		return extrachill_shop_cancel_locked_ticket_checkout( $order_id, (int) $input['event'] );
	} );
}

/**
 * Close an unpaid ticket checkout under the same order lock as fulfilment.
 *
 * `expired` is true when Stripe's hold ran out before the fan came back, as
 * opposed to the fan leaving through Back while the Session was still open.
 *
 * @param int $order_id Authorized order ID.
 * @param int $event_id Authorized event ID.
 * @return array{cancelled:bool,expired:bool}|WP_Error
 */
function extrachill_shop_cancel_locked_ticket_checkout( int $order_id, int $event_id ) {
	$not_cancelled = array(
		'cancelled' => false,
		'expired'   => false,
	);
	$order         = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
	if ( ! $order instanceof WC_Order || ! extrachill_shop_order_is_ticket( $order ) || (int) $order->get_meta( EXTRACHILL_SHOP_TICKET_EVENT_META ) !== $event_id ) {
		return $not_cancelled;
	}
	if ( $order->has_status( 'cancelled' ) ) {
		// Expiry (webhook or reconciliation) closed it unless the fan used Back.
		return array(
			'cancelled' => true,
			'expired'   => ! $order->get_meta( EXTRACHILL_SHOP_TICKET_BUYER_CANCELLED_META ),
		);
	}
	if ( ! $order->has_status( array( 'pending', 'failed' ) ) || $order->is_paid() || $order->get_meta( '_extrachill_payment_intent' ) ) {
		return $not_cancelled;
	}

	$sessions = extrachill_shop_order_checkout_sessions( $order );
	$id       = (string) array_key_last( $sessions );
	$account  = (string) ( $sessions[ $id ] ?? '' );
	if ( '' === $id || '' === $account || ! extrachill_shop_stripe_init() ) {
		return $not_cancelled;
	}
	$options = extrachill_shop_stripe_account_options( $account );
	try {
		$session = \Stripe\Checkout\Session::retrieve( $id, $options );
		if ( $session->id !== $id || EXTRACHILL_SHOP_TICKET_KIND !== ( $session->metadata->kind ?? '' ) || (int) ( $session->metadata->order_id ?? 0 ) !== $order_id ) {
			return $not_cancelled;
		}
		if ( 'open' === $session->status && 'unpaid' === $session->payment_status ) {
			// Record the fan's Back before Stripe can close the Session, so a
			// lost expire response is never reported as a timeout.
			$order->update_meta_data( EXTRACHILL_SHOP_TICKET_BUYER_CANCELLED_META, '1' );
			$order->save();
			$session = $session->expire( null, $options );
		}
	} catch ( \Exception $e ) {
		// Payment may have won the race to close the Session. Leave all
		// inventory and fulfilment decisions to the normal webhook paths.
		return new WP_Error( 'ticket_cancel_unconfirmed', 'We could not confirm that checkout was cancelled.', array( 'status' => 502 ) );
	}
	if ( 'expired' !== $session->status || 'unpaid' !== $session->payment_status || $session->id !== $id
		|| EXTRACHILL_SHOP_TICKET_KIND !== ( $session->metadata->kind ?? '' ) || (int) ( $session->metadata->order_id ?? 0 ) !== $order_id ) {
		return $not_cancelled;
	}

	$result = extrachill_shop_close_checkout_session( $session, $account, 'expired', EXTRACHILL_SHOP_TICKET_KIND );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$closed = wc_get_order( $order_id );
	if ( ! $closed instanceof WC_Order || ! $closed->has_status( 'cancelled' ) ) {
		return $not_cancelled;
	}
	return array(
		'cancelled' => true,
		'expired'   => ! $closed->get_meta( EXTRACHILL_SHOP_TICKET_BUYER_CANCELLED_META ),
	);
}

/**
 * The ticket type a checkout buys, priced with the entered code.
 *
 * A show with one buyer-visible type sells it without asking. A code that
 * does not match, or does not work on the chosen type, is refused rather
 * than silently charging full price.
 *
 * @param array  $offer       Events ticket offer, read with the code.
 * @param string $type_id     Requested type ('' for the only one).
 * @param bool   $code_entered Whether the buyer entered a code.
 * @return array{ticket: array, code: array|null}|WP_Error
 */
function extrachill_shop_ticket_checkout_type( array $offer, string $type_id, bool $code_entered ) {
	$code = is_array( $offer['code'] ?? null ) ? $offer['code'] : null;
	if ( $code_entered && ( ! $code || ! empty( $offer['code_invalid'] ) ) ) {
		return new WP_Error( 'ticket_code_invalid', 'That code does not work for this show.', array( 'status' => 400 ) );
	}
	// An Events offer from before ticket types sells its one price.
	$types = isset( $offer['ticket_types'] ) ? array_values( (array) $offer['ticket_types'] ) : array(
		array(
			'id'               => EXTRACHILL_SHOP_DEFAULT_TICKET_TYPE,
			'name'             => 'General admission',
			'price_minor'      => $offer['price_minor'] ?? 0,
			'unit_price_minor' => $offer['price_minor'] ?? 0,
			'remaining'        => $offer['remaining'] ?? null,
			'code_applies'     => false,
		),
	);
	if ( '' === $type_id && 1 === count( $types ) ) {
		$type_id = (string) $types[0]['id'];
	}
	foreach ( $types as $type ) {
		if ( (string) $type['id'] !== $type_id ) {
			continue;
		}
		if ( $code && empty( $type['code_applies'] ) ) {
			return new WP_Error( 'ticket_code_not_applicable', sprintf( 'That code does not work on %s tickets.', $type['name'] ), array( 'status' => 400 ) );
		}
		if ( $code && (int) $type['unit_price_minor'] < 1 ) {
			return new WP_Error( 'ticket_code_free', 'That code makes the ticket free. Ask the host to put you on the guest list.', array( 'status' => 400 ) );
		}
		return array(
			'ticket' => array(
				'id'               => (string) $type['id'],
				'name'             => (string) $type['name'],
				'price_minor'      => (int) $type['price_minor'],
				'unit_price_minor' => (int) $type['unit_price_minor'],
				'remaining'        => null === $type['remaining'] ? null : (int) $type['remaining'],
			),
			'code'   => $code ? array(
				'code'     => (string) $code['code'],
				'max_uses' => (int) ( $code['max_uses'] ?? 0 ),
			) : null,
		);
	}
	return new WP_Error( 'ticket_type_unavailable', 'Choose a ticket type that is on sale.', array( 'status' => 400 ) );
}

/**
 * Whether open checkouts leave too few tickets for this one.
 *
 * Checks the show's remaining and the type's own remaining against the
 * holds on each. Pass 0 for $quantity after this checkout's own order is
 * saved, which then counts among the holds.
 *
 * @param array $offer    Events ticket offer.
 * @param array $ticket   Ticket type from extrachill_shop_ticket_checkout_type().
 * @param int   $quantity Tickets wanted, or 0 once this order holds them.
 * @return bool
 */
function extrachill_shop_ticket_holds_exceed( array $offer, array $ticket, int $quantity ): bool {
	if ( null === $offer['remaining'] && null === $ticket['remaining'] ) {
		return false;
	}
	$holds = extrachill_shop_held_ticket_quantities( (int) $offer['event_id'] );
	if ( null !== $offer['remaining'] && $offer['remaining'] - $holds['held'] < $quantity ) {
		return true;
	}
	return null !== $ticket['remaining'] && $ticket['remaining'] - (int) ( $holds['by_type'][ $ticket['id'] ] ?? 0 ) < $quantity;
}

/**
 * Stripe line item name: the show, plus the type and code when they add anything.
 *
 * @param array      $offer  Events ticket offer.
 * @param array      $ticket Ticket type.
 * @param array|null $code   Code used.
 * @return string
 */
function extrachill_shop_ticket_line_name( array $offer, array $ticket, ?array $code ): string {
	$name = (string) $offer['title'];
	if ( ! empty( $ticket['named'] ) ) {
		$name .= ' — ' . $ticket['name'];
	}
	if ( $code && $ticket['unit_price_minor'] < $ticket['price_minor'] ) {
		$name .= ' (code ' . $code['code'] . ')';
	}
	return $name;
}

/**
 * The ticket type to issue passes as. The default type is left out, so
 * single-price shows send exactly what they always did.
 *
 * @param WC_Order $order Ticket order.
 * @return array `{ ticket_type }` or empty.
 */
function extrachill_shop_ticket_issue_type( $order ): array {
	$type = extrachill_shop_ticket_order_type( $order );
	return EXTRACHILL_SHOP_DEFAULT_TICKET_TYPE === $type ? array() : array( 'ticket_type' => $type );
}

/**
 * Error for a code that has bought all the tickets it may.
 *
 * @return WP_Error
 */
function extrachill_shop_ticket_code_used_up_error(): WP_Error {
	return new WP_Error( 'ticket_code_used_up', 'That code has no tickets left. Try fewer tickets or another code.', array( 'status' => 409 ) );
}

/**
 * Error for a checkout whose tickets are all held by other open checkouts.
 *
 * @return WP_Error
 */
function extrachill_shop_tickets_held_error(): WP_Error {
	return new WP_Error(
		'tickets_held',
		'The remaining tickets are held in other checkouts. Try again in a few minutes.',
		array(
			'status'      => 409,
			'retry_after' => EXTRACHILL_SHOP_TICKET_HOLD_SECONDS,
		)
	);
}

/**
 * Error for a ticket checkout without Terms of Service acceptance.
 *
 * @return WP_Error
 */
function extrachill_shop_ticket_terms_required_error(): WP_Error {
	return new WP_Error(
		'terms_required',
		'Please agree to the Terms of Service to buy tickets.',
		array(
			'status'        => 400,
			'terms_url'     => extrachill_shop_legal_document( 'terms', 'url' ),
			'terms_version' => extrachill_shop_legal_document( 'terms', 'version' ),
		)
	);
}

/**
 * Report a ticket sale, or a refund of one, to Events' settlement ledger.
 *
 * Idempotent on Events' side: the sale is keyed by the order reference and
 * each refund by its Stripe refund (or dispute) ID.
 *
 * @param WC_Order    $order  Ticket order.
 * @param object|null $refund Stripe refund (or a dispute shaped like one).
 * @return true|WP_Error
 */
function extrachill_shop_record_ticket_sales( $order, $refund = null ) {
	$reference = (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META );
	$amounts   = extrachill_shop_ticket_order_amounts( $order );
	$tickets   = extrachill_shop_ticket_order_quantity( $order );
	$created   = $order->get_date_created();
	$input     = array(
		'event_id'           => (int) $order->get_meta( EXTRACHILL_SHOP_TICKET_EVENT_META ),
		'tickets_sold'       => $tickets,
		'gross_minor'        => $amounts['total_minor'],
		'fees_minor'         => $amounts['application_fee_minor'],
		'currency'           => $amounts['currency'],
		'period_start'       => gmdate( 'Y-m-d H:i:s', $created ? $created->getTimestamp() : time() ),
		'external_report_id' => $refund ? (string) ( $refund->id ?? '' ) : $reference,
		'order_reference'    => $reference,
	);
	if ( $refund ) {
		$refunded             = (int) ( $refund->amount ?? 0 );
		$input['gross_minor'] = - $refunded;
		$input['fees_minor']  = - (int) ( $refund->metadata->application_fee_minor ?? 0 );
		// Only a full refund cancels tickets; partial refunds are money only.
		$input['tickets_sold'] = $refunded === $amounts['total_minor'] ? -$tickets : 0;
		$input['period_start'] = gmdate( 'Y-m-d H:i:s', (int) ( $refund->created ?? time() ) );
	}
	$result = extrachill_shop_execute_ticket_owner_ability( 'record-checkout-ticket-sales', $input );
	return is_wp_error( $result ) ? $result : true;
}

/**
 * Reason shown on the WooCommerce refund for a ticket refund reason.
 *
 * @param string $reason `seller_refund`, `sold_out`, `issuance_failed`, `show_unavailable` or `stripe_refund`.
 * @return string
 */
function extrachill_shop_ticket_refund_label( string $reason ): string {
	if ( 'sold_out' === $reason ) {
		return 'The show sold out before the tickets were issued.';
	}
	if ( 'issuance_failed' === $reason ) {
		return 'The tickets could not be issued.';
	}
	if ( 'show_unavailable' === $reason ) {
		return 'The show was no longer accepting ticket purchases when payment was fulfilled.';
	}
	return 'seller_refund' === $reason ? 'Refunded by the seller.' : 'Refunded from the seller\'s payout dashboard.';
}

/**
 * Record money returned to the buyer as a WooCommerce refund, without
 * refunding the payment again.
 *
 * Idempotent: a Stripe refund (or dispute) already recorded on the order is
 * skipped, and the amount is capped at what the order has left to refund.
 * A fully refunded order becomes `refunded`.
 *
 * @param WC_Order $order     Ticket order.
 * @param string   $refund_id Stripe refund or dispute ID.
 * @param int      $minor     Amount returned, minor units.
 * @param string   $reason    Refund reason shown on the order.
 * @return true|WP_Error
 */
function extrachill_shop_record_ticket_refund( $order, string $refund_id, int $minor, string $reason ) {
	if ( '' === $refund_id || in_array( $refund_id, extrachill_shop_recorded_stripe_refunds( $order ), true ) ) {
		return true;
	}
	// Earlier refunds may have been recorded through another copy of the order.
	$fresh    = wc_get_order( $order->get_id() );
	$order    = $fresh instanceof WC_Order ? $fresh : $order;
	$currency = extrachill_shop_ticket_order_amounts( $order )['currency'];
	$minor    = min( $minor, ec_currency_to_minor( $order->get_remaining_refund_amount(), $currency ) );
	if ( $minor <= 0 ) {
		return true;
	}
	$wc_refund = wc_create_refund(
		array(
			'order_id'       => (int) $order->get_id(),
			'amount'         => ec_currency_from_minor( $minor, $currency ),
			'reason'         => $reason,
			'refund_payment' => false,
		)
	);
	if ( is_wp_error( $wc_refund ) ) {
		return new WP_Error( 'ticket_refund_record_failed', 'Could not record refund ' . $refund_id . ': ' . $wc_refund->get_error_message(), array( 'status' => 500 ) );
	}
	$wc_refund->update_meta_data( EXTRACHILL_SHOP_REFUND_ID_META, $refund_id );
	$wc_refund->save();
	return true;
}

/**
 * Refund a ticket order in full.
 *
 * No amount means the whole charge: the tickets and the Service fee go back to
 * the buyer, and `refund_application_fee` returns Extra Chill's share to the
 * venue, so Extra Chill keeps nothing on a refunded order. The refund is then
 * recorded with Events and as a WooCommerce refund.
 *
 * @param WC_Order $order  Ticket order.
 * @param string   $reason Refund reason (`seller_refund`, `sold_out`, `issuance_failed` or `show_unavailable`).
 * @return true|WP_Error
 */
function extrachill_shop_ticket_refund_payment( $order, $reason ) {
	$reference = (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META );
	// A new idempotency key per attempt. Stripe keeps a refused request's
	// result under its key for 24 hours, so a retry under the same key would
	// replay the refusal instead of trying again. A full refund cannot be
	// issued twice: Stripe refuses a second refund of a refunded charge.
	$attempt = (int) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_ATTEMPTS_META ) + 1;
	$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_ATTEMPTS_META, (string) $attempt );
	$order->save();
	try {
		$refund = \Stripe\Refund::create( array(
			'payment_intent'         => (string) $order->get_meta( '_extrachill_payment_intent' ),
			'refund_application_fee' => true,
			'metadata'               => array(
				'order_reference'       => $reference,
				'order_id'              => (string) $order->get_id(),
				'reason'                => $reason,
				'application_fee_minor' => (string) extrachill_shop_ticket_order_amounts( $order )['application_fee_minor'],
			),
		), array(
			'stripe_account'  => (string) $order->get_meta( '_extrachill_stripe_account' ),
			'idempotency_key' => 'ticket-refund-' . $reference . '-' . $attempt,
		) );
	} catch ( \Exception $e ) {
		return new WP_Error( 'ticket_refund_failed', 'Ticket refund failed.', array( 'status' => 502 ) ); }
	if ( 'succeeded' !== ( $refund->status ?? 'succeeded' ) ) {
		return new WP_Error( 'ticket_refund_pending', 'Ticket refund has not succeeded yet.', array( 'status' => 409 ) );
	}
	// The money has moved, so never report this refund as failed. The
	// charge.refunded webhook re-records both observations idempotently.
	$result = extrachill_shop_record_ticket_sales( $order, $refund );
	if ( is_wp_error( $result ) ) {
		error_log( 'Extra Chill ticket settlement record deferred for refund ' . $refund->id . ': ' . $result->get_error_code() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator visibility; webhook retries the record.
	}
	$order->delete_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META );
	$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_REASON_META, $reason );
	$order->save();
	$result = extrachill_shop_record_ticket_refund( $order, (string) $refund->id, (int) $refund->amount, extrachill_shop_ticket_refund_label( $reason ) );
	if ( is_wp_error( $result ) ) {
		error_log( 'Extra Chill ticket refund record deferred for ' . $refund->id . ': ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator visibility; webhook retries the record.
	}
	return true;
}

/**
 * Only known, deterministic issuance rejections are terminal. A 4xx alone
 * could mean rate limiting, broken service credentials or routing trouble.
 *
 * @param WP_Error $error Issuance error from Events.
 * @return bool
 */
function extrachill_shop_ticket_issuance_is_terminal( WP_Error $error ): bool {
	$terminal = array(
		'invalid_ticket_purchase'     => 400,
		'ability_invalid_input'       => 400,
		'event_not_found'             => 404,
		'ticket_idempotency_conflict' => 409,
	);
	$data     = $error->get_error_data();
	$status   = $terminal[ $error->get_error_code() ] ?? null;
	return null !== $status && (int) ( $data['status'] ?? 0 ) === $status && empty( $data['retryable'] ) && empty( $data['transient'] );
}

/**
 * Confirm the order has no usable passes before refunding failed issuance.
 * Status lookup failures must retry, never trigger a speculative refund.
 *
 * @param WC_Order $order  Ticket order.
 * @param string   $reason `sold_out` or `issuance_failed`.
 * @return true|WP_Error
 */
function extrachill_shop_ticket_refund_unissued( $order, string $reason ) {
	$status = extrachill_shop_execute_ticket_owner_ability( 'get-ticket-order-status', array(
		'order_reference' => (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META ),
	) );
	if ( is_wp_error( $status ) ) {
		return $status;
	}
	if ( ! is_array( $status ) || ! isset( $status['passes'] ) || ! is_array( $status['passes'] ) ) {
		return new WP_Error( 'ticket_status_unavailable', 'Please retry ticket fulfilment.', array( 'status' => 502 ) );
	}
	foreach ( $status['passes'] as $pass ) {
		if ( in_array( $pass['status'] ?? '', array( 'active', 'redeemed' ), true ) ) {
			$order->payment_complete( (string) $order->get_meta( '_extrachill_payment_intent' ) );
			return true;
		}
	}
	$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META, $reason );
	$order->save();
	return extrachill_shop_ticket_refund_payment( $order, $reason );
}

/**
 * Check whether a paid Session's charge still permits issuing passes.
 *
 * @param string $intent PaymentIntent ID.
 * @param string $account Connected account.
 * @return object|WP_Error Charge, or a retryable verification/dispute error.
 */
function extrachill_shop_ticket_charge_for_fulfilment( string $intent, string $account ) {
	$payment = extrachill_shop_retrieve_payment_intent( $intent, $account, array( 'latest_charge' ) );
	if ( is_wp_error( $payment ) ) {
		return $payment;
	}
	$charge = $payment->latest_charge ?? null;
	if ( ! is_object( $charge ) || empty( $charge->id ) || ! isset( $charge->refunded, $charge->disputed ) ) {
		return new WP_Error( 'ticket_charge_unverified', 'Could not verify the ticket charge.', array( 'status' => 502 ) );
	}
	if ( $charge->refunded || ! $charge->disputed ) {
		return $charge;
	}
	// A disputed charge may still be flagged after a win. Only allow
	// fulfilment if Stripe confirms that every dispute ended favorably.
	try {
		// @phpstan-ignore-next-line staticMethod.notFound -- Dispute::all comes from the SDK's ApiOperations\All trait.
		$disputes = \Stripe\Dispute::all(
			array(
				'charge' => $charge->id,
				'limit'  => 100,
			),
			extrachill_shop_stripe_account_options( $account )
		);
		if ( empty( $disputes->data ) || ( $disputes->has_more ?? true ) ) {
			return new WP_Error( 'ticket_dispute_lookup_failed', 'Could not verify disputes for the ticket charge.', array( 'status' => 502 ) );
		}
		foreach ( $disputes->data as $dispute ) {
			if ( ! in_array( $dispute->status ?? '', array( 'won', 'warning_closed' ), true ) ) {
				return new WP_Error( 'ticket_charge_disputed', 'The ticket charge has an open or lost dispute.', array( 'status' => 409 ) );
			}
		}
	} catch ( \Exception $e ) {
		return new WP_Error( 'ticket_dispute_lookup_failed', 'Could not verify disputes for the ticket charge.', array( 'status' => 502 ) );
	}
	return $charge;
}

/**
 * Serialize fulfilment and seller refunds for a ticket order.
 *
 * @param int      $order_id Order ID.
 * @param callable $callback Operation that reloads the order under the lock.
 * @return mixed Operation result or a retryable WP_Error.
 */
function extrachill_shop_with_ticket_order_lock( int $order_id, callable $callback ) {
	global $wpdb;
	$lock = 'ec_shop_ticket_' . md5( $wpdb->prefix . ':' . $order_id );
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
		return new WP_Error( 'ticket_order_busy', 'Another ticket operation is in progress. Try again shortly.', array( 'status' => 409 ) );
	}
	try {
		return $callback();
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/**
 * Issue the passes for a paid ticket Session.
 *
 * Store the PaymentIntent first (refund and dispute webhooks find the order
 * through it), record the sale, then check the current charge before issuing
 * passes and completing the order. A failed step returns an error so Stripe
 * retries; every step is idempotent. Sold-out orders, orders whose
 * issuance was permanently rejected, and shows that became unavailable are
 * refunded.
 *
 * @param object $session Checkout Session.
 * @param string $account Connected account.
 * @return true|WP_Error
 */
function extrachill_shop_fulfil_ticket_session( $session, $account ) {
	if ( 'paid' !== ( $session->payment_status ?? '' ) ) {
		return true;
	}
	return extrachill_shop_with_ticket_order_lock( (int) ( $session->metadata->order_id ?? 0 ), static function () use ( $session, $account ) {
		return extrachill_shop_fulfil_locked_ticket_session( $session, $account );
	} );
}

/**
 * Fulfil a paid session while holding its order lock.
 *
 * @param object $session Checkout Session.
 * @param string $account Connected account.
 * @return true|WP_Error
 */
function extrachill_shop_fulfil_locked_ticket_session( $session, $account ) {
	$session_id = (string) ( $session->id ?? '' );
	$intent     = (string) ( $session->payment_intent ?? '' );
	$order      = extrachill_shop_get_session_order( $session, $account, EXTRACHILL_SHOP_TICKET_KIND );
	if ( is_wp_error( $order ) ) {
		return $order; }
	if ( ! $order->has_status( array( 'pending', 'failed' ) ) ) {
		return true; }
	if ( '' === $intent ) {
		return new WP_Error( 'stripe_payment_intent_missing', 'No Stripe PaymentIntent to verify.', array( 'status' => 409 ) );
	}
	$order->update_meta_data( '_extrachill_payment_intent', $intent );
	$order->set_transaction_id( $intent );
	$order->save();
	$result = extrachill_shop_record_ticket_sales( $order );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$charge = extrachill_shop_ticket_charge_for_fulfilment( $intent, (string) $account );
	if ( is_wp_error( $charge ) ) {
		return $charge;
	}
	if ( ! empty( $charge->refunded ) ) {
		return extrachill_shop_ticket_charge_refunded( $charge, $account );
	}
	$pending_refund = $order->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META );
	if ( in_array( $pending_refund, array( 'sold_out', 'issuance_failed' ), true ) ) {
		return extrachill_shop_ticket_refund_payment( $order, $pending_refund );
	}
	if ( in_array( $pending_refund, array( 'show_unavailable', 'seller_refund' ), true ) ) {
		return extrachill_shop_finish_ticket_refund( $order, $pending_refund );
	}
	$issue  = array(
		'event'              => (int) $order->get_meta( EXTRACHILL_SHOP_TICKET_EVENT_META ),
		'quantity'           => extrachill_shop_ticket_order_quantity( $order ),
		'name'               => (string) ( $session->metadata->name ?? trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ),
		'email'              => $session->customer_details->email ?? $session->customer_email ?? $order->get_billing_email(),
		'idempotency_key'    => $session_id,
		'order_reference'    => $session_id,
		'payment_reference'  => $intent,
		'buyer_user_id'      => (int) $order->get_customer_id(),
		'venue_show_updates' => 'yes' === $order->get_meta( '_extrachill_venue_show_updates' ),
		'seller'             => extrachill_shop_get_order_seller( $order ),
	) + extrachill_shop_ticket_issue_type( $order );
	$result = extrachill_shop_execute_ticket_owner_ability( 'issue-ticket-passes', $issue );
	if ( is_wp_error( $result ) ) {
		return extrachill_shop_ticket_issuance_is_terminal( $result ) ? extrachill_shop_ticket_refund_unissued( $order, 'issuance_failed' ) : $result;
	}
	if ( 'sold_out' === ( $result['status'] ?? '' ) ) {
		return extrachill_shop_ticket_refund_unissued( $order, 'sold_out' );
	}
	if ( 'show_unavailable' === ( $result['status'] ?? '' ) ) {
		// A previous delivery may have inserted passes before completing the order.
		return extrachill_shop_finish_ticket_refund( $order, 'show_unavailable' );
	}
	if ( 'issued' !== ( $result['status'] ?? '' ) ) {
		return new WP_Error( 'ticket_fulfilment_failed', 'Unexpected ticket response.', array( 'status' => 502 ) ); }
	// Pass emails Events could not queue are retried by the reconciliation job.
	if ( (int) ( $result['emails_failed'] ?? 0 ) > 0 ) {
		$order->update_meta_data( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META, '1' );
		$order->add_order_note( sprintf( '%d pass email(s) could not be sent to the buyer; they will be retried.', (int) $result['emails_failed'] ) );
	}
	// Nothing to ship, so WooCommerce moves it straight to `completed`.
	$order->payment_complete( $intent );
	$order->save();
	return true;
}

/**
 * Permission for refunding one ticket order: manage the order's seller.
 *
 * @param array $input `{ order_reference }`.
 * @return true|WP_Error
 */
function extrachill_shop_ticket_refund_permission( array $input ) {
	$order = extrachill_shop_get_ticket_order( (string) ( $input['order_reference'] ?? '' ) );
	if ( ! $order ) {
		return new WP_Error( 'ticket_order_not_found', 'Ticket order not found.', array( 'status' => 404 ) ); }
	return extrachill_shop_can_manage_seller( get_current_user_id(), extrachill_shop_get_order_seller( $order ) );
}

/**
 * Permission for refunding a show's ticket orders: manage the show's ticket seller.
 *
 * @param array $input `{ event_id }`.
 * @return true|WP_Error
 */
function extrachill_shop_event_ticket_refund_permission( array $input ) {
	$seller = extrachill_shop_execute_ticket_owner_ability( 'get-event-ticket-seller', array( 'event' => (int) ( $input['event_id'] ?? 0 ) ) );
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}
	return extrachill_shop_can_manage_seller( get_current_user_id(), $seller['seller'] ?? null );
}

/**
 * Refund a ticket order for its seller.
 *
 * Never after check-in: Events reports whether any pass was redeemed, and
 * revoking the passes first makes Events refuse atomically if a check-in won
 * the race. A refund whose passes are revoked but whose payment refund failed
 * stays `refund_pending` and can be retried.
 *
 * @param array $input `{ order_reference }`.
 * @param bool  $report_replay Whether to distinguish an already refunded order.
 * @return array|WP_Error `{ refunded: true }` (with `already_refunded` on reported replays).
 */
function extrachill_shop_refund_ticket_order( array $input, bool $report_replay = false ) {
	$reference = (string) ( $input['order_reference'] ?? '' );
	$order     = extrachill_shop_get_ticket_order( $reference );
	if ( ! $order ) {
		return new WP_Error( 'ticket_order_not_found', 'Ticket order not found.', array( 'status' => 404 ) );
	}
	return extrachill_shop_with_ticket_order_lock( $order->get_id(), static function () use ( $reference, $report_replay ) {
		return extrachill_shop_refund_locked_ticket_order( $reference, $report_replay );
	} );
}

/**
 * Recheck current order state and seller permission under the order lock.
 *
 * @param string $reference Order reference.
 * @param bool   $report_replay Whether to distinguish an already refunded order.
 * @return array|WP_Error
 */
function extrachill_shop_refund_locked_ticket_order( string $reference, bool $report_replay = false ) {
	$order = extrachill_shop_get_ticket_order( $reference );
	if ( ! $order ) {
		return new WP_Error( 'ticket_order_not_found', 'Ticket order not found.', array( 'status' => 404 ) );
	}
	$permission = extrachill_shop_can_manage_seller( get_current_user_id(), extrachill_shop_get_order_seller( $order ) );
	if ( true !== $permission ) {
		return $permission;
	}
	$state = extrachill_shop_ticket_order_state( $order );
	if ( 'refunded' === $state || '' !== (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_REASON_META ) ) {
		// Stripe already returned the money, even if WooCommerce is waiting for webhook reconciliation.
		if ( $report_replay ) {
			return array(
				'refunded'         => true,
				'already_refunded' => true,
			);
		}
		return array( 'refunded' => true );
	}
	// Stripe refuses refunds on a disputed charge; the bank decides it now.
	if ( 'disputed' === $state ) {
		return new WP_Error( 'ticket_disputed', 'This payment is disputed, so it can only be settled in your payout dashboard.', array( 'status' => 409 ) ); }
	$paid_pending = $order->has_status( array( 'pending', 'failed' ) ) && '' !== (string) $order->get_meta( '_extrachill_payment_intent' );
	if ( ! $paid_pending && ! in_array( $state, array( 'issued', 'refund_pending' ), true ) ) {
		return new WP_Error( 'ticket_not_paid', 'This ticket order was never paid.', array( 'status' => 409 ) ); }
	$status = extrachill_shop_execute_ticket_owner_ability( 'get-ticket-order-status', array( 'order_reference' => $reference ) );
	if ( is_wp_error( $status ) ) {
		return $status; }
	if ( ! empty( $status['any_redeemed'] ) || ( empty( $status['refundable'] ) && ! $paid_pending && 'refund_pending' !== $state ) ) {
		return new WP_Error( 'ticket_already_redeemed', 'This ticket order is not refundable.', array( 'status' => 409 ) ); }
	if ( ! extrachill_shop_stripe_init() || '' === (string) $order->get_meta( '_extrachill_payment_intent' ) ) {
		return new WP_Error( 'ticket_payment_unavailable', 'Ticket payment unavailable.' ); }
	// A pending order may have crashed before its sale was recorded.
	if ( $paid_pending ) {
		$result = extrachill_shop_record_ticket_sales( $order );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	}
	$result = extrachill_shop_revoke_and_refund_ticket_order( $order, 'seller_refund' );
	return is_wp_error( $result ) ? $result : array( 'refunded' => true );
}

/**
 * Resume a refund during fulfilment. If someone already checked in before
 * the refund could revoke their passes, finish recording the paid order.
 *
 * @param WC_Order $order Ticket order.
 * @param string   $reason Ticket refund reason.
 * @return true|WP_Error
 */
function extrachill_shop_finish_ticket_refund( $order, string $reason ) {
	$result = extrachill_shop_revoke_and_refund_ticket_order( $order, $reason );
	if ( is_wp_error( $result ) && 'ticket_already_redeemed' === $result->get_error_code() ) {
		$order->payment_complete( (string) $order->get_meta( '_extrachill_payment_intent' ) );
		return true;
	}
	return $result;
}

/**
 * Revoke passes atomically against check-in before refunding the payment.
 *
 * @param WC_Order $order Ticket order.
 * @param string   $reason Ticket refund reason.
 * @return true|WP_Error
 */
function extrachill_shop_revoke_and_refund_ticket_order( $order, string $reason ) {
	$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META, $reason );
	$order->save();
	$result = extrachill_shop_execute_ticket_owner_ability( 'revoke-ticket-passes', array(
		'order_reference' => (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META ),
		'reason'          => $reason,
	) );
	if ( is_wp_error( $result ) ) {
		if ( 'ticket_already_redeemed' === $result->get_error_code() ) {
			$order->delete_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META );
			$order->save();
		}
		return $result;
	}
	return extrachill_shop_ticket_refund_payment( $order, $reason );
}

/**
 * Reconcile `charge.refunded` on a ticket payment.
 *
 * Each succeeded refund is recorded with Events and as a WooCommerce refund
 * (once per Stripe refund ID, without calling Stripe again). A full refund
 * also cancels the passes; a partial one (from the seller's dashboard) is
 * money only, so the passes keep working.
 *
 * @param object $charge  Stripe charge.
 * @param string $account Connected account.
 * @return true|WP_Error WP_Error asks Stripe to retry.
 */
function extrachill_shop_ticket_charge_refunded( $charge, $account ) {
	$order = extrachill_shop_find_ticket_order_by_payment_intent( (string) ( $charge->payment_intent ?? '' ), $account );
	if ( ! $order ) {
		return new WP_Error( 'ticket_order_not_found', 'Ticket payment not indexed yet.', array( 'status' => 409 ) ); }
	$known = extrachill_shop_recorded_stripe_refunds( $order );
	try {
		foreach ( extrachill_shop_charge_refund_rows( $charge, $account ) as $refund ) {
			if ( 'succeeded' !== ( $refund->status ?? '' ) ) {
				continue;
			}
			$result = extrachill_shop_record_ticket_sales( $order, $refund );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$refund_id = (string) ( $refund->id ?? '' );
			if ( in_array( $refund_id, $known, true ) ) {
				continue;
			}
			$result = extrachill_shop_record_ticket_refund( $order, $refund_id, (int) ( $refund->amount ?? 0 ), extrachill_shop_ticket_refund_label( (string) ( $refund->metadata->reason ?? 'stripe_refund' ) ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$known[] = $refund_id;
		}
	} catch ( \Exception $e ) {
		return new WP_Error( 'ticket_refund_lookup_failed', 'Could not list refunds for charge ' . ( $charge->id ?? '' ) . ': ' . $e->getMessage(), array( 'status' => 500 ) );
	}
	if ( empty( $charge->refunded ) ) {
		return true;
	}
	// Recording a refund can change the status; work on the saved order.
	$fresh = wc_get_order( $order->get_id() );
	$order = $fresh instanceof WC_Order ? $fresh : $order;
	if ( '' === (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFUND_REASON_META ) ) {
		$order->update_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_REASON_META, 'stripe_refund' );
	}
	$order->delete_meta_data( EXTRACHILL_SHOP_TICKET_REFUND_PENDING_META );
	$order->save();
	// Stripe says the whole charge is back with the buyer, whatever cents
	// WooCommerce has left after rounding.
	if ( ! $order->has_status( 'refunded' ) ) {
		$order->update_status( 'refunded', 'The whole payment was refunded (charge ' . (string) ( $charge->id ?? '' ) . ').' );
	}
	$result = extrachill_shop_execute_ticket_owner_ability( 'revoke-ticket-passes', array(
		'order_reference' => (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META ),
		'reason'          => 'stripe_refund',
	) );
	if ( is_wp_error( $result ) && 'ticket_already_redeemed' === $result->get_error_code() ) {
		error_log( 'Extra Chill ticket refund after check-in: order ' . $order->get_id() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator alert: money returned for an admitted guest.
		return true;
	}
	return is_wp_error( $result ) ? $result : true;
}

/**
 * The disputed amount for people, in the dispute's currency, e.g. "JPY 2,000".
 *
 * @param object   $dispute Stripe dispute.
 * @param WC_Order $order   Ticket order, for its currency when Stripe omits one.
 * @return string
 */
function extrachill_shop_ticket_dispute_amount( $dispute, $order ): string {
	$currency = (string) ( $dispute->currency ?? '' );
	$currency = '' !== $currency ? $currency : extrachill_shop_ticket_order_amounts( $order )['currency'];
	return ec_currency_format( (int) ( $dispute->amount ?? 0 ), $currency );
}

/**
 * A buyer disputed a ticket payment with their bank.
 *
 * Their passes stop working (unless they already checked in), the order goes
 * on hold with the dispute flag and can no longer be refunded here, and
 * Events emails the seller to respond.
 *
 * @param object $dispute Stripe dispute.
 * @param string $account Connected account.
 * @return true|WP_Error
 */
function extrachill_shop_ticket_charge_disputed( $dispute, $account ) {
	$order = extrachill_shop_find_ticket_order_by_payment_intent( (string) ( $dispute->payment_intent ?? '' ), $account );
	if ( ! $order ) {
		return new WP_Error( 'ticket_account_mismatch', 'Ticket account mismatch.' ); }
	$dispute_id = (string) ( $dispute->id ?? '' );
	// A replay, or a `created` that arrives after the dispute closed.
	if ( $order->has_status( 'refunded' ) || $dispute_id === (string) $order->get_meta( '_extrachill_dispute' ) || extrachill_shop_dispute_settled_on( $order, $dispute_id ) ) {
		return true; }
	// Revoke before marking, so a failed revoke is retried by Stripe.
	$result = extrachill_shop_execute_ticket_owner_ability( 'revoke-ticket-passes', array(
		'order_reference' => (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META ),
		'reason'          => 'dispute',
	) );
	if ( is_wp_error( $result ) ) {
		return $result; }
	$order->update_meta_data( EXTRACHILL_SHOP_DISPUTE_PRIOR_STATUS_META, (string) $order->get_status() );
	$order->update_meta_data( '_extrachill_dispute', $dispute_id );
	$order->update_status( 'on-hold', sprintf( 'The buyer disputed %1$s with their bank (Stripe dispute %2$s). The passes were cancelled; the seller responds in their payout dashboard.', extrachill_shop_ticket_dispute_amount( $dispute, $order ), $dispute_id ) );
	$order->save();
	return true;
}

/**
 * A dispute on a ticket payment closed (`charge.dispute.closed`).
 *
 * - Won (`won`, or `warning_closed` for an inquiry that never became a
 *   chargeback): Events restores the passes the dispute cancelled, keeping
 *   their codes, and emails them to the buyer again. The order goes back to
 *   its status before the hold, so the seller can refund it again.
 * - Lost: the bank returned the disputed amount to the buyer. The passes stay
 *   cancelled. The amount is recorded with Events as a refund observation
 *   and as a WooCommerce refund, both tagged with the dispute ID; the
 *   platform fee is not returned on a lost dispute, so no fee reversal is
 *   recorded. A fully returned order becomes `refunded`.
 *
 * Either way the outcome is recorded (`_extrachill_dispute_outcome`), the
 * order gets a note, and the seller is emailed. A failed Events call returns
 * an error so Stripe retries; replays are no-ops, and the restore itself is
 * idempotent, so the buyer is emailed once.
 *
 * @param object $dispute Stripe dispute.
 * @param string $account Connected account the charge is on.
 * @return true|WP_Error WP_Error asks Stripe to retry.
 */
function extrachill_shop_ticket_dispute_closed( $dispute, $account ) {
	$order      = extrachill_shop_find_ticket_order_by_payment_intent( (string) ( $dispute->payment_intent ?? '' ), $account );
	$dispute_id = (string) ( $dispute->id ?? '' );
	$status     = (string) ( $dispute->status ?? '' );
	$outcome    = in_array( $status, array( 'won', 'warning_closed' ), true ) ? 'won' : ( 'lost' === $status ? 'lost' : '' );
	if ( ! $order || '' === $outcome || '' === $dispute_id ) {
		return true; }
	if ( extrachill_shop_dispute_settled_on( $order, $dispute_id ) ) {
		return 'won' === $outcome ? extrachill_shop_resume_ticket_after_dispute( $order, $account ) : true;
	}
	if ( 'lost' === $outcome && ! $order->has_status( 'refunded' ) && '' === (string) $order->get_meta( '_extrachill_dispute' ) ) {
		// Stripe can deliver `closed` before `created`. Revoke and mark the
		// hold before recording the loss, even if passes were never issued.
		$result = extrachill_shop_ticket_charge_disputed( $dispute, $account );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$order = extrachill_shop_find_ticket_order_by_payment_intent( (string) ( $dispute->payment_intent ?? '' ), $account );
		if ( ! $order ) {
			return new WP_Error( 'ticket_order_not_found', 'Ticket payment not indexed yet.', array( 'status' => 409 ) );
		}
	}
	$minor     = (int) ( $dispute->amount ?? 0 );
	$amount    = extrachill_shop_ticket_dispute_amount( $dispute, $order );
	$reference = (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META );
	$was_open  = $dispute_id === (string) $order->get_meta( '_extrachill_dispute' ) && $order->has_status( 'on-hold' );
	$prior     = (string) $order->get_meta( EXTRACHILL_SHOP_DISPUTE_PRIOR_STATUS_META );
	$next      = '';

	$restored = 0;
	if ( 'won' === $outcome ) {
		if ( $was_open ) {
			$result = extrachill_shop_execute_ticket_owner_ability( 'restore-ticket-passes', array_filter( array(
				'order_reference' => $reference,
				'reason'          => 'dispute',
				'email'           => (string) $order->get_billing_email(),
			) ) );
			if ( is_wp_error( $result ) ) {
				return $result; }
			$restored = (int) ( $result['restored'] ?? 0 );
			if ( $restored > 0 ) {
				// Events just emailed the restored passes to the buyer.
				$order->delete_meta_data( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_PENDING_META );
				$order->delete_meta_data( EXTRACHILL_SHOP_TICKET_PASS_EMAIL_ATTEMPTS_META );
			}
			$next = in_array( $prior, array( 'pending', 'failed', 'processing', 'completed' ), true ) ? $prior : 'completed';
		}
		$note = sprintf( 'The dispute was settled in the seller\'s favor (Stripe dispute %1$s, %2$s). ', $dispute_id, $status )
			. ( $restored > 0 ? sprintf( '%d pass(es) cancelled by the dispute work again and were emailed to the buyer.', $restored ) : 'No passes needed restoring.' )
			. ( $was_open ? ' The order can be refunded again.' : '' );
	} else {
		if ( $was_open && $minor > 0 ) {
			// Recorded like a refund, keyed by the dispute ID so a retry is
			// the same observation. The application fee is not returned.
			$result = extrachill_shop_record_ticket_sales( $order, (object) array(
				'id'       => $dispute_id,
				'amount'   => $minor,
				'created'  => (int) ( $dispute->created ?? time() ),
				'metadata' => (object) array( 'application_fee_minor' => 0 ),
			) );
			if ( is_wp_error( $result ) ) {
				return $result; }
			$result = extrachill_shop_record_ticket_refund( $order, $dispute_id, $minor, 'The buyer\'s bank returned the payment after a lost dispute.' );
			if ( is_wp_error( $result ) ) {
				return $result; }
			$fresh = wc_get_order( $order->get_id() );
			$order = $fresh instanceof WC_Order ? $fresh : $order;
		}
		$note = sprintf( 'The dispute was lost (Stripe dispute %1$s): the bank returned %2$s to the buyer. The passes stay cancelled and the order can\'t be refunded.', $dispute_id, $amount );
	}

	$order->delete_meta_data( '_extrachill_dispute' );
	$order->delete_meta_data( EXTRACHILL_SHOP_DISPUTE_PRIOR_STATUS_META );
	$order->update_meta_data( EXTRACHILL_SHOP_DISPUTE_OUTCOME_META, $dispute_id . ':' . $outcome );
	if ( '' !== $next && ! $order->has_status( $next ) ) {
		$order->update_status( $next, $note );
	} else {
		$order->add_order_note( $note );
	}
	$order->save();

	$seller = extrachill_shop_get_order_seller( $order );
	if ( null !== $seller ) {
		$show = (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_EVENT_TITLE_META );
		$show = '' !== $show ? $show : 'your show';
		if ( 'won' === $outcome ) {
			$message = array(
				'subject'   => sprintf( 'Ticket dispute for %s settled in your favor', $show ),
				'body_html' => '<p>' . esc_html( sprintf( 'The bank settled a ticket dispute for %1$s in your favor. You keep the %2$s payment.', $show, $amount ) ) . '</p>'
					. '<p>' . esc_html( ( $restored > 0 ? 'The buyer\'s passes work again and we emailed them to the buyer. ' : '' ) . 'You can refund the order again until someone on it checks in.' ) . '</p>',
				'preheader' => 'You keep the payment.',
			);
		} else {
			$message = array(
				'subject'   => sprintf( 'Ticket dispute for %s lost', $show ),
				'body_html' => '<p>' . esc_html( sprintf( 'The bank settled a ticket dispute for %1$s in the buyer\'s favor and returned %2$s to them.', $show, $amount ) ) . '</p>'
					. '<p>' . esc_html( 'Their passes stay cancelled. The disputed amount and the dispute fee stay out of your balance.' ) . '</p>',
				'preheader' => 'The buyer won the ticket dispute.',
			);
		}
		extrachill_shop_notify_seller( $seller, $message );
	}
	return 'won' === $outcome ? extrachill_shop_resume_ticket_after_dispute( $order, $account ) : true;
}

/**
 * Resume a paid Checkout Session whose passes were held back by a dispute.
 *
 * @param WC_Order $order Ticket order.
 * @param string   $account Connected account.
 * @return true|WP_Error
 */
function extrachill_shop_resume_ticket_after_dispute( $order, $account ) {
	if ( ! $order->has_status( array( 'pending', 'failed' ) ) ) {
		return true;
	}
	$reference = (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META );
	try {
		$session = \Stripe\Checkout\Session::retrieve( $reference, extrachill_shop_stripe_account_options( $account ) );
	} catch ( \Exception $e ) {
		return new WP_Error( 'ticket_session_lookup_failed', 'Could not read the ticket Checkout Session.', array( 'status' => 502 ) );
	}
	return extrachill_shop_fulfil_ticket_session( $session, $account );
}

/**
 * Refund every order for a show that nobody has checked in on.
 *
 * Includes orders with a recorded payment that have not completed fulfilment.
 * An in-flight fulfilment either indexed its payment before the sweep and is
 * serialized with the refund, or sees the cancellation when it asks to issue.
 * Each refund still checks the order's seller and never overrides check-in.
 *
 * @param array $input `{ event_id }`.
 * @return array|WP_Error Counts of refunded, checked-in and failed orders.
 */
function extrachill_shop_refund_event_ticket_orders( array $input ) {
	$permission = extrachill_shop_event_ticket_refund_permission( $input );
	if ( true !== $permission ) {
		return $permission; }
	$counts = array(
		'refunded'   => 0,
		'checked_in' => 0,
		'failed'     => 0,
	);
	foreach ( extrachill_shop_get_event_ticket_orders( (int) $input['event_id'] ) as $order ) {
		$result = extrachill_shop_refund_ticket_order( array( 'order_reference' => (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META ) ), true );
		if ( ! is_wp_error( $result ) ) {
			if ( empty( $result['already_refunded'] ) ) {
				++$counts['refunded'];
			}
		} elseif ( 'ticket_already_redeemed' === $result->get_error_code() ) {
			++$counts['checked_in'];
		} else {
			++$counts['failed'];
		}
	}
	return $counts;
}

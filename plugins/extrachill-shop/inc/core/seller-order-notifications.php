<?php
/**
 * Seller Order Notifications
 *
 * Notifies artist roster members directly. Venue and promoter finance owners
 * are emailed by Events (`extrachill/notify-commerce-seller`), which owns them.
 *
 * Mail dispatch is delegated to `ec_send_email()` (extrachill-multisite),
 * which wraps the `datamachine/send-email` ability and auto-routes the send
 * through the SMTP-configured site via `mail_site_id`. This file therefore
 * does NOT call `wp_mail()` and does NOT wrap the send in `switch_to_blog()`
 * — the wrapper handles SMTP context internally.
 *
 * @package ExtraChillShop
 * @since 0.4.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/presale-fulfillment.php';

add_action( 'woocommerce_order_status_processing', 'extrachill_shop_notify_sellers_of_order', 10, 1 );

/**
 * Notify the order's seller, from the canonical order seller record.
 *
 * @param int $order_id WooCommerce order ID.
 */
function extrachill_shop_notify_sellers_of_order( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || true === $order ) {
		return;
	}
	/** @var WC_Order $order Order notifications only run for real orders. */

	$record = extrachill_shop_get_order_seller_record( $order );
	if ( null !== $record ) {
		extrachill_shop_send_seller_order_notification( $order, $record['seller'], $record );
	}
}

/**
 * Send one seller's order details to its authorized recipients.
 *
 * Resolution flow:
 *
 *   1. Artists: read the profile name and active roster through the artist
 *      contract; notify only members who may manage its finances.
 *      Venues and promoters: read the public name only; Events sends
 *      the email to their finance owners (step 3).
 *   2. Build the email body using order data on the current (shop)
 *      blog — orders live here, so no switch is needed.
 *   3. Venues and promoters go to Events' `notify-commerce-seller`
 *      service ability. Artists dispatch via `ec_send_email()`. The wrapper auto-supplies
 *      `mail_site_id = ec_mail_site_id()` which switches to the
 *      SMTP-configured site INSIDE the ability — callers must NOT
 *      wrap the send in their own `switch_to_blog()`.
 *
 * @param WC_Order $order       WooCommerce order object.
 * @param array    $seller      Typed seller reference.
 * @param array    $payout_data Order seller record (`extrachill_shop_get_order_seller_record()`).
 */
function extrachill_shop_send_seller_order_notification( $order, $seller, $payout_data ) {
	$seller_name = extrachill_shop_get_seller_display_name( $seller );
	if ( null === $seller_name ) {
		return;
	}

	$order_number = $order->get_order_number();
	extrachill_shop_notify_seller(
		$seller,
		array(
			'subject'   => sprintf( 'New Order #%s - %s', $order_number, $seller_name ),
			// Step 2: build email body using order data (current shop-blog context is fine).
			'body_html' => extrachill_shop_build_order_notification_body( $order, $seller_name, $payout_data ),
			'preheader' => sprintf( 'New order #%s for %s — view details in Shop Manager.', $order_number, $seller_name ),
			'cta_url'   => extrachill_shop_get_shop_manager_url( $seller ),
			'cta_label' => 'View Order in Shop Manager',
		)
	);
}

/**
 * Public display name for a seller, or null when it cannot be resolved.
 *
 * @param array $seller Typed seller reference.
 * @return string|null
 */
function extrachill_shop_get_seller_display_name( $seller ) {
	if ( 'artist' === $seller['type'] ) {
		return extrachill_shop_get_artist_notification_data( $seller['id'] )['name'];
	}
	// Events owns venue and promoter people; only the public name is read here.
	$canonical = extrachill_shop_get_canonical_seller( $seller );
	return is_wp_error( $canonical ) ? null : $canonical['name'];
}

/**
 * Email a seller's people: an artist's roster, or a venue's or promoter's
 * finance owners through Events.
 *
 * @param array $seller  Typed seller reference.
 * @param array $message `subject`, `body_html`, optional `preheader`, `cta_url`, `cta_label`.
 */
function extrachill_shop_notify_seller( $seller, array $message ) {
	if ( 'artist' !== $seller['type'] ) {
		// Events emails the seller's finance owners (#1293): their recipients
		// and repositories only load on the Events site.
		$result = extrachill_shop_execute_ticket_owner_ability(
			'notify-commerce-seller',
			array(
				'seller' => array(
					'type' => $seller['type'],
					'id'   => (int) $seller['id'],
				),
			) + $message
		);
		if ( is_wp_error( $result ) ) {
			error_log( 'Extra Chill seller notification failed (' . $message['subject'] . '): ' . $result->get_error_code() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator visibility for a missed seller email.
		}
		return;
	}

	$data = extrachill_shop_get_artist_notification_data( $seller['id'] );
	// Step 3: dispatch. `ec_send_email()` injects `mail_site_id` itself —
	// do NOT wrap this call in `switch_to_blog()`.
	foreach ( $data['recipients'] as $email ) {
		ec_send_email(
			array(
				'to'       => $email,
				'subject'  => $message['subject'],
				'template' => 'extrachill/branded',
				'context'  => array(
					'subject_html'   => esc_html( $message['subject'] ),
					'preheader'      => (string) ( $message['preheader'] ?? '' ),
					'recipient_name' => $data['name'],
					'body_html'      => $message['body_html'],
					'cta_url'        => (string) ( $message['cta_url'] ?? '' ),
					'cta_label'      => (string) ( $message['cta_label'] ?? '' ),
				),
			)
		);
	}
}

/**
 * Look up the data needed for an artist seller notification.
 *
 * The artist contract reads the roster and profile; finance authorization
 * remains with extrachill-users. Bandmates without finance access do not get
 * sales mail (extrachill#2672).
 *
 * An artist seller that resolves to no recipients is logged so a missed
 * seller email is visible to operators.
 *
 * @param int $artist_id Artist profile ID.
 * @return array{recipients: string[], name: string}
 */
function extrachill_shop_get_artist_notification_data( $artist_id ) {
	$result = array(
		'recipients' => array(),
		'name'       => 'Artist',
	);

	$artist_blog_id = (int) ec_get_blog_id( 'artist' );
	if ( ! $artist_blog_id ) {
		return $result;
	}

	$result['recipients'] = extrachill_shop_get_artist_finance_recipients( $artist_id );
	$profile              = ec_artist_binding_read_profile( (int) $artist_id, $artist_blog_id );
	if ( ! empty( $profile ) && '' !== $profile['title'] ) {
		$result['name'] = $profile['title'];
	}

	if ( empty( $result['recipients'] ) ) {
		error_log( 'Extra Chill seller notification has no recipients (artist ' . (int) $artist_id . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator visibility for a missed seller email.
	}

	return $result;
}

/**
 * Emails of an artist's active members who may manage its money.
 *
 * @param int $artist_id Artist profile ID.
 * @return string[] Unique recipient emails.
 */
function extrachill_shop_get_artist_finance_recipients( $artist_id ) {
	$artist_id = (int) $artist_id;
	if ( $artist_id < 1 || ! function_exists( 'ec_can_manage_artist_finances' ) ) {
		return array();
	}

	$emails = array();
	foreach ( ec_get_linked_members( $artist_id ) as $user ) {
		if ( ! empty( $user->user_email ) && ec_can_manage_artist_finances( (int) $user->ID, $artist_id ) ) {
			$emails[] = $user->user_email;
		}
	}

	return array_values( array_unique( $emails ) );
}

/**
 * Build HTML body for the order notification email.
 *
 * Returns the inner body HTML only — the surrounding `<html><body>` chrome,
 * header, footer, greeting, and CTA button are supplied by the
 * `extrachill/branded` template. This function emits the order-specific
 * content (items table + ship-to block + payout line) that goes into
 * `context.body_html`.
 *
 * @param WC_Order $order       WooCommerce order object.
 * @param string   $seller_name Seller display name.
 * @param array    $payout_data Seller payout data.
 * @return string HTML body fragment.
 */
function extrachill_shop_build_order_notification_body( $order, $seller_name, $payout_data ) {
	$order_number  = $order->get_order_number();
	$customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
	$seller_payout = number_format( floatval( $payout_data['seller_payout'] ?? 0 ), 2 );

	$shipping = $order->get_address( 'shipping' );
	$billing  = $order->get_address( 'billing' );
	$address  = ! empty( $shipping['address_1'] ) ? $shipping : $billing;

	$items_html = '';
	if ( ! empty( $payout_data['items'] ) && is_array( $payout_data['items'] ) ) {
		foreach ( $payout_data['items'] as $item_data ) {
			$product_id = $item_data['product_id'] ?? 0;
			$product    = wc_get_product( $product_id );
			$name       = $product ? esc_html( $product->get_name() ) : 'Unknown Product';
			$qty        = intval( $item_data['quantity'] ?? 1 );
			$total      = number_format( floatval( $item_data['line_total'] ?? 0 ), 2 );

			$items_html .= sprintf(
				'<tr><td style="padding: 8px; border-bottom: 1px solid #eee;">%s</td><td style="padding: 8px; border-bottom: 1px solid #eee; text-align: center;">%d</td><td style="padding: 8px; border-bottom: 1px solid #eee; text-align: right;">$%s</td></tr>',
				$name,
				$qty,
				$total
			);
		}
	}

	$address_lines = array_filter(
		array(
			$address['address_1'] ?? '',
			$address['address_2'] ?? '',
			trim( ( $address['city'] ?? '' ) . ', ' . ( $address['state'] ?? '' ) . ' ' . ( $address['postcode'] ?? '' ) ),
			$address['country'] ?? '',
		)
	);
	$address_html  = implode( '<br>', array_map( 'esc_html', $address_lines ) );

	$html = sprintf(
		'<p>You have a new order for <strong>%s</strong> (Order <strong>#%s</strong>).</p>',
		esc_html( $seller_name ),
		esc_html( $order_number )
	);

	$html .= '<h3 style="margin-top: 30px; margin-bottom: 10px;">Items</h3>';
	$html .= '<table style="width: 100%; border-collapse: collapse;">';
	$html .= '<thead><tr style="background: #f5f5f5;"><th style="padding: 8px; text-align: left;">Product</th><th style="padding: 8px; text-align: center;">Qty</th><th style="padding: 8px; text-align: right;">Total</th></tr></thead>';
	$html .= '<tbody>' . $items_html . '</tbody>';
	$html .= '</table>';
	foreach ( extrachill_shop_presale_size_breakdown( $order ) as $presale ) {
		$html .= '<p>' . esc_html( extrachill_shop_presale_breakdown_text( $presale ) ) . '</p>';
	}

	$html .= sprintf(
		'<p style="margin-top: 15px; font-size: 16px;"><strong>Your Payout:</strong> $%s</p>',
		$seller_payout
	);

	$shipping_held = (float) ( $payout_data['shipping_held'] ?? 0 );
	if ( $shipping_held > 0 ) {
		$html .= sprintf(
			'<p style="margin-top: 5px;">The buyer paid $%s shipping. Extra Chill keeps it to pay for the label when you buy one from Shop Manager. If you ship the order yourself, it is paid out to you when you mark the order shipped.</p>',
			number_format( $shipping_held, 2 )
		);
	}

	// An in-person sale ships nothing: name the buyer to hand it to.
	if ( function_exists( 'extrachill_shop_order_is_in_person' ) && extrachill_shop_order_is_in_person( $order ) ) {
		$contact = array_filter( array( $customer_name, (string) $order->get_billing_email(), (string) $order->get_billing_phone() ) );
		$html   .= '<h3 style="margin-top: 30px; margin-bottom: 10px;">Sold In Person</h3>';
		$html   .= '<p style="margin: 0;">Paid in person: hand the item over to the buyer. Nothing to ship and no label needed.</p>';
		$html   .= sprintf( '<p style="margin: 10px 0 0;"><strong>Buyer:</strong> %s</p>', implode( ' &middot; ', array_map( 'esc_html', $contact ) ) );
		return $html;
	}

	$html .= '<h3 style="margin-top: 30px; margin-bottom: 10px;">Ship To</h3>';
	$html .= sprintf(
		'<p style="margin: 0;"><strong>%s</strong><br>%s</p>',
		esc_html( $customer_name ),
		$address_html
	);

	return $html;
}

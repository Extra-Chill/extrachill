<?php
/**
 * Claim guest orders only after proving ownership of their billing inbox.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

add_action( 'template_redirect', 'extrachill_shop_handle_ticket_link' );
add_filter( 'woocommerce_order_query_args', 'extrachill_shop_exclude_tickets_from_woo_guest_link' );

/**
 * Prevent WooCommerce's email-only customer backfill from claiming tickets.
 *
 * @param array $args Order query arguments.
 */
function extrachill_shop_exclude_tickets_from_woo_guest_link( array $args ): array {
	$customer = $args['customer'][0] ?? null;
	if ( 'ids' === ( $args['return'] ?? '' ) && is_array( $customer ) && 0 === ( $customer[0] ?? null ) && is_string( $customer[1] ?? null ) ) {
		return extrachill_shop_exclude_ticket_orders( $args );
	}
	return $args;
}

/** URL of the signed-in buyer's Tickets tab. */
function extrachill_shop_account_tickets_url(): string {
	return wc_get_account_endpoint_url( EXTRACHILL_SHOP_TICKETS_ENDPOINT );
}

/**
 * The HMAC binds the proof to this site, purpose, user and exact normalized email.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Normalized account address.
 * @param string $proof   Nonce and expiry.
 */
function extrachill_shop_ticket_link_mac( int $user_id, string $email, string $proof ): string {
	return hash_hmac( 'sha256', 'ticket-link:' . get_current_blog_id() . ':' . $user_id . ':' . $email . ':' . $proof, wp_salt( 'auth' ) );
}

/**
 * Issue an opaque, 30-minute, one-use proof. Only its marker is stored.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Normalized account address.
 */
function extrachill_shop_create_ticket_link( int $user_id, string $email ): string {
	$nonce = bin2hex( random_bytes( 24 ) );
	$ttl   = 30 * MINUTE_IN_SECONDS;
	$proof = $nonce . '.' . ( time() + $ttl );
	return set_transient( 'ec_ticket_link_' . $nonce, 1, $ttl ) ? $proof . '.' . extrachill_shop_ticket_link_mac( $user_id, $email, $proof ) : '';
}

/**
 * Verify without burning the token on a wrong account or a changed email.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Normalized account address.
 * @param string $token   Emailed proof.
 */
function extrachill_shop_consume_ticket_link( int $user_id, string $email, string $token ): bool {
	if ( $user_id < 1 || '' === $email || ! preg_match( '/\A([a-f0-9]{48})\.([0-9]{1,12})\.([a-f0-9]{64})\z/', $token, $parts ) ) {
		return false;
	}
	return (int) $parts[2] > time()
		&& hash_equals( extrachill_shop_ticket_link_mac( $user_id, $email, $parts[1] . '.' . $parts[2] ), $parts[3] )
		&& delete_transient( 'ec_ticket_link_' . $parts[1] );
}

/**
 * Store the owner only after proof. Re-read each order under the ticket lock.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Normalized, proven account address.
 */
function extrachill_shop_link_guest_ticket_orders( int $user_id, string $email ): void {
	foreach ( extrachill_shop_recovery_orders( $email, true ) as $match ) {
		$order_id = (int) $match->get_id();
		extrachill_shop_with_ticket_order_lock(
			$order_id,
			static function () use ( $user_id, $email, $order_id ) {
				$order = wc_get_order( $order_id );
				if ( $order instanceof WC_Order && extrachill_shop_order_is_ticket( $order ) && 0 === (int) $order->get_customer_id()
					&& extrachill_shop_ticket_recovery_email( (string) $order->get_billing_email() ) === $email ) {
					$order->set_customer_id( $user_id );
					$order->save();
				}
			}
		);
	}
}

/**
 * Confirm ownership before modifying any orders.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Normalized account address.
 * @param string $token   Emailed proof.
 */
function extrachill_shop_confirm_ticket_link( int $user_id, string $email, string $token ): bool {
	if ( ! extrachill_shop_consume_ticket_link( $user_id, $email, $token ) ) {
		return false;
	}
	extrachill_shop_link_guest_ticket_orders( $user_id, $email );
	return true;
}

/**
 * Send the proof to the account email, never an address from the form.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Normalized account address.
 */
function extrachill_shop_email_ticket_link( int $user_id, string $email ): void {
	if ( ! extrachill_shop_ticket_recovery_admit( 'link', $email, extrachill_shop_ticket_recovery_ip() )
		|| ! extrachill_shop_recovery_orders( $email, true ) || ! function_exists( 'ec_send_email_queued' ) ) {
		return;
	}
	$token = extrachill_shop_create_ticket_link( $user_id, $email );
	if ( '' === $token ) {
		return;
	}
	ec_send_email_queued(
		array(
			'to'        => $email,
			'from_name' => 'Extra Chill Shop',
			'subject'   => __( 'Add your tickets to My Account', 'extrachill-shop' ),
			'template'  => 'extrachill/branded',
			'context'   => array(
				'body_html' => '<p>' . esc_html__( 'Open this link while signed in to add the tickets you bought as a guest. The link expires in 30 minutes. If you didn’t ask for this, you can ignore this email.', 'extrachill-shop' ) . '</p>',
				'cta_url'   => add_query_arg( 'ticket-link', $token, extrachill_shop_account_tickets_url() ),
				'cta_label' => __( 'Add my tickets', 'extrachill-shop' ),
			),
		)
	);
}

/** Handle Tickets-tab actions before output, and keep proof URLs out of referrers. */
function extrachill_shop_handle_ticket_link(): void {
	if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_account_page() || ! is_wc_endpoint_url( EXTRACHILL_SHOP_TICKETS_ENDPOINT ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GET only shows the confirmation form, without changing orders.
	$proof = isset( $_GET['ticket-link'] ) && is_string( $_GET['ticket-link'] ) ? sanitize_text_field( wp_unslash( $_GET['ticket-link'] ) ) : '';
	if ( '' !== $proof ) {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( add_query_arg( 'ticket-link', $proof, extrachill_shop_account_tickets_url() ) ) );
			exit;
		}
		return;
	}
	$user = wp_get_current_user();
	if ( ! $user->ID ) {
		return;
	}
	$email = extrachill_shop_ticket_recovery_email( $user->user_email );
	if ( '' === $email ) {
		return;
	}
	if ( isset( $_POST['ec_ticket_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked before reading the action.
		check_admin_referer( 'extrachill_shop_link_tickets' );
		$action = is_string( $_POST['ec_ticket_action'] ) ? sanitize_key( wp_unslash( $_POST['ec_ticket_action'] ) ) : '';
		$token  = isset( $_POST['ticket-link'] ) && is_string( $_POST['ticket-link'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket-link'] ) ) : '';
		if ( 'confirm' === $action ) {
			if ( ! extrachill_shop_confirm_ticket_link( (int) $user->ID, $email, $token ) ) {
				wc_add_notice( __( 'This link can’t be used. Sign in to the account that requested it, or ask for a new link.', 'extrachill-shop' ), 'error' );
			}
		} elseif ( 'request' === $action ) {
			if ( extrachill_shop_can_link_verified_tickets( (int) $user->ID, $email ) ) {
				extrachill_shop_link_guest_ticket_orders( (int) $user->ID, $email );
			} else {
				extrachill_shop_email_ticket_link( (int) $user->ID, $email );
				wc_add_notice( __( 'If there are guest tickets to add, we’ll email you a link.', 'extrachill-shop' ), 'notice' );
			}
		}
		wp_safe_redirect( extrachill_shop_account_tickets_url(), 303 );
		exit;
	}
}

/**
 * Only an attestation of this exact account address may skip the email step.
 *
 * @param int    $user_id Account ID.
 * @param string $email   Normalized account address.
 */
function extrachill_shop_can_link_verified_tickets( int $user_id, string $email ): bool {
	return function_exists( 'ec_users_has_verified_oauth_email' ) && ec_users_has_verified_oauth_email( $user_id, $email );
}

/** Show the recovery prompt or confirmation form on My Account > Tickets. */
function extrachill_shop_render_ticket_link_form(): void {
	$user  = wp_get_current_user();
	$email = extrachill_shop_ticket_recovery_email( $user->user_email );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only used to populate a form; POST checks the nonce and proof.
	$token = isset( $_GET['ticket-link'] ) && is_string( $_GET['ticket-link'] ) ? sanitize_text_field( wp_unslash( $_GET['ticket-link'] ) ) : '';
	if ( ! $user->ID || ( '' === $token && ! extrachill_shop_recovery_orders( $email, true ) ) ) {
		return;
	}
	?>
	<form class="card" method="post" action="<?php echo esc_url( extrachill_shop_account_tickets_url() ); ?>">
		<?php wp_nonce_field( 'extrachill_shop_link_tickets', '_wpnonce', false ); ?>
		<?php if ( '' !== $token ) : ?>
			<input type="hidden" name="ticket-link" value="<?php echo esc_attr( $token ); ?>">
			<p><?php esc_html_e( 'Add the tickets you bought as a guest to this account.', 'extrachill-shop' ); ?></p>
			<button class="button-primary" name="ec_ticket_action" value="confirm"><?php esc_html_e( 'Add my tickets', 'extrachill-shop' ); ?></button>
		<?php elseif ( extrachill_shop_can_link_verified_tickets( (int) $user->ID, $email ) ) : ?>
			<p><?php esc_html_e( 'Bought tickets before you had an account? Add them here.', 'extrachill-shop' ); ?></p>
			<button class="button-primary" name="ec_ticket_action" value="request"><?php esc_html_e( 'Add my tickets', 'extrachill-shop' ); ?></button>
		<?php else : ?>
			<p>
				<?php
				printf(
					/* translators: %s: The email address on the account. */
					esc_html__( 'Bought tickets before you had an account? We’ll email a link to %s to add them here.', 'extrachill-shop' ),
					esc_html( $email )
				);
				?>
			</p>
			<button class="button-secondary" name="ec_ticket_action" value="request"><?php esc_html_e( 'Email me a link', 'extrachill-shop' ); ?></button>
		<?php endif; ?>
	</form>
	<?php
}

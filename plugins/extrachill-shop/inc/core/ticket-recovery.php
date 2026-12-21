<?php
/**
 * Inbox-first recovery of paid ticket passes.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

add_action( 'template_redirect', 'extrachill_shop_ticket_recovery_page' );
add_action( 'extrachill_shop_email_recovered_tickets', 'extrachill_shop_email_recovered_tickets' );

/** Shop page for the recovery form (no provisioned page needed). */
function extrachill_shop_ticket_recovery_url(): string {
	return add_query_arg( 'recover-tickets', '1', home_url( '/' ) );
}

/**
 * Normalize case without rewriting the supplied address.
 *
 * @param string $email Supplied address.
 */
function extrachill_shop_ticket_recovery_email( string $email ): string {
	$email = strtolower( trim( $email ) );
	return is_email( $email ) ? $email : '';
}

/**
 * Find only matching paid ticket orders; recheck Woo's results before use.
 *
 * @param string $email      Normalized billing address.
 * @param bool   $guest_only Whether to exclude owned orders.
 * @return WC_Order[]
 */
function extrachill_shop_recovery_orders( string $email, bool $guest_only ): array {
	if ( '' === $email || ! function_exists( 'wc_get_orders' ) ) {
		return array();
	}
	$args   = array(
		'customer' => $guest_only ? array( array( 0, $email ) ) : $email,
		'status'   => EXTRACHILL_SHOP_BUYER_TICKET_STATUSES,
		'limit'    => -1,
	);
	$orders = wc_get_orders( extrachill_shop_ticket_order_query( $args ) );
	if ( ! is_array( $orders ) ) {
		return array();
	}
	return array_filter(
		$orders,
		static fn( $order ) => extrachill_shop_order_is_ticket( $order )
			&& ( ! $guest_only || 0 === (int) $order->get_customer_id() )
			&& extrachill_shop_ticket_recovery_email( (string) $order->get_billing_email() ) === $email
	);
}

/**
 * Two independent budgets, shared by guests and signed-in buyers. Fail closed.
 *
 * @param string $purpose Resend or link.
 * @param string $email   Normalized address.
 * @param string $ip      Request IP.
 */
function extrachill_shop_ticket_recovery_admit( string $purpose, string $email, string $ip ): bool {
	if ( ! function_exists( 'extrachill_rate_limit_admit' ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	$packed_ip = inet_pton( $ip );
	if ( false === $packed_ip ) {
		return false;
	}
	$ip_key    = 'ticket_' . $purpose . ':ip:' . hash_hmac( 'sha256', $packed_ip, wp_salt( 'auth' ) );
	$email_key = 'ticket_' . $purpose . ':email:' . hash_hmac( 'sha256', $email, wp_salt( 'auth' ) );
	return true === extrachill_rate_limit_admit( $ip_key, 10, HOUR_IN_SECONDS )
		&& true === extrachill_rate_limit_admit( $email_key, 3, HOUR_IN_SECONDS );
}

/** The transport peer, not a client-supplied forwarding header. */
function extrachill_shop_ticket_recovery_ip(): string {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * Always return the same message, and defer lookup/mail until after the response.
 *
 * @param string $email     Supplied address.
 * @param string $ip        Request IP.
 * @param bool   $signed_in Whether a signed-in session authorized the request.
 * @param string $captcha   Turnstile response.
 */
function extrachill_shop_request_ticket_resend( string $email, string $ip, bool $signed_in, string $captcha ): string {
	$email = extrachill_shop_ticket_recovery_email( $email );
	if ( '' !== $email && ( $signed_in || ( function_exists( 'ec_verify_turnstile_response' ) && ec_verify_turnstile_response( $captcha ) ) )
		&& extrachill_shop_ticket_recovery_admit( 'resend', $email, $ip )
		&& function_exists( 'as_enqueue_async_action' ) ) {
		as_enqueue_async_action( 'extrachill_shop_email_recovered_tickets', array( $email ), 'extrachill-shop' );
	}
	return __( 'If there are active tickets for that email address, we’ll send them to your inbox.', 'extrachill-shop' );
}

/**
 * Worker: give Events only references belonging to the destination inbox.
 *
 * @param string $email Normalized destination address.
 */
function extrachill_shop_email_recovered_tickets( string $email ): void {
	$refs = array();
	foreach ( extrachill_shop_recovery_orders( $email, false ) as $order ) {
		$reference = (string) $order->get_meta( EXTRACHILL_SHOP_TICKET_REFERENCE_META );
		if ( '' !== $reference ) {
			$refs[] = $reference;
		}
	}
	if ( $refs ) {
		$result = extrachill_shop_execute_ticket_owner_ability(
			'email-recovered-ticket-passes',
			array(
				'email'            => $email,
				'order_references' => array_values( array_unique( $refs ) ),
			)
		);
		if ( is_wp_error( $result ) ) {
			do_action( 'datamachine_log', 'error', 'Ticket recovery service request failed', array( 'error_code' => $result->get_error_code() ) );
		}
	}
}

/** Recovery form served with the normal Shop theme chrome. */
function extrachill_shop_ticket_recovery_page(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only route selector.
	if ( ! is_front_page() || ! isset( $_GET['recover-tickets'] ) ) {
		return;
	}
	nocache_headers();
	$signed_in = is_user_logged_in();
	$message   = '';
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Exact comparison against a fixed method.
		// Anonymous submissions are protected by Turnstile; authenticated ones need a session nonce.
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! $signed_in || wp_verify_nonce( $nonce, 'extrachill_shop_resend_tickets' ) ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Anonymous Turnstile form. Email is validated without rewriting it; the network verifier sanitizes its token.
			$email   = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? wp_unslash( $_POST['email'] ) : '';
			$captcha = isset( $_POST['cf-turnstile-response'] ) && is_string( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$message = extrachill_shop_request_ticket_resend( $email, extrachill_shop_ticket_recovery_ip(), $signed_in, $captcha );
		}
	}
	if ( ! $signed_in ) {
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				if ( function_exists( 'ec_enqueue_turnstile_script' ) ) {
					ec_enqueue_turnstile_script();
				}
			}
		);
	}
	get_header();
	?>
	<main class="card">
		<h1><?php esc_html_e( 'Email me my tickets', 'extrachill-shop' ); ?></h1>
		<p><?php esc_html_e( 'Enter the email address you used to buy your tickets.', 'extrachill-shop' ); ?></p>
		<?php if ( '' !== $message ) : ?>
			<p class="notice notice-info" role="status"><?php echo esc_html( $message ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( extrachill_shop_ticket_recovery_url() ); ?>">
			<label for="ec-ticket-recovery-email"><?php esc_html_e( 'Email address', 'extrachill-shop' ); ?></label>
			<input id="ec-ticket-recovery-email" type="email" name="email" autocomplete="email" maxlength="254" required>
			<?php if ( $signed_in ) : ?>
				<?php wp_nonce_field( 'extrachill_shop_resend_tickets', '_wpnonce', false ); ?>
			<?php elseif ( function_exists( 'ec_render_turnstile_widget' ) ) : ?>
				<?php echo wp_kses_post( ec_render_turnstile_widget() ); ?>
			<?php endif; ?>
			<button type="submit" class="button-primary"><?php esc_html_e( 'Email me my tickets', 'extrachill-shop' ); ?></button>
		</form>
	</main>
	<?php
	get_footer();
	exit;
}

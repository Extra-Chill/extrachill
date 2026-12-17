<?php
/** Fixture routing, evidence collection and simulated provider completion. */
defined( 'ABSPATH' ) || exit;

function ticket_web_sales( array $f, bool $complete ): array {
	$sessions = get_option( 'ticket_night_sessions', array() );
	foreach ( $sessions as $session ) {
		if ( (int) $session['metadata']['event_id'] !== $f['event'] ) {
			continue;
		}
		$id = $session['id'];
		$order = wc_get_order( (int) $session['metadata']['order_id'] );
		$result = array( 'session' => $id, 'status' => $session['status'], 'return' => str_replace( '{CHECKOUT_SESSION_ID}', $id, $session['success_url'] ) );
		if ( $complete && 'open' === $session['status'] && $order ) {
			$session['status'] = 'complete';
			$session['payment_status'] = 'paid';
			$sessions[ $id ] = $session;
			update_option( 'ticket_night_sessions', $sessions, false );
			$body = wp_json_encode( array( 'id' => 'evt_ticket_web_' . $id, 'object' => 'event', 'type' => 'checkout.session.completed', 'account' => TICKET_NIGHT_ACCOUNT, 'data' => array( 'object' => $session ) ) );
			$t = time();
			$response = wp_remote_post( 'https://127.0.0.1/wp-json/extrachill/v1/shop/stripe-webhook', array( 'headers' => array(
				'Host' => 'shop.extrachill.com', 'Content-Type' => 'application/json', 'Stripe-Signature' => 't=' . $t . ',v1=' . hash_hmac( 'sha256', "$t.$body", TICKET_NIGHT_SECRET ),
			), 'body' => $body ) );
			$result['webhook'] = is_wp_error( $response ) ? array( 'error' => $response->get_error_code() ) : array( 'status' => wp_remote_retrieve_response_code( $response ), 'code' => json_decode( wp_remote_retrieve_body( $response ), true )['code'] ?? '' );
			$order = wc_get_order( $order->get_id() );
		}
		if ( $order ) {
			$result['order'] = array( 'status' => $order->get_status(), 'customer' => $order->get_customer_id(), 'total' => $order->get_total(), 'currency' => $order->get_currency(), 'refunds' => count( $order->get_refunds() ) );
			foreach ( get_option( 'ticket_night_stripe_calls', array() ) as $call ) {
				if ( 'POST /v1/checkout/sessions' === $call['call'] && (int) ( $call['params']['metadata']['order_id'] ?? 0 ) === $order->get_id() ) {
					$result['lines'] = $call['params']['line_items'];
				}
			}
		}
		return $result;
	}
	return array( 'missing' => 'No checkout session for the fixture event.' );
}

// Rebuild each fixture site's rules once, in a real request. Hook wp_loaded
// at priority 1: a flush at init is deferred to wp_loaded 10, and the fixture
// handler below exits before it would run, leaving routes marked built but stale.
add_action( 'wp_loaded', static function () {
	$f = get_site_option( 'ticket_web_fixture' );
	if ( ! $f || ! in_array( get_current_blog_id(), array( $f['events'], $f['shop'], $f['artist'], $f['link'] ), true ) || get_option( 'ticket_web_routes' ) ) {
		return;
	}
	if ( ! get_option( 'permalink_structure' ) ) {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
	}
	flush_rewrite_rules( false );
	update_option( 'ticket_web_routes', true );
}, 1 );

add_action( 'wp_loaded', static function () {
	$f = get_site_option( 'ticket_web_fixture' );
	$action = sanitize_key( $_GET['ticket_web'] ?? '' );
	if ( ! $f || ! $action ) {
		return;
	}
	if ( 'observe' === $action && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		$data = json_decode( file_get_contents( 'php://input' ), true );
		$log = get_site_option( 'ticket_web_browser', array() );
		$log[ sanitize_key( $data['label'] ?? '' ) ] = $data['value'] ?? null;
		update_site_option( 'ticket_web_browser', $log );
		wp_send_json( true );
	}
	if ( get_current_blog_id() === $f['shop'] && (int) get_current_user_id() === $f['seller'] && 'POST' === $_SERVER['REQUEST_METHOD'] && in_array( $action, array( 'complete', 'sales' ), true ) ) {
		wp_send_json( ticket_web_sales( $f, 'complete' === $action ) );
	}
	if ( 'return' === $action && get_current_blog_id() === $f['shop'] && (int) get_current_user_id() === $f['buyer'] ) {
		$sale = ticket_web_sales( $f, false );
		if ( (int) ( $sale['order']['customer'] ?? 0 ) === $f['buyer'] && 'complete' === $sale['status'] && 'events.extrachill.com' === wp_parse_url( $sale['return'], PHP_URL_HOST ) ) {
			wp_redirect( $sale['return'] ); // The fenced Stripe fake's Events return URL.
			exit;
		}
	}
	if ( 'state' === $action && get_current_blog_id() === $f['events'] ) {
		$event = $f['event'];
		$settings = \ExtraChillEvents\Abilities\TicketAbilities::settings( $event );
		global $wpdb;
		$passes = $wpdb->get_results( $wpdb->prepare( 'SELECT code, status, user_id, order_reference FROM %i WHERE event_id = %d', $wpdb->prefix . 'ec_event_rsvp_passes', $event ), ARRAY_A );
		$mail = get_site_option( 'ticket_night_mail', array() );
		wp_send_json( array(
			'price' => $settings['ticket_types'][0]['price_minor'] ?? null,
			'quantity' => $settings['ticket_quantity'], 'enabled' => $settings['tickets_enabled'],
			'cancelled' => (bool) get_post_meta( $event, \ExtraChillEvents\Abilities\TicketAbilities::CANCELLED_META, true ),
			'going' => ec_users_is_event_marked( $f['buyer'], $event, $f['events'] ),
			'passes' => $passes,
			'mailed' => (bool) array_filter( $mail, static fn( $m ) => in_array( 'ticket-web-buyer@example.invalid', (array) $m['to'], true ) && ! empty( $passes[0]['code'] ) && str_contains( $m['message'], $passes[0]['code'] ) ),
		) );
	}
	if ( in_array( $action, array( 'manifest', 'go' ), true ) ) {
		$blog = get_current_blog_id();
		if ( $blog === $f['artist'] ) {
			$out = array( 'artist' => get_permalink( $f['profile'] ) );
		}
		if ( $blog === $f['link'] ) {
			$out = array( 'link' => $f['link_url'] );
		}
		if ( $blog === $f['events'] ) {
			$event = $f['event'];
			$out = array( 'id' => $event, 'event' => get_permalink( $event ), 'venue' => get_term_link( $f['venue'], 'venue' ), 'city' => get_term_link( $f['city'], 'location' ), 'partnerKey' => $f['partner_key'] );
			if ( (int) get_current_user_id() === $f['seller'] ) {
				$out['setup'] = extrachill_events_ticket_setup_url( $event );
				$out['manage'] = ec_events_get_venue_settings_url( $f['venue'], 'tickets' );
			}
		}
		if ( 'manifest' === $action && isset( $out ) ) {
			wp_send_json( $out );
		}
		$url = $out[ sanitize_key( $_GET['surface'] ?? '' ) ] ?? null;
		if ( 'go' === $action && is_string( $url ) && wp_parse_url( $url, PHP_URL_HOST ) === get_site( $blog )->domain ) {
			wp_safe_redirect( $url );
			exit;
		}
	}
	wp_send_json_error( null, 404 );
}, 0 );

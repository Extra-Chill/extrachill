<?php
/** Local provider/mailer UI and read-only observation points for the journey. */
defined( 'ABSPATH' ) || exit;

const FAN_TICKETS_EMAIL = 'mira-fan-tickets@example.invalid';

add_filter( 'extrachill_bypass_turnstile_verification', static function ( $bypass ) {
	$uri = $_SERVER['REQUEST_URI'] ?? '';
	return $bypass || ( get_site_option( 'fan_tickets_fixture' ) && ( str_contains( $uri, '/auth/register' ) || str_contains( $uri, 'recover-tickets=1' ) ) );
} );

// The CLI seed switches sites without re-running their init hooks. Rebuild
// each fixture site's rules once in a real request. Hook wp_loaded at priority
// 1: a flush at init is deferred to wp_loaded 10, and the fixture handlers
// below exit before it would run, leaving the routes marked rebuilt but stale.
add_action( 'wp_loaded', static function () {
	$fixture = get_site_option( 'fan_tickets_fixture' );
	if ( ! $fixture || ! in_array( get_current_blog_id(), array( $fixture['events'], $fixture['shop'], $fixture['auth'] ), true ) || get_option( 'fan_tickets_routes' ) ) {
		return;
	}
	if ( ! get_option( 'permalink_structure' ) ) {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
	}
	flush_rewrite_rules( false );
	if ( get_current_blog_id() === $fixture['events'] ) {
		update_site_option( 'fan_tickets_canonical', array(
			'shows' => array_map( 'get_permalink', $fixture['shows'] ),
			'venue' => get_term_link( $fixture['venue'], 'venue' ),
			'artist' => get_term_link( $fixture['artist'], 'artist' ),
		) );
	}
	update_option( 'fan_tickets_routes', true );
}, 1 );

function fan_tickets_mail() {
	return array_values( array_filter( get_site_option( 'ticket_night_mail', array() ), static fn( $mail ) => in_array( FAN_TICKETS_EMAIL, (array) $mail['to'], true ) ) );
}

/**
 * The rig has no dependable async cron. Run this site's pending ticket
 * recovery and mail work inside action_scheduler_run_queue, as the real
 * queue runner would (Data Machine authorizes system mail only there).
 */
function fan_tickets_drain( array $hooks ): array {
	$processed = array();
	if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler_QueueRunner' ) ) {
		return $processed;
	}
	$runner = ActionScheduler_QueueRunner::instance();
	$core = array( $runner, 'run' );
	$priority = has_action( 'action_scheduler_run_queue', $core );
	if ( false !== $priority ) {
		remove_action( 'action_scheduler_run_queue', $core, $priority );
	}
	$drain = static function () use ( $runner, $hooks, &$processed ) {
		foreach ( $hooks as $hook ) {
			foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => 'pending', 'per_page' => 20 ), 'ids' ) as $id ) {
				$runner->process_action( $id, 'Fan buys tickets' );
				$processed[] = array( 'site' => get_current_blog_id(), 'hook' => $hook, 'id' => (int) $id );
			}
		}
	};
	add_action( 'action_scheduler_run_queue', $drain );
	try {
		do_action( 'action_scheduler_run_queue', 'Fan buys tickets' );
	} finally {
		remove_action( 'action_scheduler_run_queue', $drain );
		if ( false !== $priority ) {
			add_action( 'action_scheduler_run_queue', $core, $priority );
		}
	}
	update_site_option( 'fan_tickets_drains', array_merge( get_site_option( 'fan_tickets_drains', array() ), $processed ) );
	return $processed;
}

function fan_tickets_sessions( int $event ): array {
	return array_filter( get_option( 'ticket_night_sessions', array() ), static fn( $s ) => $event === (int) $s['metadata']['event_id'] );
}

function fan_tickets_snapshot( array $fixture, int $event ): array {
	$sessions = fan_tickets_sessions( $event );
	$orders = array();
	$query = extrachill_shop_ticket_order_query( array( 'limit' => -1, 'status' => array_keys( wc_get_order_statuses() ) ), array(
		array( 'key' => EXTRACHILL_SHOP_TICKET_EVENT_META, 'value' => (string) $event ),
	) );
	foreach ( wc_get_orders( $query ) as $order ) {
		$orders[ $order->get_id() ] = array(
			'status' => $order->get_status(), 'customer' => $order->get_customer_id(), 'email' => $order->get_billing_email(),
			'total' => $order->get_total(), 'hold' => (int) $order->get_meta( EXTRACHILL_SHOP_TICKET_HOLD_UNTIL_META ),
		);
	}
	$calls = array_values( array_filter( get_option( 'ticket_night_stripe_calls', array() ), static fn( $c ) => 'POST /v1/checkout/sessions' === $c['call'] && $event === (int) ( $c['params']['metadata']['event_id'] ?? 0 ) ) );
	switch_to_blog( $fixture['events'] );
	global $wpdb;
	$passes = $wpdb->get_results( $wpdb->prepare( 'SELECT code, guest_name, status, order_reference FROM %i WHERE event_id = %d ORDER BY id', $wpdb->prefix . 'ec_event_rsvp_passes', $event ), ARRAY_A );
	restore_current_blog();
	$recipients = array();
	foreach ( get_site_option( 'ticket_night_mail', array() ) as $mail ) {
		$recipients = array_merge( $recipients, array_map( 'strtolower', (array) $mail['to'] ) );
	}
	return array( 'sessions' => $sessions, 'calls' => $calls, 'orders' => $orders, 'passes' => $passes, 'held' => extrachill_shop_held_ticket_quantity( $event ), 'mail' => fan_tickets_mail(), 'recipients' => array_values( array_unique( $recipients ) ), 'user' => get_current_user_id() );
}

function fan_tickets_provider_event( array $session, string $stage ): array {
	if ( 'open' !== $session['status'] ) {
		return array( 'status' => 409 );
	}
	$expired = 'expire' === $stage;
	$session['status'] = $expired ? 'expired' : 'complete';
	$session['payment_status'] = $expired ? 'unpaid' : 'paid';
	$sessions = get_option( 'ticket_night_sessions', array() );
	$sessions[ $session['id'] ] = $session;
	update_option( 'ticket_night_sessions', $sessions, false );
	// Only Stripe's clock is advanced. The real webhook must release the order hold.
	$t = time();
	$payload = wp_json_encode( array(
		'id' => 'evt_' . $session['id'] . '_' . $stage, 'object' => 'event',
		'type' => $expired ? 'checkout.session.expired' : 'checkout.session.completed',
		'account' => TICKET_NIGHT_ACCOUNT, 'data' => array( 'object' => $session ),
	) );
	$response = wp_remote_post( 'https://127.0.0.1/wp-json/extrachill/v1/shop/stripe-webhook', array( 'headers' => array(
		'Host' => 'shop.extrachill.com', 'Content-Type' => 'application/json',
		'Stripe-Signature' => 't=' . $t . ',v1=' . hash_hmac( 'sha256', "$t.$payload", TICKET_NIGHT_SECRET ),
	), 'body' => $payload ) );
	return array( 'status' => (int) wp_remote_retrieve_response_code( $response ), 'code' => is_wp_error( $response ) ? $response->get_error_code() : ( json_decode( wp_remote_retrieve_body( $response ), true )['code'] ?? '' ) );
}

add_action( 'wp_loaded', static function () {
	$fixture = get_site_option( 'fan_tickets_fixture' );
	$action = sanitize_key( $_GET['fan_tickets'] ?? '' );
	if ( ! $fixture || ! $action ) {
		return;
	}
	$show = sanitize_key( $_GET['show'] ?? 'main' );
	$event = $fixture['shows'][ $show ] ?? 0;
	if ( 'observe' === $action && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		$data = json_decode( file_get_contents( 'php://input' ), true );
		$log = get_site_option( 'fan_tickets_browser', array() );
		$log[ sanitize_key( $data['label'] ?? '' ) ] = $data['value'] ?? null;
		update_site_option( 'fan_tickets_browser', $log );
		wp_send_json( true );
	}
	if ( 'drain' === $action && get_current_blog_id() === $fixture['shop'] ) {
		// Guest recovery asks Events to mail the passes; the account link mail is Shop's own.
		$processed = fan_tickets_drain( array( 'extrachill_shop_email_recovered_tickets', 'datamachine_send_email_worker' ) );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><title>Mail queue</title><main><p>Processed ' . count( $processed ) . ' queued actions.</p></main>';
		exit;
	}
	if ( 'mail' === $action && get_current_blog_id() === $fixture['events'] ) {
		fan_tickets_drain( array( 'datamachine_send_email_worker' ) );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Test inbox</title><main><h1>Test inbox</h1>';
		foreach ( fan_tickets_mail() as $mail ) {
			echo '<article><h2>' . esc_html( $mail['subject'] ) . '</h2>' . wp_kses_post( make_clickable( $mail['message'] ) ) . '</article>';
		}
		echo '</main>';
		exit;
	}
	if ( get_current_blog_id() !== $fixture['shop'] || ! $event || ! in_array( $action, array( 'snapshot', 'stripe' ), true ) ) {
		return;
	}
	if ( 'snapshot' === $action ) {
		// The cancel-return page can be observed without making the fan leave it.
		header( 'Access-Control-Allow-Origin: http://events.extrachill.com' );
		nocache_headers();
		wp_send_json( fan_tickets_snapshot( $fixture, $event ) );
	}
	$session = array_values( fan_tickets_sessions( $event ) );
	$session = end( $session );
	$header = '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Test checkout</title><main>';
	if ( ! $session || 'open' !== $session['status'] || ( $_GET['session'] ?? '' ) !== $session['id'] ) {
		echo $header . '<p>No matching checkout.</p></main>';
		exit;
	}
	$before = count( get_site_option( 'ticket_night_loopback_errors', array() ) );
	$stage = sanitize_key( $_POST['provider_event'] ?? '' );
	if ( in_array( $stage, array( 'pay', 'expire' ), true ) ) {
		check_admin_referer( 'fan-tickets-' . $session['id'] );
		$result = fan_tickets_provider_event( $session, $stage );
		$result['upstream'] = array_slice( get_site_option( 'ticket_night_loopback_errors', array() ), $before );
		update_site_option( "fan_tickets_provider_$show", $result );
		if ( 'pay' === $stage && $result['status'] >= 200 && $result['status'] < 300 ) {
			wp_redirect( str_replace( '{CHECKOUT_SESSION_ID}', $session['id'], $session['success_url'] ) );
			exit;
		}
		$session = fan_tickets_sessions( $event )[ $session['id'] ];
	}
	header( 'Content-Type: text/html; charset=utf-8' );
	echo $header;
	if ( 'expired' === $session['status'] ) {
		echo '<p>This checkout has expired.</p><a href="' . esc_url( $session['cancel_url'] ) . '">Back to the show</a></main>';
		exit;
	}
	echo '<h1>Test checkout</h1>';
	echo '<a href="' . esc_url( $session['cancel_url'] ) . '">Back to the show</a>';
	echo '<form method="post">';
	wp_nonce_field( 'fan-tickets-' . $session['id'] );
	echo '<button name="provider_event" value="pay">Pay in test checkout</button>';
	echo '<button name="provider_event" value="expire">Simulate Stripe expiry</button></form></main>';
	exit;
}, 0 );

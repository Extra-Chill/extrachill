<?php
/** Browser evidence sink, fixture links and simulated Stripe deliveries. */
defined( 'ABSPATH' ) || exit;

function ticket_night_session( string $key ): ?array {
	$fixture = get_site_option( 'ticket_night_fixture' );
	switch_to_blog( $fixture['shop'] );
	$sessions = get_option( 'ticket_night_sessions', array() );
	restore_current_blog();
	foreach ( $sessions as $session ) {
		if ( (int) $session['metadata']['event_id'] === ( $fixture['shows'][ $key ] ?? 0 ) ) {
			return $session;
		}
	}
	return null;
}

function ticket_night_deliver( string $key, string $stage ): array {
	$session = ticket_night_session( $key );
	if ( ! $session ) {
		return array( 'skip' => 'No Stripe session was created.' );
	}
	if ( 'complete' === $stage && 'expired' === $session['status'] ) {
		return array( 'skip' => 'Stripe already expired this session.' );
	}
	$id = $session['id'];
	$session['status'] = 'complete';
	$session['payment_status'] = 'paid';
	$amount = (int) round( 100 * (float) wc_get_order( (int) $session['metadata']['order_id'] )->get_total() );
	$payment = array( 'payment_intent' => $session['payment_intent'], 'metadata' => $session['metadata'], 'amount' => $amount, 'created' => time() );
	if ( 'complete' === $stage ) {
		$sessions = get_option( 'ticket_night_sessions', array() );
		$sessions[ $id ] = $session;
		update_option( 'ticket_night_sessions', $sessions, false );
		$type = 'checkout.session.completed';
		$object = $session;
	} elseif ( 'refund' === $stage ) {
		$type = 'charge.refunded';
		$object = array( 'object' => 'charge', 'id' => 'ch_' . $id, 'refunded' => true, 'amount_refunded' => $amount,
			'refunds' => array( 'object' => 'list', 'has_more' => false, 'data' => array( array( 'object' => 'refund', 'id' => 're_dashboard_' . $id, 'status' => 'succeeded', 'amount' => $amount, 'created' => time() ) ) ),
		) + $payment;
	} else {
		$type = 'dispute' === $stage ? 'charge.dispute.created' : 'charge.dispute.closed';
		$object = array( 'object' => 'dispute', 'id' => 'dp_' . $id, 'status' => 'dispute' === $stage ? 'needs_response' : $stage ) + $payment;
	}
	if ( 'complete' !== $stage ) {
		// Stripe's charge reflects the refund or dispute before its webhook arrives.
		$charges = get_option( 'ticket_night_charges', array() );
		if ( 'refund' === $stage ) {
			$charges[ $id ]['refunded'] = true;
		} else {
			$charges[ $id ]['dispute'] = 'dispute' === $stage ? 'needs_response' : $stage;
		}
		update_option( 'ticket_night_charges', $charges, false );
	}
	$payload = wp_json_encode( array( 'id' => 'evt_' . $id . '_' . $stage, 'object' => 'event', 'type' => $type, 'account' => TICKET_NIGHT_ACCOUNT, 'data' => array( 'object' => $object ) ) );
	$t = time();
	$response = wp_remote_post( 'https://127.0.0.1/wp-json/extrachill/v1/shop/stripe-webhook', array( 'headers' => array(
		'Host' => 'shop.extrachill.com', 'Content-Type' => 'application/json', 'Stripe-Signature' => 't=' . $t . ',v1=' . hash_hmac( 'sha256', "$t.$payload", TICKET_NIGHT_SECRET ),
	), 'body' => $payload ) );
	return is_wp_error( $response ) ? array( 'status' => 0, 'code' => $response->get_error_code() ) : array( 'status' => wp_remote_retrieve_response_code( $response ), 'code' => json_decode( wp_remote_retrieve_body( $response ), true )['code'] ?? '' );
}

function ticket_night_passes( string $key ): array {
	$session = ticket_night_session( $key );
	if ( ! $session ) {
		return array();
	}
	$events = get_site_option( 'ticket_night_fixture' )['events'];
	switch_to_blog( $events );
	global $wpdb;
	$table = $wpdb->prefix . 'ec_event_rsvp_passes';
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_reference = %s ORDER BY id', $table, $session['id'] ), ARRAY_A );
	restore_current_blog();
	return (array) $rows;
}

// Activation in the rig runs from a different blog. Rebuild only routing, on
// the correct site, before the first browser request for this fixture.
add_action( 'init', static function () {
	$fixture = get_site_option( 'ticket_night_fixture' );
	if ( ! $fixture || ! in_array( get_current_blog_id(), array( $fixture['events'], $fixture['shop'] ), true ) || get_option( 'ticket_night_routes' ) ) {
		return;
	}
	if ( ! get_option( 'permalink_structure' ) ) {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
	}
	flush_rewrite_rules( false );
	update_option( 'ticket_night_routes', true );
}, 200 );

add_action( 'wp_loaded', static function () {
	$action = sanitize_key( $_GET['ticket_night'] ?? '' );
	$fixture = get_site_option( 'ticket_night_fixture' );
	if ( ! $action || ! $fixture ) {
		return;
	}
	$key = sanitize_key( $_GET['show'] ?? 'main' );
	$event = $fixture['shows'][ $key ] ?? 0;
	if ( 'observe' === $action && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		$data = json_decode( file_get_contents( 'php://input' ), true );
		$log = get_site_option( 'ticket_night_browser', array() );
		$log[ sanitize_key( $data['label'] ?? '' ) ] = $data['value'] ?? null;
		update_site_option( 'ticket_night_browser', $log );
		wp_send_json( true );
	}
	if ( 'probe' === $action ) {
		// Harness diagnostics: why setup 404s or checkout reports seller_payments_unavailable.
		$owner = (int) $fixture['owner'];
		$main  = (int) $fixture['shows']['main'];
		$out   = array( 'blog' => get_current_blog_id(), 'user' => get_current_user_id() );
		switch_to_blog( $fixture['events'] );
		$rules = (array) get_option( 'rewrite_rules' );
		$out['events'] = array(
			'can_manage'     => function_exists( 'extrachill_events_user_can_manage_event' ) ? extrachill_events_user_can_manage_event( $owner, $main ) : 'missing',
			'edit_post'      => user_can( $owner, 'edit_post', $main ),
			'can_reach'      => function_exists( 'extrachill_events_user_can_reach_guest_list_page' ) ? extrachill_events_user_can_reach_guest_list_page( $main, $owner ) : 'missing',
			'setup_url'      => function_exists( 'extrachill_events_ticket_setup_url' ) ? extrachill_events_ticket_setup_url( $main ) : 'missing',
			'guest_rules'    => count( array_filter( array_keys( $rules ), static fn( $r ) => str_contains( $r, 'guest-list' ) ) ),
			'rule_count'     => count( $rules ),
			'permalink'      => get_option( 'permalink_structure' ),
			'is_events_site' => function_exists( 'ec_is_events_site' ) ? ec_is_events_site() : 'missing',
			'roles'          => get_userdata( $owner ) ? get_userdata( $owner )->roles : null,
			'post_author'    => (int) get_post_field( 'post_author', $main ),
		);
		$page = get_page_by_path( 'venue-settings' );
		$venue_url = function_exists( 'ec_events_get_venue_settings_url' ) ? ec_events_get_venue_settings_url( (int) $fixture['venue'], 'tickets' ) : 'missing';
		$out['venue_settings'] = array(
			'url'         => $venue_url,
			'page'        => $page ? array( $page->ID, $page->post_status, $page->post_content ) : null,
			'resolves_to' => url_to_postid( strtok( $venue_url, '#' ) ),
			'events_blog' => function_exists( 'ec_get_blog_id' ) ? ec_get_blog_id( 'events' ) : 'missing',
			'block'       => WP_Block_Type_Registry::get_instance()->is_registered( 'extrachill/venue-settings' ),
			'rule'        => ( static function () {
				foreach ( (array) get_option( 'rewrite_rules' ) as $match => $query ) {
					if ( preg_match( "#^$match#", 'venue-settings' ) ) {
						return array( $match, $query );
					}
				}
				return null;
			} )(),
		);
		if ( get_current_blog_id() === (int) $fixture['events'] && class_exists( '\\ExtraChillEvents\\Abilities\\TicketAbilities' ) ) {
			$errors_before = count( get_site_option( 'ticket_night_loopback_errors', array() ) );
			$ready = \ExtraChillEvents\Abilities\TicketAbilities::seller_can_receive_payments( array( 'type' => 'venue', 'id' => (int) $fixture['venue'] ) );
			$out['seller_ready'] = is_wp_error( $ready ) ? $ready->get_error_code() : $ready;
			$out['seller_ready_upstream'] = array_slice( get_site_option( 'ticket_night_loopback_errors', array() ), $errors_before );
			$raw = ec_cross_site_rest_request( 'shop', 'GET', '/wp-abilities/v1/abilities/extrachill/shop-stripe-status/run', array( 'user_id' => get_current_user_id(), 'query' => array( 'input' => array( 'seller' => array( 'type' => 'venue', 'id' => (int) $fixture['venue'] ) ) ) ) );
			$out['seller_status_raw'] = is_wp_error( $raw ) ? array( $raw->get_error_code(), $raw->get_error_message(), $raw->get_error_data() ) : $raw;
		}
		restore_current_blog();
		switch_to_blog( $fixture['shop'] );
		$seller = array( 'type' => 'venue', 'id' => (int) $fixture['venue'] );
		$out['shop'] = array(
			'credential'  => function_exists( 'ec_commerce_credential' ) ? '' !== ec_commerce_credential( 'stripe', 'secret_key' ) : 'missing',
			'dm_base'     => class_exists( '\\DataMachine\\Core\\OAuth\\BaseAuthProvider' ),
			'autoload'    => defined( 'EXTRACHILL_SHOP_PLUGIN_DIR' ) ? file_exists( EXTRACHILL_SHOP_PLUGIN_DIR . 'vendor/autoload.php' ) : 'missing',
			'init'        => function_exists( 'extrachill_shop_stripe_init' ) ? extrachill_shop_stripe_init() : 'missing',
			'record'      => function_exists( 'extrachill_shop_get_seller_stripe_account_record' ) ? extrachill_shop_get_seller_stripe_account_record( $seller ) : 'missing',
			'can_receive' => function_exists( 'extrachill_shop_seller_can_receive_payments' ) ? extrachill_shop_seller_can_receive_payments( $seller ) : 'missing',
			'canonical'   => function_exists( 'extrachill_shop_get_canonical_seller' ) ? extrachill_shop_get_canonical_seller( $seller ) : 'missing',
		);
		restore_current_blog();
		$log = get_site_option( 'ticket_night_browser', array() );
		$log[ 'probe_' . get_current_blog_id() ] = $out;
		update_site_option( 'ticket_night_browser', $log );
		wp_send_json( $out );
	}
	if ( 'data' === $action ) {
		wp_send_json( array( 'event' => $event, 'venue' => $fixture['venue'], 'session' => ticket_night_session( $key )['id'] ?? '', 'nonce' => wp_create_nonce( 'wp_rest' ), 'user' => get_current_user_id() ) );
	}
	if ( in_array( $action, array( 'deliver', 'snapshot' ), true ) && 'POST' === $_SERVER['REQUEST_METHOD'] && get_current_blog_id() === $fixture['shop'] && (int) get_current_user_id() === $fixture['owner'] ) {
		$stage = sanitize_key( $_GET['stage'] ?? '' );
		if ( 'deliver' === $action && ! in_array( $stage, array( 'complete', 'refund', 'dispute', 'won', 'lost' ), true ) ) {
			wp_send_json( array(), 400 );
		}
		$before = count( get_site_option( 'ticket_night_loopback_errors', array() ) );
		$result = 'deliver' === $action ? ticket_night_deliver( $key, $stage ) : array();
		$result['upstream'] = array_slice( get_site_option( 'ticket_night_loopback_errors', array() ), $before );
		$session = ticket_night_session( $key );
		$order = $session ? wc_get_order( (int) $session['metadata']['order_id'] ) : null;
		$passes = ticket_night_passes( $key );
		$result += array( 'order' => $order ? $order->get_status() : null, 'refunds' => $order ? count( $order->get_refunds() ) : 0, 'passes' => array_column( $passes, 'status', 'code' ) );
		if ( $order ) {
			$calls = get_option( 'ticket_night_stripe_calls', array() );
			$result['stripe'] = array_values( array_filter( $calls, static fn( $call ) => (int) ( $call['params']['metadata']['order_id'] ?? 0 ) === $order->get_id() ) );
			$lines = array_values( $order->get_items() );
			$fees = array_values( $order->get_fees() );
			$result['wc'] = array(
				'customer' => $order->get_customer_id(), 'total' => (float) $order->get_total(),
				'hold_until' => (int) $order->get_meta( '_extrachill_ticket_hold_until' ),
				'held' => extrachill_shop_held_ticket_quantity( $event ),
				'quantity' => isset( $lines[0] ) ? $lines[0]->get_quantity() : null,
				'line' => isset( $lines[0] ) ? (float) $lines[0]->get_total() : null,
				'fee' => isset( $fees[0] ) ? (float) $fees[0]->get_total() : null,
				'amounts' => extrachill_shop_ticket_order_amounts( $order ),
			);
			$result['session'] = array( 'id' => $session['id'], 'expires_at' => $session['expires_at'], 'status' => $session['status'] );
		}
		if ( 'main' === $key && $session ) {
			global $wpdb;
			$table = $wpdb->get_blog_prefix( $fixture['events'] ) . 'ec_booking_sales_reports';
			$result['ledger'] = $wpdb->get_results( $wpdb->prepare( 'SELECT tickets_sold, gross_minor, fees_minor FROM %i WHERE external_report_id = %s', $table, $session['id'] ), ARRAY_A );
			$result['mail'] = count( array_filter( get_site_option( 'ticket_night_mail', array() ), static fn( $mail ) => str_contains( implode( ',', (array) $mail['to'] ), 'phone-ticket-night@example.invalid' ) && str_contains( $mail['message'], $passes[0]['code'] ?? 'no-issued-pass' ) ) );
		}
		wp_send_json( $result );
	}
	if ( in_array( $action, array( 'deliver', 'snapshot' ), true ) ) {
		wp_send_json( array( 'status' => 403, 'code' => 'ticket_night_fixture_forbidden' ), 403 );
	}
	if ( get_current_blog_id() !== $fixture['events'] || ! $event ) {
		return;
	}
	$url = get_permalink( $event );
	if ( 'setup' === $action ) {
		$url = extrachill_events_ticket_setup_url( $event );
	} elseif ( 'door' === $action ) {
		$url = extrachill_events_guest_list_url( $event );
	} elseif ( 'return' === $action ) {
		$session = ticket_night_session( $key );
		$url = $session ? str_replace( '{CHECKOUT_SESSION_ID}', $session['id'], $session['success_url'] ) : $url;
	} elseif ( 'pass' === $action ) {
		$pass = ticket_night_passes( $key )[0] ?? null;
		$url = $pass ? extrachill_events_guest_list_pass_link( $event, $pass['code'], $pass['guest_name'] ) : $url;
	} elseif ( 'venue' === $action ) {
		$url = ec_events_get_venue_settings_url( $fixture['venue'], 'tickets' );
	}
	wp_safe_redirect( $url );
	exit;
}, 0 );

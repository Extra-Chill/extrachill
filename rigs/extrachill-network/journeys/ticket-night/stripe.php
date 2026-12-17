<?php
/** Stripe HTTP fake and mailbox, active only after this journey's seed. */
defined( 'ABSPATH' ) || exit;

// More than one journey may mount this same fixture in a shared rig boot,
// sometimes under a different MU filename.
if ( defined( 'TICKET_NIGHT_SECRET' ) ) {
	return;
}

define( 'TICKET_NIGHT_ACCOUNT', 'acct_ticket_night' );
define( 'VENUE_SELLING_ACCOUNT', 'acct_venue_starts_selling' );
define( 'TICKET_NIGHT_SECRET', 'whsec_ticket_night_fixture' );

add_action( 'plugins_loaded', static function () {
	if ( ! get_site_option( 'ticket_night_fixture' ) && ! get_site_option( 'venue_selling_fixture' ) && ! get_site_option( 'artist_show_fixture' ) && ! get_site_option( 'ticket_web_fixture' ) && ! get_site_option( 'fan_tickets_fixture' ) ) {
		return;
	}
	add_filter( 'extrachill_bypass_turnstile_verification', static fn( $bypass ) => $bypass || str_contains( $_SERVER['REQUEST_URI'] ?? '', '/events/tickets/checkout' ) );
	add_filter( 'extrachill_api_ticket_checkout_rate_limit', '__return_zero' );
	add_filter( 'pre_wp_mail', static function ( $pre, $mail ) {
		$log = get_site_option( 'ticket_night_mail', array() );
		$log[] = array_intersect_key( $mail, array_flip( array( 'to', 'subject', 'message' ) ) );
		update_site_option( 'ticket_night_mail', $log );
		return true;
	}, 5, 2 );

	if ( ! defined( 'EXTRACHILL_SHOP_PLUGIN_DIR' ) ) {
		// Drain only the real mail worker after ticket issuance. The rig has no
		// dependable async cron; the worker still renders and calls wp_mail().
		add_filter( 'rest_post_dispatch', static function ( $response, $server, $request ) {
			if ( '/wp-abilities/v1/abilities/extrachill/issue-ticket-passes/run' === $request->get_route() && $response->get_status() < 300 && function_exists( 'as_get_scheduled_actions' ) && class_exists( 'ActionScheduler_QueueRunner' ) ) {
				// Run inside action_scheduler_run_queue like the real queue runner:
				// Data Machine authorizes system mail only in that context. The stock
				// runner is unhooked so nothing but the mail worker runs here.
				$runner = array( ActionScheduler_QueueRunner::instance(), 'run' );
				$priority = has_action( 'action_scheduler_run_queue', $runner );
				if ( false !== $priority ) {
					remove_action( 'action_scheduler_run_queue', $runner, $priority );
				}
				$drain = static function () {
					$actions = as_get_scheduled_actions( array( 'hook' => 'datamachine_send_email_worker', 'group' => 'data-machine-email', 'status' => 'pending', 'per_page' => 20 ), 'ids' );
					foreach ( $actions as $id ) {
						ActionScheduler_QueueRunner::instance()->process_action( $id, 'Ticket Night' );
					}
				};
				add_action( 'action_scheduler_run_queue', $drain );
				do_action( 'action_scheduler_run_queue', 'Ticket Night' );
				remove_action( 'action_scheduler_run_queue', $drain );
				if ( false !== $priority ) {
					add_action( 'action_scheduler_run_queue', $runner, $priority );
				}
			}
			return $response;
		}, 10, 3 );
		return;
	}
	$vendor = EXTRACHILL_SHOP_PLUGIN_DIR . 'vendor/autoload.php';
	if ( ! is_readable( $vendor ) ) {
		throw new RuntimeException( 'Ticket Night requires Shop’s bundled Stripe SDK.' );
	}
	require_once $vendor;
	\Stripe\ApiRequestor::setHttpClient( new class implements \Stripe\HttpClient\ClientInterface {
		public function request( $method, $url, $headers, $params, $hasFile ) {
			$path = parse_url( $url, PHP_URL_PATH );
			$key = strtoupper( $method ) . ' ' . $path;
			$log = get_option( 'ticket_night_stripe_calls', array() );
			$log[] = array( 'call' => $key, 'params' => $params );
			update_option( 'ticket_night_stripe_calls', $log, false );
			$sessions = get_option( 'ticket_night_sessions', array() );
			$status = 200;
			if ( 'api.stripe.com' !== parse_url( $url, PHP_URL_HOST ) ) {
				$status = 400;
			} elseif ( null !== ( $fixture_result = apply_filters( 'ticket_night_stripe_fixture_response', null, $key, $params ) ) ) {
				$result = $fixture_result;
			} elseif ( 'GET /v1/accounts/' . TICKET_NIGHT_ACCOUNT === $key ) {
				$result = array( 'object' => 'account', 'id' => TICKET_NIGHT_ACCOUNT, 'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true, 'controller' => array( 'fees' => array( 'payer' => 'account' ) ) );
			} elseif ( get_site_option( 'venue_selling_fixture' ) && 'POST /v1/accounts' === $key && 'venue:' . get_site_option( 'venue_selling_fixture' )['venue'] === ( $params['metadata']['seller_reference'] ?? '' ) ) {
				$result = array( 'object' => 'account', 'id' => VENUE_SELLING_ACCOUNT, 'charges_enabled' => false, 'payouts_enabled' => false, 'details_submitted' => false, 'controller' => array( 'fees' => array( 'payer' => 'application_express' ) ) );
				update_option( 'venue_selling_stripe_account', $result, false );
			} elseif ( 'GET /v1/accounts/' . VENUE_SELLING_ACCOUNT === $key ) {
				$result = get_option( 'venue_selling_stripe_account' ) ?: null;
			} elseif ( 'POST /v1/account_links' === $key && VENUE_SELLING_ACCOUNT === ( $params['account'] ?? '' ) && get_option( 'venue_selling_stripe_account' ) ) {
				update_option( 'venue_selling_account_link', $params, false );
				$result = array( 'object' => 'account_link', 'url' => home_url( '/?venue_selling=onboarding', 'https' ), 'created' => time(), 'expires_at' => time() + 300 );
			} elseif ( 'POST /v1/checkout/sessions' === $key ) {
				$id = 'cs_ticket_night_' . ( count( $sessions ) + 1 );
				$result = array( 'id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/' . $id, 'created' => time(), 'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => 'pi_' . $id );
				$result += array_intersect_key( $params, array_flip( array( 'metadata', 'customer_email', 'expires_at', 'success_url', 'cancel_url', 'line_items' ) ) );
				if ( get_site_option( 'venue_selling_fixture' ) && 'venue' === ( $params['metadata']['seller_type'] ?? '' ) && (int) get_site_option( 'venue_selling_fixture' )['venue'] === (int) ( $params['metadata']['seller_id'] ?? 0 ) ) {
					// Keep HTTPS through the rig's REST URL downgrade. Browser route-host
					// forwards this navigation to the sandbox, not to a public TLS server.
					$result['url'] = 'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) . ':443/?venue_selling=checkout&session=' . $id;
				}
				$sessions[ $id ] = $result;
				update_option( 'ticket_night_sessions', $sessions, false );
			} elseif ( 'GET' === strtoupper( $method ) && str_starts_with( $path, '/v1/checkout/sessions/' ) && isset( $sessions[ basename( $path ) ] ) ) {
				$result = $sessions[ basename( $path ) ];
			} elseif ( 'POST' === strtoupper( $method ) && preg_match( '#^/v1/checkout/sessions/(cs_ticket_night_\d+)/expire$#D', $path, $match ) && 'open' === ( $sessions[ $match[1] ]['status'] ?? '' ) ) {
				$sessions[ $match[1] ]['status'] = 'expired';
				$result = $sessions[ $match[1] ];
				update_option( 'ticket_night_sessions', $sessions, false );
			} elseif ( 'GET' === strtoupper( $method ) && preg_match( '#^/v1/payment_intents/pi_(cs_ticket_night_\d+)$#D', $path, $match ) && isset( $sessions[ $match[1] ] ) ) {
				// The charge carries the refund/dispute state the browser bridge delivered.
				$charge = get_option( 'ticket_night_charges', array() )[ $match[1] ] ?? array();
				$result = array(
					'id' => 'pi_' . $match[1], 'object' => 'payment_intent', 'status' => 'succeeded', 'metadata' => $sessions[ $match[1] ]['metadata'] ?? array(),
					'latest_charge' => array( 'id' => 'ch_' . $match[1], 'object' => 'charge', 'refunded' => ! empty( $charge['refunded'] ), 'disputed' => isset( $charge['dispute'] ), 'payment_intent' => 'pi_' . $match[1] ),
				);
			} elseif ( 'GET /v1/disputes' === $key ) {
				parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
				$charge_id = (string) ( $params['charge'] ?? $query['charge'] ?? '' );
				$session_id = substr( $charge_id, 3 );
				$dispute = get_option( 'ticket_night_charges', array() )[ $session_id ]['dispute'] ?? null;
				$result = array( 'object' => 'list', 'url' => '/v1/disputes', 'has_more' => false, 'data' => null === $dispute ? array() : array( array( 'id' => 'dp_' . $session_id, 'object' => 'dispute', 'charge' => $charge_id, 'status' => $dispute ) ) );
			} elseif ( 'POST /v1/refunds' === $key && ( $order = wc_get_order( (int) ( $params['metadata']['order_id'] ?? 0 ) ) ) ) {
				$result = array( 'id' => 're_ticket_night_' . $order->get_id(), 'object' => 'refund', 'status' => 'succeeded', 'amount' => (int) round( 100 * (float) $order->get_total() ), 'created' => time(), 'metadata' => $params['metadata'] );
			}
			return array( wp_json_encode( $result ?? array( 'error' => array( 'message' => 'Unmatched ticket-night Stripe request: ' . $key ) ) ), isset( $result ) ? $status : 400, array() );
		}
	} );
}, -100 );

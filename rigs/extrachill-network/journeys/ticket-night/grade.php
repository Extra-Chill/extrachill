<?php
/** Compare browser observations with Stripe, WooCommerce, and Events state. */
$fixture = get_site_option( 'ticket_night_fixture', array() );
$seen = get_site_option( 'ticket_night_browser', array() );
$known_findings = array(
	'jpy-minor-units' => 2573,
);
$results = $regressions = $unpin = array();
$check = static function ( $id, $task, ?bool $ok, $evidence = null, bool $matches_pin = true ) use ( &$results, &$regressions, &$unpin, $known_findings ) {
	$issue = $known_findings[ $id ] ?? null;
	$outcome = null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' );
	$pin = $issue && ( 'finding' !== $outcome || $matches_pin ) ? "https://github.com/Extra-Chill/extrachill/issues/$issue" : null;
	if ( 'finding' === $outcome && ! $pin ) {
		$regressions[] = $id;
	}
	if ( 'pass' === $outcome && $pin ) {
		$unpin[] = "$id ($pin)";
	}
	$detail = 'skip' === $outcome ? ( is_string( $evidence ) ? $evidence : 'Missing observation or prerequisite.' ) : ( 'finding' === $outcome ? $task : '' );
	$results[] = array( 'id' => $id, 'task' => $task, 'outcome' => $outcome, 'pinned_issue' => $pin, 'detail' => $detail, 'evidence' => $evidence );
};
$is2xx = static fn( $r ) => ( $r['status'] ?? 0 ) >= 200 && ( $r['status'] ?? 0 ) < 300;
$has_session = static fn( $r ) => str_starts_with( $r['body']['checkout_url'] ?? '', 'https://checkout.stripe.com/c/pay/cs_ticket_night_' );
$skip = static fn( $r ) => ! is_array( $r ) || isset( $r['skip'] );
$all_status = static fn( $r, $status, $count = 1 ) => count( $r['passes'] ?? array() ) === $count && array_values( array_unique( $r['passes'] ) ) === array( $status );
$no_live = static fn( $r ) => ! array_intersect( $r['passes'] ?? array(), array( 'active', 'redeemed' ) );
$method_error = static fn( $r ) => 405 === ( $r['status'] ?? 0 ) && 'rest_ability_invalid_method' === ( $r['code'] ?? '' );

if ( $fixture ) {
	switch_to_blog( $fixture['events'] );
	$offer = get_post_meta( $fixture['shows']['main'], '_extrachill_ticket_offer', true );
	$types = array_column( $offer['ticket_types'] ?? array(), null, 'name' );
	$code = $offer['ticket_codes'][0] ?? array();
	global $wpdb;
	$remove = $wpdb->get_row( $wpdb->prepare( 'SELECT status, revoke_reason FROM %i WHERE order_reference = %s', $wpdb->prefix . 'ec_event_rsvp_passes', $fixture['remove_reference'] ), ARRAY_A );
	$cancel = get_post_meta( $fixture['shows']['cancel'], '_extrachill_ticket_offer', true );
	$redeemed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %d AND status = %s', $wpdb->prefix . 'ec_event_rsvp_passes', $fixture['shows']['main'], 'redeemed' ) );
	restore_current_blog();
}
$setup_form = $seen['setup-form'] ?? null;
$check( 'seller-setup', 'Finance owner saves five tickets, GA, hidden VIP and NIGHT25 (25% off, two uses).', null === $setup_form ? null : ( $setup_form && ! empty( $offer['tickets_enabled'] ) && 5 === ( $offer['ticket_quantity'] ?? 0 ) && 2 === count( $types ) && 2000 === ( $types['GA']['price_minor'] ?? 0 ) && ! empty( $types['VIP']['hidden'] ) && 'NIGHT25' === ( $code['code'] ?? '' ) && 25 === ( $code['percent_off'] ?? 0 ) && 2 === ( $code['max_uses'] ?? 0 ) ), array( 'form' => $setup_form, 'offer' => $offer ?? null ) );
$phone = $seen['phone-offer'] ?? null;
$check( 'phone-offer', 'Phone shows $20 GA and five remaining, not the hidden VIP.', null === $phone ? null : ( $phone['form'] && $phone['width'] <= 430 && str_contains( $phone['text'], '20.00' ) && str_contains( $phone['text'], '5 remaining' ) && ! str_contains( $phone['text'], 'VIP' ) ), $phone );
$checkout = $seen['phone-checkout'] ?? null;
$check( 'stripe-redirect', 'Real checkout form receives a fenced Stripe Checkout destination.', empty( $phone['form'] ) ? null : $is2xx( $checkout ) && $has_session( $checkout ), $checkout );
$pending = $seen['pending'] ?? array();
$wc = $pending['wc'] ?? array();
$stripe = $pending['stripe'][0]['params'] ?? array();
$amounts = $wc['amounts'] ?? array();
$check( 'pending-economics', 'Four $20 tickets match the account-payer worked example and reserve four tickets.', ! $wc ? null : (
	'pending' === $pending['order'] && 0 === (int) $wc['customer'] && 4 === (int) $wc['quantity'] && 80.0 === (float) $wc['line'] && 6.82 === (float) $wc['fee'] && 86.82 === (float) $wc['total']
	&& 4 === $wc['held'] && $wc['hold_until'] === $pending['session']['expires_at'] && $wc['hold_until'] > time()
	&& 400 === ( $amounts['application_fee_minor'] ?? 0 ) && 'account' === ( $amounts['processing_payer'] ?? '' )
	&& 4 === ( $stripe['line_items'][0]['quantity'] ?? 0 ) && 2000 === ( $stripe['line_items'][0]['price_data']['unit_amount'] ?? 0 )
	&& 682 === ( $stripe['line_items'][1]['price_data']['unit_amount'] ?? 0 ) && 400 === ( $stripe['payment_intent_data']['application_fee_amount'] ?? 0 )
), $pending );
$complete = $seen['main-complete'] ?? null;
$replay = $seen['main-replay'] ?? null;
$wrong_method = $method_error( $complete );
foreach ( $complete['upstream'] ?? array() as $upstream ) {
	$wrong_method = $wrong_method || $method_error( $upstream );
}
$issued = $is2xx( $complete ) && 'completed' === ( $complete['order'] ?? '' ) && $all_status( $complete, 'active', 4 );
$check( 'shop-events-method', 'Signed paid session can fulfil through the actual Shop → Events ability verbs.', $skip( $complete ) ? null : $issued, $complete, $wrong_method );
$ledger = $complete['ledger'][0] ?? array();
$check( 'fulfil-and-replay', 'One sale, four order-linked passes and buyer mail; identical webhook does not duplicate any of them.', ! $issued || $skip( $replay ) ? null : (
	$is2xx( $replay ) && 1 === count( $complete['ledger'] ?? array() ) && 4 === (int) ( $ledger['tickets_sold'] ?? 0 ) && 8682 === (int) ( $ledger['gross_minor'] ?? 0 ) && 400 === (int) ( $ledger['fees_minor'] ?? 0 )
	&& ( $complete['mail'] ?? 0 ) > 0 && $complete['mail'] === $replay['mail'] && $complete['ledger'] === $replay['ledger'] && $complete['passes'] === $replay['passes'] && 'completed' === $replay['order']
), array( 'first' => $complete, 'replay' => $replay ) );
$check( 'return-screen', 'Stripe success URL renders the buyer return message.', ! $has_session( $checkout ) ? null : ( $seen['success-page'] ?? null ), $seen['success-page'] ?? null );
$pass_page = $seen['pass-page'] ?? null;
$check( 'pass-link', 'Buyer opens the issued pass.', $issued ? ( is_array( $pass_page ) ? ! empty( $pass_page['code'] ) : null ) : null, $pass_page );
$door = $seen['door-check-in'] ?? null;
$check( 'door-check-in', 'Door shows an admission that persisted on the paid pass.', ! $issued || null === $door ? null : ( $door === 1 && $redeemed === 1 ), array( 'phone' => $door, 'redeemed' => $redeemed ?? null ) );

foreach ( array( 'hidden' => 'ticket_type_unavailable', 'bad-code' => 'ticket_code_invalid', 'code-cap' => 'ticket_code_used_up', 'quantity-high' => 'rest_invalid_param', 'quantity-zero' => 'rest_invalid_param', 'long-ascii' => '', 'long-cjk' => '', 'no-terms' => 'terms_required', 'past' => 'ticket_sale_closed', 'held' => 'tickets_held' ) as $id => $expected ) {
	$r = $seen[ $id ] ?? null;
	$precondition = ( 'code-cap' !== $id || $has_session( $seen['use-code'] ?? null ) ) && ( 'held' !== $id || $has_session( $seen['hold-last'] ?? null ) );
	// Long names pass only on a name rejection; any other 4xx is an unmet prerequisite, never a pass.
	$status = (int) ( $r['status'] ?? 0 );
	$name_rejection = '' === $expected && $status >= 400 && $status < 500 && ( isset( $r['body']['data']['params']['name'] ) || str_contains( (string) ( $r['body']['code'] ?? '' ), 'name' ) || 1 === preg_match( '/\bname\b/i', (string) ( $r['body']['message'] ?? '' ) ) );
	if ( '' === $expected && ! $skip( $r ) && $status >= 400 && ! $name_rejection ) {
		$precondition = false;
	}
	$check( $id, "Checkout refuses $id before a Stripe session exists.", ! $precondition || $skip( $r ) ? null : ( $status >= 400 && $status < 500 && ( '' === $expected ? $name_rejection : $expected === ( $r['body']['code'] ?? '' ) ) && ! $has_session( $r ) ), $r, $has_session( $r ) );
}
foreach ( array( 'use-code', 'hold-last', 'seller-checkout', 'dashboard-checkout', 'won-checkout', 'lost-checkout', 'early-checkout', 'cancel-checkout', 'account-checkout' ) as $id ) {
	$r = $seen[ $id ] ?? null;
	$check( $id, 'Fixture buyer creates a real checkout session.', $skip( $r ) ? null : $is2xx( $r ) && $has_session( $r ), $r );
}

$seller = $seen['seller-after-refund'] ?? array();
$seller_action = $seen['seller-refund-ui'] ?? null;
// The Stripe SDK form-encodes booleans, so Stripe receives "true".
$stripe_refunds = static fn( $r ) => array_values( array_filter( $r['stripe'] ?? array(), static fn( $call ) => 'POST /v1/refunds' === $call['call'] ) );
$refunds = $stripe_refunds( $seller );
$check( 'venue-tickets', 'Venue Settings lists the ticketed show.', $seen['venue-tickets'] ?? null );
// What the venue sees must add up to Shop's stored orders for shows that no
// longer change after step 06. Plain SQL: WooCommerce is not loaded here.
$shop_orders = array();
if ( $fixture ) {
	switch_to_blog( (int) $fixture['shop'] );
	global $wpdb;
	$wpdb->suppress_errors( true );
	$hpos = (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order'" );
	$keys = "'_extrachill_order_kind', '_extrachill_ticket_event', '_extrachill_seller', '_extrachill_ticket_amounts'";
	$meta = $hpos
		? $wpdb->get_results( "SELECT o.id, o.status, m.meta_key, m.meta_value FROM {$wpdb->prefix}wc_orders o JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id WHERE o.type = 'shop_order' AND m.meta_key IN ($keys)", ARRAY_A )
		: $wpdb->get_results( "SELECT p.ID AS id, p.post_status AS status, m.meta_key, m.meta_value FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'shop_order' AND m.meta_key IN ($keys)", ARRAY_A );
	$partials = $hpos
		? $wpdb->get_results( "SELECT parent_order_id AS id, SUM(ABS(total_amount)) AS refunded FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order_refund' GROUP BY parent_order_id", OBJECT_K )
		: $wpdb->get_results( "SELECT p.post_parent AS id, SUM(ABS(m.meta_value)) AS refunded FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_refund_amount' WHERE p.post_type = 'shop_order_refund' GROUP BY p.post_parent", OBJECT_K );
	restore_current_blog();
	foreach ( (array) $meta as $row ) {
		$shop_orders[ $row['id'] ]['status'] = $row['status'];
		$shop_orders[ $row['id'] ][ $row['meta_key'] ] = maybe_unserialize( $row['meta_value'] );
		$shop_orders[ $row['id'] ]['partial_minor'] = (int) round( 100 * (float) ( $partials[ $row['id'] ]->refunded ?? 0 ) );
	}
}
$expected_totals = static function ( int $event_id ) use ( $shop_orders, $fixture ): ?string {
	$t = array( 'orders' => 0, 'gross' => 0, 'fees' => 0, 'refunds' => 0, 'card' => false );
	foreach ( $shop_orders as $order ) {
		$amounts = is_array( $order['_extrachill_ticket_amounts'] ?? null ) ? $order['_extrachill_ticket_amounts'] : array();
		if ( 'extrachill_ticket' !== ( $order['_extrachill_order_kind'] ?? '' ) || (string) $event_id !== (string) ( $order['_extrachill_ticket_event'] ?? '' )
			|| 'venue:' . $fixture['venue'] !== ( $order['_extrachill_seller'] ?? '' ) || ! in_array( $order['status'], array( 'wc-processing', 'wc-completed', 'wc-refunded', 'wc-on-hold' ), true ) ) {
			continue;
		}
		$refunded = 'wc-refunded' === $order['status'];
		$total = (int) ( $amounts['total_minor'] ?? 0 );
		++$t['orders'];
		$t['gross'] += $total;
		$t['fees'] += $refunded ? 0 : (int) ( $amounts['application_fee_minor'] ?? 0 );
		$t['refunds'] += $refunded ? $total : min( $order['partial_minor'], $total );
		$t['card'] = $t['card'] || 'account' === ( $amounts['processing_payer'] ?? 'account' );
	}
	if ( ! $t['orders'] ) {
		return null;
	}
	$usd = static fn( int $minor ): string => '$' . number_format( $minor / 100, 2 );
	return 'Buyers paid: ' . $usd( $t['gross'] ) . ' · Extra Chill fees: ' . $usd( $t['fees'] ) . ( $t['refunds'] ? ' · Refunded: ' . $usd( $t['refunds'] ) : '' )
		. ' · You keep: ' . $usd( $t['gross'] - $t['refunds'] - $t['fees'] ) . ( $t['card'] ? ' before Stripe’s card processing fees' : '' );
};
$venue_totals = $seen['venue-totals'] ?? null;
$totals_graded = array();
foreach ( array( 'main', 'dashboard', 'won', 'lost' ) as $key ) {
	$want = $fixture ? $expected_totals( (int) $fixture['shows'][ $key ] ) : null;
	if ( null !== $want ) {
		$shown = is_array( $venue_totals ) ? (string) ( $venue_totals[ $key ] ?? '' ) : '';
		$totals_graded[ $key ] = array( 'expected' => $want, 'shown' => $shown, 'ok' => str_contains( $shown, $want ) );
	}
}
// The main show's paid four-ticket order must be among them, or the check proves nothing.
$check( 'venue-totals', 'Venue Tickets shows what buyers paid, Extra Chill fees, refunds and what the venue keeps, matching Shop’s orders.', empty( $seen['venue-tickets'] ) || ! isset( $totals_graded['main'] ) ? null : ! in_array( false, array_column( $totals_graded, 'ok' ), true ), $totals_graded );
$check( 'seller-refund', 'Seller refund revokes the pass, returns the application fee and records one WooCommerce refund.', ! $all_status( $seen['seller-complete'] ?? null, 'active' ) ? null : ( $is2xx( $seller_action ) && 'refunded' === ( $seller['order'] ?? '' ) && 1 === $seller['refunds'] && $all_status( $seller, 'revoked' ) && 1 === count( $refunds ) && in_array( $refunds[0]['params']['refund_application_fee'] ?? null, array( true, 'true' ), true ) ), array( $seller_action, $seller ) );
$refused = $seen['main-seller-refund'] ?? null;
$check( 'checked-in-refund', 'Seller cannot refund an admitted buyer.', empty( $redeemed ) || $skip( $refused ) ? null : 'ticket_already_redeemed' === ( $refused['body']['code'] ?? '' ), $refused );
$dashboard = $seen['dashboard-refund'] ?? null;
$check( 'dashboard-refund', 'Dashboard refund revokes the pass and records the refund without another Stripe refund call.', ! $all_status( $seen['dashboard-complete'] ?? null, 'active' ) || $skip( $dashboard ) ? null : $is2xx( $dashboard ) && $all_status( $dashboard, 'revoked' ) && 'refunded' === $dashboard['order'] && 1 === $dashboard['refunds'] && ! $stripe_refunds( $dashboard ), $dashboard );
foreach ( array( 'won', 'lost' ) as $key ) {
	$before = $seen[ "$key-complete" ] ?? null;
	$open = $seen[ "$key-dispute" ] ?? null;
	$after = $seen[ "$key-$key" ] ?? null;
	$check( "dispute-$key", "Dispute suspends the paid pass; $key restores the same code or records the loss.", ! $all_status( $before, 'active' ) || $skip( $open ) || $skip( $after ) ? null : (
		$is2xx( $open ) && 'on-hold' === $open['order'] && $all_status( $open, 'revoked' ) && $is2xx( $after ) && ( 'won' === $key ? ( 'completed' === $after['order'] && $before['passes'] === $after['passes'] ) : ( 'refunded' === $after['order'] && 1 === $after['refunds'] && $all_status( $after, 'revoked' ) ) )
	), array( $before, $open, $after ) );
}
$early = $seen['early-refund'] ?? null;
$late = $seen['early-complete'] ?? null;
$retry = $seen['early-refund-retry'] ?? null;
$early_paid = $is2xx( $late ) && ! $no_live( $late );
$early_refunded = 'refunded' === ( $late['order'] ?? '' ) && $no_live( $late );
$retryable = in_array( $early['status'] ?? 0, array( 409, 425, 503 ), true );
$retry_refunded = $is2xx( $retry ) && 'refunded' === ( $retry['order'] ?? '' ) && $no_live( $retry );
$retry_blocked = $retryable && (bool) array_filter( array_merge( $late['upstream'] ?? array(), $retry['upstream'] ?? array() ), $method_error );
$check( 'early-refund', 'Early dashboard refund is retried or recorded, never acknowledged and lost.', $skip( $early ) || $retry_blocked ? null : ( $early_refunded || ( $retryable && $retry_refunded ) ), array( $early, $late, $retry ), $is2xx( $early ) && ( 'pending' === ( $early['order'] ?? '' ) || $early_paid ) );
$remove_ui = $seen['remove-control'] ?? null;
$check( 'paid-door-remove', 'Door Remove cannot revoke a paid row.', ! $remove || ! ( $remove_ui['door'] ?? false ) ? null : ( 'active' === $remove['status'] && ! $remove_ui['remove'] ), array( $remove_ui, $remove ), 'revoked' === ( $remove['status'] ?? '' ) || ( $remove_ui['remove'] ?? false ) );
$cancelled = $seen['cancel-complete'] ?? null;
$cancel_action = $seen['cancel-action'] ?? null;
$open_cancel = $seen['cancel-before-payment'] ?? null;
$check( 'cancel-action', 'Finance owner cancels ticket sales with a session in flight.', $skip( $cancel_action ) ? null : $is2xx( $cancel_action ) && empty( $cancel['tickets_enabled'] ), $cancel_action );
$expired = 'expired' === ( $open_cancel['session']['status'] ?? '' );
$cancel_method_error = (bool) array_filter( $cancelled['upstream'] ?? array(), $method_error );
$check( 'cancel-open', 'Cancelling expires the session or refunds a late payment without issuing passes.', ! $is2xx( $cancel_action ) || ( ! $expired && ( $skip( $cancelled ) || $cancel_method_error ) ) ? null : (
	$expired || ( 'refunded' === ( $cancelled['order'] ?? '' ) && $no_live( $cancelled ) )
), array( $cancel_action, $open_cancel, $cancelled ), ! $expired && $is2xx( $cancelled ) && ( 'completed' === ( $cancelled['order'] ?? '' ) || ! $no_live( $cancelled ) ) );
$account = $seen['account-complete'] ?? null;
$account_page = $seen['account-page'] ?? null;
$check( 'account-owner', 'Logged-in checkout attaches the actual buyer to the order.', empty( $account['wc'] ) ? null : (int) $account['wc']['customer'] === $fixture['buyer'], $account['wc'] ?? null );
$check( 'account-tickets', 'The issued show appears in the buyer’s My Account → Tickets.', ! $all_status( $account, 'active' ) || null === $account_page ? null : $account_page['ticket'] && '/my-account/tickets/' === $account_page['route'], $account_page );
$jpy = $seen['jpy-pending'] ?? null;
// A zero-decimal currency may be rejected or supported, but 2000 yen must not be stored as 20 yen.
$jpy_checkout = $seen['jpy-checkout'] ?? null;
$check( 'jpy-minor-units', 'A zero-decimal currency is rejected explicitly or stored without dividing yen by 100.', ! empty( $jpy['wc'] ) ? (float) $jpy['wc']['line'] === 2000.0 : ( ! $skip( $jpy_checkout ) && ( $jpy_checkout['body']['code'] ?? '' ) === 'unsupported_ticket_currency' ? true : null ), array( $jpy_checkout, $jpy ), 20.0 === (float) ( $jpy['wc']['line'] ?? 0 ) );

// These browser probes do not depend on successfully issuing a paid pass.
// Missing the observation is a harness failure, not evidence of a passing run.
$required = array( 'setup-form', 'phone-offer', 'pending', 'main-complete', 'hidden', 'bad-code', 'use-code', 'code-cap', 'quantity-high', 'quantity-zero', 'long-ascii', 'long-cjk', 'no-terms', 'past', 'hold-last', 'held', 'remove-control', 'venue-totals', 'cancel-action', 'account-checkout', 'account-page', 'jpy-checkout' );
$missing = array_values( array_diff( $required, array_keys( $seen ) ) );
if ( $missing ) {
	$check( 'browser-observations', 'Independent browser probes must report: ' . implode( ', ', $missing ), false, $missing );
}
foreach ( array( 'setup-url', 'venue-dom', 'phone-checkout', 'pass-page', 'account-page', 'probe_' . ( $fixture['events'] ?? 0 ) ) as $diag ) {
	printf( "TICKET_NIGHT_DIAG %s %s\n", $diag, wp_json_encode( $seen[ $diag ] ?? null ) );
}
printf( "TICKET_NIGHT_DIAG mail %s\n", wp_json_encode( array_map( static fn( $mail ) => array( 'to' => $mail['to'], 'subject' => $mail['subject'] ?? '' ), get_site_option( 'ticket_night_mail', array() ) ) ) );
switch_to_blog( (int) $fixture['events'] );
$mail_queue = array( 'blog' => get_current_blog_id(), 'queue_fn' => function_exists( 'ec_send_email_queued' ), 'ability' => function_exists( 'wp_get_ability' ) && (bool) wp_get_ability( 'datamachine/send-email-queued' ) );
if ( function_exists( 'as_get_scheduled_actions' ) ) {
	foreach ( as_get_scheduled_actions( array( 'hook' => 'datamachine_send_email_worker', 'status' => '', 'per_page' => 20 ) ) as $id => $action ) {
		$logs = class_exists( 'ActionScheduler_Logger' ) ? array_map( static fn( $l ) => $l->get_message(), ActionScheduler_Logger::instance()->get_logs( $id ) ) : array();
		$mail_queue['actions'][] = array( 'id' => $id, 'status' => ActionScheduler_Store::instance()->get_status( $id ), 'logs' => array_slice( $logs, -3 ) );
	}
}
global $wpdb;
$wpdb->suppress_errors( true );
$mail_queue['errors'] = $wpdb->get_results( "SELECT level, message, context FROM {$wpdb->prefix}datamachine_logs WHERE message LIKE '%mail%' ORDER BY id DESC LIMIT 8", ARRAY_A );
$mail_queue['log_error'] = $wpdb->last_error;
$mail_queue['wp_mail_hooks'] = array( 'pre_wp_mail' => has_filter( 'pre_wp_mail' ), 'phpmailer_init' => has_action( 'phpmailer_init' ) );
restore_current_blog();
printf( "TICKET_NIGHT_DIAG mail_queue %s\n", wp_json_encode( $mail_queue ) );
switch_to_blog( (int) $fixture['shop'] );
// Plain SQL: WooCommerce functions are not loaded in the grade's site context.
$wpdb->suppress_errors( true );
$order_table = $wpdb->prefix . 'wc_orders';
$order_diag  = array(
	'hpos'   => (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$order_table}" ),
	'orders' => $wpdb->get_results( "SELECT id, status, date_paid_gmt FROM {$order_table} ORDER BY id LIMIT 30", ARRAY_A ),
	'posts'  => $wpdb->get_results( "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_type = 'shop_order' ORDER BY ID LIMIT 30", ARRAY_A ),
	'notes'  => $wpdb->get_results( "SELECT comment_post_ID AS id, comment_content AS note FROM {$wpdb->comments} WHERE comment_type = 'order_note' ORDER BY comment_ID LIMIT 80", ARRAY_A ),
	'error'  => $wpdb->last_error,
);
restore_current_blog();
printf( "TICKET_NIGHT_DIAG orders %s\n", wp_json_encode( $order_diag ) );
printf( "TICKET_NIGHT_DIAG loopback_errors %s\n", wp_json_encode( array_values( array_filter( get_site_option( 'ticket_night_loopback_errors', array() ), static fn( $e ) => 405 !== ( $e['status'] ?? 0 ) ) ) ) );
$counts = array_count_values( array_column( $results, 'outcome' ) );
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( wp_json_encode( array(
	'schema' => 'extrachill-network/journey-result/ticket-night/v1', 'results' => $results,
	'regressions' => $regressions, 'unpin' => $unpin, 'passed' => $counts['pass'] ?? 0,
	'findings' => $counts['finding'] ?? 0, 'skipped' => $counts['skip'] ?? 0,
) ) ) );

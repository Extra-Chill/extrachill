<?php
/** Judge the UI against the seeded show, Shop orders, Stripe requests and mailbox. */
$fixture = get_site_option( 'fan_tickets_fixture', array() );
$seen = get_site_option( 'fan_tickets_browser', array() );
$known_findings = array(
	'calendar-cta' => 2605,
	'venue-cta' => 2605,
	'artist-cta' => 2605,
	'upfront-price' => 2606,
	'cancel-no-ghost' => 2607,
	'expiry-copy' => 2608,
	'cancelled-show' => 2609,
);
$results = $regressions = $unpin = array();
$check = static function ( $id, $task, ?bool $ok, $evidence, bool $matches_pin = false ) use ( &$results, &$regressions, &$unpin, $known_findings ) {
	$issue = $known_findings[ $id ] ?? null;
	$pin = $issue && ( true === $ok || ( false === $ok && $matches_pin ) ) ? 'https://github.com/Extra-Chill/extrachill/issues/' . $issue : null;
	if ( false === $ok && ! $pin ) {
		$regressions[] = $id;
	}
	if ( true === $ok && $pin ) {
		$unpin[] = "$id ($pin)";
	}
	$results[] = array( 'id' => $id, 'task' => $task, 'outcome' => null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' ), 'pinned_issue' => $pin,
		'detail' => true === $ok ? '' : $task . ': ' . substr( wp_json_encode( $evidence ), 0, 220 ), 'evidence' => $evidence );
};
$inspect = static function ( string $url ): string {
	return (string) wp_parse_url( $url, PHP_URL_HOST ) . untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
};
$text = static fn( $id ) => $seen[ $id ]['text'] ?? '';
$has = static fn( $id, $phrase ) => false !== stripos( $text( $id ), $phrase );
$order = static fn( $snapshot ) => array_values( $snapshot['orders'] ?? array() )[0] ?? array();
$session = static fn( $snapshot ) => array_values( $snapshot['sessions'] ?? array() )[0] ?? array();
$empty_attempt = static fn( $s ) => isset( $s['orders'], $s['sessions'], $s['calls'], $s['passes'] ) && ! $s['orders'] && ! $s['sessions'] && ! $s['calls'] && ! $s['passes'];
$successful_provider = static fn( $show ) => in_array( get_site_option( 'fan_tickets_provider_' . $show )['status'] ?? 0, range( 200, 299 ), true );
$observations = array( 'before-stripe', 'invalid-email', 'invalid-quantity', 'after-validation', 'success', 'after-pay', 'success-refresh', 'after-refresh', 'inbox', 'pass', 'cancel-return', 'after-cancel', 'cancel-retry', 'after-retry', 'before-expiry', 'stripe-expired', 'after-expiry', 'expiry-return', 'sold', 'sold-state', 'venue-upcoming', 'venue-past', 'past', 'past-state', 'cancelled', 'cancelled-state', 'signup', 'account', 'account-tickets', 'after-signup',
	'recover-form', 'recover-unknown', 'recover-known', 'after-recover-request', 'recover-inbox', 'after-recover',
	'link-requested', 'link-inbox', 'link-confirm', 'account-tickets-linked', 'after-link' );
foreach ( array( 'calendar', 'venue', 'artist' ) as $surface ) {
	$observations[] = $surface;
	$observations[] = "$surface-checkout";
}
$missing = array_values( array_diff( $observations, array_keys( $seen ) ) );
$check( 'browser-observations', 'All required browser and server checkpoints were reached', ! $missing, $missing );

switch_to_blog( (int) $fixture['events'] );
require_once WP_PLUGIN_DIR . '/data-machine-events/data-machine-events.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';
$canonical = get_site_option( 'fan_tickets_canonical', array() );
$urls = $canonical['shows'] ?? array_fill_keys( array_keys( $fixture['shows'] ), '' );
$pass_time = extrachill_events_get_pass_card_time( $fixture['shows']['main'] );
$cancelled_data = get_post_field( 'post_content', $fixture['shows']['cancelled'] );
$past = 'past' === datamachine_get_event_timing( $fixture['shows']['past'] );
$sold_count = \ExtraChillEvents\Core\RsvpPassesTable::paid_ticket_count( $fixture['shows']['sold'] );
$venue_url = $canonical['venue'] ?? '';
$artist_url = $canonical['artist'] ?? '';
// What the calendar's Past Events button depends on: the past/upcoming counts.
global $wpdb;
$past_counts = array();
foreach ( array( 'past', 'upcoming' ) as $scope ) {
	$count = ( new \DataMachineEvents\Abilities\EventDateQueryAbilities() )->executeQueryEvents( array( 'scope' => $scope, 'fields' => 'count' ) );
	$past_counts[ $scope ] = array( 'total' => $count['total'] ?? null, 'error' => $wpdb->last_error );
}
restore_current_blog();
$show_url = $inspect( $urls['main'] );
$surfaces = array( 'calendar' => 'http://events.extrachill.com/all/', 'venue' => $venue_url, 'artist' => $artist_url );
foreach ( $surfaces as $surface => $url ) {
	$card = $seen[ $surface ] ?? array();
	$arrival = $seen[ "$surface-checkout" ] ?? array();
	$reached = $card && $arrival && $inspect( $card['url'] ) === $inspect( $url ) && $inspect( $card['showLink'] ?? '' ) === $show_url
		&& $inspect( $arrival['url'] ) === $show_url && (int) ( $arrival['event'] ?? 0 ) === $fixture['shows']['main']
		&& ! empty( $arrival['checkout'] ) && str_contains( $arrival['text'], '20.00' ) && 390 === $arrival['width'] && ! $arrival['loggedIn'];
	$check( "$surface-discovery", "Find the same show and open its checkout from the $surface on a phone", $reached, array( $card, $arrival ) );
	$check( "$surface-cta", "The $surface card has a visible ticket CTA and price that open the same checkout", $reached ? ! empty( $card['ctaPrice'] ) : null, $card, $reached && empty( $card['cta'] ) );
}
foreach ( array( 'invalid-email' => 'Enter a valid email address', 'invalid-quantity' => 'Choose no more tickets than remain' ) as $id => $task ) {
	$r = $seen[ $id ] ?? null;
	$check( $id, "$task before checkout", $r ? ! empty( $r['invalid'] ) && ! empty( $r['focused'] ) && ! empty( $r['message'] ) && $empty_attempt( $seen['after-validation'] ?? null ) : null, $r );
}

$paid = $seen['after-pay'] ?? array();
$first = $order( $paid );
$stripe = $session( $paid );
$lines = $paid['calls'][0]['params']['line_items'] ?? array();
$subtotal = 0;
$fee = 0;
foreach ( $lines as $line ) {
	$amount = (int) $line['quantity'] * (int) $line['price_data']['unit_amount'];
	if ( 'Service fee' === $line['price_data']['product_data']['name'] ) {
		$fee += $amount;
	} else {
		$subtotal += $amount;
	}
}
$money = static fn( $minor ) => number_format( $minor / 100, 2, '.', ',' );
$pricing = $seen['before-stripe'] ?? array();
$prices_match = 4000 === $subtotal && $fee > 0 && (int) round( (float) ( $first['total'] ?? 0 ) * 100 ) === $subtotal + $fee;
$upfront = $prices_match && preg_match( '/(?:subtotal|tickets)[^\n]*' . preg_quote( $money( $subtotal ), '/' ) . '/i', $pricing['text'] ?? '' )
	&& preg_match( '/service fee[^\n]*' . preg_quote( $money( $fee ), '/' ) . '/i', $pricing['text'] ?? '' )
	&& preg_match( '/\btotal[^\n]*' . preg_quote( $money( $subtotal + $fee ), '/' ) . '/i', $pricing['text'] ?? '' );
$check( 'stripe-economics', 'Two USD 20 tickets and the service fee reconcile to the order total', $paid ? $prices_match && 2 === count( $lines ) && 'usd' === ( $lines[0]['price_data']['currency'] ?? '' ) : null, array( $lines, $first ) );
$check( 'upfront-price', 'Before payment, ticket subtotal, service fee and total match the Stripe line items and order', $prices_match && $pricing ? (bool) $upfront : null, array( $pricing, $lines, $first ), $prices_match && str_contains( $pricing['text'] ?? '', '20.00' ) && ! $has( 'before-stripe', 'service fee' ) );
$check( 'double-tap', 'Two rapid buy clicks create exactly one Stripe session and one guest order', $paid ? 1 === count( $paid['sessions'] ) && 1 === count( $paid['calls'] ) && 1 === count( $paid['orders'] ) && 0 === (int) ( $first['customer'] ?? -1 )
	&& FAN_TICKETS_EMAIL === $first['email'] && (int) $stripe['metadata']['order_id'] === (int) array_key_first( $paid['orders'] ) : null, array( $first, $stripe ) );
$issued = $successful_provider( 'main' ) && 'completed' === ( $first['status'] ?? '' ) && 2 === count( $paid['passes'] ?? array() )
	&& array( 'active' ) === array_values( array_unique( array_column( $paid['passes'], 'status' ) ) )
	&& array( $stripe['id'] ) === array_values( array_unique( array_column( $paid['passes'], 'order_reference' ) ) );
$check( 'paid-return', 'Payment issues both passes and the confirmation tells the fan to check email', $issued && $inspect( $seen['success']['url'] ?? '' ) === $show_url && $has( 'success', 'Your tickets are on the way' ) && $has( 'success', 'check your inbox' ), array( $seen['success'] ?? null, get_site_option( 'fan_tickets_provider_main' ), $paid['passes'] ?? null ) );
$refreshed = $seen['after-refresh'] ?? array();
$check( 'refresh', 'Refreshing the same success URL does not create orders, passes or mail again', $issued && $refreshed ? $has( 'success-refresh', 'Your tickets are on the way' ) && $seen['success']['url'] === $seen['success-refresh']['url']
	&& $paid['orders'] === $refreshed['orders'] && $paid['passes'] === $refreshed['passes'] && $paid['mail'] === $refreshed['mail'] && $paid['sessions'] === $refreshed['sessions'] : null, array( $seen['success-refresh'] ?? null, count( $paid['mail'] ?? array() ), count( $refreshed['mail'] ?? array() ) ) );
$pass = $seen['pass'] ?? array();
$code = $pass['pass'] ?? '';
$link_in_mail = false;
foreach ( $paid['mail'] ?? array() as $mail ) {
	$link_in_mail = $link_in_mail || ( '' !== $code && str_contains( $mail['message'], 'pass=' . $code ) );
}
$check( 'mailed-phone-pass', 'Follow the delivered mail link and show the actual code, fan name, show, venue, date and time on a phone', $issued && $pass ? $link_in_mail && in_array( $code, array_column( $paid['passes'], 'code' ), true ) && 390 === $pass['width']
	&& $has( 'pass', 'Mira Rivera' ) && $has( 'pass', $fixture['names']['main'] ) && $has( 'pass', 'Lantern Room' ) && '' !== $pass_time && $has( 'pass', $pass_time ) : null, $pass );

$cancel = $seen['after-cancel'] ?? array();
$retry = $seen['after-retry'] ?? array();
$cancel_return = $seen['cancel-return'] ?? array();
$cancel_order = $order( $cancel );
$cancel_session = $session( $cancel );
$check( 'cancel-return', 'Stripe Back returns to the same show and tells the buyer they can try again', $cancel_return && $cancel_session ? $inspect( $cancel_return['url'] ) === $inspect( $urls['cancel'] )
	&& wp_parse_url( $cancel_return['url'], PHP_URL_QUERY ) === wp_parse_url( $cancel_session['cancel_url'], PHP_URL_QUERY ) && $has( 'cancel-return', 'try again' ) : null, $cancel_return );
$check( 'cancel-no-ghost', 'Back leaves no pending order, inventory hold or issued passes', $cancel ? ! $cancel['passes'] && 0 === $cancel['held'] && ( ! $cancel_order || 'cancelled' === $cancel_order['status'] ) : null,
	array( $cancel_order, $cancel['held'] ?? null ), 'pending' === ( $cancel_order['status'] ?? '' ) && 1 === ( $cancel['held'] ?? null ) && ! $cancel['passes'] );
$check( 'cancel-retry', 'The buyer can retry from the show and open a new checkout without any passes issued', $retry && $cancel ? count( $retry['sessions'] ) === count( $cancel['sessions'] ) + 1 && ! $retry['passes'] && $has( 'cancel-retry', 'Test checkout' ) : null, $seen['cancel-retry'] ?? null );

$before = $seen['before-expiry'] ?? array();
$after = $seen['after-expiry'] ?? array();
$expiry = $session( $before );
$expiry_ok = $successful_provider( 'expire' ) && 'open' === ( $expiry['status'] ?? '' ) && ( $expiry['expires_at'] ?? 0 ) === ( $order( $before )['hold'] ?? null )
	&& in_array( (int) ( $expiry['expires_at'] ?? 0 ) - (int) ( $expiry['created'] ?? 0 ), range( 1790, 1800 ), true ) && 2 === ( $before['held'] ?? null ) && 'expired' === ( $session( $after )['status'] ?? '' )
	&& 'cancelled' === ( $order( $after )['status'] ?? '' ) && 0 === ( $after['held'] ?? null ) && ! $after['passes'] && $has( 'stripe-expired', 'expired' ) && '2' === ( $seen['expiry-return']['available'] ?? '' );
$check( 'expiry-release', 'The 30-minute Stripe expiry closes the unpaid order, releases two tickets and allows a fresh checkout', $before && $after ? $expiry_ok : null, array( $expiry, $order( $after ), $seen['expiry-return'] ?? null, get_site_option( 'fan_tickets_provider_expire' ) ) );
$check( 'expiry-copy', 'The show tells a returning fan that their checkout expired and how to try again', $expiry_ok ? $has( 'expiry-return', 'expired' ) && $has( 'expiry-return', 'try again' ) : null, $seen['expiry-return'] ?? null, $expiry_ok && $has( 'expiry-return', 'Checkout was cancelled' ) );

foreach ( array( 'sold', 'past', 'cancelled' ) as $key ) {
	$screen = $seen[ $key ] ?? array();
	$state = $seen[ "$key-state" ] ?? array();
	$right_page = $screen && $inspect( $screen['url'] ) === $inspect( $urls[ $key ] ) && $has( $key, $fixture['names'][ $key ] );
	$no_buy = empty( $screen['buy'] ) && empty( $screen['checkout'] ) && ! $has( $key, 'Buy tickets' );
	$no_order = isset( $state['orders'], $state['sessions'], $state['calls'] ) && ! $state['orders'] && ! $state['sessions'] && ! $state['calls'];
	$seeded = 'sold' === $key ? 2 === $sold_count : ( 'past' === $key ? $past : str_contains( $cancelled_data, 'EventCancelled' ) );
	$copy = 'past' === $key || $has( $key, 'sold' === $key ? 'Sold out' : 'Cancelled' );
	// The past show is reached from the venue calendar's Past Events view.
	$route = 'past' !== $key || ( ! empty( $seen['venue-upcoming']['pastButton'] ) && $inspect( $seen['venue-past']['url'] ?? '' ) === $inspect( $venue_url ) && $has( 'venue-past', $fixture['names']['past'] ) );
	$check( "$key-show", "$key show is not buyable and explains its status where applicable", $screen && $state ? $right_page && $seeded && $no_order && $copy && $no_buy && $route : null,
		'past' === $key ? array( $screen, $seen['venue-upcoming'] ?? null, $seen['venue-past'] ?? null, $past_counts ) : $screen, 'cancelled' === $key && $right_page && $seeded && $no_order && ! $no_buy );
}

$user = get_user_by( 'email', FAN_TICKETS_EMAIL );
$account = $seen['account-tickets'] ?? array();
$signed_in = $user && (int) ( $seen['after-signup']['user'] ?? 0 ) === $user->ID && ! empty( $account['loggedIn'] ) && '/my-account/tickets' === untrailingslashit( (string) wp_parse_url( $account['url'], PHP_URL_PATH ) );
$check( 'signup', 'The browser registers the guest email and opens the real Tickets tab signed in', $signed_in, array( $seen['signup'] ?? null, $seen['account'] ?? null, $account ) );

// Mail to the fan captured after a step but not before it.
$new_mail = static function ( $before, $after, string $subject ) {
	return array_values( array_filter( array_slice( $after['mail'] ?? array(), count( $before['mail'] ?? array() ) ), static fn( $m ) => $subject === $m['subject'] ) );
};
$codes = array_column( $paid['passes'] ?? array(), 'code' );
$carries_passes = static function ( array $mails ) use ( $codes ): bool {
	foreach ( $mails as $mail ) {
		if ( $codes && ! array_filter( $codes, static fn( $c ) => ! str_contains( $mail['message'], 'pass=' . $c ) ) ) {
			return true;
		}
	}
	return false;
};

// The paid order's owner as stored by WooCommerce, read without WooCommerce.
$order_id = (int) array_key_first( $paid['orders'] ?? array() );
$stored_customer = array( 'order' => $order_id, 'customer_id' => null, 'source' => null );
if ( $order_id ) {
	switch_to_blog( (int) $fixture['shop'] );
	$suppress = $wpdb->suppress_errors( true );
	$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT customer_id FROM %i WHERE id = %d', $wpdb->prefix . 'wc_orders', $order_id ) );
	$stored_customer['source'] = 'wc_orders';
	if ( null === $stored ) {
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $order_id, '_customer_user' ) );
		$stored_customer['source'] = 'postmeta';
	}
	$wpdb->suppress_errors( $suppress );
	restore_current_blog();
	$stored_customer['customer_id'] = null === $stored ? null : (int) $stored;
}

$recover_known = $seen['recover-known'] ?? array();
$recover_unknown = $seen['recover-unknown'] ?? array();
$recovered = $new_mail( $seen['after-recover-request'] ?? null, $seen['after-recover'] ?? null, 'Your Extra Chill tickets' );
$drains = get_site_option( 'fan_tickets_drains', array() );
$check( 'recover-tickets', 'From the show, “Lost your tickets?” emails the guest’s active passes to the address she enters', $issued && $recover_known && isset( $seen['after-recover'] )
	? $has( 'recover-form', 'Email me my tickets' ) && 'If there are active tickets for that email address, we’ll send them to your inbox.' === trim( (string) ( $recover_known['status'] ?? '' ) )
		&& empty( $recover_known['loggedIn'] ) && $carries_passes( $recovered ) && $has( 'recover-inbox', 'Your Extra Chill tickets' ) : null,
	array( $seen['recover-form'] ?? null, $recover_known, $recovered, $drains ) );
$unknown_mailed = in_array( 'nobody-fan-tickets@example.invalid', $seen['after-recover']['recipients'] ?? array( 'nobody-fan-tickets@example.invalid' ), true );
$check( 'recover-unknown', 'An email with no tickets gets the same on-screen message and no mail', $recover_unknown && isset( $seen['after-recover'] ) && $carries_passes( $recovered )
	? '' !== (string) ( $recover_unknown['status'] ?? '' ) && $recover_unknown['status'] === ( $recover_known['status'] ?? null ) && ! $unknown_mailed : null,
	array( $recover_unknown, $seen['after-recover']['recipients'] ?? null, $drains ) );

$link_mail = $new_mail( $seen['after-signup'] ?? null, $seen['after-link'] ?? null, 'Add your tickets to My Account' );
$confirm = $seen['link-confirm'] ?? array();
$linked = $seen['account-tickets-linked'] ?? array();
$linked_order = $order( $seen['after-link'] ?? null );
$tickets_tab = static fn( $url ) => '/my-account/tickets' === untrailingslashit( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) );
$check( 'guest-account-tickets', 'The signed-in fan has the link emailed, confirms it, and the prior guest purchase is linked and appears in My Account → Tickets', $signed_in && $issued
	? $has( 'account-tickets', 'Email me a link' ) && $link_mail && $has( 'link-inbox', 'Add your tickets' )
		&& $tickets_tab( $confirm['url'] ?? '' ) && str_contains( (string) wp_parse_url( (string) ( $confirm['url'] ?? '' ), PHP_URL_QUERY ), 'ticket-link=' )
		&& ! empty( $confirm['confirm'] ) && ! empty( $confirm['token'] ) && ! empty( $confirm['loggedIn'] )
		&& ! empty( $linked['loggedIn'] ) && $tickets_tab( $linked['url'] ?? '' ) && $has( 'account-tickets-linked', $fixture['names']['main'] )
		&& $user->ID === (int) ( $linked_order['customer'] ?? 0 ) && $user->ID === $stored_customer['customer_id'] : null,
	array( $seen['link-requested'] ?? null, array_column( $link_mail, 'subject' ), $confirm, $linked, $linked_order, $stored_customer ) );

$raw = array_keys( array_filter( $seen, static fn( $r ) => ! empty( $r['technical'] ) ) );
$check( 'plain-language', 'No observed buyer screen exposes raw JSON or technical error codes', $raw ? false : ( $missing ? null : true ), $raw );
$counts = array_count_values( array_column( $results, 'outcome' ) );
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( wp_json_encode( array( 'schema' => 'extrachill-network/journey-result/fan-buys-tickets/v1',
	'results' => $results, 'regressions' => $regressions, 'unpin' => $unpin,
	'passed' => $counts['pass'] ?? 0, 'findings' => $counts['finding'] ?? 0, 'skipped' => $counts['skip'] ?? 0,
) ) ) );

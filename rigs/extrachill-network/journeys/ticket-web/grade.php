<?php
/** Judge each surface independently; missing prerequisites never count as a pass. */
$f = get_site_option( 'ticket_web_fixture' );
if ( ! $f ) {
	throw new RuntimeException( 'Ticket Web seed did not run.' );
}
$seen = get_site_option( 'ticket_web_browser', array() );
// Only pin exact, observed failure signatures with their own open issue.
$known_findings = array(
	'fees-and-next-step' => 2606,
	'cancelled-partner' => 2610,
	'cancelled-schema' => 2610,
	'initial-share-state' => 2615,
	'repriced-share-state' => 2615,
	'sold-out-share-state' => 2615,
	'cancelled-share-state' => 2615,
);
foreach ( array( 'initial', 'repriced', 'sold-out', 'cancelled' ) as $phase ) {
	// Calendar cards render on /all/, city, venue and Near Me alike.
	foreach ( array( 'calendar', 'city', 'venue', 'near' ) as $surface ) {
		$known_findings[ "$phase-$surface" ] = 2605;
	}
	// A listed row without the offer is #2614; no Shows section at all is #2625.
	$known_findings[ "$phase-artist" ] = array( 2614, 2625 );
	$known_findings[ "$phase-link" ] = 2614;
	if ( 'initial' !== $phase ) {
		$known_findings[ "$phase-event" ] = 2626;
		$known_findings[ "$phase-event-cache" ] = 2626;
	}
	// The JSON-LD offer rides the same stale cached page (#2626); cancellation is #2610.
	if ( in_array( $phase, array( 'repriced', 'sold-out' ), true ) ) {
		$known_findings[ "$phase-schema" ] = 2626;
	}
}
$results = $regressions = $unpin = array();
// $matches_pin is true for a case's only (first) issue, or the issue number the evidence matches.
$check = static function ( string $id, string $task, ?bool $ok, $evidence, $matches_pin = false ) use ( &$results, &$regressions, &$unpin, $known_findings ) {
	$outcome = null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' );
	$issues = (array) ( $known_findings[ $id ] ?? array() );
	$issue = is_int( $matches_pin ) ? ( in_array( $matches_pin, $issues, true ) ? $matches_pin : null ) : ( $issues[0] ?? null );
	$pin = $issue && ( true === $ok || false !== $matches_pin ) ? "https://github.com/Extra-Chill/extrachill/issues/$issue" : null;
	if ( false === $ok && ! $pin ) {
		$regressions[] = $id;
	}
	if ( true === $ok && $pin ) {
		$unpin[] = $id;
	}
	$results[] = array( 'id' => $id, 'task' => $task, 'outcome' => $outcome, 'pinned_issue' => $pin, 'detail' => null === $ok ? 'Lifecycle prerequisite not met.' : ( $ok ? '' : $task ), 'evidence' => $evidence );
};
$same = static function ( $a, $b ): bool {
	$a = is_string( $a ) ? wp_parse_url( $a ) : array();
	$b = is_string( $b ) ? wp_parse_url( $b ) : array();
	return ! empty( $a['host'] ) && ( $a['host'] ?? null ) === ( $b['host'] ?? null ) && untrailingslashit( $a['path'] ?? '/' ) === untrailingslashit( $b['path'] ?? '/' ) && ( $a['query'] ?? '' ) === ( $b['query'] ?? '' );
};
// Whole-dollar amounts may omit ".00" ("$20" is $20.00); any other cents must match exactly.
$price_text = static fn( $text, $minor ) => (bool) preg_match( '/(?:USD\s*|\$\s*)' . preg_quote( (string) intdiv( $minor, 100 ), '/' ) . ( $minor % 100 ? '\.' . sprintf( '%02d', $minor % 100 ) : '(?:\.00)?' ) . '(?!\.?\d)/i', (string) $text );
$raw_error = static fn( $text ) => (bool) preg_match( '/"(?:code|message)"\s*:|\brest_[a-z_]+\b|Fatal error:/i', (string) $text );
$title = 'Ticket Web Band at Ticket Web Room';
$purchase = $seen['completed'] ?? array();
$sold = $seen['sold-out-machine']['state'] ?? array();
$cancelled = $seen['cancelled-machine']['state'] ?? array();
$repriced = $seen['repriced-machine']['state'] ?? array();
$issued = 'completed' === ( $purchase['order']['status'] ?? '' ) && 1 === count( $sold['passes'] ?? array() ) && 'active' === $sold['passes'][0]['status'] && ( $purchase['session'] ?? '' ) === $sold['passes'][0]['order_reference'];
$check( 'price-edit', 'The seller saves $30 for the same one-ticket offer through Ticket Setup.', str_contains( $seen['price-edit']['text'] ?? '', 'Tickets saved.' ) && 3000 === ( $repriced['price'] ?? null ) && 1 === ( $repriced['quantity'] ?? null ) && ! empty( $repriced['enabled'] ), array( $seen['price-edit'] ?? null, $repriced ) );
$check( 'going', 'Going persists for this fan and this event.', 'true' === ( $seen['going']['pressed'] ?? '' ) && ! empty( $sold['going'] ) && ! $raw_error( $seen['going']['text'] ?? '' ), array( $seen['going'] ?? null, $sold['going'] ?? null ) );
$checkout = $seen['checkout'] ?? array();
$destination = 'https://checkout.stripe.com/c/pay/' . ( $purchase['session'] ?? '' );
$check( 'checkout', 'The signed-in buyer reaches the local fake Stripe session via the real checkout form.', 200 <= ( $checkout['status'] ?? 0 ) && 300 > $checkout['status'] && ! empty( $purchase['session'] ) && $destination === ( $checkout['url'] ?? '' ) && $f['buyer'] === (int) ( $purchase['order']['customer'] ?? 0 ), array( $checkout, $purchase ) );
$total = (int) round( (float) ( $purchase['order']['total'] ?? 0 ) * 100 );
$stripe_total = 0;
foreach ( $purchase['lines'] ?? array() as $line ) {
	$stripe_total += (int) ( $line['quantity'] ?? 0 ) * (int) ( $line['price_data']['unit_amount'] ?? 0 );
}
$correct_order = $total === $stripe_total && 3000 === (int) ( $purchase['lines'][0]['price_data']['unit_amount'] ?? 0 ) && 'USD' === ( $purchase['order']['currency'] ?? '' );
$checkout_text = $checkout['text'] ?? '';
$clear_action = str_contains( $checkout_text, 'Buy tickets' ) && ! $raw_error( $checkout_text );
$all_in = $price_text( $checkout_text, $total );
$check( 'fees-and-next-step', 'Before leaving the site the buyer sees the Stripe/WooCommerce all-in total and a clear buy action.', ! $total ? null : $correct_order && $clear_action && $all_in, array( $checkout, $purchase ), $correct_order && $clear_action && $total > 3000 && $price_text( $checkout_text, 3000 ) && ! $all_in );
$return = $seen['buyer-return'] ?? array();
$check( 'buyer-return', 'The Stripe return tells the buyer to check their inbox for the pass.', $issued ? ( $same( $return['url'] ?? null, $purchase['return'] ?? null ) && str_contains( $return['text'] ?? '', 'Your tickets are on the way' ) && str_contains( $return['text'] ?? '', 'check your inbox' ) && ! $raw_error( $return['text'] ?? '' ) ) : null, $return );
$check( 'paid-pass-mail', 'Signed completion issues exactly one active paid pass and sends it to the buyer.', $issued && ! empty( $sold['mailed'] ), array( $purchase, $sold, get_site_option( 'ticket_night_loopback_errors', array() ) ) );
$check( 'cancel-sale', 'Venue Settings closes sales and reports a readable result.', ! empty( $cancelled['cancelled'] ) && empty( $cancelled['enabled'] ) && ! empty( $seen['cancel']['text'] ) && ! $raw_error( $seen['cancel']['text'] ), array( $seen['cancel'] ?? null, $cancelled ) );
$refund = $seen['refunded'] ?? array();
$check( 'cancel-refund', 'Cancellation revokes the paid pass and refunds the original order.', $issued && ! empty( $cancelled['cancelled'] ) ? (
	( $purchase['session'] ?? '' ) === ( $refund['session'] ?? null ) && 'refunded' === ( $refund['order']['status'] ?? '' ) && 1 === ( $refund['order']['refunds'] ?? 0 ) && 'revoked' === ( $cancelled['passes'][0]['status'] ?? '' )
) : null, array( $cancelled, $refund ) );

$hosts = array( 'artist' => 'artist.extrachill.com', 'link' => 'extrachill.link' );
foreach ( array( 'initial' => 2000, 'repriced' => 3000, 'sold-out' => 3000, 'cancelled' => 3000 ) as $phase => $minor ) {
	$m = $seen[ "$phase-machine" ] ?? array();
	$event = $m['event'] ?? null;
	$phase_ready = match ( $phase ) {
		'initial' => $minor === ( $m['state']['price'] ?? null ) && ! empty( $m['state']['enabled'] ),
		'repriced' => $minor === ( $repriced['price'] ?? null ),
		'sold-out' => $issued,
		'cancelled' => ! empty( $cancelled['cancelled'] ),
	};
	$open = in_array( $phase, array( 'initial', 'repriced' ), true );
	$check( "$phase-state", 'The phase records persisted state and the canonical event URL.', ! empty( $event ) && ( 'initial' !== $phase || $phase_ready ), $m['state'] ?? null );
	foreach ( array( 'event', 'calendar', 'city', 'venue', 'artist', 'link', 'near' ) as $surface ) {
		$id = "$phase-$surface";
		$r = $seen[ $id ] ?? array();
		$host = $hosts[ $surface ] ?? 'events.extrachill.com';
		$text = $r['text'] ?? '';
		$buy_links = array_values( array_filter( $r['links'] ?? array(), static fn( $a ) => (bool) preg_match( '/\b(?:buy|get) tickets\b|^tickets$/i', $a['text'] ) ) );
		$routes_to_checkout = 'event' === $surface ? (int) ( $r['formEvent'] ?? 0 ) === $f['event'] : (bool) array_filter( $buy_links, static fn( $a ) => $same( $a['url'], $event ) );
		$visible = 200 === ( $r['status'] ?? 0 ) && $host === wp_parse_url( $r['url'] ?? '', PHP_URL_HOST ) && $same( $r['url'] ?? null, $r['responseUrl'] ?? null ) && str_contains( $text, $title ) && ! $raw_error( $text );
		$expected = $open ? $price_text( $text, $minor ) && $routes_to_checkout : ( ! $buy_links && empty( $r['buy'] ) && (bool) preg_match( 'sold-out' === $phase ? '/sold out/i' : '/\bcancell?ed\b/i', $text ) );
		// #2605 / #2614: the show is listed and links to its page, but carries no offer state at all.
		$listing_only = 'event' !== $surface && $visible && $same( $r['eventLink'] ?? null, $event ) && ! $buy_links && empty( $r['buy'] ) && ! preg_match( '/\b(?:USD\s*\d|sold out|cancell?ed)\b|\$\d/i', $text );
		// #2625: the artist profile renders without any Shows section.
		$no_shows_section = 'artist' === $surface && 200 === ( $r['status'] ?? 0 ) && $host === wp_parse_url( $r['url'] ?? '', PHP_URL_HOST ) && ! str_contains( $r['body'] ?? '', $title ) && ! preg_match( '/\b(?:upcoming|past) shows\b/i', $r['body'] ?? '' );
		$pin_match = 'artist' === $surface ? ( $listing_only ? 2614 : ( $no_shows_section ? 2625 : false ) ) : $listing_only;
		if ( 'event' === $surface && 'initial' !== $phase ) {
			// #2626: the warmed page is served unchanged after the offer changed.
			$previous_event = $seen[ ( array( 'repriced' => 'initial', 'sold-out' => 'repriced', 'cancelled' => 'sold-out' )[ $phase ] ) . '-event' ] ?? array();
			$pin_match = 'HIT' === ( $r['cache'] ?? null ) && '' !== $text && ( $previous_event['text'] ?? null ) === $text;
		}
		$check( $id, 'This surface shows the same event with the current price and checkout, or the correct closed state.', ! $r ? false : ( $phase_ready ? $visible && $expected : null ), $r, $pin_match );
		if ( 'initial' !== $phase ) {
			$previous_phase = array( 'repriced' => 'initial', 'sold-out' => 'repriced', 'cancelled' => 'sold-out' )[ $phase ];
			$previous = $seen[ "$previous_phase-$surface" ] ?? array();
			$previous_text = $previous['text'] ?? '';
			$had_previous_offer = 'sold-out' === $previous_phase ? (bool) preg_match( '/sold out/i', $previous_text ) : $price_text( $previous_text, 'initial' === $previous_phase ? 2000 : 3000 );
			$stale = 'HIT' === ( $r['cache'] ?? null ) && $previous_text === $text && ! $expected;
			$cache_ready = $phase_ready && $visible && $had_previous_offer && 'HIT' === ( $previous['cache'] ?? null );
			$check( "$id-cache", 'A warmed anonymous page must not retain stale ticket copy after a mutation.', $cache_ready ? ! $stale : null, array( 'previous' => $previous['text'] ?? null, 'current' => $text, 'previousHeader' => $previous['cache'] ?? null, 'header' => $r['cache'] ?? null ), $cache_ready && $stale );
		}
	}
	$p = $m['partner'] ?? array();
	$ticket = $p['ticket'] ?? array();
	$partner_ok = $open ? ( 'checkout' === ( $ticket['kind'] ?? '' ) && $same( $ticket['url'] ?? null, $event ) && $price_text( $p['price'] ?? '', $minor ) ) : (
		'none' === ( $ticket['kind'] ?? '' ) && empty( $ticket['url'] ) && ( 'sold-out' === $phase ? (bool) preg_match( '/sold out/i', $ticket['label'] ?? '' ) : 'EventCancelled' === ( $p['status'] ?? '' ) )
	);
	$partner_identity = 200 === ( $m['feedStatus'] ?? 0 ) && $same( $m['feedVenue'] ?? null, $m['venue'] ?? null ) && $f['event'] === ( $p['id'] ?? null ) && $title === ( $p['title'] ?? '' ) && $same( $p['url'] ?? null, $event );
	$check( "$phase-partner", 'The venue partner feed delivers the same event and current offer state.', ! $m ? false : ( $phase_ready ? $partner_identity && $partner_ok : null ), $p, 'cancelled' === $phase && $partner_identity && 'EventScheduled' === ( $p['status'] ?? '' ) );
	$e = $seen[ "$phase-event" ] ?? array();
	$entity = $e['entities'][0] ?? array();
	$offer = $entity['offers'] ?? array();
	$schema_ok = 'cancelled' === $phase ? 'https://schema.org/EventCancelled' === ( $entity['eventStatus'] ?? '' ) : (
		isset( $offer['price'] ) && (int) round( 100 * (float) $offer['price'] ) === $minor && 'USD' === ( $offer['priceCurrency'] ?? '' )
		&& $same( $offer['url'] ?? null, $event ) && ( $open ? 'https://schema.org/InStock' : 'https://schema.org/SoldOut' ) === ( $offer['availability'] ?? '' )
	);
	// #2626 evidence: the page came from a warm cache HIT and still carries the previous phase's offer.
	$stale_schema_offer = 'HIT' === ( $e['cache'] ?? null ) && isset( $offer['price'] ) && (
		( 'repriced' === $phase && 2000 === (int) round( 100 * (float) $offer['price'] ) )
		|| ( 'sold-out' === $phase && 'https://schema.org/InStock' === ( $offer['availability'] ?? '' ) )
	);
	$check( "$phase-schema", 'Event JSON-LD gives the current price, currency, availability and checkout URL, or EventCancelled.', $phase_ready ? $schema_ok : null, $entity, 'cancelled' === $phase ? 'https://schema.org/EventScheduled' === ( $entity['eventStatus'] ?? '' ) : $stale_schema_offer );
	$check( "$phase-sitemap", 'The upcoming event sitemap points to the same canonical show.', 200 === ( $m['sitemapStatus'] ?? 0 ) && $same( $m['sitemapURL'] ?? null, $event ), $m['sitemapURL'] ?? null );
	$og = $e['og'] ?? array();
	$check( "$phase-share", 'The share card has the correct title, canonical URL and a loadable image.', str_contains( $og['og:title'] ?? '', $title ) && $same( $og['og:url'] ?? null, $event ) && true === ( $e['image'] ?? null ), $og );
	$share_copy = ( $og['og:title'] ?? '' ) . ' ' . ( $og['og:description'] ?? '' );
	$share_state = $open ? $price_text( $share_copy, $minor ) : (bool) preg_match( 'sold-out' === $phase ? '/sold out/i' : '/\bcancell?ed\b/i', $share_copy );
	$check( "$phase-share-state", 'Share metadata reflects the current ticket price or closed state.', $phase_ready ? $share_state : null, $og, str_contains( $og['og:title'] ?? '', $title ) && $same( $og['og:url'] ?? null, $event ) && ! preg_match( '/\$\d|\b(?:USD\s*\d|sold out|cancell?ed)\b/i', $share_copy ) );
}
$my = $seen['my-shows'] ?? array();
$check( 'my-shows-dedup', 'The buyer with a paid pass and Going sees exactly one show in My Shows.', $issued && ! empty( $sold['going'] ) ? 1 === ( $my['count'] ?? 0 ) : null, $my );
$pass = $seen['pass'] ?? array();
$account = $seen['account'] ?? array();
$pass_event = $seen['pass-to-event'] ?? array();
$event = $seen['sold-out-machine']['event'] ?? null;
$has_link = static fn( $links, $url ) => (bool) array_filter( $links, static fn( $link ) => $same( $link['url'], $url ) );
$check( 'account-to-pass-to-show', 'Shop account links to the correct event and its active pass on Events; the pass links back.', $issued ? (
	'shop.extrachill.com' === wp_parse_url( $account['url'] ?? '', PHP_URL_HOST ) && $has_link( $account['links'] ?? array(), $event )
	&& 'events.extrachill.com' === wp_parse_url( $pass['url'] ?? '', PHP_URL_HOST ) && $sold['passes'][0]['code'] === ( $pass['code'] ?? '' ) && $has_link( $pass['links'] ?? array(), $event )
	&& 200 === ( $pass_event['status'] ?? 0 ) && $same( $pass_event['url'] ?? null, $event )
) : null, array( $account, $pass, $pass_event ) );
foreach ( array( 'artist', 'venue' ) as $target ) {
	$link = $seen[ "show-to-$target" ] ?? array();
	$expected = 'artist' === $target ? ( $seen['initial-artist']['url'] ?? null ) : ( $seen['initial-machine']['venue'] ?? null );
	// Campaign tracking parameters do not change the page reached; any other query does.
	$landed = isset( $link['url'] ) ? remove_query_arg( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ), $link['url'] ) : null;
	$check( "show-to-$target", 'The event links to the canonical ' . $target . ' page and the link resolves.', 200 === ( $link['status'] ?? 0 ) && $same( $landed, $expected ) && ! empty( $link['title'] ), $link );
}
$counts = array_count_values( array_column( $results, 'outcome' ) );
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( wp_json_encode( array(
	'schema' => 'extrachill-network/journey-result/ticket-web/v1', 'results' => $results, 'regressions' => $regressions, 'unpin' => $unpin,
	'passed' => $counts['pass'] ?? 0, 'findings' => $counts['finding'] ?? 0, 'skipped' => $counts['skip'] ?? 0,
) ) ) );

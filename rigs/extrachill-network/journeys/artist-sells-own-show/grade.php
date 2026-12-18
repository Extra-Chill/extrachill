<?php
/** Judge only reached cases; a missing observation cannot match a product pin. */
$fixture = get_site_option( 'artist_show_fixture', array() );
if ( empty( $fixture['control_event'] ) ) {
	throw new RuntimeException( 'Artist show seed did not complete.' );
}
$seen = get_site_option( 'artist_show_browser', array() );
$submission = get_site_option( 'artist_show_submission', array() );
// Known product findings: a pin only matches its own symptom (signature).
$known_findings = array();
// Prerequisites, used only to attribute a skip to the case that blocked it.
$requires = array(
	'public-phone-link-page' => array( 'artist-onboarding' ), 'artist-payouts' => array( 'artist-onboarding' ), 'payout-setup-copy' => array( 'artist-onboarding' ),
	'show-submission' => array( 'artist-onboarding' ), 'artist-seller-picker' => array( 'artist-payouts' ), 'editorial-review' => array( 'show-submission' ),
	'own-show-setup' => array( 'editorial-review', 'artist-payouts' ),
	'discovery-event-page' => array( 'own-show-setup' ), 'discovery-artist-profile' => array( 'own-show-setup' ), 'discovery-link-page' => array( 'own-show-setup' ),
	'phone-checkout' => array( 'own-show-setup' ), 'artist-sales-and-door' => array( 'phone-checkout' ), 'bandmate-access' => array( 'own-show-setup' ),
);
$results = $regressions = $unpin = array();
$blocker = static function ( string $id ) use ( &$results, $requires ): string {
	$by_id = array_column( $results, null, 'id' );
	$roots = array();
	foreach ( $requires[ $id ] ?? array() as $prerequisite ) {
		$result = $by_id[ $prerequisite ] ?? null;
		if ( ! $result || 'pass' === $result['outcome'] ) {
			continue;
		}
		$roots[] = 'skip' === $result['outcome'] ? $result['blocked_by'] : $prerequisite . ( $result['pinned_issue'] ? ' (known finding ' . $result['pinned_issue'] . ')' : ' (unpinned finding)' );
	}
	return $roots ? implode( ' and ', array_unique( $roots ) ) : 'an unmet prerequisite';
};
$check = static function ( string $id, string $task, ?bool $ok, $evidence, bool $matches_pin = false, ?string $gap = null ) use ( &$results, &$regressions, &$unpin, $known_findings, $blocker ) {
	$outcome = null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' );
	$issue = $known_findings[ $id ] ?? null;
	$pin = $issue && ( $ok || $matches_pin ) ? "https://github.com/Extra-Chill/extrachill/issues/$issue" : null;
	if ( 'finding' === $outcome && ! $pin ) {
		$regressions[] = $id;
	} elseif ( $ok && $pin ) {
		$unpin[] = $id;
	}
	$blocked_by = null === $ok ? ( $gap ?? $blocker( $id ) ) : null;
	$results[] = array( 'id' => $id, 'task' => $task, 'outcome' => $outcome, 'blocked_by' => $blocked_by, 'detail' => null === $ok ? 'Blocked by ' . $blocked_by . '.' : ( $ok ? '' : $task . ' Observed: ' . substr( wp_json_encode( $evidence ), 0, 400 ) ), 'evidence' => $evidence, 'pinned_issue' => $pin );
};
$page = static fn( string $label ): array => (array) ( $seen[ $label ]['value'] ?? array() );
$text = static fn( string $label ): string => (string) ( $seen[ $label ]['value']['text'] ?? '' );
$actor = static fn( string $label ): int => (int) ( $seen[ $label ]['actor'] ?? -1 );
$clean = static fn( string $text ): bool => '' !== trim( $text ) && ! preg_match( '/\{"(?:code|message)"|\b(?:rest_|ticket_seller_|wp_error|fatal error)/i', $text );

// The rig serves every host over http while CLI-side helpers build the
// production https URL. Compare the page identity (host and path), not the
// transport scheme.
$same_page = static function ( string $a, string $b ): bool {
	$key = static fn( string $url ) => strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	return '' !== $a && '' !== $b && '' !== (string) wp_parse_url( $a, PHP_URL_HOST ) && $key( $a ) === $key( $b );
};
$user = get_user_by( 'email', ARTIST_SHOW_EMAIL );
$user_id = $user ? $user->ID : 0;
$artist_ids = $user_id ? ec_get_artists_for_user( $user_id ) : array();
$artist = count( $artist_ids ) === 1 ? (int) reset( $artist_ids ) : 0;
$link_id = $artist ? (int) ec_users_get_artist_link_page_id( $artist ) : 0;
$link = $link_id && function_exists( 'ec_get_link_page_public_url' ) ? ec_get_link_page_public_url( $link_id ) : '';
$stored_links = $link_id ? ec_with_link_page_storage_blog( static fn() => get_post_meta( $link_id, '_link_page_links', true ) ) : array();
$music_url = 'https://farsignaltour.bandcamp.com';
$music_saved = false;
foreach ( (array) $stored_links as $section ) {
	foreach ( (array) ( $section['links'] ?? array() ) as $entry ) {
		$music_saved = $music_saved || ( 'Listen to Far Signal Tour' === ( $entry['link_text'] ?? '' ) && $music_url === untrailingslashit( $entry['link_url'] ?? '' ) );
	}
}
$editor = $seen['link-editor'] ?? array();
$check( 'artist-onboarding', 'A new artist saves their music link on a Link Page owned by their new artist profile.', $artist > 0 && $link_id > 0 && $music_saved && $user_id === ( $editor['actor'] ?? null ) && 'extrachill.link' === wp_parse_url( $link, PHP_URL_HOST ) && $same_page( $link, (string) ( $editor['value']['link'] ?? '' ) ), array( 'user' => $user_id, 'artist' => $artist, 'link_page' => $link_id, 'link' => $link, 'music_saved' => $music_saved, 'editor' => $editor ) );
$phone = $seen['phone-link'] ?? array();
$check( 'public-phone-link-page', 'An anonymous phone visitor can open the public Link Page and see the saved music link.', $music_saved ? (
	0 === ( $phone['actor'] ?? null ) && ( $phone['value']['width'] ?? 0 ) > 0 && ( $phone['value']['width'] ?? 0 ) <= 400
	&& $same_page( $link, (string) ( $phone['value']['url'] ?? '' ) )
	&& $music_url === untrailingslashit( $phone['value']['link'] ?? '' )
) : null, $phone );

switch_to_blog( $fixture['sites']['shop.extrachill.com'] );
$record = get_option( 'extrachill_shop_stripe_seller_artist:' . $artist, array() );
$stripe = get_option( 'ticket_night_stripe_calls', array() );
$reverse = get_option( 'extrachill_shop_stripe_account_' . hash( 'sha256', ARTIST_SHOW_ACCOUNT ) );
$webhook = (int) get_option( 'artist_show_webhook_status' );
restore_current_blog();
$creates = array_values( array_filter( $stripe, static fn( $call ) => 'POST /v1/accounts' === $call['call'] ) );
$links = array_values( array_filter( $stripe, static fn( $call ) => 'POST /v1/account_links' === $call['call'] ) );
$ready = $seen['payout-ready'] ?? array();
$payout_ok = $artist && (
	1 === count( $creates ) && 'artist:' . $artist === ( $creates[0]['params']['metadata']['artist_reference'] ?? '' )
	&& 1 === count( $links ) && ARTIST_SHOW_ACCOUNT === ( $links[0]['params']['account'] ?? '' )
	&& 200 <= $webhook && 300 > $webhook && ARTIST_SHOW_ACCOUNT === ( $record['account_id'] ?? '' )
	&& ! empty( $record['onboarding_complete'] ) && 'artist' === ( $reverse['type'] ?? '' ) && $artist === (int) ( $reverse['id'] ?? 0 )
	&& $user_id === ( $ready['actor'] ?? null ) && preg_match( '/Can receive payments:\s*yes/i', $ready['value'] ?? '' )
);
$check( 'artist-payouts', 'Shop shows that payouts are ready after account creation and the signed update for this artist.', $artist ? $payout_ok : null, array( 'calls' => array_column( $stripe, 'call' ), 'webhook' => $webhook, 'record' => $record, 'browser' => $ready ) );
$start = $seen['payout-start'] ?? array();
$check( 'payout-setup-copy', 'Before connecting, the artist sees a clear next step.', $artist ? ( $user_id === ( $start['actor'] ?? null ) && str_contains( $start['value'] ?? '', 'Connect payouts' ) ) : null, $start );

switch_to_blog( $fixture['sites']['events.extrachill.com'] );
global $wpdb;
$job_id = (int) ( $submission['job_id'] ?? 0 );
$job_status = null;
if ( $job_id ) {
	foreach ( array_unique( array( $wpdb->prefix . 'datamachine_jobs', $wpdb->base_prefix . 'datamachine_jobs' ) ) as $table ) {
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			$job_status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE job_id = %d AND engine_data LIKE %s', $table, $job_id, '%' . $wpdb->esc_like( ARTIST_SHOW_TITLE ) . '%' ) );
			if ( $job_status ) {
				break;
			}
		}
	}
}
$event_ids = get_posts( array( 'post_type' => 'data_machine_events', 'title' => ARTIST_SHOW_TITLE, 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => 1 ) );
$event = (int) ( $event_ids[0] ?? 0 );
restore_current_blog();
$mail = array_filter( get_site_option( 'ticket_night_mail', array() ), static fn( $item ) => in_array( ARTIST_SHOW_EMAIL, (array) $item['to'], true ) && str_contains( $item['message'], ARTIST_SHOW_TITLE ) );
$receipt = $seen['submission'] ?? array();
$check( 'show-submission', 'The authenticated artist submits at the DIY venue and sees a plain-language review message backed by a workflow job and receipt email.', $artist ? (
	$user_id === ( $receipt['actor'] ?? null ) && $user_id === (int) ( $submission['user_id'] ?? 0 ) && ! empty( $submission['authenticated'] )
	&& $fixture['venue'] === (int) ( $submission['venue_term_id'] ?? 0 ) && $fixture['date'] === ( $submission['event_date'] ?? '' )
	&& (bool) $job_status && (bool) $mail
	&& preg_match( '/thanks.*review/i', $receipt['value'] ?? '' ) && ! preg_match( '/[{}]|\b\w+_\w+\b/', $receipt['value'] ?? '' )
) : null, array( 'submission' => $submission, 'job_status' => $job_status, 'mail_count' => count( $mail ), 'browser' => $receipt ) );

$control = $seen['control-seller-picker'] ?? array();
$options = array_column( $control['value']['options'] ?? array(), 'value' );
$picker_loaded = 1 === ( $control['actor'] ?? null ) && (int) $fixture['control_event'] === (int) ( $control['value']['event'] ?? 0 ) && str_contains( $control['value']['url'] ?? '', '/guest-list/tickets/' ) && in_array( '', $options, true );
$has_artist_option = in_array( 'artist:' . $artist, $options, true );
// Without a payout-ready artist there is nothing the picker should offer yet,
// so the case cannot be judged. A screen that fails to load is still a finding.
$check( 'artist-seller-picker', 'The authorized ticket setup screen offers the connected artist as a seller.', $payout_ok ? $picker_loaded && $has_artist_option : null, $payout_ok ? $control : array( 'blocked_by' => 'artist-payouts', 'browser' => $control ) );
$own_picker = $seen['own-seller-picker'] ?? array();
$own_options = array_column( $own_picker['value']['options'] ?? array(), 'value' );

// Editorial review: staff publish the artist's pending submission in the editor.
$workflow = get_site_option( 'artist_show_workflow', array() );
switch_to_blog( $fixture['sites']['events.extrachill.com'] );
$show = artist_show_event();
$show_id = $show ? (int) $show->ID : 0;
$submitted_by = $show_id ? (int) get_post_meta( $show_id, '_datamachine_submitted_by', true ) : 0;
$offer = $show_id ? get_post_meta( $show_id, '_extrachill_ticket_offer', true ) : array();
$show_slug = $show ? $show->post_name : '';
$passes = $show_id ? $wpdb->get_results( $wpdb->prepare( 'SELECT code, status, order_reference, guest_name FROM %i WHERE event_id = %d AND order_reference != %s', $wpdb->prefix . 'ec_event_rsvp_passes', $show_id, '' ), ARRAY_A ) : array();
restore_current_blog();
$job_failure = array_filter( array_merge( array(), ...array_values( array_map( 'array_values', (array) ( $workflow['logs'] ?? array() ) ) ) ), static fn( $line ) => str_contains( (string) $line, 'Identity-backed post upserts require transactional InnoDB storage.' ) );
// Data Machine releases before Extra-Chill/data-machine#4457 refuse identity-backed
// upserts on SQLite, the rig's only database. When that exact refusal is why no
// show exists, review cannot be exercised here: a sandbox gap, not a pass.
$sqlite_gap = ! $show && $job_failure && 'failed' === ( $workflow['job']['status'] ?? '' );
$reviewed = $show && 'publish' === $show->post_status && (int) $show->post_author === $user_id && $submitted_by === $user_id
	&& ( $fixture['reviewer'] === $actor( 'published' ) || 'publish' === ( $workflow['show']['status'] ?? '' ) );
$check( 'editorial-review', 'Staff publish the artist’s submitted show from the real editor; it stays the artist’s show.', ! empty( $workflow['job_id'] ) && ! $sqlite_gap ? $reviewed : null, array( 'workflow' => $workflow, 'post_status' => $show->post_status ?? null, 'author' => $show ? (int) $show->post_author : null, 'submitted_by' => $submitted_by, 'review_screen' => $seen['review-screen']['show'] ?? null, 'published' => $seen['published'] ?? null ), false, $sqlite_gap ? 'a sandbox gap: this Data Machine release refuses identity-backed event upserts on SQLite (fixed by Extra-Chill/data-machine#4457), so the submitted show is never created here' : null );

$own_page = $page( 'own-show-page' );
$setup_button = (bool) array_filter( (array) ( $own_page['links'] ?? array() ), static fn( $l ) => 'Set up tickets' === ( $l['text'] ?? '' ) && str_contains( (string) ( $l['url'] ?? '' ), '/guest-list/tickets' ) );
$saved = $seen['tickets-saved']['show']['offer'] ?? array();
$saved_types = array_values( (array) ( $saved['ticket_types'] ?? array() ) );
$own_setup = $user_id === $actor( 'own-show-page' ) && $setup_button
	&& $user_id === ( $own_picker['actor'] ?? null ) && $show_id === (int) ( $own_picker['value']['event'] ?? 0 ) && in_array( 'artist:' . $artist, $own_options, true )
	&& $user_id === $actor( 'tickets-saved' ) && str_contains( $text( 'tickets-saved' ), 'Tickets saved' ) && $clean( $text( 'tickets-saved' ) )
	&& ! empty( $saved['tickets_enabled'] ) && 'artist' === ( $saved['ticket_seller']['type'] ?? '' ) && $artist === (int) ( $saved['ticket_seller']['id'] ?? 0 )
	&& 1500 === (int) ( $saved_types[0]['price_minor'] ?? 0 ) && 50 === (int) ( $saved['ticket_quantity'] ?? 0 );
$check( 'own-show-setup', 'From their published show, the artist opens Set up tickets, picks their artist profile as the seller and saves a priced offer.', $reviewed && $payout_ok ? $own_setup : null, array( 'button' => $setup_button, 'page' => $own_page['url'] ?? null, 'options' => $own_picker['value']['options'] ?? null, 'saved' => $saved, 'screen' => $text( 'tickets-saved' ) ) );

// Discovery: a priced ticket call to action that leads to this show.
$cta = static function ( array $value ) use ( $show_slug ): array {
	return array_values( array_filter( (array) ( $value['links'] ?? array() ), static fn( $l ) => '' !== $show_slug && str_contains( (string) ( $l['url'] ?? '' ), $show_slug ) && preg_match( '/ticket/i', (string) ( $l['text'] ?? '' ) ) ) );
};
$listed = static fn( array $value ): bool => str_contains( (string) ( $value['text'] ?? '' ), ARTIST_SHOW_TITLE );
$events_listing = $page( 'discover-events-listing' );
$check( 'discovery-event-page', 'The venue’s Events listing shows the artist’s show with a ticket button, and the show page offers the price.', $own_setup ? ( 0 === $actor( 'discover-events-listing' ) && $listed( $events_listing ) && (bool) $cta( $events_listing ) && str_contains( $text( 'buyer-offer' ), '15.00' ) ) : null, array( 'listing' => $events_listing, 'offer' => $text( 'buyer-offer' ) ) );
$profile = $page( 'discover-artist-profile' );
$check( 'discovery-artist-profile', 'The artist profile lists the show with a ticket button.', $own_setup ? ( 0 === $actor( 'discover-artist-profile' ) && $listed( $profile ) && (bool) $cta( $profile ) ) : null, $profile + array( 'shows_section' => $seen['discover-artist-profile']['profile_shows'] ?? null ) );
$link_page = $page( 'discover-link-page' );
$layout = $page( 'link-layout' );
$shows_on = in_array( true, array_map( static fn( $row ) => str_contains( (string) ( $row['label'] ?? '' ), 'Upcoming Shows' ) && ! empty( $row['on'] ), (array) ( $layout['switches'] ?? array() ) ), true );
$check( 'discovery-link-page', 'The artist turns on Upcoming Shows in the Link Page editor, and the Link Page shows this show with a ticket button.', $own_setup ? ( $user_id === $actor( 'link-layout' ) && $shows_on && 0 === $actor( 'discover-link-page' ) && $listed( $link_page ) && (bool) $cta( $link_page ) ) : null, array( 'editor' => $layout, 'public' => $link_page ) );

// Phone checkout: one paid order for this show, sold by the artist's account.
switch_to_blog( $fixture['sites']['shop.extrachill.com'] );
$sessions = array_filter( get_option( 'ticket_night_sessions', array() ), static fn( $s ) => $show_id && (int) ( $s['metadata']['event_id'] ?? 0 ) === $show_id );
$session = $sessions ? end( $sessions ) : array();
$order_id = (int) ( $session['metadata']['order_id'] ?? 0 );
$order = $order_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT status, total_amount FROM %i WHERE id = %d', $wpdb->prefix . 'wc_orders', $order_id ), ARRAY_A ) : null;
// Without HPOS tables the order is a shop_order post.
if ( $order_id && ! $order && 'shop_order' === get_post_type( $order_id ) ) {
	$order = array( 'status' => get_post_status( $order_id ), 'total_amount' => get_post_meta( $order_id, '_order_total', true ) );
}
$order_accounts = $order_id ? $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE order_id = %d AND meta_key = %s', $wpdb->prefix . 'wc_orders_meta', $order_id, '_extrachill_checkout_sessions' ) ) : null;
$order_accounts = $order_accounts ? maybe_unserialize( $order_accounts ) : ( $order_id ? get_post_meta( $order_id, '_extrachill_checkout_sessions', true ) : array() );
$order_accounts = is_array( $order_accounts ) ? $order_accounts : array();
$payment_webhook = $session ? (int) get_option( 'artist_show_payment_' . $session['id'] ) : 0;
restore_current_blog();
$lines = (array) ( $session['line_items'] ?? array() );
$subtotal = 0;
$total_minor = 0;
foreach ( $lines as $index => $line ) {
	$amount = (int) $line['quantity'] * (int) $line['price_data']['unit_amount'];
	$total_minor += $amount;
	$subtotal += 0 === $index ? $amount : 0;
}
$app_fee = (int) ( $session['payment_intent_data']['application_fee_amount'] ?? 0 );
$pass = array_values( array_filter( $passes, static fn( $p ) => ( $session['id'] ?? '' ) === $p['order_reference'] ) );
$total = number_format( $total_minor / 100, 2, '.', '' );
$paid = $session && 'artist' === ( $session['metadata']['seller_type'] ?? '' ) && $artist === (int) ( $session['metadata']['seller_id'] ?? 0 )
	&& ARTIST_SHOW_ACCOUNT === ( $order_accounts[ $session['id'] ] ?? '' ) && 'paid' === ( $session['payment_status'] ?? '' )
	&& 200 <= $payment_webhook && 300 > $payment_webhook && in_array( $order['status'] ?? '', array( 'wc-processing', 'wc-completed' ), true )
	&& 2 === (int) ( $lines[0]['quantity'] ?? 0 ) && 1500 === (int) ( $lines[0]['price_data']['unit_amount'] ?? 0 ) && 3000 === $subtotal
	&& abs( (float) ( $order['total_amount'] ?? 0 ) * 100 - $total_minor ) < 1 && 2 === count( $pass )
	// The ticket-night worked example: $1 a ticket to Extra Chill, and the buyer's
	// service fee covers that plus card processing on the whole charge.
	&& 200 === $app_fee && 327 === (int) ( $lines[1]['price_data']['unit_amount'] ?? 0 );
$check( 'phone-checkout', 'A fan on a phone sees the all-in price, pays once, and the money goes to the artist’s account with the platform fee taken.', $own_setup ? ( $paid && 0 === $actor( 'buyer-total' ) && str_contains( $text( 'buyer-total' ), "Total including fees: $total" ) && str_contains( $text( 'buyer-return' ), 'Your tickets are on the way' ) ) : null, array( 'session' => array_intersect_key( $session, array_flip( array( 'id', 'metadata', 'line_items', 'payment_intent_data', 'payment_status' ) ) ), 'order' => $order, 'accounts' => $order_accounts, 'webhook' => $payment_webhook, 'passes' => $pass, 'total' => $text( 'buyer-total' ), 'return' => $text( 'buyer-return' ) ) );

// Sales and the door (extrachill#2671): from Manage Artist the artist reaches
// their ticket sales (buyer and Shop's totals), then the show's door list,
// where the buyer is listed for check-in. Shop Orders points to the sales.
$buyer_mail = $pass && (bool) array_filter( get_site_option( 'ticket_night_mail', array() ), static fn( $m ) => in_array( 'phone-fan@example.test', (array) $m['to'], true ) && str_contains( $m['message'], $pass[0]['code'] ) );
$door = $text( 'artist-door' );
$on_door = $user_id === $actor( 'artist-door' ) && str_contains( $door, 'Phone Fan' ) && ! str_contains( $door, 'Lost your tickets?' );
$sales = $text( 'artist-ticket-sales' );
$sales_totals = 'Buyers paid: $' . $total . ' · Extra Chill fees: $' . number_format( $app_fee / 100, 2, '.', '' );
$sale_seen = $user_id === $actor( 'artist-ticket-sales' ) && str_contains( (string) ( $page( 'artist-ticket-sales' )['url'] ?? '' ), '/ticket-sales/' )
	&& str_contains( $sales, 'Phone Fan' ) && str_contains( $sales, $sales_totals );
$orders_point_to_sales = (bool) array_filter( (array) ( $page( 'artist-shop-orders' )['links'] ?? array() ), static fn( $l ) => 'Ticket sales' === ( $l['text'] ?? '' ) && str_contains( (string) ( $l['url'] ?? '' ), '/ticket-sales/?artist=' . $artist ) );
$check( 'artist-sales-and-door', 'The buyer gets their passes by mail; the artist sees the buyer and totals on their ticket sales, the buyer on the show’s door list, and Shop Orders points to ticket sales.', $paid ? ( $buyer_mail && $on_door && $sale_seen && $orders_point_to_sales ) : null, array( 'buyer_mail' => $buyer_mail, 'door' => array( 'actor' => $actor( 'artist-door' ), 'url' => $page( 'artist-door' )['url'] ?? null, 'text' => substr( $door, 0, 600 ) ), 'sales' => array( 'actor' => $actor( 'artist-ticket-sales' ), 'url' => $page( 'artist-ticket-sales' )['url'] ?? null, 'want' => $sales_totals, 'text' => substr( $sales, 0, 900 ) ), 'shop_orders' => substr( $text( 'artist-shop-orders' ), 0, 600 ), 'orders_point_to_sales' => $orders_point_to_sales ) );

// Bandmate: joins through the artist's invite, sees the show, not the money.
$bandmate = (int) ( $fixture['bandmate'] ?? 0 );
$joined = $bandmate && $artist && in_array( $artist, array_map( 'intval', (array) ec_get_artists_for_user( $bandmate ) ), true );
$money = $text( 'bandmate-money' );
$money_visible = (bool) preg_match( '/Can receive payments|payout dashboard|Status:\s*(?:connected|active|restricted)/i', $money . ' ' . $text( 'bandmate-door' ) );
// Selling as the artist (extrachill#2672): the bandmate's own show's seller list
// does not offer the artist, the ticket ability refuses both direct attempts,
// and neither offer changed.
$bandmate_picker = $seen['bandmate-seller-picker'] ?? array();
$bandmate_options = array_column( $bandmate_picker['value']['options'] ?? array(), 'value' );
$attempts = $seen['bandmate-sell-as-artist'] ?? array();
switch_to_blog( $fixture['sites']['events.extrachill.com'] );
$bandmate_offer = get_post_meta( (int) ( $fixture['bandmate_event'] ?? 0 ), '_extrachill_ticket_offer', true );
$artist_offer = $show_id ? get_post_meta( $show_id, '_extrachill_ticket_offer', true ) : array();
restore_current_blog();
$artist_types = array_values( (array) ( $artist_offer['ticket_types'] ?? array() ) );
$refused = static fn( $attempt ): bool => 403 === (int) ( $attempt['status'] ?? 0 );
$sell_as_artist_refused = $bandmate === ( $bandmate_picker['actor'] ?? null ) && ! in_array( 'artist:' . $artist, $bandmate_options, true )
	&& $bandmate === ( $attempts['actor'] ?? null ) && $artist === (int) ( $attempts['value']['targets']['artist'] ?? 0 )
	&& $refused( $attempts['value']['own_show'] ?? null ) && $refused( $attempts['value']['artist_show'] ?? null )
	&& 'artist' !== ( $bandmate_offer['ticket_seller']['type'] ?? '' )
	&& 'artist' === ( $artist_offer['ticket_seller']['type'] ?? '' ) && 1500 === (int) ( $artist_types[0]['price_minor'] ?? 0 );
$check( 'bandmate-access', 'A bandmate the artist invites can see the show but not the artist’s payouts or sales, and cannot sell tickets as the artist.', $own_setup ? ( $joined && $bandmate === $actor( 'bandmate-show' ) && $listed( $page( 'bandmate-show' ) ) && $bandmate === $actor( 'bandmate-money' ) && ! $money_visible && $sell_as_artist_refused ) : null, array( 'invited' => substr( $text( 'bandmate-invited' ), 0, 400 ), 'accepted' => $page( 'bandmate-accepted' )['url'] ?? null, 'joined' => $joined, 'money_screen' => substr( $money, 0, 600 ), 'door' => substr( $text( 'bandmate-door' ), 0, 300 ), 'seller_options' => $bandmate_picker['value']['options'] ?? null, 'setup_screen' => substr( (string) ( $bandmate_picker['value']['text'] ?? '' ), 0, 300 ), 'attempts' => $attempts['value'] ?? null, 'bandmate_offer_seller' => $bandmate_offer['ticket_seller'] ?? null, 'artist_offer_seller' => $artist_offer['ticket_seller'] ?? null ) );
$counts = array_count_values( array_column( $results, 'outcome' ) );
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( wp_json_encode( array(
	'schema' => 'extrachill-network/journey-result/artist-sells-own-show/v1', 'results' => $results,
	'regressions' => $regressions, 'unpin' => $unpin, 'passed' => $counts['pass'] ?? 0,
	'findings' => $counts['finding'] ?? 0, 'skipped' => $counts['skip'] ?? 0,
	'loopback_errors' => get_site_option( 'ticket_night_loopback_errors', array() ),
) ) ) );

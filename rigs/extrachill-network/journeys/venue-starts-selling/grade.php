<?php
/** Judge UI observations against current DB state, checkpoints and fake provider activity. */
$fixture = get_site_option( 'venue_selling_fixture' );
$seen = get_site_option( 'venue_selling_browser', array() );
$known_findings = array( 'payout-entry' => 2602, 'zero-price' => 2602, 'sales-summary' => 2612, 'disable-with-sales' => 2613 );
$results = $regressions = $unpin = array();
// Prerequisites, used only to attribute a skip to the case that blocked it.
$requires = array(
	'claim' => array( 'signup' ), 'approval' => array( 'claim' ), 'owner-access' => array( 'approval' ), 'payout-entry' => array( 'owner-access' ),
	'connect' => array( 'payout-entry' ), 'submit-show' => array( 'signup' ), 'publish-show' => array( 'submit-show' ),
	'zero-price' => array( 'publish-show', 'connect' ), 'negative-price' => array( 'publish-show', 'connect' ), 'zero-quantity' => array( 'publish-show', 'connect' ), 'configure' => array( 'publish-show', 'connect' ),
	'buyer-zero-quantity' => array( 'configure' ), 'door-purchase' => array( 'configure' ), 'refund-purchase' => array( 'configure' ),
	'sales-summary' => array( 'door-purchase', 'refund-purchase' ), 'disable-with-sales' => array( 'door-purchase', 'refund-purchase' ), 'price-edit' => array( 'door-purchase', 'refund-purchase' ),
	'phone-check-in' => array( 'door-purchase' ), 'refund' => array( 'refund-purchase' ), 'member-finances' => array( 'approval' ),
);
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
$check = static function ( string $id, string $task, ?bool $ok, $evidence = null, bool $signature = false, ?string $gap = null ) use ( &$results, &$regressions, &$unpin, $known_findings, $blocker ) {
	$issue = $known_findings[ $id ] ?? null;
	$outcome = null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' );
	$pin = $issue && ( $signature || $ok ) ? "https://github.com/Extra-Chill/extrachill/issues/$issue" : null;
	if ( false === $ok && ! $pin ) {
		$regressions[] = $id;
	}
	if ( $ok && $pin ) {
		$unpin[] = $id;
	}
	$blocked_by = null === $ok ? ( $gap ?? $blocker( $id ) ) : null;
	$results[] = array( 'id' => $id, 'task' => $task, 'outcome' => $outcome, 'pinned_issue' => $pin, 'blocked_by' => $blocked_by, 'detail' => null === $ok ? 'Blocked by ' . $blocked_by . '.' : ( $ok ? '' : $task . ' Observed: ' . substr( wp_json_encode( $evidence ), 0, 400 ) ), 'evidence' => $evidence );
};
$text = static fn( string $label ): string => $seen[ $label ]['value']['text'] ?? '';
$actor = static fn( string $label ): int => (int) ( $seen[ $label ]['user'] ?? -1 );
$clean = static fn( string $text ): bool => '' !== trim( $text ) && ! preg_match( '/\{"(?:code|message)"|\b(?:rest_|ticket_seller_|wp_error|fatal error)/i', $text );
$owner = (int) email_exists( $fixture['email'] );
$venue = $fixture['venue'];
global $wpdb;
switch_to_blog( $fixture['events'] );
require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';
$show = venue_selling_show( $fixture );
$venue_linked = $show && has_term( $venue, 'venue', $show );
$submission = get_site_option( 'venue_selling_submission', array() );
$job = null;
foreach ( array_unique( array( $wpdb->prefix . 'datamachine_jobs', $wpdb->base_prefix . 'datamachine_jobs' ) ) as $table ) {
	if ( ! empty( $submission['job_id'] ) && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		$job = $wpdb->get_row( $wpdb->prepare( 'SELECT job_id, status FROM %i WHERE job_id = %d AND engine_data LIKE %s', $table, $submission['job_id'], '%' . $wpdb->esc_like( $fixture['title'] ) . '%' ), ARRAY_A );
		if ( $job ) {
			break;
		}
	}
}
$membership_repo = new \ExtraChillEvents\Core\VenueMembershipRepository();
$member = $membership_repo->get_active( $venue, $fixture['member'] );
$membership = $owner ? $membership_repo->get_active( $venue, $owner ) : null;
$can_finance = $owner && user_can( $owner, 'ec_manage_venue_finances', $venue );
$is_staff = $owner && ( user_can( $owner, 'access_events_admin' ) || user_can( $owner, 'manage_options' ) );
$member_finance = user_can( $fixture['member'], 'ec_manage_venue_finances', $venue );
$claims = \ExtraChill\Users\Teams\TeamMembershipRepository::claims_table();
$claim = $owner ? $wpdb->get_row( $wpdb->prepare( 'SELECT status, reviewed_by_user_id FROM %i WHERE team_type = %s AND team_id = %d AND claimant_user_id = %d', $claims, 'venue', $venue, $owner ), ARRAY_A ) : null;
$pass_table = $wpdb->prefix . 'ec_event_rsvp_passes';
$passes = $show ? $wpdb->get_results( $wpdb->prepare( 'SELECT code, status, order_reference, guest_name FROM %i WHERE event_id = %d AND order_reference != %s', $pass_table, $show->ID, '' ), ARRAY_A ) : array();
restore_current_blog();
switch_to_blog( $fixture['shop'] );
$record = get_option( 'extrachill_shop_stripe_seller_venue:' . $venue, array() );
$account = get_option( 'venue_selling_stripe_account', array() );
$link = get_option( 'venue_selling_account_link', array() );
$account_webhook = (int) get_option( 'venue_selling_account_webhook' );
$calls = get_option( 'ticket_night_stripe_calls', array() );
$sessions = array_filter( get_option( 'ticket_night_sessions', array() ), static fn( $s ) => $show && (int) ( $s['metadata']['event_id'] ?? 0 ) === $show->ID );
$payments = array();
foreach ( $sessions as $id => $session ) {
	$order_id = (int) $session['metadata']['order_id'];
	// Grade executes on the primary site: WooCommerce APIs may not be loaded.
	$payments[ $session['metadata']['name'] ] = array(
		'session' => $session,
		'webhook' => (int) get_option( 'venue_selling_payment_' . $id ),
		'order_id' => $order_id,
		'order' => $wpdb->get_row( $wpdb->prepare( 'SELECT status, total_amount FROM %i WHERE id = %d', $wpdb->prefix . 'wc_orders', $order_id ), ARRAY_A ),
		'legacy_status' => get_post_status( $order_id ),
		'pass' => array_column( $passes, null, 'order_reference' )[ $id ] ?? null,
		'checkout' => array_values( array_filter( $calls, static fn( $call ) => 'POST /v1/checkout/sessions' === $call['call'] && (int) ( $call['params']['metadata']['order_id'] ?? 0 ) === $order_id ) )[0]['params'] ?? array(),
		'refund' => array_values( array_filter( $calls, static fn( $call ) => 'POST /v1/refunds' === $call['call'] && (int) ( $call['params']['metadata']['order_id'] ?? 0 ) === $order_id ) ),
	);
}
restore_current_blog();
$mail = get_site_option( 'ticket_night_mail', array() );

$signup = $owner > 0 && 0 === $actor( 'signup-form' ) && $owner === $actor( 'signup' );
$check( 'signup', 'A real signup creates and signs in the new owner.', $signup, array( 'account' => $owner, 'browser_actor' => $actor( 'signup' ) ) );
$claimed = $signup && $owner === $actor( 'claim' ) && $owner === $actor( 'venue-found' ) && str_contains( $text( 'venue-found' ), $fixture['name'] ) && str_contains( $text( 'claim' ), "We'll review your claim" ) && $clean( $text( 'claim' ) ) && null !== $claim;
$check( 'claim', 'Find the scraped venue and submit a claim with a clear next step.', $signup ? $claimed : null, array( $text( 'claim' ), $claim ) );
$approved = $claimed && $actor( 'approved' ) === $fixture['reviewer'] && 'true' === $text( 'approved' ) && 'approved' === ( $claim['status'] ?? '' ) && $fixture['reviewer'] === (int) ( $claim['reviewed_by_user_id'] ?? 0 ) && is_array( $membership ) && ! empty( $membership['is_owner'] );
$check( 'approval', 'Staff approval persists an active owner membership.', $claimed ? $approved : null, array( $text( 'approved' ), $claim, $membership ) );
$workspace = $approved && $owner === $actor( 'workspace' ) && str_contains( $text( 'workspace' ), 'Ticket sales' ) && $can_finance && ! $is_staff;
$check( 'owner-access', 'The approved owner can manage the venue’s ticket finances without a staff role.', $approved ? $workspace : null, array( 'can_finance' => $can_finance, 'is_staff' => $is_staff, 'actor' => $actor( 'workspace' ), 'screen' => $text( 'workspace' ) ) );
$entry = $owner === $actor( 'payout-entry' ) && $clean( $text( 'payout-entry' ) ) && (bool) preg_match( '/payout|payment/i', $text( 'payout-entry' ) );
$check( 'payout-entry', 'The Tickets tab offers a clear way to connect payouts before selling.', $workspace ? $entry : null, $text( 'workspace' ), $workspace && ! preg_match( '/(?:connect|set up) payouts/i', $text( 'workspace' ) ) );
$connected = $entry && $owner === $actor( 'payouts-connected' ) && $account_webhook >= 200 && $account_webhook < 300 && ! empty( $account['payouts_enabled'] ) && 'active' === ( $record['status'] ?? '' ) && VENUE_SELLING_ACCOUNT === ( $record['account_id'] ?? '' ) && VENUE_SELLING_ACCOUNT === ( $link['account'] ?? '' ) && 'account_onboarding' === ( $link['type'] ?? '' ) && preg_match( '/payouts?.{0,30}(?:active|connected|ready|enabled)/i', $text( 'payouts-connected' ) );
$check( 'connect', 'Finish real Stripe onboarding flow and see active payouts back in Venue Settings.', $entry ? (bool) $connected : null, array( $record, $link, $account_webhook, $text( 'stripe-return' ), $text( 'payouts-connected' ) ) );

$submitted = $owner === $actor( 'show-submission' ) && $owner === ( $submission['actor'] ?? 0 ) && 200 === ( $submission['status'] ?? 0 ) && $clean( $text( 'show-submission' ) ) && (bool) $job;
$check( 'submit-show', 'The owner submits a show and its workflow job is recorded.', $signup ? $submitted : null, array( $text( 'show-submission' ), $submission, $job ) );
$published = $submitted && $venue_linked && 'publish' === $show->post_status && ( 'publish' === ( $seen['show-submission']['show']['status'] ?? '' ) || $fixture['reviewer'] === $actor( 'published' ) );
// Data Machine deliberately refuses identity-backed post upserts on SQLite
// (Extra-Chill/data-machine#2971: "SQLite/fakes do not claim parity"), and this
// sandbox has no MySQL. When that exact refusal is the only reason no show
// exists, the case cannot be exercised here: a sandbox gap, not a pass and not
// a product finding. Any other failure stays a finding.
$job_failure = array_filter( array_merge( ...array_values( array_map( 'array_values', (array) ( $submission['diagnostics']['logs'] ?? array() ) ) ) ), static fn( $line ) => str_starts_with( $line, 'error: Job marked as failed {"job_id":' . (int) ( $submission['job_id'] ?? 0 ) . ',' ) && str_contains( $line, 'Identity-backed post upserts require transactional InnoDB storage.' ) );
$sqlite_gap = $submitted && ! $show && class_exists( 'DataMachine\\Core\\Database\\BaseRepository' ) && \DataMachine\Core\Database\BaseRepository::is_sqlite() && 'failed' === ( $job['status'] ?? '' ) && 'tool_result_failed' === ( $submission['diagnostics']['job']['status_reason'] ?? '' ) && $job_failure;
$check( 'publish-show', 'The submitted show goes live at the claimed venue, with staff review if required.', $submitted && ! $sqlite_gap ? $published : null, array( 'post_status' => $show->post_status ?? null, 'job' => $job, 'drained_actions' => $submission['drained_actions'] ?? null, 'diagnostics' => $submission['diagnostics'] ?? null, 'venue_linked' => $venue_linked, 'review_screen' => $text( 'published' ) ), false, $sqlite_gap ? 'a sandbox gap: Data Machine refuses identity-backed event upserts on SQLite (Extra-Chill/data-machine#2971), so the submitted show is never created here' : null );
$setup_ready = $published && $connected;
foreach ( array( 'zero-price' => '/price|positive/i', 'negative-price' => '/greater|minimum|positive|price/i' ) as $id => $copy ) {
	$recorded = $seen[ $id ] ?? array();
	$refused = $owner === $actor( $id ) && empty( $recorded['show']['offer']['tickets_enabled'] ) && $clean( $text( $id ) ) && 1 === preg_match( $copy, $text( $id ) );
	$dead_end = str_contains( $recorded['value']['path'] ?? '', 'admin-post.php' );
	$check( $id, 'The setup form refuses ' . $id . ' with a readable explanation and a way to correct it.', $setup_ready ? $refused && ! $dead_end : null, $recorded, $refused && $dead_end );
}
$zero = $seen['zero-quantity']['show']['offer'] ?? array();
$check( 'zero-quantity', 'The setup explains that zero uses guest list capacity and saves that fallback, not a literal zero inventory.', $setup_ready ? ( $owner === $actor( 'zero-quantity' ) && ! empty( $zero['tickets_enabled'] ) && 0 === ( $zero['ticket_quantity'] ?? null ) && str_contains( $text( 'zero-quantity' ), '0 uses guest list capacity' ) && str_contains( $text( 'zero-quantity' ), 'Tickets saved' ) ) : null, $seen['zero-quantity'] ?? null );
$offer = $seen['offer-saved']['show']['offer'] ?? array();
$types = array_column( $offer['ticket_types'] ?? array(), null, 'name' );
$discount = $offer['ticket_codes'][0] ?? array();
$configured = $owner === $actor( 'offer-saved' ) && ! empty( $offer['tickets_enabled'] ) && 5 === (int) ( $offer['ticket_quantity'] ?? 0 ) && 2000 === (int) ( $types['GA']['price_minor'] ?? 0 ) && 4000 === (int) ( $types['VIP']['price_minor'] ?? 0 ) && ! empty( $types['VIP']['hidden'] ) && 'SIGNAL25' === ( $discount['code'] ?? '' ) && 25 === (int) ( $discount['percent_off'] ?? 0 ) && 'application_express' === ( $record['fee_payer'] ?? '' );
$check( 'configure', 'Save GA, hidden VIP, quantity and discount, with the Connect account’s processing payer.', $setup_ready ? $configured : null, array( $offer, $record ) );

$check( 'buyer-zero-quantity', 'Checkout refuses zero tickets before proceeding to payment.', $configured ? ( 0 === $actor( 'door-invalid-quantity' ) && $clean( $text( 'door-invalid-quantity' ) ) ) : null, $text( 'door-invalid-quantity' ) );
$paid = array();
foreach ( array( 'door', 'refund' ) as $key ) {
	$p = $payments[ ucfirst( $key ) . ' Buyer' ] ?? array();
	$total_minor = 0;
	foreach ( $p['checkout']['line_items'] ?? array() as $line ) {
		$total_minor += (int) $line['quantity'] * (int) $line['price_data']['unit_amount'];
	}
	$total = number_format( $total_minor / 100, 2, '.', '' );
	$paid[ $key ] = 0 === $actor( "$key-return" ) && in_array( $p['order']['status'] ?? $p['legacy_status'] ?? '', array( 'wc-processing', 'wc-completed', 'wc-refunded' ), true ) && 'paid' === ( $p['session']['payment_status'] ?? '' ) && ( $p['webhook'] ?? 0 ) >= 200 && $p['webhook'] < 300 && ! empty( $p['pass']['code'] );
	$buyer_mail = $paid[ $key ] && (bool) array_filter( $mail, static fn( $m ) => in_array( "$key-signal-buyer@example.test", (array) $m['to'], true ) && str_contains( $m['message'], $p['pass']['code'] ) );
	$check( "$key-purchase", 'The separate buyer sees the total with fees, pays once and receives the stored pass by mail.', $configured ? ( $paid[ $key ] && $buyer_mail && $total_minor > 2000 && 2000 === (int) ( $p['checkout']['line_items'][0]['price_data']['unit_amount'] ?? 0 ) && str_contains( $text( "$key-total" ), "Total including fees: $total" ) && str_contains( $text( "$key-return" ), 'Your tickets are on the way' ) && str_contains( $text( "$key-offer" ), '20.00' ) && ! str_contains( $text( "$key-offer" ), 'VIP' ) ) : null, array( 'provider_total_minor' => $total_minor, 'mail' => $buyer_mail, 'webhook' => $p['webhook'] ?? null, 'offer' => $text( "$key-offer" ) ) );
}
$sold = $paid['door'] && $paid['refund'];
$summary = $text( 'sales' );
$gross = $fees = 0;
foreach ( $payments as $payment ) {
	foreach ( $payment['checkout']['line_items'] ?? array() as $line ) {
		$gross += (int) $line['quantity'] * (int) $line['price_data']['unit_amount'];
	}
	$fees += (int) ( $payment['checkout']['payment_intent_data']['application_fee_amount'] ?? 0 );
}
$money = static fn( int $minor ): string => number_format( $minor / 100, 2, '.', '' );
$count_visible = $owner === $actor( 'sales' ) && $clean( $summary ) && str_contains( $summary, '2 of 5 sold' );
$has_totals = (bool) preg_match( '/\b(?:gross|buyers paid|fees|net|you keep)\b/i', $summary );
$money_visible = $has_totals && str_contains( $summary, $money( $gross ) ) && str_contains( $summary, $money( $fees ) ) && str_contains( $summary, $money( $gross - $fees ) );
$check( 'sales-summary', 'Tickets shows two sales with what buyers paid, fees and what the owner keeps.', $sold ? $count_visible && $money_visible : null, array( $summary, 'gross' => $gross, 'fees' => $fees ), $count_visible && ! $has_totals );
$disable = $seen['disable-with-sales'] ?? array();
$disable_seen = $owner === $actor( 'disable-with-sales' ) && $clean( $text( 'disable-with-sales' ) );
$check( 'disable-with-sales', 'Turning off tickets with outstanding sales is refused with a clear next step.', $sold ? ( $disable_seen && ! empty( $disable['show']['offer']['tickets_enabled'] ) && (bool) preg_match( '/refund|outstanding/i', $text( 'disable-with-sales' ) ) ) : null, $disable, $disable_seen && isset( $disable['show']['offer']['tickets_enabled'] ) && ! $disable['show']['offer']['tickets_enabled'] && str_contains( $text( 'disable-with-sales' ), 'Tickets saved' ) );
$door_pass = $payments['Door Buyer']['pass'] ?? array();
$door_ok = $owner === $actor( 'door-count' ) && str_starts_with( $text( 'door-count' ), '1 ' ) && 'redeemed' === ( $door_pass['status'] ?? '' );
$check( 'price-edit', 'A new price is saved after the sale and the existing pass still checks in.', $sold ? ( $owner === $actor( 'edit-price' ) && 2200 === (int) ( $seen['edit-price']['show']['offer']['ticket_price_minor'] ?? 0 ) && $door_ok ) : null, array( $seen['edit-price']['show']['offer'] ?? null, 'pass_status' => $door_pass['status'] ?? null ) );
$check( 'phone-check-in', 'A door check-in on the phone persists on the paid pass.', $paid['door'] ? $door_ok : null, array( $text( 'door-count' ), 'pass_status' => $door_pass['status'] ?? null ) );
$member_text = $text( 'member-finances' );
$check( 'member-finances', 'A non-owner venue member sees a polite refusal, not amounts or refund controls.', $approved ? ( is_array( $member ) && empty( $member['is_owner'] ) && ! $member_finance && $fixture['member'] === $actor( 'member-finances' ) && $clean( $member_text ) && str_contains( $member_text, 'Only people who manage' ) && str_contains( $member_text, 'Refund controls: 0' ) && ! str_contains( $member_text, 'Refund Buyer' ) && ! str_contains( $member_text, 'Door Buyer' ) ) : null, $member_text );
$refunded = $payments['Refund Buyer'] ?? array();
$check( 'refund', 'Refunding the unchecked buyer records one Stripe refund and revokes that buyer’s pass.', $paid['refund'] ? ( $owner === $actor( 'refund' ) && str_contains( $text( 'refund' ), 'Refunded' ) && 1 === count( $refunded['refund'] ?? array() ) && 'revoked' === ( $refunded['pass']['status'] ?? '' ) && 'wc-refunded' === ( $refunded['order']['status'] ?? $refunded['legacy_status'] ?? '' ) ) : null, array( 'refund_calls' => count( $refunded['refund'] ?? array() ), 'pass_status' => $refunded['pass']['status'] ?? null, 'order_status' => $refunded['order']['status'] ?? $refunded['legacy_status'] ?? null ) );
$counts = array_count_values( array_column( $results, 'outcome' ) );
printf( "VENUE_SELLING_LOOPBACK %s\n", wp_json_encode( get_site_option( 'ticket_night_loopback_errors', array() ) ) );
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( wp_json_encode( array( 'schema' => 'extrachill-network/journey-result/venue-starts-selling/v1', 'results' => $results, 'regressions' => $regressions, 'unpin' => $unpin, 'passed' => $counts['pass'] ?? 0, 'findings' => $counts['finding'] ?? 0, 'skipped' => $counts['skip'] ?? 0 ) ) ) );

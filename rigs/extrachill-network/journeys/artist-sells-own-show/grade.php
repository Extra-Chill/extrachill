<?php
/** Judge only reached cases; a missing observation cannot match a product pin. */
$fixture = get_site_option( 'artist_show_fixture', array() );
if ( empty( $fixture['control_event'] ) ) {
	throw new RuntimeException( 'Artist show seed did not complete.' );
}
$seen = get_site_option( 'artist_show_browser', array() );
$submission = get_site_option( 'artist_show_submission', array() );
$known_findings = array();
$results = $regressions = $unpin = array();
$check = static function ( string $id, string $task, ?bool $ok, $evidence, bool $matches_pin = false ) use ( &$results, &$regressions, &$unpin, $known_findings ) {
	$outcome = null === $ok ? 'skip' : ( $ok ? 'pass' : 'finding' );
	$issue = $known_findings[ $id ] ?? null;
	$pin = $issue && ( $ok || $matches_pin ) ? "https://github.com/Extra-Chill/extrachill/issues/$issue" : null;
	if ( 'finding' === $outcome && ! $pin ) {
		$regressions[] = $id;
	} elseif ( $ok && $pin ) {
		$unpin[] = $id;
	}
	$results[] = array( 'id' => $id, 'task' => $task, 'outcome' => $outcome, 'detail' => $ok ? '' : $task, 'evidence' => $evidence, 'pinned_issue' => $pin );
};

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
$check( 'own-show-setup', 'The artist can access ticket setup and select their connected artist profile for their published show.', $event ? ( $user_id === ( $own_picker['actor'] ?? null ) && $event === (int) ( $own_picker['value']['event'] ?? 0 ) && in_array( 'artist:' . $artist, $own_options, true ) ) : null, $event ? $own_picker : array( 'reason' => 'Not exercised: the submission is still in the real editorial review workflow, which this journey does not fabricate; tracked in #2619.', 'job_status' => $job_status, 'browser' => $own_picker ) );
foreach ( array(
	'discovery' => 'Ticket CTA on the artist profile, Link Page and Events listing.',
	'phone-checkout' => 'Phone buyer follows the Link Page CTA, sees the all-in price and pays the artist.',
	'artist-sales-and-door' => 'Order, fee, pass mail, seller sales and guest list reflect the same sale.',
	'bandmate-access' => 'A bandmate can see the show without seeing seller finances.',
) as $id => $task ) {
	$check( $id, $task, null, 'Not exercised: this journey does not complete editorial review or put the submitted show on sale; remaining scope tracked in #2619.' );
}
$counts = array_count_values( array_column( $results, 'outcome' ) );
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( wp_json_encode( array(
	'schema' => 'extrachill-network/journey-result/artist-sells-own-show/v1', 'results' => $results,
	'regressions' => $regressions, 'unpin' => $unpin, 'passed' => $counts['pass'] ?? 0,
	'findings' => $counts['finding'] ?? 0, 'skipped' => $counts['skip'] ?? 0,
	'loopback_errors' => get_site_option( 'ticket_night_loopback_errors', array() ),
) ) ) );

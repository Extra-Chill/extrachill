<?php
/** Seed one browser-configured show and independent shows for destructive cases. */
function ticket_night_must( $value ) {
	if ( is_wp_error( $value ) || ! $value ) {
		throw new RuntimeException( is_wp_error( $value ) ? $value->get_error_code() . ': ' . $value->get_error_message() : 'Missing ticket-night seed dependency.' );
	}
	return $value;
}

$fixture = array();
foreach ( array( 'events', 'shop' ) as $site ) {
	$fixture[ $site ] = (int) ticket_night_must( get_sites( array( 'domain' => "$site.extrachill.com", 'fields' => 'ids', 'number' => 1 ) ) )[0];
}
// Data Machine withholds plaintext secrets, so store them through the provider, which encrypts them.
$stripe_config = array( 'secret_key' => 'sk_test_ticket_night_fixture', 'publishable_key' => 'pk_test_ticket_night_fixture', 'connect_webhook_secret' => TICKET_NIGHT_SECRET, 'webhook_secret' => 'whsec_ticket_night_platform_fixture' );
ticket_night_must( function_exists( 'extrachill_network_load_commerce_auth_providers' ) && extrachill_network_load_commerce_auth_providers() );
ticket_night_must( ( new \ExtraChillNetwork\Commerce\Auth\StripeAuthProvider() )->save_config( $stripe_config ) );
ticket_night_must( 'sk_test_ticket_night_fixture' === ec_commerce_credential( 'stripe', 'secret_key' ) && TICKET_NIGHT_SECRET === ec_commerce_credential( 'stripe', 'connect_webhook_secret' ) );

switch_to_blog( $fixture['events'] );
require_once WP_PLUGIN_DIR . '/data-machine-events/data-machine-events.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';
require_once WP_PLUGIN_DIR . '/extrachill-booking/extrachill-booking.php';
extrachill_booking_bootstrap();
if ( ! post_type_exists( 'data_machine_events' ) ) {
	\DataMachineEvents\Core\Event_Post_Type::register();
}
if ( ! taxonomy_exists( 'venue' ) ) {
	\DataMachineEvents\Core\Venue_Taxonomy::register();
}
extrachill_events_register_taxonomies();
ec_users_register_team_role();
$owner = get_user_by( 'login', 'gardner_persona_fixture' );
if ( ! $owner ) {
	global $wpdb;
	ticket_night_must( $wpdb->insert( $wpdb->users, array( 'ID' => 201, 'user_login' => 'gardner_persona_fixture', 'user_nicename' => 'gardner_persona_fixture', 'user_email' => 'gardner-persona@example.invalid', 'display_name' => 'Chris Gardner (Test Persona)', 'user_pass' => wp_hash_password( wp_generate_password() ), 'user_registered' => current_time( 'mysql', true ) ) ) );
	$owner = get_userdata( 201 );
}
$fixture['owner'] = $owner->ID;
global $wpdb;
ticket_night_must( $wpdb->insert( $wpdb->users, array( 'ID' => 2574, 'user_login' => 'ticket_night_buyer', 'user_nicename' => 'ticket_night_buyer', 'user_email' => 'account-ticket-night@example.invalid', 'user_pass' => wp_hash_password( wp_generate_password() ), 'user_registered' => current_time( 'mysql', true ) ) ) );
$fixture['buyer'] = 2574;
ticket_night_must( add_user_to_blog( $fixture['events'], $owner->ID, 'extra_chill_team' ) );
// ec_users_get_team_tier() reads the main-site role; venue_booking (and so venue finances) has a team ceiling.
ticket_night_must( add_user_to_blog( get_main_site_id(), $owner->ID, 'extra_chill_team' ) );
$owner = get_userdata( $owner->ID );
foreach ( array( 'read', 'upload_files', 'edit_posts', 'edit_published_posts', 'delete_posts', 'access_events_admin', 'submit_for_review', 'manage_brand_socials' ) as $cap ) {
	$owner->add_cap( $cap );
}
$venue_name = 'Ticket Night Lo-Fi';
$fixture['venue'] = $venue = (int) ticket_night_must( wp_insert_term( $venue_name, 'venue' ) )['term_id'];
update_term_meta( $venue, '_venue_timezone', 'America/New_York' );
ticket_night_must( ( new \ExtraChillEvents\Core\VenueMembershipRepository() )->create( array( 'venue_term_id' => $venue, 'user_id' => $owner->ID, 'is_owner' => true, 'status' => 'active', 'created_by_user_id' => 1 ) ) );
if ( ! get_page_by_path( 'venue-settings' ) ) {
	ticket_night_must( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'venue-settings', 'post_title' => 'Venue Settings', 'post_content' => '<!-- wp:extrachill/venue-settings /-->' ), true ) );
}
foreach ( array( 'main', 'past', 'validation', 'names', 'jpy', 'seller', 'dashboard', 'won', 'lost', 'early', 'remove', 'cancel', 'account' ) as $key ) {
	$date = wp_date( 'Y-m-d', time() + ( 'past' === $key ? -2 : 2 ) * DAY_IN_SECONDS );
	$attrs = wp_json_encode( array( 'startDate' => $date, 'endDate' => $date, 'startTime' => '20:00', 'endTime' => '23:59', 'venue' => $venue_name ) );
	$id = ticket_night_must( wp_insert_post( array(
		'post_type' => 'data_machine_events', 'post_status' => 'publish', 'post_author' => $owner->ID,
		'post_title' => 'Ticket Night: ' . ucfirst( $key ), 'post_name' => 'ticket-night-' . $key,
		'post_content' => "<!-- wp:data-machine-events/event-details {$attrs} -->\n<div class=\"wp-block-data-machine-events-event-details\"><p>Ticket night fixture.</p></div>\n<!-- /wp:data-machine-events/event-details -->",
	), true ) );
	if ( function_exists( 'data_machine_events_sync_datetime_meta' ) ) {
		data_machine_events_sync_datetime_meta( $id, get_post( $id ), false );
	}
	ticket_night_must( wp_set_object_terms( $id, array( $venue ), 'venue' ) );
	$fixture['shows'][ $key ] = $id;
}
// Ancillary offers isolate destructive and admission probes from browser setup.
$settings = array(
	'tickets_enabled' => true, 'ticket_quantity' => 5, 'ticket_price_minor' => 2000, 'ticket_currency' => 'usd',
	'ticket_seller' => array( 'type' => 'venue', 'id' => $venue ),
	'ticket_types' => array(
		array( 'id' => 'ga', 'name' => 'GA', 'price_minor' => 2000, 'quantity' => 0, 'hidden' => false ),
		array( 'id' => 'vip', 'name' => 'VIP', 'price_minor' => 4000, 'quantity' => 0, 'hidden' => true ),
	),
	'ticket_codes' => array( array( 'code' => 'NIGHT25', 'percent_off' => 25, 'amount_off_minor' => 0, 'max_uses' => 2, 'ticket_types' => array( 'vip' ) ) ),
);
foreach ( $fixture['shows'] as $key => $id ) {
	if ( 'main' !== $key ) {
		update_post_meta( $id, \ExtraChillEvents\Abilities\TicketAbilities::META_KEY, 'jpy' === $key ? array( 'ticket_currency' => 'jpy' ) + $settings : $settings );
	}
}
// Seed one isolated paid door row so #2570 remains judgeable when fulfilment is blocked by #2567.
$fixture['remove_reference'] = 'cs_ticket_night_seeded_remove';
ticket_night_must( \ExtraChillEvents\Core\RsvpPassesTable::issue_tickets( $fixture['shows']['remove'], 1, 0, 5, 'Paid Door Guest', $fixture['remove_reference'], $fixture['remove_reference'], 'pi_ticket_night_seeded_remove', 'ga' ) );
$repo = new \ExtraChillEvents\Core\BookingRepository();
$booking = ticket_night_must( $repo->create( array( 'venue_term_id' => $venue, 'artist_name' => 'Ticket Night Artist', 'contact_name' => 'Test Booker', 'contact_email' => 'booker@example.invalid' ) ) );
ticket_night_must( $repo->claim_event( $booking['id'], $fixture['shows']['main'], $booking['version'] ) );
restore_current_blog();

switch_to_blog( $fixture['shop'] );
ticket_night_must( add_user_to_blog( $fixture['shop'], $owner->ID, 'subscriber' ) );
ticket_night_must( add_user_to_blog( $fixture['shop'], $fixture['buyer'], 'subscriber' ) );
if ( ! get_option( 'woocommerce_myaccount_page_id' ) ) {
	$account_page = get_page_by_path( 'my-account' );
	update_option( 'woocommerce_myaccount_page_id', $account_page ? $account_page->ID : ticket_night_must( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'my-account', 'post_title' => 'My account', 'post_content' => '[woocommerce_my_account]' ), true ) ) );
}
update_option( 'extrachill_shop_stripe_seller_venue:' . $venue, array( 'account_id' => TICKET_NIGHT_ACCOUNT, 'status' => 'active', 'status_synced_at' => gmdate( 'c' ), 'fee_payer' => 'account' ) );
update_option( 'extrachill_shop_stripe_account_' . hash( 'sha256', TICKET_NIGHT_ACCOUNT ), array( 'type' => 'venue', 'id' => $venue ) );
restore_current_blog();
update_site_option( 'ticket_night_fixture', $fixture );
printf( "EXTRACHILL_JOURNEY_FIXTURE:%s\n", base64_encode( wp_json_encode( $fixture ) ) );

<?php
/** Seed the seller and published shows, never the fan or a fan checkout. */
function fan_tickets_must( $value ) {
	if ( ! $value || is_wp_error( $value ) ) {
		throw new RuntimeException( is_wp_error( $value ) ? $value->get_error_message() : 'Missing fan ticket fixture dependency.' );
	}
	return $value;
}

$fixture = array( 'shows' => array() );
foreach ( array( 'events', 'shop', 'auth' ) as $site ) {
	$fixture[ $site ] = (int) fan_tickets_must( get_sites( array( 'domain' => "$site.extrachill.com", 'fields' => 'ids', 'number' => 1 ) ) )[0];
}
fan_tickets_must( extrachill_network_load_commerce_auth_providers() );
fan_tickets_must( ( new \ExtraChillNetwork\Commerce\Auth\StripeAuthProvider() )->save_config( array(
	'secret_key' => 'sk_test_ticket_night_fixture', 'publishable_key' => 'pk_test_ticket_night_fixture',
	'connect_webhook_secret' => TICKET_NIGHT_SECRET, 'webhook_secret' => 'whsec_ticket_night_platform_fixture',
) ) );

switch_to_blog( $fixture['events'] );
require_once WP_PLUGIN_DIR . '/data-machine-events/data-machine-events.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';
if ( ! post_type_exists( 'data_machine_events' ) ) {
	\DataMachineEvents\Core\Event_Post_Type::register();
}
if ( ! taxonomy_exists( 'venue' ) ) {
	\DataMachineEvents\Core\Venue_Taxonomy::register();
}
extrachill_events_register_taxonomies();
$fixture['venue'] = $venue = (int) fan_tickets_must( wp_insert_term( 'Lantern Room', 'venue' ) )['term_id'];
$fixture['artist'] = $artist = (int) fan_tickets_must( wp_insert_term( 'Harbor Satellites', 'artist' ) )['term_id'];
update_term_meta( $venue, '_venue_timezone', 'America/New_York' );
// A real show sits in a city. The Events home only offers its calendar paths
// once a city has upcoming shows, so place the venue's shows in Charleston.
$location = 0;
foreach ( array( array( 'United States', 'usa' ), array( 'South Carolina', 'south-carolina' ), array( 'Charleston', 'charleston' ) ) as $place ) {
	$existing = get_term_by( 'slug', $place[1], 'location' );
	$location = $existing ? (int) $existing->term_id : (int) fan_tickets_must( wp_insert_term( $place[0], 'location', array( 'slug' => $place[1], 'parent' => $location ) ) )['term_id'];
}
$fixture['location'] = $location;
$fixture['names'] = array( 'main' => 'Harbor Satellites Live', 'cancel' => 'Lantern Room Matinee', 'expire' => 'Lantern Room Encore', 'sold' => 'Lantern Room Late Show', 'past' => 'Lantern Room Rewind', 'cancelled' => 'Lantern Room Showcase' );
foreach ( $fixture['names'] as $key => $title ) {
	$date = wp_date( 'Y-m-d', time() + ( 'past' === $key ? -2 : 2 ) * DAY_IN_SECONDS );
	$attrs = array( 'startDate' => $date, 'endDate' => $date, 'startTime' => '20:00', 'endTime' => '23:00', 'venue' => 'Lantern Room', 'artist' => 'Harbor Satellites' );
	if ( 'cancelled' === $key ) {
		$attrs['eventStatus'] = 'EventCancelled';
	}
	$json = wp_json_encode( $attrs );
	$id = fan_tickets_must( wp_insert_post( array(
		'post_type' => 'data_machine_events', 'post_status' => 'publish', 'post_author' => 1, 'post_title' => $title, 'post_name' => 'fan-tickets-' . $key,
		'post_content' => "<!-- wp:data-machine-events/event-details {$json} -->\n<div class=\"wp-block-data-machine-events-event-details\"><p>A show at Lantern Room.</p></div>\n<!-- /wp:data-machine-events/event-details -->",
	), true ) );
	\DataMachineEvents\Core\data_machine_events_sync_datetime_meta( $id, get_post( $id ), false );
	fan_tickets_must( wp_set_object_terms( $id, array( $venue ), 'venue' ) );
	fan_tickets_must( wp_set_object_terms( $id, array( $artist ), 'artist' ) );
	fan_tickets_must( wp_set_object_terms( $id, array( $location ), 'location' ) );
	$fixture['shows'][ $key ] = $id;
	update_post_meta( $id, \ExtraChillEvents\Abilities\TicketAbilities::META_KEY, array(
		// The abandoned checkout holds the last ticket, so retry depends on release.
		'tickets_enabled' => true, 'ticket_quantity' => array( 'main' => 4, 'cancel' => 1 )[ $key ] ?? 2, 'ticket_price_minor' => 2000, 'ticket_currency' => 'usd',
		'ticket_seller' => array( 'type' => 'venue', 'id' => $venue ),
		'ticket_types' => array( array( 'id' => 'ga', 'name' => 'GA', 'price_minor' => 2000, 'quantity' => 0, 'hidden' => false ) ),
	) );
}
fan_tickets_must( \ExtraChillEvents\Core\RsvpPassesTable::issue_tickets( $fixture['shows']['sold'], 2, 0, 2, 'Earlier Buyer', 'cs_fan_tickets_sold', 'cs_fan_tickets_sold', 'pi_fan_tickets_sold', 'ga' ) );
// Rules generated while switched carry the main site's registrations;
// browser.php rebuilds each fixture site's rules in its first real request.
delete_option( 'rewrite_rules' );
restore_current_blog();

switch_to_blog( $fixture['shop'] );
extrachill_users_create_login_page();
if ( ! get_option( 'woocommerce_myaccount_page_id' ) ) {
	$page = get_page_by_path( 'my-account' );
	update_option( 'woocommerce_myaccount_page_id', $page ? $page->ID : fan_tickets_must( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'my-account', 'post_title' => 'My account', 'post_content' => '[woocommerce_my_account]' ), true ) ) );
}
update_option( 'extrachill_shop_stripe_seller_venue:' . $venue, array( 'account_id' => TICKET_NIGHT_ACCOUNT, 'status' => 'active', 'status_synced_at' => gmdate( 'c' ), 'fee_payer' => 'account' ) );
update_option( 'extrachill_shop_stripe_account_' . hash( 'sha256', TICKET_NIGHT_ACCOUNT ), array( 'type' => 'venue', 'id' => $venue ) );
delete_option( 'rewrite_rules' );
restore_current_blog();
switch_to_blog( $fixture['auth'] );
delete_option( 'rewrite_rules' );
restore_current_blog();

update_site_option( 'fan_tickets_fixture', $fixture );
printf( "EXTRACHILL_JOURNEY_FIXTURE:%s\n", base64_encode( wp_json_encode( $fixture ) ) );

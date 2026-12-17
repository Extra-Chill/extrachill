<?php
/** Pre-existing network content, accounts and a connected fixture seller. */
function ticket_web_must( $value ) {
	if ( is_wp_error( $value ) || ! $value ) {
		throw new RuntimeException( is_wp_error( $value ) ? $value->get_error_message() : 'Missing ticket-web seed dependency.' );
	}
	return $value;
}

$f = array();
foreach ( array( 'events' => 'events.extrachill.com', 'shop' => 'shop.extrachill.com', 'artist' => 'artist.extrachill.com', 'link' => 'extrachill.link' ) as $site => $host ) {
	$f[ $site ] = (int) ticket_web_must( get_sites( array( 'domain' => $host, 'fields' => 'ids' ) ) )[0];
}
ticket_web_must( extrachill_network_load_commerce_auth_providers() );
ticket_web_must( ( new \ExtraChillNetwork\Commerce\Auth\StripeAuthProvider() )->save_config( array(
	'secret_key' => 'sk_test_ticket_web_fixture', 'publishable_key' => 'pk_test_ticket_web_fixture',
	'connect_webhook_secret' => TICKET_NIGHT_SECRET, 'webhook_secret' => 'whsec_ticket_web_platform_fixture',
) ) );

global $wpdb;
foreach ( array( 'seller' => 26001, 'buyer' => 26002 ) as $role => $id ) {
	ticket_web_must( $wpdb->insert( $wpdb->users, array(
		'ID' => $id, 'user_login' => 'ticket_web_' . $role, 'user_nicename' => 'ticket-web-' . $role,
		'user_email' => "ticket-web-$role@example.invalid", 'display_name' => 'Ticket Web ' . ucfirst( $role ),
		'user_pass' => wp_hash_password( wp_generate_password() ), 'user_registered' => current_time( 'mysql', true ),
	) ) );
	$f[ $role ] = $id;
}

switch_to_blog( $f['events'] );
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
foreach ( array( get_main_site_id(), $f['events'] ) as $blog ) {
	switch_to_blog( $blog );
	ec_users_register_team_role();
	ticket_web_must( add_user_to_blog( $blog, $f['seller'], 'extra_chill_team' ) );
	foreach ( array( 'read', 'edit_posts', 'edit_published_posts', 'access_events_admin' ) as $cap ) {
		get_userdata( $f['seller'] )->add_cap( $cap );
	}
	ticket_web_must( add_user_to_blog( $blog, $f['buyer'], 'subscriber' ) );
	restore_current_blog();
}
$f['venue'] = $venue = (int) ticket_web_must( wp_insert_term( 'Ticket Web Room', 'venue' ) )['term_id'];
foreach ( array( 'city' => 'Charleston', 'state' => 'SC', 'country' => 'US', 'timezone' => 'America/New_York', 'coordinates' => '32.7765,-79.9311' ) as $key => $value ) {
	update_term_meta( $venue, '_venue_' . $key, $value );
}
ticket_web_must( ( new \ExtraChillEvents\Core\VenueMembershipRepository() )->create( array( 'venue_term_id' => $venue, 'user_id' => $f['seller'], 'is_owner' => true, 'status' => 'active', 'created_by_user_id' => 1 ) ) );
// Issuing a partner key is an operator action; seed it as the network admin.
wp_set_current_user( 1 );
$f['partner_key'] = ticket_web_must( \ExtraChillEvents\Core\VenuePartnerKey::manage( $venue, 'issue' ) )['key'];
wp_set_current_user( 0 );
$f['city'] = (int) ticket_web_must( wp_insert_term( 'Charleston', 'location', array( 'slug' => 'charleston-sc' ) ) )['term_id'];
$f['artist_term'] = (int) ticket_web_must( wp_insert_term( 'Ticket Web Band', 'artist' ) )['term_id'];
$date = wp_date( 'Y-m-d', time() + 2 * DAY_IN_SECONDS );
$attrs = wp_json_encode( array( 'startDate' => $date, 'endDate' => $date, 'startTime' => '20:00', 'endTime' => '23:00', 'venue' => 'Ticket Web Room', 'performer' => 'Ticket Web Band' ) );
$f['event'] = ticket_web_must( wp_insert_post( array(
	'post_type' => 'data_machine_events', 'post_status' => 'publish', 'post_author' => $f['seller'],
	'post_title' => 'Ticket Web Band at Ticket Web Room', 'post_name' => 'ticket-web-show',
	'post_content' => "<!-- wp:data-machine-events/event-details {$attrs} -->\n<div class=\"wp-block-data-machine-events-event-details\"><p>One night in Charleston.</p></div>\n<!-- /wp:data-machine-events/event-details -->",
), true ) );
if ( function_exists( 'data_machine_events_sync_datetime_meta' ) ) {
	data_machine_events_sync_datetime_meta( $f['event'], get_post( $f['event'] ), false );
}
foreach ( array( 'venue' => $venue, 'location' => $f['city'], 'artist' => $f['artist_term'] ) as $taxonomy => $term ) {
	ticket_web_must( wp_set_object_terms( $f['event'], array( $term ), $taxonomy ) );
}
$repo = new \ExtraChillEvents\Core\BookingRepository();
$booking = ticket_web_must( $repo->create( array( 'venue_term_id' => $venue, 'artist_name' => 'Ticket Web Band', 'contact_name' => 'Ticket Web Booker', 'contact_email' => 'ticket-web-booker@example.invalid' ) ) );
ticket_web_must( $repo->claim_event( $booking['id'], $f['event'], $booking['version'] ) );
// Production's Near Me page carries the map and calendar blocks the page enhances.
$near_me = "<!-- wp:data-machine-events/events-map /-->\n\n<!-- wp:data-machine-events/calendar {\"showScopePresets\":true} /-->";
foreach ( array( 'venue-settings' => '<!-- wp:extrachill/venue-settings /-->', 'near-me' => $near_me, 'my-shows' => '<!-- wp:extrachill/concert-stats /-->' ) as $slug => $content ) {
	if ( ! get_page_by_path( $slug ) ) {
		ticket_web_must( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => ucwords( str_replace( '-', ' ', $slug ) ), 'post_content' => $content ), true ) );
	}
}
// The show already has its poster, which becomes the share-card image.
require_once ABSPATH . 'wp-admin/includes/image.php';
$upload = ticket_web_must( wp_upload_bits( 'ticket-web-poster.png', null, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) ) );
if ( ! empty( $upload['error'] ) ) {
	throw new RuntimeException( $upload['error'] );
}
$poster = ticket_web_must( wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'Ticket Web poster', 'post_status' => 'inherit' ), $upload['file'], $f['event'], true ) );
wp_update_attachment_metadata( $poster, array( 'width' => 1, 'height' => 1, 'file' => _wp_relative_upload_path( $upload['file'] ) ) );
ticket_web_must( set_post_thumbnail( $f['event'], $poster ) );
// Initial inventory exists before the seller arrives to edit the price.
update_post_meta( $f['event'], \ExtraChillEvents\Abilities\TicketAbilities::META_KEY, array(
	'tickets_enabled' => true, 'ticket_quantity' => 1, 'ticket_currency' => 'usd',
	'ticket_price_minor' => 2000, 'ticket_seller' => array( 'type' => 'venue', 'id' => $venue ),
	'ticket_types' => array( array( 'id' => 'ga', 'name' => 'GA', 'price_minor' => 2000, 'quantity' => 0, 'hidden' => false ) ),
) );
restore_current_blog();

switch_to_blog( get_main_site_id() );
$canonical = (int) ticket_web_must( wp_insert_term( 'Ticket Web Band', 'artist' ) )['term_id'];
update_term_meta( $canonical, '_extrachill_events_artist_term_id', $f['artist_term'] );
restore_current_blog();
switch_to_blog( $f['artist'] );
require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/extrachill-artist-platform.php';
extrachill_register_artist_profile_cpt();
ticket_web_must( extrachill_artist_platform_boot_link_pages_runtime() );
require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/core/filters/create.php';
// Link page seeding reads social links; the plugin loads includes on plugins_loaded.
require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/core/filters/social-icons.php';
$f['profile'] = ticket_web_must( wp_insert_post( array(
	'post_type' => 'artist_profile', 'post_status' => 'publish', 'post_author' => $f['seller'],
	'post_title' => 'Ticket Web Band', 'post_name' => 'ticket-web-band',
	'meta_input' => array( '_artist_term_id' => $canonical ),
), true ) );
$f['link_page'] = ticket_web_must( ec_create_link_page( $f['profile'] ) );
$f['link_url'] = ticket_web_must( ec_get_link_page_public_url( $f['link_page'] ) );
restore_current_blog();
switch_to_blog( get_main_site_id() );
update_term_meta( $canonical, '_artist_profile_id', $f['profile'] );
restore_current_blog();
// Configure the pre-existing artist's own dynamic show section, not a manual
// link or duplicate show. Refresh through the same source the editor uses.
ticket_web_must( ec_save_link_page_persistence( $f['link_page'], array(
	'links' => array( array( 'id' => 'new-1', 'section_title' => 'Upcoming Shows', 'type' => 'upcoming_events', 'links' => array() ) ),
) ) );
$owner = ticket_web_must( ec_get_link_page_owner( $f['link_page'] ) );
$f['link_owner'] = $owner['reference'];
// Record the refresh outcome; the grade reads the stored section, not this.
$f['link_refresh'] = ticket_web_must( ec_refresh_link_page_sections_for_source( 'upcoming_events', $owner['reference'] ) );

switch_to_blog( $f['shop'] );
foreach ( array( $f['seller'], $f['buyer'] ) as $user ) {
	ticket_web_must( add_user_to_blog( $f['shop'], $user, 'subscriber' ) );
}
if ( ! get_option( 'woocommerce_myaccount_page_id' ) ) {
	$page = get_page_by_path( 'my-account' );
	update_option( 'woocommerce_myaccount_page_id', $page ? $page->ID : ticket_web_must( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'my-account', 'post_title' => 'My account', 'post_content' => '[woocommerce_my_account]' ), true ) ) );
}
update_option( 'extrachill_shop_stripe_seller_venue:' . $venue, array( 'account_id' => TICKET_NIGHT_ACCOUNT, 'status' => 'active', 'status_synced_at' => gmdate( 'c' ), 'fee_payer' => 'account' ) );
update_option( 'extrachill_shop_stripe_account_' . hash( 'sha256', TICKET_NIGHT_ACCOUNT ), array( 'type' => 'venue', 'id' => $venue ) );
restore_current_blog();
update_site_option( 'ticket_web_fixture', $f );
printf( "EXTRACHILL_JOURNEY_FIXTURE:%s\n", base64_encode( wp_json_encode( array_diff_key( $f, array( 'partner_key' => true ) ) ) ) );

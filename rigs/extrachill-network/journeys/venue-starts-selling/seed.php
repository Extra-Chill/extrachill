<?php
/** Seed a scraped calendar entry, the existing staff and door user, and rig plumbing. */
function venue_selling_must( $value ) {
	if ( is_wp_error( $value ) || ! $value ) {
		throw new RuntimeException( is_wp_error( $value ) ? $value->get_error_message() : 'Missing venue-starts-selling seed dependency.' );
	}
	return $value;
}

$fixture = array( 'email' => 'venue-starts-selling@example.test', 'title' => 'First Sale at Signal Room', 'name' => 'Signal Room Fixture', 'reviewer' => 26031, 'member' => 26032 );
foreach ( array( 'auth', 'events', 'shop', 'community' ) as $site ) {
	$fixture[ $site ] = (int) venue_selling_must( get_sites( array( 'domain' => "$site.extrachill.com", 'fields' => 'ids', 'number' => 1 ) ) )[0];
}
if ( email_exists( $fixture['email'] ) ) {
	throw new RuntimeException( 'The persona must start without an account.' );
}
update_site_option( 'registration', 'user' );
venue_selling_must( extrachill_network_load_commerce_auth_providers() );
venue_selling_must( ( new \ExtraChillNetwork\Commerce\Auth\StripeAuthProvider() )->save_config( array(
	'secret_key' => 'sk_test_venue_selling_fixture', 'publishable_key' => 'pk_test_venue_selling_fixture', 'connect_webhook_secret' => TICKET_NIGHT_SECRET, 'webhook_secret' => 'whsec_venue_selling_platform_fixture',
) ) );

function venue_selling_page( string $slug, string $title, string $block ): void {
	if ( ! get_page_by_path( $slug ) ) {
		venue_selling_must( wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $title, 'post_content' => $block ), true ) );
	}
}
foreach ( array( 'auth', 'events', 'community', 'shop' ) as $site ) {
	switch_to_blog( $fixture[ $site ] );
	venue_selling_page( 'login', 'Log in', '<!-- wp:extrachill/login-register /-->' );
	restore_current_blog();
}
switch_to_blog( $fixture['community'] );
venue_selling_page( 'onboarding', 'Welcome', '<!-- wp:extrachill/onboarding /-->' );
restore_current_blog();

switch_to_blog( $fixture['events'] );
update_option( 'datamachine_settings', array_replace( (array) get_option( 'datamachine_settings', array() ), array( 'default_provider' => 'openai', 'default_model' => 'gpt-4o-mini' ) ) );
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
foreach ( array( 'reviewer' => 'administrator', 'member' => 'extra_chill_team' ) as $key => $role ) {
	global $wpdb;
	$login = 'venue_selling_' . $key;
	venue_selling_must( $wpdb->insert( $wpdb->users, array( 'ID' => $fixture[ $key ], 'user_login' => $login, 'user_nicename' => $login, 'user_email' => "$login@example.test", 'user_pass' => wp_hash_password( wp_generate_password() ), 'user_registered' => current_time( 'mysql', true ) ) ) );
	venue_selling_must( add_user_to_blog( $fixture['events'], $fixture[ $key ], $role ) );
}
get_userdata( $fixture['reviewer'] )->add_cap( 'review_team_claims' );
get_userdata( $fixture['member'] )->add_cap( 'access_events_admin' );
venue_selling_must( add_user_to_blog( get_main_site_id(), $fixture['member'], 'extra_chill_team' ) );
$fixture['venue'] = (int) venue_selling_must( wp_insert_term( $fixture['name'], 'venue', array( 'slug' => 'signal-room-fixture' ) ) )['term_id'];
update_term_meta( $fixture['venue'], '_venue_timezone', 'America/New_York' );
// Legacy non-owner roster entry, as can exist for an imported venue. Do not
// seed a first owner: the public claim and staff approval must create that row.
$memberships = new \ExtraChill\Users\Teams\TeamMembershipRepository();
venue_selling_must( $memberships->insert( 'venue', $memberships->new_row( 'venue', $fixture['venue'], $fixture['member'], false, $fixture['reviewer'], 'active' ) ) );
venue_selling_page( 'venue-settings', 'Venue Settings', '<!-- wp:extrachill/venue-settings /-->' );
venue_selling_page( 'submit', 'Submit an event', '<!-- wp:extrachill/event-submission /-->' );
$fixture['date'] = wp_date( 'Y-m-d', time() + 14 * DAY_IN_SECONDS );
$attrs = wp_json_encode( array( 'startDate' => $fixture['date'], 'startTime' => '20:00', 'venue' => $fixture['name'] ) );
$scraped = (int) venue_selling_must( wp_insert_post( array( 'post_type' => 'data_machine_events', 'post_status' => 'publish', 'post_author' => $fixture['reviewer'], 'post_title' => 'Already on the Calendar', 'post_content' => "<!-- wp:data-machine-events/event-details {$attrs} --><div>Scraped fixture show.</div><!-- /wp:data-machine-events/event-details -->" ), true ) );
venue_selling_must( wp_set_object_terms( $scraped, array( $fixture['venue'] ), 'venue' ) );
if ( function_exists( 'data_machine_events_sync_datetime_meta' ) ) {
	data_machine_events_sync_datetime_meta( $scraped, get_post( $scraped ), false );
}
restore_current_blog();
update_site_option( 'venue_selling_fixture', $fixture );

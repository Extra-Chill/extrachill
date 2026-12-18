<?php
/** Provision public surfaces and a DIY venue, not the musician or their submission. */
function artist_show_require( $value ) {
	if ( ! $value || is_wp_error( $value ) ) {
		throw new RuntimeException( is_wp_error( $value ) ? $value->get_error_message() : 'Missing artist journey prerequisite.' );
	}
	return $value;
}

$pages = array(
	'extrachill.com'           => array( 'login' => 'login-register' ),
	'community.extrachill.com' => array( 'login' => 'login-register', 'onboarding' => 'onboarding' ),
	'artist.extrachill.com'    => array( 'login' => 'login-register', 'create-artist' => 'artist-creator', 'manage-artist' => 'artist-manager', 'manage-link-page' => 'link-page-editor' ),
	'extrachill.link'          => array( 'login' => 'login-register' ),
	'events.extrachill.com'    => array( 'login' => 'login-register', 'submit' => 'event-submission' ),
	'shop.extrachill.com'      => array( 'login' => 'login-register', 'manage' => 'shop-manager' ),
);
$fixture = array( 'sites' => array(), 'date' => gmdate( 'Y-m-d', time() + 14 * DAY_IN_SECONDS ), 'reviewer' => 26041 );
artist_show_require( extrachill_network_load_commerce_auth_providers() );
artist_show_require( ( new \ExtraChillNetwork\Commerce\Auth\StripeAuthProvider() )->save_config( array(
	'secret_key' => 'sk_test_artist_show', 'publishable_key' => 'pk_test_artist_show',
	'connect_webhook_secret' => TICKET_NIGHT_SECRET, 'webhook_secret' => 'whsec_artist_show_platform',
) ) );
artist_show_require( ec_feature_set_tier( 'shop', 'public' ) ); // Network operator rollout, not an artist action.
update_site_option( 'ec_turnstile_site_key', '1x00000000000000000000AA' );
update_site_option( 'ec_turnstile_secret_key', '1x0000000000000000000000000000000AA' );
wp_set_current_user( 1 );
foreach ( $pages as $host => $site_pages ) {
	$blog = (int) artist_show_require( get_sites( array( 'domain' => $host, 'fields' => 'ids', 'number' => 1 ) ) )[0];
	$fixture['sites'][ $host ] = $blog;
	switch_to_blog( $blog );
	update_option( 'permalink_structure', '/%postname%/' );
	foreach ( $site_pages as $slug => $block ) {
		if ( ! get_page_by_path( $slug ) ) {
			artist_show_require( wp_insert_post( array(
				'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug,
				'post_title' => ucwords( str_replace( '-', ' ', $slug ) ), 'post_content' => "<!-- wp:extrachill/$block /-->",
			), true ) );
		}
	}
	if ( 'events.extrachill.com' === $host ) {
		// Editorial staff exist before the artist arrives; their review is a
		// browser step, not a seeded status.
		global $wpdb;
		artist_show_require( $wpdb->insert( $wpdb->users, array( 'ID' => $fixture['reviewer'], 'user_login' => 'artist_show_reviewer', 'user_nicename' => 'artist_show_reviewer', 'user_email' => 'artist_show_reviewer@example.test', 'user_pass' => wp_hash_password( wp_generate_password() ), 'user_registered' => current_time( 'mysql', true ), 'display_name' => 'Events Editor' ) ) );
		artist_show_require( add_user_to_blog( $blog, $fixture['reviewer'], 'administrator' ) );
		// Inference itself is replaced in browser.php; the workflow still needs a configured provider.
		update_option( 'datamachine_settings', array_replace( (array) get_option( 'datamachine_settings', array() ), array( 'default_provider' => 'openai', 'default_model' => 'gpt-4o-mini' ) ) );
		require_once WP_PLUGIN_DIR . '/data-machine-events/data-machine-events.php';
		require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';
		if ( ! taxonomy_exists( 'venue' ) ) {
			\DataMachineEvents\Core\Venue_Taxonomy::register();
		}
		$fixture['venue'] = (int) artist_show_require( wp_insert_term( 'Signal Room DIY', 'venue' ) )['term_id'];
		update_term_meta( $fixture['venue'], '_venue_timezone', 'America/New_York' );
		if ( ! post_type_exists( 'data_machine_events' ) ) {
			\DataMachineEvents\Core\Event_Post_Type::register();
		}
		// An independent operator's listing lets us inspect the seller picker
		// even if the new artist's own submission is still in review.
		$attrs = wp_json_encode( array( 'startDate' => $fixture['date'], 'endDate' => $fixture['date'], 'startTime' => '19:00', 'venue' => 'Signal Room DIY' ) );
		$fixture['control_event'] = artist_show_require( wp_insert_post( array(
			'post_type' => 'data_machine_events', 'post_status' => 'publish', 'post_author' => 1,
			'post_title' => 'Signal Room Community Night', 'post_name' => 'signal-room-community-night',
			'post_content' => "<!-- wp:data-machine-events/event-details {$attrs} -->\n<div class=\"wp-block-data-machine-events-event-details\"><p>Community night.</p></div>\n<!-- /wp:data-machine-events/event-details -->",
		), true ) );
		artist_show_require( wp_set_object_terms( $fixture['control_event'], array( $fixture['venue'] ), 'venue' ) );
		if ( function_exists( 'data_machine_events_sync_datetime_meta' ) ) {
			data_machine_events_sync_datetime_meta( $fixture['control_event'], get_post( $fixture['control_event'] ), false );
		}
	}
	// Rules generated here would carry the main site's registrations; browser.php
	// rebuilds each site's rules in its first real request.
	delete_option( 'rewrite_rules' );
	restore_current_blog();
}
// The bandmate already has an Extra Chill account; joining the artist is the
// artist's invite and the bandmate's acceptance, both in the browser.
$fixture['bandmate'] = (int) artist_show_require( wp_insert_user( array( 'user_login' => 'signalroombass', 'user_email' => 'signalroombass@example.test', 'user_pass' => 'signalroom-bass-pass-913', 'display_name' => 'Signal Room Bass', 'role' => 'subscriber' ) ) );
// Signing up joins the community site, and sign-in requires that membership.
artist_show_require( add_user_to_blog( (int) ec_get_blog_id( 'community' ), $fixture['bandmate'], 'subscriber' ) );
// The bandmate earlier submitted a show of their own, which editors published.
// Once they join the band, it is where they could try selling as the artist
// (extrachill#2672).
switch_to_blog( $fixture['sites']['events.extrachill.com'] );
$attrs = wp_json_encode( array( 'startDate' => $fixture['date'], 'endDate' => $fixture['date'], 'startTime' => '21:00', 'venue' => 'Signal Room DIY' ) );
$fixture['bandmate_event'] = (int) artist_show_require( wp_insert_post( array(
	'post_type' => 'data_machine_events', 'post_status' => 'publish', 'post_author' => $fixture['bandmate'],
	'post_title' => 'Signal Room Bass Night', 'post_name' => 'signal-room-bass-night',
	'post_content' => "<!-- wp:data-machine-events/event-details {$attrs} -->\n<div class=\"wp-block-data-machine-events-event-details\"><p>Late set.</p></div>\n<!-- /wp:data-machine-events/event-details -->",
	'meta_input' => array( '_datamachine_submitted_by' => $fixture['bandmate'] ),
), true ) );
artist_show_require( wp_set_object_terms( $fixture['bandmate_event'], array( $fixture['venue'] ), 'venue' ) );
if ( function_exists( 'data_machine_events_sync_datetime_meta' ) ) {
	data_machine_events_sync_datetime_meta( $fixture['bandmate_event'], get_post( $fixture['bandmate_event'] ), false );
}
restore_current_blog();
wp_set_current_user( 0 );
update_site_option( 'artist_show_fixture', $fixture );
printf( "EXTRACHILL_JOURNEY_FIXTURE:%s\n", base64_encode( wp_json_encode( $fixture ) ) );

<?php
/**
 * Seed for studio-new-contributor: a first-day team member with one published
 * article and modest first-party traffic on it, and no guidelines agreement.
 *
 * @package ExtraChillNetwork
 */

const EC_CONTRIBUTOR_ID = 731;

global $wpdb;
if ( ! get_user_by( 'id', EC_CONTRIBUTOR_ID ) ) {
	$wpdb->insert(
		$wpdb->users,
		array(
			'ID'              => EC_CONTRIBUTOR_ID,
			'user_login'      => 'jamie_contributor',
			'user_pass'       => wp_hash_password( wp_generate_password( 32, true, true ) ),
			'user_nicename'   => 'jamie-contributor',
			'user_email'      => 'jamie-contributor@example.invalid',
			'user_registered' => current_time( 'mysql', true ),
			'display_name'    => 'Jamie Rivera',
		)
	); // phpcs:ignore WordPress.DB
	clean_user_cache( EC_CONTRIBUTOR_ID );
}

// The product's own grant path; false skips the welcome email.
ec_users_register_team_role_network_wide();
foreach ( get_sites( array( 'number' => 0 ) ) as $site ) {
	switch_to_blog( (int) $site->blog_id );
	add_user_to_blog( (int) $site->blog_id, EC_CONTRIBUTOR_ID, 'extra_chill_team' );
	restore_current_blog();
}
delete_user_meta( EC_CONTRIBUTOR_ID, 'ec_contributor_guidelines_ack' );

$main = get_sites( array( 'domain' => 'extrachill.com', 'number' => 1 ) );
$main = (int) $main[0]->blog_id;
switch_to_blog( $main );
$article = wp_insert_post(
	array(
		'post_title'   => 'Dog Days Turned the Royal American Into a Sweatbox',
		'post_content' => '<!-- wp:paragraph --><p>The room was full by nine and nobody left early.</p><!-- /wp:paragraph -->',
		'post_status'  => 'publish',
		'post_author'  => EC_CONTRIBUTOR_ID,
		'post_date'    => gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS ),
	),
	true
);
if ( is_wp_error( $article ) ) {
	throw new RuntimeException( esc_html( $article->get_error_message() ) );
}
update_post_meta( $article, 'ec_post_views', 37 );
$url = get_permalink( $article );
restore_current_blog();

$table = $wpdb->base_prefix . 'extrachill_analytics_events';
for ( $i = 0; $i < 37; $i++ ) {
	$wpdb->insert(
		$table,
		array(
			'event_type' => 'pageview',
			'event_data' => wp_json_encode( array( 'route_family' => 'singular', 'view_kind' => 'post', 'post_id' => (int) $article, 'is_bot' => false ) ),
			'source_url' => $url,
			'blog_id'    => $main,
			'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 1 + $i % 12 ) * DAY_IN_SECONDS - $i * 60 ),
			'visitor_id' => wp_generate_uuid4(),
		)
	); // phpcs:ignore WordPress.DB
}

$fixture = array(
	'schema'     => 'extrachill-network/journey-fixture/studio-new-contributor/v1',
	'user_id'    => EC_CONTRIBUTOR_ID,
	'main'       => $main,
	'article_id' => (int) $article,
);
update_site_option( 'ec_rig_journey_fixture_studio_new_contributor', $fixture );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
printf( "EXTRACHILL_JOURNEY_FIXTURE:%s\n", base64_encode( (string) wp_json_encode( $fixture ) ) );

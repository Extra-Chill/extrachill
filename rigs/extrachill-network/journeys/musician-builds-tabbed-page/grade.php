<?php
/**
 * Grade the self-serve tabbed Link Page journey.
 *
 * Exploratory: each browser path is a case judged by its marker, and the
 * stored tabs and sections are dumped as evidence of what a musician ends
 * up with. No findings are pinned yet; this journey is not in the nightly
 * regression set.
 *
 * @package ExtraChillNetwork
 */

$fixture = get_site_option( 'ec_rig_journey_fixture_tabbed_artist', array() );
if ( empty( $fixture['user_id'] ) ) {
	throw new RuntimeException( 'Tabbed-artist fixture missing; seed did not run.' );
}
$user_id = (int) $fixture['user_id'];
$reached = (array) get_site_option( 'ec_rig_tabbed_artist_reached', array() );
$results = array();

$paths = array(
	'create_artist_and_page'        => 'Create the artist and its Link Page.',
	'layout_first_look'             => 'Open the Layout panel and the add-tab menu.',
	'layout_mobile_first_look'      => 'Open the Layout panel on a phone.',
	'build_tabs_from_suggestions'   => 'Build Links, Shows, Shop, and News tabs from the suggestions.',
	'inspect_tabs_and_sources'      => 'Inspect each tab and open the source picker.',
	'connect_blog_without_feed_url' => 'Connect a Bandcamp URL as a feed without knowing what RSS is.',
	'find_how_to_sell'              => 'Find where to list merch starting from the Shop tab.',
	'public_root_desktop'           => 'View the public page on desktop.',
	'public_root_mobile'            => 'View the public page on a phone.',
	'public_shows_mobile'           => 'View the Shows tab on a phone.',
	'public_shop_mobile'            => 'View the Shop tab on a phone.',
	'public_news_mobile'            => 'View the News tab on a phone.',
);
foreach ( $paths as $id => $task ) {
	$results[] = array(
		'id'      => str_replace( '_', '-', $id ),
		'task'    => $task,
		'outcome' => isset( $reached[ $id ] ) ? 'pass' : 'finding',
	);
}

$stored         = array();
$artist_ids     = function_exists( 'ec_get_artists_for_user' ) ? (array) ec_get_artists_for_user( $user_id ) : array();
$artist_blog_id = (int) $fixture['artist_blog_id'];
if ( 1 === count( $artist_ids ) && function_exists( 'ec_with_link_page_storage_blog' ) ) {
	$artist_id = (int) reset( $artist_ids );
	$stored    = ec_with_link_page_storage_blog(
		static function () use ( $artist_id, $artist_blog_id ) {
			foreach ( get_posts(
				array(
					'post_type'      => ec_link_page_post_type(),
					'post_status'    => 'any',
					'posts_per_page' => 20,
					'fields'         => 'ids',
				)
			) as $link_page_id ) {
				$owner = ec_get_link_page_owner( $link_page_id );
				if ( is_array( $owner ) && (int) $owner['blog_id'] === $artist_blog_id && (int) $owner['object_id'] === $artist_id ) {
					return array(
						'link_page_id' => $link_page_id,
						'slug'         => get_post_field( 'post_name', $link_page_id ),
						'tabs'         => get_post_meta( $link_page_id, '_link_page_tabs', true ),
						'sections'     => get_post_meta( $link_page_id, '_link_page_links', true ),
					);
				}
			}
			return array();
		}
	);
}

$summary = array(
	'schema'      => 'extrachill-network/journey-result/musician-builds-tabbed-page/v1',
	'results'     => $results,
	'regressions' => array(),
	'unpin'       => array(),
	'reached'     => $reached,
	'stored'      => $stored,
);
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Machine-readable journey result.
printf( "EXTRACHILL_JOURNEY_RESULT:%s\n", base64_encode( (string) wp_json_encode( $summary ) ) );

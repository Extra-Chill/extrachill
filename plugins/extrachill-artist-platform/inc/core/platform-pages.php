<?php
/**
 * Required Artist Platform pages.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * Create required pages for the artist platform.
 *
 * Creates pages with appropriate blocks if they don't already exist.
 * Called on plugin activation and admin_init with version check.
 */
function extrachill_artist_platform_create_pages() {
	$pages = array(
		'create-artist'    => array(
			'title'   => 'Create Artist',
			'content' => '<!-- wp:extrachill/artist-creator /-->',
		),
		'manage-artist'    => array(
			'title'   => 'Manage Artist',
			'content' => '<!-- wp:extrachill/artist-manager /-->',
		),
		'manage-link-page' => array(
			'title'   => 'Manage Link Page',
			'content' => '<!-- wp:extrachill/link-page-editor /-->',
		),
		'analytics'        => array(
			'title'   => 'Analytics',
			'content' => '<!-- wp:extrachill/artist-analytics /-->',
		),
	);

	foreach ( $pages as $slug => $page_data ) {
		$existing_page = get_page_by_path( $slug );
		if ( ! $existing_page ) {
			wp_insert_post(
				array(
					'post_title'   => $page_data['title'],
					'post_name'    => $slug,
					'post_content' => $page_data['content'],
					'post_status'  => 'publish',
					'post_type'    => 'page',
				)
			);
		}
	}
}

/**
 * Run page creation on admin_init with version check.
 *
 * Ensures pages are created on plugin upgrades, not just fresh activations.
 */
function extrachill_artist_platform_maybe_create_pages() {
	$current_version = EXTRACHILL_ARTIST_PLATFORM_VERSION;
	$stored_version  = get_option( 'extrachill_artist_platform_pages_version', '0' );

	if ( version_compare( $stored_version, $current_version, '<' ) ) {
		extrachill_artist_platform_create_pages();
		update_option( 'extrachill_artist_platform_pages_version', $current_version );
	}
}
add_action( 'admin_init', 'extrachill_artist_platform_maybe_create_pages' );

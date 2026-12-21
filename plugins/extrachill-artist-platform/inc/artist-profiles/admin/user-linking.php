<?php
/**
 * Core Artist-User Relationship Functions
 *
 * Bidirectional relationship management between users and artist profiles.
 * This plugin owns both the relationship domain and its operator tooling.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/membership.php';

/**
 * Lists artist-user relationships for network administration.
 *
 * @param string $view   View mode: artists or users.
 * @param string $search Optional search term.
 * @return array|WP_Error Relationship rows or an artist-site configuration error.
 */
function ec_get_artist_relationships_for_admin( $view = 'artists', $search = '' ) {
	$artist_blog_id = ec_get_blog_id( 'artist' );
	if ( ! $artist_blog_id ) {
		return new WP_Error( 'no_artist_site', __( 'Artist site not configured.', 'extrachill-artist-platform' ), array( 'status' => 400 ) );
	}

	return ec_artist_contract_admin_relationships( 'users' === $view ? 'users' : 'artists', sanitize_text_field( $search ), (int) $artist_blog_id );
}

/**
 * Finds active artist memberships whose artist post no longer exists.
 *
 * @return array|WP_Error Orphan rows or an artist-site configuration error.
 */
function ec_get_orphaned_artist_relationships() {
	$artist_blog_id = ec_get_blog_id( 'artist' );
	if ( ! $artist_blog_id ) {
		return new WP_Error( 'no_artist_site', __( 'Artist site not configured.', 'extrachill-artist-platform' ), array( 'status' => 400 ) );
	}

	return ec_artist_contract_orphaned_relationships( (int) $artist_blog_id );
}

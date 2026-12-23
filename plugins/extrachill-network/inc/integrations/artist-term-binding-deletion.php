<?php
/**
 * Clean Artist Platform bindings when a main-site artist term is deleted.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/**
 * Remove the Artist-side reference to a deleting main-site artist term.
 *
 * @param int    $term_id  Term ID being deleted.
 * @param string $taxonomy Taxonomy slug.
 * @return void
 */
function extrachill_network_delete_artist_term_profile_binding( $term_id, $taxonomy ) {
	$term_id = (int) $term_id;
	if ( 'artist' !== $taxonomy || $term_id <= 0 ) {
		return;
	}

	$main_blog_id = (int) ec_get_blog_id( 'main' );
	if ( $main_blog_id <= 0 || get_current_blog_id() !== $main_blog_id || ! function_exists( 'extrachill_artist_remove_deleted_term_binding' ) ) {
		return;
	}

	$profile_id = (int) get_term_meta( $term_id, '_artist_profile_id', true );

	extrachill_artist_remove_deleted_term_binding( $term_id, $profile_id );
}
add_action( 'pre_delete_term', 'extrachill_network_delete_artist_term_profile_binding', 10, 2 );

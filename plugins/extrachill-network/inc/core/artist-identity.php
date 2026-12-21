<?php
/**
 * Network-wide cache lifecycle wiring for the Artist Platform site contract.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

/** Register cache invalidation after the artist contract has loaded. */
function ec_artist_identity_boot_cache() {
	if ( ! ec_site_contract_loaded( 'artist' ) ) {
		return;
	}
	require_once dirname( EXTRACHILL_ARTIST_PLATFORM_CONTRACT_FILE ) . '/inc/core/artist-contract-cache-hooks.php';
	ec_artist_identity_register_cache_group();

	add_action( 'added_post_meta', 'ec_artist_identity_post_meta_changed', 10, 3 );
	add_action( 'updated_post_meta', 'ec_artist_identity_post_meta_changed', 10, 3 );
	add_action( 'deleted_post_meta', 'ec_artist_identity_post_meta_changed', 10, 3 );
	add_action( 'clean_post_cache', 'ec_artist_identity_post_cache_cleaned', 10, 2 );
	add_action( 'added_term_meta', 'ec_artist_identity_term_meta_changed', 10, 3 );
	add_action( 'updated_term_meta', 'ec_artist_identity_term_meta_changed', 10, 3 );
	add_action( 'deleted_term_meta', 'ec_artist_identity_term_meta_changed', 10, 3 );
	add_action( 'created_term', 'ec_artist_identity_term_changed', 10, 3 );
	add_action( 'edited_term', 'ec_artist_identity_term_changed', 10, 3 );
	add_action( 'delete_term', 'ec_artist_identity_term_changed', 10, 3 );
}

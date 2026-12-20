<?php
/**
 * Artist site contract internals, loaded on demand.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ec_artist_identity_register_cache_group' ) ) {
	/**
	 * Register the artist identity cache group as network-global.
	 *
	 * Keys are not blog-scoped. Every blog reads the same record, and one
	 * invalidation retires it for all of them.
	 *
	 * @return void
	 */
	function ec_artist_identity_register_cache_group() {
		if ( function_exists( 'wp_cache_add_global_groups' ) ) {
			wp_cache_add_global_groups( array( EC_ARTIST_IDENTITY_CACHE_GROUP ) );
		}
	}
}

if ( ! function_exists( 'ec_artist_identity_post_meta_changed' ) ) {
	/**
	 * Forget identities when binding or thumbnail post meta changes on the artist blog.
	 *
	 * Runs in every request, so writes made after switching into the artist blog
	 * from another blog are covered too.
	 *
	 * @param int|int[] $meta_ids  Meta ID(s). Unused.
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 * @return void
	 */
	function ec_artist_identity_post_meta_changed( $meta_ids, $object_id, $meta_key ) {
		unset( $meta_ids );
		if ( '_artist_term_id' !== $meta_key && '_thumbnail_id' !== $meta_key ) {
			return;
		}
		if ( get_current_blog_id() !== (int) ec_get_blog_id( 'artist' ) ) {
			return;
		}
		if ( '_thumbnail_id' === $meta_key && 'artist_profile' !== get_post_type( (int) $object_id ) ) {
			return;
		}
		ec_forget_artist_identity( (int) $object_id, 0 );
	}
}

if ( ! function_exists( 'ec_artist_identity_post_cache_cleaned' ) ) {
	/**
	 * Forget identities when an artist profile's post cache is cleaned.
	 *
	 * WordPress cleans the post cache on every insert, update, status change and
	 * delete. Artist Platform forgets identities from its own lifecycle hooks,
	 * but it is only loaded on the artist blog. This hook also covers profile
	 * writes made after switching into the artist blog from another blog.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 * @return void
	 */
	function ec_artist_identity_post_cache_cleaned( $post_id, $post = null ) {
		if ( ! $post instanceof WP_Post || 'artist_profile' !== $post->post_type ) {
			return;
		}
		if ( get_current_blog_id() !== (int) ec_get_blog_id( 'artist' ) ) {
			return;
		}
		ec_forget_artist_identity( (int) $post_id, 0 );
	}
}

if ( ! function_exists( 'ec_artist_identity_term_meta_changed' ) ) {
	/**
	 * Forget identities when the term-side binding pointer changes on the main blog.
	 *
	 * @param int|int[] $meta_ids  Meta ID(s). Unused.
	 * @param int       $object_id Term ID.
	 * @param string    $meta_key  Meta key.
	 * @return void
	 */
	function ec_artist_identity_term_meta_changed( $meta_ids, $object_id, $meta_key ) {
		unset( $meta_ids );
		if ( '_artist_profile_id' !== $meta_key || get_current_blog_id() !== (int) ec_get_blog_id( 'main' ) ) {
			return;
		}
		ec_forget_artist_identity( 0, (int) $object_id );
	}
}

if ( ! function_exists( 'ec_artist_identity_term_changed' ) ) {
	/**
	 * Forget identities when a main-blog artist term is created, edited or deleted.
	 *
	 * Artist Platform is not loaded on the main blog, so the network owns this hook.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID. Unused.
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	function ec_artist_identity_term_changed( $term_id, $tt_id, $taxonomy ) {
		unset( $tt_id );
		if ( 'artist' !== $taxonomy || get_current_blog_id() !== (int) ec_get_blog_id( 'main' ) ) {
			return;
		}
		ec_forget_artist_identity( 0, (int) $term_id );
	}
}

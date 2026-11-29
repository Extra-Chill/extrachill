<?php
/**
 * One-time materialization of artist titles, bios and images on legacy Link Pages.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * Backfill a batch on the Link Page storage blog; never replace a page value.
 *
 * @param bool $apply  Whether to write changes.
 * @param int  $offset Number of pages already scanned.
 * @return array|WP_Error Batch result.
 */
function ec_artist_backfill_link_page_content( bool $apply = false, int $offset = 0 ) {
	if ( ! function_exists( 'ec_with_link_page_storage_blog' ) || ! class_exists( \ExtraChillArtistPlatform\Artist_Link_Pages::class ) ) {
		return new WP_Error( 'link_pages_runtime_unavailable', 'The Link Pages runtime is not loaded.' );
	}
	return ec_with_link_page_storage_blog(
		static function () use ( $apply, $offset ) {
			$pages  = get_posts(
				array(
					'post_type'      => ec_link_page_post_type(),
					'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'posts_per_page' => 100,
					'offset'         => $offset,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			$result = array(
				'changes'     => array(),
				'errors'      => array(),
				'next_offset' => count( $pages ) === 100 ? $offset + 100 : null,
			);
			foreach ( $pages as $page ) {
				$fields = ec_with_link_page_lock_scope(
					(int) $page,
					static function () use ( $page, $apply ) {
						return ec_artist_backfill_link_page_content_locked( (int) $page, $apply );
					},
					'generic'
				);
				if ( is_wp_error( $fields ) ) {
					$result['errors'][ $page ] = $fields->get_error_message();
				} elseif ( $fields ) {
					$result['changes'][ $page ] = $fields;
				}
			}
			return $result;
		}
	);
}

/**
 * Compute or apply missing fields under the page lock on the storage blog.
 *
 * @param int  $page  Link Page ID.
 * @param bool $apply Whether to write changes.
 * @return array|WP_Error Changed field names or error.
 */
function ec_artist_backfill_link_page_content_locked( int $page, bool $apply ) {
	$owner = ec_get_link_page_owner( $page );
	if ( is_wp_error( $owner ) ) {
		return 'link_page_owner_not_found' === $owner->get_error_code() ? array() : $owner;
	}
	$blog = (int) ec_get_blog_id( 'artist' );
	if ( 'post' !== $owner['kind'] || 'artist_profile' !== $owner['subtype'] || $blog !== (int) $owner['blog_id'] ) {
		return array();
	}
	$artist  = (int) $owner['object_id'];
	$current = ec_read_link_page_persistence( $page );
	if ( is_wp_error( $current ) ) {
		return $current;
	}
	// The page post_title is owned for rendering, but legacy pages without
	// explicit title meta still need the one-time migration.
	$has_display_title = '' !== trim( (string) get_post_meta( $page, '_link_page_display_title', true ) );
	if ( $has_display_title && '' !== trim( $current['bio'] ) && $current['profile_image_id'] ) {
		return array();
	}
	$source = ec_with_blog(
		$blog,
		static function () use ( $artist ) {
			$post = get_post( $artist );
			if ( ! $post || 'artist_profile' !== $post->post_type || 'trash' === $post->post_status ) {
				return new WP_Error( 'invalid_artist_profile', 'The Link Page owner is not an active artist profile.' );
			}
			return array(
				'title'    => sanitize_text_field( $post->post_title ),
				'bio'      => ec_artist_link_page_seed_bio( $post ),
				'image_id' => (int) get_post_thumbnail_id( $artist ),
			);
		}
	);
	if ( is_wp_error( $source ) ) {
		return $source;
	}
	$changes = array();
	if ( ! $has_display_title && '' !== $source['title'] ) {
		$changes['display_title'] = wp_slash( $source['title'] );
	}
	if ( '' === trim( $current['bio'] ) && '' !== $source['bio'] ) {
		$changes['bio'] = wp_slash( $source['bio'] );
	}
	if ( ! $current['profile_image_id'] && $source['image_id'] ) {
		$local = ec_artist_materialize_profile_image( $blog, $source['image_id'], 0, $apply );
		if ( is_wp_error( $local ) ) {
			return $local;
		}
		$changes['profile_image_id'] = $local;
	}
	if ( $apply && $changes ) {
		$saved = ec_save_link_page_persistence_composed_locked( $page, $changes, '__return_true' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		ec_purge_link_page_after_mutation( $page );
	}
	return array_keys( $changes );
}

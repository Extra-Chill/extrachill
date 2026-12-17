<?php
/**
 * Targeted full-page cache invalidation for event changes.
 *
 * @package ExtraChillEvents
 */

use ExtraChillEvents\Abilities\TicketAbilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'extrachill_cache_post_change_urls', 'extrachill_events_cache_invalidation_urls', 10, 3 );
add_action( 'extrachill_events_venue_booking_config_updated', 'extrachill_events_purge_booking_archive_cache', 10, 1 );

/**
 * Purge cached event pages when ticket settings or cancellation change.
 *
 * @param int|int[] $meta_ids Metadata row ID(s).
 * @param int       $post_id  Changed post ID.
 * @param string    $meta_key Changed metadata key.
 */
function extrachill_events_purge_ticket_offer_cache( $meta_ids, $post_id, $meta_key ): void {
	if ( ! class_exists( TicketAbilities::class ) || ! in_array( $meta_key, array( TicketAbilities::META_KEY, TicketAbilities::CANCELLED_META ), true ) ) {
		return;
	}

	if ( 'data_machine_events' === get_post_type( $post_id ) ) {
		do_action( 'extrachill_cache_purge_post', (int) $post_id );
	}
}
add_action( 'added_post_meta', 'extrachill_events_purge_ticket_offer_cache', 20, 3 );
add_action( 'updated_post_meta', 'extrachill_events_purge_ticket_offer_cache', 20, 3 );
add_action( 'deleted_post_meta', 'extrachill_events_purge_ticket_offer_cache', 20, 3 );

/**
 * Purge an artist archive when its public links change without a term edit.
 *
 * @param int|int[] $meta_ids Changed metadata row ID(s).
 * @param int       $term_id  Changed term ID.
 * @param string    $meta_key Changed metadata key.
 */
function extrachill_events_purge_artist_links_archive_cache( $meta_ids, $term_id, $meta_key ): void {
	if ( ! in_array( $meta_key, array( 'links', 'instagram' ), true ) || ! function_exists( 'extrachill_cache_delete_url' ) ) {
		return;
	}

	$artist_url = get_term_link( (int) $term_id, 'artist' );
	if ( ! is_wp_error( $artist_url ) ) {
		extrachill_cache_delete_url( $artist_url ); // Defaults to the current blog.
	}
}
add_action( 'added_term_meta', 'extrachill_events_purge_artist_links_archive_cache', 10, 3 );
add_action( 'updated_term_meta', 'extrachill_events_purge_artist_links_archive_cache', 10, 3 );
add_action( 'deleted_term_meta', 'extrachill_events_purge_artist_links_archive_cache', 10, 3 );

/** Purge the public venue archive after its booking form configuration changes. */
function extrachill_events_purge_booking_archive_cache( $venue_term_id ) {
	if ( ! function_exists( 'extrachill_cache_delete_url' ) ) {
		return;
	}

	$venue_url = get_term_link( absint( $venue_term_id ), 'venue' );
	if ( ! is_wp_error( $venue_url ) ) {
		extrachill_cache_delete_url( $venue_url ); // Defaults to the current blog.
	}
}

/**
 * Return event pages affected by an event save.
 *
 * This integration keeps Events-specific URL knowledge out of the generic
 * cache layer. Running on both pre_post_update and save_post captures old and
 * new taxonomy assignments when an event moves between terms.
 *
 * @param null|array $urls      URLs supplied by another integration.
 * @param int        $post_id   Changed post ID.
 * @param string     $post_type Changed post type.
 * @return null|array Exact URLs to invalidate, or null for the default purge.
 */
function extrachill_events_cache_invalidation_urls( $urls, $post_id, $post_type ) {
	if ( ! defined( 'DATA_MACHINE_EVENTS_POST_TYPE' ) || DATA_MACHINE_EVENTS_POST_TYPE !== $post_type ) {
		return $urls;
	}

	$urls = array(
		home_url( '/' ),
		home_url( '/all/' ),
		home_url( '/location/' ),
		get_permalink( $post_id ),
		get_post_type_archive_link( $post_type ),
	);

	foreach ( array( 'location', 'venue', 'artist', 'festival' ) as $taxonomy ) {
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			continue;
		}

		foreach ( $terms as $term ) {
			$term_url = get_term_link( $term );
			if ( is_wp_error( $term_url ) ) {
				continue;
			}

			$urls[] = $term_url;
			if ( 'location' === $taxonomy ) {
				foreach ( array( 'tonight', 'this-weekend', 'this-week' ) as $scope ) {
					$urls[] = trailingslashit( $term_url ) . $scope . '/';
				}
			}
		}
	}

	return array_values( array_unique( array_filter( $urls ) ) );
}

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
 * Purge the off-site pages that list an event's ticket offer.
 *
 * Artist profiles and Link Pages show each upcoming show's native ticket offer
 * from Events, and both are page-cached on their own sites. Every offer change
 * (ticket settings, cancellation, sales, refunds) already requests a targeted
 * purge of the event, so follow it with the profiles and Link Pages of the
 * event's artists, venues and promoters. Stored Upcoming Shows sections are
 * rebuilt as well, which purges their Link Page again.
 *
 * @param int $post_id Purged post ID.
 */
function extrachill_events_purge_offer_listing_cache( $post_id ): void {
	$post_id = (int) $post_id;
	if ( $post_id < 1 || ! function_exists( 'ec_get_blog_id' ) || get_current_blog_id() !== (int) ec_get_blog_id( 'events' ) || 'data_machine_events' !== get_post_type( $post_id ) ) {
		return;
	}

	$owners      = extrachill_events_offer_listing_owners( $post_id );
	$artist_blog = (int) ec_get_blog_id( 'artist' );
	if ( $artist_blog > 0 && $owners['profiles'] && function_exists( 'extrachill_cache_delete_url' ) ) {
		// Cache entries are stored per blog; the delete defaults to the current one.
		switch_to_blog( $artist_blog );
		try {
			foreach ( $owners['profiles'] as $url ) {
				extrachill_cache_delete_url( $url );
			}
		} finally {
			restore_current_blog();
		}
	}

	if ( function_exists( 'ec_get_link_page_id_for_owner' ) && function_exists( 'ec_with_link_page_storage_blog' ) ) {
		foreach ( $owners['references'] as $reference ) {
			$link_page_id = ec_get_link_page_id_for_owner( $reference );
			if ( is_int( $link_page_id ) && $link_page_id > 0 ) {
				// Link Pages own their public URLs (including tabs) on their storage site.
				ec_with_link_page_storage_blog(
					static function () use ( $link_page_id ) {
						do_action( 'extrachill_cache_purge_post', $link_page_id );
					}
				);
			}
		}
	}

	if ( function_exists( 'extrachill_events_queue_upcoming_shows_owner_refresh' ) ) {
		extrachill_events_queue_upcoming_shows_owner_refresh( $owners['artist_references'] );
	}
}
add_action( 'extrachill_cache_purge_post', 'extrachill_events_purge_offer_listing_cache', 20, 1 );

/**
 * Artist profiles and Link Page owners that list an event.
 *
 * Must be called on the Events site. Artists resolve through the canonical
 * artist mapping to their bound, published profile.
 *
 * @param int $event_id Event post ID.
 * @return array{profiles:string[],references:string[],artist_references:string[]} Profile URLs and Link Page owner references.
 */
function extrachill_events_offer_listing_owners( int $event_id ): array {
	$owners      = array(
		'profiles'          => array(),
		'references'        => array(),
		'artist_references' => array(),
	);
	$events_blog = get_current_blog_id();
	$main_blog   = (int) ec_get_blog_id( 'main' );
	$artist_blog = (int) ec_get_blog_id( 'artist' );

	foreach ( array( 'artist', 'venue', 'promoter' ) as $taxonomy ) {
		$terms = get_the_terms( $event_id, $taxonomy );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			continue;
		}
		foreach ( $terms as $term ) {
			if ( 'artist' !== $taxonomy ) {
				$owners['references'][] = sprintf( 'term:%d:%s:%d', $events_blog, $taxonomy, (int) $term->term_id );
				continue;
			}
			if ( $main_blog < 1 || $artist_blog < 1 || ! function_exists( 'extrachill_events_read_artist_mapping_claims' ) || ! function_exists( 'ec_get_artist_identity' ) ) {
				continue;
			}
			switch_to_blog( $main_blog );
			try {
				$claims = extrachill_events_read_artist_mapping_claims( (int) $term->term_id );
			} finally {
				restore_current_blog();
			}
			foreach ( is_wp_error( $claims ) ? array() : $claims as $canonical_id ) {
				$identity = ec_get_artist_identity( array( 'term_id' => (int) $canonical_id ) );
				if ( empty( $identity['profile_id'] ) || empty( $identity['binding_valid'] ) ) {
					continue;
				}
				if ( ! empty( $identity['permalink'] ) ) {
					$owners['profiles'][] = (string) $identity['permalink'];
				}
				$reference                     = sprintf( 'post:%d:artist_profile:%d', $artist_blog, (int) $identity['profile_id'] );
				$owners['references'][]        = $reference;
				$owners['artist_references'][] = $reference;
			}
		}
	}

	return array_map( static fn( $values ) => array_values( array_unique( $values ) ), $owners );
}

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

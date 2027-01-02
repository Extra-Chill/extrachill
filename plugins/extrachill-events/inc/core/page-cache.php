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
 * Purge cached event pages when public metadata changes without a post save.
 *
 * @param int|int[] $meta_ids Metadata row ID(s).
 * @param int       $post_id  Changed post ID.
 * @param string    $meta_key Changed metadata key.
 */
function extrachill_events_purge_post_meta_cache( $meta_ids, $post_id, $meta_key ): void {
	$permalink_only = in_array( $meta_key, array( '_event_room', '_thumbnail_id' ), true );
	if ( ! $permalink_only && ( ! class_exists( TicketAbilities::class ) || ! in_array( $meta_key, array( TicketAbilities::META_KEY, TicketAbilities::CANCELLED_META ), true ) ) ) {
		return;
	}

	if ( 'data_machine_events' !== get_post_type( $post_id ) ) {
		return;
	}

	if ( $permalink_only ) {
		do_action( 'extrachill_cache_purge_post', (int) $post_id, true );
	} else {
		do_action( 'extrachill_cache_purge_post', (int) $post_id );
	}
}
add_action( 'added_post_meta', 'extrachill_events_purge_post_meta_cache', 20, 3 );
add_action( 'updated_post_meta', 'extrachill_events_purge_post_meta_cache', 20, 3 );
add_action( 'deleted_post_meta', 'extrachill_events_purge_post_meta_cache', 20, 3 );

/**
 * Purge after update-event changes term assignments without saving the post.
 *
 * Observe the completed update, not individual relationship writes: replacing
 * a term can both add and remove relationships in the same operation.
 *
 * @param array      $context Event update context.
 * @param array|null $result  Event update result, if available.
 */
function extrachill_events_purge_updated_event_terms_cache( array $context, ?array $result ): void {
	if ( 'updated' !== ( $result['status'] ?? '' ) || ! array_intersect( array( 'artists', 'promoters', 'venue' ), $result['updated_fields'] ?? array() ) ) {
		return;
	}

	$post_id = (int) $context['post_id'];
	if ( 'data_machine_events' === get_post_type( $post_id ) ) {
		do_action( 'extrachill_cache_purge_post', $post_id, true );
	}
}
add_action( 'datamachine_events_after_event_update_persistence', 'extrachill_events_purge_updated_event_terms_cache', 20, 2 );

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
 * @param int  $post_id        Purged post ID.
 * @param bool $permalink_only Whether to skip invalidation of related pages.
 */
function extrachill_events_purge_offer_listing_cache( $post_id, $permalink_only = false ): void {
	if ( true === $permalink_only ) {
		return;
	}

	$post_id = (int) $post_id;
	if ( $post_id < 1 || get_current_blog_id() !== (int) ec_get_blog_id( 'events' ) || 'data_machine_events' !== get_post_type( $post_id ) ) {
		return;
	}

	$owners      = extrachill_events_offer_listing_owners( $post_id );
	$artist_blog = (int) ec_get_blog_id( 'artist' );
	if ( $artist_blog > 0 && $owners['profiles'] ) {
		foreach ( $owners['profiles'] as $url ) {
			extrachill_cache_delete_url( $url, $artist_blog );
		}
	}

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
add_action( 'extrachill_cache_purge_post', 'extrachill_events_purge_offer_listing_cache', 20, 2 );

/**
 * Artist profiles and Link Page owners that list an event.
 *
 * Must be called on the Events site. Artists resolve through the canonical
 * artist mapping to their bound, published profile.
 *
 * @param int $event_id Event post ID.
 * @return array{profiles:string[],references:string[]} Profile URLs and Link Page owner references.
 */
function extrachill_events_offer_listing_owners( int $event_id ): array {
	$owners      = array(
		'profiles'   => array(),
		'references' => array(),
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
			if ( $main_blog < 1 || $artist_blog < 1 ) {
				continue;
			}
			$claims = ec_artist_events_mapping_claims( (int) $term->term_id );
			foreach ( is_wp_error( $claims ) ? array() : $claims as $canonical_id ) {
				$identity = ec_get_artist_identity( array( 'term_id' => (int) $canonical_id ) );
				if ( empty( $identity['profile_id'] ) || empty( $identity['binding_valid'] ) ) {
					continue;
				}
				if ( ! empty( $identity['permalink'] ) ) {
					$owners['profiles'][] = (string) $identity['permalink'];
				}
				$owners['references'][] = sprintf( 'post:%d:artist_profile:%d', $artist_blog, (int) $identity['profile_id'] );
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
	if ( ! in_array( $meta_key, array( 'links', 'instagram' ), true ) ) {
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

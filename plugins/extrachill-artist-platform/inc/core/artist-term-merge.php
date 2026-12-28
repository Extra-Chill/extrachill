<?php
/**
 * Protect artist identity references during a Data Machine term merge.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * Check stored references, not slug matches or lookups that repair bindings.
 *
 * @param array   $blockers Existing merge blockers.
 * @param WP_Term $source Term about to be deleted.
 * @return array Merge blockers.
 */
function ec_artist_term_merge_blockers( array $blockers, WP_Term $source ): array {
	if ( 'artist' !== $source->taxonomy || ! function_exists( 'ec_get_blog_id' ) ) {
		return $blockers;
	}

	$site    = get_current_blog_id();
	$term_id = (int) $source->term_id;
	if ( (int) ec_get_blog_id( 'main' ) === $site ) {
		$artist_site = (int) ec_get_blog_id( 'artist' );
		if ( (int) get_term_meta( $term_id, '_artist_profile_id', true ) > 0 || ( $artist_site > 0 && get_site( $artist_site ) && extrachill_artist_contract_run(
			static fn() => get_posts(
				array(
					'post_type'      => 'artist_profile',
					'post_status'    => array_values( get_post_stati() ),
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'posts_per_page' => 1,
					'meta_key'       => '_artist_term_id',
					'meta_value'     => (string) $term_id,
				)
			),
			$artist_site
		) ) ) {
			$blockers[] = array(
				'code'    => 'artist_profile_binding',
				'message' => __( 'The source artist term is linked to an artist profile.', 'extrachill-artist-platform' ),
			);
		}
		$mapped = (int) get_term_meta( $term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, true ) > 0;
	} elseif ( (int) ec_get_blog_id( 'events' ) === $site ) {
		$mapped = ec_artist_events_mapping_claims( $term_id );
		if ( ec_artist_term_has_claim( $term_id ) ) {
			$blockers[] = array(
				'code'    => 'artist_claim',
				'message' => __( 'The source artist term is linked to an artist claim.', 'extrachill-artist-platform' ),
			);
		}
	} else {
		return $blockers;
	}

	if ( is_wp_error( $mapped ) ) {
		$blockers[] = array(
			'code'    => 'artist_mapping_unavailable',
			'message' => $mapped->get_error_message(),
		);
	} elseif ( $mapped ) {
		$blockers[] = array(
			'code'    => 'artist_events_mapping',
			'message' => __( 'The source artist term has a main-site to Events artist mapping.', 'extrachill-artist-platform' ),
		);
	}

	return $blockers;
}

/**
 * Check the Events claim anchor, including historical claims.
 *
 * @param int $term_id Events artist term ID.
 * @return bool Whether a claim references the term.
 */
function ec_artist_term_has_claim( int $term_id ): bool {
	global $wpdb;
	if ( ! class_exists( \ExtraChill\Users\Teams\TeamMembershipRepository::class ) ) {
		return false;
	}

	$table = \ExtraChill\Users\Teams\TeamMembershipRepository::claims_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Optional owner table may not be installed.
	if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check live source references before deletion.
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE team_type = %s AND team_id = %d LIMIT 1', $table, EC_ARTIST_CLAIM_TEAM_TYPE, $term_id ) );
}

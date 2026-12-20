<?php
/**
 * Artist site contract internals, loaded on demand.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ec_artist_contract_claim_read_events_term' ) ) {
	/**
	 * Read an Events artist term.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return array{id:int,name:string,slug:string}|array{}
	 */
	function ec_artist_contract_claim_read_events_term( int $events_term_id ): array {
		$events_blog_id = (int) ec_get_blog_id( 'events' );
		if ( $events_term_id < 1 || $events_blog_id < 1 ) {
			return array();
		}
		switch_to_blog( $events_blog_id );
		try {
			$term = get_term( $events_term_id, 'artist' );
			if ( ! $term instanceof WP_Term || 'artist' !== $term->taxonomy ) {
				return array();
			}
			return array(
				'id'   => (int) $term->term_id,
				'name' => html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ),
				'slug' => (string) $term->slug,
			);
		} finally {
			restore_current_blog();
		}
	}
}

if ( ! function_exists( 'ec_artist_contract_claim_canonical_term_id' ) ) {
	/**
	 * Find the canonical main-site artist term for an Events artist term.
	 *
	 * An explicit Events mapping wins. Otherwise a main term with the same exact
	 * slug is the canonical artist unless it is already mapped to a different
	 * Events term.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return int|WP_Error Main term ID, 0 when none exists yet, or a conflict.
	 */
	function ec_artist_contract_claim_canonical_term_id( int $events_term_id ) {
		$events = ec_artist_contract_claim_read_events_term( $events_term_id );
		if ( empty( $events ) ) {
			return ec_artist_claim_invalid_term_error();
		}
		$main_blog_id = (int) ec_get_blog_id( 'main' );
		if ( $main_blog_id < 1 ) {
			return new WP_Error( 'artist_claim_site_unavailable', __( 'The main site is unavailable.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
		}
		switch_to_blog( $main_blog_id );
		try {
			// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One indexed mapping value.
			$mapped = get_terms(
				array(
					'taxonomy'      => 'artist',
					'hide_empty'    => false,
					'fields'        => 'ids',
					'number'        => 2,
					'meta_key'      => EC_ARTIST_CLAIM_EVENTS_MAPPING_META,
					'meta_value'    => (string) $events_term_id,
					'cache_results' => false,
				)
			);
			// phpcs:enable
			if ( is_wp_error( $mapped ) ) {
				return $mapped;
			}
			if ( count( $mapped ) > 1 ) {
				return ec_artist_claim_mapping_conflict_error();
			}
			if ( 1 === count( $mapped ) ) {
				return (int) $mapped[0];
			}
			$same_slug = get_term_by( 'slug', $events['slug'], 'artist' );
			if ( ! $same_slug instanceof WP_Term ) {
				return 0;
			}
			$mapped_to = absint( get_term_meta( (int) $same_slug->term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, true ) );
			if ( $mapped_to > 0 && $mapped_to !== $events_term_id ) {
				return ec_artist_claim_mapping_conflict_error();
			}
			return (int) $same_slug->term_id;
		} finally {
			restore_current_blog();
		}
	}
}

if ( ! function_exists( 'ec_artist_contract_claim_bound_profile_id' ) ) {
	/**
	 * The artist profile reciprocally bound to a canonical main term, without locking.
	 *
	 * @param int $canonical_term_id Main artist term ID.
	 * @return int Profile ID, or 0 when the term is unbound or one-sided.
	 */
	function ec_artist_contract_claim_bound_profile_id( int $canonical_term_id ): int {
		$blog_ids = ec_artist_binding_blog_ids();
		if ( $canonical_term_id < 1 || empty( $blog_ids ) ) {
			return 0;
		}
		$term = ec_artist_binding_read_term( $canonical_term_id, $blog_ids['main'] );
		if ( empty( $term ) || $term['profile_id'] < 1 ) {
			return 0;
		}
		$profile = ec_artist_binding_read_profile( $term['profile_id'], $blog_ids['artist'] );
		$live    = ! empty( $profile ) && ! in_array( $profile['status'], array( 'trash', 'auto-draft' ), true );
		return $live && $profile['term_id'] === $canonical_term_id ? (int) $profile['id'] : 0;
	}
}

if ( ! function_exists( 'ec_artist_contract_claim_term_state' ) ) {
	/**
	 * Where an Events artist term stands: its canonical term and bound profile.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
	 */
	function ec_artist_contract_claim_term_state( int $events_term_id ) {
		$canonical = ec_artist_contract_claim_canonical_term_id( $events_term_id );
		if ( is_wp_error( $canonical ) ) {
			return $canonical;
		}
		return array(
			'canonical_term_id' => $canonical,
			'artist_id'         => $canonical > 0 ? ec_artist_contract_claim_bound_profile_id( $canonical ) : 0,
		);
	}
}

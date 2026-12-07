<?php
/**
 * Read-only artist claim state, shared by every site (extrachill#2346).
 *
 * Resolves an Events artist term to its canonical main-site artist term and
 * the `artist_profile` reciprocally bound to it:
 *
 *   Events term --(_extrachill_events_artist_term_id on main term, or exact slug)--> main term
 *   main term  <--(_artist_profile_id / _artist_term_id)--> artist_profile
 *
 * Every step is a `switch_to_blog()` DB read, so any site resolves it
 * in-process in milliseconds. extrachill-events calls
 * ec_artist_claim_term_state() directly to render the "Claim this artist"
 * CTA instead of looping back over HTTP to the artist site.
 *
 * extrachill-artist-platform owns the mutating side (binding lock, bind,
 * claims, abilities) and calls these functions; this file is the single
 * implementation. Reads never take the binding lock. When artist-platform is
 * loaded and holds that lock, the read helpers first drop the cached rows
 * through its invalidation helpers so locked reads stay authoritative.
 *
 * Definitions are guarded so load order between plugins never matters.
 *
 * @package ExtraChillNetwork
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'EC_ARTIST_CLAIM_EVENTS_MAPPING_META' ) ) {
	/** Main-term meta mapping a canonical artist to its Events term (owned by extrachill-events). */
	define( 'EC_ARTIST_CLAIM_EVENTS_MAPPING_META', '_extrachill_events_artist_term_id' );
}

if ( ! function_exists( 'ec_artist_binding_blog_ids' ) ) {
	/**
	 * Resolve the blogs that own each side of the binding.
	 *
	 * @return array{artist:int,main:int}|array{}
	 */
	function ec_artist_binding_blog_ids() {
		$artist_blog_id = (int) ec_get_blog_id( 'artist' );
		$main_blog_id   = (int) ec_get_blog_id( 'main' );
		if ( $artist_blog_id <= 0 || $main_blog_id <= 0 ) {
			return array();
		}

		return array(
			'artist' => $artist_blog_id,
			'main'   => $main_blog_id,
		);
	}
}

if ( ! function_exists( 'ec_artist_binding_read_profile' ) ) {
	/**
	 * Read and validate an artist profile from its owning blog.
	 *
	 * @param int $profile_id     Artist profile post ID.
	 * @param int $artist_blog_id Artist blog ID.
	 * @return array{id:int,term_id:int,slug:string,title:string,status:string}|array{}
	 *
	 * @phpstan-impure Reads live metadata that binding mutations change between calls.
	 */
	function ec_artist_binding_read_profile( $profile_id, $artist_blog_id ) {
		$profile = array();
		if ( function_exists( 'ec_artist_binding_invalidate_profile_cache' ) ) {
			ec_artist_binding_invalidate_profile_cache( $profile_id, $artist_blog_id );
		}
		switch_to_blog( $artist_blog_id );
		try {
			$post = get_post( $profile_id );
			if ( $post && 'artist_profile' === $post->post_type ) {
				$profile = array(
					'id'      => (int) $post->ID,
					'term_id' => (int) get_post_meta( $profile_id, '_artist_term_id', true ),
					'slug'    => (string) $post->post_name,
					'title'   => (string) $post->post_title,
					'status'  => (string) $post->post_status,
				);
			}
		} finally {
			restore_current_blog();
		}

		return $profile;
	}
}

if ( ! function_exists( 'ec_artist_binding_read_term' ) ) {
	/**
	 * Read and validate an artist term from the main blog.
	 *
	 * @param int $term_id      Artist term ID.
	 * @param int $main_blog_id Main blog ID.
	 * @return array{id:int,profile_id:int,slug:string,count:int}|array{}
	 *
	 * @phpstan-impure Reads live metadata that binding mutations change between calls.
	 */
	function ec_artist_binding_read_term( $term_id, $main_blog_id ) {
		$artist_term = array();
		if ( function_exists( 'ec_artist_binding_invalidate_term_cache' ) ) {
			ec_artist_binding_invalidate_term_cache( $term_id, $main_blog_id );
		}
		switch_to_blog( $main_blog_id );
		try {
			$term = get_term( $term_id, 'artist' );
			if ( $term && ! is_wp_error( $term ) && 'artist' === $term->taxonomy ) {
				$artist_term = array(
					'id'         => (int) $term->term_id,
					'profile_id' => (int) get_term_meta( $term_id, '_artist_profile_id', true ),
					'slug'       => (string) $term->slug,
					'count'      => (int) $term->count,
				);
			}
		} finally {
			restore_current_blog();
		}

		return $artist_term;
	}
}

if ( ! function_exists( 'ec_artist_claim_invalid_term_error' ) ) {
	/** Invalid claim anchor error. */
	function ec_artist_claim_invalid_term_error(): WP_Error {
		return new WP_Error( 'invalid_artist_claim_term', __( 'A valid Events artist is required.', 'extrachill-network' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'ec_artist_claim_mapping_conflict_error' ) ) {
	/** Conflicting Events mapping error. */
	function ec_artist_claim_mapping_conflict_error(): WP_Error {
		return new WP_Error( 'artist_claim_mapping_conflict', __( 'This Events artist is mapped to a different canonical artist. It needs operator repair before it can be claimed.', 'extrachill-network' ), array( 'status' => 409 ) );
	}
}

if ( ! function_exists( 'ec_artist_claim_read_events_term' ) ) {
	/**
	 * Read an Events artist term.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return array{id:int,name:string,slug:string}|array{}
	 */
	function ec_artist_claim_read_events_term( int $events_term_id ): array {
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

if ( ! function_exists( 'ec_artist_claim_canonical_term_id' ) ) {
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
	function ec_artist_claim_canonical_term_id( int $events_term_id ) {
		$events = ec_artist_claim_read_events_term( $events_term_id );
		if ( empty( $events ) ) {
			return ec_artist_claim_invalid_term_error();
		}
		$main_blog_id = (int) ec_get_blog_id( 'main' );
		if ( $main_blog_id < 1 ) {
			return new WP_Error( 'artist_claim_site_unavailable', __( 'The main site is unavailable.', 'extrachill-network' ), array( 'status' => 503 ) );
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

if ( ! function_exists( 'ec_artist_claim_bound_profile_id' ) ) {
	/**
	 * The artist profile reciprocally bound to a canonical main term, without locking.
	 *
	 * @param int $canonical_term_id Main artist term ID.
	 * @return int Profile ID, or 0 when the term is unbound or one-sided.
	 */
	function ec_artist_claim_bound_profile_id( int $canonical_term_id ): int {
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

if ( ! function_exists( 'ec_artist_claim_term_state' ) ) {
	/**
	 * Where an Events artist term stands: its canonical term and bound profile.
	 *
	 * @param int $events_term_id Events artist term ID.
	 * @return array{canonical_term_id:int,artist_id:int}|WP_Error
	 */
	function ec_artist_claim_term_state( int $events_term_id ) {
		$canonical = ec_artist_claim_canonical_term_id( $events_term_id );
		if ( is_wp_error( $canonical ) ) {
			return $canonical;
		}
		return array(
			'canonical_term_id' => $canonical,
			'artist_id'         => $canonical > 0 ? ec_artist_claim_bound_profile_id( $canonical ) : 0,
		);
	}
}

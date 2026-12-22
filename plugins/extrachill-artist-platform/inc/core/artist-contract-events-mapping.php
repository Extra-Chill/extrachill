<?php
/**
 * Canonical artist mapping to Events terms.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report an Events contract that lacks the artist mapping helpers.
 *
 * The plugins deploy separately, so the loaded contract may be missing or older.
 *
 * @return WP_Error|null Closed failure, or null when every helper is available.
 */
function ec_artist_events_contract_error(): ?WP_Error {
	$helpers = array(
		'extrachill_events_contract_artist_term',
		'extrachill_events_contract_artist_slug_matches',
		'extrachill_events_contract_site_artist_term',
		'extrachill_events_contract_site_artist_slug_matches',
		'extrachill_events_contract_acquire_artist_mapping_lock',
		'extrachill_events_contract_release_artist_mapping_lock',
	);
	foreach ( $helpers as $helper ) {
		// @phpstan-ignore function.alreadyNarrowedType (PHPStan scans the current contract; the deployed one may be older.)
		if ( ! function_exists( $helper ) ) {
			return new WP_Error( 'artist_events_contract_unavailable', __( 'Events artist mapping is temporarily unavailable.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
		}
	}
	return null;
}

/**
 * Resolve a canonical main-site artist term to a validated local Events term.
 *
 * @param int  $artist_term_id Canonical main-site artist term ID.
 * @param bool $allow_mapping  Whether to create a missing mapping by exact slug.
 * @return array{term_id:int,term_slug:string}|WP_Error
 */
function ec_artist_contract_resolve_events_term( int $artist_term_id, bool $allow_mapping ) {
	$main_blog_id   = (int) ec_get_blog_id( 'main' );
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( $main_blog_id < 1 || $events_blog_id < 1 ) {
		return new WP_Error( 'artist_sites_unresolved', __( 'Could not resolve the main and Events sites.', 'extrachill-artist-platform' ), array( 'status' => 500 ) );
	}
	$unavailable = ec_artist_events_contract_error();
	if ( $unavailable ) {
		return $unavailable;
	}

	$mapped_term_id = extrachill_artist_contract_run( static function () use ( $artist_term_id, $allow_mapping, $main_blog_id ) {
		$canonical = extrachill_events_contract_site_artist_term( $artist_term_id, $main_blog_id );
		if ( is_wp_error( $canonical ) ) {
			return $canonical;
		}
		if ( ! $canonical || 'artist' !== $canonical['taxonomy'] ) {
			return new WP_Error( 'invalid_canonical_artist', __( 'The canonical artist term is missing or invalid.', 'extrachill-artist-platform' ), array( 'status' => 404 ) );
		}

		$mapped_term_id = absint( get_term_meta( $artist_term_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, true ) );
		if ( $mapped_term_id < 1 ) {
			if ( ! $allow_mapping ) {
				return new WP_Error( 'artist_mapping_missing', __( 'No Events artist mapping exists.', 'extrachill-artist-platform' ), array( 'status' => 404 ) );
			}
			$mapped_term_id = ec_artist_contract_maybe_map_events_term( $canonical, $main_blog_id );
			if ( is_wp_error( $mapped_term_id ) ) {
				return $mapped_term_id;
			}
		}

		$claims = ec_artist_query_events_mapping_claims( $mapped_term_id );
		if ( is_wp_error( $claims ) ) {
			return $claims;
		}
		if ( count( $claims ) > 1 ) {
			return new WP_Error( 'duplicate_artist_mapping', __( 'Multiple canonical artists claim the same Events artist term.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
		}
		return $mapped_term_id;
	}, $main_blog_id );
	if ( is_wp_error( $mapped_term_id ) ) {
		return $mapped_term_id;
	}

	$local = extrachill_events_contract_artist_term( $mapped_term_id );
	if ( is_wp_error( $local ) ) {
		return $local;
	}
	if ( ! $local || 'artist' !== $local['taxonomy'] ) {
		return new WP_Error( 'stale_artist_mapping', __( 'The mapped Events artist term is missing or has the wrong taxonomy.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
	}

	return array(
		'term_id'   => (int) $local['term_id'],
		'term_slug' => (string) $local['slug'],
	);
}

/**
 * Lazily map a bound canonical artist by an unambiguous, unclaimed exact slug.
 *
 * Must be called in main-site context. Existing mappings are never replaced.
 *
 * @param array $canonical    Canonical artist term.
 * @param int   $main_blog_id Main site ID.
 * @return int|WP_Error Events term ID or a closed failure.
 */
function ec_artist_contract_maybe_map_events_term( array $canonical, int $main_blog_id ) {
	$missing      = new WP_Error( 'artist_mapping_missing', __( 'No Events artist mapping exists.', 'extrachill-artist-platform' ), array( 'status' => 404 ) );
	$canonical_id = (int) $canonical['term_id'];
	if ( absint( get_term_meta( $canonical_id, '_artist_profile_id', true ) ) < 1 ) {
		return $missing;
	}

	$canonical_matches = extrachill_events_contract_site_artist_slug_matches( (string) $canonical['slug'], $main_blog_id );
	if ( is_wp_error( $canonical_matches ) ) {
		return $canonical_matches;
	}
	if ( count( $canonical_matches ) !== 1 ) {
		return $missing;
	}

	$local_matches = extrachill_events_contract_artist_slug_matches( $canonical['slug'] );
	if ( is_wp_error( $local_matches ) ) {
		return $local_matches;
	}
	if ( count( $local_matches ) !== 1 ) {
		return $missing;
	}

	$local_id = (int) $local_matches[0]['term_id'];
	$lock     = extrachill_events_contract_acquire_artist_mapping_lock( $local_id );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		$result = ( static function () use ( $canonical_id, $canonical, $local_id, $missing, $main_blog_id ) {
			// A concurrent request may have mapped or rebound this artist while we waited.
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $canonical_id, 'term_meta' );
			}
			$existing = absint( get_term_meta( $canonical_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, true ) );
			if ( $existing > 0 ) {
				return $existing;
			}
			$matches = extrachill_events_contract_site_artist_slug_matches( (string) $canonical['slug'], $main_blog_id );
			if ( is_wp_error( $matches ) ) {
				return $matches;
			}
			// Re-read the binding after the cache flush: it may have been removed while we waited.
			$bound_profile = absint( get_term_meta( $canonical_id, '_artist_profile_id', true ) );
			// @phpstan-ignore smaller.alwaysFalse (PHPStan narrows the pre-lock read; this is a deliberate post-lock re-check.)
			if ( count( $matches ) !== 1 || (int) $matches[0]['term_id'] !== $canonical_id || $bound_profile < 1 ) {
				return $missing;
			}
			$matches = extrachill_events_contract_artist_slug_matches( $canonical['slug'] );
			if ( is_wp_error( $matches ) ) {
				return $matches;
			}
			if ( count( $matches ) !== 1 || (int) $matches[0]['term_id'] !== $local_id ) {
				return $missing;
			}
			$claims = ec_artist_query_events_mapping_claims( $local_id );
			if ( is_wp_error( $claims ) ) {
				return $claims;
			}
			if ( array_diff( $claims, array( $canonical_id ) ) ) {
				return $missing;
			}
			$updated = update_term_meta( $canonical_id, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $local_id );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			return false === $updated
				? new WP_Error( 'artist_mapping_write_failed', __( 'The Events artist mapping could not be saved.', 'extrachill-artist-platform' ), array( 'status' => 503 ) )
				: $local_id;
		} )();
	} finally {
		$released = extrachill_events_contract_release_artist_mapping_lock( $lock );
	}
	return is_wp_error( $released ) ? $released : $result;
}

/**
 * Read reverse mapping claims without hiding taxonomy or database errors.
 *
 * Must be called in main-site context. Lock-owning mutation callers use this
 * after acquiring the mapping lock so a concurrent canonical claim cannot pass.
 *
 * @param int $events_term_id Events artist term ID.
 * @return int[]|WP_Error Canonical claimant IDs or a read error.
 */
function ec_artist_query_events_mapping_claims( int $events_term_id ) {
	global $wpdb;

	$wpdb->flush();
	// A single indexed metadata value bounds this duplicate-claim check.
	// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	$query = new WP_Term_Query();
	/** @var array<int|string>|string $claims `fields => ids` queries return term IDs. */
	$claims = $query->query(
		array(
			'taxonomy'      => 'artist',
			'hide_empty'    => false,
			'fields'        => 'ids',
			'meta_key'      => EC_ARTIST_CLAIM_EVENTS_MAPPING_META,
			'meta_value'    => $events_term_id,
			'cache_results' => false,
		)
	);
	// phpcs:enable
	$database_error = (string) $wpdb->last_error;
	if ( '' !== $database_error ) {
		return new WP_Error( 'artist_mapping_claims_query_failed', __( 'Canonical artist mapping claims could not be read.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
	}

	return array_map( 'intval', (array) $claims );
}

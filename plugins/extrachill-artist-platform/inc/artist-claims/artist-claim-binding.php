<?php
/**
 * Claim-this-artist: resolve an Events artist term to its canonical artist and bind it.
 *
 * A claim anchors on the Events artist term the visitor was looking at
 * (events.extrachill.com/artist/<slug>). On approval that term is bound to an
 * `artist_profile` the claimant manages, through the canonical main-site
 * artist term and the one-to-one binding in inc/core/artist-term-binding.php:
 *
 *   Events term --(_extrachill_events_artist_term_id on main term)--> main term
 *   main term  <--(_artist_profile_id / _artist_term_id)--> artist_profile
 *
 * Reads here never take the binding lock, because claim_members() and the
 * approval check run inside the claim transaction and the binding lock must be
 * acquired outside any transaction. Only ec_artist_claim_bind() mutates, and
 * it runs before the review transaction opens.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/** Claim anchor type stored in the network claims table. Not a membership team type. */
const EC_ARTIST_CLAIM_TEAM_TYPE = 'events_artist';

/** Main-term meta mapping a canonical artist to its Events term (owned by extrachill-events). */
const EC_ARTIST_CLAIM_EVENTS_MAPPING_META = '_extrachill_events_artist_term_id';

/** User meta: claim ID => { url: claimant-supplied evidence URL, version: claim version last counted }. */
const EC_ARTIST_CLAIM_EVIDENCE_META = 'ec_artist_claim_evidence';

/** Events-site transient prefix caching a term's claim state (owned by extrachill-events, extrachill#2334). */
const EC_ARTIST_CLAIM_EVENTS_STATE_CACHE_PREFIX = 'extrachill_events_artist_claim_state_';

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

/**
 * Whether a user is an active member of an artist profile, from the team store.
 *
 * @param int $user_id    User ID.
 * @param int $profile_id Artist profile ID.
 */
function ec_artist_claim_is_active_member( int $user_id, int $profile_id ): bool {
	if ( $user_id < 1 || $profile_id < 1 || ! class_exists( '\ExtraChill\Users\Teams\TeamMembershipRepository' ) ) {
		return false;
	}
	$row = ( new \ExtraChill\Users\Teams\TeamMembershipRepository() )->get( 'artist', $profile_id, $user_id );
	return is_array( $row ) && 'active' === $row['status'];
}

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

/**
 * Reject a claim on a term already bound to a profile the claimant is not part of.
 *
 * @param int $events_term_id Events artist term ID.
 * @param int $claimant       Claimant user ID.
 * @return array{canonical_term_id:int,artist_id:int}|WP_Error Term state when claimable.
 */
function ec_artist_claim_check_claimable( int $events_term_id, int $claimant ) {
	$state = ec_artist_claim_term_state( $events_term_id );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	if ( $state['artist_id'] > 0 && ! ec_artist_claim_is_active_member( $claimant, $state['artist_id'] ) ) {
		return new WP_Error(
			'artist_claim_already_bound',
			__( 'This artist is already claimed by another artist profile. Ask one of its members to invite you instead.', 'extrachill-artist-platform' ),
			array(
				'status'    => 409,
				'artist_id' => $state['artist_id'],
			)
		);
	}
	return $state;
}

/**
 * Bind an approved claim's Events artist to a profile the claimant manages.
 *
 * Idempotent: a term already bound to a profile the claimant belongs to is a
 * no-op success. A term bound to anyone else's profile is a clear conflict
 * and nothing is written. Without an explicit profile, a new one is created
 * through `extrachill/create-artist` with the claimant as its member.
 *
 * Must run outside any database transaction (the binding lock refuses one).
 *
 * @param array $claim     Hydrated claim (`team_id`, `claimant_user_id`).
 * @param int   $artist_id Optional existing profile the claimant manages.
 * @return array{artist_id:int,artist_term_id:int,events_term_id:int,created:bool}|WP_Error
 */
function ec_artist_claim_bind( array $claim, int $artist_id = 0 ) {
	$events_term_id = (int) ( $claim['team_id'] ?? 0 );
	$claimant       = (int) ( $claim['claimant_user_id'] ?? 0 );
	$events         = ec_artist_claim_read_events_term( $events_term_id );
	if ( empty( $events ) || $claimant < 1 ) {
		return ec_artist_claim_invalid_term_error();
	}
	$blog_ids = ec_artist_binding_blog_ids();
	if ( empty( $blog_ids ) ) {
		return new WP_Error( 'artist_claim_site_unavailable', __( 'Artist identity binding is unavailable.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
	}

	$state = ec_artist_claim_check_claimable( $events_term_id, $claimant );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$canonical  = $state['canonical_term_id'];
	$profile_id = $state['artist_id'];
	$created    = false;

	if ( $profile_id < 1 && $artist_id > 0 ) {
		$profile_id = ec_artist_claim_validate_existing_profile( $artist_id, $claimant, $canonical, $blog_ids );
		if ( is_wp_error( $profile_id ) ) {
			return $profile_id;
		}
	}

	if ( $profile_id < 1 ) {
		$profile_id = ec_artist_claim_create_profile( $events['name'], $claimant, $canonical, $blog_ids );
		if ( is_wp_error( $profile_id ) ) {
			return $profile_id;
		}
		$created = true;
	}

	if ( $canonical < 1 ) {
		// No canonical artist yet: the profile's own canonical term (create-artist
		// binds one by slug) becomes it, so the profile keeps one identity.
		$profile   = ec_artist_binding_read_profile( $profile_id, $blog_ids['artist'] );
		$bound     = ! empty( $profile ) && $profile['term_id'] > 0 ? ec_artist_binding_read_term( $profile['term_id'], $blog_ids['main'] ) : array();
		$canonical = ! empty( $bound ) && $bound['profile_id'] === $profile_id ? (int) $bound['id'] : ec_artist_claim_insert_canonical_term( $events, $blog_ids['main'] );
		if ( is_wp_error( $canonical ) ) {
			return $canonical;
		}
	}

	$profile = ec_artist_binding_read_profile( $profile_id, $blog_ids['artist'] );
	if ( empty( $profile ) || $profile['term_id'] !== $canonical ) {
		if ( ! ec_bind_artist_profile_to_term( $profile_id, $canonical, $blog_ids['main'] ) ) {
			$failure = ec_get_artist_binding_failure();
			return $failure ? $failure : new WP_Error(
				'artist_claim_binding_failed',
				__( 'The artist could not be bound to the claimed profile. It may have been claimed in the meantime.', 'extrachill-artist-platform' ),
				array(
					'status'    => 409,
					'retryable' => true,
				)
			);
		}
	}

	$mapped = ec_artist_claim_map_events_term( $canonical, $events_term_id, $blog_ids['main'] );
	if ( is_wp_error( $mapped ) ) {
		return $mapped;
	}

	if ( ! ec_add_artist_membership( $claimant, $profile_id ) ) {
		$failure = ec_get_artist_membership_failure();
		return $failure ? $failure : new WP_Error( 'artist_claim_membership_failed', __( 'The claimant could not be added to the artist.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
	}

	// The cached Events artist page and the Events site's cached claim state
	// (extrachill-events artist-claim-term-state.php) still offer the claim; drop them.
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( $events_blog_id > 0 ) {
		$purge_page = function_exists( 'extrachill_cache_delete_url' ) && function_exists( 'ec_artist_claim_term_url' );
		$events_url = $purge_page ? ec_artist_claim_term_url( $events_term_id ) : '';
		switch_to_blog( $events_blog_id );
		try {
			delete_transient( EC_ARTIST_CLAIM_EVENTS_STATE_CACHE_PREFIX . $events_term_id );
			if ( $purge_page ) {
				extrachill_cache_delete_url( $events_url ); // Defaults to the current (Events) blog.
			}
		} finally {
			restore_current_blog();
		}
	}

	return array(
		'artist_id'      => (int) $profile_id,
		'artist_term_id' => (int) $canonical,
		'events_term_id' => $events_term_id,
		'created'        => $created,
	);
}

/**
 * Verify an approved claim's effect without locking. Used inside the review transaction.
 *
 * @param array $claim Hydrated claim.
 * @return true|WP_Error
 */
function ec_artist_claim_verify_binding( array $claim ) {
	$claimant = (int) ( $claim['claimant_user_id'] ?? 0 );
	$state    = ec_artist_claim_term_state( (int) ( $claim['team_id'] ?? 0 ) );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	if ( $state['artist_id'] > 0 && ec_artist_claim_is_active_member( $claimant, $state['artist_id'] ) ) {
		return true;
	}
	return new WP_Error( 'artist_claim_binding_missing', __( 'The claimed artist is not bound to a profile the claimant manages.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
}

/**
 * Accept an existing profile only if the claimant manages it and it is free to bind.
 *
 * @param int   $artist_id Profile ID.
 * @param int   $claimant  Claimant user ID.
 * @param int   $canonical Canonical main term, or 0.
 * @param array $blog_ids  Binding blog IDs.
 * @return int|WP_Error
 */
function ec_artist_claim_validate_existing_profile( int $artist_id, int $claimant, int $canonical, array $blog_ids ) {
	$profile = ec_artist_binding_read_profile( $artist_id, $blog_ids['artist'] );
	if ( empty( $profile ) || 'publish' !== $profile['status'] ) {
		return new WP_Error( 'invalid_artist_profile', __( 'The artist profile is unavailable.', 'extrachill-artist-platform' ), array( 'status' => 404 ) );
	}
	if ( ! ec_artist_claim_is_active_member( $claimant, $artist_id ) ) {
		return new WP_Error( 'artist_claim_profile_not_managed', __( 'The claimant is not a member of that artist profile.', 'extrachill-artist-platform' ), array( 'status' => 403 ) );
	}
	if ( $canonical > 0 && $profile['term_id'] > 0 && $profile['term_id'] !== $canonical ) {
		$other = ec_artist_binding_read_term( $profile['term_id'], $blog_ids['main'] );
		if ( ! empty( $other ) && $other['profile_id'] === $artist_id ) {
			return new WP_Error( 'artist_claim_profile_bound_elsewhere', __( 'That artist profile is already bound to a different artist.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
		}
	}
	return $artist_id;
}

/**
 * Create the claimant's profile through the create-artist ability.
 *
 * A claimant who already has a profile with this exact name reuses it rather
 * than getting a duplicate.
 *
 * @param string $name      Artist name.
 * @param int    $claimant  Claimant user ID.
 * @param int    $canonical Canonical main term, or 0.
 * @param array  $blog_ids  Binding blog IDs.
 * @return int|WP_Error
 */
function ec_artist_claim_create_profile( string $name, int $claimant, int $canonical, array $blog_ids ) {
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/create-artist' ) ) {
		return new WP_Error( 'artist_claim_dependency_missing', __( 'Artist creation is unavailable.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
	}
	$created = wp_get_ability( 'extrachill/create-artist' )->execute(
		array(
			'name'    => $name,
			'user_id' => $claimant,
		)
	);
	if ( is_wp_error( $created ) ) {
		$data = $created->get_error_data();
		if ( 'duplicate_artist_name' === $created->get_error_code() && ! empty( $data['existing_artist_id'] ) ) {
			return ec_artist_claim_validate_existing_profile( (int) $data['existing_artist_id'], $claimant, $canonical, $blog_ids );
		}
		return $created;
	}
	$profile_id = is_array( $created ) ? absint( $created['id'] ?? 0 ) : 0;
	return $profile_id > 0 ? $profile_id : new WP_Error( 'artist_claim_profile_create_failed', __( 'The artist profile could not be created.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
}

/**
 * Create the canonical main term for an Events artist that has none.
 *
 * @param array $events       Events term (`name`, `slug`).
 * @param int   $main_blog_id Main blog ID.
 * @return int|WP_Error
 */
function ec_artist_claim_insert_canonical_term( array $events, int $main_blog_id ) {
	switch_to_blog( $main_blog_id );
	try {
		$existing = get_term_by( 'slug', $events['slug'], 'artist' );
		if ( $existing instanceof WP_Term ) {
			return (int) $existing->term_id;
		}
		$inserted = wp_insert_term( $events['name'], 'artist', array( 'slug' => $events['slug'] ) );
	} finally {
		restore_current_blog();
	}
	if ( is_wp_error( $inserted ) || empty( $inserted['term_id'] ) ) {
		return new WP_Error( 'artist_term_creation_failed', __( 'The canonical artist term could not be created.', 'extrachill-artist-platform' ), array( 'retryable' => true ) );
	}
	return (int) $inserted['term_id'];
}

/**
 * Record the Events mapping on the canonical term, never replacing a different one.
 *
 * @param int $canonical      Main term ID.
 * @param int $events_term_id Events term ID.
 * @param int $main_blog_id   Main blog ID.
 * @return true|WP_Error
 */
function ec_artist_claim_map_events_term( int $canonical, int $events_term_id, int $main_blog_id ) {
	switch_to_blog( $main_blog_id );
	try {
		wp_cache_delete( $canonical, 'term_meta' );
		$current = absint( get_term_meta( $canonical, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, true ) );
		if ( $current === $events_term_id ) {
			return true;
		}
		if ( $current > 0 ) {
			return ec_artist_claim_mapping_conflict_error();
		}
		$updated = update_term_meta( $canonical, EC_ARTIST_CLAIM_EVENTS_MAPPING_META, $events_term_id );
	} finally {
		restore_current_blog();
	}
	return false === $updated || is_wp_error( $updated )
		? new WP_Error( 'artist_mapping_write_failed', __( 'The Events artist mapping could not be saved.', 'extrachill-artist-platform' ), array( 'status' => 503 ) )
		: true;
}

/**
 * Advisory verification signals for a reviewer. Never decides anything.
 *
 * - `email_domain_matches_url`: the claimant's email domain is the supplied
 *   URL's host (free mail providers never count).
 * - `url_matches_known_link`: the supplied URL is one of the artist's known
 *   links (a bound profile's socials, or anything added via the
 *   `extrachill_artist_claim_known_urls` filter).
 * - `slug_in_url`: the artist slug appears in the supplied URL.
 *
 * @param array $claim Hydrated claim.
 * @return array{evidence_url:string,signals:array<string,bool>}
 */
function ec_artist_claim_evidence( array $claim ): array {
	$claimant = (int) ( $claim['claimant_user_id'] ?? 0 );
	$stored   = get_user_meta( $claimant, EC_ARTIST_CLAIM_EVIDENCE_META, true );
	$record   = is_array( $stored ) && isset( $stored[ (int) $claim['id'] ] ) && is_array( $stored[ (int) $claim['id'] ] ) ? $stored[ (int) $claim['id'] ] : array();
	$url      = (string) ( $record['url'] ?? '' );
	$signals  = array(
		'email_domain_matches_url' => false,
		'url_matches_known_link'   => false,
		'slug_in_url'              => false,
	);
	if ( '' === $url ) {
		return array(
			'evidence_url' => '',
			'signals'      => $signals,
		);
	}

	$host = ec_artist_claim_normalize_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$user = get_userdata( $claimant );
	if ( $user && '' !== $host ) {
		$at     = strrchr( (string) $user->user_email, '@' );
		$domain = false === $at ? '' : ec_artist_claim_normalize_host( substr( $at, 1 ) );
		$free   = (array) apply_filters( 'extrachill_artist_claim_free_email_domains', array( 'gmail.com', 'googlemail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'live.com', 'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com' ) );

		$signals['email_domain_matches_url'] = '' !== $domain && ! in_array( $domain, $free, true ) && ( $host === $domain || str_ends_with( $host, '.' . $domain ) );
	}

	$events = ec_artist_claim_read_events_term( (int) ( $claim['team_id'] ?? 0 ) );
	if ( ! empty( $events ) ) {
		$compact                = str_replace( '-', '', $events['slug'] );
		$haystack               = strtolower( str_replace( array( '-', '_', '.' ), '', $url ) );
		$signals['slug_in_url'] = '' !== $compact && str_contains( $haystack, $compact );
	}

	$known = array();
	$state = ec_artist_claim_term_state( (int) ( $claim['team_id'] ?? 0 ) );
	if ( ! is_wp_error( $state ) && $state['artist_id'] > 0 && function_exists( 'extrachill_artist_platform_social_links' ) ) {
		$socials = extrachill_artist_platform_social_links()->get( $state['artist_id'] );
		foreach ( (array) $socials as $social ) {
			if ( is_array( $social ) && ! empty( $social['url'] ) ) {
				$known[] = (string) $social['url'];
			}
		}
	}
	$known  = (array) apply_filters( 'extrachill_artist_claim_known_urls', $known, $claim );
	$needle = ec_artist_claim_normalize_url( $url );
	foreach ( $known as $known_url ) {
		if ( '' !== $needle && ec_artist_claim_normalize_url( (string) $known_url ) === $needle ) {
			$signals['url_matches_known_link'] = true;
			break;
		}
	}

	return array(
		'evidence_url' => $url,
		'signals'      => $signals,
	);
}

/**
 * Lowercase a host and drop a leading `www.`.
 *
 * @param string $host Host name.
 */
function ec_artist_claim_normalize_host( string $host ): string {
	$host = strtolower( trim( $host ) );
	return str_starts_with( $host, 'www.' ) ? (string) substr( $host, 4 ) : $host;
}

/**
 * Compare URLs by host and path only.
 *
 * @param string $url URL.
 */
function ec_artist_claim_normalize_url( string $url ): string {
	$parts = wp_parse_url( trim( $url ) );
	if ( empty( $parts['host'] ) ) {
		return '';
	}
	return ec_artist_claim_normalize_host( $parts['host'] ) . rtrim( strtolower( $parts['path'] ?? '' ), '/' );
}

/** Invalid claim anchor error. */
function ec_artist_claim_invalid_term_error(): WP_Error {
	return new WP_Error( 'invalid_artist_claim_term', __( 'A valid Events artist is required.', 'extrachill-artist-platform' ), array( 'status' => 400 ) );
}

/** Conflicting Events mapping error. */
function ec_artist_claim_mapping_conflict_error(): WP_Error {
	return new WP_Error( 'artist_claim_mapping_conflict', __( 'This Events artist is mapped to a different canonical artist. It needs operator repair before it can be claimed.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
}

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
 * The read-only resolution (ec_artist_claim_term_state(),
 * ec_artist_claim_canonical_term_id(), ec_artist_claim_read_events_term(),
 * ec_artist_claim_bound_profile_id()) lives in the Artist Platform site contract so the Events site resolves claim state
 * in-process without this plugin (extrachill#2346). This file keeps the
 * mutating side.
 *
 * Reads never take the binding lock, because claim_members() and the
 * approval check run inside the claim transaction and the binding lock must be
 * acquired outside any transaction. Only ec_artist_claim_bind() mutates, and
 * it runs before the review transaction opens.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/** Claim anchor type stored in the network claims table. Not a membership team type. */
const EC_ARTIST_CLAIM_TEAM_TYPE = 'events_artist';

/**
 * User meta: claim ID => {
 *   url: claimant-supplied evidence URL,
 *   version: claim version last counted,
 *   email_on_page: whether the claimant's email was on the fetched evidence page,
 *   checked_at: UTC time of that fetch,
 *   check_error: why the page could not be checked, only when it could not
 * }.
 */
const EC_ARTIST_CLAIM_EVIDENCE_META = 'ec_artist_claim_evidence';

/** Seconds allowed per evidence page request (each redirect hop is one request). */
const EC_ARTIST_CLAIM_EVIDENCE_TIMEOUT = 4;

/** Most bytes of an evidence page that are read. */
const EC_ARTIST_CLAIM_EVIDENCE_MAX_BYTES = 1048576;

/** Events-site transient prefix for claim state cached by older Events builds (extrachill#2334). */
const EC_ARTIST_CLAIM_EVENTS_STATE_CACHE_PREFIX = 'extrachill_events_artist_claim_state_';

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

	// The cached Events artist page still offers the claim; drop it, plus any
	// claim state cached by older Events builds (extrachill#2334; Events now
	// resolves the state in-process, extrachill#2346).
	$events_blog_id = (int) ec_get_blog_id( 'events' );
	if ( $events_blog_id > 0 ) {
		$purge_page = function_exists( 'extrachill_cache_delete_url' ) && function_exists( 'ec_artist_claim_term_url' );
		$events_url = $purge_page ? ec_artist_claim_term_url( $events_term_id ) : '';
		extrachill_events_invalidate_artist_claim_cache( $events_term_id, $events_url );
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
	$created = ec_network_artist_ensure_term( (string) ( $events['name'] ?? '' ), (string) ( $events['slug'] ?? '' ), $main_blog_id );
	if ( ! $created['id'] ) {
		return new WP_Error( 'artist_term_creation_failed', __( 'The canonical artist term could not be created.', 'extrachill-artist-platform' ), array( 'retryable' => true ) );
	}
	return $created['id'];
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
	$status = ec_network_artist_set_events_mapping( $canonical, $events_term_id, $main_blog_id );
	if ( 'conflict' === $status ) {
		return ec_artist_claim_mapping_conflict_error();
	}
	return 'saved' !== $status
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
 * - `email_on_evidence_page`: the claimant's email was on the supplied page
 *   when it was last checked (free mail providers count). Read from the
 *   evidence record; this function never makes a network call.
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
		'email_on_evidence_page'   => ! empty( $record['email_on_page'] ),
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
 * Fetch an evidence page once and look for the claimant's email on it.
 *
 * Fails closed: a page that cannot be fetched is not a match, and the reason is
 * recorded as `check_error`.
 *
 * @param string $url   Evidence URL.
 * @param string $email Claimant email address.
 * @return array{email_on_page:bool,checked_at:string,check_error?:string}
 */
function ec_artist_claim_check_evidence_page( string $url, string $email ): array {
	$result   = array(
		'email_on_page' => false,
		'checked_at'    => gmdate( 'Y-m-d H:i:s' ),
	);
	$response = wp_safe_remote_get(
		$url,
		array(
			'timeout'             => EC_ARTIST_CLAIM_EVIDENCE_TIMEOUT,
			'redirection'         => 2,
			'limit_response_size' => EC_ARTIST_CLAIM_EVIDENCE_MAX_BYTES,
		)
	);
	if ( is_wp_error( $response ) ) {
		$result['check_error'] = (string) $response->get_error_code();
		return $result;
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $status ) {
		$result['check_error'] = 'http_status_' . $status;
		return $result;
	}
	$body                    = wp_remote_retrieve_body( $response );
	$result['email_on_page'] = ec_artist_claim_html_has_email( $body, $email );
	if ( ! $result['email_on_page'] && strlen( $body ) >= EC_ARTIST_CLAIM_EVIDENCE_MAX_BYTES ) {
		// The rest of the page was never read, so "not found" is not a finding.
		$result['check_error'] = 'page_too_large';
	}
	return $result;
}

/**
 * Whether a page contains one full email address, in text or a `mailto:` link.
 *
 * Case-insensitive. Decodes HTML entities and percent-encoding, and accepts the
 * simple `name [at] example [dot] com` and `name at example dot com` spellings.
 * A longer address that merely contains this one does not count.
 *
 * @param string $html  Page HTML.
 * @param string $email Email address.
 */
function ec_artist_claim_html_has_email( string $html, string $email ): bool {
	$email = trim( $email );
	$at    = strrpos( $email, '@' );
	if ( ! $at || strlen( $email ) - 1 === $at ) {
		return false;
	}
	$labels  = array_map(
		static function ( string $label ): string {
			return preg_quote( $label, '#' );
		},
		explode( '.', substr( $email, $at + 1 ) )
	);
	$pattern = '#(?<![a-z0-9._%+\-])' . preg_quote( substr( $email, 0, $at ), '#' )
		. '(?:\s*(?:@|\[\s*at\s*\]|\(\s*at\s*\))\s*|\s+at\s+)'
		. implode( '(?:\.|\s*(?:\[\s*dot\s*\]|\(\s*dot\s*\))\s*|\s+dot\s+)', $labels )
		. '(?![a-z0-9\-]|\.[a-z0-9])#i';
	// Decoded non-breaking spaces are ordinary spaces here.
	$text = str_replace( "\u{00A0}", ' ', html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	return 1 === preg_match( $pattern, $text ) || 1 === preg_match( $pattern, rawurldecode( $text ) );
}

/**
 * Save a pending claim's evidence record, checking its page when it is new.
 *
 * The page is fetched once per claim version and URL: a repeat submission of
 * the same pending claim reuses the stored result.
 *
 * @param array  $claim        Hydrated claim.
 * @param string $evidence_url Sanitized evidence URL, or '' to keep the stored one.
 * @param bool   $force        Check the page again even if it was already checked.
 * @return array{record:array,is_new:bool} Stored record, and whether this claim version is newly counted.
 */
function ec_artist_claim_record_evidence( array $claim, string $evidence_url = '', bool $force = false ): array {
	$claimant = (int) $claim['claimant_user_id'];
	$claim_id = (int) $claim['id'];
	$stored   = get_user_meta( $claimant, EC_ARTIST_CLAIM_EVIDENCE_META, true );
	$stored   = is_array( $stored ) ? $stored : array();
	$previous = isset( $stored[ $claim_id ] ) && is_array( $stored[ $claim_id ] ) ? $stored[ $claim_id ] : array();
	$is_new   = (int) ( $previous['version'] ?? 0 ) !== (int) $claim['version'];
	$url      = '' !== $evidence_url ? $evidence_url : (string) ( $previous['url'] ?? '' );
	$record   = array(
		'url'     => $url,
		'version' => (int) $claim['version'],
	);
	if ( '' !== $url ) {
		if ( $force || $is_new || (string) ( $previous['url'] ?? '' ) !== $url ) {
			$user    = get_userdata( $claimant );
			$record += ec_artist_claim_check_evidence_page( $url, $user ? (string) $user->user_email : '' );
		} else {
			$record += $previous;
		}
	}
	$stored[ $claim_id ] = $record;
	update_user_meta( $claimant, EC_ARTIST_CLAIM_EVIDENCE_META, $stored );
	return array(
		'record' => $record,
		'is_new' => $is_new,
	);
}

/**
 * A claim's advisory signals keyed by reviewer-facing label, for the claim notice.
 *
 * @param array $claim Hydrated claim.
 * @return array<string,bool> Empty when the claim has no evidence URL.
 */
function ec_artist_claim_labeled_signals( array $claim ): array {
	$evidence = ec_artist_claim_evidence( $claim );
	if ( '' === $evidence['evidence_url'] ) {
		return array();
	}
	$labels  = array(
		'email_domain_matches_url' => __( 'Email domain matches URL', 'extrachill-artist-platform' ),
		'url_matches_known_link'   => __( 'URL matches a known link', 'extrachill-artist-platform' ),
		'slug_in_url'              => __( 'Name appears in URL', 'extrachill-artist-platform' ),
		'email_on_evidence_page'   => __( 'Claimant email appears on evidence page', 'extrachill-artist-platform' ),
	);
	$labeled = array();
	foreach ( $evidence['signals'] as $key => $passed ) {
		$labeled[ $labels[ $key ] ?? $key ] = $passed;
	}
	return $labeled;
}

/** What a reviewer checks when no signal matched or no link was given. */
function ec_artist_claim_unverified_text(): string {
	return __( "Not verified by link. Check for an Instagram DM from the band's real account, or confirm with someone who knows them.", 'extrachill-artist-platform' );
}

/** The accepted ways to verify an artist, for the agent that checks a claim. See docs/artist-claims.md. */
function ec_artist_claim_verification_text(): string {
	return 'Any one of these verifies an artist (plugins/extrachill-artist-platform/docs/artist-claims.md): '
		. "an Instagram DM from the band's account, once that account is confirmed as real; "
		. 'someone we trust who knows them (team, venue or promoter); '
		. 'or the claim email on a page the artist controls. '
		. "To confirm the Instagram account, find it independently of the claim: a venue, promoter or festival tagged it for one of the band's shows, "
		. "or the band's Spotify, Bandcamp, YouTube or existing Extra Chill links point to it. "
		. 'You cannot see DMs or ask people, so say which of these a team member still needs to check.';
}

/**
 * The Instagram profile we already hold for a claimed artist.
 *
 * Read from the Events artist term, leaving out an account the claimant
 * submitted. Links on an artist profile are not used: its members edit them,
 * and nothing records who added each one.
 *
 * @param int $events_term_id Events artist term ID.
 * @param int $claimant       Claimant user ID.
 * @return string Profile URL, or ''.
 */
function ec_artist_claim_known_instagram_url( int $events_term_id, int $claimant ): string {
	return function_exists( 'extrachill_events_artist_instagram_url' ) ? extrachill_events_artist_instagram_url( $events_term_id, $claimant ) : '';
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

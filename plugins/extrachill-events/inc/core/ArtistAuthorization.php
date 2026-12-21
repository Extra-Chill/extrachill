<?php
/**
 * Canonical artist identity and authority policy.
 *
 * @package ExtraChillEvents\Core
 */

namespace ExtraChillEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates the canonical artist term to Artist Platform profile binding and
 * authorizes an actor as an authority for that artist.
 *
 * Authority requires a two-way binding: the canonical `artist` term on the main
 * site must reference a published `artist_profile`, that profile must reference
 * the same term, and the actor must appear on the profile roster.
 */
class ArtistAuthorization {

	/**
	 * Authorize an actor as an authority for one canonical artist.
	 *
	 * @param int $artist_term_id Canonical artist term ID.
	 * @param int $user_id        Actor user ID.
	 * @return true|\WP_Error True when authorized, otherwise a denial.
	 */
	public function authorize_artist( int $artist_term_id, int $user_id ) {
		$profile_id = $this->artist_profile_id( $artist_term_id );
		if ( is_wp_error( $profile_id ) ) {
			return $profile_id;
		}
		if ( ! in_array( $user_id, ec_artist_active_member_ids( $profile_id ), true ) ) {
			return $this->denied();
		}
		return true;
	}

	/**
	 * Resolve and verify the two-way canonical artist term to profile binding.
	 *
	 * @param int $artist_term_id Canonical artist term ID.
	 * @return int|\WP_Error Bound artist profile ID, or an error.
	 */
	private function artist_profile_id( int $artist_term_id ) {
		$main_blog_id   = (int) ec_get_blog_id( 'main' );
		$artist_blog_id = (int) ec_get_blog_id( 'artist' );
		if ( $main_blog_id < 1 || $artist_blog_id < 1 || $artist_term_id < 1 ) {
			return new \WP_Error( 'invalid_canonical_artist', __( 'A valid canonical artist is required.', 'extrachill-events' ), array( 'status' => 400 ) );
		}
		$profile_id = ec_artist_read_canonical_profile_pointer( $artist_term_id );
		if ( is_wp_error( $profile_id ) ) {
			return $profile_id;
		}
		if ( $profile_id < 1 ) {
			return new \WP_Error( 'invalid_canonical_artist', __( 'The canonical artist has no bound profile.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		$profile = ec_artist_binding_read_profile( $profile_id, $artist_blog_id );
		if ( empty( $profile ) || 'publish' !== $profile['status'] || absint( $profile['term_id'] ) !== $artist_term_id ) {
			return new \WP_Error( 'invalid_canonical_artist', __( 'The artist profile binding is invalid.', 'extrachill-events' ), array( 'status' => 409 ) );
		}
		return $profile_id;
	}

	/** Return a non-enumerating denial. */
	private function denied(): \WP_Error {
		return new \WP_Error( 'artist_authority_forbidden', __( 'You are not authorized for this artist.', 'extrachill-events' ), array( 'status' => 403 ) );
	}
}

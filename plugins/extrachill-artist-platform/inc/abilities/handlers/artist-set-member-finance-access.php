<?php
/**
 * Handler: extrachill/artist-set-member-finance-access
 *
 * Gives or removes an artist member's finance access: the artist's payout
 * account and payout dashboard, its sales, its Shop, and selling tickets as
 * the artist. Profile managers without it can still edit the profile and
 * shows. Only a member who has finance access (or a network administrator)
 * may change it, the same rule venues use (extrachill#2672).
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

/**
 * Permission callback: the acting user has finance access to the artist.
 *
 * @param array $input Ability input containing `id`.
 * @return bool
 */
function extrachill_artist_platform_ability_artist_finance_permission( $input ) {
	$artist_id = absint( $input['id'] ?? 0 );
	$actor     = extrachill_artist_platform_ability_actor( 'manage_artist' );
	if ( ! $artist_id ) {
		return false;
	}
	if ( $actor['trusted_system'] ) {
		return true;
	}
	return function_exists( 'ec_can_manage_artist_finances' ) && ec_can_manage_artist_finances( (int) $actor['user_id'], $artist_id );
}

/**
 * Give or remove one member's finance access.
 *
 * @param array $input { @type int $id Artist profile ID. @type int $user_id Member. @type bool $finance_access New state. }
 * @return array|WP_Error The member's new access, or why it did not change.
 */
function extrachill_artist_platform_ability_artist_set_member_finance_access( array $input ) {
	$artist_id = absint( $input['id'] ?? 0 );
	$user_id   = absint( $input['user_id'] ?? 0 );
	$enabled   = ! empty( $input['finance_access'] );
	if ( ! extrachill_artist_platform_ability_artist_finance_permission( $input ) ) {
		return new WP_Error( 'artist_access_denied', __( 'Only members with finance access can change who has it.', 'extrachill-artist-platform' ), array( 'status' => 403 ) );
	}
	if ( ! $user_id || ! class_exists( '\ExtraChill\Users\Teams\TeamMembershipRepository' ) ) {
		return new WP_Error( 'artist_member_not_found', __( 'That person is not a manager of this artist.', 'extrachill-artist-platform' ), array( 'status' => 404 ) );
	}

	$repository = new \ExtraChill\Users\Teams\TeamMembershipRepository();
	$member     = $repository->get( 'artist', $artist_id, $user_id );
	if ( is_wp_error( $member ) ) {
		return $member;
	}
	if ( ! $member || 'active' !== $member['status'] ) {
		return new WP_Error( 'artist_member_not_found', __( 'That person is not a manager of this artist.', 'extrachill-artist-platform' ), array( 'status' => 404 ) );
	}

	if ( (bool) $member['is_owner'] !== $enabled ) {
		// The team store records who changed it, so a named user is required.
		$actor_id = (int) extrachill_artist_platform_ability_actor( 'manage_artist' )['user_id'];
		if ( $actor_id < 1 ) {
			return new WP_Error( 'artist_access_denied', __( 'Run this as the member making the change.', 'extrachill-artist-platform' ), array( 'status' => 403 ) );
		}
		$adapter = \ExtraChill\Users\Teams\TeamOnboardingAdapters::get( 'artist' );
		if ( null === $adapter ) {
			return new WP_Error( 'artist_membership_unavailable', __( 'Artist memberships are not available right now.', 'extrachill-artist-platform' ), array( 'status' => 503 ) );
		}
		$result = $repository->change_member(
			$adapter,
			$artist_id,
			$user_id,
			(int) $member['version'],
			$enabled,
			false,
			$actor_id
		);
		if ( is_wp_error( $result ) ) {
			if ( 'artist_membership_last_owner' === $result->get_error_code() ) {
				return new WP_Error( 'artist_last_finance_member', __( 'Someone has to keep finance access. Give it to another manager first.', 'extrachill-artist-platform' ), array( 'status' => 409 ) );
			}
			return $result;
		}
	}

	return array(
		'id'             => $artist_id,
		'user_id'        => $user_id,
		'finance_access' => $enabled,
	);
}

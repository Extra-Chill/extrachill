<?php
/**
 * Optional claim boundary for adapters whose claim anchor is not a membership team.
 *
 * @package ExtraChillUsers\Teams
 */

namespace ExtraChill\Users\Teams;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets a claim adapter own what "approved" means.
 *
 * By default an approved claim makes the claimant the owner of the claimed
 * team in the team membership store, keyed by the same team type. That only works when
 * the claimed entity IS a membership team (a venue term). Some claims anchor on
 * an entity that resolves to a different team on approval: an Events artist
 * term resolves to an `artist_profile` team, which may not exist yet. An
 * adapter implementing this interface replaces the membership read and the
 * owner grant; the repository still owns the claim row, its transaction, the
 * optimistic version and the review authority.
 */
interface TeamClaimResolver {

	/**
	 * Membership rows that already cover the claimed entity.
	 *
	 * Called under the claim anchor lock while a claim is submitted. A
	 * claimant listed here is rejected as already belonging to the team.
	 *
	 * @param int $team_id Claim anchor ID.
	 * @return array|\WP_Error Rows carrying at least `user_id`.
	 */
	public function claim_members( int $team_id );

	/**
	 * Apply, or verify, the effect of an approved claim.
	 *
	 * Runs inside the review transaction instead of the default owner grant.
	 * Returning an error rolls the review back and leaves the claim pending.
	 *
	 * @param array $claim         Locked, hydrated claim row.
	 * @param int   $actor_user_id Reviewing operator.
	 * @return true|\WP_Error
	 */
	public function approve_claim( array $claim, int $actor_user_id );
}

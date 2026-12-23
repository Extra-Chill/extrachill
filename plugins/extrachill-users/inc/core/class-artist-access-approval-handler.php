<?php
/**
 * Applies approved artist access requests.
 *
 * Loaded only when Agents API asks for handlers, so its interface exists.
 *
 * @package ExtraChill\Users
 */

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;

defined( 'ABSPATH' ) || exit;

/** Pending-action handler for the `extrachill_artist_access` kind. */
final class ExtraChill_Users_Artist_Access_Approval_Handler implements WP_Agent_Pending_Action_Handler {

	/**
	 * Who may decide depends on the actor, which handlers do not get.
	 *
	 * See extrachill_users_can_resolve_artist_access_action().
	 *
	 * @param WP_Agent_Pending_Action    $action   Stored action.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param array                      $payload  Untrusted decision payload.
	 * @param array                      $context  Caller context.
	 */
	public function can_resolve_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): bool {
		return true;
	}

	/**
	 * Grant access once for an accepted request. Rejecting leaves the request open.
	 *
	 * @param WP_Agent_Pending_Action    $action   Stored action.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param array                      $payload  Untrusted decision payload.
	 * @param array                      $context  Caller context, with the one-time receipt.
	 */
	public function handle_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): mixed {
		if ( ! $decision->is_accepted() ) {
			return null;
		}

		$input   = $action->get_apply_input();
		$receipt = $context['receipt'] ?? null;
		if ( ! $receipt instanceof WP_Agent_Pending_Action_Receipt || ! $receipt->consume( 'extrachill_artist_access', $input ) ) {
			return new WP_Error( 'artist_access_not_approved', 'This artist access grant was not approved.', array( 'status' => 403 ) );
		}

		return extrachill_users_grant_artist_access( absint( $input['user_id'] ?? 0 ), sanitize_text_field( $input['type'] ?? '' ) );
	}
}

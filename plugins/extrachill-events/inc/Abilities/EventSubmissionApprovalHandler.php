<?php
/** Publishes approved public event submissions. Loaded only when Agents API asks for handlers. */

namespace ExtraChillEvents\Abilities;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;

defined( 'ABSPATH' ) || exit;

final class EventSubmissionApprovalHandler implements WP_Agent_Pending_Action_Handler {
	/** Who may decide depends on the actor, which handlers do not get. See EventSubmissionApproval::canResolve(). */
	public function can_resolve_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): bool {
		return true;
	}

	/** Publish on acceptance. Rejection is applied by EventSubmissionApproval::onResolved(), once it is saved. */
	public function handle_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): mixed {
		return $decision->is_accepted() ? EventSubmissionApproval::approve( (array) $action->get_apply_input(), $context['receipt'] ?? null ) : null;
	}
}

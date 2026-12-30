<?php
/**
 * Compatibility for pending artist access approvals staged before self-service.
 *
 * @package ExtraChill\Users
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'wp_agent_pending_action_handlers', 'extrachill_users_artist_access_action_handlers' );
add_filter( 'agents_pending_action_can_resolve', 'extrachill_users_can_resolve_artist_access_action', PHP_INT_MAX, 4 );

/** Register the handler that grants approved artist access. */
function extrachill_users_artist_access_action_handlers( $handlers ) {
	require_once __DIR__ . '/class-artist-access-approval-handler.php';
	$handlers['extrachill_artist_access'] = new ExtraChill_Users_Artist_Access_Approval_Handler();
	return $handlers;
}

/**
 * Require a network administrator to decide artist access.
 *
 * By default the person who asked for access and site administrators may decide.
 * This only narrows that. An actor with no WordPress user, such as the bearer of
 * a signed link, keeps whatever earlier callbacks decided.
 *
 * @param mixed                                            $allowed  Whether the actor may decide so far.
 * @param \AgentsAPI\AI\Approvals\WP_Agent_Pending_Action   $action   Stored action.
 * @param \AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision $decision Decision.
 * @param \AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor $actor    Authenticated actor.
 * @return mixed
 */
function extrachill_users_can_resolve_artist_access_action( $allowed, $action, $decision, $actor ) {
	if ( true !== $allowed || 'extrachill_artist_access' !== $action->get_kind() || $actor->acting_user_id <= 0 ) {
		return $allowed;
	}
	return user_can( $actor->acting_user_id, 'manage_network_options' );
}

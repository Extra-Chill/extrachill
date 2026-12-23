<?php
/**
 * Artist access pending-action approvals. Data Machine is optional.
 *
 * @package ExtraChill\Users
 */

use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachine\Engine\AI\Actions\SignPendingActionResolutionAbility;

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

/**
 * Stage and sign an approval, retaining the action ID even if signing fails.
 * No reject link: pending-action rejection does not clear the access request.
 *
 * @return string Approve URL, or empty string for manage-only email fallback.
 */
function extrachill_users_stage_artist_access_approval( $user_id, $user, $type ) {
	if ( ! class_exists( PendingActionHelper::class ) || ! class_exists( SignPendingActionResolutionAbility::class ) ) {
		return '';
	}
	$input   = array(
		'user_id' => (int) $user_id,
		'type'    => $type,
	);
	$summary = sprintf( 'Approve artist platform access for %s (%s) as %s', $user->display_name, $user->user_email, $type );
	$staged  = PendingActionHelper::stage(
		array(
			'kind'            => 'extrachill_artist_access',
			'summary'         => $summary,
			'apply_input'     => $input,
			'preview_data'    => $input + array( 'summary' => $summary ),
			'ttl'             => 2592000,
			'resolver_grants' => array(
				array(
					'type'  => 'operator',
					'kinds' => array( 'extrachill_artist_access' ),
				),
			),
		)
	);
	if ( isset( $staged['staged'] ) && false === $staged['staged'] ) {
		return '';
	}
	$action_id = (string) ( $staged['action_id'] ?? $staged['payload']['pending_action']['action_id'] ?? $staged['payload']['action_id'] ?? '' );
	if ( '' === $action_id ) {
		return '';
	}
	$request = get_user_meta( $user_id, 'artist_access_request', true );
	if ( is_array( $request ) ) {
		$request['action_id'] = $action_id;
		update_user_meta( $user_id, 'artist_access_request', $request );
	}
	$signed = SignPendingActionResolutionAbility::execute(
		array(
			'action_id' => $action_id,
			'lifetime'  => 2592000,
		)
	);
	return ! empty( $signed['success'] ) ? (string) ( $signed['approve_url'] ?? '' ) : '';
}

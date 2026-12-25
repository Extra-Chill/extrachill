<?php
/**
 * Runs a self-only ability for the user a command names.
 *
 * @package ExtraChill\CLI\Traits
 */

namespace ExtraChill\CLI\Traits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The extrachill-users settings and profile abilities act on the current user and ignore
 * any `user_id` they are given, so the command must become that user while they run.
 */
trait ExecutesAsUser {

	/**
	 * Execute an ability as a user, then return to the operator.
	 *
	 * @param \WP_User    $user    User the ability acts on.
	 * @param \WP_Ability $ability Ability to run.
	 * @param array       $input   Ability input.
	 * @return mixed Ability result.
	 */
	private function execute_as( \WP_User $user, \WP_Ability $ability, array $input ) {
		$operator_id = get_current_user_id();
		wp_set_current_user( (int) $user->ID );
		try {
			return $ability->execute( $input );
		} finally {
			wp_set_current_user( $operator_id );
		}
	}
}

<?php
/**
 * Team Member Helper Functions
 *
 * @package ExtraChill\Users
 * @since 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/team-members/role.php';
require_once __DIR__ . '/team-experience/events.php';
require_once __DIR__ . '/team-members/lifecycle.php';

/**
 * Check team member status.
 *
 * Only the active tier on the main site counts. Super-admins always count,
 * regardless of role assignment. For Studio access, check access_studio instead.
 *
 * @param int $user_id User ID (0 = current user).
 * @return bool
 */
function ec_is_team_member( $user_id = 0 ) {
	if ( ! $user_id ) {
		$user_id = get_current_user_id();
	}

	if ( ! $user_id ) {
		return false;
	}

	if ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) {
		return true;
	}

	return 'active' === ec_users_get_team_tier( (int) $user_id );
}

/**
 * Check if user has account on extrachill.com.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function ec_has_main_site_account( $user_id ) {
	if ( ! $user_id ) {
		return false;
	}

	$has_account = false;

	$main_blog_id = ec_get_blog_id( 'main' );
	if ( ! $main_blog_id ) {
		return false;
	}

	if ( function_exists( 'switch_to_blog' ) ) {
		global $current_user;

		// is_user_member_of_blog() takes the blog ID and reads network-global
		// usermeta, so no blog switch is needed.
		if ( isset( $current_user ) && $current_user instanceof WP_User ) {
			$has_account = is_user_member_of_blog( $user_id, $main_blog_id );
		}
	}

	return $has_account;
}

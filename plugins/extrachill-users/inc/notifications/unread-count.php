<?php
/**
 * Unread Notification Count
 *
 * Feeds the unread dot and Notifications item in the avatar menu
 * (inc/avatar-menu.php) on every site in the network. The notification table is
 * keyed by base_prefix, so no switch_to_blog is required.
 *
 * @package ExtraChill\Users
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get the current user's unread notification count from the substrate.
 *
 * Thin wrapper over the extrachill/get-notification-unread-count ability
 * (registered by this plugin). Falls back to 0 if the ability is unavailable.
 *
 * @return int Unread notification count.
 */
function extrachill_users_get_unread_notification_count() {
	if ( ! function_exists( 'wp_get_ability' ) ) {
		return 0;
	}

	$ability = wp_get_ability( 'extrachill/get-notification-unread-count' );
	if ( ! $ability ) {
		return 0;
	}

	$result = $ability->execute( array( 'user_id' => get_current_user_id() ) );
	if ( is_wp_error( $result ) || ! is_array( $result ) ) {
		return 0;
	}

	return isset( $result['unread_count'] ) ? (int) $result['unread_count'] : 0;
}

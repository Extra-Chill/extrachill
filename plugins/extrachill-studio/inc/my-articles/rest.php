<?php
/**
 * Studio-side bridge to the main site's article inventory.
 *
 * @package ExtraChillStudio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Use the Compose gate and also admit users who can open Studio to review.
 *
 * @return true|WP_Error
 */
function ec_studio_my_articles_permission_check() {
	$permission = ec_studio_compose_permission_check();
	if ( true === $permission || ( is_user_logged_in() && ( ec_studio_can_review_submissions() || ec_users_can_review_team_claims() ) ) ) {
		return true;
	}

	return $permission;
}

/**
 * Relay the requested page as the signed-in user, never a client-supplied author.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function ec_studio_list_my_articles( WP_REST_Request $request ) {
	return ec_studio_compose_relay_response(
		ec_cross_site_rest_request(
			'main',
			'GET',
			'/extrachill/v1/blog/studio-my-articles',
			array(
				'target_runtime' => true,
				'user_id'        => get_current_user_id(),
				'query'          => array( 'page' => (int) $request['page'] ),
			)
		)
	);
}

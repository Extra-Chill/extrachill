<?php
/**
 * One turn of an AI adventure game.
 *
 * POST /extrachill/v1/ai-adventure
 *
 * Anyone may play. extrachill-ai-adventure owns the arguments, the signed game
 * state, the rate limits and the handler (extrachill-ai-adventure.php and
 * inc/runtime/game-request.php).
 *
 * @package ExtraChillAPI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_ai_adventure_route' );

/** Register gameplay where AI Adventure, which runs only on some sites, is loaded. */
function extrachill_api_register_ai_adventure_route() {
	if ( ! function_exists( 'extrachill_ai_adventure_handle_request' ) ) {
		return;
	}

	register_rest_route(
		'extrachill/v1',
		'/ai-adventure',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_ai_adventure_handle_request',
			'permission_callback' => 'extrachill_ai_adventure_permission_check',
			'args'                => extrachill_ai_adventure_rest_args(),
		)
	);
}

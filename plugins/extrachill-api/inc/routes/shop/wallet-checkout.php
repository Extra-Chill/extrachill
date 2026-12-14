<?php
/**
 * Protected transport for the Shop wallet checkout ability.
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_wallet_checkout_route' );

/** Register the same public-write admission policy as hosted Buy now. */
function extrachill_api_register_wallet_checkout_route() {
	register_rest_route(
		'extrachill/v1',
		'/shop/wallet-checkout',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'permission_callback' => 'extrachill_api_merch_checkout_permission',
			'callback'            => 'extrachill_api_wallet_checkout',
		)
	);
}

/**
 * Pass JSON to Shop for schema validation and payment creation.
 *
 * @param WP_REST_Request $request Admitted wallet checkout request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_wallet_checkout( WP_REST_Request $request ) {
	$ability = wp_get_ability( 'extrachill/start-wallet-checkout' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', 'Checkout unavailable.', array( 'status' => 503 ) );
	}
	$input = (array) $request->get_json_params();
	unset( $input['turnstile_response'] );
	$result = $ability->execute( $input );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$response = rest_ensure_response( $result );
	$response->header( 'Cache-Control', 'private, no-store' );
	return $response;
}

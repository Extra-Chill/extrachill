<?php
/**
 * Public Buy now merch checkout admission; Shop owns payments.
 *
 * POST /wp-json/extrachill/v1/shop/checkout -> extrachill/start-merch-checkout
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

add_action( 'extrachill_api_register_routes', 'extrachill_api_register_merch_checkout_route' );

/**
 * Register the Buy now checkout route.
 */
function extrachill_api_register_merch_checkout_route() {
	register_rest_route(
		'extrachill/v1',
		'/shop/checkout',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'extrachill_api_merch_checkout',
			'permission_callback' => 'extrachill_api_merch_checkout_permission',
			'args'                => array(
				'product'            => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => true,
				),
				'variation'          => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'size'               => array(
					'type'      => 'string',
					'maxLength' => 100,
				),
				'quantity'           => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 10,
					'default' => 1,
				),
				'email'              => array(
					'type'   => 'string',
					'format' => 'email',
				),
				'return_url'         => array(
					'type'      => 'string',
					'maxLength' => 2000,
				),
				'turnstile_response' => array( 'type' => 'string' ),
			),
		)
	);
}

/**
 * Turnstile, then the shared public-write limiter. Fails closed.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function extrachill_api_merch_checkout_permission( WP_REST_Request $request ) {
	if ( ! function_exists( 'ec_turnstile_check_request' ) ) {
		return new WP_Error( 'merch_security_unavailable', 'Security verification unavailable.', array( 'status' => 503 ) );
	}
	$result = ec_turnstile_check_request( $request );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	return extrachill_api_check_public_write_rate_limit( $request, 'merch-checkout', (int) apply_filters( 'extrachill_api_merch_checkout_rate_limit', 5 ) );
}

/**
 * Adapt the request to extrachill/start-merch-checkout.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function extrachill_api_merch_checkout( WP_REST_Request $request ) {
	// The protected route runs on Shop so the hidden ability cannot be invoked
	// through an unprotected remote core REST runner.
	$ability = wp_get_ability( 'extrachill/start-merch-checkout' );
	if ( ! $ability ) {
		return new WP_Error( 'ability_not_found', 'Checkout unavailable.', array( 'status' => 503 ) );
	}
	$quantity  = $request->get_param( 'quantity' );
	$input     = array(
		'product'  => (int) $request['product'],
		'quantity' => null === $quantity ? 1 : (int) $quantity,
	);
	$variation = (int) $request->get_param( 'variation' );
	if ( $variation > 0 ) {
		$input['variation'] = $variation;
	}
	foreach ( array( 'size', 'email', 'return_url' ) as $key ) {
		$value = $request->get_param( $key );
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$input[ $key ] = 'size' === $key ? sanitize_text_field( $value ) : trim( $value );
		}
	}
	$result = $ability->execute( $input );
	return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
}

<?php
/**
 * Buy now merch checkout ability. Public checkout is admitted only by the
 * protected API adapter (POST extrachill/v1/shop/checkout).
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_shop_register_merch_checkout_ability' );

/**
 * Register extrachill/start-merch-checkout.
 */
function extrachill_shop_register_merch_checkout_ability() {
	wp_register_ability(
		'extrachill/start-merch-checkout',
		array(
			'label'               => 'Start merch checkout',
			'description'         => 'Buy one merch product now: create a pending order and start seller-settled Stripe hosted checkout, no cart.',
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'product' ),
				'properties'           => array(
					'product'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Product ID.',
					),
					'variation'  => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Variation ID of a sized product. A variable product needs this or size.',
					),
					'size'       => array(
						'type'        => 'string',
						'maxLength'   => 100,
						'description' => 'Size slug or name of a sized product. A variable product needs this or variation.',
					),
					'quantity'   => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 10,
						'default' => 1,
					),
					'email'      => array(
						'type'   => 'string',
						'format' => 'email',
					),
					'return_url' => array(
						'type'        => 'string',
						'format'      => 'uri',
						'maxLength'   => 2000,
						'description' => 'Network page to return to when the buyer cancels. Defaults to the cart.',
					),
					'in_person'  => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'In-person handoff: no shipping charged or address collected; Stripe asks only for email and phone. The product must be offered in person.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'checkout_url' => array( 'type' => 'string' ),
					'session_id'   => array( 'type' => 'string' ),
				),
			),
			'permission_callback' => '__return_true',
			'execute_callback'    => 'extrachill_shop_start_buy_now_checkout',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);
}

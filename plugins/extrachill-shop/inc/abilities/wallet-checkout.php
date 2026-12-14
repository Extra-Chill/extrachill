<?php
/**
 * Wallet checkout abilities, exposed only through the protected Shop route and operator CLI.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_shop_register_wallet_abilities' );

/** Register the browser and operator entry points. */
function extrachill_shop_register_wallet_abilities() {
	$address_fields = array_fill_keys(
		array( 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ),
		array(
			'type'      => 'string',
			'maxLength' => 200,
		)
	);
	wp_register_ability(
		'extrachill/start-wallet-checkout',
		array(
			'label'               => 'Start merch wallet checkout',
			'description'         => 'Prepare a direct Stripe PaymentIntent for a shippable Buy now order.',
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'product', 'quantity', 'account', 'amount', 'email', 'name', 'address', 'terms_version' ),
				'additionalProperties' => false,
				'properties'           => array(
					'product'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'variation'     => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'quantity'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 10,
					),
					'account'       => array(
						'type'    => 'string',
						'pattern' => '^acct_[a-zA-Z0-9]+$',
					),
					'amount'        => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'email'         => array(
						'type'      => 'string',
						'format'    => 'email',
						'maxLength' => 254,
					),
					'name'          => array(
						'type'      => 'string',
						'maxLength' => 200,
					),
					'terms_version' => array(
						'type'      => 'string',
						'maxLength' => 80,
					),
					'address'       => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'line1', 'city', 'state', 'postal_code', 'country' ),
						'properties'           => $address_fields,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'client_secret' => array( 'type' => 'string' ),
					'return_url'    => array( 'type' => 'string' ),
				),
			),
			'permission_callback' => '__return_true',
			'execute_callback'    => 'extrachill_shop_start_wallet_checkout',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);
	wp_register_ability(
		'extrachill/shop-backfill-payment-domains',
		array(
			'label'               => 'Backfill Stripe payment domains',
			'description'         => 'Register wallet domains on Shop-managed Stripe accounts with charges enabled.',
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'permission_callback' => 'extrachill_shop_operator_permission',
			'execute_callback'    => 'extrachill_shop_backfill_payment_domains',
			'meta'                => array( 'show_in_rest' => false ),
		)
	);
}

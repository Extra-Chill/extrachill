<?php
/** Ticket abilities. Public checkout is admitted only by the protected API adapter. */
defined( 'ABSPATH' ) || exit;
/** Public inventory count; order and buyer details stay private. */
function extrachill_shop_get_event_ticket_holds( array $input ): array {
	return extrachill_shop_held_ticket_quantities( (int) $input['event'] );
}

/** Output schema of a seller's ticket sales totals. */
function extrachill_shop_ticket_sales_totals_output_schema(): array {
	return array(
		'type'       => 'object',
		'required'   => array( 'events' ),
		'properties' => array(
			'events' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'event_id' => array( 'type' => 'integer' ),
						'totals'   => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'currency'          => array( 'type' => 'string' ),
									// Decimal places in the minor unit: 2 for cents, 0 for yen.
									'currency_exponent' => array( 'type' => 'integer' ),
									'orders'            => array( 'type' => 'integer' ),
									'gross_minor'       => array( 'type' => 'integer' ),
									'fees_minor'        => array( 'type' => 'integer' ),
									'refunds_minor'     => array( 'type' => 'integer' ),
									'net_minor'         => array( 'type' => 'integer' ),
									'card_fees_paid_by_seller' => array( 'type' => 'boolean' ),
								),
							),
						),
					),
				),
			),
		),
	);
}

add_action( 'wp_abilities_api_init', 'extrachill_shop_register_ticket_abilities' );
function extrachill_shop_register_ticket_abilities() {
	wp_register_ability( 'extrachill/get-event-ticket-holds', array(
		'label'               => 'Get event ticket holds',
		'description'         => 'Read the quantity of tickets held in checkout for an event.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'event' ),
			'properties'           => array(
				'event' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'required'   => array( 'held' ),
			'properties' => array(
				'held'    => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				// Held tickets per ticket type ID.
				'by_type' => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				),
			),
		),
		'permission_callback' => '__return_true',
		'execute_callback'    => 'extrachill_shop_get_event_ticket_holds',
		'meta'                => array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'   => true,
				'idempotent' => true,
			),
		),
	) );
	wp_register_ability( 'extrachill/get-ticket-checkout-prices', array(
		'label'               => 'Get ticket checkout prices',
		'description'         => 'Read the subtotal, service fee and total by ticket type and quantity.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'event' ),
			'properties'           => array(
				'event' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'code'  => array(
					'type'      => 'string',
					'maxLength' => 32,
				),
			),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'required'   => array( 'currency', 'prices' ),
			'properties' => array(
				'currency' => array( 'type' => 'string' ),
				'prices'   => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'ticket_type'       => array( 'type' => 'string' ),
							'quantity'          => array( 'type' => 'integer' ),
							'subtotal_minor'    => array( 'type' => 'integer' ),
							'service_fee_minor' => array( 'type' => 'integer' ),
							'total_minor'       => array( 'type' => 'integer' ),
							'price_key'         => array( 'type' => 'string' ),
						),
					),
				),
			),
		),
		'permission_callback' => '__return_true',
		'execute_callback'    => 'extrachill_shop_get_ticket_checkout_prices',
		'meta'                => array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'   => true,
				'idempotent' => true,
			),
		),
	) );
	wp_register_ability( 'extrachill/start-ticket-checkout', array(
		'label'               => 'Start ticket checkout',
		'description'         => 'Start seller-settled Stripe ticket checkout.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'event', 'quantity', 'name', 'email' ),
			'properties'           => array(
				'event'              => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'quantity'           => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 10,
				),
				'name'               => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 100, // The checkout callback also enforces Events' byte limit.
				),
				'email'              => array(
					'type'   => 'string',
					'format' => 'email',
				),
				// Optional in the schema so a missing answer returns the
				// dedicated terms_required error instead of a schema failure.
				'venue_show_updates' => array( 'type' => 'boolean' ),
				'terms_accepted'     => array(
					'type'        => 'boolean',
					'description' => 'The buyer agreed to the Terms of Service. Must be true.',
				),
				'ticket_type'        => array(
					'type'        => 'string',
					'maxLength'   => 40,
					'description' => 'Ticket type ID. Optional when the show sells one type.',
				),
				'code'               => array(
					'type'        => 'string',
					'maxLength'   => 32,
					'description' => 'Discount or access code the buyer entered.',
				),
				'expected_price'     => array(
					'type'        => 'string',
					'maxLength'   => 64,
					'description' => 'Price key from the displayed breakdown.',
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
		'execute_callback'    => 'extrachill_shop_start_ticket_checkout',
		'meta'                => array( 'show_in_rest' => false ),
	) );
	if ( function_exists( 'ec_ticket_checkout_cancel_annotations' ) && function_exists( 'extrachill_signed_token_schema' ) ) {
		wp_register_ability( 'extrachill/cancel-ticket-checkout', array(
			'label'               => 'Cancel ticket checkout',
			'description'         => 'Cancel the unpaid checkout identified by a signed return link.',
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'event', 'token' ),
				'properties'           => array(
					'event' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'token' => extrachill_signed_token_schema(),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'required'   => array( 'cancelled', 'expired' ),
				'properties' => array(
					'cancelled' => array( 'type' => 'boolean' ),
					'expired'   => array( 'type' => 'boolean' ),
				),
			),
			'permission_callback' => static fn( array $input ): bool => extrachill_shop_ticket_cancel_order_id( $input ) > 0,
			'execute_callback'    => 'extrachill_shop_cancel_ticket_checkout',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => ec_ticket_checkout_cancel_annotations(),
			),
		) );
	}
	wp_register_ability( 'extrachill/refund-ticket-order', array(
		'label'               => 'Refund ticket order',
		'description'         => 'Refund an unredeemed ticket order.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'order_reference' ),
			'properties'           => array(
				'order_reference' => array(
					'type'      => 'string',
					'minLength' => 1,
				),
			),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array( 'refunded' => array( 'type' => 'boolean' ) ),
		),
		'permission_callback' => 'extrachill_shop_ticket_refund_permission',
		'execute_callback'    => 'extrachill_shop_refund_ticket_order',
		'meta'                => array( 'show_in_rest' => true ),
	) );
	wp_register_ability( 'extrachill/refund-event-ticket-orders', array(
		'label'               => 'Refund a show\'s ticket orders',
		'description'         => 'Refund every ticket order for a show that nobody has checked in on. Requires finance authority on the show\'s seller.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'event_id' ),
			'properties'           => array(
				'event_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'refunded'   => array( 'type' => 'integer' ),
				'checked_in' => array( 'type' => 'integer' ),
				'failed'     => array( 'type' => 'integer' ),
			),
		),
		'permission_callback' => 'extrachill_shop_event_ticket_refund_permission',
		'execute_callback'    => 'extrachill_shop_refund_event_ticket_orders',
		'meta'                => array( 'show_in_rest' => true ),
	) );
	wp_register_ability( 'extrachill/get-event-ticket-order-report', array(
		'label'               => 'Get a show\'s ticket order report',
		'description'         => 'Every paid ticket order for a show with its buyer, ticket type, code and money split, for the sales report. Requires managing the show\'s seller.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'event_id' ),
			'properties'           => array(
				'event_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'required'   => array( 'orders' ),
			'properties' => array(
				'orders' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'order_reference'   => array( 'type' => 'string' ),
							'name'              => array( 'type' => 'string' ),
							'email'             => array( 'type' => 'string' ),
							'ticket_type'       => array( 'type' => 'string' ),
							'code'              => array( 'type' => 'string' ),
							'quantity'          => array( 'type' => 'integer' ),
							'subtotal_minor'    => array( 'type' => 'integer' ),
							'service_fee_minor' => array( 'type' => 'integer' ),
							'discount_minor'    => array( 'type' => 'integer' ),
							'total_minor'       => array( 'type' => 'integer' ),
							'fees_minor'        => array( 'type' => 'integer' ),
							'refunded_minor'    => array( 'type' => 'integer' ),
							'currency'          => array( 'type' => 'string' ),
							'state'             => array( 'type' => 'string' ),
						),
					),
				),
			),
		),
		'permission_callback' => 'extrachill_shop_event_ticket_refund_permission',
		'execute_callback'    => 'extrachill_shop_get_event_ticket_order_report',
		'meta'                => array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'   => true,
				'idempotent' => true,
			),
		),
	) );
	wp_register_ability( 'extrachill/get-seller-ticket-sales-totals', array(
		'label'               => 'Get a seller\'s ticket sales totals',
		'description'         => 'What buyers paid, Extra Chill fees, refunds and what the seller keeps on each show, from the ticket orders paid to the seller. Requires finance authority on the seller.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'required'             => array( 'seller' ),
			'properties'           => array(
				'seller' => extrachill_shop_seller_input_schema(),
			),
			'additionalProperties' => false,
		),
		'output_schema'       => extrachill_shop_ticket_sales_totals_output_schema(),
		'permission_callback' => 'extrachill_shop_authorize_seller_read_input',
		'execute_callback'    => 'extrachill_shop_get_seller_ticket_sales_totals',
		'meta'                => array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'   => true,
				'idempotent' => true,
			),
		),
	) );
	wp_register_ability( 'extrachill/list-my-ticket-orders', array(
		'label'               => 'List my ticket orders',
		'description'         => 'List the current user\'s ticket orders and their passes.',
		'category'            => 'extrachill-shop',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array(),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'orders' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'reference'   => array( 'type' => 'string' ),
							'order_id'    => array( 'type' => 'integer' ),
							'event_id'    => array( 'type' => 'integer' ),
							'event_title' => array( 'type' => 'string' ),
							'event_url'   => array( 'type' => 'string' ),
							'quantity'    => array( 'type' => 'integer' ),
							'status'      => array( 'type' => 'string' ),
							'created_at'  => array( 'type' => 'string' ),
							'passes'      => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'code'   => array( 'type' => 'string' ),
										'status' => array( 'type' => 'string' ),
										'url'    => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
		),
		'permission_callback' => 'is_user_logged_in',
		'execute_callback'    => 'extrachill_shop_list_my_ticket_orders',
		'meta'                => array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'   => true,
				'idempotent' => true,
			),
		),
	) );
}

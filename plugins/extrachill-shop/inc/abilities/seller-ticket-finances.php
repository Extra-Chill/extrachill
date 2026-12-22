<?php
/**
 * Ability: extrachill/get-seller-ticket-finances
 *
 * Payout status and ticket sales totals for one seller in one read, so the
 * Tickets tab asks Shop once (extrachill#2829). Composes the callbacks of
 * `extrachill/shop-stripe-status` and `extrachill/get-seller-ticket-sales-totals`;
 * each part succeeds or fails on its own.
 *
 * @package ExtraChillShop
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_shop_register_seller_ticket_finances_ability' );

/**
 * Register the get-seller-ticket-finances ability.
 */
function extrachill_shop_register_seller_ticket_finances_ability(): void {
	$failed = array(
		'type'       => 'object',
		'required'   => array( 'error' ),
		'properties' => array(
			'error' => array(
				'type'       => 'object',
				'required'   => array( 'code', 'message' ),
				'properties' => array(
					'code'    => array( 'type' => 'string' ),
					'message' => array( 'type' => 'string' ),
				),
			),
		),
	);

	wp_register_ability(
		'extrachill/get-seller-ticket-finances',
		array(
			'label'               => __( 'Get a seller\'s ticket finances', 'extrachill-shop' ),
			'description'         => __( 'Payout status and ticket sales totals for a seller (artist, venue, or promoter) in one read. A part that fails holds an error; the other is still returned. Requires finance authority on the seller.', 'extrachill-shop' ),
			'category'            => 'extrachill-shop',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'seller' ),
				'properties'           => array(
					'seller' => extrachill_shop_seller_input_schema(),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'required'   => array( 'payout_status', 'sales_totals' ),
				'properties' => array(
					'payout_status' => array( 'anyOf' => array( $failed, extrachill_shop_stripe_status_output_schema() ) ),
					'sales_totals'  => array( 'anyOf' => array( $failed, extrachill_shop_ticket_sales_totals_output_schema() ) ),
				),
			),
			'execute_callback'    => 'extrachill_shop_get_seller_ticket_finances',
			'permission_callback' => 'extrachill_shop_authorize_seller_read_input',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);
}

/**
 * Payout status and ticket sales totals for one seller.
 *
 * @param array $input `{ seller }`.
 * @return array{payout_status: array, sales_totals: array}|WP_Error
 */
function extrachill_shop_get_seller_ticket_finances( array $input ): array|WP_Error {
	$seller = extrachill_shop_seller_from_input( $input );
	if ( is_wp_error( $seller ) ) {
		return $seller;
	}
	return array(
		'payout_status' => extrachill_shop_seller_ticket_finances_part( 'extrachill_shop_ability_stripe_status', $input ),
		'sales_totals'  => extrachill_shop_seller_ticket_finances_part( 'extrachill_shop_get_seller_ticket_sales_totals', $input ),
	);
}

/**
 * Run one part, turning its failure into data so it cannot take the other down.
 *
 * @param callable $read  Ability callback for the part.
 * @param array    $input `{ seller }`.
 * @return array The part, or `{ error: { code, message } }`.
 */
function extrachill_shop_seller_ticket_finances_part( callable $read, array $input ): array {
	try {
		$result = $read( $input );
	} catch ( \Throwable $e ) {
		error_log( 'Extra Chill seller ticket finances: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operator visibility; the seller only sees a generic error.
		$result = new WP_Error( 'seller_finances_unavailable', __( 'This is not available right now.', 'extrachill-shop' ) );
	}
	if ( ! is_wp_error( $result ) ) {
		return $result;
	}
	return array(
		'error' => array(
			'code'    => (string) $result->get_error_code(),
			'message' => $result->get_error_message(),
		),
	);
}

<?php
/**
 * Ticket sales totals REST endpoint.
 *
 * Thin adapter over the extrachill-shop `extrachill/get-seller-ticket-sales-totals`
 * ability. The venue, promoter and artist Tickets tabs load it separately from
 * the sales list, so a slow Shop never holds up the list. The ability owns the
 * seller finance check and the amounts.
 *
 * Routes:
 * - GET /shop/tickets/sales-totals  extrachill/get-seller-ticket-sales-totals
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the ticket sales totals route.
 */
function extrachill_api_register_ticket_sales_totals_route() {
	extrachill_api_shop_register_ability_route(
		'/shop/tickets/sales-totals',
		array(
			array(
				'methods' => WP_REST_Server::READABLE,
				'ability' => 'extrachill/get-seller-ticket-sales-totals',
				'args'    => extrachill_api_shop_seller_args(),
			),
		)
	);
}
add_action( 'extrachill_api_register_routes', 'extrachill_api_register_ticket_sales_totals_route' );

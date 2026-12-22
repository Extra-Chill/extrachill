<?php
/**
 * Seller ticket finances REST endpoint.
 *
 * Thin adapter over the extrachill-shop `extrachill/get-seller-ticket-finances`
 * ability: payout status and ticket sales totals in one request. The venue,
 * promoter and artist Tickets tabs load it separately from the sales list, so
 * a slow Shop never holds up the list. The ability owns the seller finance
 * check and both parts.
 *
 * Routes:
 * - GET /shop/tickets/finances  extrachill/get-seller-ticket-finances
 *
 * @package ExtraChillAPI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the seller ticket finances route.
 */
function extrachill_api_register_ticket_finances_route() {
	extrachill_api_shop_register_ability_route(
		'/shop/tickets/finances',
		array(
			array(
				'methods' => WP_REST_Server::READABLE,
				'ability' => 'extrachill/get-seller-ticket-finances',
				'args'    => extrachill_api_shop_seller_args(),
			),
		)
	);
}
add_action( 'extrachill_api_register_routes', 'extrachill_api_register_ticket_finances_route' );

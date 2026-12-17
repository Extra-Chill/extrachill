/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Ask Shop, which records ticket orders, what each show took for a seller.
 *
 * Loaded separately from the sales list, so a slow Shop never holds it up.
 *
 * @param {Object} seller `{ type, id }` seller.
 * @return {Promise<Object|null>} Totals arrays keyed by event ID, or null when Shop is unavailable.
 */
export const getSellerSalesTotals = async ( seller ) => {
	try {
		const result = await apiFetch( {
			path: `/extrachill/v1/shop/tickets/sales-totals?${ new URLSearchParams(
				{
					seller_type: seller.type,
					seller_id: String( seller.id ),
				}
			) }`,
		} );
		const byEvent = {};
		for ( const event of result?.events || [] ) {
			byEvent[ event.event_id ] = event.totals || [];
		}
		return byEvent;
	} catch {
		return null;
	}
};

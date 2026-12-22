/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

const payoutState = ( part ) => {
	if ( ! part || part.error ) {
		return 'unknown';
	}
	return part.can_receive_payments ? 'ready' : 'not_ready';
};

const totalsByEvent = ( part ) => {
	if ( ! part || part.error ) {
		return null;
	}
	const byEvent = {};
	for ( const event of part.events || [] ) {
		byEvent[ event.event_id ] = event.totals || [];
	}
	return byEvent;
};

/**
 * Ask Shop, which owns Stripe Connect and ticket orders, whether a seller can
 * take payouts and what each show took. One request answers both; either part
 * can fail without the other.
 *
 * @param {Object} seller `{ type, id }` seller.
 * @return {Promise<Object>} `{ payouts, totals }`: `payouts` is `ready`, `not_ready` or
 *                           `unknown`; `totals` is totals arrays keyed by event ID, or
 *                           null when unavailable.
 */
export const getSellerTicketFinances = async ( seller ) => {
	let result;
	try {
		result = await apiFetch( {
			path: `/extrachill/v1/shop/tickets/finances?${ new URLSearchParams(
				{
					seller_type: seller.type,
					seller_id: String( seller.id ),
				}
			) }`,
		} );
	} catch {
		result = null;
	}
	return {
		payouts: payoutState( result?.payout_status ),
		totals: totalsByEvent( result?.sales_totals ),
	};
};

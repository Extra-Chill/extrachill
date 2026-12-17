/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Ask Shop, which owns Stripe Connect, whether a seller can take payouts.
 *
 * @param {Object} seller `{ type, id }` seller.
 * @return {Promise<string>} `ready`, `not_ready`, or `unknown`.
 */
export const getSellerPayoutStatus = async ( seller ) => {
	try {
		const result = await apiFetch( {
			path: `/extrachill/v1/shop/stripe-connect/status?${ new URLSearchParams(
				{
					seller_type: seller.type,
					seller_id: String( seller.id ),
				}
			) }`,
		} );
		return result?.can_receive_payments ? 'ready' : 'not_ready';
	} catch {
		return 'unknown';
	}
};

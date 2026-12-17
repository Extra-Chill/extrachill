/* global describe, expect, it, jest */
/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getSellerPayoutStatus } from './payouts';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'getSellerPayoutStatus', () => {
	it.each( [
		[ { can_receive_payments: true }, 'ready' ],
		[ { can_receive_payments: false }, 'not_ready' ],
	] )( 'maps %j to %s', async ( response, expected ) => {
		apiFetch.mockResolvedValueOnce( response );
		await expect(
			getSellerPayoutStatus( { type: 'venue', id: 1524 } )
		).resolves.toBe( expected );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/extrachill/v1/shop/stripe-connect/status?seller_type=venue&seller_id=1524',
		} );
	} );

	it( 'reports unknown when Shop cannot answer', async () => {
		apiFetch.mockRejectedValueOnce( new Error( 'offline' ) );
		await expect(
			getSellerPayoutStatus( { type: 'venue', id: 1 } )
		).resolves.toBe( 'unknown' );
	} );
} );

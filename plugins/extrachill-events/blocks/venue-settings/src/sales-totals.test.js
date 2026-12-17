/* global describe, expect, it, jest */
/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getSellerSalesTotals } from './sales-totals';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'getSellerSalesTotals', () => {
	it( 'keys Shop totals by show', async () => {
		const totals = [ { currency: 'usd', gross_minor: 4720 } ];
		apiFetch.mockResolvedValueOnce( {
			events: [ { event_id: 9, totals } ],
		} );
		await expect(
			getSellerSalesTotals( { type: 'venue', id: 1524 } )
		).resolves.toEqual( { 9: totals } );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/extrachill/v1/shop/tickets/sales-totals?seller_type=venue&seller_id=1524',
		} );
	} );

	it( 'reports null when Shop cannot answer', async () => {
		apiFetch.mockRejectedValueOnce( new Error( 'offline' ) );
		await expect(
			getSellerSalesTotals( { type: 'venue', id: 1 } )
		).resolves.toBeNull();
	} );
} );

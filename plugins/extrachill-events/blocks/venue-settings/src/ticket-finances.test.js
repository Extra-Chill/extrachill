/* global beforeEach, describe, expect, it, jest */
/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getSellerTicketFinances } from './ticket-finances';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const seller = { type: 'venue', id: 1524 };
const totals = [ { currency: 'usd', gross_minor: 4720 } ];
const salesTotals = { events: [ { event_id: 9, totals } ] };
const failed = { error: { code: 'failed', message: 'Not available.' } };

describe( 'getSellerTicketFinances', () => {
	beforeEach( () => apiFetch.mockReset() );

	it.each( [
		[ true, 'ready' ],
		[ false, 'not_ready' ],
	] )(
		'maps both parts of one response (can_receive_payments %s)',
		async ( canReceive, payouts ) => {
			apiFetch.mockResolvedValueOnce( {
				payout_status: { can_receive_payments: canReceive },
				sales_totals: salesTotals,
			} );
			await expect( getSellerTicketFinances( seller ) ).resolves.toEqual(
				{ payouts, totals: { 9: totals } }
			);
			expect( apiFetch.mock.calls ).toEqual( [
				[
					{
						path: '/extrachill/v1/shop/tickets/finances?seller_type=venue&seller_id=1524',
					},
				],
			] );
		}
	);

	it( 'keeps totals when only payout status failed', async () => {
		apiFetch.mockResolvedValueOnce( {
			payout_status: failed,
			sales_totals: salesTotals,
		} );
		await expect( getSellerTicketFinances( seller ) ).resolves.toEqual( {
			payouts: 'unknown',
			totals: { 9: totals },
		} );
	} );

	it( 'keeps payout status when only totals failed', async () => {
		apiFetch.mockResolvedValueOnce( {
			payout_status: { can_receive_payments: true },
			sales_totals: failed,
		} );
		await expect( getSellerTicketFinances( seller ) ).resolves.toEqual( {
			payouts: 'ready',
			totals: null,
		} );
	} );

	it( 'reports both unavailable when the request fails', async () => {
		apiFetch.mockRejectedValueOnce( new Error( 'offline' ) );
		await expect( getSellerTicketFinances( seller ) ).resolves.toEqual( {
			payouts: 'unknown',
			totals: null,
		} );
	} );
} );

/* global afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, jest */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { createRoot } from '@wordpress/element';

/**
 * External dependencies
 */
import { act } from 'react';

/**
 * Internal dependencies
 */
import {
	TicketsTab,
	cancelMessage,
	formatMoney,
	salesSummary,
	totalsSummary,
} from './tickets-tab';
import { getSellerPayoutStatus } from './payouts';
import { getSellerSalesTotals } from './sales-totals';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( './payouts', () => ( { getSellerPayoutStatus: jest.fn() } ) );
jest.mock( './sales-totals', () => ( { getSellerSalesTotals: jest.fn() } ) );

jest.mock(
	'@extrachill/components',
	() => {
		const React = require( 'react' );
		const Wrapper = ( { children, compact, depth, tone, ...props } ) => {
			void compact;
			void depth;
			void tone;
			return React.createElement( 'div', props, children );
		};
		return {
			Badge: ( { children } ) =>
				React.createElement( 'span', null, children ),
			InlineStatus: Wrapper,
			Panel: Wrapper,
			PanelHeader: ( { title } ) =>
				React.createElement( 'header', null, title ),
			DataTable: ( { columns, data, emptyMessage, rowKey } ) =>
				data.length === 0
					? React.createElement( 'p', null, emptyMessage )
					: React.createElement(
							'table',
							null,
							React.createElement(
								'tbody',
								null,
								data.map( ( row ) =>
									React.createElement(
										'tr',
										{ key: row[ rowKey ] },
										columns.map( ( column ) =>
											React.createElement(
												'td',
												{ key: column.key },
												column.render
													? column.render(
															row[ column.key ],
															row
														)
													: row[ column.key ]
											)
										)
									)
								)
							)
						),
		};
	},
	{ virtual: true }
);

const show = ( orders ) => ( {
	event_id: 9,
	title: 'Late Show',
	url: 'https://events.test/late-show/',
	manage_url: 'https://events.test/late-show/#ec-guest-list-management',
	start: '2026-11-20 21:00:00',
	timing: 'upcoming',
	tickets_enabled: true,
	price_minor: 1500,
	currency: 'usd',
	quantity: 100,
	sold: 3,
	checked_in: 1,
	refunded: 0,
	orders,
} );

const paid = {
	order_reference: 'cs_paid',
	name: 'Ada',
	quantity: 2,
	checked_in: 0,
	bought_at: '2026-11-08 12:00:00',
	status: 'paid',
	refundable: true,
};
const admitted = {
	order_reference: 'cs_in',
	name: 'Bo',
	quantity: 1,
	checked_in: 1,
	bought_at: '2026-11-08 13:00:00',
	status: 'checked_in',
	refundable: false,
};

const flush = () => act( async () => {} );

describe( 'TicketsTab', () => {
	let container;
	let root;
	beforeAll( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
	} );
	afterAll( () => {
		delete global.IS_REACT_ACT_ENVIRONMENT;
	} );
	beforeEach( () => {
		apiFetch.mockReset();
		getSellerPayoutStatus.mockReset().mockResolvedValue( 'ready' );
		getSellerSalesTotals.mockReset().mockResolvedValue( {} );
		container = document.createElement( 'div' );
		container.innerHTML = `
			<div class="ec-venue-settings__root" data-context-id="ticket-config"></div>
			<script id="ticket-config" type="application/json">${ JSON.stringify( {
				abilityMethods: {
					'extrachill/list-seller-ticket-sales': 'GET',
					'extrachill/cancel-show-ticket-sales': 'DELETE',
				},
			} ) }</script>`;
		document.body.appendChild( container );
		root = createRoot( container.firstElementChild );
	} );
	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	const mount = async ( seller = { type: 'venue', id: 1524 }, docsUrls ) => {
		await act( async () =>
			root.render(
				<TicketsTab seller={ seller } docsUrls={ docsUrls } />
			)
		);
		await flush();
	};

	const mountWithPayouts = async ( payoutStatus ) => {
		getSellerPayoutStatus.mockResolvedValue( payoutStatus );
		apiFetch.mockResolvedValue( {
			events: [],
			shop_manager_url:
				'https://shop.extrachill.com/manage/?seller=venue:1524',
		} );
		await mount();
		await flush();
	};

	it.each( [
		[ 'ready', 'Payouts are ready.' ],
		[ 'unknown', 'Could not confirm payout status.' ],
	] )(
		'shows %s payout status without a setup link',
		async ( payoutStatus, message ) => {
			await mountWithPayouts( payoutStatus );
			expect( container.textContent ).toContain( message );
			expect( container.querySelector( 'a.button-1' ) ).toBeNull();
		}
	);

	it( 'links unready payouts to Shop Manager payments, returning to Tickets', async () => {
		await mountWithPayouts( 'not_ready' );
		expect( container.textContent ).toContain(
			'Payouts aren’t set up yet.'
		);
		const link = container.querySelector( 'a.button-1' );
		expect( link.textContent ).toBe( 'Set up payouts' );
		const url = new URL( link.href );
		expect( url.searchParams.get( 'seller' ) ).toBe( 'venue:1524' );
		expect( url.searchParams.get( 'tab' ) ).toBe( 'payments' );
		expect( new URL( url.searchParams.get( 'return_to' ) ).hash ).toBe(
			'#tab-tickets'
		);
	} );

	it( 'renders the sales list while payout status is still loading', async () => {
		getSellerPayoutStatus.mockReturnValue( new Promise( () => {} ) );
		apiFetch.mockResolvedValue( {
			events: [ show( [] ) ],
			shop_manager_url: '',
		} );
		await mount();
		expect( container.querySelector( 'h3' ) ).not.toBeNull();
		expect( container.textContent ).not.toContain( 'Payouts' );
	} );

	it( 'renders tracked ticket and fee guides before any tickets are sold', async () => {
		const docsUrls = {
			selling_tickets: 'https://docs.test/shop/selling-event-tickets',
			fees_and_payouts: 'https://docs.test/shop/fees-payouts-and-taxes',
		};
		apiFetch.mockResolvedValue( { events: [] } );
		await mount( undefined, docsUrls );

		const tickets = container.querySelector(
			'a[data-ec-track="docs-help-selling-event-tickets"]'
		);
		expect( tickets?.href ).toBe( docsUrls.selling_tickets );
		expect( tickets?.textContent ).toBe( 'How does this work?' );
		const fees = container.querySelector(
			'a[data-ec-track="docs-help-fees-payouts-and-taxes"]'
		);
		expect( fees?.href ).toBe( docsUrls.fees_and_payouts );
		expect( fees?.parentElement.textContent ).toContain(
			'Extra Chill fees'
		);
	} );

	it( 'summarizes a show', () => {
		expect( formatMoney( 1500 ) ).toBe( '$15.00' );
		expect( salesSummary( show( [] ) ) ).toBe(
			'3 of 100 sold · 1 checked in · $15.00 each'
		);
	} );

	const totals = {
		currency: 'usd',
		orders: 2,
		gross_minor: 4160,
		fees_minor: 360,
		refunds_minor: 2200,
		net_minor: 1600,
		card_fees_paid_by_seller: false,
	};

	it( 'words totals plainly, noting Stripe card fees the seller pays', () => {
		expect( totalsSummary( totals ) ).toBe(
			'Buyers paid: $41.60 · Extra Chill fees: $3.60 · Refunded: $22.00 · You keep: $16.00'
		);
		expect(
			totalsSummary( {
				...totals,
				refunds_minor: 0,
				net_minor: 3800,
				card_fees_paid_by_seller: true,
			} )
		).toBe(
			'Buyers paid: $41.60 · Extra Chill fees: $3.60 · You keep: $38.00 before Stripe’s card processing fees'
		);
	} );

	it( 'formats zero-decimal currencies in whole units', () => {
		expect( formatMoney( 2000, 'jpy', 0 ) ).toBe( '¥2,000' );
		expect( formatMoney( 1500, 'usd', 2 ) ).toBe( '$15.00' );
		expect(
			salesSummary( {
				...show( [] ),
				price_minor: 2000,
				currency: 'jpy',
				currency_exponent: 0,
			} )
		).toBe( '3 of 100 sold · 1 checked in · ¥2,000 each' );
		expect(
			totalsSummary( {
				currency: 'jpy',
				currency_exponent: 0,
				orders: 1,
				gross_minor: 2297,
				fees_minor: 297,
				refunds_minor: 0,
				net_minor: 2000,
				card_fees_paid_by_seller: false,
			} )
		).toBe(
			'Buyers paid: ¥2,297 · Extra Chill fees: ¥297 · You keep: ¥2,000'
		);
	} );

	it( 'shows Shop’s totals for each show once they load', async () => {
		getSellerSalesTotals.mockResolvedValue( { 9: [ totals ] } );
		apiFetch.mockResolvedValue( { events: [ show( [ paid ] ) ] } );
		await mount();
		expect( getSellerSalesTotals ).toHaveBeenCalledWith( {
			type: 'venue',
			id: 1524,
		} );
		expect(
			container.querySelector( '[data-sales-totals]' ).textContent
		).toBe( totalsSummary( totals ) );
	} );

	it( 'keeps the sales list visible while totals load or when Shop fails', async () => {
		let answer;
		getSellerSalesTotals.mockReturnValue(
			new Promise( ( resolve ) => {
				answer = resolve;
			} )
		);
		apiFetch.mockResolvedValue( { events: [ show( [ paid ] ) ] } );
		await mount();
		expect( container.textContent ).toContain( '3 of 100 sold' );
		expect(
			container.querySelector( '[data-sales-totals]' ).dataset.salesTotals
		).toBe( 'loading' );
		await act( async () => answer( null ) );
		expect( container.textContent ).toContain(
			'Couldn’t load sales totals.'
		);
		expect( container.textContent ).toContain( 'Ada' );
		expect( container.textContent ).not.toContain( 'You keep' );
	} );

	it( 'lists shows for the seller and offers refund only before check-in', async () => {
		apiFetch.mockResolvedValue( {
			events: [ show( [ paid, admitted ] ) ],
		} );
		await mount();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp-abilities/v1/abilities/extrachill/list-seller-ticket-sales/run?input%5Btype%5D=venue&input%5Bid%5D=1524',
			method: 'GET',
		} );
		expect( container.textContent ).toContain( 'Late Show' );
		const buttons = [ ...container.querySelectorAll( 'button' ) ];
		expect( buttons.map( ( button ) => button.textContent ) ).toEqual( [
			'Refund',
			'Show cancelled? Refund everyone',
		] );
		expect( container.textContent ).toContain( 'Checked in' );
	} );

	it( 'lists an artist’s own shows with a door list link', async () => {
		apiFetch.mockResolvedValue( {
			events: [
				{
					...show( [ paid ] ),
					door_url: 'https://events.test/late-show/guest-list/',
				},
			],
		} );
		await mount( { type: 'artist', id: 21 } );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp-abilities/v1/abilities/extrachill/list-seller-ticket-sales/run?input%5Btype%5D=artist&input%5Bid%5D=21',
			method: 'GET',
		} );
		expect( getSellerSalesTotals ).toHaveBeenCalledWith( {
			type: 'artist',
			id: 21,
		} );
		expect( container.textContent ).toContain( 'Ada' );
		const door = [ ...container.querySelectorAll( 'a' ) ].find(
			( link ) => link.textContent === 'Door list'
		);
		expect( door.getAttribute( 'href' ) ).toBe(
			'https://events.test/late-show/guest-list/'
		);
	} );

	it( 'tells an artist with no ticketed shows where to set them up', async () => {
		apiFetch.mockResolvedValue( { events: [] } );
		await mount( { type: 'artist', id: 21 } );
		expect( container.textContent ).toContain( 'choose Set up tickets' );
	} );

	it( 'refunds through the Events route after confirmation, then reloads', async () => {
		apiFetch
			.mockResolvedValue( { events: [ show( [ paid ] ) ] } )
			.mockResolvedValueOnce( { events: [ show( [ paid ] ) ] } )
			.mockResolvedValueOnce( { refunded: true } );
		window.confirm = jest.fn( () => true );
		await mount();

		await act( async () => container.querySelector( 'button' ).click() );
		await flush();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/extrachill/v1/events/tickets/orders/cs_paid/refund',
			method: 'POST',
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 3 );
		expect( container.textContent ).toContain( 'Refunded Ada.' );
	} );

	it( 'does nothing when the refund is not confirmed', async () => {
		apiFetch.mockResolvedValue( { events: [ show( [ paid ] ) ] } );
		window.confirm = jest.fn( () => false );
		await mount();

		await act( async () => container.querySelector( 'button' ).click() );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'explains a refund refused after check-in', async () => {
		apiFetch
			.mockResolvedValueOnce( { events: [ show( [ paid ] ) ] } )
			.mockRejectedValueOnce( { code: 'ticket_already_redeemed' } );
		window.confirm = jest.fn( () => true );
		await mount();

		await act( async () => container.querySelector( 'button' ).click() );
		await flush();
		expect( container.textContent ).toContain(
			'can no longer be refunded'
		);
	} );

	it( 'shows the authority error for people without finance access', async () => {
		apiFetch.mockRejectedValue( {
			message:
				"Only people who manage this seller's money can see ticket sales.",
		} );
		await mount();
		expect( container.textContent ).toContain( 'Only people who manage' );
	} );

	it( 'cancels a show after confirmation and reports the result', async () => {
		apiFetch
			.mockResolvedValueOnce( { events: [ show( [ paid, admitted ] ) ] } )
			.mockResolvedValueOnce( { refunded: 1, checked_in: 1, failed: 0 } )
			.mockResolvedValueOnce( { events: [ show( [ admitted ] ) ] } );
		window.confirm = jest.fn( () => true );
		await mount();

		const cancel = [ ...container.querySelectorAll( 'button' ) ].find(
			( button ) => button.textContent.includes( 'Refund everyone' )
		);
		await act( async () => cancel.click() );
		await flush();

		expect( window.confirm.mock.calls[ 0 ][ 0 ] ).toContain( 'Late Show' );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp-abilities/v1/abilities/extrachill/cancel-show-ticket-sales/run?input%5Bevent_id%5D=9',
			method: 'DELETE',
		} );
		expect( container.textContent ).toContain(
			'Ticket sales are off. Refunded 1 order. 1 order was not refunded because someone checked in.'
		);
	} );

	it( 'keeps a retry control when passes are already revoked but payment refunds failed', async () => {
		const closed = { ...show( [] ), tickets_enabled: false };
		apiFetch
			.mockResolvedValueOnce( { events: [ show( [ paid ] ) ] } )
			.mockResolvedValueOnce( { refunded: 0, checked_in: 0, failed: 1 } )
			.mockResolvedValueOnce( {
				events: [ { ...closed, refunds_incomplete: true } ],
			} )
			.mockResolvedValueOnce( { refunded: 1, checked_in: 0, failed: 0 } )
			.mockResolvedValueOnce( { events: [ closed ] } );
		window.confirm = jest.fn( () => true );
		await mount();

		const button = ( text ) =>
			[ ...container.querySelectorAll( 'button' ) ].find( ( item ) =>
				item.textContent.includes( text )
			);
		await act( async () => button( 'Refund everyone' ).click() );
		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain( "No orders were refunded. 1 refund didn't go through." );
		await act( async () => button( 'Retry remaining refunds' ).click() );
		expect( container.textContent ).toContain( 'Refunded 1 order.' );
		expect( button( 'Retry remaining refunds' ) ).toBeUndefined();
	} );

	it( 'keeps retry visible when Shop cannot confirm refunds and reload fails', async () => {
		const message =
			'Ticket sales are off, but we could not confirm the refunds. Use Retry remaining refunds to try again safely.';
		apiFetch
			.mockResolvedValueOnce( { events: [ show( [] ) ] } )
			.mockRejectedValueOnce( {
				code: 'ticket_refunds_unconfirmed',
				message,
			} )
			.mockRejectedValueOnce( { message: 'Reload failed.' } );
		window.confirm = jest.fn( () => true );
		await mount();

		await act( async () =>
			[ ...container.querySelectorAll( 'button' ) ]
				.find( ( item ) =>
					item.textContent.includes( 'Refund everyone' )
				)
				.click()
		);
		expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
			message
		);
		expect( container.textContent ).toContain( 'Retry remaining refunds' );
	} );

	it( 'hides the cancel button once sales are off and nothing is refundable', async () => {
		apiFetch.mockResolvedValue( {
			events: [ { ...show( [ admitted ] ), tickets_enabled: false } ],
		} );
		await mount();
		expect( container.querySelectorAll( 'button' ) ).toHaveLength( 0 );
	} );

	it( 'words cancel results plainly, including retries', () => {
		expect(
			cancelMessage( { refunded: 0, checked_in: 0, failed: 0 } )
		).toEqual( {
			tone: 'success',
			message: 'Ticket sales are off. Nothing left to refund.',
		} );
		expect(
			cancelMessage( { refunded: 2, checked_in: 0, failed: 1 } )
		).toEqual( {
			tone: 'error',
			message:
				"Ticket sales are off. Refunded 2 orders. 1 refund didn't go through. Use Retry remaining refunds to try again.",
		} );
	} );
} );

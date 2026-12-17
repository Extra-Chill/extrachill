/**
 * Calendar listing ticket offers (#2605).
 */
/* global expect, jest, test */

/**
 * External dependencies
 */
const { readFileSync } = require( 'node:fs' );
const { join } = require( 'node:path' );
const source = readFileSync(
	join( __dirname, 'calendar-ticket-offers.js' ),
	'utf8'
);
const settle = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
const card = ( slug ) => `<article class="data-machine-event-item">
	<h4 class="data-machine-event-title"><a href="/event/${ slug }/">Show</a></h4>
	<a class="data-machine-more-info-button" href="/event/${ slug }/">More Info</a>
</article>`;

test( 'adds only the matching current ticket offer to initial and replacement calendar cards', async () => {
	document.body.innerHTML = `<div class="data-machine-events-wrapper">${ card( 'open' ) }${ card( 'external' ) }${ card( 'sold' ) }</div>`;
	const offer = ( slug, state, label ) => ( {
		url: `${ window.location.origin }/event/${ slug }/`,
		state,
		label,
	} );
	const fetch = jest
		.fn()
		.mockResolvedValueOnce( {
			ok: true,
			json: async () => ( {
				offers: [
					offer( 'sold', 'sold_out', 'Sold out' ),
					offer( 'open', 'open', 'Buy tickets — USD 20.00' ),
				],
			} ),
		} )
		.mockResolvedValueOnce( {
			ok: true,
			json: async () => ( {
				offers: [ offer( 'open', 'cancelled', 'Cancelled' ) ],
			} ),
		} );
	const config = {
		method: 'GET',
		url: `${ window.location.origin }/wp-json/calendar-ticket-offers`,
		batchSize: 30,
	};
	new Function( 'fetch', 'ecCalendarTicketOffers', source )( fetch, config );
	const wrapper = document.querySelector( '.data-machine-events-wrapper' );
	expect( wrapper.getAttribute( 'aria-busy' ) ).toBe( 'true' );
	await settle();
	expect( wrapper.hasAttribute( 'aria-busy' ) ).toBe( false );

	const [ endpoint, options ] = fetch.mock.calls[ 0 ];
	expect( endpoint.searchParams.getAll( 'input[events][]' ) ).toEqual( [
		'open',
		'external',
		'sold',
	] );
	expect( options ).toEqual( { method: 'GET', cache: 'no-store' } );
	const [ open, external, sold ] = document.querySelectorAll( 'article' );
	const buy = open.querySelector( '.button-1' );
	expect( buy.textContent ).toBe( 'Buy tickets — USD 20.00' );
	expect( buy.getAttribute( 'href' ) ).toBe(
		`${ window.location.origin }/event/open/#buy-tickets`
	);
	expect( external.querySelectorAll( 'a' ) ).toHaveLength( 2 );
	expect( sold.querySelector( '.notice-info' ).textContent ).toBe(
		'Sold out'
	);
	expect( sold.querySelectorAll( 'a' ) ).toHaveLength( 2 );
	expect( fetch ).toHaveBeenCalledTimes( 1 );

	wrapper.innerHTML = card( 'open' );
	await settle();
	expect( fetch ).toHaveBeenCalledTimes( 2 );
	expect( wrapper.querySelector( '.notice-info' ).textContent ).toBe(
		'Cancelled'
	);
	expect( wrapper.querySelectorAll( 'a' ) ).toHaveLength( 2 );
} );

/* global afterEach, beforeEach, describe, expect, it, jest */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { runAbility } from './api';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

describe( 'venue settings ability transport', () => {
	beforeEach( () => {
		apiFetch.mockReset().mockResolvedValue( {} );
		document.body.innerHTML = `
			<div class="ec-venue-settings__root" data-context-id="venue-config"></div>
			<script id="venue-config" type="application/json">${ JSON.stringify( {
				abilityMethods: {
					'extrachill/get-venue-calendar-feed': 'GET',
					'extrachill/venue-graphics-build': 'GET',
					'extrachill/cancel-show-ticket-sales': 'DELETE',
					'extrachill/remove-venue-calendar-feed': 'DELETE',
					'extrachill/send-booking-message': 'DELETE',
					'extrachill/update-venue-booking-config': 'POST',
				},
			} ) }</script>`;
	} );
	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it.each( [
		[ 'get-venue-calendar-feed', 'GET' ],
		[ 'venue-graphics-build', 'GET' ],
		[ 'remove-venue-calendar-feed', 'DELETE' ],
		[ 'send-booking-message', 'DELETE' ],
	] )( 'uses the injected method for %s', async ( slug, method ) => {
		await runAbility( `extrachill/${ slug }`, { venue_term_id: 44 } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: `/wp-abilities/v1/abilities/extrachill/${ slug }/run?input%5Bvenue_term_id%5D=44`,
			method,
		} );
	} );

	it( 'sends show cancellation as DELETE with event input in the query', async () => {
		await runAbility( 'extrachill/cancel-show-ticket-sales', { event_id: 9 } );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp-abilities/v1/abilities/extrachill/cancel-show-ticket-sales/run?input%5Bevent_id%5D=9',
			method: 'DELETE',
		} );
	} );

	it( 'uses POST with JSON object input for updates', async () => {
		const input = { venue_term_id: 44, config: {} };
		await runAbility( 'extrachill/update-venue-booking-config', input );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp-abilities/v1/abilities/extrachill/update-venue-booking-config/run',
			method: 'POST',
			data: { input },
		} );
	} );

	it( 'preserves the POST fallback for unmapped abilities', async () => {
		await runAbility( 'extrachill/unmapped' );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp-abilities/v1/abilities/extrachill/unmapped/run',
			method: 'POST',
			data: { input: {} },
		} );
	} );
} );

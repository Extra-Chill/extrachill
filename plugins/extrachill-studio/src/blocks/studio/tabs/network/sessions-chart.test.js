/* global describe, it, expect, jest, beforeEach, afterEach */

/**
 * External dependencies
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { SessionsChart } from './sessions-chart';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock(
	'@extrachill/api-client',
	() => ( { ExtraChillClient: jest.fn() } ),
	{
		virtual: true,
	}
);
jest.mock(
	'@extrachill/api-client/wordpress',
	() => ( { WpApiFetchTransport: jest.fn() } ),
	{ virtual: true }
);
jest.mock(
	'@extrachill/components',
	() => ( {
		Panel: ( { children } ) => <section>{ children }</section>,
		PanelHeader: ( { title } ) => <h2>{ title }</h2>,
		InlineStatus: ( { children, tone } ) => (
			<p data-tone={ tone }>{ children }</p>
		),
	} ),
	{ virtual: true }
);
jest.mock( './chart-canvas', () => ( {
	ChartCanvas: ( { configuration: { data } } ) => (
		<ul>
			{ data.labels.map( ( label, i ) => (
				<li
					key={ label }
				>{ `${ label }: ${ data.datasets[ 0 ].data[ i ] }` }</li>
			) ) }
		</ul>
	),
} ) );

global.IS_REACT_ACT_ENVIRONMENT = true;

const dateRange = { startDate: '2024-02-29', endDate: '2024-03-03' };
const sessionsPath =
	'/extrachill/v1/analytics/sessions?start_date=2024-02-29&end_date=2024-03-03';

describe( 'Sessions chart', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	it( 'requests the new route and renders the daily rows in order', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: true,
			results: [
				{ date: '20240301', sessions: 23 },
				{ date: '20240229', sessions: 42 },
			],
		} );
		await act( async () =>
			root.render(
				<SessionsChart
					dateRange={ dateRange }
					host="community.extrachill.com"
				/>
			)
		);

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: `${ sessionsPath }&hostname=community.extrachill.com`,
			method: 'GET',
		} );
		expect(
			Array.from(
				container.querySelectorAll( 'li' ),
				( row ) => row.textContent
			)
		).toEqual( [ '02/29: 42', '03/01: 23' ] );
	} );

	it.each( [
		[ 404, 'rest_no_route', 'Route not found.' ],
		[ 403, 'rest_forbidden', 'Access denied.' ],
	] )(
		'shows the normal error for HTTP %i',
		async ( status, code, message ) => {
			apiFetch.mockRejectedValueOnce( {
				code,
				message,
				data: { status },
			} );
			await act( async () =>
				root.render( <SessionsChart dateRange={ dateRange } /> )
			);

			expect( apiFetch ).toHaveBeenCalledWith( {
				path: sessionsPath,
				method: 'GET',
			} );
			expect(
				container.querySelector( '[data-tone="error"]' ).textContent
			).toBe( message );
			expect(
				container.querySelector( '[data-tone="warning"]' )
			).toBeNull();
		}
	);

	it( 'keeps structured failures in the not-instrumented state', async () => {
		apiFetch.mockResolvedValueOnce( {
			success: false,
			results: [],
			error: 'GA is not configured.',
		} );
		await act( async () =>
			root.render( <SessionsChart dateRange={ dateRange } /> )
		);

		expect(
			container.querySelector( '[data-tone="warning"]' ).textContent
		).toContain( 'Not instrumented' );
		expect( container.querySelector( '[data-tone="error"]' ) ).toBeNull();
	} );
} );

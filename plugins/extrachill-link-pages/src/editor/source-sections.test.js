/* global afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, jest, MouseEvent */
/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * External dependencies
 */
import { act } from 'react';

/**
 * Internal dependencies
 */
import SourceSections, { switchStatus } from './source-sections';

const SOURCES = [
	{
		id: 'shows',
		label: 'Upcoming Shows',
		icon: 'fas fa-ticket',
		description: 'Your upcoming shows from the Extra Chill calendar.',
		feed_schema: {},
	},
	{
		id: 'products',
		label: 'Shop products',
		icon: 'fas fa-bag-shopping',
		description: 'Your merch from the Extra Chill shop.',
		feed_schema: {},
	},
];

let container;
let root;
let apiFetch;
let listed;

const flush = async () => {
	await act( async () => {
		await Promise.resolve();
	} );
};

const render = async ( props = {} ) => {
	await act( async () => {
		root.render(
			<SourceSections
				pageId={ 40 }
				sources={ SOURCES }
				onSaved={ () => Promise.resolve() }
				{ ...props }
			/>
		);
	} );
	await flush();
};

const switchFor = ( id ) =>
	container.querySelector(
		`.ec-lpe-source-switch[data-source="${ id }"] input[role="switch"]`
	);
const statusFor = ( id ) =>
	container
		.querySelector(
			`.ec-lpe-source-switch[data-source="${ id }"] .ec-lpe-source-switch__status`
		)
		.textContent.trim();

const click = async ( element ) => {
	await act( async () => {
		element.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
	} );
	await flush();
};

beforeAll( () => {
	global.IS_REACT_ACT_ENVIRONMENT = true;
} );

afterAll( () => {
	delete global.IS_REACT_ACT_ENVIRONMENT;
} );

beforeEach( () => {
	listed = [
		{ id: 'shows', enabled: false },
		{ id: 'products', enabled: false },
	];
	apiFetch = jest.fn( ( request ) => {
		if ( 'GET' === request.method ) {
			return Promise.resolve( { sources: listed } );
		}
		const { source, enabled } = request.data.input;
		listed = listed.map( ( state ) =>
			state.id === source ? { id: state.id, enabled } : state
		);
		// Only the source just turned on is counted.
		return Promise.resolve( {
			sources: listed.map( ( state ) =>
				state.id === source && enabled ? { ...state, count: 1 } : state
			),
		} );
	} );
	window.wp = { apiFetch };
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
	delete window.wp;
} );

describe( 'switchStatus', () => {
	it( 'uses plain language for each state', () => {
		expect( switchStatus( { enabled: true, count: 3 } ) ).toBe(
			'On your page: 3 showing.'
		);
		expect( switchStatus( { enabled: true, count: 10 } ) ).toBe(
			'On your page: 10+ showing.'
		);
		expect( switchStatus( { enabled: true, count: 0 } ) ).toBe(
			'On. It appears on your page as soon as there is something to show.'
		);
		expect( switchStatus( { enabled: true } ) ).toBe(
			'On. It appears on your page as soon as there is something to show.'
		);
		expect( switchStatus( { enabled: false } ) ).toBe(
			'Off. Turn it on and it fills in by itself.'
		);
	} );
} );

describe( 'SourceSections', () => {
	it( 'lists the registered sources the server returned, with nothing to type', async () => {
		await render();
		expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toEqual( {
			path: '/wp-abilities/v1/abilities/extrachill/list-link-page-source-sections/run?input%5Blink_page_id%5D=40',
			method: 'GET',
		} );
		expect(
			Array.from(
				container.querySelectorAll( '.ec-lpe-source-switch strong' )
			).map( ( node ) => node.textContent )
		).toEqual( [ 'Upcoming Shows', 'Shop products' ] );
		expect(
			container.querySelectorAll( 'input[type="text"]' )
		).toHaveLength( 0 );
		expect( switchFor( 'shows' ).checked ).toBe( false );
		expect( statusFor( 'shows' ) ).toBe(
			'Off. Turn it on and it fills in by itself.'
		);
	} );

	it( 'leaves out sources the server does not list', async () => {
		listed = [ { id: 'shows', enabled: true } ];
		await render();
		expect( switchFor( 'products' ) ).toBeNull();
		expect( switchFor( 'shows' ).checked ).toBe( true );
	} );

	it( 'turns Upcoming Shows on and off and refreshes the preview', async () => {
		const onSaved = jest.fn( () => Promise.resolve() );
		await render( { onSaved } );
		await click(
			container.querySelector(
				'.ec-lpe-source-switch[data-source="shows"] label'
			)
		);
		expect( apiFetch.mock.calls[ 1 ][ 0 ] ).toEqual( {
			path: '/wp-abilities/v1/abilities/extrachill/set-link-page-source-section/run',
			method: 'POST',
			data: {
				input: { link_page_id: 40, source: 'shows', enabled: true },
			},
		} );
		expect( switchFor( 'shows' ).checked ).toBe( true );
		expect( statusFor( 'shows' ) ).toBe( 'On your page: 1 showing.' );
		expect( onSaved ).toHaveBeenCalledTimes( 1 );

		await click( switchFor( 'shows' ) );
		expect( apiFetch.mock.calls[ 2 ][ 0 ].data.input.enabled ).toBe(
			false
		);
		expect( switchFor( 'shows' ).checked ).toBe( false );
	} );

	it( 'shows the server error and keeps the switch where it was', async () => {
		await render();
		apiFetch.mockImplementationOnce( () =>
			Promise.reject( {
				message: 'You are not allowed to manage this Link Page.',
			} )
		);
		await click( switchFor( 'shows' ) );
		expect( container.querySelector( '.notice-error' ).textContent ).toBe(
			'You are not allowed to manage this Link Page.'
		);
		expect( switchFor( 'shows' ).checked ).toBe( false );
		expect( switchFor( 'shows' ).disabled ).toBe( false );
	} );

	it( 'reports a load failure in plain language', async () => {
		apiFetch.mockImplementationOnce( () => Promise.reject( {} ) );
		await render();
		expect( container.querySelector( '.notice-error' ).textContent ).toBe(
			'Could not load these sections.'
		);
	} );
} );

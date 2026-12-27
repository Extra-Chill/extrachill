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
import MyArticlesPane from './index';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@extrachill/components', () => ( {
	DataTable: ( { columns, data, emptyMessage } ) => data.length ? (
		<ul>{ data.map( ( row ) => <li key={ row.id }>
			{ columns.map( ( col ) => <span key={ col.key }>{ col.render ? col.render( row[ col.key ], row ) : row[ col.key ] }</span> ) }
		</li> ) }</ul>
	) : <p>{ emptyMessage }</p>,
} ), { virtual: true } );

global.IS_REACT_ACT_ENVIRONMENT = true;

describe( 'My Articles pane', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	it( 'keeps existing rows while loading and retries the same page after a failure', async () => {
		apiFetch.mockResolvedValueOnce( {
			articles: [ { id: 1, title: 'Tour diary', status_label: 'In review' } ],
			has_more: true,
		} ).mockRejectedValueOnce( new Error( 'Unavailable' ) ).mockResolvedValueOnce( {
			articles: [ { id: 2, title: 'Live review', status_label: 'Published', views: 37, url: 'https://extrachill.com/live-review' } ],
			has_more: false,
		} );

		await act( async () => root.render( <MyArticlesPane /> ) );
		expect( container.textContent ).toContain( 'In review' );
		expect( container.querySelector( 'a' ) ).toBeNull();
		expect( container.querySelector( 'button' ).textContent ).toBe( 'Load more' );
		await act( async () => container.querySelector( 'button' ).click() );
		expect( container.textContent ).toContain( 'Tour diary' );
		expect( container.querySelector( '[role="alert"]' ).textContent ).toContain( 'Unable to load articles.' );
		await act( async () => container.querySelector( 'button' ).click() );
		expect( apiFetch.mock.calls.map( ( [ { path } ] ) => path ) ).toEqual( [ 1, 2, 2 ].map( ( page ) => `/extrachill/v1/studio/my-articles?page=${ page }` ) );
		expect( container.querySelector( 'a' ).href ).toBe( 'https://extrachill.com/live-review' );
		expect( container.textContent ).toContain( '37' );
		expect( container.querySelector( 'button' ) ).toBeNull();
	} );

	it( 'shows loading until the first response, then shows the empty state', async () => {
		let resolve;
		apiFetch.mockReturnValueOnce( new Promise( ( done ) => { resolve = done; } ) );
		act( () => root.render( <MyArticlesPane /> ) );
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe( 'Loading articles…' );
		await act( async () => resolve( { articles: [], has_more: false } ) );
		expect( container.textContent ).toBe( 'Nothing here yet. Write your first piece in Blog.' );
	} );
} );

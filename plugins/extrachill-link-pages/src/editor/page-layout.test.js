/* global afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, jest, KeyboardEvent, MouseEvent */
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
import PageLayout, {
	canSetUp,
	HIDDEN_TAB_TEXT,
	moveItem,
	sectionIdsForTab,
	statusText,
	suggestionLabel,
	visibleFields,
} from './page-layout';

const SOURCES = [
	{
		id: 'extra_chill_coverage',
		label: 'Extra Chill coverage',
		icon: 'fas fa-newspaper',
		description: 'Articles from Extra Chill.',
		feed_schema: {
			author_id: { type: 'integer', label: 'Author', ui: 'auto' },
			artist_term_id: { type: 'integer', label: 'Artist', ui: 'auto' },
		},
	},
	{
		id: 'rss',
		label: 'RSS / Atom',
		icon: 'fas fa-rss',
		description: 'Posts from any blog.',
		feed_schema: {
			url: {
				type: 'string',
				format: 'uri',
				label: 'Website or feed URL',
				required: true,
			},
			label: { type: 'string', label: 'Source label', maxLength: 100 },
			site_url: { type: 'string', format: 'uri', ui: 'hidden' },
		},
	},
];

const CONFIG = {
	presets: { links: 'Links', shows: 'Shows', news: 'News' },
	sources: SOURCES,
};

const layoutDoc = () => ( {
	tabs: [
		{ id: 't1', label: 'Links', slug: 'links', section_ids: [ 's1' ] },
		{ id: 't2', label: 'Writing', slug: 'writing', section_ids: [ 's2' ] },
	],
	sections: [
		{ id: 's1', section_title: 'Music', type: 'manual' },
		{
			id: 's2',
			section_title: 'Writing',
			type: 'feed',
			source_config: {
				limit: 10,
				sources: [
					{
						type: 'rss',
						url: 'https://chubes.net/feed/',
						site_url: 'https://chubes.net',
						label: 'Chubes Writing',
					},
				],
			},
			source_status: [
				{
					state: 'ok',
					fetched_at: '2026-06-01T10:00:00+00:00',
					item_count: 12,
					title: 'Chubes Writing',
					error: '',
				},
			],
		},
		{ id: 's3', section_title: 'Loose', type: 'manual' },
	],
} );

let container;
let outerForm;
let outerSubmits;
let root;
let apiFetch;

const calls = () =>
	apiFetch.mock.calls
		.map( ( [ request ] ) => request )
		.filter( ( request ) => 'POST' === request.method )
		.map( ( request ) => [
			request.path.split( '/' ).slice( -2, -1 )[ 0 ],
			request.data.input,
		] );

const flush = async () => {
	await act( async () => {
		await Promise.resolve();
	} );
};

const render = async ( props = {} ) => {
	await act( async () => {
		root.render(
			<PageLayout
				pageId={ 10 }
				config={ CONFIG }
				dirty={ false }
				onSaved={ () => Promise.resolve() }
				{ ...props }
			/>
		);
	} );
	await flush();
};

const byText = ( selector, text ) =>
	Array.from( container.querySelectorAll( selector ) ).find(
		( element ) => element.textContent.trim() === text
	);

const byLabel = ( label ) =>
	container.querySelector( `[aria-label="${ label }"]` );

const inputLabelled = ( text, scope = container ) => {
	const label = Array.from( scope.querySelectorAll( 'label' ) ).find(
		( element ) => element.textContent.trim().startsWith( text )
	);
	return label
		? container.ownerDocument.getElementById( label.htmlFor )
		: null;
};

const click = async ( element ) => {
	await act( async () => {
		element.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
	} );
	await flush();
};

const type = async ( element, value ) => {
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	await act( async () => {
		setter.call( element, value );
		element.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
};

const key = async ( element, name, options = {} ) => {
	await act( async () => {
		element.dispatchEvent(
			new KeyboardEvent( 'keydown', {
				key: name,
				bubbles: true,
				...options,
			} )
		);
	} );
	await flush();
};

const pressEnter = async ( input ) => {
	await act( async () => {
		input.dispatchEvent(
			new KeyboardEvent( 'keydown', {
				key: 'Enter',
				bubbles: true,
				cancelable: true,
			} )
		);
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
	apiFetch = jest.fn( () => Promise.resolve( layoutDoc() ) );
	window.wp = { apiFetch };
	// The real editor mounts the layout panel inside its own <form>; a nested
	// form there submits natively and reloads the page instead of saving.
	outerForm = document.createElement( 'form' );
	outerSubmits = 0;
	outerForm.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		outerSubmits++;
	} );
	container = document.createElement( 'div' );
	outerForm.appendChild( container );
	document.body.appendChild( outerForm );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	const nested = container.querySelector( 'form' );
	outerForm.remove();
	if ( nested || outerSubmits ) {
		throw new Error(
			'The layout panel must not nest a form or submit the editor form.'
		);
	}
	delete window.wp;
} );

describe( 'layout helpers', () => {
	it( 'hides auto and hidden fields and moves items', () => {
		expect( visibleFields( SOURCES[ 0 ] ) ).toEqual( [] );
		expect( visibleFields( SOURCES[ 1 ] ).map( ( [ k ] ) => k ) ).toEqual( [
			'url',
			'label',
		] );
		expect( moveItem( [ 'a', 'b', 'c' ], 0, 2 ) ).toEqual( [
			'b',
			'c',
			'a',
		] );
		expect( moveItem( [ 'a', 'b' ], 0, -1 ) ).toEqual( [ 'a', 'b' ] );
	} );

	it( 'shows unassigned sections on the first tab only', () => {
		const { tabs, sections } = layoutDoc();
		expect( sectionIdsForTab( tabs, 0, sections ) ).toEqual( [
			's1',
			's3',
		] );
		expect( sectionIdsForTab( tabs, 1, sections ) ).toEqual( [ 's2' ] );
		expect( sectionIdsForTab( [], -1, sections ) ).toEqual( [
			's1',
			's2',
			's3',
		] );
	} );

	it( 'describes source status', () => {
		expect( statusText( null ) ).toBe( '' );
		expect( statusText( { state: 'pending' } ) ).toBe(
			'Waiting for the first fetch.'
		);
		expect( statusText( { state: 'error', error: 'Nope.' } ) ).toBe(
			'Nope.'
		);
		expect(
			statusText( { state: 'ok', item_count: 1, fetched_at: '' } )
		).toBe( '1 item' );
	} );
} );

describe( 'tab bar editing', () => {
	it( 'saves the default tab without reordering or selecting it in the editor', async () => {
		apiFetch.mockImplementation( ( request ) =>
			Promise.resolve( {
				...layoutDoc(),
				default_tab_id: 'POST' === request.method ? 't2' : 't1',
			} )
		);
		await render();
		const select = container.querySelector( 'select' );
		expect( select.value ).toBe( 't1' );
		await act( async () => {
			select.value = 't2';
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		expect( calls() ).toEqual( [
			[ 'set-link-page-default-tab', { link_page_id: 10, tab_id: 't2' } ],
		] );
		expect( select.value ).toBe( 't2' );
		const first = container.querySelector( '.ec-lpe-tab-pill' );
		expect( first.textContent ).toBe( 'Links' );
		expect( first.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
	} );

	it( 'selects a pill to show its sections and renames on a second click', async () => {
		await render();
		const pills = container.querySelectorAll( '.ec-lpe-tab-pill' );
		expect( pills ).toHaveLength( 2 );
		expect( pills[ 0 ].getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( container.textContent ).toContain( 'Music' );
		expect( container.textContent ).toContain( 'Loose' );
		expect( container.querySelector( '.ec-lpe-feed-section' ) ).toBeNull();

		await click( pills[ 1 ] );
		expect(
			container
				.querySelectorAll( '.ec-lpe-tab-pill' )[ 1 ]
				.getAttribute( 'aria-pressed' )
		).toBe( 'true' );
		expect(
			container.querySelector( '.ec-lpe-feed-section' )
		).not.toBeNull();
		expect( container.textContent ).not.toContain( 'Loose' );

		await click( container.querySelectorAll( '.ec-lpe-tab-pill' )[ 1 ] );
		const input = byLabel( 'Tab name' );
		expect( input.value ).toBe( 'Writing' );
		await type( input, 'Essays' );
		await key( input, 'Enter' );
		expect( calls() ).toEqual( [
			[
				'update-link-page-tab',
				{ link_page_id: 10, tab_id: 't2', label: 'Essays' },
			],
		] );
	} );

	it( 'reorders with Alt + arrow keys and by drag and drop', async () => {
		await render();
		await key(
			container.querySelectorAll( '.ec-lpe-tab-pill' )[ 0 ],
			'ArrowRight',
			{ altKey: true }
		);
		expect( calls() ).toEqual( [
			[
				'reorder-link-page-tabs',
				{ link_page_id: 10, tab_ids: [ 't2', 't1' ] },
			],
		] );
		// Moving past the edge is a no-op.
		await key(
			container.querySelectorAll( '.ec-lpe-tab-pill' )[ 0 ],
			'ArrowLeft',
			{ altKey: true }
		);
		expect( calls() ).toHaveLength( 1 );

		const items = container.querySelectorAll(
			'.ec-lpe-tab-bar__item[draggable="true"]'
		);
		await act( async () => {
			items[ 1 ].dispatchEvent(
				new Event( 'dragstart', { bubbles: true } )
			);
		} );
		await act( async () => {
			items[ 0 ].dispatchEvent(
				new Event( 'drop', { bubbles: true, cancelable: true } )
			);
		} );
		await flush();
		expect( calls()[ 1 ] ).toEqual( [
			'reorder-link-page-tabs',
			{ link_page_id: 10, tab_ids: [ 't2', 't1' ] },
		] );
	} );

	it( 'adds a tab with "+" and offers unused presets as suggestions', async () => {
		apiFetch.mockImplementation( ( request ) => {
			const doc = layoutDoc();
			if ( 'POST' === request.method ) {
				doc.tabs.push( {
					id: 't3',
					label: 'Shows',
					slug: 'shows',
					section_ids: [],
				} );
			}
			return Promise.resolve( doc );
		} );
		await render();
		await click( byLabel( 'Add tab' ) );
		const suggestions = byLabel( 'Suggested tabs' );
		expect(
			Array.from( suggestions.querySelectorAll( 'button' ) ).map(
				( button ) => button.textContent
			)
		).toEqual( [ 'Shows', 'News' ] );
		const input = inputLabelled( 'New tab name' );
		expect( input.form ).toBe( outerForm );
		await type( input, 'Shows' );
		await pressEnter( input );
		expect( calls() ).toEqual( [
			[ 'create-link-page-tab', { link_page_id: 10, label: 'Shows' } ],
		] );
		// The new tab is selected.
		expect(
			byText( '.ec-lpe-tab-pill', 'Shows' ).getAttribute( 'aria-pressed' )
		).toBe( 'true' );

		await click( byLabel( 'Add tab' ) );
		await click( byText( '[aria-label="Suggested tabs"] button', 'News' ) );
		expect( calls()[ 1 ] ).toEqual( [
			'apply-link-page-tab-preset',
			{ link_page_id: 10, preset: 'news' },
		] );
	} );

	it( 'removes a tab from its pill menu', async () => {
		await render();
		const toggle = byLabel( 'Tab options for Writing' );
		await click( toggle );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		await click(
			Array.from(
				toggle.parentElement.querySelectorAll( '[role="menuitem"]' )
			).find( ( item ) => 'Remove tab' === item.textContent )
		);
		expect( calls() ).toEqual( [
			[ 'delete-link-page-tab', { link_page_id: 10, tab_id: 't2' } ],
		] );
	} );
} );

describe( 'source picker', () => {
	it( 'builds cards from the registry and connects auto-configured sources in one click', async () => {
		await render();
		await click( byText( 'button', 'Add section' ) );
		const cards = container.querySelectorAll( '.ec-lpe-source-card' );
		expect( cards ).toHaveLength( 2 );
		expect( cards[ 0 ].textContent ).toContain( 'Extra Chill coverage' );
		expect( cards[ 0 ].textContent ).toContain(
			'Articles from Extra Chill.'
		);
		expect(
			cards[ 1 ].querySelector( '[aria-hidden="true"]' ).className
		).toBe( 'fas fa-rss ec-lpe-source-card__icon' );
		await click( cards[ 0 ] );
		expect( calls() ).toEqual( [
			[
				'add-link-page-feed-section',
				{
					link_page_id: 10,
					tab_id: 't1',
					source_config: {
						limit: 10,
						sources: [ { type: 'extra_chill_coverage' } ],
					},
				},
			],
		] );
		expect( inputLabelled( 'Author' ) ).toBeNull();
	} );

	it( 'connects an rss source from a pasted site URL without asking for IDs', async () => {
		await render();
		await click( container.querySelectorAll( '.ec-lpe-tab-pill' )[ 1 ] );
		await click( byText( 'button', 'Add section' ) );
		await click( container.querySelectorAll( '.ec-lpe-source-card' )[ 1 ] );
		const form = container.querySelector( '.ec-lpe-connect' );
		const url = inputLabelled( 'Website or feed URL', form );
		expect( url ).not.toBeNull();
		expect( form.querySelectorAll( 'input' ) ).toHaveLength( 1 );
		expect( url.type ).toBe( 'url' );
		expect( inputLabelled( 'site_url' ) ).toBeNull();
		expect( inputLabelled( 'site url' ) ).toBeNull();
		const connect = byText( 'button', 'Connect' );
		expect( connect.disabled ).toBe( true );
		await type( url, 'https://chubes.net' );
		await click( byText( 'button', 'Connect' ) );
		expect( calls() ).toEqual( [
			[
				'add-link-page-feed-section',
				{
					link_page_id: 10,
					tab_id: 't2',
					source_config: {
						limit: 10,
						sources: [ { type: 'rss', url: 'https://chubes.net' } ],
					},
				},
			],
		] );
	} );

	it( 'shows a status row and keeps limit and labels under More options', async () => {
		await render();
		await click( container.querySelectorAll( '.ec-lpe-tab-pill' )[ 1 ] );
		const section = container.querySelector( '.ec-lpe-feed-section' );
		const status = section.querySelector( '.ec-lpe-source__status' );
		expect( status.textContent ).toContain( 'Last fetched' );
		expect( status.textContent ).toContain( '12 items' );
		expect( section.textContent ).toContain( 'https://chubes.net' );
		const details = section.querySelector( 'details' );
		expect( details.querySelector( 'summary' ).textContent ).toBe(
			'More options'
		);
		const limit = inputLabelled( 'Item limit' );
		const label = inputLabelled( 'Source label' );
		expect( details.contains( limit ) ).toBe( true );
		expect( details.contains( label ) ).toBe( true );
		await type( limit, '5' );
		await type( label, 'Essays' );
		await click( byText( 'button', 'Save changes' ) );
		expect( calls() ).toEqual( [
			[
				'update-link-page-feed-section',
				{
					link_page_id: 10,
					section_id: 's2',
					section_title: 'Writing',
					source_config: {
						limit: 5,
						sources: [
							{
								type: 'rss',
								url: 'https://chubes.net/feed/',
								site_url: 'https://chubes.net',
								label: 'Essays',
							},
						],
					},
				},
			],
		] );
	} );

	it( 'reports connect errors and keeps the picker open', async () => {
		apiFetch.mockImplementation( ( request ) =>
			'POST' === request.method
				? Promise.reject( {
						message:
							'No RSS or Atom feed was found at that address.',
					} )
				: Promise.resolve( layoutDoc() )
		);
		await render();
		await click( byText( 'button', 'Add section' ) );
		await click( container.querySelectorAll( '.ec-lpe-source-card' )[ 1 ] );
		const url = inputLabelled( 'Website or feed URL' );
		await type( url, 'https://nofeed.test' );
		await pressEnter( url );
		const alerts = container.querySelectorAll( '[role="alert"]' );
		expect( alerts ).toHaveLength( 1 );
		expect( alerts[ 0 ].textContent ).toBe(
			'No RSS or Atom feed was found at that address.'
		);
		expect(
			container.querySelector( '.ec-lpe-connect' ).contains( alerts[ 0 ] )
		).toBe( true );
		expect( inputLabelled( 'Website or feed URL' ).value ).toBe(
			'https://nofeed.test'
		);
	} );
} );

describe( 'set up my page', () => {
	const STATUS = {
		shows: { count: 3, summary: '3 upcoming', addable: true },
		news: {
			count: 0,
			summary: 'no articles yet',
			addable: false,
		},
		shop: {
			count: 0,
			summary: 'no products yet',
			addable: false,
			action: {
				url: 'https://shop.example.test/manage/',
				label: 'List your first item',
			},
		},
	};

	it( 'labels suggestions with their current state', () => {
		expect( suggestionLabel( 'Shows', STATUS.shows ) ).toBe(
			'Shows · 3 upcoming'
		);
		expect( suggestionLabel( 'Shop', STATUS.shop ) ).toBe(
			'Shop · no products yet'
		);
		expect( suggestionLabel( 'Links', undefined ) ).toBe( 'Links' );
		expect( canSetUp( [ { id: 't1' } ], {} ) ).toBe( true );
		expect( canSetUp( [ { id: 't1' }, { id: 't2' } ], {} ) ).toBe( false );
		expect(
			canSetUp( [ { id: 't1' }, { id: 't2' } ], { shows: STATUS.shows } )
		).toBe( true );
	} );

	it( 'shows suggestion state, links an empty shop to its manager and marks hidden tabs', async () => {
		apiFetch.mockImplementation( () =>
			Promise.resolve( {
				...layoutDoc(),
				hidden_tab_ids: [ 't2' ],
				presets: STATUS,
			} )
		);
		await act( async () => {
			root.render(
				<PageLayout
					pageId={ 10 }
					config={ {
						...CONFIG,
						presets: { ...CONFIG.presets, shop: 'Shop' },
					} }
					dirty={ false }
					onSaved={ () => Promise.resolve() }
				/>
			);
		} );
		await flush();
		const pills = container.querySelectorAll( '.ec-lpe-tab-pill' );
		expect( pills[ 0 ].textContent ).toBe( 'Links (default)' );
		expect( pills[ 1 ].textContent ).toBe( 'Writing (hidden)' );
		expect(
			pills[ 1 ]
				.querySelector( '.ec-lpe-tab-pill__hidden' )
				.getAttribute( 'title' )
		).toBe( HIDDEN_TAB_TEXT );
		await click( pills[ 1 ] );
		expect( container.textContent ).toContain( HIDDEN_TAB_TEXT );

		await click( byLabel( 'Add tab' ) );
		const suggestions = byLabel( 'Suggested tabs' );
		expect(
			Array.from( suggestions.querySelectorAll( 'button' ) ).map(
				( button ) => button.textContent
			)
		).toEqual( [
			'Shows · 3 upcoming',
			'News · no articles yet',
			'Shop · no products yet',
		] );
		const links = suggestions.querySelectorAll( 'a' );
		expect( links ).toHaveLength( 1 );
		expect( links[ 0 ].textContent ).toBe( 'List your first item' );
		expect( links[ 0 ].getAttribute( 'href' ) ).toBe(
			'https://shop.example.test/manage/'
		);
	} );

	it( 'runs the setup ability and says when there is nothing to add', async () => {
		const single = () => ( {
			...layoutDoc(),
			tabs: [ layoutDoc().tabs[ 0 ] ],
			hidden_tab_ids: [],
			presets: {},
		} );
		apiFetch.mockImplementation( () => Promise.resolve( single() ) );
		await render();
		await click( byText( 'button', 'Set up my page' ) );
		expect( calls() ).toEqual( [
			[ 'setup-link-page-layout', { link_page_id: 10 } ],
		] );
		expect(
			container.querySelector( '[role="status"]' ).textContent
		).toContain( 'Nothing new to add yet.' );
		expect( container.textContent ).not.toContain( 'add a profile photo' );
	} );

	it( 'points to the profile photo after set-up when the page has none', async () => {
		const single = () => ( {
			...layoutDoc(),
			tabs: [ layoutDoc().tabs[ 0 ] ],
			hidden_tab_ids: [],
			presets: {},
		} );
		apiFetch.mockImplementation( () => Promise.resolve( single() ) );
		await render( { needsPhoto: true } );
		await click( byText( 'button', 'Set up my page' ) );
		const status = container.querySelector( '[role="status"]' );
		expect( status.textContent ).toContain( 'Nothing new to add yet.' );
		expect( status.textContent ).toContain(
			'Next: add a profile photo on the Info tab.'
		);
	} );

	it( 'adds the photo step when set-up adds tabs', async () => {
		const single = {
			...layoutDoc(),
			tabs: [ layoutDoc().tabs[ 0 ] ],
			hidden_tab_ids: [],
			presets: {},
		};
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.includes( 'setup-link-page-layout' ) ? layoutDoc() : single
			)
		);
		await render( { needsPhoto: true } );
		await click( byText( 'button', 'Set up my page' ) );
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe(
			'Your page is set up. Next: add a profile photo on the Info tab.'
		);
	} );
} );

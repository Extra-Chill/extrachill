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
	moveItem,
	sectionIdsForTab,
	statusText,
	visibleFields,
} from './page-layout';

const SOURCES = [
	{
		id: 'extra_chill_coverage',
		label: 'Extra Chill coverage',
		display_label: 'Extra Chill',
		icon: '📰',
		description: 'Articles from Extra Chill.',
		feed_schema: {
			author_id: { type: 'integer', label: 'Author', ui: 'auto' },
			artist_term_id: { type: 'integer', label: 'Artist', ui: 'auto' },
		},
	},
	{
		id: 'rss',
		label: 'Blog or podcast',
		icon: '📡',
		description: 'Posts from any blog.',
		feed_schema: {
			url: {
				type: 'string',
				format: 'uri',
				label: 'Website address',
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

const render = async () => {
	await act( async () => {
		root.render(
			<PageLayout
				pageId={ 10 }
				config={ CONFIG }
				dirty={ false }
				runLayoutSave={ ( mutate ) => mutate() }
				renderLegacy={ () => null }
				linkSections={ layoutDoc().sections.filter(
					( section ) => section.type !== 'feed'
				) }
				renderLinkSection={ ( index ) => [ 'Music', 'Loose' ][ index ] }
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
	it( 'selects a pill to show its sections and renames on a second click', async () => {
		await render();
		const pills = container.querySelectorAll( '.ec-lpe-tab-pill' );
		expect( pills ).toHaveLength( 2 );
		expect( pills[ 0 ].getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( pills[ 0 ].classList.contains( 'button-primary' ) ).toBe(
			true
		);
		expect( pills[ 1 ].classList.contains( 'button-secondary' ) ).toBe(
			true
		);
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
		const confirm = jest
			.spyOn( window, 'confirm' )
			.mockReturnValue( false );
		await click( byText( 'button', 'Remove tab' ) );
		expect( calls() ).toHaveLength( 0 );
		confirm.mockReturnValue( true );
		await click( toggle );
		await click( byText( 'button', 'Remove tab' ) );
		confirm.mockRestore();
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
		expect( cards ).toHaveLength( 3 );
		expect( cards[ 0 ].textContent ).toBe( 'Links' );
		expect( cards[ 1 ].textContent ).toContain( 'Extra Chill coverage' );
		expect( cards[ 1 ].textContent ).toContain(
			'Articles from Extra Chill.'
		);
		expect(
			cards[ 2 ].querySelector( '[aria-hidden="true"]' ).textContent
		).toBe( '📡' );
		await click( cards[ 1 ] );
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
		await click( container.querySelectorAll( '.ec-lpe-source-card' )[ 2 ] );
		const form = container.querySelector( '.ec-lpe-connect' );
		expect( form.textContent ).toContain( 'Blog or podcast' );
		const url = inputLabelled( 'Website address', form );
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
		await click( byText( 'button', 'Save feed changes' ) );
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

	it( 'uses display names and confirms removal from the feed header', async () => {
		const doc = layoutDoc();
		const feed = doc.sections[ 1 ];
		feed.section_title = '';
		feed.source_config.sources = [
			{ type: 'rss', url: 'https://www.chubes.net/feed/' },
			{ type: 'extra_chill_coverage' },
		];
		apiFetch.mockResolvedValue( doc );
		await render();
		await click( container.querySelectorAll( '.ec-lpe-tab-pill' )[ 1 ] );
		expect(
			container.querySelector( '.ec-lpe-feed-section h4' ).textContent
		).toBe( 'chubes.net, Extra Chill' );
		const remove = byText(
			'.ec-lpe-section__header button',
			'Remove section'
		);
		const confirm = jest
			.spyOn( window, 'confirm' )
			.mockReturnValue( false );
		await click( remove );
		expect( calls() ).toHaveLength( 0 );
		confirm.mockReturnValue( true );
		await click( remove );
		expect( calls() ).toEqual( [
			[
				'remove-link-page-feed-section',
				{ link_page_id: 10, section_id: 's2' },
			],
		] );
		confirm.mockRestore();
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
		await click( container.querySelectorAll( '.ec-lpe-source-card' )[ 2 ] );
		const url = inputLabelled( 'Website address' );
		await type( url, 'https://nofeed.test' );
		await pressEnter( url );
		expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
			'No RSS or Atom feed was found at that address.'
		);
		expect( inputLabelled( 'Website address' ).value ).toBe(
			'https://nofeed.test'
		);
	} );
} );

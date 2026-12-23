/* global afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, jest, KeyboardEvent */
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
import {
	AdapterBoundary,
	cardBackgroundParts,
	cardBackgroundValue,
	Editor,
	exitLinksFor,
	Preview,
	registerAdapter,
	trackingIdError,
	validateDraft,
} from './index';
import { expirationFromInput, expirationToInput } from './expiration';

describe( 'card background controls', () => {
	it( 'preserves color and opacity including zero across reloads', () => {
		for ( const opacity of [ 0, 0.4, 1 ] ) {
			const value = cardBackgroundValue( '#123456', opacity );
			expect( cardBackgroundParts( value ) ).toEqual( {
				color: '#123456',
				opacity,
			} );
		}
		expect( cardBackgroundParts( 'none' ).opacity ).toBe( 0 );
		expect( cardBackgroundParts( 'transparent' ).opacity ).toBe( 0 );
		expect( cardBackgroundParts( '#abc' ) ).toEqual( {
			color: '#aabbcc',
			opacity: 1,
		} );
	} );
} );

const deferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( done, fail ) => {
		resolve = done;
		reject = fail;
	} );
	return { promise, resolve, reject };
};

const documentFor = ( id = 'a', overrides = {} ) => ( {
	identity: { id, name: `Identity ${ id }`, image_url: '' },
	link_page: {
		link_page_id: 10,
		bio: '',
		public_url: `https://extrachill.link/${ id }/`,
		link_sections: [
			{
				id: 'main',
				section_title: 'Main',
				links: [
					{
						id: 'website',
						link_text: 'Website',
						link_url: 'https://example.com/',
					},
				],
			},
		],
		css_vars: { '--link-page-background-type': 'color' },
		settings: {},
		background_image_id: 0,
		background_image_url: '',
		...overrides,
	},
	socials: [],
} );

const configuration = ( overrides = {} ) => ( {
	adapter: 'test-adapter',
	identities: [
		{ id: 'a', label: 'Identity A' },
		{ id: 'b', label: 'Identity B' },
	],
	initialIdentity: 'a',
	limits: {
		sections: 10,
		linksPerSection: 25,
		sectionTitleLength: 200,
		linkTextLength: 200,
		urlLength: 2048,
		bioLength: 5000,
		displayNameLength: 200,
	},
	...overrides,
} );

const flush = async () => {
	await act( async () => {
		await Promise.resolve();
		await Promise.resolve();
	} );
};

const renderEditor = async ( config = configuration() ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	await act( async () => root.render( <Editor configuration={ config } /> ) );
	await flush();
	return { container, root };
};

const input = async ( control, value ) => {
	await act( async () => {
		Object.getOwnPropertyDescriptor(
			control.constructor.prototype,
			'value'
		).set.call( control, value );
		control.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
};

describe( 'portable editor behavior', () => {
	beforeAll( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
	} );
	afterAll( () => {
		delete global.IS_REACT_ACT_ENVIRONMENT;
	} );
	beforeEach( () => {
		document.body.innerHTML = '';
		sessionStorage.clear();
		window.confirm = jest.fn( () => true );
		window.ecLinkPageEditorAdapters = {};
	} );
	afterEach( () => {
		delete window.ecLinkPageEditorAdapters;
	} );

	it( 'saves background treatment, focal point, and overlay alpha', async () => {
		const save = jest.fn( async () => documentFor() );
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () =>
				documentFor( 'a', {
					css_vars: {
						'--link-page-background-type': 'image',
						'--link-page-image-position': 'left top',
						'--link-page-overlay-color': 'rgba(12, 34, 56, 0.25)',
					},
					background_image_url: 'https://example.com/photo.jpg',
				} )
			),
			save,
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			container.querySelector( '[role="tab"][id$="-customize"]' ).click()
		);
		const control = ( text ) => {
			const label = Array.from(
				container.querySelectorAll( 'label' )
			).find( ( item ) => item.textContent === text );
			return document.getElementById( label.htmlFor );
		};
		expect( control( 'Overlay Color' ).value ).toBe( '#0c2238' );
		expect( control( 'Overlay Opacity' ).value ).toBe( '0.25' );
		await input( control( 'Background Blur' ), '12' );
		await input( control( 'Background Brightness' ), '80' );
		await input( control( 'Horizontal Focal Point' ), '27' );
		await input( control( 'Vertical Focal Point' ), '63' );
		await input( control( 'Overlay Opacity' ), '0' );
		await act( async () =>
			container.querySelector( 'button[type="submit"]' ).click()
		);
		expect( save.mock.calls[ 0 ][ 1 ].page.styles ).toMatchObject( {
			'--link-page-image-blur': '12px',
			'--link-page-image-brightness': '80%',
			'--link-page-image-position': '27% 63%',
			'--link-page-overlay-color': 'rgba(12, 34, 56, 0)',
		} );
		await act( async () => root.unmount() );
	} );

	it( 'disables edits and identity switching until a save settles', async () => {
		const pending = deferred();
		const dirty = jest.fn();
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save: jest.fn( () => pending.promise ),
			onDirtyChange: dirty,
		};
		const { container, root } = await renderEditor();
		await input(
			container.querySelector( 'input[value="Identity a"]' ),
			'Changed'
		);
		await act( async () =>
			container.querySelector( 'form' ).requestSubmit()
		);
		expect(
			container.querySelector( '.ec-editor__controls' ).disabled
		).toBe( true );
		expect(
			container.querySelector( '[aria-label="Link Page identity"]' )
				.disabled
		).toBe( true );
		await input(
			container.querySelector( 'input[value="Changed"]' ),
			'Late edit'
		);
		expect(
			container.querySelector( 'input[value="Changed"]' )
		).not.toBeNull();
		expect(
			window.ecLinkPageEditorAdapters[ 'test-adapter' ].save
		).toHaveBeenCalledWith(
			'a',
			expect.objectContaining( {
				identity: expect.objectContaining( { name: 'Changed' } ),
			} ),
			{ dirtyAreas: [ 'identity' ] }
		);
		await act( async () =>
			pending.resolve( documentFor( 'a', { bio: 'Saved response' } ) )
		);
		expect( container.textContent ).toContain( 'Saved!' );
		expect( dirty ).toHaveBeenLastCalledWith( false );
		await act( async () => root.unmount() );
	} );

	it( 'disables identity interaction and applies a successful upload', async () => {
		const pending = deferred();
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) =>
				documentFor( id, {
					css_vars: { '--link-page-background-type': 'image' },
				} )
			),
			save: jest.fn(),
			upload: jest.fn( () => pending.promise ),
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Customize' === tab.textContent )
				.click()
		);
		const fileInput = container.querySelector( 'input[type="file"]' );
		Object.defineProperty( fileInput, 'files', {
			value: [ new File( [ 'x' ], 'image.png', { type: 'image/png' } ) ],
		} );
		await act( async () =>
			fileInput.dispatchEvent( new Event( 'change', { bubbles: true } ) )
		);
		expect(
			container.querySelector( '[aria-label="Link Page identity"]' )
				.disabled
		).toBe( true );
		expect(
			container.querySelector( '.ec-editor__controls' ).disabled
		).toBe( true );
		await act( async () =>
			pending.resolve( {
				attachment_id: 99,
				url: 'https://example.com/uploaded.jpg',
			} )
		);
		expect( container.textContent ).toContain( 'Remove Background Image' );
		expect(
			container.querySelector( '[aria-label="Link Page identity"]' )
				.disabled
		).toBe( false );
		await act( async () => root.unmount() );
	} );

	it( 'saves a fully transparent card color', async () => {
		const save = jest.fn( async ( id, draft ) =>
			documentFor( id, { css_vars: draft.page.styles } )
		);
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save,
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => tab.textContent === 'Customize' )
				.click()
		);
		const controlFor = ( label ) =>
			container.querySelector(
				`#${ [ ...container.querySelectorAll( 'label' ) ].find( ( item ) => item.textContent === label ).htmlFor }`
			);
		await input( controlFor( 'Card Color' ), '#123456' );
		await input( controlFor( 'Card Opacity' ), '0' );
		await act( async () =>
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				)
		);
		expect(
			save.mock.calls[ 0 ][ 1 ].page.styles[ '--link-page-card-bg-color' ]
		).toBe( 'rgba(18, 52, 86, 0)' );
		expect( controlFor( 'Card Opacity' ).value ).toBe( '0' );
		await act( async () => root.unmount() );
	} );

	it( 'restores dirty state and synchronizes the owning adapter', async () => {
		const dirty = jest.fn();
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn(),
			save: jest.fn(),
			onDirtyChange: dirty,
		};
		sessionStorage.setItem(
			'ec-link-page-editor:dirty:test-adapter:a',
			JSON.stringify( {
				dirtyAreas: [ 'identity' ],
				draft: {
					identity: { id: 'a', name: 'Restored', imageUrl: '' },
					page: {
						...documentFor( 'a' ).link_page,
						links: documentFor( 'a' ).link_page.link_sections,
						styles: {},
						settings: {},
						bio: '',
						publicUrl: '',
						backgroundImageId: 0,
						backgroundImageUrl: '',
					},
					socials: [],
				},
			} )
		);
		const { container, root } = await renderEditor();
		expect(
			container.querySelector( 'input[value="Restored"]' )
		).not.toBeNull();
		expect( dirty ).toHaveBeenLastCalledWith( true );
		expect(
			window.ecLinkPageEditorAdapters[ 'test-adapter' ].read
		).not.toHaveBeenCalled();
		await act( async () => root.unmount() );
	} );

	it( 'offers Add Link on an empty page and no premature Saved state', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () =>
				documentFor( 'a', { link_sections: [] } )
			),
			save: jest.fn(),
		};
		const { container, root } = await renderEditor();
		expect(
			container.querySelector( '.ec-editor__first-steps' )
		).not.toBeNull();
		const submit = container.querySelector( 'button[type="submit"]' );
		expect( submit.textContent ).toBe( 'Save changes' );
		expect( submit.className ).toBe( 'button-primary button-medium' );
		expect( submit.disabled ).toBe( true );
		await act( async () =>
			container.querySelector( '[role="tab"][id$="-links"]' ).click()
		);
		expect(
			container.querySelector( '.ec-lpe-add-section' ).className
		).toBe( 'button-tertiary button-small ec-lpe-add-section' );
		const addLink = container.querySelector( '.ec-lpe-links-empty__add-link' );
		expect( addLink.classList.contains( 'button-secondary' ) ).toBe( true );
		expect( [ ...container.querySelectorAll( '.button-primary' ) ] ).toEqual( [ submit ] );
		await act( async () => addLink.click() );
		expect( container.querySelector( '.ec-lpe-links-empty' ) ).toBeNull();
		expect(
			container.querySelectorAll( 'input[aria-label="Link title"]' )
				.length
		).toBe( 1 );
		expect(
			container.querySelector( '.ec-editor__first-steps' )
		).toBeNull();
		expect( submit.disabled ).toBe( false );
		await act( async () => root.unmount() );
	} );

	it( 'offers the free Upcoming Shows switch on the Links tab without the Layout tab', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () => documentFor( 'a' ) ),
			save: jest.fn(),
		};
		window.wp = {
			apiFetch: jest.fn( async () => ( {
				sources: [ { id: 'shows', enabled: false } ],
			} ) ),
		};
		const { container, root } = await renderEditor(
			configuration( {
				sourceSections: [
					{
						id: 'shows',
						label: 'Upcoming Shows',
						icon: 'fas fa-ticket',
						description:
							'Your upcoming shows from the Extra Chill calendar.',
						feed_schema: {},
					},
				],
			} )
		);
		expect( container.querySelector( '[role="tab"][id$="-layout"]' ) ).toBeNull();
		await act( async () =>
			container.querySelector( '[role="tab"][id$="-links"]' ).click()
		);
		await flush();
		expect( window.wp.apiFetch.mock.calls[ 0 ][ 0 ].path ).toContain(
			'list-link-page-source-sections/run?input%5Blink_page_id%5D=10'
		);
		const row = container.querySelector(
			'.ec-lpe-source-switch[data-source="shows"]'
		);
		expect( row.querySelector( 'label' ).textContent ).toContain(
			'Upcoming Shows'
		);
		expect( row.textContent ).toContain(
			'Off. Turn it on and it fills in by itself.'
		);
		await act( async () => root.unmount() );
		delete window.wp;
	} );

	it( 'asks for a photo in the empty-page banner when there is no image', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () =>
				documentFor( 'a', { link_sections: [] } )
			),
			save: jest.fn(),
			infoPanel: () => null,
		};
		const { container, root } = await renderEditor(
			configuration( { pageLayout: { presets: {}, sources: [] } } )
		);
		const banner = container.querySelector( '.ec-editor__first-steps' );
		expect( banner.textContent ).toContain(
			'Add a photo and short bio on the Info tab'
		);
		expect( banner.textContent ).toContain(
			'Set up my page on the Layout tab'
		);
		expect(
			container.querySelector( '.ec-editor__photo-nudge' )
		).toBeNull();
		await act( async () => root.unmount() );
	} );

	it( 'nudges a page with links but no photo toward the Info tab', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () => documentFor() ),
			save: jest.fn(),
			infoPanel: () => <p className="test-info-panel">Info</p>,
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			container.querySelector( '[role="tab"][id$="-links"]' ).click()
		);
		const nudge = container.querySelector( '.ec-editor__photo-nudge' );
		expect( nudge.className ).toBe(
			'notice notice-info ec-editor__photo-nudge'
		);
		expect( nudge.textContent ).toContain(
			'Add a profile photo on the Info tab'
		);
		await act( async () => nudge.querySelector( 'button' ).click() );
		expect(
			container
				.querySelector( '[role="tab"][id$="-info"]' )
				.getAttribute( 'aria-selected' )
		).toBe( 'true' );
		expect( container.querySelector( '.test-info-panel' ) ).not.toBeNull();
		await act( async () => root.unmount() );
	} );

	it( 'hides the photo nudge once the page has an image', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () => ( {
				...documentFor(),
				identity: {
					id: 'a',
					name: 'Identity a',
					image_url: 'https://example.com/photo.jpg',
				},
			} ) ),
			save: jest.fn(),
			infoPanel: () => null,
		};
		const { container, root } = await renderEditor();
		expect(
			container.querySelector( '.ec-editor__photo-nudge' )
		).toBeNull();
		await act( async () => root.unmount() );
	} );

	it( 'skips the photo nudge without an info panel', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () => documentFor() ),
			save: jest.fn(),
		};
		const { container, root } = await renderEditor();
		expect(
			container.querySelector( '.ec-editor__photo-nudge' )
		).toBeNull();
		await act( async () => root.unmount() );
	} );

	it( 'shows Saved for an unchanged page with content', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async () => documentFor() ),
			save: jest.fn(),
		};
		const { container, root } = await renderEditor();
		expect(
			container.querySelector( 'button[type="submit"]' ).textContent
		).toBe( 'Saved' );
		expect(
			container.querySelector( '.ec-editor__first-steps' )
		).toBeNull();
		await act( async () => root.unmount() );
	} );

	it( 'rejects blank and malformed links before adapter save', async () => {
		const save = jest.fn();
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save,
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Links' === tab.textContent )
				.click()
		);
		const controlButtons = [
			...container.querySelectorAll(
				'.ec-lpe-section__header button, .ec-link-item button'
			),
		];
		expect( controlButtons ).toHaveLength( 6 );
		controlButtons.forEach( ( button ) => {
			expect( button.classList.contains( 'button-small' ) ).toBe( true );
			expect(
				button.classList.contains(
					button.textContent.trim() === 'Remove'
						? 'button-danger'
						: 'button-tertiary'
				)
			).toBe( true );
		} );
		await input(
			container.querySelector( '[aria-label="Link URL"]' ),
			'not-a-url'
		);
		await act( async () =>
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				)
		);
		expect( save ).not.toHaveBeenCalled();
		expect( container.textContent ).toContain( 'valid URL' );
		await act( async () => root.unmount() );
	} );

	it( 'edits arbitrary gradient angles and enables or removes a middle stop', async () => {
		const save = jest.fn( async ( id, draft ) =>
			documentFor( id, { css_vars: draft.page.styles } )
		);
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: async ( id ) =>
				documentFor( id, {
					css_vars: {
						'--link-page-background-type': 'gradient',
						'--link-page-background-gradient-direction': 'to right',
					},
				} ),
			save,
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => tab.textContent === 'Customize' )
				.click()
		);
		const control = ( label ) => {
			const element = [ ...container.querySelectorAll( 'label' ) ].find(
				( item ) => item.textContent === label
			);
			return container.querySelector( `[id="${ element.htmlFor }"]` );
		};
		expect( control( 'Gradient Angle (degrees)' ).value ).toBe( '90' );
		await input( control( 'Gradient Angle (degrees)' ), '27.5' );
		await act( async () => control( 'Use Middle Color' ).click() );
		await input( control( 'Gradient Middle' ), '#8000ff' );
		await act( async () =>
			container.querySelector( 'form' ).requestSubmit()
		);
		expect(
			save.mock.calls[ 0 ][ 1 ].page.styles[
				'--link-page-background-gradient-middle'
			]
		).toBe( '#8000ff' );
		await act( async () => control( 'Use Middle Color' ).click() );
		await act( async () =>
			container.querySelector( 'form' ).requestSubmit()
		);
		expect(
			save.mock.calls[ 1 ][ 1 ].page.styles[
				'--link-page-background-gradient-middle'
			]
		).toBe( '' );
		await act( async () => root.unmount() );
	} );

	it( 'debounces drafts and retains the last good sandboxed render', async () => {
		jest.useFakeTimers();
		const container = document.createElement( 'div' );
		const root = createRoot( container );
		const outdated = deferred();
		const latest = deferred();
		const request = jest
			.fn()
			.mockResolvedValueOnce( { html: '<p>Saved bio</p>' } )
			.mockReturnValueOnce( outdated.promise )
			.mockReturnValueOnce( latest.promise )
			.mockRejectedValueOnce( new Error( 'Offline' ) );
		const dirtyAreas = { current: new Set() };
		const render = ( bio ) =>
			act( async () =>
				root.render(
					<Preview
						draft={ { page: { id: 10, bio } } }
						dirtyAreas={ dirtyAreas }
						request={ request }
					/>
				)
			);
		const tick = () => act( async () => jest.advanceTimersByTime( 250 ) );
		try {
			await render( 'Saved bio' );
			await tick();
			const frame = container.querySelector( 'iframe' );
			expect( frame.getAttribute( 'sandbox' ) ).toBe( '' );
			expect( frame.srcdoc ).toBe( '<p>Saved bio</p>' );
			dirtyAreas.current.add( 'bio' );
			await render( 'Intermediate edit' );
			await render( 'Older request' );
			expect( request ).toHaveBeenCalledTimes( 1 );
			await tick();
			await render( 'Latest request' );
			await tick();
			expect( request ).toHaveBeenLastCalledWith(
				expect.objectContaining( {
					path: '/extrachill/v1/link-pages/editor-preview',
					method: 'POST',
					data: {
						link_page_id: 10,
						draft: { page: { id: 10, bio: 'Latest request' } },
						dirty_areas: [ 'bio' ],
					},
				} )
			);
			expect( frame.srcdoc ).toBe( '<p>Saved bio</p>' );
			await act( async () =>
				latest.resolve( { html: '<p>Latest</p>' } )
			);
			await act( async () =>
				outdated.resolve( { html: '<p>Outdated</p>' } )
			);
			expect( frame.srcdoc ).toBe( '<p>Latest</p>' );
			await render( 'Failed request' );
			await tick();
			expect( frame.srcdoc ).toBe( '<p>Latest</p>' );
			expect(
				container.querySelector( '[role="status"]' )
			).not.toBeNull();
		} finally {
			await act( async () => root.unmount() );
			jest.useRealTimers();
		}
	} );

	it( 'implements keyboard tabs and an Escape-closing focus-restoring QR dialog', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save: jest.fn(),
			qrCode: jest.fn( async () => 'https://example.com/qr.png' ),
		};
		const { container, root } = await renderEditor();
		const tabs = container.querySelectorAll( '[role="tab"]' );
		tabs[ 0 ].focus();
		await act( async () =>
			tabs[ 0 ].dispatchEvent(
				new KeyboardEvent( 'keydown', {
					key: 'ArrowRight',
					bubbles: true,
				} )
			)
		);
		expect( tabs[ 1 ].getAttribute( 'aria-selected' ) ).toBe( 'true' );
		expect(
			container
				.querySelector( '[role="tabpanel"]' )
				.getAttribute( 'aria-labelledby' )
		).toBe( tabs[ 1 ].id );
		const qrButton = [ ...container.querySelectorAll( 'button' ) ].find(
			( button ) => 'QR Code' === button.textContent
		);
		await act( async () => qrButton.click() );
		await flush();
		const dialog = container.querySelector(
			'.ec-qr-modal [role="dialog"]'
		);
		expect( dialog.querySelector( 'button' ).className ).toBe(
			'button-tertiary button-small'
		);
		expect( dialog.querySelector( 'button' ) ).toBe(
			document.activeElement
		);
		const download = dialog.querySelector( 'a[href]' );
		download.focus();
		await act( async () =>
			document.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Tab', bubbles: true } )
			)
		);
		expect( dialog.querySelector( 'button' ) ).toBe(
			document.activeElement
		);
		await act( async () =>
			document.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true } )
			)
		);
		expect(
			container.querySelector( '.ec-qr-modal [role="dialog"]' )
		).toBeNull();
		expect( document.activeElement ).toBe( qrButton );
		await act( async () => root.unmount() );
	} );

	it( 'traps one-control QR loading and error states', async () => {
		const pending = deferred();
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save: jest.fn(),
			qrCode: jest.fn( () => pending.promise ),
		};
		const { container, root } = await renderEditor();
		const qrButton = [ ...container.querySelectorAll( 'button' ) ].find(
			( button ) => 'QR Code' === button.textContent
		);
		await act( async () => qrButton.click() );
		let close = container.querySelector( '.ec-qr-modal button' );
		expect( close ).toBe( document.activeElement );
		await act( async () =>
			document.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Tab', bubbles: true } )
			)
		);
		expect( close ).toBe( document.activeElement );
		await act( async () => pending.reject( new Error( 'QR failed.' ) ) );
		await flush();
		expect(
			container.querySelector( '.ec-qr-modal [role="alert"]' ).textContent
		).toContain( 'QR failed.' );
		expect( container.textContent ).not.toContain( 'Generating QR Code' );
		close = container.querySelector( '.ec-qr-modal button' );
		close.focus();
		await act( async () =>
			document.dispatchEvent(
				new KeyboardEvent( 'keydown', { key: 'Tab', bubbles: true } )
			)
		);
		expect( close ).toBe( document.activeElement );
		await act( async () => root.unmount() );
	} );

	it.each( [ 'before', 'after' ] )(
		'mounts when the adapter registers %s the runtime boundary',
		async ( order ) => {
			const adapter = {
				read: jest.fn( async ( id ) => documentFor( id ) ),
				save: jest.fn(),
			};
			if ( 'before' === order ) {
				registerAdapter( 'test-adapter', adapter );
			}
			const container = document.createElement( 'div' );
			const root = createRoot( container );
			await act( async () =>
				root.render(
					<AdapterBoundary configuration={ configuration() } />
				)
			);
			if ( 'after' === order ) {
				await act( async () =>
					registerAdapter( 'test-adapter', adapter )
				);
			}
			await flush();
			expect( container.querySelector( '.ec-editor' ) ).not.toBeNull();
			await act( async () => root.unmount() );
		}
	);

	it( 'binds extension changes to their declared dirty area', async () => {
		const save = jest.fn( async ( id ) => documentFor( id ) );
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save,
			panels: [
				{
					id: 'extension',
					label: 'Extension',
					area: 'extension-settings',
					render: ( { draft, change } ) => (
						<button
							type="button"
							onClick={ () =>
								change( {
									page: {
										...draft.page,
										bio: 'Extension change',
									},
								} )
							}
						>
							Change Extension
						</button>
					),
				},
			],
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Extension' === tab.textContent )
				.click()
		);
		await act( async () =>
			[ ...container.querySelectorAll( 'button' ) ]
				.find( ( button ) => 'Change Extension' === button.textContent )
				.click()
		);
		await act( async () =>
			container.querySelector( 'form' ).requestSubmit()
		);
		expect( save ).toHaveBeenCalledWith( 'a', expect.any( Object ), {
			dirtyAreas: [ 'extension-settings' ],
		} );
		await act( async () => root.unmount() );
	} );

	it( 'exposes newsletter and design controls', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save: jest.fn(),
			socialsPanel: () => null,
		};
		const { container, root } = await renderEditor();
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Newsletter' === tab.textContent )
				.click()
		);
		expect( container.textContent ).toContain( 'How fans sign up' );
		expect( container.textContent ).toContain( 'Message to fans' );
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Advanced' === tab.textContent )
				.click()
		);
		expect( container.textContent ).not.toContain( 'How fans sign up' );
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Customize' === tab.textContent )
				.click()
		);
		expect( container.textContent ).toContain( 'Title Size' );
		expect( container.textContent ).toContain( 'Profile Image Size' );
		expect( container.textContent ).toContain( 'Button Hover Color' );
		expect( container.textContent ).toContain( 'Button Finish' );
		const finish = [ ...container.querySelectorAll( 'select' ) ].find(
			( select ) => select.querySelector( 'option[value="gloss"]' )
		);
		expect( finish.value ).toBe( 'flat' );
		await act( async () => {
			finish.value = 'gloss';
			finish.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		await act( async () => root.unmount() );
	} );

	it( 'omits subscription controls when capability is disabled', async () => {
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save: jest.fn(),
		};
		const { container, root } = await renderEditor(
			configuration( { capabilities: { subscriptions: false } } )
		);
		await act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Advanced' === tab.textContent )
				.click()
		);
		expect(
			[ ...container.querySelectorAll( '[role="tab"]' ) ].map(
				( tab ) => tab.textContent
			)
		).not.toContain( 'Newsletter' );
		expect( container.textContent ).not.toContain( 'How fans sign up' );
		await act( async () => root.unmount() );
	} );

	const fieldFor = ( container, label ) =>
		[ ...container.querySelectorAll( '.ec-lpe-field' ) ].find(
			( field ) => label === field.querySelector( 'label' ).textContent
		);

	const openAdvanced = async ( container ) =>
		act( async () =>
			[ ...container.querySelectorAll( '[role="tab"]' ) ]
				.find( ( tab ) => 'Advanced' === tab.textContent )
				.click()
		);

	const submit = async ( container ) =>
		act( async () =>
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				)
		);

	it( 'labels tracking ID fields generically and blocks malformed IDs', async () => {
		const save = jest.fn();
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save,
		};
		const { container, root } = await renderEditor();
		await openAdvanced( container );
		expect( container.textContent ).not.toContain( 'Meta Pixel ID' );
		expect( container.textContent ).not.toContain( 'Google Tag ID' );
		const adField = fieldFor( container, 'Ad tracking ID' );
		const tagField = fieldFor( container, 'Analytics tag ID' );
		expect( adField.querySelector( 'small' ).textContent ).toContain(
			'Events Manager'
		);
		expect( tagField.querySelector( 'small' ).textContent ).toContain(
			'GT-'
		);

		await input( tagField.querySelector( 'input' ), 'g-abc1234' );
		const inline = tagField.querySelector( '.notice.notice-error' );
		expect( inline ).not.toBeNull();
		expect( inline.textContent ).toContain( 'analytics tag ID' );
		await submit( container );
		expect( save ).not.toHaveBeenCalled();
		const editorNotice = container.querySelector(
			'.ec-editor > .notice.notice-error, form > .notice.notice-error'
		);
		expect( editorNotice ).not.toBeNull();
		expect( editorNotice.textContent ).toContain( 'analytics tag ID' );

		await input( tagField.querySelector( 'input' ), 'GT-ABCD123' );
		expect( tagField.querySelector( '.notice' ) ).toBeNull();
		await input( adField.querySelector( 'input' ), '12345' );
		expect(
			adField.querySelector( '.notice.notice-error' ).textContent
		).toContain( 'ad tracking ID' );
		await act( async () => root.unmount() );
	} );

	it( 'round-trips a link end time through the browser time zone', async () => {
		let stored = documentFor( 'a', {
			settings: { link_expiration_enabled: true },
		} );
		const read = jest.fn( async () => stored );
		const save = jest.fn( async ( id, draft ) => {
			stored = documentFor( id, {
				settings: draft.page.settings,
				link_sections: draft.page.links,
			} );
			return stored;
		} );
		registerAdapter( 'test-adapter', { read, save } );
		const field = ( container ) =>
			container.querySelector( '[aria-label="Expiration date"]' );
		const openLinks = async ( container ) => {
			const tab = [
				...container.querySelectorAll( '[role="tab"]' ),
			].find( ( item ) => item.textContent === 'Links' );
			await act( async () => tab.click() );
		};

		const first = await renderEditor();
		await openLinks( first.container );
		expect(
			document.getElementById(
				field( first.container ).getAttribute( 'aria-describedby' )
			).textContent
		).toContain( 'America/New York' );
		await input( field( first.container ), '2026-12-24T20:00' );
		expect( field( first.container ).value ).toBe( '2026-12-24T20:00' );
		await act( async () =>
			first.container.querySelector( '[type="submit"]' ).click()
		);
		await flush();
		expect( save.mock.calls[ 0 ][ 1 ].page.links[ 0 ].links[ 0 ] ).toEqual(
			expect.objectContaining( {
				expires_at: '2026-12-25T01:00:00.000Z',
			} )
		);
		await act( async () => first.root.unmount() );

		const reopened = await renderEditor();
		await openLinks( reopened.container );
		expect( field( reopened.container ).value ).toBe( '2026-12-24T20:00' );
		await act( async () => reopened.root.unmount() );
	} );

	it( 'shows a server-side tracking ID rejection as an error notice', async () => {
		const save = jest.fn( async () => {
			throw new Error(
				'The ad tracking ID must be 13 to 16 digits with no letters, spaces, or symbols.'
			);
		} );
		window.ecLinkPageEditorAdapters[ 'test-adapter' ] = {
			read: jest.fn( async ( id ) => documentFor( id ) ),
			save,
		};
		const { container, root } = await renderEditor();
		await openAdvanced( container );
		await input(
			fieldFor( container, 'Ad tracking ID' ).querySelector( 'input' ),
			'1234567890123456'
		);
		await submit( container );
		await flush();
		expect( save ).toHaveBeenCalled();
		const notices = [
			...container.querySelectorAll( '.notice.notice-error' ),
		];
		expect(
			notices.some( ( notice ) =>
				notice.textContent.includes( '13 to 16 digits' )
			)
		).toBe( true );
		await act( async () => root.unmount() );
	} );
} );

describe( 'link expiration values', () => {
	it( 'keeps the entered local time in winter and in summer', () => {
		for ( const [ local, instant ] of [
			[ '2026-12-24T20:00', '2026-12-25T01:00:00.000Z' ],
			[ '2026-07-04T20:00', '2026-07-05T00:00:00.000Z' ],
		] ) {
			expect( expirationFromInput( local ) ).toBe( instant );
			expect( expirationToInput( instant ) ).toBe( local );
		}
	} );

	it( 'reads the offset form the server returns', () => {
		expect( expirationToInput( '2026-12-24T20:00:00-05:00' ) ).toBe(
			'2026-12-24T20:00'
		);
		expect( expirationToInput( '2026-12-25T01:00:00+00:00' ) ).toBe(
			'2026-12-24T20:00'
		);
	} );

	it( 'survives a partially typed year and shows unusable values as empty', () => {
		expect(
			expirationToInput( expirationFromInput( '0002-12-24T20:00' ) )
		).toBe( '0002-12-24T20:00' );
		expect( expirationFromInput( '' ) ).toBe( '' );
		expect( expirationToInput( 'not-a-date' ) ).toBe( '' );
		expect( expirationToInput( undefined ) ).toBe( '' );
	} );
} );

describe( 'tracking ID validation', () => {
	it( 'accepts valid ad tracking IDs and rejects malformed ones', () => {
		for ( const id of [
			'',
			'1234567890123456',
			'123456789012345',
			'1559507561216',
		] ) {
			expect( trackingIdError( 'meta_pixel_id', id ) ).toBe( '' );
		}
		for ( const id of [
			'123456789012',
			'12345678901234567',
			'12345678901234a',
			'G-ABC1234',
		] ) {
			expect( trackingIdError( 'meta_pixel_id', id ) ).toContain(
				'ad tracking ID'
			);
		}
	} );

	it( 'accepts G-, AW-, GT-, and DC- analytics tags in uppercase only', () => {
		for ( const id of [
			'',
			'G-4NRPL4Z17C',
			'AW-123456789',
			'GT-ABCD123',
			'DC-1234567',
			' G-ABC1234 ',
		] ) {
			expect( trackingIdError( 'google_tag_id', id ) ).toBe( '' );
		}
		for ( const id of [
			'G-abc1234',
			'gt-ABCD123',
			'UA-1234567-1',
			'GTM-ABC1234',
			'G-',
			'G-ABC");x',
		] ) {
			expect( trackingIdError( 'google_tag_id', id ) ).toContain(
				'analytics tag ID'
			);
		}
	} );

	it( 'reports malformed tracking IDs from draft validation', () => {
		const draft = {
			identity: { name: 'Name' },
			page: { bio: '', links: [], settings: { google_tag_id: 'X-1' } },
		};
		expect( validateDraft( draft ) ).toContain( 'analytics tag ID' );
		draft.page.settings = { google_tag_id: 'GT-ABCD123' };
		expect( validateDraft( draft ) ).toBe( '' );
	} );
} );

describe( 'editor exit links', () => {
	it( 'keeps only labelled http(s) links from the configuration', () => {
		expect(
			exitLinksFor( [
				{ label: 'Manage artist', url: 'https://example.test/manage/' },
				{ label: '', url: 'https://example.test/empty-label/' },
				{ label: 'Script', url: 'javascript:alert(1)' },
				null,
			] )
		).toEqual( [
			{ label: 'Manage artist', url: 'https://example.test/manage/' },
		] );
		expect( exitLinksFor( undefined ) ).toEqual( [] );
	} );
} );

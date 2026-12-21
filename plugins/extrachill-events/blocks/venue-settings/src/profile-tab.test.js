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
import { ProfileTab, visibleProfileFields } from './profile-tab';
import { hasProfileChanges, profileChanges } from './state';
import { VenueSettingsApp } from './view';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

jest.mock(
	'@extrachill/components',
	() => {
		const React = require( 'react' );
		const Wrapper = ( { children, className } ) =>
			React.createElement( 'div', { className }, children );
		return {
			ActionRow: Wrapper,
			Badge: Wrapper,
			BlockShell: Wrapper,
			BlockShellHeader: Wrapper,
			BlockShellInner: Wrapper,
			InlineStatus: Wrapper,
			ResponsiveTabs: ( { renderPanel } ) => renderPanel( 'venue' ),
			Panel: Wrapper,
			PanelHeader: ( { title } ) =>
				React.createElement( 'h2', null, title ),
			FieldGroup: ( { children, label } ) =>
				React.createElement(
					'div',
					null,
					React.createElement( 'span', null, label ),
					children
				),
		};
	},
	{ virtual: true }
);

const profile = ( extra = {} ) => ( {
	term_id: 1524,
	name: 'Lo-Fi Brewing',
	description: '',
	address: '',
	city: '',
	state: '',
	zip: '',
	country: '',
	phone: '',
	website: '',
	ticketing_url: '',
	capacity: '',
	logo_attachment_id: 0,
	logo: null,
	revision: '0'.repeat( 64 ),
	...extra,
} );

const roots = [];

async function render( element ) {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	roots.push( root );
	await act( async () => root.render( element ) );
	return container;
}

const renderTab = ( doc ) =>
	render(
		<ProfileTab
			profile={ doc }
			baseline={ doc }
			setProfile={ jest.fn() }
			onSave={ jest.fn() }
			saving={ false }
			status={ null }
		/>
	);

const logo = {
	url: 'https://events.extrachill.com/logo.png',
	alt: 'Lo-Fi logo',
};
const withLogo = profile( { logo_attachment_id: 81, logo } );
const renderApp = ( doc, docsUrls ) => {
	apiFetch.mockResolvedValueOnce( doc );
	return render(
		<VenueSettingsApp
			context={ {
				selected_venue: {
					id: doc.term_id,
					name: doc.name,
					can_access: true,
				},
				docs_urls: docsUrls,
				venues: [],
				user: {},
			} }
		/>
	);
};

const button = ( container, label ) =>
	[ ...container.querySelectorAll( 'button' ) ].find(
		( item ) => item.textContent.trim() === label
	);

const selectLogo = ( container, file ) => {
	const input = container.querySelector( 'input[type="file"]' );
	Object.defineProperty( input, 'files', { value: [ file ] } );
	input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
};

const updateRequest = ( doc, attachmentId ) => ( {
	path: '/wp-abilities/v1/abilities/extrachill/update-venue-profile/run',
	method: 'POST',
	data: {
		input: {
			venue_term_id: doc.term_id,
			expected_revision: doc.revision,
			profile: { logo_attachment_id: attachmentId },
		},
	},
} );

describe( 'venue profile tab', () => {
	beforeAll( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
	} );
	afterAll( () => {
		delete global.IS_REACT_ACT_ENVIRONMENT;
	} );
	beforeEach( () => {
		document.body.innerHTML = '';
		apiFetch.mockReset();
	} );

	it( 'renders the tracked venue guide from the settings context', async () => {
		const url = 'https://docs.test/events-calendar/managing-a-venue';
		const container = await renderApp( profile(), {
			managing_a_venue: url,
		} );
		const link = container.querySelector(
			'a[data-ec-track="docs-help-managing-a-venue"]'
		);
		expect( link?.href ).toBe( url );
		expect( link?.textContent ).toBe( 'How does this work?' );
	} );
	afterEach( async () => {
		await act( async () =>
			roots.splice( 0 ).forEach( ( root ) => root.unmount() )
		);
	} );

	it( 'offers upload without a logo and replace/remove with a preview', async () => {
		const empty = await renderTab( profile() );
		expect( button( empty, 'Upload logo' ) ).toBeDefined();
		expect( button( empty, 'Remove logo' ) ).toBeUndefined();
		expect( empty.querySelector( 'img' ) ).toBeNull();
		const assigned = await renderTab( withLogo );
		expect( assigned.querySelector( 'img' ).src ).toBe( logo.url );
		expect( assigned.querySelector( 'img' ).alt ).toBe( logo.alt );
		expect( button( assigned, 'Replace logo' ) ).toBeDefined();
		expect( button( assigned, 'Remove logo' ) ).toBeDefined();
	} );

	it( 'uploads the file before saving the attachment ID with the loaded revision', async () => {
		const doc = profile();
		const container = await renderApp( doc );
		let finishUpload;
		apiFetch
			.mockImplementationOnce(
				() =>
					new Promise( ( resolve ) => {
						finishUpload = resolve;
					} )
			)
			.mockResolvedValueOnce( { profile: withLogo } );
		const file = new File( [ 'logo' ], 'logo.png', { type: 'image/png' } );
		await act( async () => selectLogo( container, file ) );
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe(
			'Uploading logo...'
		);
		expect( button( container, 'Upload logo' ).disabled ).toBe( true );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		const [ , [ upload ] ] = apiFetch.mock.calls;
		expect( upload ).toEqual( {
			path: '/extrachill/v1/media',
			method: 'POST',
			body: expect.any( FormData ),
		} );
		expect( upload.body.get( 'context' ) ).toBe( 'venue_logo' );
		expect( upload.body.get( 'target_id' ) ).toBe( String( doc.term_id ) );
		expect( upload.body.get( 'file' ) ).toBe( file );
		await act( async () => finishUpload( { attachment_id: 81 } ) );
		expect( apiFetch ).toHaveBeenNthCalledWith(
			3,
			updateRequest( doc, 81 )
		);
		expect( container.querySelector( 'img' ).src ).toBe( logo.url );
	} );

	it( 'clears the logo without a media request or committing draft text', async () => {
		const container = await renderApp( withLogo );
		const name = container.querySelector( '#venue-profile-name' );
		await act( async () => {
			Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set.call( name, 'Draft venue name' );
			name.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		const cleared = profile( { revision: '1'.repeat( 64 ) } );
		apiFetch.mockResolvedValueOnce( { profile: cleared } );
		await act( async () => button( container, 'Remove logo' ).click() );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch ).toHaveBeenLastCalledWith(
			updateRequest( withLogo, 0 )
		);
		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( name.value ).toBe( 'Draft venue name' );
		apiFetch.mockResolvedValueOnce( {
			profile: { ...cleared, name: name.value },
		} );
		await act( async () => button( container, 'Save profile' ).click() );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			...updateRequest( cleared, 0 ),
			data: {
				input: {
					venue_term_id: cleared.term_id,
					expected_revision: cleared.revision,
					profile: { name: 'Draft venue name' },
				},
			},
		} );
	} );

	it( 'shows upload errors without attempting to save the profile', async () => {
		const container = await renderApp( profile() );
		apiFetch.mockRejectedValueOnce( {
			message: 'File exceeds the upload limit.',
		} );
		await act( async () =>
			selectLogo( container, new File( [], 'logo.png' ) )
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
			'File exceeds the upload limit.'
		);
		expect( button( container, 'Upload logo' ).disabled ).toBe( false );
	} );

	it( 'keeps the current preview and asks to reload on revision conflict', async () => {
		const container = await renderApp( withLogo );
		apiFetch
			.mockResolvedValueOnce( { attachment_id: 82 } )
			.mockRejectedValueOnce( {
				message: 'Profile changed.',
				data: { status: 409 },
			} );
		await act( async () =>
			selectLogo( container, new File( [], 'replacement.png' ) )
		);
		expect( apiFetch ).toHaveBeenLastCalledWith(
			updateRequest( withLogo, 82 )
		);
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe(
			'Profile changed. Reload before saving again.'
		);
		expect( container.querySelector( 'img' ).src ).toBe( logo.url );
	} );

	it( 'diffs the attachment ID but not its read-only preview or revision', () => {
		const baseline = profile();
		const projection = { ...baseline, logo, revision: 'new' };
		expect( hasProfileChanges( projection, baseline ) ).toBe( false );
		expect(
			profileChanges(
				{ ...projection, logo_attachment_id: 81 },
				baseline
			)
		).toEqual( { logo_attachment_id: 81 } );
	} );

	it( 'renders the Instagram handle the canonical profile carries', async () => {
		const container = await renderTab(
			profile( { instagram: 'lofibrewing' } )
		);

		expect(
			container.querySelector( '#venue-profile-instagram' ).value
		).toBe( 'lofibrewing' );
	} );

	it( 'omits the Instagram field when the profile does not carry it', async () => {
		const container = await renderTab( profile() );

		expect( container.querySelector( '#venue-profile-instagram' ) ).toBe(
			null
		);
		expect(
			visibleProfileFields( profile() ).map( ( [ key ] ) => key )
		).not.toContain( 'instagram' );
	} );

	it( 'sends only a changed Instagram handle as a profile change', () => {
		const baseline = profile( { instagram: 'lofibrewing' } );

		expect(
			profileChanges(
				{ ...baseline, instagram: '@lofi.brewing' },
				baseline
			)
		).toEqual( { instagram: '@lofi.brewing' } );
	} );
} );

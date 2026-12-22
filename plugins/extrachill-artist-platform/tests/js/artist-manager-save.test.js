import { act } from 'react';
import { buildArtistPayload, genreLimitError, unrecognizedGenresMessage } from '../../src/blocks/artist-manager/artist-payload';
import { getArtist, updateArtist } from '../../src/blocks/shared/api/client';

jest.mock( '../../src/blocks/shared/api/client', () => ( {
	getArtist: jest.fn(),
	updateArtist: jest.fn(),
} ) );
jest.mock( '@wordpress/element', () => ( {
	...jest.requireActual( '@wordpress/element' ),
	render: ( ui, element ) => require( 'react-dom/client' ).createRoot( element ).render( ui ),
} ) );
jest.mock( '../../src/blocks/shared/components/ArtistSwitcher', () => () => null );
jest.mock( '@extrachill/components', () => {
	const Box = ( { children } ) => <div>{ children }</div>;
	return {
		ActionRow: Box,
		Badge: Box,
		BlockShell: Box,
		BlockShellInner: Box,
		BlockShellHeader: ( { actions } ) => <div>{ actions }</div>,
		FieldGroup: ( { label, help, children } ) => <div data-field={ label }>{ children }<p>{ help }</p></div>,
		ImagePreview: () => null,
		InlineStatus: ( { tone, children } ) => <p data-tone={ tone }>{ children }</p>,
		MediaField: () => null,
		Panel: Box,
		PanelHeader: Box,
		ResponsiveTabs: ( { active, renderPanel } ) => <div>{ renderPanel( active ) }</div>,
	};
} );

const form = { name: 'Band', bio: 'Bio', genres: 'Rock, , Jazz', performerKind: 'music', profileImageId: null, headerImageId: null };

test( 'sends 0 for absent images and integers for present ones', () => {
	expect( buildArtistPayload( form ) ).toEqual( {
		name: 'Band', bio: 'Bio', genres: [ 'Rock', 'Jazz' ], performer_kind: 'music', profile_image_id: 0, header_image_id: 0,
	} );
	expect( buildArtistPayload( { ...form, profileImageId: 12, headerImageId: '34' } ) ).toMatchObject( { profile_image_id: 12, header_image_id: 34 } );
} );

test( 'limits genres to three and names unrecognized ones', () => {
	expect( genreLimitError( 'Folk/Americana, Soul/Funk, Rock,' ) ).toBe( '' );
	expect( genreLimitError( 'Rock, Jazz, Pop, Blues' ) ).toContain( 'up to three' );
	expect( unrecognizedGenresMessage( [], [ 'Rock' ] ) ).toBe( '' );
	expect( unrecognizedGenresMessage( [ 'Shoegaze' ], [ 'Rock', 'Jazz' ] ) ).toBe( 'Genres not recognized, so not saved: Shoegaze. Choose from: Rock, Jazz.' );
} );

describe( 'manager form', () => {
	const artist = { id: 7, name: 'Band', bio: 'Old bio', genre_labels: [ 'Rock' ] };
	const field = ( label ) => document.querySelector( `[data-field="${ label }"] input, [data-field="${ label }"] textarea` );
	const saveButton = () => document.querySelector( '.button-primary' );
	const saveStatus = () => saveButton().previousElementSibling;
	const type = ( label, value ) => act( () => {
		const element = field( label );
		Object.getOwnPropertyDescriptor( Object.getPrototypeOf( element ), 'value' ).set.call( element, value );
		element.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
	const save = () => act( async () => saveButton().click() );

	beforeAll( async () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		document.body.innerHTML = '<div id="ec-artist-manager-root"></div>';
		window.ecArtistManagerConfig = { userArtists: [ { id: 7, name: 'Band' } ], selectedId: 7, genreOptions: [ 'Rock', 'Jazz' ] };
		getArtist.mockResolvedValue( artist );
		await act( async () => {
			require( '../../src/blocks/artist-manager/view' );
		} );
	} );
	beforeEach( () => updateArtist.mockReset() );

	test( 'blocks a fourth genre before the request', async () => {
		type( 'Genre', 'Rock, Jazz, Pop, Blues' );
		await save();
		expect( updateArtist ).not.toHaveBeenCalled();
		expect( saveStatus().textContent ).toContain( 'up to three' );
		expect( field( 'Genre' ).value ).toBe( 'Rock, Jazz, Pop, Blues' );
	} );

	test( 'shows a rejected save beside the button and keeps typed values', async () => {
		updateArtist.mockRejectedValue( new Error( 'Artist not found.' ) );
		type( 'Artist Bio', 'New bio' );
		type( 'Genre', 'Jazz' );
		await save();
		expect( saveStatus().querySelector( '[data-tone="error"]' ).textContent ).toBe( 'Artist not found.' );
		expect( field( 'Artist Bio' ).value ).toBe( 'New bio' );
		expect( field( 'Genre' ).value ).toBe( 'Jazz' );
	} );

	test( 'names genres the save did not recognize', async () => {
		updateArtist.mockResolvedValue( { ...artist, unrecognized_genres: [ 'Shoegaze' ] } );
		type( 'Genre', 'Rock, Shoegaze' );
		await save();
		expect( updateArtist ).toHaveBeenCalledWith( 7, expect.objectContaining( { genres: [ 'Rock', 'Shoegaze' ], header_image_id: 0 } ) );
		expect( saveStatus().querySelector( '[data-tone="warning"]' ).textContent ).toContain( 'Shoegaze' );
		expect( saveStatus().querySelector( '[data-tone="error"]' ) ).toBeNull();
	} );
} );

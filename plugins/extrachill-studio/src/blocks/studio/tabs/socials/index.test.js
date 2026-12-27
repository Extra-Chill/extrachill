/* global describe, it, expect, jest, beforeEach, afterEach */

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
import { studioClient } from '../../app/client';
import SocialsPane from './index';

jest.mock( '../../app/client', () => ( {
	studioClient: { socials: { getPlatforms: jest.fn() } },
} ) );

jest.mock(
	'@extrachill/components',
	() => ( {
		InlineStatus: ( { children } ) => <p>{ children }</p>,
		Panel: ( { children } ) => <section>{ children }</section>,
		PanelHeader: ( { title, description } ) => (
			<>
				{ title }
				<p>{ description }</p>
			</>
		),
	} ),
	{ virtual: true }
);

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const accessNote =
	"Socials is where we post to Extra Chill's social media accounts. Access is given person by person. To ask for it, contact Chris Huber or Chris Gardner.";

describe( 'Socials pane', () => {
	let container;
	let root;

	beforeEach( () => {
		studioClient.socials.getPlatforms.mockReset();
		container = globalThis.document.createElement( 'div' );
		root = createRoot( container );
	} );

	afterEach( () => act( () => root.unmount() ) );

	it( 'shows only the access note and does not request platforms without access', async () => {
		await act( async () =>
			root.render(
				<SocialsPane context={ { canBrandSocials: false } } />
			)
		);

		expect( container.querySelector( 'h2' ).textContent ).toBe( 'Socials' );
		expect( container.textContent ).toBe( 'Socials' + accessNote );
		expect( studioClient.socials.getPlatforms ).not.toHaveBeenCalled();
	} );

	it( 'loads platforms with access', async () => {
		studioClient.socials.getPlatforms.mockResolvedValue( {
			platforms: [],
		} );
		await act( async () =>
			root.render( <SocialsPane context={ { canBrandSocials: true } } /> )
		);

		expect( studioClient.socials.getPlatforms ).toHaveBeenCalledTimes( 1 );
		expect( container.textContent ).toContain(
			'No social platforms are connected yet.'
		);
		expect( container.textContent ).not.toContain( accessNote );
	} );
} );

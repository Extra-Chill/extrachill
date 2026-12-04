/* global beforeAll, beforeEach, describe, expect, it, jest */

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
import { TeamTab, hasAccessSwitch } from './team-tab';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

jest.mock(
	'@extrachill/components',
	() => {
		const React = require( 'react' );
		const Wrapper = ( { children } ) =>
			React.createElement( 'div', null, children );
		return {
			ActionRow: Wrapper,
			Badge: Wrapper,
			FieldGroup: ( { label, children } ) =>
				React.createElement( 'label', null, label, children ),
			Grid: Wrapper,
			InlineStatus: Wrapper,
			Panel: Wrapper,
			PanelHeader: ( { title, description } ) =>
				React.createElement( 'header', null, title, ' ', description ),
		};
	},
	{ virtual: true }
);

beforeAll( () => {
	global.IS_REACT_ACT_ENVIRONMENT = true;
} );

beforeEach( () => {
	apiFetch.mockReset();
} );

const members = [
	{
		id: 1,
		user_id: 2,
		display_name: 'Owner',
		is_owner: true,
		status: 'active',
		version: 1,
	},
	{
		id: 2,
		user_id: 3,
		display_name: 'Door',
		is_owner: false,
		status: 'active',
		version: 4,
	},
	{
		id: 3,
		user_id: 4,
		display_name: 'Bar',
		is_owner: false,
		status: 'paused',
		version: 7,
	},
	{
		id: 4,
		user_id: 5,
		display_name: 'Gone',
		is_owner: false,
		status: 'revoked',
		version: 2,
	},
];

const render = async ( props ) => {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	await act( async () =>
		root.render(
			<TeamTab
				venueId={ 55 }
				members={ members }
				invitations={ [] }
				onRefresh={ async () => {} }
				currentUserId={ 2 }
				{ ...props }
			/>
		)
	);
	return { container, root };
};

describe( 'TeamTab access switch', () => {
	it( 'only offers the switch to other non-owner active or paused members', () => {
		expect( hasAccessSwitch( members[ 0 ], 9 ) ).toBe( false );
		expect( hasAccessSwitch( members[ 1 ], 9 ) ).toBe( true );
		expect( hasAccessSwitch( members[ 2 ], 9 ) ).toBe( true );
		expect( hasAccessSwitch( members[ 3 ], 9 ) ).toBe( false );
		expect( hasAccessSwitch( members[ 1 ], 3 ) ).toBe( false );
	} );

	it( 'renders on and off switches and sends the versioned access change', async () => {
		apiFetch.mockResolvedValue( {} );
		const { container, root } = await render();
		const switches = container.querySelectorAll( 'input[role="switch"]' );
		expect( switches ).toHaveLength( 2 );
		expect( switches[ 0 ].checked ).toBe( true );
		expect( switches[ 1 ].checked ).toBe( false );
		expect( container.textContent ).toContain( 'access off' );

		await act( async () => switches[ 1 ].click() );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp-abilities/v1/abilities/extrachill/set-venue-membership-access/run',
			method: 'POST',
			data: {
				input: {
					venue_term_id: 55,
					user_id: 4,
					enabled: true,
					expected_version: 7,
				},
			},
		} );
		await act( async () => root.unmount() );
	} );
} );

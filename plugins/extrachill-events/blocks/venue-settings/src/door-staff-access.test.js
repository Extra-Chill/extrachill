/* global afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, jest */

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
import { runAbility } from './api';
import { defaultVenueTabs } from './tabs';
import { VenueSettingsApp } from './view';

jest.mock( './api', () => ( {
	runAbility: jest.fn(),
	uploadVenueLogo: jest.fn(),
	errorDetails: ( error ) => ( {
		message: error?.message || 'Request failed.',
	} ),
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
			DataTable: Wrapper,
			FieldGroup: Wrapper,
			Grid: Wrapper,
			InlineStatus: Wrapper,
			Panel: Wrapper,
			PanelHeader: ( { title } ) =>
				React.createElement( 'h2', null, title ),
			ResponsiveTabs: ( { tabs, active, renderPanel } ) =>
				React.createElement(
					'div',
					null,
					React.createElement(
						'nav',
						null,
						tabs.map( ( tab ) =>
							React.createElement(
								'span',
								{ key: tab.id, 'data-tab': tab.id },
								tab.label
							)
						)
					),
					React.createElement(
						'section',
						{ 'data-panel': active },
						renderPanel( active )
					)
				),
		};
	},
	{ virtual: true }
);

const venue = ( permissions ) => ( {
	id: 2,
	name: 'Royal',
	status: 'active',
	is_owner: false,
	can_access: false,
	can_manage: false,
	can_work_door: false,
	...permissions,
} );

const tonight = {
	event_id: 77,
	title: 'Tonight',
	start: '2027-01-14 20:00:00',
	start_date: '2027-01-14',
	start_time: '20:00',
	door_time: '',
	is_today: true,
	guest_list_enabled: true,
	on_list: 10,
	checked_in: 1,
	door_url: 'https://events.test/events/tonight/guest-list/',
};

const tabIds = ( container ) =>
	[ ...container.querySelectorAll( '[data-tab]' ) ].map(
		( item ) => item.dataset.tab
	);

describe( 'Venue Settings for door staff', () => {
	let container;
	let root;
	beforeAll( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
	} );
	afterAll( () => {
		delete global.IS_REACT_ACT_ENVIRONMENT;
	} );
	beforeEach( () => {
		runAbility.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );
	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	const mount = async ( selected ) => {
		await act( async () =>
			root.render(
				<VenueSettingsApp
					context={ {
						selected_venue: selected,
						venues: [ selected ],
						claim_venues: [ { id: 2, name: 'Royal' } ],
						user: { id: 9, is_admin: false },
						route_url: 'https://events.test/venue-settings',
					} }
				/>
			)
		);
		await act( async () => {} );
	};

	it( 'gives door-only members the Door tab and nothing else', () => {
		expect( defaultVenueTabs( false, false, true ) ).toEqual( [
			{ id: 'door', label: 'Door' },
		] );
		expect( defaultVenueTabs( false, false, false ) ).toEqual( [] );
		expect(
			defaultVenueTabs( true, true, true ).filter(
				( tab ) => tab.id === 'door'
			)
		).toHaveLength( 1 );
	} );

	it( 'opens tonight’s door list without settings, team or finances', async () => {
		runAbility.mockResolvedValue( { venue_id: 2, shows: [ tonight ] } );
		await mount( venue( { can_work_door: true } ) );

		expect( tabIds( container ) ).toEqual( [ 'door' ] );
		expect(
			container
				.querySelector( '[data-door-show] a' )
				.getAttribute( 'href' )
		).toBe( tonight.door_url );
		expect( runAbility.mock.calls.map( ( [ name ] ) => name ) ).toEqual( [
			'extrachill/list-venue-door-shows',
		] );
		expect( container.textContent ).not.toContain( 'Claim your venue' );
	} );

	it( 'shows the claim form to members who cannot work the door', async () => {
		await mount( venue() );

		expect( tabIds( container ) ).toEqual( [] );
		expect( container.textContent ).toContain( 'Claim your venue' );
		expect( runAbility ).not.toHaveBeenCalled();
	} );
} );

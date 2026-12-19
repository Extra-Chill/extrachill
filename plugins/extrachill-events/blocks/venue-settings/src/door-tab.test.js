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
import {
	DoorTab,
	checkInSummary,
	formatTime,
	orderShows,
	showWhen,
} from './door-tab';
import { defaultVenueTabs } from './tabs';
import { runAbility } from './api';

jest.mock( './api', () => ( {
	runAbility: jest.fn(),
	errorDetails: ( error ) => ( {
		message: error?.message || 'Request failed.',
	} ),
} ) );

jest.mock(
	'@extrachill/components',
	() => {
		const React = require( 'react' );
		const Wrapper = ( { children, compact, depth, tone, ...props } ) => {
			void compact;
			void depth;
			void tone;
			return React.createElement( 'div', props, children );
		};
		return {
			Badge: ( { children } ) =>
				React.createElement( 'span', null, children ),
			InlineStatus: Wrapper,
			Panel: Wrapper,
			PanelHeader: ( { title } ) =>
				React.createElement( 'header', null, title ),
		};
	},
	{ virtual: true }
);

const show = ( overrides = {} ) => ( {
	event_id: 564326,
	title: 'SUSTO',
	start: '2027-01-14 20:00:00',
	start_date: '2027-01-14',
	start_time: '20:00',
	door_time: '',
	is_today: false,
	guest_list_enabled: true,
	on_list: 40,
	checked_in: 3,
	door_url: 'https://events.test/events/susto/guest-list/',
	...overrides,
} );

const flush = () => act( async () => {} );

describe( 'DoorTab', () => {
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

	const mount = async ( docsUrl ) => {
		await act( async () =>
			root.render(
				<DoorTab
					venue={ { id: 2, name: 'Royal' } }
					docsUrl={ docsUrl }
				/>
			)
		);
		await flush();
	};
	const rows = () => [ ...container.querySelectorAll( '[data-door-show]' ) ];

	it( 'is the first tab for venue team members', () => {
		expect( defaultVenueTabs( true, true )[ 0 ] ).toEqual( {
			id: 'door',
			label: 'Door',
		} );
		expect( defaultVenueTabs( true, false )[ 0 ].id ).toBe( 'door' );
		expect(
			defaultVenueTabs( false, true ).map( ( tab ) => tab.id )
		).toEqual( [ 'team' ] );
	} );

	it( 'words dates and counts plainly', () => {
		expect( formatTime( '20:00' ) ).toBe( '8:00 PM' );
		expect( formatTime( '00:30' ) ).toBe( '12:30 AM' );
		expect( showWhen( show( { door_time: '19:00' } ) ) ).toBe(
			'Thu, Jan 14 · 8:00 PM · Doors 7:00 PM'
		);
		expect( showWhen( show() ) ).toBe( 'Thu, Jan 14 · 8:00 PM' );
		expect( checkInSummary( show() ) ).toBe( '3 of 40 checked in' );
	} );

	it( 'loads the venue shows and renders one row per show with a Check in link', async () => {
		runAbility.mockResolvedValue( {
			shows: [
				show(),
				show( {
					event_id: 7,
					title: 'Off Night',
					guest_list_enabled: false,
					on_list: 0,
					checked_in: 0,
					door_url:
						'https://events.test/events/off-night/guest-list/',
				} ),
			],
		} );
		await mount();

		expect( runAbility ).toHaveBeenCalledWith(
			'extrachill/list-venue-door-shows',
			{ venue_id: 2 }
		);
		expect( container.querySelector( 'table' ) ).toBeNull();
		expect( rows() ).toHaveLength( 2 );
		expect( rows()[ 0 ].textContent ).toContain( 'SUSTO' );
		expect( rows()[ 0 ].textContent ).toContain( '3 of 40 checked in' );
		const links = rows().map( ( row ) => row.querySelector( 'a' ) );
		expect( links.map( ( link ) => link.textContent ) ).toEqual( [
			'Check in',
			'Check in',
		] );
		expect( links[ 0 ].getAttribute( 'href' ) ).toBe(
			'https://events.test/events/susto/guest-list/'
		);
		// Guest list off still links to the host screen, where it is turned on.
		expect( links[ 1 ].getAttribute( 'href' ) ).toBe(
			'https://events.test/events/off-night/guest-list/'
		);
		expect( rows()[ 1 ].textContent ).toContain( 'Guest list off' );
		expect( links[ 0 ].className ).toContain( 'button-large' );
	} );

	it( 'pins tonight on top with a Tonight label', async () => {
		runAbility.mockResolvedValue( {
			shows: [
				show( {
					event_id: 1,
					title: 'Next Week',
					start: '2027-01-20 20:00:00',
				} ),
				show( {
					event_id: 2,
					title: 'Tonight Show',
					is_today: true,
					start: '2027-01-14 21:00:00',
				} ),
			],
		} );
		await mount();

		expect( rows()[ 0 ].textContent ).toContain( 'Tonight Show' );
		expect( rows()[ 0 ].textContent ).toContain( 'Tonight' );
		expect( rows()[ 1 ].textContent ).not.toContain( 'Tonight' );
		expect( rows()[ 0 ].querySelector( 'a' ).className ).toContain(
			'button-success'
		);
	} );

	it( 'orders tonight first, then soonest', () => {
		expect(
			orderShows( [
				show( { event_id: 3, start: '2027-01-16 20:00:00' } ),
				show( { event_id: 2, start: '2027-01-15 20:00:00' } ),
				show( {
					event_id: 1,
					start: '2027-01-14 23:00:00',
					is_today: true,
				} ),
			] ).map( ( item ) => item.event_id )
		).toEqual( [ 1, 2, 3 ] );
	} );

	it( 'renders the tracked door guide even when there are no shows', async () => {
		const docsUrl = 'https://docs.test/events-calendar/working-the-door';
		runAbility.mockResolvedValue( { shows: [] } );
		await mount( docsUrl );

		const link = container.querySelector(
			'a[data-ec-track="docs-help-working-the-door-venue"]'
		);
		expect( link?.href ).toBe( docsUrl );
		expect( link?.textContent ).toBe( 'How does this work?' );
	} );

	it( 'shows an empty state when there are no shows in the window', async () => {
		runAbility.mockResolvedValue( { shows: [] } );
		await mount();
		expect( rows() ).toHaveLength( 0 );
		expect(
			container.querySelector( '.notice-info' ).textContent
		).toContain( 'No shows at this venue in the next two weeks.' );
	} );

	it( 'shows the permission error for non-members', async () => {
		runAbility.mockRejectedValue( {
			message: "Only this venue's team can see its door list.",
		} );
		await mount();
		expect( container.textContent ).toContain(
			"Only this venue's team can see its door list."
		);
		expect( container.querySelector( '.notice-info' ) ).toBeNull();
	} );
} );

import { createRoot } from '@wordpress/element';
// React is supplied by the WordPress test runtime rather than bundled here.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';

jest.mock( '../../src/abilities', () => {
	const execute = jest.fn();
	return {
		executeAbility: execute,
		mockExecute: execute,
	};
} );
jest.mock( '@extrachill/components', () => ( {
	BlockShell: ( { children }: { children: React.ReactNode } ) => (
		<div>{ children }</div>
	),
	BlockShellInner: ( { children }: { children: React.ReactNode } ) => (
		<div>{ children }</div>
	),
	BlockShellHeader: ( { title }: { title: string } ) => <h1>{ title }</h1>,
	Panel: ( { children }: { children: React.ReactNode } ) => (
		<div>{ children }</div>
	),
	PanelHeader: ( { children }: { children: React.ReactNode } ) => (
		<div>{ children }</div>
	),
	ActionRow: ( { children }: { children: React.ReactNode } ) => (
		<div>{ children }</div>
	),
	FieldGroup: ( { children }: { children: React.ReactNode } ) => (
		<div>{ children }</div>
	),
	ResponsiveTabs: ( {
		active,
		onChange,
		renderPanel,
	}: {
		active: string;
		onChange: ( id: string ) => void;
		renderPanel: ( id: string ) => React.ReactNode;
	} ) => (
		<div>
			<button onClick={ () => onChange( 'artist-platform' ) }>
				Artist Platform
			</button>
			{ renderPanel( active ) }
		</div>
	),
} ) );
jest.mock( '@wordpress/components', () => ( {
	ComboboxControl: () => <div />,
} ) );
jest.mock( '@extrachill/components/styles/components.scss', () => ( {} ) );

import { UserSettingsApp } from '../../src/blocks/user-settings/view';
import type { UserSettings } from '../../src/types/users';

const { mockExecute } = jest.requireMock( '../../src/abilities' ) as {
	mockExecute: jest.Mock;
};

const settings: UserSettings = {
	user_id: 7,
	first_name: 'Chris',
	last_name: 'Huber',
	display_name: 'Chubes',
	display_name_options: [ 'Chubes' ],
	email: 'chris@example.com',
	pending_email: null,
	local_scene: null,
	local_scene_visibility: 'public',
	concert_history_visibility: 'public',
	event_attendance_visibility: 'public',
};

async function renderSettings( {
	profileFails = false,
	updateFails = false,
	pendingArtistAccess = false,
}: {
	profileFails?: boolean;
	updateFails?: boolean;
	pendingArtistAccess?: boolean;
} = {} ) {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	mockExecute.mockImplementation( ( ability: string ) => {
		if ( ability === 'extrachill/get-user-settings' ) {
			return Promise.resolve( settings );
		}
		if ( ability === 'extrachill/get-user-profile' ) {
			if ( profileFails ) {
				return Promise.reject( new Error( 'Profile unavailable' ) );
			}
			return Promise.resolve( {
				artist_access: pendingArtistAccess
					? {
							status: 'pending',
							type: '',
							request_type: 'professional',
						}
					: { status: 'none', type: '' },
			} );
		}
		if ( ability === 'extrachill/request-artist-access' ) {
			return Promise.resolve( { success: true, type: 'professional' } );
		}
		if ( ability === 'extrachill/update-user-settings' && updateFails ) {
			return Promise.reject( new Error( 'Settings update failed' ) );
		}
		return Promise.resolve( settings );
	} );

	await act( async () => {
		root.render(
			<UserSettingsApp
				artistSiteUrl="https://artist.example.com"
				hasArtists={ false }
				userId={ 7 }
			/>
		);
	} );

	expect( mockExecute ).toHaveBeenCalledWith(
		'extrachill/get-user-settings'
	);
	return { container, root };
}

describe( 'account settings', () => {
	beforeAll( () => {
		(
			globalThis as typeof globalThis & {
				IS_REACT_ACT_ENVIRONMENT: boolean;
			}
		 ).IS_REACT_ACT_ENVIRONMENT = true;
	} );

	afterEach( () => {
		mockExecute.mockReset();
		document.body.innerHTML = '';
	} );

	it( 'lets a member with a legacy request enable access and open the creator', async () => {
		const { container, root } = await renderSettings( {
			pendingArtistAccess: true,
		} );
		const button = ( label: string ) =>
			Array.from( container.querySelectorAll( 'button' ) ).find(
				( element ) => element.textContent === label
			);

		await act( async () => button( 'Artist Platform' )?.click() );
		expect( container.textContent ).not.toMatch( /pending|review/i );
		await act( async () => button( 'Enable Access' )?.click() );

		expect( mockExecute ).toHaveBeenCalledWith(
			'extrachill/request-artist-access',
			{ type: 'professional' }
		);
		expect( container.textContent ).toContain(
			'Artist Platform access is on.'
		);
		expect(
			container.querySelector(
				'a[href="https://artist.example.com/create-artist"]'
			)?.textContent
		).toBe( 'Create Artist Profile' );
		await act( async () => root.unmount() );
	} );

	it( 'loads both independent visibility controls', async () => {
		const { container, root } = await renderSettings();
		const history = container.querySelector< HTMLInputElement >(
			'#ec-concert-history-visibility'
		);
		const attendance = container.querySelector< HTMLInputElement >(
			'#ec-event-attendance-visibility'
		);

		expect( history?.checked ).toBe( true );
		expect( attendance?.checked ).toBe( true );
		expect( history?.getAttribute( 'aria-describedby' ) ).toBe(
			'ec-concert-history-visibility-help'
		);
		expect( attendance?.getAttribute( 'aria-describedby' ) ).toBe(
			'ec-event-attendance-visibility-help'
		);
		expect(
			container.querySelector( '#ec-concert-history-visibility-help' )
		).not.toBeNull();
		expect(
			container.querySelector( '#ec-event-attendance-visibility-help' )
		).not.toBeNull();
		expect( container.textContent ).toContain(
			'Show my concert history publicly'
		);
		expect( container.textContent ).toContain(
			'Show me in event attendee lists'
		);
		expect( mockExecute ).toHaveBeenCalledWith(
			'extrachill/get-user-settings'
		);

		act( () => root.unmount() );
	} );

	it( 'loads privacy settings when the optional profile request fails', async () => {
		const { container, root } = await renderSettings( {
			profileFails: true,
		} );

		expect(
			container.querySelector( '#ec-concert-history-visibility' )
		).not.toBeNull();
		expect( container.textContent ).not.toContain( 'Profile unavailable' );

		act( () => root.unmount() );
	} );

	it.each( [
		[ 'history', '#ec-concert-history-visibility', 'private', 'public' ],
		[
			'attendance',
			'#ec-event-attendance-visibility',
			'public',
			'private',
		],
	] )(
		'saves the %s toggle without changing the other setting',
		async ( _label, selector, historyValue, attendanceValue ) => {
			const { container, root } = await renderSettings();
			const toggle =
				container.querySelector< HTMLInputElement >( selector );
			const save = Array.from(
				container.querySelectorAll( 'button' )
			).find(
				( button ) => button.textContent === 'Save Account Details'
			);

			act( () => toggle?.click() );
			await act( async () => save?.click() );

			expect( mockExecute ).toHaveBeenLastCalledWith(
				'extrachill/update-user-settings',
				expect.objectContaining( {
					concert_history_visibility: historyValue,
					event_attendance_visibility: attendanceValue,
				} )
			);
			const payload = mockExecute.mock.calls.at( -1 )?.[ 1 ];
			expect( payload ).not.toHaveProperty( 'email' );
			expect( payload ).not.toHaveProperty( 'user_id' );
			expect( payload ).not.toHaveProperty( 'local_scene' );
			const notice = container.querySelector( '[role="status"]' );
			expect( notice?.getAttribute( 'aria-live' ) ).toBe( 'polite' );
			expect( notice?.getAttribute( 'aria-atomic' ) ).toBe( 'true' );

			act( () => root.unmount() );
		}
	);

	it( 'announces a save failure as an assertive alert', async () => {
		const { container, root } = await renderSettings( {
			updateFails: true,
		} );
		const save = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) => button.textContent === 'Save Account Details'
		);

		await act( async () => save?.click() );

		const notice = container.querySelector( '[role="alert"]' );
		expect( notice?.textContent ).toContain( 'Settings update failed' );
		expect( notice?.getAttribute( 'aria-live' ) ).toBe( 'assertive' );
		expect( notice?.getAttribute( 'aria-atomic' ) ).toBe( 'true' );

		act( () => root.unmount() );
	} );
} );

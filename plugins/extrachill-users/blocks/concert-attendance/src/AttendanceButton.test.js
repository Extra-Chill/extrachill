/* global jest, describe, beforeEach, afterEach, test, expect */

/**
 * External dependencies
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import AttendanceButton from './AttendanceButton';
import useMarkAttendance from './useMarkAttendance';
import { resetLoginPrompted } from './dispatchLoginPrompted';

jest.mock( './useMarkAttendance', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

jest.mock( '@wordpress/element', () => require( 'react' ) );

// api-fetch is a WordPress script external, not an installed package.
jest.mock(
	'@wordpress/api-fetch',
	() => ( {
		__esModule: true,
		default: jest.fn( () => Promise.resolve() ),
	} ),
	{ virtual: true }
);

const props = {
	eventId: 123,
	blogId: 7,
	isLoggedIn: true,
	initialMarked: false,
	initialCount: { label: '' },
	labelDefault: 'Going',
	labelActive: 'Going',
	loginUrl: '/login',
	redirectTo: '',
	pendingIntent: true,
	intentToken: '',
};

/** Deferred promise helper for controlling exactly when mark() resolves. */
function deferred() {
	let resolve;
	const promise = new Promise( ( res ) => {
		resolve = res;
	} );
	return { promise, resolve };
}

describe( 'AttendanceButton continuation', () => {
	let container;
	let root;

	beforeEach( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		window.history.replaceState(
			{},
			'',
			'/events/test/?ec_attendance_intent=signed'
		);
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		jest.resetAllMocks();
	} );

	test( 'resumes with the idempotent marked state and reconciles server truth', async () => {
		const mark = jest.fn().mockResolvedValue( {
			marked: true,
			count: 2,
			count_label: '2 going',
		} );
		useMarkAttendance.mockReturnValue( {
			mark,
			isMarking: false,
			error: null,
		} );

		await act( async () => {
			root.render( <AttendanceButton { ...props } /> );
			await Promise.resolve();
		} );

		expect( mark ).toHaveBeenCalledTimes( 1 );
		expect( mark ).toHaveBeenCalledWith( {
			eventId: 123,
			blogId: 7,
			marked: true,
			source: 'intent',
		} );
		expect(
			container.querySelector( 'button' ).getAttribute( 'aria-pressed' )
		).toBe( 'true' );
		expect(
			container.querySelector( '.ec-attendance__count' ).textContent
		).toBe( '2 going' );
		expect( container.querySelector( '[role="status"]' ).textContent ).toBe(
			'Attendance saved.'
		);
		expect( window.location.search ).toBe( '' );
		expect( document.activeElement ).toBe(
			container.querySelector( 'button' )
		);
	} );

	test( 'resumes a verified partner continuation with attribution', async () => {
		window.history.replaceState(
			{},
			'',
			'/events/test/?ec_rsvp=1&ec_attendance_intent=signed'
		);
		const mark = jest.fn().mockResolvedValue( { marked: true, count: 1 } );
		useMarkAttendance.mockReturnValue( { mark, isMarking: false } );

		await act( async () => {
			root.render(
				<AttendanceButton { ...props } analyticsContext="partner_rsvp" />
			);
		} );

		expect( mark ).toHaveBeenCalledTimes( 1 );
		expect( mark ).toHaveBeenCalledWith( {
			eventId: 123,
			blogId: 7,
			marked: true,
			source: 'intent',
			analyticsContext: 'partner_rsvp',
		} );
		expect( window.location.search ).toBe( '?ec_rsvp=1' );
	} );

	test( 'dispatches ec:attendance-changed once the resumed intent resolves', async () => {
		const mark = jest.fn().mockResolvedValue( {
			marked: true,
			count: 2,
			count_label: '2 going',
		} );
		useMarkAttendance.mockReturnValue( {
			mark,
			isMarking: false,
			error: null,
		} );

		const listener = jest.fn();
		document.addEventListener( 'ec:attendance-changed', listener );

		await act( async () => {
			root.render( <AttendanceButton { ...props } /> );
			await Promise.resolve();
		} );

		document.removeEventListener( 'ec:attendance-changed', listener );

		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( listener.mock.calls[ 0 ][ 0 ].detail ).toEqual( {
			eventId: 123,
			blogId: 7,
			marked: true,
			firstMark: false,
		} );
	} );
} );

const setVisibility = ( value ) => {
	jest.spyOn( document, 'visibilityState', 'get' ).mockReturnValue( value );
};

const changeVisibility = ( value ) => {
	act( () => {
		setVisibility( value );
		document.dispatchEvent( new Event( 'visibilitychange' ) );
	} );
};

const showPage = ( persisted ) => {
	act( () => {
		window.dispatchEvent(
			new window.PageTransitionEvent( 'pageshow', { persisted } )
		);
	} );
};

describe( 'AttendanceButton click', () => {
	let container;
	let root;

	beforeEach( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		window.history.replaceState( {}, '', '/events/test/' );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		jest.restoreAllMocks();
		jest.resetAllMocks();
	} );

	const clickProps = { ...props, pendingIntent: false };

	test( 'a bare partner RSVP landing focuses Going but does not mark until clicked', async () => {
		window.history.replaceState( {}, '', '/events/test/?ec_rsvp=1' );
		const mark = jest.fn().mockResolvedValue( { marked: true, count: 1 } );
		useMarkAttendance.mockReturnValue( { mark, isMarking: false } );

		await act( async () => {
			root.render(
				<AttendanceButton
					{ ...clickProps }
					primary
					focusOnMount
					analyticsContext="partner_rsvp"
				/>
			);
		} );

		const button = container.querySelector( 'button' );
		expect( document.activeElement ).toBe( button );
		expect( button.classList.contains( 'button-primary' ) ).toBe( true );
		expect( mark ).not.toHaveBeenCalled();

		await act( async () => button.click() );
		expect( mark ).toHaveBeenCalledTimes( 1 );
		expect( mark ).toHaveBeenCalledWith( {
			eventId: 123,
			blogId: 7,
			marked: true,
			analyticsContext: 'partner_rsvp',
		} );
	} );

	test( 'dispatches ec:attendance-changed with the server-reconciled marked state after a click', async () => {
		const mark = jest.fn().mockResolvedValue( {
			marked: true,
			count: 1,
			count_label: '1 going',
		} );
		useMarkAttendance.mockReturnValue( {
			mark,
			isMarking: false,
			error: null,
		} );

		const listener = jest.fn();
		document.addEventListener( 'ec:attendance-changed', listener );

		await act( async () => {
			root.render( <AttendanceButton { ...clickProps } /> );
		} );

		const button = container.querySelector( 'button' );
		expect( button.classList.contains( 'button-tertiary' ) ).toBe( true );

		await act( async () => {
			button.click();
			await Promise.resolve();
		} );

		document.removeEventListener( 'ec:attendance-changed', listener );

		expect( button.classList.contains( 'button-secondary' ) ).toBe( true );
		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( listener.mock.calls[ 0 ][ 0 ].detail ).toEqual( {
			eventId: 123,
			blogId: 7,
			marked: true,
			firstMark: false,
		} );
	} );

	test( 'does not dispatch until a slow mark request actually resolves — the exact bar-wifi scenario', async () => {
		const { promise, resolve } = deferred();
		const mark = jest.fn().mockReturnValue( promise );
		useMarkAttendance.mockReturnValue( {
			mark,
			isMarking: false,
			error: null,
		} );

		const listener = jest.fn();
		document.addEventListener( 'ec:attendance-changed', listener );

		await act( async () => {
			root.render( <AttendanceButton { ...clickProps } /> );
		} );

		act( () => {
			container.querySelector( 'button' ).click();
		} );

		// The click fired the request but it has not resolved yet — no
		// event should have been dispatched. This is the guarantee that
		// replaces the old fixed 900ms/1500ms timing guess: correctness
		// does not depend on how long the request takes.
		expect( listener ).not.toHaveBeenCalled();

		await act( async () => {
			resolve( { marked: true, count: 1, count_label: '1 going' } );
			await promise;
			await Promise.resolve();
		} );

		document.removeEventListener( 'ec:attendance-changed', listener );

		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( listener.mock.calls[ 0 ][ 0 ].detail.marked ).toBe( true );
	} );

	test( 'carries marked: false on an unmark', async () => {
		const mark = jest.fn().mockResolvedValue( {
			marked: false,
			count: 0,
			count_label: '',
		} );
		useMarkAttendance.mockReturnValue( {
			mark,
			isMarking: false,
			error: null,
		} );

		const listener = jest.fn();
		document.addEventListener( 'ec:attendance-changed', listener );

		await act( async () => {
			root.render( <AttendanceButton { ...clickProps } initialMarked /> );
		} );

		await act( async () => {
			container.querySelector( 'button' ).click();
			await Promise.resolve();
		} );

		document.removeEventListener( 'ec:attendance-changed', listener );

		expect( listener.mock.calls[ 0 ][ 0 ].detail.marked ).toBe( false );
	} );

	test( 'does not dispatch when the request fails', async () => {
		const mark = jest.fn().mockRejectedValue( new Error( 'network' ) );
		useMarkAttendance.mockReturnValue( {
			mark,
			isMarking: false,
			error: null,
		} );

		const listener = jest.fn();
		document.addEventListener( 'ec:attendance-changed', listener );

		await act( async () => {
			root.render( <AttendanceButton { ...clickProps } /> );
		} );

		await act( async () => {
			container.querySelector( 'button' ).click();
			await Promise.resolve();
		} );

		document.removeEventListener( 'ec:attendance-changed', listener );

		expect( listener ).not.toHaveBeenCalled();
	} );

	test( 'carries firstMark from the server and tags the button for cta_click', async () => {
		const mark = jest.fn().mockResolvedValue( {
			marked: true,
			first_mark: true,
			count: 1,
			count_label: '1 going',
		} );
		useMarkAttendance.mockReturnValue( {
			mark,
			isMarking: false,
			error: null,
		} );

		const listener = jest.fn();
		document.addEventListener( 'ec:attendance-changed', listener );

		await act( async () => {
			root.render( <AttendanceButton { ...clickProps } /> );
		} );

		expect(
			container.querySelector( 'button' ).getAttribute( 'data-ec-track' )
		).toBe( 'attendance-member' );

		await act( async () => {
			container.querySelector( 'button' ).click();
			await Promise.resolve();
		} );

		document.removeEventListener( 'ec:attendance-changed', listener );

		expect( mark ).toHaveBeenCalledWith( {
			eventId: 123,
			blogId: 7,
			marked: true,
		} );
		expect( listener.mock.calls[ 0 ][ 0 ].detail.firstMark ).toBe( true );
	} );

	test( 'tags the anonymous button separately', async () => {
		useMarkAttendance.mockReturnValue( {
			mark: jest.fn(),
			isMarking: false,
			error: null,
		} );

		await act( async () => {
			root.render(
				<AttendanceButton { ...clickProps } isLoggedIn={ false } />
			);
		} );

		expect(
			container.querySelector( 'button' ).getAttribute( 'data-ec-track' )
		).toBe( 'attendance-anonymous' );
	} );
} );

describe( 'Get Tickets is independent of attendance', () => {
	let container;
	let root;
	let ticket;
	let mark;
	const ticketKey = 'ec-attendance-ticket:7:123';

	beforeEach( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		setVisibility( 'visible' );
		container = document.createElement( 'div' );
		ticket = document.createElement( 'a' );
		ticket.className = 'ticket-button';
		ticket.href = 'https://tickets.example/show';
		ticket.target = '_blank';
		ticket.textContent = 'Get Tickets';
		document.body.append( ticket, container );
		root = createRoot( container );
		mark = jest.fn();
		useMarkAttendance.mockReturnValue( { mark, isMarking: false } );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		ticket.remove();
		jest.restoreAllMocks();
		window.sessionStorage.removeItem( ticketKey );
		jest.resetAllMocks();
	} );

	const render = ( isLoggedIn ) => {
		act( () =>
			root.render(
				<AttendanceButton
					{ ...props }
					isLoggedIn={ isLoggedIn }
					pendingIntent={ false }
					timing="upcoming"
					guest={ { endpoint: '/guest', promptEndpoint: '/prompt' } }
				/>
			)
		);
	};

	const expectNoOffer = () => {
		const button = container.querySelector( 'button' );
		expect( button.textContent ).toBe( 'Going' );
		expect( button.getAttribute( 'aria-pressed' ) ).toBe( 'false' );
		expect( container.querySelector( '.ec-attendance__prompt' ) ).toBeNull();
		expect( mark ).not.toHaveBeenCalled();
		expect( apiFetch ).not.toHaveBeenCalled();
	};

	test.each( [
		[ 'guests', false ],
		[ 'members', true ],
	] )(
		'clicking Get Tickets and returning offers nothing to %s',
		( _name, isLoggedIn ) => {
			render( isLoggedIn );
			const click = new window.MouseEvent( 'click', {
				bubbles: true,
				cancelable: true,
			} );
			act( () => ticket.dispatchEvent( click ) );
			expect( click.defaultPrevented ).toBe( false );
			expect( ticket.href ).toBe( 'https://tickets.example/show' );
			expect( ticket.target ).toBe( '_blank' );
			expect( window.sessionStorage.getItem( ticketKey ) ).toBeNull();
			expectNoOffer();

			changeVisibility( 'hidden' );
			changeVisibility( 'visible' );
			expectNoOffer();
			showPage( true );
			expect( window.sessionStorage.getItem( ticketKey ) ).toBeNull();
			expectNoOffer();
		}
	);

	test( 'ignores an old pending offer on a fresh history traversal', () => {
		// jsdom does not implement navigation timing.
		jest.spyOn( window, 'performance', 'get' ).mockReturnValue( {
			getEntriesByType: () => [ { type: 'back_forward' } ],
		} );
		window.sessionStorage.setItem( ticketKey, String( Date.now() + 60_000 ) );
		render( false );
		expectNoOffer();
	} );
} );

describe( 'AttendanceButton logged-out login gate', () => {
	let container;
	let root;
	let listener;

	beforeEach( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		resetLoginPrompted();
		window.history.replaceState( {}, '', '/events/test/' );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		listener = jest.fn();
		document.addEventListener(
			'extrachill:attendance-login-prompted',
			listener
		);
		useMarkAttendance.mockReturnValue( {
			mark: jest.fn(),
			isMarking: false,
			error: null,
		} );
	} );

	afterEach( () => {
		document.removeEventListener(
			'extrachill:attendance-login-prompted',
			listener
		);
		act( () => root.unmount() );
		container.remove();
		jest.resetAllMocks();
	} );

	const gateProps = {
		...props,
		isLoggedIn: false,
		pendingIntent: false,
		loginUrl: '/login',
		timing: 'upcoming',
	};

	// Handing the visitor to the login page is a real navigation, which jsdom
	// reports through console.error ("Not implemented: navigation").
	const expectGateNavigation = () => expect( console ).toHaveErrored();

	test( 'does not emit on render, only when the gate is shown', async () => {
		await act( async () => {
			root.render( <AttendanceButton { ...gateProps } /> );
		} );

		expect( listener ).not.toHaveBeenCalled();
	} );

	test( 'emits attendance_login_prompted exactly once per page load per event', async () => {
		await act( async () => {
			root.render( <AttendanceButton { ...gateProps } /> );
		} );

		const button = container.querySelector( 'button' );
		await act( async () => button.click() );
		await act( async () => button.click() );

		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( listener.mock.calls[ 0 ][ 0 ].detail ).toEqual( {
			event_id: 123,
			blog_id: 7,
			timing: 'upcoming',
			action: 'going',
		} );
		expect( listener.mock.calls[ 0 ][ 0 ].detail ).not.toHaveProperty(
			'user_id'
		);
		expectGateNavigation();
	} );

	test( 'maps timing to the action and carries the past-hero context', async () => {
		await act( async () => {
			root.render(
				<AttendanceButton
					{ ...gateProps }
					timing="past"
					variant="past-hero"
				/>
			);
		} );

		await act( async () => container.querySelector( 'button' ).click() );

		expect( listener.mock.calls[ 0 ][ 0 ].detail ).toEqual( {
			event_id: 123,
			blog_id: 7,
			timing: 'past',
			action: 'i_was_there',
			context: 'past_hero',
		} );
		expectGateNavigation();
	} );

	test( 'carries partner RSVP attribution for check-in', async () => {
		await act( async () => {
			root.render(
				<AttendanceButton
					{ ...gateProps }
					timing="ongoing"
					analyticsContext="partner_rsvp"
				/>
			);
		} );

		await act( async () => container.querySelector( 'button' ).click() );

		expect( listener.mock.calls[ 0 ][ 0 ].detail ).toEqual( {
			event_id: 123,
			blog_id: 7,
			timing: 'ongoing',
			action: 'check_in',
			context: 'partner_rsvp',
		} );
		expectGateNavigation();
	} );

	test( 'never emits for a logged-in member', async () => {
		useMarkAttendance.mockReturnValue( {
			mark: jest.fn().mockResolvedValue( { marked: true, count: 1 } ),
			isMarking: false,
			error: null,
		} );
		await act( async () => {
			root.render( <AttendanceButton { ...gateProps } isLoggedIn /> );
		} );

		await act( async () => container.querySelector( 'button' ).click() );

		expect( listener ).not.toHaveBeenCalled();
	} );
} );

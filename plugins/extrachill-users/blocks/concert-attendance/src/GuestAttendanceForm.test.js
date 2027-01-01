/* global jest, describe, beforeAll, beforeEach, afterEach, test, expect */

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

jest.mock( './useMarkAttendance', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

// api-fetch is a WordPress script external, not an installed package.
jest.mock(
	'@wordpress/api-fetch',
	() => ( {
		__esModule: true,
		default: jest.fn(),
	} ),
	{ virtual: true }
);

jest.mock( '@wordpress/element', () => require( 'react' ) );

const guest = {
	endpoint:
		'https://events.example/wp-json/extrachill/v1/events/123/guest-attendance',
	promptEndpoint:
		'https://events.example/wp-json/extrachill/v1/events/123/guest-attendance/prompt',
	turnstileHtml: '',
	digestCity: 'Charleston',
};

const props = {
	eventId: 123,
	blogId: 7,
	isLoggedIn: false,
	initialMarked: false,
	initialCount: { label: '' },
	labelDefault: 'Going',
	labelActive: 'Going',
	loginUrl: '/login',
	redirectTo: '',
	pendingIntent: false,
	intentToken: 'signed',
	guest,
};

/**
 * Set a controlled input's value the way React listens for it.
 *
 * @param {HTMLInputElement} input Input element.
 * @param {string}           value New value.
 */
function typeInto( input, value ) {
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	setter.call( input, value );
	input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
}

describe( 'Logged-out attendance email step', () => {
	let container;
	let root;

	beforeAll( () => {
		global.ecUsersEmailTypo = {
			domains: { 'gmail.con': 'gmail.com' },
			label: 'Did you mean %s?',
		};
		require( '../../../assets/js/email-typo' );
	} );

	beforeEach( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		useMarkAttendance.mockReturnValue( {
			mark: jest.fn(),
			isMarking: false,
			error: null,
		} );
		apiFetch.mockResolvedValue( { status: 'check_inbox' } );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		jest.resetAllMocks();
	} );

	async function openStep() {
		await act( async () => {
			root.render( <AttendanceButton { ...props } /> );
		} );
		await act( async () => {
			container.querySelector( 'button' ).click();
			await Promise.resolve();
		} );
	}

	const submitted = () =>
		apiFetch.mock.calls.find(
			( [ { url } ] ) => url === guest.endpoint
		)[ 0 ];

	test( 'opens the inline email step instead of the login wall and records the prompt once', async () => {
		await openStep();

		const email = container.querySelector( 'input[type="email"]' );
		expect( email ).not.toBeNull();
		expect( document.activeElement ).toBe( email );
		expect( container.querySelector( 'button' ).getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( container.querySelector( 'form' ).className ).toBe( 'card' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			url: guest.promptEndpoint,
			method: 'POST',
			data: { blog_id: 7 },
		} );

		// Closing and reopening does not record a second prompt.
		await act( async () => {
			container.querySelector( 'button' ).click();
		} );
		await act( async () => {
			container.querySelector( 'button' ).click();
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'the digest opt-in is unchecked by default and submits false', async () => {
		await openStep();

		const checkbox = container.querySelector( 'input[type="checkbox"]' );
		expect( checkbox.checked ).toBe( false );

		await act( async () => {
			typeInto(
				container.querySelector( 'input[type="email"]' ),
				'guest@example.com'
			);
		} );
		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
			await Promise.resolve();
		} );

		const submit = submitted();
		expect( submit.data ).toEqual( {
			email: 'guest@example.com',
			digest_opt_in: false,
			turnstile_response: '',
			blog_id: 7,
		} );
		expect( container.querySelector( '.notice-success' ).textContent ).toBe(
			'Check your inbox for the show details. Tap Count me in to save the show.'
		);
	} );

	test( 'accepting the hint updates the address React submits', async () => {
		await openStep();
		await act( async () => {
			typeInto(
				container.querySelector( 'input[type="email"]' ),
				'guest@gmail.con'
			);
			container
				.querySelector( '[data-ec-email-typo-hint] button' )
				.click();
		} );
		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
		} );
		expect( submitted().data.email ).toBe( 'guest@gmail.com' );
	} );

	test( 'a ticked opt-in submits true', async () => {
		await openStep();

		await act( async () => {
			typeInto(
				container.querySelector( 'input[type="email"]' ),
				'guest@example.com'
			);
			container.querySelector( 'input[type="checkbox"]' ).click();
		} );
		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
			await Promise.resolve();
		} );

		expect( submitted().data.digest_opt_in ).toBe( true );
	} );

	test( 'no digest city means no opt-in checkbox', async () => {
		await act( async () => {
			root.render(
				<AttendanceButton
					{ ...props }
					guest={ { ...guest, digestCity: '' } }
				/>
			);
		} );
		await act( async () => {
			container.querySelector( 'button' ).click();
		} );

		expect(
			container.querySelector( 'input[type="checkbox"]' )
		).toBeNull();
	} );

	test( 'errors render as a theme notice', async () => {
		await openStep();
		apiFetch.mockRejectedValueOnce(
			new Error( 'Enter a valid email address.' )
		);

		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
			await Promise.resolve();
		} );

		expect( container.querySelector( '.notice-error' ).textContent ).toBe(
			'Enter a valid email address.'
		);
	} );
} );

describe( 'Going email step tracking', () => {
	let container;
	let root;
	let observers;
	let visibility;

	beforeEach( () => {
		global.IS_REACT_ACT_ENVIRONMENT = true;
		useMarkAttendance.mockReturnValue( {
			mark: jest.fn(),
			isMarking: false,
			error: null,
		} );
		apiFetch.mockResolvedValue( { status: 'recorded' } );

		visibility = 'visible';
		jest.spyOn( document, 'visibilityState', 'get' ).mockImplementation(
			() => visibility
		);
		observers = [];
		window.IntersectionObserver = class {
			constructor( callback ) {
				this.callback = callback;
				this.observe = jest.fn();
				this.disconnect = jest.fn();
				observers.push( this );
			}
		};

		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		delete window.IntersectionObserver;
		jest.restoreAllMocks();
		jest.resetAllMocks();
	} );

	const render = ( overrides ) =>
		act( async () =>
			root.render(
				<AttendanceButton
					{ ...props }
					timing="upcoming"
					{ ...overrides }
				/>
			)
		);
	const clickGoing = () =>
		act( async () => container.querySelector( 'button' ).click() );
	const seeEmail = ( intersectionRatio ) =>
		act( async () =>
			observers[ observers.length - 1 ].callback( [
				{ intersectionRatio },
			] )
		);
	const setVisibility = ( state ) =>
		act( async () => {
			visibility = state;
			document.dispatchEvent( new Event( 'visibilitychange' ) );
		} );
	const type = ( value ) =>
		act( async () =>
			typeInto( container.querySelector( 'input[type="email"]' ), value )
		);
	const submit = () =>
		act( async () =>
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				)
		);
	const steps = () =>
		apiFetch.mock.calls
			.map( ( [ request ] ) => request )
			.filter( ( { data } ) => data.step );

	test( 'sends each step once from Going and no email data', async () => {
		await render();
		await clickGoing();
		await seeEmail( 0.4 );
		expect( steps() ).toEqual( [] );

		await seeEmail( 0.5 );
		await seeEmail( 1 );
		await type( 'a' );
		await type( 'guest@example.com' );
		apiFetch.mockImplementation( ( { url } ) =>
			url === guest.endpoint
				? Promise.reject( new Error( 'Nope.' ) )
				: Promise.resolve()
		);
		await submit();
		await submit();

		expect( steps() ).toEqual(
			[ 'viewed', 'started', 'failed' ].map( ( step ) => ( {
				url: guest.promptEndpoint,
				method: 'POST',
				data: { blog_id: 7, step },
			} ) )
		);
	} );

	test( 'reopening the step does not repeat steps, and keeps partner RSVP attribution', async () => {
		await render( { analyticsContext: 'partner_rsvp' } );
		await clickGoing();
		await seeEmail( 1 );
		await clickGoing();
		await clickGoing();
		await seeEmail( 1 );
		expect( steps().map( ( { data } ) => data ) ).toEqual( [
			{ blog_id: 7, analytics_context: 'partner_rsvp', step: 'viewed' },
		] );
	} );

	test( 'holds viewed until the tab is visible', async () => {
		await render();
		await clickGoing();
		await setVisibility( 'hidden' );
		await seeEmail( 1 );
		expect( steps() ).toEqual( [] );

		await setVisibility( 'visible' );
		expect( steps().map( ( { data } ) => data.step ) ).toEqual( [
			'viewed',
		] );
	} );

	test.each( [
		[ 'rejects', () => Promise.reject( new Error( 'offline' ) ) ],
		[
			'throws',
			() => {
				throw new Error( 'broken' );
			},
		],
	] )(
		'the form still submits when tracking %s',
		async ( _name, failure ) => {
			apiFetch.mockImplementation( ( { url } ) =>
				url === guest.endpoint
					? Promise.resolve( { status: 'check_inbox' } )
					: failure()
			);
			await render();
			await clickGoing();
			await seeEmail( 1 );
			await type( 'guest@example.com' );
			expect( container.querySelector( '.notice-error' ) ).toBeNull();
			await submit();
			expect(
				container.querySelector( '.notice-success' )
			).not.toBeNull();
		}
	);

	test( 'uses sized theme buttons', async () => {
		await render();
		await clickGoing();
		const [ send, login ] = container.querySelectorAll( 'form button' );
		expect( send.className ).toBe( 'button-primary button-medium' );
		expect( login.className ).toBe( 'button-tertiary button-medium' );
	} );
} );

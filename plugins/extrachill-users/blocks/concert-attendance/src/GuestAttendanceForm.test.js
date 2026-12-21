/* global jest, describe, beforeAll, beforeEach, afterEach, test, expect, MouseEvent */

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

	test( 'opens the inline email step instead of the login wall and records the prompt once', async () => {
		await openStep();

		expect(
			container.querySelector( 'input[type="email"]' )
		).not.toBeNull();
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

	test( 'an href-less ticket click opens the existing step once without intercepting navigation', async () => {
		await act( async () => {
			root.render( <AttendanceButton { ...props } timing="upcoming" /> );
		} );

		// Insert after mount to exercise delegation and click a child of the link.
		const ticket = document.createElement( 'a' );
		ticket.className = 'ticket-button';
		ticket.target = '_blank';
		const label = ticket.appendChild( document.createElement( 'span' ) );
		container.before( ticket );
		try {
			const click = new MouseEvent( 'click', {
				bubbles: true,
				cancelable: true,
			} );
			const preventDefault = jest.spyOn( click, 'preventDefault' );
			await act( async () => label.dispatchEvent( click ) );
			expect( preventDefault ).not.toHaveBeenCalled();
			expect( click.defaultPrevented ).toBe( false );
			expect( ticket.hasAttribute( 'href' ) ).toBe( false );
			expect( ticket.target ).toBe( '_blank' );

			const email = container.querySelector( 'input[type="email"]' );
			expect( document.activeElement ).not.toBe( email );
			expect( container.textContent ).toContain( 'Got your tickets?' );
			expect( apiFetch ).toHaveBeenCalledWith( {
				url: guest.promptEndpoint,
				method: 'POST',
				data: { blog_id: 7, analytics_context: 'ticket_click' },
			} );

			await act( async () => {
				typeInto( email, 'guest@example.com' );
				label.click();
			} );
			expect( container.querySelector( 'input[type="email"]' ) ).toBe(
				email
			);
			expect( email.value ).toBe( 'guest@example.com' );
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );

			await act( async () => {
				container
					.querySelector( 'form' )
					.dispatchEvent(
						new Event( 'submit', {
							bubbles: true,
							cancelable: true,
						} )
					);
			} );
			expect( apiFetch ).toHaveBeenLastCalledWith( {
				url: guest.endpoint,
				method: 'POST',
				data: {
					email: 'guest@example.com',
					digest_opt_in: false,
					turnstile_response: '',
					blog_id: 7,
					analytics_context: 'ticket_click',
				},
			} );
			expect(
				container.querySelector( '.notice-success' )
			).not.toBeNull();

			await act( async () =>
				container.querySelector( 'button' ).click()
			);
			await act( async () => label.click() );
			expect( container.textContent ).not.toContain(
				'Got your tickets?'
			);
			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} finally {
			ticket.remove();
		}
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

		const submit = apiFetch.mock.calls[ 1 ][ 0 ];
		expect( submit.url ).toBe( guest.endpoint );
		expect( submit.data ).toEqual( {
			email: 'guest@example.com',
			digest_opt_in: false,
			turnstile_response: '',
			blog_id: 7,
		} );
		expect( container.querySelector( '.notice-success' ) ).not.toBeNull();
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
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.email ).toBe(
			'guest@gmail.com'
		);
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

		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.digest_opt_in ).toBe( true );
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

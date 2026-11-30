/**
 * `extrachill/events` guest digest signup piece (#989, extrachill#2031).
 */
/* global afterEach, beforeEach, describe, expect, it, jest */

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: ( namespace, definition ) => {
			global.__ecStores = global.__ecStores || {};
			global.__ecStores[ namespace ] = definition;
			return definition;
		},
		getContext: () => global.__ecContext,
		withSyncEvent: ( callback ) => {
			callback.sync = true;
			return callback;
		},
	} ),
	{ virtual: true }
);

/**
 * Internal dependencies
 */
const {
	actions,
	buildGuestDigestPayload,
	submitGuestDigest,
} = require( './guest-digest' );

const ENDPOINT =
	'https://events.example/wp-json/extrachill/v1/events/local-scene-digest/guest-subscribe';

function formContext( overrides = {} ) {
	return {
		endpoint: ENDPOINT,
		slug: 'charleston',
		scope: 'location',
		sending: false,
		done: false,
		status: '',
		success: false,
		error: false,
		messages: {
			sending: 'Sending...',
			success: "Check your inbox and tap Confirm. That's it.",
			error: 'Something went wrong. Check your email address and try again.',
		},
		...overrides,
	};
}

function renderForm( email = 'fan@example.com', token = 'tok-123' ) {
	document.body.innerHTML = `
		<form novalidate>
			<input type="email" name="email" required value="${ email }">
			<button type="submit">Get this week's shows</button>
			<div class="cf-turnstile"><input type="hidden" name="cf-turnstile-response" value="${ token }"></div>
			<div class="notice ec-digest-guest__status" role="status" hidden></div>
		</form>`;
	return document.querySelector( 'form' );
}

function respond( ok, body, status = ok ? 200 : 400 ) {
	window.fetch = jest.fn( () =>
		Promise.resolve( {
			ok,
			status,
			json: () => Promise.resolve( body ),
		} )
	);
	return window.fetch;
}

describe( 'extrachill/events guest digest signup', () => {
	const originalFetch = window.fetch;

	beforeEach( () => {
		window.history.replaceState( {}, '', '/' );
		delete window.turnstile;
	} );
	afterEach( () => {
		window.fetch = originalFetch;
		document.body.innerHTML = '';
	} );

	it( 'registers the submit action under the events store namespace', () => {
		expect(
			global.__ecStores[ 'extrachill/events' ].actions.submitGuestDigest
		).toBe( actions.submitGuestDigest );
		expect( actions.submitGuestDigest.sync ).toBe( true );
	} );

	it( 'success: posts email, slug and Turnstile token, then locks the form', async () => {
		window.history.replaceState(
			{},
			'',
			'/?utm_source=ig&utm_campaign=spring&page=2'
		);
		const fetch = respond( true, { status: 'check_inbox' } );
		const context = formContext();
		const form = renderForm( '  fan@example.com ' );

		const pending = submitGuestDigest( context, form );
		expect( context.sending ).toBe( true );
		expect( context.status ).toBe( 'Sending...' );
		expect( context.success || context.error ).toBe( false );
		await pending;

		expect( fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = fetch.mock.calls[ 0 ];
		expect( url ).toBe( ENDPOINT );
		expect( options.method ).toBe( 'POST' );
		expect( options.headers[ 'Content-Type' ] ).toBe( 'application/json' );
		expect( JSON.parse( options.body ) ).toEqual( {
			location_slug: 'charleston',
			email: 'fan@example.com',
			turnstile_response: 'tok-123',
			utm: { utm_source: 'ig', utm_campaign: 'spring' },
		} );
		expect( context.done ).toBe( true );
		expect( context.sending ).toBe( false );
		expect( context.success ).toBe( true );
		expect( context.error ).toBe( false );
		expect( context.status ).toBe(
			"Check your inbox and tap Confirm. That's it."
		);

		await submitGuestDigest( context, form );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'tags venue-scoped signups', () => {
		const data = buildGuestDigestPayload(
			formContext( { slug: 'lofi-brewing', scope: 'venue' } ),
			renderForm(),
			'fan@example.com'
		);
		expect( data.scope ).toBe( 'venue' );
		expect( data.location_slug ).toBe( 'lofi-brewing' );
	} );

	it( 'sends an empty token when Turnstile has not rendered', () => {
		const form = renderForm();
		form.querySelector( '.cf-turnstile' ).remove();
		expect(
			buildGuestDigestPayload( formContext(), form, 'a@b.co' )
				.turnstile_response
		).toBe( '' );
	} );

	it( 'validation error: empty or invalid email never posts', async () => {
		const fetch = respond( true, {} );

		for ( const email of [ '', '   ', 'not-an-email' ] ) {
			const context = formContext();
			await submitGuestDigest( context, renderForm( email ) );
			expect( context.error ).toBe( true );
			expect( context.success ).toBe( false );
			expect( context.status ).toBe(
				'Something went wrong. Check your email address and try again.'
			);
			expect( context.sending ).toBe( false );
			expect( context.done ).toBe( false );
		}
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'route error: shows the server message, re-enables and resets Turnstile', async () => {
		respond( false, { message: 'Please complete the security check.' } );
		window.turnstile = { reset: jest.fn() };
		const context = formContext();

		await submitGuestDigest( context, renderForm() );

		expect( context.error ).toBe( true );
		expect( context.status ).toBe( 'Please complete the security check.' );
		expect( context.sending ).toBe( false );
		expect( context.done ).toBe( false );
		expect( window.turnstile.reset ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'network error: falls back to the generic error copy', async () => {
		window.fetch = jest.fn( () => Promise.reject( new TypeError( '' ) ) );
		const context = formContext();

		await submitGuestDigest( context, renderForm() );

		expect( context.error ).toBe( true );
		expect( context.status ).toBe(
			'Something went wrong. Check your email address and try again.'
		);
		expect( context.sending ).toBe( false );
		expect( context.done ).toBe( false );
	} );

	it( 'non-JSON error body falls back to the generic error copy', async () => {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				ok: false,
				json: () => Promise.reject( new SyntaxError( 'bad json' ) ),
			} )
		);
		const context = formContext();

		await submitGuestDigest( context, renderForm() );

		expect( context.status ).toBe(
			'Something went wrong. Check your email address and try again.'
		);
	} );

	it( 'errors without an endpoint instead of posting', async () => {
		const fetch = respond( true, {} );
		const context = formContext( { endpoint: '' } );

		await submitGuestDigest( context, renderForm() );

		expect( context.error ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'the action prevents navigation and submits the event form', async () => {
		const fetch = respond( true, { status: 'check_inbox' } );
		const context = formContext();
		global.__ecContext = context;
		const form = renderForm();
		const event = { preventDefault: jest.fn(), target: form };

		await actions.submitGuestDigest( event );

		expect( event.preventDefault ).toHaveBeenCalled();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( context.done ).toBe( true );
	} );
} );

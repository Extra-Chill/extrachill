/* global describe, afterEach, it, jest, expect */

const endpoint = '/wp-json/extrachill/v1/event-submissions';
const successMessage = 'Thanks! We received your submission.';
const missingContactMessage = 'Name and email are required.';
const originalFetch = global.fetch;

const eventName = 'extrachill:event-submission-step';
const dispatchSubmit = ( form ) =>
	form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
const settle = async () => {
	// Flush the refresh, fetch, and response JSON continuations.
	for ( let i = 0; i < 5; i++ ) {
		await Promise.resolve();
	}
};

const setup = ( { nonce, hasContactFields = false, ok = true } = {} ) => {
	const contactFields = hasContactFields
		? `<input name="contact_name" value="Event Submitter" />
		   <input name="contact_email" value="submitter@example.test" />`
		: '';
	document.body.innerHTML = `
		<div class="ec-event-submission"
			data-endpoint="${ endpoint }"
			data-success-message="${ successMessage }"
			${ nonce ? `data-rest-nonce="${ nonce }"` : '' }>
			<form class="ec-event-submission__form">
				<div data-ec-event-turnstile="1" data-sitekey="test-site-key"></div>
				${ contactFields }
				<input name="event_title" />
				<button type="submit">Send Submission</button>
				<div class="ec-event-submission__status"></div>
			</form>
		</div>`;
	global.fetch = jest.fn().mockResolvedValue( {
		ok,
		json: async () =>
			ok
				? {}
				: { code: 'missing_contact', message: missingContactMessage },
	} );
	window.turnstile = {
		render: jest.fn().mockReturnValue( 'test-widget-id' ),
		reset: jest.fn(),
	};
	jest.isolateModules( () => require( './view.js' ) );
	document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
	const form = document.querySelector( 'form' );
	const [ widget, options ] = window.turnstile.render.mock.calls[ 0 ];
	widget.scrollIntoView = jest.fn();
	return {
		form,
		widget,
		options,
		status: form.querySelector( '.ec-event-submission__status' ),
	};
};

const submit = async ( args ) => {
	const { form, options, status } = setup( args );
	options.callback( 'test-token' );
	dispatchSubmit( form );
	await settle();
	return status;
};

describe( 'manual event submission funnel', () => {
	it( 'starts once and records only the first known blocker before each fetch', async () => {
		document.body.innerHTML = `
			<div class="ec-event-submission" data-endpoint="${ endpoint }">
				<form>
					<input type="email" name="contact_email" required />
					<input name="event_title" required />
					<input type="hidden" name="cf-turnstile-response" />
					<button type="submit">Send Submission</button>
				</form>
			</div>`;
		const events = [];
		const record = ( event ) => events.push( event.detail );
		document.addEventListener( eventName, record );
		global.fetch = jest.fn();
		try {
			jest.isolateModules( () => require( './view.js' ) );
			document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
			const email = document.querySelector( '[name="contact_email"]' );
			const title = document.querySelector( '[name="event_title"]' );
			const button = document.querySelector( 'button' );
			email.focus();
			expect( events ).toEqual( [] );
			email.value = 'not an email';
			email.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			button.click();
			email.value = 'private@example.test';
			title.value = 'Private event title';
			title.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			button.click();
			await settle();

			expect( events ).toEqual( [
				{},
				{ reason: 'invalid_field:contact_email' },
				{ reason: 'turnstile_missing' },
			] );
			expect( global.fetch ).not.toHaveBeenCalled();
		} finally {
			document.removeEventListener( eventName, record );
			global.fetch = originalFetch;
			document.body.innerHTML = '';
		}
	} );
} );

describe( 'manual event submission', () => {
	const record = jest.fn();
	afterEach( () => {
		document.removeEventListener( eventName, record );
		record.mockClear();
		jest.useRealTimers();
		delete window.turnstile;
		global.fetch = originalFetch;
		document.body.innerHTML = '';
	} );

	it( 'refreshes a missing token and auto-submits once when verified', async () => {
		const { form, options, status, widget } = setup();
		dispatchSubmit( form );
		dispatchSubmit( form );

		expect( status.textContent ).toBe( 'Verifying…' );
		expect( window.turnstile.reset ).toHaveBeenCalledTimes( 1 );
		expect( window.turnstile.reset ).toHaveBeenCalledWith( 'test-widget-id' );
		expect( global.fetch ).not.toHaveBeenCalled();
		expect( widget.scrollIntoView ).not.toHaveBeenCalled();

		options.callback( 'fresh-token' );
		await settle();
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch.mock.calls[ 0 ][ 1 ].body.get( 'turnstile_response' ) ).toBe( 'fresh-token' );
		expect( status.textContent ).toBe( successMessage );
	} );

	it( 'submits a short event correction through the same verified endpoint', async () => {
		const { form, options, status } = setup();
		form.querySelector( '[name="event_title"]' ).remove();
		form.insertAdjacentHTML(
			'afterbegin',
			`<input type="hidden" name="correction_event_id" value="822129" />
			 <textarea name="correction_problem" required>Wrong ticket link</textarea>
			 <textarea name="correction_detail" required>Use the venue link</textarea>
			 <input type="url" name="correction_source" />`
		);
		dispatchSubmit( form );
		expect( global.fetch ).not.toHaveBeenCalled();
		options.callback( 'correction-token' );
		await settle();
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, { body } ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( endpoint );
		expect( Object.fromEntries( body ) ).toEqual( {
			correction_event_id: '822129',
			correction_problem: 'Wrong ticket link',
			correction_detail: 'Use the venue link',
			correction_source: '',
			turnstile_response: 'correction-token',
		} );
		expect( status.textContent ).toBe( successMessage );
	} );

	it( 'uses a solved token from the standard response field without a refresh', async () => {
		const { form, status } = setup();
		const field = document.createElement( 'input' );
		field.type = 'hidden';
		field.name = 'cf-turnstile-response';
		field.value = 'field-token';
		form.appendChild( field );
		dispatchSubmit( form );
		await settle();

		expect( window.turnstile.reset ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch.mock.calls[ 0 ][ 1 ].body.get( 'turnstile_response' ) ).toBe( 'field-token' );
		expect( status.textContent ).toBe( successMessage );
		expect( field.value ).toBe( '' );
	} );

	it( 'ignores widget errors when no submission is waiting', () => {
		const { options, status, widget } = setup();
		document.addEventListener( eventName, record );
		options[ 'error-callback' ]( '600010' );
		options[ 'error-callback' ]( '600010' );

		expect( record ).not.toHaveBeenCalled();
		expect( status.textContent ).toBe( '' );
		expect( widget.scrollIntoView ).not.toHaveBeenCalled();
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'reports only the first Turnstile error for a blocked attempt', async () => {
		const { form, options, status, widget } = setup();
		document.addEventListener( eventName, record );
		dispatchSubmit( form );
		options[ 'error-callback' ]( '110600' );
		options[ 'error-callback' ]( '300010' );
		await settle();
		options[ 'error-callback' ]( '300031' );

		expect( status.textContent ).toMatch( /security check didn’t finish.*still here.*submit again to retry.*reload the page/i );
		expect( status.classList.contains( 'is-error' ) ).toBe( true );
		expect( record.mock.calls.map( ( [ event ] ) => event.detail ) ).toEqual( [
			{},
			{ reason: 'turnstile_error:110600' },
		] );
		expect( widget.scrollIntoView ).toHaveBeenCalledWith( { block: 'center' } );
		expect( form.dataset.submitting ).toBeUndefined();
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'lets the submitter retry verification without losing their form entries', async () => {
		const { form, options, status } = setup();
		document.addEventListener( eventName, record );
		const title = form.elements.namedItem( 'event_title' );
		const button = form.querySelector( 'button[type="submit"]' );
		title.value = 'Test show';
		button.click();
		options[ 'error-callback' ]( '110600' );
		await settle();

		expect( title.value ).toBe( 'Test show' );
		expect( global.fetch ).not.toHaveBeenCalled();
		button.click();
		expect( status.textContent ).toBe( 'Verifying…' );
		expect( window.turnstile.reset ).toHaveBeenCalledTimes( 2 );
		options.callback( 'retry-token' );
		await settle();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		const [ , request ] = global.fetch.mock.calls[ 0 ];
		expect( request.body.get( 'turnstile_response' ) ).toBe( 'retry-token' );
		expect( request.body.get( 'event_title' ) ).toBe( 'Test show' );
		expect( status.textContent ).toBe( successMessage );
		expect( record.mock.calls.map( ( [ event ] ) => event.detail ) ).toEqual( [
			{},
			{ reason: 'turnstile_error:110600' },
		] );
	} );

	it( 'ends the wait if Turnstile never responds without auto-submitting on a late callback', async () => {
		jest.useFakeTimers();
		const { form, options, status, widget } = setup();
		document.addEventListener( eventName, record );
		dispatchSubmit( form );
		jest.advanceTimersByTime( 15000 );
		await settle();
		options.callback( 'late-token' );

		expect( record ).toHaveBeenLastCalledWith( expect.objectContaining( {
			detail: { reason: 'turnstile_timeout' },
		} ) );
		expect( status.classList.contains( 'is-error' ) ).toBe( true );
		expect( widget.scrollIntoView ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	it( 'resets its widget after success and accepts the next show with a fresh token', async () => {
		const { form, options } = setup();
		options.callback( 'first-token' );
		dispatchSubmit( form );
		await settle();
		expect( window.turnstile.reset ).toHaveBeenCalledTimes( 1 );
		expect( window.turnstile.reset ).toHaveBeenCalledWith( 'test-widget-id' );

		options.callback( 'next-token' );
		dispatchSubmit( form );
		await settle();
		expect( global.fetch.mock.calls.map( ( [ , request ] ) =>
			request.body.get( 'turnstile_response' )
		) ).toEqual( [ 'first-token', 'next-token' ] );
		expect( window.turnstile.reset ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'lets Turnstile refresh expired tokens and never sends the expired token', async () => {
		const { form, options } = setup();
		expect( options[ 'refresh-expired' ] ).toBe( 'auto' );
		options.callback( 'expired-token' );
		options[ 'expired-callback' ]();
		dispatchSubmit( form );
		expect( global.fetch ).not.toHaveBeenCalled();
		options.callback( 'renewed-token' );
		await settle();
		expect( global.fetch.mock.calls[ 0 ][ 1 ].body.get( 'turnstile_response' ) ).toBe( 'renewed-token' );
	} );

	it( 'sends the REST nonce with same-origin credentials and multipart form data', async () => {
		const status = await submit( { nonce: 'test-nonce' } );

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch ).toHaveBeenCalledWith( endpoint, {
			method: 'POST',
			headers: { 'X-WP-Nonce': 'test-nonce' },
			credentials: 'same-origin',
			body: expect.any( FormData ),
		} );
		expect( status.textContent ).toBe( successMessage );
	} );

	it( 'submits anonymous contact details without a nonce', async () => {
		const status = await submit( { hasContactFields: true } );

		const [ , options ] = global.fetch.mock.calls[ 0 ];
		expect( options.headers ).not.toHaveProperty( 'X-WP-Nonce' );
		expect( options.body.get( 'contact_name' ) ).toBe( 'Event Submitter' );
		expect( options.body.get( 'contact_email' ) ).toBe(
			'submitter@example.test'
		);
		expect( status.textContent ).toBe( successMessage );
	} );

	it( 'asks signed-in submitters to refresh when the REST API requires contact details', async () => {
		const status = await submit( { nonce: 'test-nonce', ok: false } );

		expect( status.textContent ).toBe(
			'Your session expired. Refresh the page and try again.'
		);
		expect( status.classList.contains( 'is-error' ) ).toBe( true );
	} );

	it( 'preserves the missing-contact message when contact fields are present', async () => {
		const status = await submit( { hasContactFields: true, ok: false } );

		expect( status.textContent ).toBe( missingContactMessage );
	} );
} );

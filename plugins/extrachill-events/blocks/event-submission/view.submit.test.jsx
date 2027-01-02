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

const setup = ( { nonce, member = false, fallback = false, hasContactFields = false, ok = true } = {} ) => {
	const contactFields = hasContactFields
		? `<input name="contact_name" value="Event Submitter" />
		   <input name="contact_email" value="submitter@example.test" />`
		: '';
	document.body.innerHTML = `
		<div class="ec-event-submission"
			data-endpoint="${ endpoint }"
			data-member="${ Number( member ) }"
			${ member ? 'data-nonce-url="/wp-admin/admin-ajax.php?action=rest-nonce"' : '' }
			${ fallback ? `data-email-endpoint="${ endpoint }/email"` : '' }
			data-success-message="${ successMessage }"
			${ nonce ? `data-rest-nonce="${ nonce }"` : '' }>
			<form class="ec-event-submission__form">
				${ member ? '' : '<div data-ec-event-turnstile="1" data-sitekey="test-site-key"></div>' }
				${ fallback ? '<button type="button" data-ec-event-email hidden>Email me a link to finish</button>' : '' }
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
	const [ widget, options ] = window.turnstile.render.mock.calls[ 0 ] || [];
	if ( widget ) {
		widget.scrollIntoView = jest.fn();
	}
	return {
		form,
		widget,
		options,
		status: form.querySelector( '.ec-event-submission__status' ),
	};
};

const submit = async ( args ) => {
	const { form, options, status } = setup( args );
	options?.callback( 'test-token' );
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

	it( 'offers a correction email link after a failed challenge and keeps every entry', async () => {
		const { form, options, status } = setup( { fallback: true } );
		form.querySelector( '[name="event_title"]' ).remove();
		form.insertAdjacentHTML( 'afterbegin', `
			<input type="hidden" name="correction_event_id" value="897409" />
			<textarea name="correction_problem" required>Wrong time</textarea>
			<textarea name="correction_detail" required>Doors at 8</textarea>
			<input type="url" name="correction_source" value="https://venue.example.test/show" />
			<label data-ec-event-email-contact hidden><input type="email" name="contact_email" disabled /></label>
		` );
		const button = form.querySelector( '[data-ec-event-email]' );
		const contact = form.querySelector( '[data-ec-event-email-contact]' );
		const address = contact.querySelector( 'input' );
		document.addEventListener( eventName, record );
		expect( button.hidden ).toBe( true );
		expect( contact.hidden ).toBe( true );
		dispatchSubmit( form );
		options[ 'error-callback' ]( '600010' );
		await settle();

		expect( button.hidden ).toBe( false );
		expect( contact.hidden ).toBe( false );
		expect( record ).toHaveBeenCalledWith( expect.objectContaining( { detail: { reason: 'email_fallback_offered' } } ) );
		button.click();
		expect( global.fetch ).not.toHaveBeenCalled();
		address.value = 'reporter@example.test';
		global.fetch.mockResolvedValueOnce( { ok: true, json: async () => ( { sent: true } ) } );
		button.click();
		await settle();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, { body } ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( `${ endpoint }/email` );
		expect( Object.fromEntries( body ) ).toEqual( {
			correction_event_id: '897409',
			correction_problem: 'Wrong time',
			correction_detail: 'Doors at 8',
			correction_source: 'https://venue.example.test/show',
			contact_email: 'reporter@example.test',
		} );
		expect( form.elements.namedItem( 'correction_detail' ).value ).toBe( 'Doors at 8' );
		expect( status.textContent ).toMatch( /check your email.*send your correction/i );
	} );

	it( 'lets a correction retry Turnstile without sending the fallback address', async () => {
		const { form, options } = setup( { fallback: true } );
		form.insertAdjacentHTML( 'afterbegin', `
			<input type="hidden" name="correction_event_id" value="897409" />
			<div data-ec-event-email-contact hidden><input type="email" name="contact_email" disabled /></div>
		` );
		dispatchSubmit( form );
		options[ 'error-callback' ]( '600010' );
		await settle();
		form.elements.namedItem( 'contact_email' ).value = 'not-an-address';
		dispatchSubmit( form );
		options.callback( 'retry-token' );
		await settle();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, { body } ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( endpoint );
		expect( body.get( 'turnstile_response' ) ).toBe( 'retry-token' );
		expect( body.has( 'contact_email' ) ).toBe( false );
		expect( form.querySelector( '[data-ec-event-email-contact]' ).hidden ).toBe( true );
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

		expect( status.textContent ).toMatch( /security check didn’t finish.*still here.*submit again to retry.*sign in to skip/i );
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
		const { form, options, status, widget } = setup( { fallback: true } );
		document.addEventListener( eventName, record );
		dispatchSubmit( form );
		jest.advanceTimersByTime( 15000 );
		await settle();
		options.callback( 'late-token' );

		expect( record ).toHaveBeenCalledWith( expect.objectContaining( {
			detail: { reason: 'turnstile_timeout' },
		} ) );
		expect( form.querySelector( '[data-ec-event-email]' ).hidden ).toBe( false );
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
		const status = await submit( { nonce: 'test-nonce', member: true } );
		expect( window.turnstile.render ).not.toHaveBeenCalled();
		expect( global.fetch.mock.calls[ 0 ][ 1 ].body.has( 'turnstile_response' ) ).toBe( false );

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

	it( 'preserves member entries on nonce expiry and refreshes the nonce on retry', async () => {
		const { form, status } = setup( { nonce: 'test-nonce', member: true } );
		global.fetch.mockResolvedValueOnce( { ok: false, json: async () => ( { code: 'rest_cookie_invalid_nonce' } ) } );
		const title = form.elements.namedItem( 'event_title' );
		title.value = 'Test show';
		dispatchSubmit( form );
		await settle();
		expect( status.textContent ).toMatch( /session expired.*entries are still here/i );
		expect( title.value ).toBe( 'Test show' );
		global.fetch.mockResolvedValueOnce( { ok: true, text: async () => 'a123456789' } );
		dispatchSubmit( form );
		await settle();
		expect( global.fetch.mock.calls[ 2 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'a123456789' );
		expect( global.fetch.mock.calls[ 2 ][ 1 ].body.get( 'event_title' ) ).toBe( 'Test show' );
	} );

	it( 'offers email after a failed challenge and sends the intact form only on click', async () => {
		const { form, options, status } = setup( { hasContactFields: true, fallback: true } );
		const button = form.querySelector( '[data-ec-event-email]' );
		const title = form.elements.namedItem( 'event_title' );
		title.value = 'Test show';
		document.addEventListener( eventName, record );
		expect( button.hidden ).toBe( true );
		dispatchSubmit( form );
		options[ 'error-callback' ]( '600010' );
		await settle();
		expect( button.hidden ).toBe( false );
		expect( status.textContent ).toMatch( /submit again to retry.*email link/i );
		expect( record ).toHaveBeenLastCalledWith( expect.objectContaining( { detail: { reason: 'email_fallback_offered' } } ) );
		expect( global.fetch ).not.toHaveBeenCalled();
		global.fetch.mockResolvedValueOnce( { ok: true, json: async () => ( { sent: true } ) } );
		button.click();
		await settle();
		const [ url, request ] = global.fetch.mock.calls[ 0 ];
		expect( url ).toBe( `${ endpoint }/email` );
		expect( request.body.get( 'event_title' ) ).toBe( 'Test show' );
		expect( request.body.get( 'contact_email' ) ).toBe( 'submitter@example.test' );
		expect( request.body.has( 'turnstile_response' ) ).toBe( false );
		expect( title.value ).toBe( 'Test show' );
		expect( status.textContent ).toMatch( /check your email/i );
	} );

	it.each( [
		[ 'image/png', 3, 'flyer.jpg', 1000 ],
		[ 'image/png', 1, 'flyer.png', 1024 * 1024 ],
		[ 'application/pdf', 3, 'flyer.pdf', 3 * 1024 * 1024 ],
	] )( 'shrinks only oversized images for the email link: %s %i MiB', async ( type, mib, name, size ) => {
		const { form } = setup( { hasContactFields: true, fallback: true } );
		const input = document.createElement( 'input' );
		input.type = 'file';
		input.name = 'flyer';
		form.append( input );
		const file = new File( [ new Uint8Array( mib * 1024 * 1024 ) ], `flyer.${ type.split( '/' )[ 1 ] }`, { type } );
		Object.defineProperty( input, 'files', { value: [ file ] } );
		const data = new FormData();
		data.set( 'contact_name', 'Event Submitter' );
		data.set( 'flyer', file );
		const formData = jest.spyOn( global, 'FormData' ).mockImplementation( () => data );
		window.createImageBitmap = jest.fn().mockResolvedValue( { width: 4000, height: 3000 } );
		const context = jest.spyOn( window.HTMLCanvasElement.prototype, 'getContext' ).mockReturnValue( { fillRect: jest.fn(), drawImage: jest.fn() } );
		const toBlob = jest.spyOn( window.HTMLCanvasElement.prototype, 'toBlob' ).mockImplementation( ( done ) => done( new Blob( [ new Uint8Array( 1000 ) ], { type: 'image/jpeg' } ) ) );
		global.fetch.mockResolvedValueOnce( { ok: true, json: async () => ( { sent: true } ) } );
		form.querySelector( '[data-ec-event-email]' ).click();
		await settle();
		await settle();
		const sent = global.fetch.mock.calls[ 0 ][ 1 ].body.get( 'flyer' );
		expect( [ sent.name, sent.size ] ).toEqual( [ name, size ] );
		[ formData, context, toBlob ].forEach( ( spy ) => spy.mockRestore() );
		delete window.createImageBitmap;
	} );

	it( 'offers email when the server rejects a token, without discarding form entries', async () => {
		const { form, options } = setup( { hasContactFields: true, fallback: true } );
		global.fetch.mockResolvedValueOnce( { ok: false, json: async () => ( { code: 'turnstile_failed' } ) } );
		const title = form.elements.namedItem( 'event_title' );
		title.value = 'Test show';
		options.callback( 'refused-token' );
		dispatchSubmit( form );
		await settle();
		expect( form.querySelector( '[data-ec-event-email]' ).hidden ).toBe( false );
		expect( title.value ).toBe( 'Test show' );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'preserves the missing-contact message when contact fields are present', async () => {
		const status = await submit( { hasContactFields: true, ok: false } );

		expect( status.textContent ).toBe( missingContactMessage );
	} );
} );

/* global describe, afterEach, it, jest, expect */

const markup = `
	<div class="ec-event-submission"
		data-event-source-preview="/event-source/preview"
		data-event-source-preview-timeout="/record-preview-timeout"
		data-event-source-submit="/event-source/submit"
		data-rest-nonce="nonce">
		<div class="ec-event-submission__url-import" data-state="idle">
			<input class="ec-event-submission__url-import-input" value="https://venue.test/events" />
			<button class="ec-event-submission__url-import-try" type="button">Try</button>
			<div class="ec-event-submission__url-import-status"></div>
			<div class="ec-event-submission__url-import-confirm" hidden>
				<p class="ec-event-submission__url-import-summary"></p>
				<ul class="ec-event-submission__url-import-events"></ul>
				<button class="ec-event-submission__url-import-submit" type="button">Submit</button>
				<button class="ec-event-submission__url-import-cancel" type="button">Cancel</button>
			</div>
		</div>
		<form class="ec-event-submission__form" tabindex="-1">
			<input type="url" name="event_link" />
			<div class="ec-event-submission__status"></div>
		</form>
	</div>`;

const initialize = () => {
	document.body.innerHTML = markup;
	jest.isolateModules( () => require( './view.js' ) );
	document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
	return {
		form: document.querySelector( '.ec-event-submission__form' ),
		link: document.querySelector( '[name="event_link"]' ),
		input: document.querySelector(
			'.ec-event-submission__url-import-input'
		),
		button: document.querySelector(
			'.ec-event-submission__url-import-try'
		),
		status: document.querySelector(
			'.ec-event-submission__url-import-status'
		),
		confirm: document.querySelector(
			'.ec-event-submission__url-import-confirm'
		),
	};
};

describe( 'qualified event-source preview', () => {
	afterEach( () => {
		jest.useRealTimers();
		jest.restoreAllMocks();
		document.body.innerHTML = '';
	} );

	it( 'allows the bounded 60-second qualification window before aborting', async () => {
		jest.useFakeTimers();
		global.fetch = jest
			.fn()
			.mockResolvedValue( {} )
			.mockImplementationOnce( ( url, options ) =>
				Promise.resolve( {
					ok: true,
					// The deadline also applies if headers arrive but the body stalls.
					json: () =>
						new Promise( ( resolve, reject ) => {
							options.signal.addEventListener( 'abort', () =>
								reject( new Error( 'aborted' ) )
							);
						} ),
				} )
			);
		const ui = initialize();
		ui.input.value =
			'https://venue.test/events?email=person@example.test#private';
		ui.button.click();
		await jest.advanceTimersByTimeAsync( 59999 );
		expect( ui.status.textContent ).toBe( 'Checking that page…' );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		await jest.advanceTimersByTimeAsync( 1 );

		expect( ui.status.textContent ).toBe(
			"Checking that page took too long. We've added the link below. Upload a flyer or enter the event details below."
		);
		expect( ui.link.value ).toBe( ui.input.value );
		expect( ui.form.ownerDocument.activeElement ).toBe( ui.form );
		expect( ui.button.disabled ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		const [ endpoint, options ] = fetch.mock.calls[ 1 ];
		expect( endpoint ).toBe( '/record-preview-timeout' );
		expect( options.keepalive ).toBe( true );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'nonce' );
		expect( JSON.parse( options.body ) ).toEqual( {
			input: { url: 'https://venue.test/events', duration_ms: 60000 },
		} );
	} );

	it( 'prefills and focuses the manual form when the page has no readable events', async () => {
		global.fetch = jest.fn().mockResolvedValue( {
			ok: false,
			status: 422,
			json: async () => ( { code: 'no_events_found' } ),
		} );
		const ui = initialize();
		ui.form.hidden = true;
		ui.button.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( ui.form.hidden ).toBe( false );
		expect( ui.link.value ).toBe( 'https://venue.test/events' );
		expect( ui.form.ownerDocument.activeElement ).toBe( ui.form );
		expect( ui.status.textContent ).toBe(
			"We couldn't read events from that page. We've added the link below. Upload a flyer or enter the event details below."
		);
		expect( fetch ).toHaveBeenCalledTimes( 1 );

		ui.link.value = 'https://venue.test/my-ticket-link';
		ui.link.focus();
		ui.button.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( ui.link.value ).toBe( 'https://venue.test/my-ticket-link' );
		expect( ui.link.ownerDocument.activeElement ).toBe( ui.link );
		expect( ui.status.textContent ).not.toContain( 'added the link' );
	} );

	it( 'hands off a gateway timeout without reporting a browser abort', async () => {
		global.fetch = jest.fn().mockResolvedValue( {
			ok: false,
			status: 504,
			json: async () => ( {} ),
		} );
		const ui = initialize();
		ui.button.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( ui.link.value ).toBe( ui.input.value );
		expect( ui.form.ownerDocument.activeElement ).toBe( ui.form );
		expect( ui.status.textContent ).toContain( 'took too long' );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not offer submission for an ineligible preview', async () => {
		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			status: 200,
			json: async () => ( {
				success: true,
				recurring_eligible: false,
				warnings: [ 'Unbounded aggregator source.' ],
			} ),
		} );
		const ui = initialize();
		ui.button.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( ui.status.textContent ).toBe( 'Unbounded aggregator source.' );
		expect( ui.confirm.hidden ).toBe( true );
	} );
} );

/**
 * `extrachill/events` rsvp-pass piece, ported from the classic rsvp-pass.js
 * suite (pass watcher, door list and verify page check-in) plus the guest
 * RSVP form and the /guest-list claim page it also drove (extrachill#2030).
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
		getElement: () => ( { ref: global.__ecElement } ),
		withScope: ( callback ) => callback,
	} ),
	{ virtual: true }
);

/**
 * Internal dependencies
 */
const {
	state,
	actions,
	callbacks,
	restUrl,
	countDoorCheckIn,
	doorScanMessage,
	doorAlreadyInText,
	doorCheckInError,
	doorRedeemConfirmed,
	GUEST_LIST_STORAGE_PREFIX,
} = require( './rsvp-pass' );

const REST_ROOT = 'https://events.extrachill.com/wp-json/';
const QR_BASE =
	'https://events.extrachill.com/wp-admin/admin-post.php?action=ec_rsvp_pass_qr&code=';
const PASS_URL =
	REST_ROOT +
	'wp-abilities/v1/abilities/extrachill/get-my-event-pass/run?input%5Bevent_id%5D=';
const REDEEM_URL =
	REST_ROOT + 'wp-abilities/v1/abilities/extrachill/redeem-event-pass/run';

async function flushPromises() {
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
}

function respond( data, ok = true ) {
	return { ok, json: () => Promise.resolve( data ) };
}

function mockFetch( implementation ) {
	global.fetch = jest.fn( implementation );
	window.fetch = global.fetch;
}

function body( call ) {
	return JSON.parse( call[ 1 ].body );
}

/**
 * Seed `state.rsvpPass` as extrachill_events_rsvp_pass_interactivity() does.
 *
 * @param {Object} overrides State overrides.
 */
function seedState( overrides = {} ) {
	state.rsvpPass = {
		restRoot: REST_ROOT,
		nonce: 'rest-nonce',
		qrBaseUrl: QR_BASE,
		eventId: 0,
		issued: false,
		code: '',
		perkText: '',
		qrSrc: null,
		qrShown: false,
		text: {
			sending: 'Sending your pass...',
			success: 'Check your inbox. Your pass is on its way.',
			error: 'Something went wrong. Check your email address and try again.',
			needPw: 'Enter the guest list password.',
			needName: 'Enter your name.',
			badEmail: 'Check the email address, or leave it blank.',
			checkedInAt: 'Checked in %s',
			redeemedAt: 'Redeemed %s',
			redeemed: 'Redeemed',
		},
		...overrides,
	};
}

/**
 * Dispatch the real cross-plugin contract, matching extrachill-users'
 * dispatchAttendanceChanged().
 *
 * @param {Object}  detail
 * @param {number}  detail.eventId  Event post ID.
 * @param {number}  [detail.blogId] Blog ID the event lives on.
 * @param {boolean} detail.marked   Attendance state after the request resolved.
 */
function fireAttendanceChanged( { eventId, blogId = 7, marked } ) {
	document.dispatchEvent(
		new CustomEvent( 'ec:attendance-changed', {
			detail: { eventId, blogId, marked },
		} )
	);
}

describe( 'restUrl', () => {
	it( 'joins pretty and plain REST roots with a query', () => {
		expect(
			restUrl( REST_ROOT, '/extrachill/v1/events/42/guest-rsvp' )
		).toBe( REST_ROOT + 'extrachill/v1/events/42/guest-rsvp' );
		expect(
			restUrl( 'https://x.test/?rest_route=/', 'wp/v2/x', { a: 'b' } )
		).toBe( 'https://x.test/?rest_route=%2Fwp%2Fv2%2Fx&a=b' );
	} );
} );

describe( 'RSVP pass watcher', () => {
	let cleanup;

	function watch( eventId ) {
		seedState( { eventId } );
		cleanup = callbacks.watchRsvpPass();
	}

	afterEach( () => {
		if ( cleanup ) {
			cleanup();
		}
		cleanup = undefined;
	} );

	it( 'reveals the pass after an ec:attendance-changed(marked: true) event', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					issued: true,
					code: 'ABCDE-FGH2J-K3LMN',
					perk_text: 'First beer on Extra Chill',
				} )
			)
		);
		watch( 42 );

		fireAttendanceChanged( { eventId: 42, marked: true } );
		await flushPromises();

		expect( state.rsvpPass.issued ).toBe( true );
		expect( state.rsvpPass.code ).toBe( 'ABCDE-FGH2J-K3LMN' );
		expect( state.rsvpPass.perkText ).toBe( 'First beer on Extra Chill' );
		const [ url, options ] = fetch.mock.calls[ 0 ];
		expect( url ).toBe( PASS_URL + '42' );
		expect( options.method ).toBe( 'GET' );
		expect( options.credentials ).toBe( 'same-origin' );
		expect( options.headers ).toEqual( { 'X-WP-Nonce': 'rest-nonce' } );
	} );

	it( 'reveals the pass when the event id arrives as a string', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( { issued: true, code: 'ABCDE-FGH2J-K3LMN' } )
			)
		);
		watch( '42' );

		fireAttendanceChanged( { eventId: 42, marked: true } );
		await flushPromises();

		expect( fetch ).toHaveBeenCalled();
		expect( state.rsvpPass.issued ).toBe( true );
	} );

	it( 'sets the QR image src from qrBaseUrl + the pass code (slice 2)', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { issued: true, code: 'AB CD/EF' } ) )
		);
		watch( 42 );

		fireAttendanceChanged( { eventId: 42, marked: true } );
		await flushPromises();

		expect( state.rsvpPass.qrShown ).toBe( true );
		expect( state.rsvpPass.qrSrc ).toBe(
			QR_BASE + encodeURIComponent( 'AB CD/EF' )
		);
	} );

	it( 'hides the pass after an ec:attendance-changed(marked: false) event', async () => {
		mockFetch( () => Promise.resolve( respond( { issued: false } ) ) );
		watch( 42 );
		state.rsvpPass.issued = true;

		fireAttendanceChanged( { eventId: 42, marked: false } );
		await flushPromises();

		expect( state.rsvpPass.issued ).toBe( false );
	} );

	it( 'swaps the perk teaser for the pass on mark, and back on unmark', async () => {
		// The teaser binds `hidden` to state.rsvpPass.issued, the card to
		// its negation, so one flag decides both.
		mockFetch( () =>
			Promise.resolve(
				respond( { issued: true, code: 'ABCDE-FGH2J-K3LMN' } )
			)
		);
		watch( 42 );
		fireAttendanceChanged( { eventId: 42, marked: true } );
		await flushPromises();
		expect( state.rsvpPass.issued ).toBe( true );

		fetch.mockImplementation( () =>
			Promise.resolve( respond( { issued: false } ) )
		);
		fireAttendanceChanged( { eventId: 42, marked: false } );
		await flushPromises();
		expect( state.rsvpPass.issued ).toBe( false );
	} );

	it( 'ignores ec:attendance-changed for a different event on the same page load', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { issued: true, code: 'X' } ) )
		);
		watch( 42 );

		fireAttendanceChanged( { eventId: 999, marked: true } );
		await flushPromises();

		expect( fetch ).not.toHaveBeenCalled();
		expect( state.rsvpPass.issued ).toBe( false );
	} );

	it( 'renders correctly once a deliberately slow pass-state fetch resolves — no premature render, no timer guess', async () => {
		let resolveFetch;
		const pending = new Promise( ( resolve ) => {
			resolveFetch = resolve;
		} );
		mockFetch( () => pending );
		watch( 42 );

		fireAttendanceChanged( { eventId: 42, marked: true } );
		await flushPromises();

		// Correctness depends only on real resolution, not on timing.
		expect( state.rsvpPass.issued ).toBe( false );

		resolveFetch( respond( { issued: true, code: 'SLOW-BAR-WIFI' } ) );
		await pending;
		await flushPromises();

		expect( state.rsvpPass.issued ).toBe( true );
		expect( state.rsvpPass.code ).toBe( 'SLOW-BAR-WIFI' );
	} );

	it( 'does nothing when the attendance-changed event never fires — server-rendered pass stands', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { issued: true, code: 'X' } ) )
		);
		watch( 42 );
		state.rsvpPass.issued = true;
		state.rsvpPass.code = 'SERVER-CODE';

		await flushPromises();

		expect( fetch ).not.toHaveBeenCalled();
		expect( state.rsvpPass.issued ).toBe( true );
		expect( state.rsvpPass.code ).toBe( 'SERVER-CODE' );
	} );

	it( 'keeps the pass as it was when the refresh fails', async () => {
		mockFetch( () => Promise.reject( new Error( 'offline' ) ) );
		watch( 42 );
		state.rsvpPass.issued = true;

		expect( () =>
			fireAttendanceChanged( { eventId: 42, marked: false } )
		).not.toThrow();
		await flushPromises();

		expect( state.rsvpPass.issued ).toBe( true );
	} );

	it( 'does not watch without an event id', async () => {
		mockFetch( () => Promise.resolve( respond( { issued: true } ) ) );
		seedState( { eventId: 0 } );

		expect( callbacks.watchRsvpPass() ).toBeUndefined();
		fireAttendanceChanged( { eventId: 0, marked: true } );
		await flushPromises();

		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'requests the pass for the event even when no pass mount is printed', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { issued: true, code: 'X' } ) )
		);
		watch( 999 );

		expect( () =>
			fireAttendanceChanged( { eventId: 999, marked: true } )
		).not.toThrow();
		await flushPromises();

		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( PASS_URL + '999' );
	} );
} );

describe( 'RSVP door list check-in', () => {
	function rowContext( overrides = {} ) {
		return {
			eventId: 42,
			doorGroup: 'ec-door-row-0',
			userId: 7,
			passCode: '',
			busy: false,
			checkedIn: false,
			redeemDisplay: null,
			checkedDisplay: 'none',
			checkedTitle: null,
			...overrides,
		};
	}

	beforeEach( () => seedState() );

	it( 'swaps Check in for a check mark and the green Checked in state on success', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: false,
					redeemed_at: '2026-10-21 19:05:00',
					redeemed_by_user_id: 3,
				} )
			)
		);
		const context = rowContext();
		global.__ecContext = context;

		await actions.redeemDoorRow();

		const [ url, options ] = fetch.mock.calls[ 0 ];
		expect( url ).toBe( REDEEM_URL );
		expect( options.method ).toBe( 'POST' );
		expect( options.headers ).toEqual( {
			'X-WP-Nonce': 'rest-nonce',
			'Content-Type': 'application/json',
		} );
		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, user_id: 7 },
		} );
		expect( context.checkedIn ).toBe( true );
		expect( context.redeemDisplay ).toBe( 'none' );
		expect( context.checkedDisplay ).toBeNull();
		expect( context.checkedTitle ).toBe( 'Checked in 2026-10-21 19:05:00' );
		// Check in is gone from view; Undo is there for whoever tapped
		// (extrachill#2391), so the row is free for the next tap.
		expect( context.undoDisplay ).toBeNull();
		expect( context.busy ).toBe( false );
	} );

	it( 'offers no Undo for a check-in another device already made', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( { already_redeemed: true, redeemed_at: '' } )
			)
		);
		const context = rowContext( { undoDisplay: 'none' } );
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.checkedIn ).toBe( true );
		expect( context.undoDisplay ).toBe( 'none' );
	} );

	it( 'redeems guest list passes by code and leaves no title without a time', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( { already_redeemed: true, redeemed_at: '' } )
			)
		);
		const context = rowContext( { userId: 0, passCode: 'ABCD-EFGH' } );
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, code: 'ABCD-EFGH' },
		} );
		expect( context.checkedIn ).toBe( true );
		expect( context.checkedTitle ).toBeNull();
	} );

	it( 'shows ALREADY IN with the time and source when another phone checked the name in (extrachill#2387)', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: true,
					redeemed_at: '2026-12-18 04:42:00',
					redeemed_time: '10:42 pm',
					name: 'Avery',
				} )
			)
		);
		const context = rowContext( {
			userId: 0,
			passCode: 'AVERY',
			doorSource: 'Wholly Ticket',
			alreadyIn: false,
			alreadyInText: '',
		} );
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.checkedIn ).toBe( true );
		expect( context.redeemDisplay ).toBe( 'none' );
		expect( context.alreadyIn ).toBe( true );
		expect( context.alreadyInText ).toBe(
			'Checked in 10:42 pm · Wholly Ticket'
		);
		// ALREADY IN replaces the plain Checked in button.
		expect( context.checkedDisplay ).toBe( 'none' );
	} );

	it( 'keeps the plain Checked in state, not ALREADY IN, for a fresh check-in', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: false,
					redeemed_at: '2026-12-18 04:42:00',
					redeemed_time: '10:42 pm',
				} )
			)
		);
		const context = rowContext( { doorSource: 'Guest list' } );
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.alreadyIn ).toBe( false );
		expect( context.alreadyInText ).toBe( '' );
		expect( context.checkedDisplay ).toBeNull();
	} );

	it( 'writes the ALREADY IN line from formatted times only (extrachill#2387)', () => {
		expect(
			doorAlreadyInText( { redeemed_time: '10:42 pm' }, 'Door Test Band' )
		).toBe( 'Checked in 10:42 pm · Door Test Band' );
		// A standing list check-in sends redeemed_at already formatted.
		expect( doorAlreadyInText( { redeemed_at: '9:05 pm' }, '' ) ).toBe(
			'Checked in 9:05 pm'
		);
		// A raw MySQL datetime is never shown.
		expect(
			doorAlreadyInText(
				{ redeemed_at: '2026-12-18 04:42:00' },
				'Guest list'
			)
		).toBe( 'Checked in · Guest list' );
		expect( doorAlreadyInText( null, '' ) ).toBe( 'Checked in' );
	} );

	it( 're-enables the Check in button when the request fails', async () => {
		mockFetch( () => Promise.reject( new Error( 'network error' ) ) );
		const context = rowContext();
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.busy ).toBe( false );
		expect( context.checkedIn ).toBe( false );
		expect( context.redeemDisplay ).toBeNull();
	} );

	it( 're-enables the button when the ability answers with an error', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { message: 'Not on the list.' }, false ) )
		);
		const context = rowContext( { userId: 0, passCode: 'REVOKED' } );
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.busy ).toBe( false );
		expect( context.checkedIn ).toBe( false );
	} );

	it( 'says on the row that a tap with no connection did not save (extrachill#2390)', async () => {
		mockFetch( () => Promise.reject( new TypeError( 'Failed to fetch' ) ) );
		const context = rowContext( {
			userId: 0,
			passCode: 'NINA',
			rowError: false,
			rowMessage: '',
		} );
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.rowError ).toBe( true );
		expect( context.rowMessage ).toBe(
			"Didn't save, no connection. Tap to try again."
		);
		// Check in stays, enabled, with no check mark.
		expect( context.busy ).toBe( false );
		expect( context.checkedIn ).toBe( false );
		expect( context.redeemDisplay ).toBeNull();
		expect( context.checkedDisplay ).toBe( 'none' );
	} );

	it( 'clears the error on the next tap and checks in once the server confirms', async () => {
		let resolveFetch;
		mockFetch(
			() =>
				new Promise( ( resolve ) => {
					resolveFetch = resolve;
				} )
		);
		const context = rowContext( {
			rowError: true,
			rowMessage: "Didn't save, no connection. Tap to try again.",
		} );
		global.__ecContext = context;

		const pending = actions.redeemDoorRow();
		// Pending: the button is disabled, the old error is gone, no check mark yet.
		expect( context.busy ).toBe( true );
		expect( context.rowError ).toBe( false );
		expect( context.rowMessage ).toBe( '' );
		expect( context.checkedDisplay ).toBe( 'none' );

		resolveFetch( respond( { already_redeemed: false } ) );
		await pending;

		expect( context.checkedIn ).toBe( true );
		expect( context.checkedDisplay ).toBeNull();
		expect( context.rowError ).toBe( false );
	} );

	it( 'never shows Checked in for a 200 that is not the ability answering', async () => {
		// A captive portal or proxy page: 200 with no JSON body.
		mockFetch( () =>
			Promise.resolve( {
				ok: true,
				json: () => Promise.reject( new SyntaxError( 'not json' ) ),
			} )
		);
		const context = rowContext();
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.checkedIn ).toBe( false );
		expect( context.checkedDisplay ).toBe( 'none' );
		expect( context.redeemDisplay ).toBeNull();
		expect( context.busy ).toBe( false );
		expect( context.rowError ).toBe( true );
	} );

	it( 'shows the server refusal on the row', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { message: 'Not on the list.' }, false ) )
		);
		const context = rowContext( { userId: 0, passCode: 'REVOKED' } );
		global.__ecContext = context;

		await actions.redeemDoorRow();

		expect( context.rowError ).toBe( true );
		expect( context.rowMessage ).toBe(
			"Didn't save: Not on the list. Tap to try again."
		);
	} );

	it( 'does nothing without a pass to redeem, or while a request is in flight', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );

		global.__ecContext = rowContext( { userId: 0, passCode: '' } );
		await actions.redeemDoorRow();
		global.__ecContext = rowContext( { eventId: 0 } );
		await actions.redeemDoorRow();
		global.__ecContext = rowContext( { busy: true } );
		await actions.redeemDoorRow();

		expect( fetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'Door Scan a ticket: vendor barcodes (extrachill#2355)', () => {
	let form;
	let input;
	let rowButton;

	function scanContext() {
		return {
			eventId: 414996,
			scanBusy: false,
			scanMessage: '',
			scanError: false,
			scanSuccess: false,
		};
	}

	beforeEach( () => {
		seedState( {
			text: {
				checkedInAt: 'Checked in %s',
				scanCheckedIn: 'Checked in: %s',
				scanAlreadyAt: '%1$s already checked in at %2$s',
				scanAlready: '%s already checked in',
				scanTicket: 'Ticket',
				scanMiss: 'Not on this list. Search by name.',
				scanRetry: 'Could not check that ticket. Try again.',
			},
		} );
		document.body.innerHTML =
			'<div id="ec-guest-list-door">' +
			'<form data-door-scan><input type="text" name="scan_code"></form>' +
			'<ul><li><button type="button" class="ec-door-list__redeem" data-pass-code="ABCD-2345">Check in</button></li></ul>' +
			'</div>';
		form = document.querySelector( 'form' );
		input = form.querySelector( 'input' );
		rowButton = document.querySelector( 'button' );
		global.__ecElement = form;
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		global.__ecElement = undefined;
	} );

	it( 'redeems the scanned barcode by code on this event and says who came in', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: false,
					redeemed_at: '2026-12-18 02:05:00',
					redeemed_by_user_id: 3,
					name: 'Jo March',
					code: 'ABCD-2345',
					redeemed_time: '8:05 pm',
				} )
			)
		);
		const clicked = jest.fn();
		rowButton.addEventListener( 'click', clicked );
		const context = scanContext();
		global.__ecContext = context;
		input.value = '  WT-0001-AB\n';
		const event = { preventDefault: jest.fn() };

		await actions.scanDoorTicket( event );

		expect( event.preventDefault ).toHaveBeenCalled();
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( REDEEM_URL );
		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 414996, code: 'WT-0001-AB' },
		} );
		expect( context.scanSuccess ).toBe( true );
		expect( context.scanError ).toBe( false );
		expect( context.scanMessage ).toBe( 'Checked in: Jo March' );
		expect( context.scanBusy ).toBe( false );
		expect( input.value ).toBe( '' );
		expect( clicked ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says when an already checked in ticket came in', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: true,
					redeemed_at: '2026-12-18 02:05:00',
					redeemed_by_user_id: 3,
					name: 'Jo March',
					code: 'ZZZZ-9999',
					redeemed_time: '8:05 pm',
				} )
			)
		);
		const context = scanContext();
		global.__ecContext = context;
		input.value = 'WT-0001-AB';

		await actions.scanDoorTicket( {} );

		expect( context.scanSuccess ).toBe( true );
		expect( context.scanMessage ).toBe(
			'Jo March already checked in at 8:05 pm'
		);
	} );

	it( 'tells door staff to search by name when the scan matches nobody', async () => {
		mockFetch( () =>
			Promise.resolve( {
				ok: false,
				status: 404,
				json: () =>
					Promise.resolve( {
						code: 'rsvp_pass_not_found',
						message: 'No pass found for this code.',
					} ),
			} )
		);
		const clicked = jest.fn();
		rowButton.addEventListener( 'click', clicked );
		const context = scanContext();
		global.__ecContext = context;
		input.value = 'OTHER-SHOW-1';

		await actions.scanDoorTicket( {} );

		expect( context.scanError ).toBe( true );
		expect( context.scanSuccess ).toBe( false );
		expect( context.scanMessage ).toBe(
			'Not on this list. Search by name.'
		);
		expect( context.scanBusy ).toBe( false );
		expect( input.value ).toBe( '' );
		expect( clicked ).not.toHaveBeenCalled();
	} );

	it( 'shows any other refusal as the server says it', async () => {
		mockFetch( () =>
			Promise.resolve( {
				ok: false,
				status: 403,
				json: () =>
					Promise.resolve( {
						code: 'rest_forbidden',
						message: 'You cannot check guests in for this event.',
					} ),
			} )
		);
		const context = scanContext();
		global.__ecContext = context;
		input.value = 'WT-0001-AB';

		await actions.scanDoorTicket( {} );

		expect( context.scanMessage ).toBe(
			'You cannot check guests in for this event.'
		);
	} );

	it( 'asks for a retry when the request never reaches the server', async () => {
		mockFetch( () => Promise.reject( new TypeError( 'offline' ) ) );
		const context = scanContext();
		global.__ecContext = context;
		input.value = 'WT-0001-AB';

		await actions.scanDoorTicket( {} );

		expect( context.scanError ).toBe( true );
		expect( context.scanMessage ).toBe(
			'Could not check that ticket. Try again.'
		);
	} );

	it( 'ignores an empty scan and a scan while one is in flight', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );
		const context = scanContext();
		global.__ecContext = context;

		input.value = '   ';
		await actions.scanDoorTicket( {} );
		context.scanBusy = true;
		input.value = 'WT-0001-AB';
		await actions.scanDoorTicket( {} );

		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'falls back to Ticket and no time when the response has neither', () => {
		expect( doorScanMessage( { already_redeemed: false } ) ).toBe(
			'Checked in: Ticket'
		);
		expect(
			doorScanMessage( { already_redeemed: true, name: 'Jo' } )
		).toBe( 'Jo already checked in' );
	} );
} );

describe( 'RSVP door list group row: X of N in (extrachill#2178)', () => {
	function groupContext( overrides = {} ) {
		return {
			eventId: 42,
			doorGroup: '3',
			busy: false,
			groupTotal: 3,
			groupCheckedIn: 0,
			groupQueue: [
				{ userId: 0, passCode: 'MIKE' },
				{ userId: 0, passCode: 'MIKE1' },
				{ userId: 0, passCode: 'MIKE2' },
			],
			groupStatus: '0 of 3 in',
			checkedIn: false,
			redeemDisplay: null,
			checkedDisplay: 'none',
			...overrides,
		};
	}

	function groupRow() {
		const row = document.createElement( 'li' );
		row.innerHTML =
			'<button type="button">Check in one more</button>' +
			'<form><label>Mike +1 <input name="names[MIKE1]" data-pass-code="MIKE1"></label>' +
			'<label>Mike +2 <input name="names[MIKE2]" data-pass-code="MIKE2"></label></form>';
		document.body.appendChild( row );
		return row;
	}

	beforeEach( () => {
		seedState();
		state.rsvpPass.text.groupCount = '%1$d of %2$d in';
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		global.__ecElement = undefined;
	} );

	it( 'checks in one pass per tap, primary first, and counts it', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { already_redeemed: false } ) )
		);
		const row = groupRow();
		global.__ecElement = row.querySelector( 'button' );
		const context = groupContext();
		global.__ecContext = context;

		await actions.redeemDoorGroupNext();

		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( REDEEM_URL );
		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, code: 'MIKE' },
		} );
		expect( context.groupStatus ).toBe( '1 of 3 in' );
		expect( context.groupQueue ).toHaveLength( 2 );
		expect( context.busy ).toBe( false );
		expect( context.checkedIn ).toBe( false );
		expect( context.redeemDisplay ).toBeNull();

		await actions.redeemDoorGroupNext();

		expect( body( fetch.mock.calls[ 1 ] ) ).toEqual( {
			input: { event_id: 42, code: 'MIKE1' },
		} );
		expect( context.groupStatus ).toBe( '2 of 3 in' );
		const field = row.querySelector( '[data-pass-code="MIKE1"]' );
		expect( field.disabled ).toBe( true );
		expect( field.closest( 'label' ).hidden ).toBe( true );
		expect( row.querySelector( '[data-pass-code="MIKE2"]' ).disabled ).toBe(
			false
		);
	} );

	it( 'shows All checked in once the last pass is in', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { already_redeemed: false } ) )
		);
		const context = groupContext( {
			groupCheckedIn: 2,
			groupQueue: [ { userId: 7, passCode: '' } ],
			groupStatus: '2 of 3 in',
		} );
		global.__ecContext = context;

		await actions.redeemDoorGroupNext();

		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, user_id: 7 },
		} );
		expect( context.groupStatus ).toBe( '3 of 3 in' );
		expect( context.checkedIn ).toBe( true );
		expect( context.redeemDisplay ).toBe( 'none' );
		expect( context.checkedDisplay ).toBeNull();
	} );

	it( 'counts a pass another device already checked in and lets the next one in', async () => {
		const answers = [
			{ already_redeemed: true },
			{ already_redeemed: false },
		];
		mockFetch( () => Promise.resolve( respond( answers.shift() ) ) );
		const context = groupContext();
		global.__ecContext = context;

		await actions.redeemDoorGroupNext();

		expect( fetch ).toHaveBeenCalledTimes( 2 );
		expect( body( fetch.mock.calls[ 1 ] ) ).toEqual( {
			input: { event_id: 42, code: 'MIKE1' },
		} );
		expect( context.groupStatus ).toBe( '2 of 3 in' );
		expect( context.groupQueue ).toEqual( [
			{ userId: 0, passCode: 'MIKE2' },
		] );
	} );

	it( 'keeps the pass in the queue when the request fails', async () => {
		mockFetch( () => Promise.reject( new Error( 'network error' ) ) );
		const context = groupContext();
		global.__ecContext = context;

		await actions.redeemDoorGroupNext();

		expect( context.busy ).toBe( false );
		expect( context.groupQueue ).toHaveLength( 3 );
		expect( context.groupStatus ).toBe( '0 of 3 in' );
		expect( context.rowError ).toBe( true );
		expect( context.rowMessage ).toBe(
			"Didn't save, no connection. Tap to try again."
		);
		expect( context.checkedDisplay ).toBe( 'none' );
	} );

	it( 'clears the group row error once a retry saves', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { already_redeemed: false } ) )
		);
		const context = groupContext( {
			rowError: true,
			rowMessage: "Didn't save, no connection. Tap to try again.",
		} );
		global.__ecContext = context;

		await actions.redeemDoorGroupNext();

		expect( context.rowError ).toBe( false );
		expect( context.rowMessage ).toBe( '' );
		expect( context.groupStatus ).toBe( '1 of 3 in' );
	} );

	it( 'does nothing with an empty queue, no event, or a request in flight', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );

		global.__ecContext = groupContext( { groupQueue: [] } );
		await actions.redeemDoorGroupNext();
		global.__ecContext = groupContext( { eventId: 0 } );
		await actions.redeemDoorGroupNext();
		global.__ecContext = groupContext( { busy: true } );
		await actions.redeemDoorGroupNext();

		expect( fetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'Door check-in errors (extrachill#2390)', () => {
	beforeEach( () => seedState() );

	it( 'only a real redeem-event-pass answer confirms a check-in', () => {
		expect( doorRedeemConfirmed( { already_redeemed: false } ) ).toBe(
			true
		);
		expect( doorRedeemConfirmed( { already_redeemed: true } ) ).toBe(
			true
		);
		expect( doorRedeemConfirmed( null ) ).toBe( false );
		expect( doorRedeemConfirmed( {} ) ).toBe( false );
		expect( doorRedeemConfirmed( '<html>' ) ).toBe( false );
	} );

	it( 'tells no connection from a server refusal, with translated copy', () => {
		expect(
			doorCheckInError(
				Object.assign( new TypeError( 'Failed to fetch' ), {
					offline: true,
				} )
			)
		).toBe( "Didn't save, no connection. Tap to try again." );
		expect( doorCheckInError( new Error( 'Not on the list.' ) ) ).toBe(
			"Didn't save: Not on the list. Tap to try again."
		);
		expect( doorCheckInError( undefined ) ).toBe(
			"Didn't save, no connection. Tap to try again."
		);
		expect(
			doorCheckInError(
				Object.assign( new Error( '' ), { status: 500 } )
			)
		).toBe( "Didn't save. Tap to try again." );

		state.rsvpPass.text.doorOffline = 'Sin conexión.';
		expect(
			doorCheckInError(
				Object.assign( new Error( 'x' ), { offline: true } )
			)
		).toBe( 'Sin conexión.' );
	} );
} );

describe( 'Door view headcount (extrachill#2231)', () => {
	function doorMarkup() {
		document.body.innerHTML =
			'<div id="ec-guest-list-door">' +
			'<strong data-door-count="all" data-in="1" data-total="7">1 of 7 in</strong>' +
			'<details open data-door-section="guest_list">' +
			'<summary><span data-door-count="section" data-in="0" data-total="3">0 of 3 in</span></summary>' +
			'<ul><li class="ec-door-list__row" id="jake"><button type="button" id="jake-button">Check in one more</button></li>' +
			'<li class="ec-door-list__row" id="amy"><button type="button" id="amy-button">Check in</button></li></ul>' +
			'</details>' +
			'<details open data-door-section="tickets">' +
			'<summary><span data-door-count="section" data-in="1" data-total="4">1 of 4 in</span></summary>' +
			'</details>' +
			'</div>';
	}

	function counts() {
		return Array.from(
			document.querySelectorAll( '[data-door-count]' )
		).map( ( el ) => el.textContent );
	}

	beforeEach( () => {
		seedState();
		doorMarkup();
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		global.__ecElement = undefined;
	} );

	it( 'counts one person in on the header and in the row section only', () => {
		countDoorCheckIn( document.getElementById( 'jake' ), false );

		expect( counts() ).toEqual( [ '2 of 7 in', '1 of 3 in', '1 of 4 in' ] );
		expect(
			document.getElementById( 'jake' ).hasAttribute( 'data-door-in' )
		).toBe( false );

		countDoorCheckIn( document.getElementById( 'jake' ), true );
		expect( counts() ).toEqual( [ '3 of 7 in', '2 of 3 in', '1 of 4 in' ] );
		expect(
			document.getElementById( 'jake' ).hasAttribute( 'data-door-in' )
		).toBe( true );
		expect(
			document
				.querySelector( '[data-door-count="all"]' )
				.getAttribute( 'data-in' )
		).toBe( '3' );
	} );

	it( 'never counts past the total and ignores a missing row', () => {
		const section = document.querySelector(
			'[data-door-section="guest_list"] [data-door-count="section"]'
		);
		section.setAttribute( 'data-in', '3' );
		countDoorCheckIn( document.getElementById( 'amy' ), true );
		expect( section.textContent ).toBe( '3 of 3 in' );

		countDoorCheckIn( null, true );
		expect(
			document.querySelector( '[data-door-count="all"]' ).textContent
		).toBe( '2 of 7 in' );
	} );

	it( 'counts a band guest on every counter of that band only (extrachill#2389)', () => {
		document.body.innerHTML =
			'<div id="ec-guest-list-door">' +
			'<strong data-door-count="all" data-in="0" data-total="10">0 of 10 in</strong>' +
			'<details open data-door-section="guest_list">' +
			'<summary><span data-door-count="section" data-in="0" data-total="10">0 of 10 in</span></summary>' +
			'<ul><li class="ec-door-list__row" id="ray" data-door-band="door test band">Ray <span data-door-count="band" data-door-band="door test band" data-in="7" data-total="8">7 of 8 in</span></li>' +
			'<li class="ec-door-list__row" id="amy" data-door-band="door test band">Amy <span data-door-count="band" data-door-band="door test band" data-in="7" data-total="8">7 of 8 in</span></li>' +
			'<li class="ec-door-list__row" id="sam" data-door-band="slim soul">Sam <span data-door-count="band" data-door-band="slim soul" data-in="0" data-total="2">0 of 2 in</span></li>' +
			'<li class="ec-door-list__row" id="pat">Pat</li></ul>' +
			'</details>' +
			'</div>';

		countDoorCheckIn( document.getElementById( 'ray' ), true );
		expect( counts() ).toEqual( [
			'1 of 10 in',
			'1 of 10 in',
			'8 of 8 in',
			'8 of 8 in',
			'0 of 2 in',
		] );

		countDoorCheckIn( document.getElementById( 'pat' ), true );
		countDoorCheckIn( document.getElementById( 'amy' ), true );
		expect( counts() ).toEqual( [
			'3 of 10 in',
			'3 of 10 in',
			'8 of 8 in',
			'8 of 8 in',
			'0 of 2 in',
		] );
	} );

	it( 'Check in counts the row once, not again for a row already in', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { already_redeemed: false } ) )
		);
		global.__ecElement = document.getElementById( 'amy-button' );
		const context = {
			eventId: 42,
			userId: 0,
			passCode: 'AMY',
			busy: false,
			checkedIn: false,
		};
		global.__ecContext = context;

		await actions.redeemDoorRow();
		expect( counts() ).toEqual( [ '2 of 7 in', '1 of 3 in', '1 of 4 in' ] );
		expect(
			document.getElementById( 'amy' ).hasAttribute( 'data-door-in' )
		).toBe( true );

		context.busy = false;
		await actions.redeemDoorRow();
		expect( counts() ).toEqual( [ '2 of 7 in', '1 of 3 in', '1 of 4 in' ] );
	} );

	it( 'Check in one more counts each pass and dims the row when all are in', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { already_redeemed: false } ) )
		);
		global.__ecElement = document.getElementById( 'jake-button' );
		const context = {
			eventId: 42,
			busy: false,
			groupTotal: 2,
			groupCheckedIn: 0,
			groupQueue: [
				{ userId: 0, passCode: 'JAKE' },
				{ userId: 0, passCode: 'JAKE1' },
			],
		};
		global.__ecContext = context;

		await actions.redeemDoorGroupNext();
		expect( counts() ).toEqual( [ '2 of 7 in', '1 of 3 in', '1 of 4 in' ] );
		expect(
			document.getElementById( 'jake' ).hasAttribute( 'data-door-in' )
		).toBe( false );

		context.busy = false;
		await actions.redeemDoorGroupNext();
		expect( counts() ).toEqual( [ '3 of 7 in', '2 of 3 in', '1 of 4 in' ] );
		expect(
			document.getElementById( 'jake' ).hasAttribute( 'data-door-in' )
		).toBe( true );
	} );
} );

describe( 'RSVP verify page redeem (slice 2, QR scan-to-redeem)', () => {
	function resultContext( overrides = {} ) {
		return {
			eventId: 42,
			userId: 7,
			passCode: '',
			busy: false,
			redeemed: false,
			status: '',
			redeemDisplay: null,
			...overrides,
		};
	}

	beforeEach( () => seedState() );

	it( 'reveals the redeemed status and removes the button on success', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: false,
					redeemed_at: '2026-10-21 19:05:00',
					redeemed_by_user_id: 3,
				} )
			)
		);
		const context = resultContext();
		global.__ecContext = context;

		await actions.redeemVerifyResult();

		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( REDEEM_URL );
		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, user_id: 7 },
		} );
		expect( context.redeemDisplay ).toBe( 'none' );
		expect( context.redeemed ).toBe( true );
		expect( context.status ).toBe( 'Redeemed 2026-10-21 19:05:00' );
	} );

	it( 'shows "already redeemed" on a second scan without erroring — the exact acceptance scenario', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: true,
					redeemed_at: '2026-10-21 19:05:00',
					redeemed_by_user_id: 3,
				} )
			)
		);
		const context = resultContext();
		global.__ecContext = context;

		await actions.redeemVerifyResult();

		expect( context.status ).toBe( 'Redeemed 2026-10-21 19:05:00' );
	} );

	it( 'checks in an owner-list pass by code and says Redeemed without a time', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );
		const context = resultContext( { userId: 0, passCode: 'OWNER-CODE' } );
		global.__ecContext = context;

		await actions.redeemVerifyResult();

		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, code: 'OWNER-CODE' },
		} );
		expect( context.status ).toBe( 'Redeemed' );
	} );

	it( 're-enables the Redeem button when the request fails', async () => {
		mockFetch( () => Promise.reject( new Error( 'network error' ) ) );
		const context = resultContext();
		global.__ecContext = context;

		await actions.redeemVerifyResult();

		expect( context.busy ).toBe( false );
		expect( context.redeemed ).toBe( false );
	} );

	it( 'does nothing when the result has no pass to redeem', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );
		global.__ecContext = resultContext( { userId: 0 } );

		await expect( actions.redeemVerifyResult() ).resolves.toBeUndefined();
		expect( fetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'Guest RSVP form', () => {
	let form;

	function formContext() {
		return {
			route: 'extrachill/v1/events/42/guest-rsvp',
			busy: false,
			done: false,
			message: '',
			success: false,
			error: false,
		};
	}

	function submit( context ) {
		global.__ecContext = context;
		global.__ecElement = form;
		const event = { preventDefault: jest.fn() };
		const result = actions.submitGuestRsvp( event );
		expect( event.preventDefault ).toHaveBeenCalled();
		return result;
	}

	beforeEach( () => {
		seedState( { eventId: 42 } );
		document.body.innerHTML = `
			<form class="ec-rsvp-guest" novalidate>
				<input type="email" name="email" required>
				<input type="hidden" name="cf-turnstile-response" value="ts-token">
				<button type="submit">Get my pass</button>
			</form>`;
		form = document.querySelector( 'form' );
		window.history.replaceState( null, '', '/events/show/' );
		delete window.turnstile;
	} );

	it( 'rejects a missing email without a request', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );
		const context = formContext();

		await submit( context );

		expect( fetch ).not.toHaveBeenCalled();
		expect( context.error ).toBe( true );
		expect( context.message ).toBe(
			'Something went wrong. Check your email address and try again.'
		);
	} );

	it( 'asks for the password on a gated list', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );
		form.insertAdjacentHTML(
			'afterbegin',
			'<input type="password" name="password">'
		);
		form.querySelector( 'input[name="email"]' ).value = 'fan@example.com';
		const context = formContext();

		await submit( context );

		expect( fetch ).not.toHaveBeenCalled();
		expect( context.message ).toBe( 'Enter the guest list password.' );
	} );

	it( 'posts email, token, password, referrer-free utm and confirms by email only', async () => {
		let resolveFetch;
		mockFetch(
			() =>
				new Promise( ( resolve ) => {
					resolveFetch = resolve;
				} )
		);
		window.history.replaceState(
			null,
			'',
			'/events/show/?utm_source=ig&utm_medium=story&other=1'
		);
		form.insertAdjacentHTML(
			'afterbegin',
			'<input type="password" name="password" value="secret">'
		);
		form.querySelector( 'input[name="email"]' ).value = ' fan@example.com ';
		const context = formContext();

		const done = submit( context );
		expect( context.busy ).toBe( true );
		expect( context.message ).toBe( 'Sending your pass...' );
		expect( context.success || context.error ).toBe( false );

		resolveFetch( respond( { status: 'rsvped' } ) );
		await done;

		const [ url, options ] = fetch.mock.calls[ 0 ];
		expect( url ).toBe( REST_ROOT + 'extrachill/v1/events/42/guest-rsvp' );
		expect( options.method ).toBe( 'POST' );
		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			email: 'fan@example.com',
			turnstile_response: 'ts-token',
			password: 'secret',
			utm: { utm_source: 'ig', utm_medium: 'story' },
		} );
		expect( context.done ).toBe( true );
		expect( context.success ).toBe( true );
		expect( context.message ).toBe(
			'Check your inbox. Your pass is on its way.'
		);
	} );

	it( 'shows the route error, re-enables the button and resets Turnstile', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( { message: 'The guest list is full.' }, false )
			)
		);
		window.turnstile = { reset: jest.fn() };
		form.querySelector( 'input[name="email"]' ).value = 'fan@example.com';
		const context = formContext();

		await submit( context );

		expect( context.busy ).toBe( false );
		expect( context.done ).toBe( false );
		expect( context.error ).toBe( true );
		expect( context.message ).toBe( 'The guest list is full.' );
		expect( window.turnstile.reset ).toHaveBeenCalled();
	} );

	it( 'falls back to the generic error when the network fails', async () => {
		mockFetch( () => Promise.reject( new Error( '' ) ) );
		form.querySelector( 'input[name="email"]' ).value = 'fan@example.com';
		const context = formContext();

		await submit( context );

		expect( context.message ).toBe(
			'Something went wrong. Check your email address and try again.'
		);
	} );
} );

describe( '/guest-list claim page', () => {
	const STORAGE_KEY = GUEST_LIST_STORAGE_PREFIX + 42;
	let form;

	function pageContext( overrides = {} ) {
		return {
			eventId: 42,
			route: 'extrachill/v1/events/42/guest-list-pass',
			hasPass: false,
			code: '',
			name: '',
			qrSrc: null,
			teaserHidden: false,
			formHidden: false,
			busy: false,
			message: '',
			success: false,
			error: false,
			...overrides,
		};
	}

	function submit( context ) {
		global.__ecContext = context;
		global.__ecElement = form;
		return actions.submitGuestListClaim( { preventDefault: jest.fn() } );
	}

	beforeEach( () => {
		seedState( { eventId: 42 } );
		window.localStorage.clear();
		window.history.replaceState( null, '', '/events/show/guest-list/' );
		document.body.innerHTML = `
			<form class="ec-rsvp-guest" data-mode="guest-list" novalidate>
				<input type="text" name="name">
				<input type="password" name="password">
				<input type="email" name="email">
			</form>`;
		form = document.querySelector( 'form' );
		delete window.turnstile;
	} );

	it( 'shows a pass stored on this phone', () => {
		window.localStorage.setItem( STORAGE_KEY, 'STORED-CODE' );
		window.localStorage.setItem( STORAGE_KEY + ':name', 'Jane' );
		const context = pageContext();
		global.__ecContext = context;

		callbacks.initGuestListPage();

		expect( context.hasPass ).toBe( true );
		expect( context.code ).toBe( 'STORED-CODE' );
		expect( context.name ).toBe( 'Jane' );
		expect( context.qrSrc ).toBe( QR_BASE + 'STORED-CODE' );
		expect( context.formHidden ).toBe( true );
		expect( context.teaserHidden ).toBe( true );
	} );

	it.each( [
		'guest=Sam%20Lee',
		'name=Sam%20Lee',
		'guest=Sam%20Lee&name=Old',
	] )( 'hydrates a pass link and cleans up the URL (%s)', ( nameParams ) => {
		window.history.replaceState(
			null,
			'',
			`/events/show/guest-list/?pass=LINK%20CODE&${ nameParams }&utm_source=sms`
		);
		const context = pageContext( {
			teaserHidden: true,
			formHidden: true,
		} );
		global.__ecContext = context;

		callbacks.initGuestListPage();

		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBe(
			'LINK CODE'
		);
		expect( window.location.search ).toBe( '?utm_source=sms' );
		expect( context.code ).toBe( 'LINK CODE' );
		expect( window.localStorage.getItem( STORAGE_KEY + ':name' ) ).toBe(
			'Sam Lee'
		);
		expect( context.name ).toBe( 'Sam Lee' );
		expect( context.qrSrc ).toBe(
			QR_BASE + encodeURIComponent( 'LINK CODE' )
		);
	} );

	it( 'leaves the form alone with nothing stored', () => {
		const context = pageContext();
		global.__ecContext = context;

		callbacks.initGuestListPage();

		expect( context.hasPass ).toBe( false );
		expect( context.formHidden ).toBe( false );
	} );

	it( 'forgets a pass whose QR no longer loads and offers the form again', () => {
		window.localStorage.setItem( STORAGE_KEY, 'REVOKED' );
		const context = pageContext();
		global.__ecContext = context;
		callbacks.initGuestListPage();

		actions.forgetGuestListPass();

		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBeNull();
		expect( context.hasPass ).toBe( false );
		expect( context.formHidden ).toBe( false );
		expect( context.teaserHidden ).toBe( false );
	} );

	it( 'ignores a QR error before any pass is shown', () => {
		window.localStorage.setItem( STORAGE_KEY + ':name', 'Keep' );
		const context = pageContext( { formHidden: true } );
		global.__ecContext = context;

		actions.forgetGuestListPass();

		expect( context.formHidden ).toBe( true );
		expect( window.localStorage.getItem( STORAGE_KEY + ':name' ) ).toBe(
			'Keep'
		);
	} );

	it( 'validates name, password and email before asking the server', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );
		const context = pageContext();

		await submit( context );
		expect( context.message ).toBe( 'Enter your name.' );

		form.querySelector( 'input[name="name"]' ).value = 'Jane';
		await submit( context );
		expect( context.message ).toBe( 'Enter the guest list password.' );

		form.querySelector( 'input[name="password"]' ).value = 'secret';
		form.querySelector( 'input[name="email"]' ).value = 'not-an-email';
		await submit( context );
		expect( context.message ).toBe(
			'Check the email address, or leave it blank.'
		);
		expect( context.error ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'claims a pass, keeps it on this phone and shows it', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { code: 'NEW-CODE', name: 'Jane D.' } ) )
		);
		form.querySelector( 'input[name="name"]' ).value = ' Jane ';
		form.querySelector( 'input[name="password"]' ).value = 'secret';
		form.querySelector( 'input[name="email"]' ).value = 'jane@example.com';
		const context = pageContext();

		await submit( context );

		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe(
			REST_ROOT + 'extrachill/v1/events/42/guest-list-pass'
		);
		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			name: 'Jane',
			password: 'secret',
			turnstile_response: '',
			email: 'jane@example.com',
		} );
		expect( window.localStorage.getItem( STORAGE_KEY ) ).toBe( 'NEW-CODE' );
		expect( window.localStorage.getItem( STORAGE_KEY + ':name' ) ).toBe(
			'Jane D.'
		);
		expect( context.hasPass ).toBe( true );
		expect( context.name ).toBe( 'Jane D.' );
		expect( context.formHidden ).toBe( true );
		expect( context.message ).toBe( '' );
	} );

	it( 'treats a response without a code as an error', async () => {
		mockFetch( () => Promise.resolve( respond( {} ) ) );
		window.turnstile = { reset: jest.fn() };
		form.querySelector( 'input[name="name"]' ).value = 'Jane';
		form.querySelector( 'input[name="password"]' ).value = 'secret';
		const context = pageContext();

		await submit( context );

		expect( context.hasPass ).toBe( false );
		expect( context.busy ).toBe( false );
		expect( context.message ).toBe(
			'Something went wrong. Check your email address and try again.'
		);
		expect( window.turnstile.reset ).toHaveBeenCalled();
	} );

	it( 'shows a wrong password from the route', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( { message: 'That password is not right.' }, false )
			)
		);
		form.querySelector( 'input[name="name"]' ).value = 'Jane';
		form.querySelector( 'input[name="password"]' ).value = 'nope';
		const context = pageContext();

		await submit( context );

		expect( context.message ).toBe( 'That password is not right.' );
		expect( context.error ).toBe( true );
	} );
} );

describe( 'Door Undo a mis-tapped check-in (extrachill#2391)', () => {
	function doorMarkup() {
		document.body.innerHTML =
			'<div id="ec-guest-list-door">' +
			'<strong data-door-count="all" data-in="3" data-total="7">3 of 7 in</strong>' +
			'<details open data-door-section="guest_list">' +
			'<summary><span data-door-count="section" data-in="2" data-total="3">2 of 3 in</span></summary>' +
			'<ul>' +
			'<li id="morgan" data-door-in><button type="button" id="morgan-undo">Undo</button></li>' +
			'<li id="jake" data-door-in><button type="button" id="jake-undo">Undo</button>' +
			'<label hidden>Jake +1 <input type="text" data-pass-code="JAKE1" disabled></label></li>' +
			'</ul>' +
			'</details>' +
			'</div>';
	}

	function counts() {
		return Array.from(
			document.querySelectorAll( '[data-door-count]' )
		).map( ( el ) => el.textContent );
	}

	beforeEach( () => {
		seedState( { text: { groupCount: '%1$d of %2$d in' } } );
		doorMarkup();
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		global.__ecElement = undefined;
	} );

	it( 'undoes the row in one tap: Check in is back and the counts drop by one', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( {
					already_redeemed: false,
					undone: true,
					code: 'MORGAN',
				} )
			)
		);
		global.__ecElement = document.getElementById( 'morgan-undo' );
		const context = {
			eventId: 42,
			userId: 0,
			passCode: 'MORGAN',
			busy: false,
			checkedIn: true,
			redeemDisplay: 'none',
			checkedDisplay: null,
			checkedTitle: 'Checked in 9:41 pm',
			undoDisplay: null,
		};
		global.__ecContext = context;

		await actions.undoDoorRow();

		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( REDEEM_URL );
		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, code: 'MORGAN', undo: true },
		} );
		expect( context.checkedIn ).toBe( false );
		expect( context.redeemDisplay ).toBeNull();
		expect( context.checkedDisplay ).toBe( 'none' );
		expect( context.checkedTitle ).toBeNull();
		expect( context.undoDisplay ).toBe( 'none' );
		expect( context.busy ).toBe( false );
		expect( counts() ).toEqual( [ '2 of 7 in', '1 of 3 in' ] );
		expect(
			document.getElementById( 'morgan' ).hasAttribute( 'data-door-in' )
		).toBe( false );
	} );

	it( 'undoes an account check-in by user ID', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( { already_redeemed: false, undone: true } )
			)
		);
		global.__ecElement = document.getElementById( 'morgan-undo' );
		global.__ecContext = {
			eventId: 42,
			userId: 7,
			passCode: '',
			busy: false,
			checkedIn: true,
		};

		await actions.undoDoorRow();

		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, user_id: 7, undo: true },
		} );
	} );

	it( 'Check in after an undo counts the right person in', async () => {
		mockFetch( ( url, options ) =>
			Promise.resolve(
				respond(
					JSON.parse( options.body ).input.undo
						? { already_redeemed: false, undone: true }
						: { already_redeemed: false }
				)
			)
		);
		global.__ecElement = document.getElementById( 'morgan-undo' );
		const context = {
			eventId: 42,
			userId: 0,
			passCode: 'MORGAN',
			busy: false,
			checkedIn: true,
			undoDisplay: null,
		};
		global.__ecContext = context;

		await actions.undoDoorRow();
		await actions.redeemDoorRow();

		expect( context.checkedIn ).toBe( true );
		expect( context.undoDisplay ).toBeNull();
		expect( counts() ).toEqual( [ '3 of 7 in', '2 of 3 in' ] );
	} );

	it( 'hides Undo when the server refuses, and keeps the row checked in', async () => {
		mockFetch( () =>
			Promise.resolve(
				Object.assign(
					respond(
						{
							code: 'check_in_undo_forbidden',
							message:
								'Only a manager can undo this check-in now.',
						},
						false
					),
					{ status: 403 }
				)
			)
		);
		global.__ecElement = document.getElementById( 'morgan-undo' );
		const context = {
			eventId: 42,
			userId: 0,
			passCode: 'MORGAN',
			busy: false,
			checkedIn: true,
			undoDisplay: null,
		};
		global.__ecContext = context;

		await actions.undoDoorRow();

		expect( context.checkedIn ).toBe( true );
		expect( context.undoDisplay ).toBe( 'none' );
		expect( context.busy ).toBe( false );
		expect( counts() ).toEqual( [ '3 of 7 in', '2 of 3 in' ] );
	} );

	it( 'leaves Undo to try again after a network error, and ignores taps while busy', async () => {
		mockFetch( () => Promise.reject( new Error( 'offline' ) ) );
		global.__ecElement = document.getElementById( 'morgan-undo' );
		const context = {
			eventId: 42,
			userId: 0,
			passCode: 'MORGAN',
			busy: false,
			checkedIn: true,
			undoDisplay: null,
		};
		global.__ecContext = context;

		await actions.undoDoorRow();
		expect( context.undoDisplay ).toBeNull();
		expect( context.checkedIn ).toBe( true );

		context.busy = true;
		await actions.undoDoorRow();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'group Undo takes back the last pass in and puts it first in line', async () => {
		mockFetch( () =>
			Promise.resolve(
				respond( { already_redeemed: false, undone: true } )
			)
		);
		global.__ecElement = document.getElementById( 'jake-undo' );
		const context = {
			eventId: 42,
			busy: false,
			groupTotal: 2,
			groupCheckedIn: 2,
			groupQueue: [],
			groupUndo: [
				{ userId: 0, passCode: 'JAKE' },
				{ userId: 0, passCode: 'JAKE1' },
			],
			checkedIn: true,
			redeemDisplay: 'none',
			checkedDisplay: null,
			undoDisplay: null,
		};
		global.__ecContext = context;

		await actions.undoDoorGroupLast();

		expect( body( fetch.mock.calls[ 0 ] ) ).toEqual( {
			input: { event_id: 42, code: 'JAKE1', undo: true },
		} );
		expect( context.groupCheckedIn ).toBe( 1 );
		expect( context.groupStatus ).toBe( '1 of 2 in' );
		expect( context.groupQueue ).toEqual( [
			{ userId: 0, passCode: 'JAKE1' },
		] );
		expect( context.groupUndo ).toEqual( [
			{ userId: 0, passCode: 'JAKE' },
		] );
		expect( context.checkedIn ).toBe( false );
		expect( context.redeemDisplay ).toBeNull();
		expect( context.checkedDisplay ).toBe( 'none' );
		expect( context.undoDisplay ).toBeNull();
		expect( counts() ).toEqual( [ '2 of 7 in', '1 of 3 in' ] );
		const field = document.querySelector( 'input[data-pass-code="JAKE1"]' );
		expect( field.disabled ).toBe( false );
		expect( field.closest( 'label' ).hidden ).toBe( false );

		await actions.undoDoorGroupLast();
		expect( context.groupUndo ).toEqual( [] );
		expect( context.undoDisplay ).toBe( 'none' );
		expect( context.groupQueue.map( ( pass ) => pass.passCode ) ).toEqual( [
			'JAKE',
			'JAKE1',
		] );

		await actions.undoDoorGroupLast();
		expect( fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'Check in one more makes the tapped pass undoable', async () => {
		mockFetch( () =>
			Promise.resolve( respond( { already_redeemed: false } ) )
		);
		global.__ecElement = document.getElementById( 'jake-undo' );
		const context = {
			eventId: 42,
			busy: false,
			groupTotal: 2,
			groupCheckedIn: 0,
			groupQueue: [ { userId: 0, passCode: 'JAKE' } ],
			groupUndo: [],
			undoDisplay: 'none',
		};
		global.__ecContext = context;

		await actions.redeemDoorGroupNext();

		expect( context.groupUndo ).toEqual( [
			{ userId: 0, passCode: 'JAKE' },
		] );
		expect( context.undoDisplay ).toBeNull();
	} );
} );

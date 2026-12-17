/**
 * `extrachill/events` piece: RSVP pass, guest list claims and check-in.
 *
 * Replaces the classic RSVP pass script (extrachill#2030). Server
 * half: inc/core/interactivity-rsvp-pass.php, which prints the shared
 * `state.rsvpPass` ({ restRoot, nonce, qrBaseUrl, text, eventId, issued,
 * code, perkText, qrSrc, qrShown }) and every renderer's context, then runs
 * the markup through extrachill_events_interactivity_render() so the first
 * paint is fully server-rendered.
 *
 * Surfaces:
 * - Attendee pass card (templates/rsvp-pass.php): listens for
 *   `ec:attendance-changed`, the DOM CustomEvent extrachill-users'
 *   attendance button dispatches on `document` after a mark/unmark request
 *   RESOLVES (never optimistically, never on a timer), then reads the pass
 *   back from extrachill/get-my-event-pass. Harmless when the event never
 *   fires: the server-rendered pass stands.
 * - Logged-out guest RSVP form (templates/rsvp-pass.php): email + Turnstile
 *   to the extrachill-api guest-rsvp route. The response is deliberately
 *   opaque; success just says to check the inbox.
 * - /guest-list claim page (inc/templates/guest-list.php): name + password
 *   to the guest-list-pass route, QR on screen, code kept per event in
 *   local storage; a `?pass=` link seeds that storage on a new device.
 * - Host door list (templates/guest-list-door.php) and QR verify page
 *   (inc/templates/rsvp-verify.php): one-tap check-in over the idempotent
 *   extrachill/redeem-event-pass ability.
 *
 * REST calls use `fetch` with the server-printed REST root and `wp_rest`
 * nonce (the same plumbing the subscription-toggle piece uses), so the
 * classic `wp-api-fetch` handle is no longer needed.
 */
/**
 * WordPress dependencies
 */

import {
	store,
	getContext,
	getElement,
	withScope,
} from '@wordpress/interactivity';

export const ABILITIES = 'wp-abilities/v1/abilities/extrachill/';
export const GUEST_LIST_STORAGE_PREFIX = 'ecGuestListPass:';

/**
 * Shared piece config (`state.rsvpPass`), tolerant of a missing state.
 *
 * @return {Object} Config.
 */
function config() {
	return ( state && state.rsvpPass ) || {};
}

/**
 * Translated copy with the English source as a fallback.
 *
 * @param {string} key      Text key under `state.rsvpPass.text`.
 * @param {string} fallback English fallback.
 * @return {string} Copy.
 */
function text( key, fallback = '' ) {
	const copy = config().text || {};
	return copy[ key ] || fallback;
}

/**
 * Absolute REST URL for a route, with an optional query.
 *
 * Works for both pretty (`/wp-json/`) and plain (`?rest_route=/`) roots.
 *
 * @param {string} root  REST root from rest_url().
 * @param {string} route Route without a leading slash.
 * @param {Object} query Query args.
 * @return {string} URL.
 */
export function restUrl( root, route, query = {} ) {
	const url = new URL(
		( root || '/wp-json/' ) + String( route ).replace( /^\/+/, '' ),
		window.location.href
	);
	Object.keys( query ).forEach( ( key ) =>
		url.searchParams.set( key, query[ key ] )
	);
	return url.toString();
}

/**
 * Call a REST route with the `wp_rest` nonce.
 *
 * Rejects with the route's own error message (as apiFetch did) so callers
 * can show it, or an empty message so they fall back to their own copy. A
 * request that never got an answer rejects with `offline: true`.
 *
 * @param {string} route          Route under the REST root.
 * @param {Object} options        Request options.
 * @param {string} options.method HTTP method.
 * @param {Object} options.data   JSON body.
 * @param {Object} options.query  Query args.
 * @return {Promise<*>} Parsed response.
 */
export async function request( route, { method = 'GET', data, query } = {} ) {
	const { restRoot, nonce } = config();
	const options = {
		method,
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': nonce || '' },
	};
	if ( undefined !== data ) {
		options.headers[ 'Content-Type' ] = 'application/json';
		options.body = JSON.stringify( data );
	}

	let response;
	try {
		response = await window.fetch(
			restUrl( restRoot, route, query ),
			options
		);
	} catch ( error ) {
		// No HTTP answer at all: the phone has no connection.
		const offline = error instanceof Error ? error : new Error( '' );
		offline.offline = true;
		throw offline;
	}
	let body = null;
	try {
		body = await response.json();
	} catch {
		body = null;
	}
	if ( ! response.ok ) {
		const error = new Error( ( body && body.message ) || '' );
		error.status = response.status;
		error.code = ( body && body.code ) || '';
		throw error;
	}
	return body;
}

/**
 * Redeem a pass at the door. Guest list passes (no account) redeem by code.
 *
 * @param {number} eventId  Event post ID.
 * @param {number} userId   Attendee user ID, or 0.
 * @param {string} passCode Guest pass code, or ''.
 * @return {Promise<Object>} redeem-event-pass response.
 */
export function redeemPass( eventId, userId, passCode ) {
	return request( ABILITIES + 'redeem-event-pass/run', {
		method: 'POST',
		data: {
			input: passCode
				? { event_id: eventId, code: passCode }
				: { event_id: eventId, user_id: userId },
		},
	} );
}

/**
 * Undo a check-in at the door (extrachill#2391): the same ability with
 * `undo`, by the exact pass code or the attendee's user ID.
 *
 * @param {number} eventId  Event post ID.
 * @param {number} userId   Attendee user ID, or 0.
 * @param {string} passCode Guest pass code, or ''.
 * @return {Promise<Object>} `{ undone, name, code }`.
 */
export function undoPass( eventId, userId, passCode ) {
	return request( ABILITIES + 'redeem-event-pass/run', {
		method: 'POST',
		data: {
			input: passCode
				? { event_id: eventId, code: passCode, undo: true }
				: { event_id: eventId, user_id: userId, undo: true },
		},
	} );
}

/**
 * Count one more person in on the door view (extrachill#2231): the
 * section's "X of Y in" and the sticky header's "N of M in" go up by one,
 * a band guest's band counters ("Door Test Band · N of M in",
 * extrachill#2389) go up by one on every row of that band,
 * and a row whose passes are all in is dimmed. Rows are not moved while
 * the door is working; a reload sorts checked-in names to the end.
 *
 * An undo (extrachill#2391) passes a `delta` of -1: the counts go down by
 * one, never below zero, and the row is no longer dimmed.
 *
 * @param {Element|null} row   The door row (`li`) that just checked someone in.
 * @param {boolean}      done  Whether every pass on the row is now in.
 * @param {number}       delta +1 for a check-in, -1 for an undo.
 */
export function countDoorCheckIn( row, done, delta = 1 ) {
	if ( ! row || ! row.closest ) {
		return;
	}
	const counters = [];
	const section = row.closest( '[data-door-section]' );
	if ( section ) {
		counters.push(
			...section.querySelectorAll( '[data-door-count="section"]' )
		);
	}
	const root = row.closest( '#ec-guest-list-door' );
	if ( root ) {
		counters.push( ...root.querySelectorAll( '[data-door-count="all"]' ) );
		const band = row.getAttribute
			? row.getAttribute( 'data-door-band' )
			: '';
		if ( band ) {
			root.querySelectorAll( '[data-door-count="band"]' ).forEach(
				( counter ) => {
					if ( band === counter.getAttribute( 'data-door-band' ) ) {
						counters.push( counter );
					}
				}
			);
		}
	}
	counters.forEach( ( counter ) => {
		const total = parseInt( counter.getAttribute( 'data-total' ), 10 ) || 0;
		const checked = Math.max(
			0,
			Math.min(
				total,
				( parseInt( counter.getAttribute( 'data-in' ), 10 ) || 0 ) +
					delta
			)
		);
		counter.setAttribute( 'data-in', String( checked ) );
		counter.textContent = text( 'groupCount', '%1$d of %2$d in' )
			.replace( '%1$d', String( checked ) )
			.replace( '%2$d', String( total ) );
	} );
	if ( delta < 0 && row.removeAttribute ) {
		row.removeAttribute( 'data-door-in' );
	} else if ( done && row.setAttribute ) {
		row.setAttribute( 'data-door-in', '' );
	}
}

/**
 * What Scan a ticket tells the door after a successful redeem-event-pass
 * call (extrachill#2355): who just came in, or who already did and when.
 *
 * @param {Object|null} response redeem-event-pass response.
 * @return {string} Message.
 */
export function doorScanMessage( response ) {
	const name =
		( response && response.name ) || text( 'scanTicket', 'Ticket' );
	if ( ! response || ! response.already_redeemed ) {
		return text( 'scanCheckedIn', 'Checked in: %s' ).replace( '%s', name );
	}
	const time = response.redeemed_time || '';
	return time
		? text( 'scanAlreadyAt', '%1$s already checked in at %2$s' )
				.replace( '%1$s', name )
				.replace( '%2$s', time )
		: text( 'scanAlready', '%s already checked in' ).replace( '%s', name );
}

/**
 * The line under ALREADY IN when a door tap finds the name already checked
 * in by another phone (extrachill#2387): "Checked in 10:42 pm · Wholly
 * Ticket". The time is the response's formatted `redeemed_time`, or a
 * `redeemed_at` that is already formatted (a standing list check-in); a raw
 * MySQL datetime is never shown.
 *
 * @param {Object|null} response redeem-event-pass response.
 * @param {string}      source   Where the row came from (`context.doorSource`).
 * @return {string} Line.
 */
export function doorAlreadyInText( response, source ) {
	let time = ( response && response.redeemed_time ) || '';
	const at = ( response && response.redeemed_at ) || '';
	if ( ! time && at && ! /^\d{4}-\d{2}-\d{2}/.test( at ) ) {
		time = at;
	}
	const line = time
		? text( 'checkedInAt', 'Checked in %s' ).replace( '%s', time )
		: text( 'checkedIn', 'Checked in' );
	return source ? line + ' · ' + source : line;
}

/**
 * Whether a redeem-event-pass answer confirms the check-in
 * (extrachill#2390). The ability always returns `already_redeemed`; any
 * other 200 body (a captive portal page, an empty proxy reply) is not a
 * check-in, so the door never shows a check mark the server did not confirm.
 *
 * @param {Object|string|null} response Parsed response.
 * @return {boolean} Whether the server confirmed the pass is in.
 */
export function doorRedeemConfirmed( response ) {
	return (
		!! response &&
		'object' === typeof response &&
		'boolean' === typeof response.already_redeemed
	);
}

/**
 * The inline row error for a door check-in that did not save
 * (extrachill#2390). A request that never got a real answer (the phone lost
 * its connection, or a captive portal answered) says so; a refusal from the
 * server shows its reason. Each ends in "Tap to try again", since the Check
 * in button stays right there.
 *
 * @param {Error|undefined} error Rejection from request(), or a thrown error.
 * @return {string} Message.
 */
export function doorCheckInError( error ) {
	if ( ! error || error.offline ) {
		return text(
			'doorOffline',
			"Didn't save, no connection. Tap to try again."
		);
	}
	if ( error.message ) {
		return text(
			'doorRefused',
			"Didn't save: %s Tap to try again."
		).replace( '%s', error.message );
	}
	return text( 'doorRetry', "Didn't save. Tap to try again." );
}

/**
 * The error for a 200 that is not the ability answering (a captive portal or
 * proxy page): nothing was saved, and it is a connection problem.
 *
 * @return {Error} Offline error.
 */
function unconfirmedRedeem() {
	const error = new Error( '' );
	error.offline = true;
	return error;
}

/**
 * Show a door row's check-in error, or clear it with an empty message.
 *
 * @param {Object} context Door row context.
 * @param {string} message Error message, or ''.
 */
function setDoorRowError( context, message ) {
	context.rowError = '' !== message;
	context.rowMessage = message;
}

/**
 * The door list row Check in button for a single pass, if it is still
 * showing, so a scan can check the row in the way a tap would.
 *
 * @param {Element|null} form Scan a ticket form.
 * @param {string}       code Redeemed pass code.
 * @return {Element|null} Button.
 */
export function doorRowButtonFor( form, code ) {
	const root =
		form && form.closest ? form.closest( '#ec-guest-list-door' ) : null;
	if ( ! root || ! code ) {
		return null;
	}
	const escaped =
		window.CSS && window.CSS.escape
			? window.CSS.escape( code )
			: String( code ).replace( /["\\]/g, '\\$&' );
	const button = root.querySelector(
		'button.ec-door-list__redeem[data-pass-code="' + escaped + '"]'
	);
	return button && 'none' !== button.style.display && ! button.disabled
		? button
		: null;
}

/**
 * Reflect a get-my-event-pass response in `state.rsvpPass`.
 *
 * The teaser and the pass card bind to `issued`, so they are never shown
 * together.
 *
 * @param {Object|null} pass Ability response.
 */
export function applyPass( pass ) {
	const current = config();
	const issued = !! ( pass && pass.issued );
	current.issued = issued;
	if ( ! issued ) {
		return;
	}
	if ( pass.perk_text ) {
		current.perkText = pass.perk_text;
	}
	current.code = pass.code || '';
	if ( pass.code && current.qrBaseUrl ) {
		current.qrSrc = current.qrBaseUrl + encodeURIComponent( pass.code );
		current.qrShown = true;
	}
}

/**
 * Read the pass back for an event. Network hiccups are non-fatal: the pass
 * stays as it was server-rendered or last refreshed.
 *
 * @param {number} eventId Event post ID.
 * @return {Promise<void>} Settles once the state is updated.
 */
export function refreshPass( eventId ) {
	return request( ABILITIES + 'get-my-event-pass/run', {
		query: { 'input[event_id]': eventId },
	} )
		.then( applyPass )
		.catch( () => {} );
}

/**
 * Set a form status line: kind is 'success', 'error' or '' (neutral).
 *
 * @param {Object} context Form context.
 * @param {string} kind    Notice kind.
 * @param {string} message Message; empty hides the line.
 */
function setStatus( context, kind, message ) {
	context.success = 'success' === kind;
	context.error = 'error' === kind;
	context.message = message || '';
}

/** Reset the Turnstile widget so a retry gets a fresh token. */
function resetTurnstile() {
	if ( window.turnstile && window.turnstile.reset ) {
		window.turnstile.reset();
	}
}

/**
 * The Turnstile token inside a form, or ''.
 *
 * @param {HTMLFormElement} form Form.
 * @return {string} Token.
 */
function turnstileToken( form ) {
	const field = form.querySelector( 'input[name="cf-turnstile-response"]' );
	return field ? field.value : '';
}

/**
 * Local storage for the /guest-list pass, scoped per event. Never throws.
 *
 * @param {number} eventId Event post ID.
 * @return {{ save: Function, read: Function }} Storage helpers.
 */
export function guestListStorage( eventId ) {
	const key = GUEST_LIST_STORAGE_PREFIX + eventId;
	return {
		save( code, name ) {
			try {
				if ( code ) {
					window.localStorage.setItem( key, code );
					window.localStorage.setItem( key + ':name', name || '' );
				} else {
					window.localStorage.removeItem( key );
					window.localStorage.removeItem( key + ':name' );
				}
			} catch {}
		},
		read( suffix = '' ) {
			try {
				return window.localStorage.getItem( key + suffix ) || '';
			} catch {
				return '';
			}
		},
	};
}

/**
 * Show a /guest-list pass: card in, form and teaser out.
 *
 * @param {Object} context Guest list context.
 * @param {string} code    Pass code.
 * @param {string} name    Guest name.
 */
export function showGuestListPass( context, code, name ) {
	if ( ! code ) {
		return;
	}
	context.code = code;
	context.name = name || '';
	context.qrSrc = ( config().qrBaseUrl || '' ) + encodeURIComponent( code );
	context.hasPass = true;
	context.formHidden = true;
	context.teaserHidden = true;
}

export const { state, actions, callbacks } = store( 'extrachill/events', {
	// `state.rsvpPass` comes from the server (wp_interactivity_state()).
	state: {},
	actions: {
		/**
		 * Logged-out guest RSVP: email (+ password on gated lists) and the
		 * Turnstile token to the guest-rsvp route.
		 *
		 * @param {SubmitEvent} event Submit event.
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		submitGuestRsvp( event ) {
			event.preventDefault();
			const context = getContext();
			const form = getElement().ref;

			const emailInput = form.querySelector( 'input[name="email"]' );
			const email = emailInput ? emailInput.value.trim() : '';
			if ( ! email || ( emailInput && ! emailInput.checkValidity() ) ) {
				setStatus( context, 'error', text( 'error' ) );
				return Promise.resolve();
			}

			const data = { email, turnstile_response: turnstileToken( form ) };
			const passwordInput = form.querySelector(
				'input[name="password"]'
			);
			if ( passwordInput ) {
				if ( ! passwordInput.value ) {
					setStatus( context, 'error', text( 'needPw' ) );
					return Promise.resolve();
				}
				data.password = passwordInput.value;
			}
			if ( document.referrer ) {
				data.referrer = document.referrer;
			}
			const utm = {};
			new URLSearchParams( window.location.search ).forEach(
				( value, key ) => {
					if ( 0 === key.indexOf( 'utm_' ) ) {
						utm[ key ] = value;
					}
				}
			);
			if ( Object.keys( utm ).length ) {
				data.utm = utm;
			}

			context.busy = true;
			setStatus( context, '', text( 'sending' ) );

			return request( context.route, { method: 'POST', data } )
				.then( () => {
					context.done = true;
					setStatus( context, 'success', text( 'success' ) );
				} )
				.catch( ( error ) => {
					context.busy = false;
					resetTurnstile();
					setStatus(
						context,
						'error',
						( error && error.message ) || text( 'error' )
					);
				} );
		},

		/**
		 * /guest-list claim: name + password (+ optional email) to the
		 * guest-list-pass route; the pass is kept on this phone.
		 *
		 * @param {SubmitEvent} event Submit event.
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		submitGuestListClaim( event ) {
			event.preventDefault();
			const context = getContext();
			const form = getElement().ref;
			const field = ( name ) =>
				form.querySelector( 'input[name="' + name + '"]' );

			const nameInput = field( 'name' );
			const name = nameInput ? nameInput.value.trim() : '';
			if ( ! name ) {
				setStatus( context, 'error', text( 'needName' ) );
				return Promise.resolve();
			}
			const passwordInput = field( 'password' );
			const password = passwordInput ? passwordInput.value : '';
			if ( ! password ) {
				setStatus( context, 'error', text( 'needPw' ) );
				return Promise.resolve();
			}
			const emailInput = field( 'email' );
			const email = emailInput ? emailInput.value.trim() : '';
			if ( email && emailInput && ! emailInput.checkValidity() ) {
				setStatus( context, 'error', text( 'badEmail' ) );
				return Promise.resolve();
			}

			const data = {
				name,
				password,
				turnstile_response: turnstileToken( form ),
			};
			if ( email ) {
				data.email = email;
			}

			context.busy = true;
			setStatus( context, '', '' );

			return request( context.route, { method: 'POST', data } )
				.then( ( response ) => {
					if ( ! response || ! response.code ) {
						throw new Error( text( 'error' ) );
					}
					const guestName = response.name || name;
					guestListStorage( context.eventId ).save(
						response.code,
						guestName
					);
					showGuestListPass( context, response.code, guestName );
				} )
				.catch( ( error ) => {
					context.busy = false;
					resetTurnstile();
					setStatus(
						context,
						'error',
						( error && error.message ) || text( 'error' )
					);
				} );
		},

		/**
		 * A revoked or unknown code 404s the QR: forget it and offer the
		 * form again.
		 */
		forgetGuestListPass() {
			const context = getContext();
			if ( ! context.hasPass ) {
				return;
			}
			guestListStorage( context.eventId ).save( '' );
			context.hasPass = false;
			context.formHidden = false;
			context.teaserHidden = false;
		},

		/**
		 * Door list Check in: a check mark before the name and a disabled green
		 * "Checked in" in place of the button (extrachill#1246), with Undo
		 * beside it for the staffer who just tapped (extrachill#2391), only
		 * once the server confirms. A tap that does not save keeps Check in and
		 * shows "Didn't save, no connection. Tap to try again." on the row
		 * until the next tap (extrachill#2390).
		 *
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		redeemDoorRow() {
			const context = getContext();
			const { ref } = getElement();
			const row = ref && ref.closest ? ref.closest( 'li' ) : null;
			const eventId = parseInt( context.eventId, 10 );
			const userId = parseInt( context.userId, 10 ) || 0;
			const passCode = context.passCode || '';
			if ( ( ! userId && ! passCode ) || ! eventId || context.busy ) {
				return Promise.resolve();
			}

			context.busy = true;
			setDoorRowError( context, '' );
			return redeemPass( eventId, userId, passCode )
				.then( ( response ) => {
					if ( ! doorRedeemConfirmed( response ) ) {
						throw unconfirmedRedeem();
					}
					if ( ! context.checkedIn ) {
						countDoorCheckIn( row, true );
					}
					context.checkedIn = true;
					context.redeemDisplay = 'none';
					// Another phone got there first: ALREADY IN with the time
					// and source, not a plain Checked in (extrachill#2387).
					const already = !! (
						response && response.already_redeemed
					);
					context.alreadyIn = already;
					context.alreadyInText = already
						? doorAlreadyInText(
								response,
								context.doorSource || ''
							)
						: '';
					context.checkedDisplay = already ? 'none' : null;
					context.checkedTitle =
						response && response.redeemed_at
							? text( 'checkedInAt', 'Checked in %s' ).replace(
									'%s',
									response.redeemed_at
								)
							: null;
					// This tap made the check-in, so this staffer may undo it.
					if ( ! ( response && response.already_redeemed ) ) {
						context.undoDisplay = null;
					}
					context.busy = false;
				} )
				.catch( ( error ) => {
					// Nothing saved: keep Check in and say so on the row.
					context.busy = false;
					setDoorRowError( context, doorCheckInError( error ) );
				} );
		},

		/**
		 * Door list Undo (extrachill#2391): one tap, no dialog, takes back a
		 * mis-tapped check-in. The row shows Check in again and the counts
		 * drop by one. A refusal (past the undo window for someone else's
		 * check-in) hides Undo; a network error leaves it to try again.
		 *
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		undoDoorRow() {
			const context = getContext();
			const { ref } = getElement();
			const row = ref && ref.closest ? ref.closest( 'li' ) : null;
			const eventId = parseInt( context.eventId, 10 );
			const userId = parseInt( context.userId, 10 ) || 0;
			const passCode = context.passCode || '';
			if ( ( ! userId && ! passCode ) || ! eventId || context.busy ) {
				return Promise.resolve();
			}

			context.busy = true;
			return undoPass( eventId, userId, passCode )
				.then( () => {
					if ( context.checkedIn ) {
						countDoorCheckIn( row, false, -1 );
					}
					context.checkedIn = false;
					context.redeemDisplay = null;
					context.checkedDisplay = 'none';
					context.checkedTitle = null;
					context.undoDisplay = 'none';
					context.alreadyIn = false;
					context.alreadyInText = '';
					context.busy = false;
				} )
				.catch( ( error ) => {
					if ( error && 403 === error.status ) {
						context.undoDisplay = 'none';
					}
					context.busy = false;
				} );
		},

		/**
		 * Door list group row Undo (extrachill#2391): take back the last pass
		 * checked in on the row. It goes back to the front of `groupQueue`,
		 * so Check in one more lets that person in next, and "X of N in" and
		 * the counts drop by one.
		 *
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		undoDoorGroupLast() {
			const context = getContext();
			const { ref } = getElement();
			const row = ref && ref.closest ? ref.closest( 'li' ) : null;
			const eventId = parseInt( context.eventId, 10 );
			const undo = context.groupUndo || [];
			if ( ! eventId || context.busy || ! undo.length ) {
				return Promise.resolve();
			}

			const pass = undo[ undo.length - 1 ];
			const total = parseInt( context.groupTotal, 10 ) || 0;
			context.busy = true;
			return undoPass(
				eventId,
				parseInt( pass.userId, 10 ) || 0,
				pass.passCode || ''
			)
				.then( () => {
					context.groupUndo = undo.slice( 0, -1 );
					context.groupQueue = [
						pass,
						...( context.groupQueue || [] ),
					];
					context.groupCheckedIn = Math.max(
						0,
						( parseInt( context.groupCheckedIn, 10 ) || 0 ) - 1
					);
					countDoorCheckIn( row, false, -1 );
					if ( pass.passCode && row ) {
						const field = row.querySelector(
							'input[data-pass-code="' + pass.passCode + '"]'
						);
						if ( field ) {
							field.disabled = false;
							const label = field.closest( 'label' );
							if ( label ) {
								label.hidden = false;
							}
						}
					}
					context.groupStatus = text(
						'groupCount',
						'%1$d of %2$d in'
					)
						.replace( '%1$d', String( context.groupCheckedIn ) )
						.replace( '%2$d', String( total ) );
					context.checkedIn = false;
					context.redeemDisplay = null;
					context.checkedDisplay = 'none';
					context.undoDisplay = context.groupUndo.length
						? null
						: 'none';
					context.busy = false;
				} )
				.catch( ( error ) => {
					if ( error && 403 === error.status ) {
						context.groupUndo = undo.slice( 0, -1 );
						context.undoDisplay = context.groupUndo.length
							? null
							: 'none';
					}
					context.busy = false;
				} );
		},

		/**
		 * Door list group row Check in one more (extrachill#2178): redeem the
		 * next pass in `groupQueue` and count it in "X of N in". A pass
		 * another device already checked in is counted and the next one is
		 * tried, so one tap always lets one more person in. The Name the rest
		 * field of a pass that just checked in is disabled and hidden, so it
		 * is never posted.
		 *
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		redeemDoorGroupNext() {
			const context = getContext();
			const { ref } = getElement();
			const row = ref && ref.closest ? ref.closest( 'li' ) : null;
			const eventId = parseInt( context.eventId, 10 );
			if ( ! eventId || context.busy ) {
				return Promise.resolve();
			}

			const total = parseInt( context.groupTotal, 10 ) || 0;
			const settle = () => {
				const queue = context.groupQueue || [];
				context.groupStatus = text( 'groupCount', '%1$d of %2$d in' )
					.replace( '%1$d', String( context.groupCheckedIn ) )
					.replace( '%2$d', String( total ) );
				if ( ! queue.length ) {
					context.checkedIn = true;
					context.redeemDisplay = 'none';
					context.checkedDisplay = null;
				}
			};
			const next = () => {
				const queue = context.groupQueue || [];
				if ( ! queue.length ) {
					return Promise.resolve();
				}
				const pass = queue[ 0 ];
				const userId = parseInt( pass.userId, 10 ) || 0;
				const passCode = pass.passCode || '';
				return redeemPass( eventId, userId, passCode ).then(
					( response ) => {
						if ( ! doorRedeemConfirmed( response ) ) {
							throw unconfirmedRedeem();
						}
						context.groupQueue = queue.slice( 1 );
						// This tap made the check-in, so this staffer may
						// undo it (extrachill#2391).
						if ( ! ( response && response.already_redeemed ) ) {
							context.groupUndo = [
								...( context.groupUndo || [] ),
								pass,
							];
							context.undoDisplay = null;
						}
						context.groupCheckedIn =
							( parseInt( context.groupCheckedIn, 10 ) || 0 ) + 1;
						countDoorCheckIn(
							row,
							! ( context.groupQueue || [] ).length
						);
						if ( passCode && row ) {
							const field = row.querySelector(
								'input[data-pass-code="' + passCode + '"]'
							);
							if ( field ) {
								field.disabled = true;
								const label = field.closest( 'label' );
								if ( label ) {
									label.hidden = true;
								}
							}
						}
						settle();
						return response && response.already_redeemed
							? next()
							: undefined;
					}
				);
			};

			if ( ! ( context.groupQueue || [] ).length ) {
				return Promise.resolve();
			}
			context.busy = true;
			setDoorRowError( context, '' );
			return next()
				.catch( ( error ) => {
					// The pass stays in the queue; say so on the row.
					setDoorRowError( context, doorCheckInError( error ) );
				} )
				.then( () => {
					context.busy = false;
				} );
		},

		/**
		 * Door Scan a ticket (extrachill#2355): a pass code or an imported
		 * buyer's vendor barcode, typed or sent by a scanner, checks that
		 * ticket in over extrachill/redeem-event-pass. The field is cleared
		 * and keeps focus for the next scan. A single-pass row still showing
		 * Check in is tapped, so its row and counts update as a tap would
		 * (the pass is already in, so that tap only reads it back).
		 *
		 * @param {SubmitEvent} event Submit event.
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		scanDoorTicket( event ) {
			if ( event && event.preventDefault ) {
				event.preventDefault();
			}
			const context = getContext();
			const form = getElement().ref;
			const input = form
				? form.querySelector( 'input[name="scan_code"]' )
				: null;
			const code = input ? input.value.trim() : '';
			const eventId = parseInt( context.eventId, 10 );
			if ( ! code || ! eventId || context.scanBusy ) {
				return Promise.resolve();
			}

			context.scanBusy = true;
			context.scanError = false;
			context.scanSuccess = false;
			context.scanMessage = '';
			return redeemPass( eventId, 0, code )
				.then( ( response ) => {
					context.scanSuccess = true;
					context.scanMessage = doorScanMessage( response );
					const button = doorRowButtonFor(
						form,
						( response && response.code ) || ''
					);
					if ( button ) {
						button.click();
					}
				} )
				.catch( ( error ) => {
					// Neither a pass code nor a vendor barcode on this show.
					const miss =
						error && 'rsvp_pass_not_found' === error.code
							? text(
									'scanMiss',
									'Not on this list. Search by name.'
								)
							: '';
					context.scanError = true;
					context.scanMessage =
						miss ||
						( error && error.status && error.message ) ||
						text(
							'scanRetry',
							'Could not check that ticket. Try again.'
						);
				} )
				.then( () => {
					context.scanBusy = false;
					if ( input ) {
						input.value = '';
						// While the camera scans (door-camera piece), focusing
						// the field would pop the phone keyboard over it.
						if ( input.focus && ! context.cameraOn ) {
							input.focus();
						}
					}
				} );
		},

		/**
		 * QR verify page Redeem / Check in. A second scan reports the
		 * existing redemption rather than erroring.
		 *
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		redeemVerifyResult() {
			const context = getContext();
			const eventId = parseInt( context.eventId, 10 );
			const userId = parseInt( context.userId, 10 ) || 0;
			const passCode = context.passCode || '';
			if ( ! eventId || ( ! userId && ! passCode ) || context.busy ) {
				return Promise.resolve();
			}

			context.busy = true;
			return redeemPass( eventId, userId, passCode )
				.then( ( response ) => {
					context.status =
						response && response.redeemed_at
							? text( 'redeemedAt', 'Redeemed %s' ).replace(
									'%s',
									response.redeemed_at
								)
							: text( 'redeemed', 'Redeemed' );
					context.redeemed = true;
					context.redeemDisplay = 'none';
				} )
				.catch( () => {
					context.busy = false;
				} );
		},
	},
	callbacks: {
		/**
		 * Pass card hydration: refresh the pass whenever attendance for this
		 * page's event changes. No timers: the event fires only after the
		 * mark/unmark request resolved, and the server issues or revokes the
		 * pass inside that same request.
		 *
		 * @return {(() => void)|undefined} Listener cleanup.
		 */
		watchRsvpPass() {
			// wp_localize_script() used to stringify this; normalize anyway.
			const eventId = parseInt( config().eventId, 10 );
			if ( ! eventId ) {
				return undefined;
			}

			const onAttendanceChanged = withScope( ( event ) => {
				const detail = ( event && event.detail ) || {};
				if ( parseInt( detail.eventId, 10 ) !== eventId ) {
					return;
				}
				refreshPass( eventId );
			} );
			document.addEventListener(
				'ec:attendance-changed',
				onAttendanceChanged
			);
			return () =>
				document.removeEventListener(
					'ec:attendance-changed',
					onAttendanceChanged
				);
		},

		/**
		 * /guest-list hydration: seed storage from a `?pass=` link (then
		 * drop it from the address bar), and show a stored pass.
		 */
		initGuestListPage() {
			const context = getContext();
			const storage = guestListStorage( context.eventId );

			const params = new URLSearchParams( window.location.search );
			const linked = params.get( 'pass' );
			if ( linked ) {
				storage.save(
					linked,
					params.get( 'guest' ) ?? params.get( 'name' ) ?? ''
				);
				params.delete( 'guest' );
				params.delete( 'name' );
				params.delete( 'pass' );
				const query = params.toString();
				window.history.replaceState(
					null,
					'',
					window.location.pathname + ( query ? '?' + query : '' )
				);
			}

			const existing = storage.read();
			if ( existing ) {
				showGuestListPass( context, existing, storage.read( ':name' ) );
			}
		},
	},
} );

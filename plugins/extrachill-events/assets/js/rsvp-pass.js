/**
 * RSVP Perk Pass — attendee pass watcher + host door-list redeem.
 *
 * Vanilla script, no build step, matching this plugin's other single-page
 * enhancements (assets/js/archive-map.js, assets/js/calendar-analytics.js).
 *
 * Attendee side: listens for `ec:attendance-changed`, a generic DOM
 * CustomEvent extrachill-users' concert-attendance block dispatches on
 * `document` after a mark/unmark request RESOLVES (never optimistically,
 * never on a timer) — the block's public JS contract
 * (blocks/concert-attendance/src/dispatchAttendanceChanged.js there). This
 * replaces an earlier version that bound directly to that component's
 * `.ec-attendance__button` CSS class and guessed completion with fixed
 * setTimeout delays: cross-plugin markup coupling, and a real race on a
 * slow connection — a phone at a bar, the exact use case (extrachill-events#879).
 * The server-rendered pass remains the correct no-JS/initial state; this
 * listener is a pure enhancement on top of it.
 *
 * Harmless if the event never fires (an older extrachill-users without the
 * dispatch deployed): no listener attaches, the server-rendered pass still
 * shows on load, nothing throws.
 *
 * Host side: the door list's Redeem button calls this plugin's own
 * redeem-event-pass ability directly.
 *
 * @package
 */

( function () {
	'use strict';

	/**
	 * Thin apiFetch wrapper. wp.apiFetch is guaranteed present because this
	 * script depends on the 'wp-api-fetch' handle (see
	 * inc/core/rsvp-pass-integration.php), which WordPress core wires with
	 * the REST root URL and nonce automatically.
	 *
	 * @param {string} path
	 * @param {string} method
	 * @param {Object} data
	 * @return {Promise} The apiFetch response promise.
	 */
	function apiFetch( path, method, data ) {
		if ( ! window.wp || ! window.wp.apiFetch ) {
			return Promise.reject( new Error( 'apiFetch unavailable' ) );
		}
		return window.wp.apiFetch( { path, method, data } );
	}

	/**
	 * Render (or hide) the pass card from an ability response.
	 *
	 * @param {HTMLElement|null} container
	 * @param {Object|null}      pass
	 */
	function renderPass( container, pass ) {
		if ( ! container ) {
			return;
		}

		const teaser = document.getElementById(
			'ec-rsvp-perk-teaser-' + container.dataset.eventId
		);
		const issued = !! ( pass && pass.issued );
		if ( teaser ) {
			// The teaser invites people without a pass; it and the pass
			// card are never shown together.
			teaser.hidden = issued;
		}

		if ( ! issued ) {
			container.hidden = true;
			return;
		}

		const perkEl = container.querySelector( '.ec-rsvp-pass__perk' );
		const codeEl = container.querySelector( '.ec-rsvp-pass__code' );
		const qrEl = container.querySelector( '.ec-rsvp-pass__qr' );

		if ( perkEl && pass.perk_text ) {
			perkEl.textContent = pass.perk_text;
		}
		if ( codeEl ) {
			codeEl.textContent = pass.code || '';
		}
		if (
			qrEl &&
			pass.code &&
			window.ecRsvpPass &&
			window.ecRsvpPass.qrBaseUrl
		) {
			qrEl.src =
				window.ecRsvpPass.qrBaseUrl + encodeURIComponent( pass.code );
			qrEl.hidden = false;
		}

		container.hidden = false;
	}

	/**
	 * Fetch and render the current pass state for an event.
	 *
	 * @param {number} eventId
	 */
	function refreshPass( eventId ) {
		apiFetch(
			'/wp-abilities/v1/abilities/extrachill/get-my-event-pass/run?input[event_id]=' +
				encodeURIComponent( eventId ),
			'GET'
		)
			.then( function ( response ) {
				const container = document.getElementById(
					'ec-rsvp-pass-' + eventId
				);
				renderPass( container, response );
			} )
			.catch( function () {
				// Network hiccups are non-fatal: the pass stays as it was
				// server-rendered on load, or from the previous refresh.
			} );
	}

	/**
	 * Watch for attendance changes on this page's event and refresh the
	 * pass accordingly. No timers, no coupling to another plugin's markup:
	 * `ec:attendance-changed` fires only after the mark/unmark request has
	 * actually resolved, so by the time this listener runs the server-side
	 * pass issue/revoke (which happens synchronously inside that same
	 * request, see rsvp-pass-service.php) has already happened.
	 */
	function initPassWatcher() {
		if ( ! window.ecRsvpPass || ! window.ecRsvpPass.eventId ) {
			return;
		}

		// wp_localize_script() stringifies values, so the localized eventId
		// arrives as "486727"; normalize it before comparing to the number.
		const eventId = parseInt( window.ecRsvpPass.eventId, 10 );
		if ( ! eventId ) {
			return;
		}

		document.addEventListener( 'ec:attendance-changed', function ( event ) {
			const detail = event.detail || {};
			if ( parseInt( detail.eventId, 10 ) !== eventId ) {
				return;
			}
			refreshPass( eventId );
		} );
	}

	/**
	 * Show a door row as checked in (extrachill#1246): a ✅ before the
	 * name and the button turned into a disabled green "Checked in".
	 *
	 * @param {Element} button   The row's Check in button.
	 * @param {Object}  response redeem-event-pass response.
	 */
	function markCheckedIn( button, response ) {
		const row = button.closest( '.ec-door-list__row' );
		if ( ! row ) {
			return;
		}

		const name = row.querySelector( '.ec-door-list__name' );
		if ( name && ! name.querySelector( '.ec-door-list__check' ) ) {
			const check = document.createElement( 'span' );
			check.className = 'ec-door-list__check';
			check.setAttribute( 'aria-hidden', 'true' );
			check.textContent = '✅';
			name.insertBefore( check, name.firstChild );
		}

		const checkedIn = document.createElement( 'button' );
		checkedIn.type = 'button';
		checkedIn.className = 'button-success ec-door-list__checked-in';
		if ( button.classList.contains( 'button-large' ) ) {
			checkedIn.classList.add( 'button-large' );
		} else {
			checkedIn.classList.add( 'button-small' );
		}
		checkedIn.disabled = true;
		checkedIn.textContent = 'Checked in';
		if ( response && response.redeemed_at ) {
			checkedIn.title = 'Checked in ' + response.redeemed_at;
		}

		button.replaceWith( checkedIn );
	}

	/** Wire the host door list's one-tap Redeem buttons. */
	function initDoorList() {
		const list = document.querySelector( '.ec-door-list' );
		if ( ! list ) {
			return;
		}

		const eventId = parseInt( list.getAttribute( 'data-event-id' ), 10 );

		list.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '.ec-door-list__redeem' );
			if ( ! button ) {
				return;
			}

			const userId = parseInt(
				button.getAttribute( 'data-user-id' ),
				10
			);
			// Guest list passes (no account) redeem by code.
			const passCode = button.getAttribute( 'data-pass-code' ) || '';
			if ( ( ! userId && ! passCode ) || ! eventId ) {
				return;
			}

			button.disabled = true;

			apiFetch(
				'/wp-abilities/v1/abilities/extrachill/redeem-event-pass/run',
				'POST',
				{
					input: passCode
						? { event_id: eventId, code: passCode }
						: { event_id: eventId, user_id: userId },
				}
			)
				.then( function ( response ) {
					markCheckedIn( button, response );
				} )
				.catch( function () {
					button.disabled = false;
				} );
		} );
	}

	/**
	 * Wire the QR-scan verify page's one-tap Redeem button (slice 2). Same
	 * redeem-event-pass ability as the door list, same idempotent
	 * response handling: a second scan/tap reports the existing
	 * redemption rather than erroring or double-redeeming.
	 */
	function initVerifyPage() {
		// One result per show: an owner's-list pass (extrachill#1130) can
		// list more than one show tonight, each with its own Check in.
		document
			.querySelectorAll( '.ec-rsvp-verify__result' )
			.forEach( initVerifyResult );
	}

	/**
	 * Wire one verify result's Redeem / Check in button.
	 *
	 * @param {Element} result Result container carrying the data-* attributes.
	 */
	function initVerifyResult( result ) {
		const button = result.querySelector( '.ec-rsvp-verify__redeem' );
		if ( ! button ) {
			return;
		}

		const status = result.querySelector( '.ec-rsvp-verify__status' );
		const eventId = parseInt( result.getAttribute( 'data-event-id' ), 10 );
		const userId = parseInt( result.getAttribute( 'data-user-id' ), 10 );
		// Guest list passes belong to no account; they redeem by code.
		const passCode = result.getAttribute( 'data-pass-code' ) || '';

		button.addEventListener( 'click', function () {
			if ( ! eventId || ( ! userId && ! passCode ) ) {
				return;
			}

			button.disabled = true;

			apiFetch(
				'/wp-abilities/v1/abilities/extrachill/redeem-event-pass/run',
				'POST',
				{
					input: passCode
						? { event_id: eventId, code: passCode }
						: { event_id: eventId, user_id: userId },
				}
			)
				.then( function ( response ) {
					const label =
						response && response.redeemed_at
							? 'Redeemed ' + response.redeemed_at
							: 'Redeemed';

					if ( status ) {
						status.textContent = label;
						status.hidden = false;
					}
					button.remove();
				} )
				.catch( function () {
					button.disabled = false;
				} );
		} );
	}

	/**
	 * Wire the logged-out guest RSVP form: email + Turnstile token to the
	 * extrachill-api guest-rsvp route. The response is deliberately opaque
	 * ({ status: 'rsvped' }); the pass and any set-password link arrive by
	 * email only, so success just tells the guest to check their inbox.
	 */
	function initGuestForm() {
		const config = window.ecRsvpPass || {};
		if ( ! config.guestRsvpPath ) {
			return;
		}

		const form = document.querySelector( '.ec-rsvp-guest:not([data-mode])' );
		if ( ! form ) {
			return;
		}

		const text = config.guestRsvpText || {};
		const status = form.querySelector( '.ec-rsvp-guest__status' );
		const button = form.querySelector( 'button[type="submit"]' );
		const emailInput = form.querySelector( 'input[name="email"]' );

		function showStatus( kind, message ) {
			if ( ! status ) {
				return;
			}
			status.classList.remove( 'notice-success', 'notice-error' );
			if ( kind ) {
				status.classList.add( 'notice-' + kind );
			}
			status.textContent = message || '';
			status.hidden = ! message;
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();

			const email = emailInput ? emailInput.value.trim() : '';
			if ( ! email || ( emailInput && ! emailInput.checkValidity() ) ) {
				showStatus( 'error', text.error );
				return;
			}

			const tokenField = form.querySelector(
				'input[name="cf-turnstile-response"]'
			);
			const data = {
				email,
				turnstile_response: tokenField ? tokenField.value : '',
			};
			const passwordInput = form.querySelector( 'input[name="password"]' );
			if ( passwordInput ) {
				if ( ! passwordInput.value ) {
					showStatus( 'error', text.needPw );
					return;
				}
				data.password = passwordInput.value;
			}
			if ( document.referrer ) {
				data.referrer = document.referrer;
			}
			const utm = {};
			new URLSearchParams( window.location.search ).forEach(
				function ( value, key ) {
					if ( 0 === key.indexOf( 'utm_' ) ) {
						utm[ key ] = value;
					}
				}
			);
			if ( Object.keys( utm ).length ) {
				data.utm = utm;
			}

			if ( button ) {
				button.disabled = true;
			}
			showStatus( '', text.sending );

			apiFetch( config.guestRsvpPath, 'POST', data )
				.then( function () {
					if ( emailInput ) {
						emailInput.disabled = true;
					}
					if ( passwordInput ) {
						passwordInput.disabled = true;
					}
					if ( button ) {
						button.hidden = true;
					}
					showStatus( 'success', text.success );
				} )
				.catch( function ( error ) {
					if ( button ) {
						button.disabled = false;
					}
					if ( window.turnstile && window.turnstile.reset ) {
						window.turnstile.reset();
					}
					showStatus(
						'error',
						( error && error.message ) || text.error
					);
				} );
		} );
	}

	/**
	 * Wire the /guest-list page (extrachill#433): password (and optional
	 * email) to the extrachill-api guest-list-pass route, QR shown on
	 * screen. The code is kept in local storage per event, so coming back
	 * shows the same pass instead of claiming another spot. A `?pass=` link
	 * (from the email copy) seeds that storage on a new device.
	 */
	function initGuestListPage() {
		const config = window.ecRsvpPass || {};
		const root = document.querySelector( '.ec-guest-list' );
		if ( ! root || ! config.guestListPath ) {
			return;
		}

		const eventId = parseInt( root.getAttribute( 'data-event-id' ), 10 );
		const storageKey = 'ecGuestListPass:' + eventId;
		const form = root.querySelector( '.ec-rsvp-guest[data-mode="guest-list"]' );
		const teaser = document.getElementById( 'ec-guest-list-teaser-' + eventId );
		const card = document.getElementById( 'ec-guest-list-pass-' + eventId );
		const text = config.guestRsvpText || {};

		function store( code, name ) {
			try {
				if ( code ) {
					window.localStorage.setItem( storageKey, code );
					window.localStorage.setItem( storageKey + ':name', name || '' );
				} else {
					window.localStorage.removeItem( storageKey );
					window.localStorage.removeItem( storageKey + ':name' );
				}
			} catch {}
		}

		function stored( suffix ) {
			try {
				return window.localStorage.getItem( storageKey + ( suffix || '' ) ) || '';
			} catch {
				return '';
			}
		}

		function showPass( code, name ) {
			if ( ! card || ! code ) {
				return;
			}
			const img = card.querySelector( '.ec-rsvp-pass__qr' );
			const codeEl = card.querySelector( '.ec-rsvp-pass__code' );
			if ( img ) {
				// A revoked or unknown code 404s the QR: forget it and
				// offer the form again.
				img.onerror = function () {
					store( '' );
					card.hidden = true;
					if ( form ) {
						form.hidden = false;
					}
					if ( teaser ) {
						teaser.hidden = false;
					}
				};
				img.src = ( config.qrBaseUrl || '' ) + encodeURIComponent( code );
			}
			if ( codeEl ) {
				codeEl.textContent = code;
			}
			const nameEl = card.querySelector( '.ec-guest-list__name' );
			if ( nameEl ) {
				nameEl.textContent = name || '';
				nameEl.hidden = ! name;
			}
			card.hidden = false;
			if ( form ) {
				form.hidden = true;
			}
			if ( teaser ) {
				teaser.hidden = true;
			}
		}

		const params = new URLSearchParams( window.location.search );
		const linked = params.get( 'pass' );
		if ( linked ) {
			store( linked, params.get( 'name' ) || '' );
			params.delete( 'name' );
			params.delete( 'pass' );
			const query = params.toString();
			window.history.replaceState(
				null,
				'',
				window.location.pathname + ( query ? '?' + query : '' )
			);
		}

		const existing = stored();
		if ( existing ) {
			showPass( existing, stored( ':name' ) );
		}

		if ( ! form ) {
			return;
		}

		const status = form.querySelector( '.ec-rsvp-guest__status' );
		const button = form.querySelector( 'button[type="submit"]' );
		const passwordInput = form.querySelector( 'input[name="password"]' );
		const emailInput = form.querySelector( 'input[name="email"]' );
		const nameInput = form.querySelector( 'input[name="name"]' );

		function showStatus( kind, message ) {
			if ( ! status ) {
				return;
			}
			status.classList.remove( 'notice-success', 'notice-error' );
			if ( kind ) {
				status.classList.add( 'notice-' + kind );
			}
			status.textContent = message || '';
			status.hidden = ! message;
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();

			const name = nameInput ? nameInput.value.trim() : '';
			if ( ! name ) {
				showStatus( 'error', text.needName );
				return;
			}
			const password = passwordInput ? passwordInput.value : '';
			if ( ! password ) {
				showStatus( 'error', text.needPw );
				return;
			}
			const email = emailInput ? emailInput.value.trim() : '';
			if ( email && emailInput && ! emailInput.checkValidity() ) {
				showStatus( 'error', text.badEmail );
				return;
			}

			const tokenField = form.querySelector(
				'input[name="cf-turnstile-response"]'
			);
			const data = {
				name,
				password,
				turnstile_response: tokenField ? tokenField.value : '',
			};
			if ( email ) {
				data.email = email;
			}

			if ( button ) {
				button.disabled = true;
			}
			showStatus( '', '' );

			apiFetch( config.guestListPath, 'POST', data )
				.then( function ( response ) {
					if ( ! response || ! response.code ) {
						throw new Error( text.error );
					}
					store( response.code, response.name || name );
					showPass( response.code, response.name || name );
				} )
				.catch( function ( error ) {
					if ( button ) {
						button.disabled = false;
					}
					if ( window.turnstile && window.turnstile.reset ) {
						window.turnstile.reset();
					}
					showStatus(
						'error',
						( error && error.message ) || text.error
					);
				} );
		} );
	}

	// Enqueued with in_footer=true (see inc/core/rsvp-pass-integration.php),
	// so the DOM is already parsed by the time this executes — no
	// DOMContentLoaded listener needed.
	initPassWatcher();
	initDoorList();
	initVerifyPage();
	initGuestForm();
	initGuestListPage();
} )();

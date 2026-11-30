/**
 * `extrachill/events` piece: logged-out weekly digest signup (#989).
 *
 * Rendered by extrachill_events_render_guest_digest_form() for the city
 * Local Scene digest and the venue show-updates digest. Posts email, term
 * slug and the Turnstile token to the extrachill-api guest-subscribe route.
 * The response is deliberately opaque ({ status: 'check_inbox' }), so
 * success always just says to check the inbox. Context:
 *
 * { endpoint, slug, scope, sending, done, status, success, error,
 *   messages: { sending, success, error } }
 *
 * Turnstile stays third-party: its widget renders inside the form as before
 * and the action reads the `cf-turnstile-response` field it fills in.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getContext, withSyncEvent } from '@wordpress/interactivity';

const syncEvent =
	typeof withSyncEvent === 'function' ? withSyncEvent : ( callback ) => callback;

/**
 * `utm_*` query parameters of the current page.
 *
 * @return {Object<string, string>} UTM attribution.
 */
export function utmFromLocation() {
	const utm = {};
	new URLSearchParams( window.location.search ).forEach( ( value, key ) => {
		if ( 0 === key.indexOf( 'utm_' ) ) {
			utm[ key ] = value;
		}
	} );
	return utm;
}

/**
 * Show a status line (`kind` is `success`, `error` or empty).
 *
 * @param {Object} context Form context.
 * @param {string} kind    Notice kind.
 * @param {string} message Message; empty hides the status element.
 */
function setStatus( context, kind, message ) {
	context.success = 'success' === kind;
	context.error = 'error' === kind;
	context.status = message || '';
}

/**
 * Request body for the guest-subscribe route.
 *
 * @param {Object}          context Form context.
 * @param {HTMLFormElement} form    The signup form.
 * @param {string}          email   Trimmed email address.
 * @return {Object} Payload.
 */
export function buildGuestDigestPayload( context, form, email ) {
	const tokenField = form.querySelector(
		'input[name="cf-turnstile-response"]'
	);
	const data = {
		location_slug: context.slug || '',
		email,
		turnstile_response: tokenField ? tokenField.value : '',
	};
	if ( 'venue' === context.scope ) {
		data.scope = 'venue';
	}
	if ( document.referrer ) {
		data.referrer = document.referrer;
	}
	const utm = utmFromLocation();
	if ( Object.keys( utm ).length ) {
		data.utm = utm;
	}
	return data;
}

/**
 * Validate, post and settle one signup.
 *
 * @param {Object}          context Form context.
 * @param {HTMLFormElement} form    The signup form.
 * @return {Promise<void>} Settles once the request finishes.
 */
export async function submitGuestDigest( context, form ) {
	const messages = context.messages || {};
	if ( context.sending || context.done ) {
		return;
	}

	const emailInput = form.querySelector( 'input[name="email"]' );
	const email = emailInput ? emailInput.value.trim() : '';
	if ( ! email || ( emailInput && ! emailInput.checkValidity() ) ) {
		setStatus( context, 'error', messages.error );
		return;
	}
	if ( ! context.endpoint || 'function' !== typeof window.fetch ) {
		setStatus( context, 'error', messages.error );
		return;
	}

	const data = buildGuestDigestPayload( context, form, email );
	context.sending = true;
	setStatus( context, '', messages.sending );

	try {
		const response = await window.fetch( context.endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( data ),
		} );
		let payload = {};
		try {
			payload = await response.json();
		} catch {
			payload = {};
		}
		if ( ! response.ok ) {
			throw new Error( ( payload && payload.message ) || '' );
		}
		context.done = true;
		setStatus( context, 'success', messages.success );
	} catch ( error ) {
		if ( window.turnstile && window.turnstile.reset ) {
			window.turnstile.reset();
		}
		setStatus(
			context,
			'error',
			( error && error.message ) || messages.error
		);
	} finally {
		context.sending = false;
	}
}

export const { actions } = store( 'extrachill/events', {
	actions: {
		/**
		 * Form submit: never navigates; posts through the guest route.
		 *
		 * @param {SubmitEvent} event Submit event.
		 * @return {Promise<void>} Settles once the request finishes.
		 */
		submitGuestDigest: syncEvent( ( event ) => {
			event.preventDefault();
			return submitGuestDigest( getContext(), event.target );
		} ),
	},
} );

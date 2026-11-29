/**
 * `extrachill/events` piece: single-event Local Scene digest offer
 * (extrachill-events#962, extrachill-users#450).
 *
 * Rendered by extrachill_events_render_event_digest_offer() in the
 * `subscribe` and `set_scene` modes. Context:
 * { city, ready, dismissed, heading, postMarkHeading, surface }.
 *
 * - "Not now" hides the offer and remembers that per city in localStorage.
 *   The server renders the button `hidden`; it only appears once this module
 *   hydrates (`ready`), so no-JS readers never see a control that does nothing.
 * - After an attendance mark (`ec:attendance-changed`, dispatched on
 *   `document` by the extrachill-users attendance button), reframe the offer
 *   as the next step and tag the submission as `post_mark` for analytics. A
 *   first-ever mark brings a dismissed offer back once, because that is the
 *   moment a new account most needs a reason to return.
 */
/**
 * WordPress dependencies
 */

import { store, getContext, withScope } from '@wordpress/interactivity';

export const DISMISS_KEY_PREFIX = 'ecEventDigestDismissed:';

/**
 * localStorage access that never throws (storage can be blocked).
 *
 * @param {'get'|'set'|'remove'} action Operation.
 * @param {string}               city   City slug the dismissal is scoped to.
 * @return {string|null} Stored value for `get`, otherwise null.
 */
function dismissal( action, city ) {
	const key = DISMISS_KEY_PREFIX + ( city || '' );
	try {
		if ( 'get' === action ) {
			return window.localStorage.getItem( key );
		}
		if ( 'set' === action ) {
			window.localStorage.setItem( key, '1' );
		} else {
			window.localStorage.removeItem( key );
		}
	} catch {
		// Storage blocked: the offer simply stays visible.
	}
	return null;
}

/**
 * Apply an `ec:attendance-changed` detail to an offer context.
 *
 * @param {Object} context Offer context.
 * @param {Object} detail  Event detail ({ marked, firstMark }).
 */
export function applyAttendanceChange( context, detail ) {
	const change = detail || {};
	if ( ! change.marked ) {
		return;
	}
	if ( context.dismissed && ! change.firstMark ) {
		return;
	}

	dismissal( 'remove', context.city );
	context.dismissed = false;
	if ( context.postMarkHeading ) {
		context.heading = context.postMarkHeading;
	}
	context.surface = 'post_mark';
}

export const { actions, callbacks } = store( 'extrachill/events', {
	actions: {
		/** "Not now": hide the offer and remember it for this city. */
		dismissDigestOffer() {
			const context = getContext();
			dismissal( 'set', context.city );
			context.dismissed = true;
		},
	},
	callbacks: {
		/**
		 * Hydration: reveal the dismiss control, restore a stored dismissal,
		 * and listen for attendance marks.
		 *
		 * @return {() => void} Listener cleanup.
		 */
		initDigestOffer() {
			const context = getContext();
			context.ready = true;
			if ( dismissal( 'get', context.city ) ) {
				context.dismissed = true;
			}

			const onAttendanceChanged = withScope( ( event ) =>
				applyAttendanceChange( context, event.detail )
			);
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
	},
} );

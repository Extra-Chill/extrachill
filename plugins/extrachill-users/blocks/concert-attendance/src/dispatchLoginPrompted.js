/**
 * dispatchLoginPrompted — announce that the logged-out attendance UI showed
 * its login/signup gate.
 *
 * Fires `extrachill:attendance-login-prompted` on `document`. extrachill-analytics
 * (assets/js/outbound-tracking.js) forwards it to the
 * `extrachill/track-attendance-login-prompted` ability, which records the
 * canonical `attendance_login_prompted` funnel step. This plugin never knows
 * the analytics endpoint; without analytics the event is simply unheard.
 *
 * The payload is closed and identity-free (the visitor is logged out):
 * `event_id`, `blog_id`, `timing`, `action` and optional `context`.
 *
 * Emitted at most once per page load per event, however many times the gate
 * is shown.
 */

const TIMING_ACTIONS = {
	upcoming: 'going',
	ongoing: 'check_in',
	past: 'i_was_there',
};

const CONTEXTS = [ 'partner_rsvp', 'past_hero' ];

const prompted = new Set();

/**
 * @param {Object} detail
 * @param {number} detail.eventId Event post ID.
 * @param {number} detail.blogId  Blog ID the event lives on.
 * @param {string} detail.timing  upcoming|ongoing|past.
 * @param {string} detail.context Optional partner_rsvp|past_hero attribution.
 * @return {boolean} Whether the event was dispatched.
 */
const dispatchLoginPrompted = ( { eventId, blogId, timing, context = '' } ) => {
	const action = TIMING_ACTIONS[ timing ];
	const key = `${ blogId }:${ eventId }`;
	if ( ! eventId || ! blogId || ! action || prompted.has( key ) ) {
		return false;
	}
	prompted.add( key );

	const detail = { event_id: eventId, blog_id: blogId, timing, action };
	if ( CONTEXTS.includes( context ) ) {
		detail.context = context;
	}
	document.dispatchEvent(
		new CustomEvent( 'extrachill:attendance-login-prompted', { detail } )
	);
	return true;
};

/** Test-only: forget which events were prompted on this "page load". */
export const resetLoginPrompted = () => prompted.clear();

export default dispatchLoginPrompted;

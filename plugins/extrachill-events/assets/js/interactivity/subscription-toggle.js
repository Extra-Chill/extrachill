/**
 * `extrachill/events` piece: progressive entity-subscription toggle.
 *
 * Drives the city Local Scene digest control and the venue show-updates
 * control (extrachill#1724) over the generic entity-subscription abilities.
 * Rendered by extrachill_events_subscription_toggle_context() callers; the
 * context carries everything the old data attributes did:
 *
 * { endpoint, nonce, input: { entity_type, taxonomy, slug }, subscribed,
 *   busy, label, status, labels: { on, off },
 *   messages: { on, off, unavailable, failed } }
 *
 * The server paints the button disabled with the "off" label; hydration
 * checks the real status (never subscribes on load), and only an explicit
 * click subscribes or unsubscribes.
 */
/**
 * WordPress dependencies
 */

import { store, getContext } from '@wordpress/interactivity';

/**
 * Call an entity-subscription ability.
 *
 * @param {Object} context Toggle context.
 * @param {string} ability Ability slug under `extrachill/`.
 * @param {string} method  GET (status) or POST (subscribe/unsubscribe).
 * @return {Promise<Object>} Ability result.
 */
export async function requestSubscription( context, ability, method ) {
	const input = { ...context.input };
	let url = `${ context.endpoint }extrachill/${ ability }/run`;
	const options = {
		method,
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': context.nonce },
	};
	if ( 'GET' === method ) {
		const query = new URLSearchParams();
		Object.keys( input ).forEach( ( key ) =>
			query.set( `input[${ key }]`, input[ key ] )
		);
		url += `?${ query.toString() }`;
	} else {
		options.headers[ 'Content-Type' ] = 'application/json';
		options.body = JSON.stringify( { input } );
	}

	const response = await window.fetch( url, options );
	const data = await response.json();
	if ( ! response.ok ) {
		throw new Error( data.message || 'Request failed.' );
	}
	return data;
}

/**
 * Reflect a subscription state in the context.
 *
 * @param {Object}  context    Toggle context.
 * @param {boolean} subscribed Whether the visitor is subscribed.
 */
function setSubscribed( context, subscribed ) {
	context.subscribed = subscribed;
	context.label = subscribed ? context.labels.on : context.labels.off;
	context.status = subscribed ? context.messages.on : context.messages.off;
}

/**
 * Run one ability call with the button disabled, then settle the state.
 *
 * @param {Object} context Toggle context.
 * @param {string} ability Ability slug.
 * @param {string} method  HTTP method.
 * @param {string} failure Context message key shown on failure.
 * @return {Promise<void>} Settles once the button is usable again.
 */
async function run( context, ability, method, failure ) {
	context.busy = true;
	try {
		const data = await requestSubscription( context, ability, method );
		setSubscribed( context, Boolean( data.subscribed ) );
	} catch {
		context.status = context.messages[ failure ];
	} finally {
		context.busy = false;
	}
}

export const { actions, callbacks } = store( 'extrachill/events', {
	actions: {
		/**
		 * Explicit click: flip the subscription.
		 *
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		toggleSubscription() {
			const context = getContext();
			if ( context.busy ) {
				return Promise.resolve();
			}
			return run(
				context,
				context.subscribed ? 'entity-unsubscribe' : 'entity-subscribe',
				'POST',
				'failed'
			);
		},
	},
	callbacks: {
		/** Hydration: read the current status without subscribing. */
		initSubscriptionToggle() {
			run(
				getContext(),
				'entity-subscription-status',
				'GET',
				'unavailable'
			);
		},
	},
} );

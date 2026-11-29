/**
 * `extrachill/events` subscription-toggle piece, ported from the classic
 * local-scene-digest.js suite (Local Scene digest + venue show updates).
 */
/* global beforeEach, describe, expect, it, jest */

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: ( namespace, definition ) => {
			global.__ecStores = global.__ecStores || {};
			global.__ecStores[ namespace ] = definition;
			return definition;
		},
		getContext: () => global.__ecContext,
	} ),
	{ virtual: true }
);

/**
 * Internal dependencies
 */
const { actions, callbacks } = require( './subscription-toggle' );

async function flushPromises() {
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
}

function respond( data, ok = true ) {
	return { ok, json: () => Promise.resolve( data ) };
}

function toggleContext( overrides = {} ) {
	return {
		endpoint: 'https://example.com/wp-json/wp-abilities/v1/abilities/',
		nonce: 'nonce',
		input: {
			entity_type: 'local_scene_digest',
			taxonomy: 'location',
			slug: 'austin',
		},
		subscribed: false,
		busy: true,
		label: 'Subscribe to email + updates',
		status: 'Checking your subscription…',
		labels: {
			on: 'Subscribed to email + updates',
			off: 'Subscribe to email + updates',
		},
		messages: {
			on: 'Weekly email and in-app updates are on.',
			off: 'Weekly email and in-app updates are off.',
			unavailable:
				'Subscription status is unavailable. Please try again.',
			failed: 'Unable to update your subscription. Please try again.',
		},
		...overrides,
	};
}

async function hydrate( context ) {
	global.__ecContext = context;
	callbacks.initSubscriptionToggle();
	await flushPromises();
	return context;
}

describe( 'extrachill/events subscription toggle', () => {
	beforeEach( () => {
		global.fetch = jest.fn();
	} );

	it( 'checks status without subscribing on load', async () => {
		fetch.mockResolvedValue( respond( { subscribed: false } ) );
		const context = await hydrate( toggleContext() );

		expect( fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = fetch.mock.calls[ 0 ];
		expect( options.method ).toBe( 'GET' );
		expect( options.credentials ).toBe( 'same-origin' );
		expect( options.headers ).toEqual( { 'X-WP-Nonce': 'nonce' } );
		expect( url ).toBe(
			'https://example.com/wp-json/wp-abilities/v1/abilities/extrachill/entity-subscription-status/run?input%5Bentity_type%5D=local_scene_digest&input%5Btaxonomy%5D=location&input%5Bslug%5D=austin'
		);
		expect( url ).not.toContain( 'entity-subscribe/run' );
		expect( context.status ).toBe(
			'Weekly email and in-app updates are off.'
		);
		expect( context.busy ).toBe( false );
		expect( context.subscribed ).toBe( false );
	} );

	it( 'subscribes only after an explicit click', async () => {
		fetch
			.mockResolvedValueOnce( respond( { subscribed: false } ) )
			.mockResolvedValueOnce( respond( { subscribed: true } ) );
		const context = await hydrate( toggleContext() );

		await actions.toggleSubscription();

		expect( fetch.mock.calls[ 1 ][ 0 ] ).toContain(
			'entity-subscribe/run'
		);
		expect( fetch.mock.calls[ 1 ][ 1 ].method ).toBe( 'POST' );
		expect( fetch.mock.calls[ 1 ][ 1 ].headers ).toEqual( {
			'X-WP-Nonce': 'nonce',
			'Content-Type': 'application/json',
		} );
		expect( JSON.parse( fetch.mock.calls[ 1 ][ 1 ].body ).input ).toEqual( {
			entity_type: 'local_scene_digest',
			taxonomy: 'location',
			slug: 'austin',
		} );
		expect( context.subscribed ).toBe( true );
		expect( context.label ).toBe( 'Subscribed to email + updates' );
		expect( context.status ).toBe(
			'Weekly email and in-app updates are on.'
		);
		expect( context.busy ).toBe( false );
	} );

	it( 'unsubscribes a subscribed visitor and uses venue copy', async () => {
		fetch
			.mockResolvedValueOnce( respond( { subscribed: true } ) )
			.mockResolvedValueOnce( respond( { subscribed: false } ) );
		const context = await hydrate(
			toggleContext( {
				input: {
					entity_type: 'venue_show_updates',
					taxonomy: 'venue',
					slug: 'the-royal-american',
				},
				labels: { on: 'Getting show updates', off: 'Get show updates' },
				messages: {
					...toggleContext().messages,
					on: 'Weekly show updates from this venue are on.',
					off: 'One email a week when this venue has shows coming up.',
				},
			} )
		);
		expect( context.label ).toBe( 'Getting show updates' );

		await actions.toggleSubscription();

		expect( fetch.mock.calls[ 1 ][ 0 ] ).toContain(
			'entity-unsubscribe/run'
		);
		expect( JSON.parse( fetch.mock.calls[ 1 ][ 1 ].body ).input.slug ).toBe(
			'the-royal-american'
		);
		expect( context.label ).toBe( 'Get show updates' );
		expect( context.status ).toBe(
			'One email a week when this venue has shows coming up.'
		);
	} );

	it( 'reports an unavailable status and still enables the button', async () => {
		fetch.mockResolvedValue( respond( { message: 'Nope' }, false ) );
		const context = await hydrate( toggleContext() );

		expect( context.status ).toBe(
			'Subscription status is unavailable. Please try again.'
		);
		expect( context.busy ).toBe( false );
		expect( context.label ).toBe( 'Subscribe to email + updates' );
	} );

	it( 'keeps the state when an update fails', async () => {
		fetch
			.mockResolvedValueOnce( respond( { subscribed: false } ) )
			.mockRejectedValueOnce( new Error( 'offline' ) );
		const context = await hydrate( toggleContext() );

		await actions.toggleSubscription();

		expect( context.subscribed ).toBe( false );
		expect( context.status ).toBe(
			'Unable to update your subscription. Please try again.'
		);
		expect( context.busy ).toBe( false );
	} );

	it( 'ignores clicks while a request is in flight', async () => {
		global.__ecContext = toggleContext( { busy: true } );

		await actions.toggleSubscription();

		expect( fetch ).not.toHaveBeenCalled();
	} );
} );

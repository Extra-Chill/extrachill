/**
 * `extrachill/events` digest offer piece (#962, users#450), ported from the
 * classic event-digest-offer.js suite.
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
		withScope: ( callback ) => callback,
	} ),
	{ virtual: true }
);

/**
 * Internal dependencies
 */
const {
	actions,
	callbacks,
	applyAttendanceChange,
} = require( './digest-offer' );

const POST_MARK =
	"You're in. Get the rest of this week's shows in Charleston by email";

function offerContext() {
	return {
		city: 'charleston',
		ready: false,
		dismissed: false,
		heading: "Get this week's shows in Charleston by email",
		postMarkHeading: POST_MARK,
		surface: 'event_page',
	};
}

const cleanups = [];

/**
 * Hydrate one offer the way data-wp-init does.
 *
 * @return {Object} The offer context.
 */
function hydrate() {
	const context = offerContext();
	global.__ecContext = context;
	cleanups.push( callbacks.initDigestOffer() );
	return context;
}

function fireAttendanceChanged( detail ) {
	document.dispatchEvent(
		new CustomEvent( 'ec:attendance-changed', {
			detail: { eventId: 1, blogId: 7, ...detail },
		} )
	);
}

describe( 'extrachill/events digest offer', () => {
	beforeEach( () => window.localStorage.clear() );
	afterEach( () => {
		cleanups.splice( 0 ).forEach( ( cleanup ) => cleanup() );
	} );

	it( 'registers under the events store namespace', () => {
		expect( global.__ecStores[ 'extrachill/events' ] ).toBeDefined();
	} );

	it( 'reveals the dismiss control and remembers dismissal per city', () => {
		const context = hydrate();
		expect( context.ready ).toBe( true );
		expect( context.dismissed ).toBe( false );

		actions.dismissDigestOffer();

		expect( context.dismissed ).toBe( true );
		expect(
			window.localStorage.getItem( 'ecEventDigestDismissed:charleston' )
		).toBe( '1' );
		expect( hydrate().dismissed ).toBe( true );
	} );

	it( 'reframes the offer after a mark and tags the post_mark surface', () => {
		const context = hydrate();

		fireAttendanceChanged( { marked: true, firstMark: false } );

		expect( context.heading ).toBe( POST_MARK );
		expect( context.surface ).toBe( 'post_mark' );
	} );

	it( 'ignores unmarks', () => {
		const context = hydrate();

		fireAttendanceChanged( { marked: false, firstMark: false } );

		expect( context.surface ).toBe( 'event_page' );
		expect( context.heading ).not.toBe( POST_MARK );
	} );

	it( 'a first-ever mark brings a dismissed offer back once; later marks do not', () => {
		window.localStorage.setItem( 'ecEventDigestDismissed:charleston', '1' );
		const context = hydrate();
		expect( context.dismissed ).toBe( true );

		fireAttendanceChanged( { marked: true, firstMark: false } );
		expect( context.dismissed ).toBe( true );
		expect( context.surface ).toBe( 'event_page' );

		fireAttendanceChanged( { marked: true, firstMark: true } );
		expect( context.dismissed ).toBe( false );
		expect( context.surface ).toBe( 'post_mark' );
		expect(
			window.localStorage.getItem( 'ecEventDigestDismissed:charleston' )
		).toBeNull();
	} );

	it( 'stops listening once the offer is torn down', () => {
		const context = hydrate();
		cleanups.splice( 0 ).forEach( ( cleanup ) => cleanup() );

		fireAttendanceChanged( { marked: true, firstMark: true } );

		expect( context.surface ).toBe( 'event_page' );
	} );

	it( 'keeps the heading when no post-mark copy was rendered', () => {
		const context = { ...offerContext(), postMarkHeading: '' };

		applyAttendanceChange( context, { marked: true } );

		expect( context.heading ).toBe(
			"Get this week's shows in Charleston by email"
		);
		expect( context.surface ).toBe( 'post_mark' );
		applyAttendanceChange( context, undefined );
		expect( context.surface ).toBe( 'post_mark' );
	} );

	it( 'survives blocked storage', () => {
		const getItem = jest
			.spyOn( Storage.prototype, 'getItem' )
			.mockImplementation( () => {
				throw new Error( 'blocked' );
			} );
		const setItem = jest
			.spyOn( Storage.prototype, 'setItem' )
			.mockImplementation( () => {
				throw new Error( 'blocked' );
			} );

		const context = hydrate();
		expect( context.dismissed ).toBe( false );
		actions.dismissDigestOffer();
		expect( context.dismissed ).toBe( true );

		getItem.mockRestore();
		setItem.mockRestore();
	} );
} );

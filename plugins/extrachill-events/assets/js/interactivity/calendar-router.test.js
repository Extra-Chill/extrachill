/**
 * `extrachill/events` calendar-router piece: discovery scope tabs on the
 * Interactivity router (extrachill#2029), ported from the classic discovery
 * scope-navigation suite.
 */
/* global MouseEvent, afterEach, beforeEach, describe, expect, it, jest */

jest.mock(
	'@wordpress/interactivity',
	() => require( '../../../tests/js/interactivity-double' ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/interactivity-router',
	() => ( {
		actions: {
			navigate: ( ...args ) => global.__ecRouter.navigate( ...args ),
		},
	} ),
	{ virtual: true }
);

function deferred() {
	let resolve;
	let reject;
	const promise = new Promise( ( promiseResolve, promiseReject ) => {
		resolve = promiseResolve;
		reject = promiseReject;
	} );
	return { promise, resolve, reject };
}

async function flush() {
	for ( let i = 0; i < 10; i++ ) {
		await Promise.resolve();
	}
}

function render( key = 'calendar-tonight' ) {
	document.body.innerHTML = `
		<div data-wp-router-region="extrachill-events/discovery-header">
			<h1 class="page-title">Live Music in Austin Tonight</h1>
			<nav class="discovery-scope-nav" aria-label="Time scope navigation">
				<ul>
					<li class="active"><a href="/location/austin/tonight/?event_search=jazz" data-scope="tonight" aria-current="page">Tonight</a></li>
					<li><a href="/location/austin/this-weekend/?event_search=jazz" data-scope="this-weekend">This Weekend</a></li>
					<li><a href="/location/austin/this-week/?event_search=jazz" data-scope="this-week">This Week</a></li>
					<li><a href="/location/austin/" data-scope="">All Shows</a></li>
				</ul>
			</nav>
		</div>
		<div data-wp-router-region="extrachill-events/calendar">
			<div class="data-machine-events-calendar" data-scope="tonight">
				<div class="data-machine-events-content" data-wp-key="${ key }:data-machine-events-content"><p>Tonight</p></div>
				<nav class="data-machine-events-load-more-nav"><button>Load More</button></nav>
			</div>
		</div>`;
}

/**
 * Simulate the router swapping the calendar results for a new document.
 *
 * @param {string} key Results key of the new document.
 */
function swapResults( key ) {
	const content = document.querySelector( '.data-machine-events-content' );
	content.setAttribute( 'data-wp-key', `${ key }:data-machine-events-content` );
	content.innerHTML = `<p>${ key }</p>`;
	global.__ecServerState = { calendarKey: key };
}

function tab( scope ) {
	return document.querySelector( `a[data-scope="${ scope }"]` );
}

function click( link, init = {} ) {
	const event = new MouseEvent( 'click', {
		bubbles: true,
		cancelable: true,
		...init,
	} );
	global.__ecElement = link;
	return event;
}

describe( 'extrachill/events calendar router', () => {
	let piece;
	let updates;
	const recordUpdate = ( event ) => updates.push( event );

	beforeEach( () => {
		render();
		global.__ecServerState = { calendarKey: 'calendar-tonight' };
		global.__ecRouter = { navigate: jest.fn( () => Promise.resolve() ) };
		jest.isolateModules( () => {
			piece = require( './calendar-router' );
		} );
		piece.pageLoader.load = jest.fn();
		updates = [];
		document.addEventListener(
			'data-machine-calendar-content-updated',
			recordUpdate
		);
		// Hydration: the region watch's first run records the first paint.
		piece.callbacks.syncCalendarRegion();
	} );

	afterEach( () => {
		global.__ecElement = null;
		document.removeEventListener(
			'data-machine-calendar-content-updated',
			recordUpdate
		);
	} );

	it( 'registers under the events store namespace', () => {
		let stores;
		jest.isolateModules( () => {
			( { stores } = require( '../../../tests/js/interactivity-double' ) );
			require( './calendar-router' );
		} );
		expect( typeof stores[ 'extrachill/events' ].actions.navigateScope ).toBe(
			'function'
		);
		expect(
			typeof stores[ 'extrachill/events' ].callbacks.syncCalendarRegion
		).toBe( 'function' );
	} );

	it( 'does not re-initialise the calendar on first paint', () => {
		expect( updates ).toHaveLength( 0 );
		expect(
			document.querySelector( '.data-machine-events-load-more-nav' )
		).not.toBeNull();
	} );

	it( 'navigates a scope tab through the router with filters kept in the server href', async () => {
		const pending = deferred();
		global.__ecRouter.navigate.mockImplementationOnce( () => pending.promise );
		const event = click( tab( 'this-weekend' ) );

		const done = piece.actions.navigateScope( event );
		await flush();

		expect( event.defaultPrevented ).toBe( true );
		expect( global.__ecRouter.navigate ).toHaveBeenCalledWith(
			'http://localhost/location/austin/this-weekend/?event_search=jazz',
			{ loadingAnimation: false, replace: false }
		);
		// Active tab and loading state update right away.
		expect( tab( 'this-weekend' ).getAttribute( 'aria-current' ) ).toBe(
			'page'
		);
		expect( tab( 'tonight' ).hasAttribute( 'aria-current' ) ).toBe( false );
		expect( tab( 'this-weekend' ).closest( 'li' ).className ).toBe(
			'active'
		);
		expect( piece.state.calendarLoading ).toBe( true );
		expect( piece.state.calendarBusy ).toBe( 'true' );

		swapResults( 'calendar-weekend' );
		pending.resolve();
		await done;

		expect( piece.state.calendarLoading ).toBe( false );
		expect( piece.state.calendarBusy ).toBeNull();
		expect( piece.pageLoader.load ).not.toHaveBeenCalled();
	} );

	it( 're-initialises the calendar once per swap and drops the stale Load More button', async () => {
		global.__ecRouter.navigate.mockImplementationOnce( async () =>
			swapResults( 'calendar-week' )
		);

		await piece.actions.navigateScope( click( tab( 'this-week' ) ) );
		// The region watch also runs after the swap; it must not repeat.
		piece.callbacks.syncCalendarRegion();

		const calendar = document.querySelector(
			'.data-machine-events-calendar'
		);
		expect( updates ).toHaveLength( 1 );
		expect( updates[ 0 ].target ).toBe( calendar );
		expect( updates[ 0 ].detail ).toEqual( { calendar } );
		expect(
			document.querySelector( '.data-machine-events-load-more-nav' )
		).toBeNull();
	} );

	it( 'lets the latest navigation own loading state and results', async () => {
		const older = deferred();
		const latest = deferred();
		global.__ecRouter.navigate
			.mockImplementationOnce( () => older.promise )
			.mockImplementationOnce( () => latest.promise );

		const first = piece.actions.navigateScope(
			click( tab( 'this-weekend' ) )
		);
		await flush();
		const second = piece.actions.navigateScope(
			click( tab( 'this-week' ) )
		);
		await flush();

		older.resolve();
		await first;
		expect( piece.state.calendarLoading ).toBe( true );
		expect( updates ).toHaveLength( 0 );

		swapResults( 'calendar-week' );
		latest.resolve();
		await second;
		expect( piece.state.calendarLoading ).toBe( false );
		expect( updates ).toHaveLength( 1 );
		expect( tab( 'this-week' ).getAttribute( 'aria-current' ) ).toBe(
			'page'
		);
	} );

	it( 'falls back to a full page load when the latest navigation fails', async () => {
		const older = deferred();
		const latest = deferred();
		global.__ecRouter.navigate
			.mockImplementationOnce( () => older.promise )
			.mockImplementationOnce( () => latest.promise );

		const first = piece.actions.navigateScope(
			click( tab( 'this-weekend' ) )
		);
		await flush();
		const second = piece.actions.navigateScope(
			click( tab( 'this-week' ) )
		);
		await flush();

		older.reject( new Error( 'Offline' ) );
		await first;
		expect( piece.pageLoader.load ).not.toHaveBeenCalled();

		latest.reject( new Error( 'Offline' ) );
		await second;
		expect( piece.pageLoader.load ).toHaveBeenCalledTimes( 1 );
		expect( piece.pageLoader.load ).toHaveBeenCalledWith(
			'http://localhost/location/austin/this-week/?event_search=jazz'
		);
		expect( piece.state.calendarLoading ).toBe( false );
	} );

	it.each( [
		[ 'modified', { metaKey: true } ],
		[ 'middle-button', { button: 1 } ],
	] )( 'leaves %s clicks to the browser', async ( label, init ) => {
		const event = click( tab( 'this-week' ), init );
		await piece.actions.navigateScope( event );

		expect( event.defaultPrevented ).toBe( false );
		expect( global.__ecRouter.navigate ).not.toHaveBeenCalled();
	} );

	it( 'leaves cross-origin links and pages without a routed calendar to the browser', async () => {
		tab( 'this-week' ).setAttribute(
			'href',
			'https://elsewhere.example/location/austin/this-week/'
		);
		const crossOrigin = click( tab( 'this-week' ) );
		await piece.actions.navigateScope( crossOrigin );
		expect( crossOrigin.defaultPrevented ).toBe( false );

		document
			.querySelector( '[data-wp-router-region="extrachill-events/calendar"]' )
			.remove();
		const unrouted = click( tab( 'this-weekend' ) );
		await piece.actions.navigateScope( unrouted );
		expect( unrouted.defaultPrevented ).toBe( false );
		expect( global.__ecRouter.navigate ).not.toHaveBeenCalled();
	} );

	it( 'restores results and focus after history navigation swaps the regions', async () => {
		const focused = tab( 'this-weekend' );
		focused.focus();
		global.__ecRouter.navigate.mockImplementationOnce( async () =>
			swapResults( 'calendar-weekend' )
		);
		await piece.actions.navigateScope( click( focused ) );
		expect( updates ).toHaveLength( 1 );

		// Back button: the router swaps the regions to the previous document
		// (server markup marks the Tonight tab current) and the watch runs.
		tab( 'this-weekend' ).removeAttribute( 'aria-current' );
		tab( 'tonight' ).setAttribute( 'aria-current', 'page' );
		swapResults( 'calendar-tonight' );
		piece.callbacks.syncCalendarRegion();

		expect( updates ).toHaveLength( 2 );
		expect( document.querySelector( '.data-machine-events-content' ).textContent ).toBe(
			'calendar-tonight'
		);
	} );

	it( 'moves focus to the active tab when the swap took it from the tabs', async () => {
		tab( 'this-weekend' ).focus();
		global.__ecRouter.navigate.mockImplementationOnce( async () => {
			swapResults( 'calendar-weekend' );
			document.body.focus();
		} );
		await piece.actions.navigateScope( click( tab( 'this-weekend' ) ) );
		piece.callbacks.syncCalendarRegion();

		expect( document.activeElement ).toBe( tab( 'this-weekend' ) );
	} );
} );

/**
 * `extrachill/events` near-me-location piece: Near Me geolocation on the
 * Interactivity router (extrachill#2029), ported from the classic Near Me
 * location-state suite.
 */
/* global afterEach, beforeEach, describe, expect, it, jest */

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
jest.mock(
	'extrachill-events/calendar-router',
	() => jest.requireActual( './calendar-router' ),
	{ virtual: true }
);

const fallbackMessage =
	"We couldn't determine your location. Choose a city or search an area.";
const timeoutMessage =
	"We found you, but couldn't load nearby shows. Pick a city below or try again.";
const scopedUrl = 'http://localhost/near-me/?lat=32.776500&lng=-79.931100';

async function flush() {
	for ( let i = 0; i < 10; i++ ) {
		await Promise.resolve();
	}
}

function renderNearMe() {
	document.body.innerHTML = `
		<div class="near-me-location" data-wp-router-region="extrachill-events/near-me">
			<div class="near-me-detect">
				<div class="near-me-loading" role="status" aria-live="polite">
					<div class="near-me-spinner"></div>
					<p class="near-me-status">Detecting your location...</p>
				</div>
			</div>
			<div class="near-me-cities"><h2>Browse by City</h2></div>
		</div>
		<div class="near-me-results is-location-pending">
			<div class="data-machine-events-map-root" data-initialized="1"></div>
			<div data-wp-router-region="extrachill-events/calendar">
				<div class="data-machine-events-calendar">
					<div class="data-machine-events-content" data-wp-key="calendar-a:data-machine-events-content">Worldwide events</div>
				</div>
			</div>
		</div>`;
}

/**
 * Server state for `state.nearMe`, as extrachill_events_near_me_state() prints it.
 *
 * @param {Object} extra State overrides.
 * @return {Object} Server state.
 */
function serverState( extra = {} ) {
	return {
		hasLocation: false,
		hasAccountMarket: false,
		pageUrl: 'http://localhost/near-me/',
		timeoutMs: 10000,
		pending: true,
		detectDisplay: null,
		loadingDisplay: 'flex',
		spinnerDisplay: null,
		citiesDisplay: 'block',
		status: 'Detecting your location...',
		retryUrl: '',
		...extra,
	};
}

function geolocate( latitude = 32.7765, longitude = -79.9311 ) {
	return {
		getCurrentPosition: ( success ) =>
			success( { coords: { latitude, longitude } } ),
	};
}

function deny( code = 1 ) {
	return {
		getCurrentPosition: ( success, error ) =>
			error( {
				code,
				PERMISSION_DENIED: 1,
				POSITION_UNAVAILABLE: 2,
				TIMEOUT: 3,
			} ),
	};
}

/** Simulate the router swapping the calendar region to the scoped document. */
function swapToScopedResults() {
	const content = document.querySelector( '.data-machine-events-content' );
	content.setAttribute(
		'data-wp-key',
		'calendar-b:data-machine-events-content'
	);
	content.textContent = 'Nearby events';
}

describe( 'Near Me location states', () => {
	let piece;
	let router;
	let cleanup;

	function loadNearMe( geolocation, extraState = {} ) {
		Object.defineProperty( navigator, 'geolocation', {
			configurable: true,
			value: geolocation,
		} );
		jest.isolateModules( () => {
			router = require( 'extrachill-events/calendar-router' );
			piece = require( './near-me-location' );
		} );
		router.pageLoader.load = jest.fn();
		piece.state.nearMe = serverState( extraState );
		// Hydration: the calendar region watch, then the Near Me init.
		router.callbacks.syncCalendarRegion();
		cleanup = piece.callbacks.initNearMe();
		return piece.state.nearMe;
	}

	function results() {
		return document.querySelector( '.near-me-results' );
	}

	beforeEach( () => {
		renderNearMe();
		window.history.replaceState( {}, '', '/near-me/' );
		global.__ecRouter = { navigate: jest.fn( () => new Promise( () => {} ) ) };
	} );

	afterEach( () => {
		if ( typeof cleanup === 'function' ) {
			cleanup();
		}
		cleanup = undefined;
		jest.useRealTimers();
	} );

	it( 'registers its actions on the events store namespace', () => {
		loadNearMe( deny() );
		expect( typeof piece.actions.useLocation ).toBe( 'function' );
		expect( typeof piece.actions.navigateScope ).toBe( 'function' );
	} );

	it.each( [ 1, 2, 3 ] )(
		'shows the accessible fallback for geolocation error code %s',
		( code ) => {
			const ui = loadNearMe( deny( code ) );

			expect( ui.status ).toBe( fallbackMessage );
			expect( ui.spinnerDisplay ).toBe( 'none' );
			expect( ui.citiesDisplay ).toBe( 'block' );
			expect(
				document
					.querySelector( '.near-me-loading' )
					.getAttribute( 'role' )
			).toBe( 'status' );
			expect( results().classList.contains( 'is-location-pending' ) ).toBe(
				true
			);
			expect( global.__ecRouter.navigate ).not.toHaveBeenCalled();
		}
	);

	it( 'handles browsers without geolocation', () => {
		const ui = loadNearMe( undefined );

		expect( ui.status ).toBe( fallbackMessage );
		expect( ui.citiesDisplay ).toBe( 'block' );
	} );

	it( 'keeps account-market results when geolocation fails', () => {
		const resize = jest.fn();
		window.addEventListener( 'resize', resize );
		const ui = loadNearMe( deny(), {
			hasAccountMarket: true,
			pending: false,
		} );
		window.removeEventListener( 'resize', resize );

		expect( ui.detectDisplay ).toBe( 'none' );
		expect( ui.status ).not.toBe( fallbackMessage );
		expect( resize ).toHaveBeenCalled();
	} );

	it( 'does nothing when the URL already carries a location', () => {
		const getCurrentPosition = jest.fn();
		const ui = loadNearMe( { getCurrentPosition }, { hasLocation: true } );

		expect( ui.detectDisplay ).toBe( 'none' );
		expect( getCurrentPosition ).not.toHaveBeenCalled();
	} );

	it( 'does not geolocate again when the router swaps the region in at the scoped URL', async () => {
		const getCurrentPosition = jest.fn( ( success ) =>
			success( { coords: { latitude: 32.7765, longitude: -79.9311 } } )
		);
		global.__ecRouter.navigate.mockImplementationOnce( async ( href ) => {
			window.history.replaceState( {}, '', href );
			swapToScopedResults();
		} );
		loadNearMe( { getCurrentPosition } );
		await flush();

		// The swapped region's init runs again.
		piece.callbacks.initNearMe();
		await flush();

		expect( getCurrentPosition ).toHaveBeenCalledTimes( 1 );
		expect( global.__ecRouter.navigate ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'navigates to the server-rendered scoped URL and reveals results once it renders', async () => {
		let finish;
		global.__ecRouter.navigate.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					finish = resolve;
				} )
		);
		const recenter = jest.fn();
		const userLocation = jest.fn();
		document.addEventListener( 'data-machine-map-recenter', recenter );
		document.addEventListener(
			'data-machine-map-set-user-location',
			userLocation
		);

		const ui = loadNearMe( geolocate() );
		await flush();

		expect( global.__ecRouter.navigate ).toHaveBeenCalledWith( scopedUrl, {
			loadingAnimation: false,
			replace: true,
			timeout: 30000,
		} );
		expect( ui.status ).toBe( 'Found you! Loading nearby events...' );
		expect( ui.spinnerDisplay ).toBe( 'block' );
		expect( router.state.calendarBusy ).toBe( 'true' );
		expect( results().classList.contains( 'is-location-pending' ) ).toBe(
			true
		);

		swapToScopedResults();
		finish();
		await flush();

		expect( results().classList.contains( 'is-location-pending' ) ).toBe(
			false
		);
		expect( ui.citiesDisplay ).toBe( 'none' );
		expect( ui.detectDisplay ).toBe( 'none' );
		expect( router.state.calendarBusy ).toBeNull();
		expect( recenter.mock.calls[ 0 ][ 0 ].detail ).toEqual( {
			lat: 32.7765,
			lng: -79.9311,
			zoom: 12,
			authority: 'user-location',
		} );
		expect( userLocation.mock.calls[ 0 ][ 0 ].detail ).toEqual( {
			lat: 32.7765,
			lng: -79.9311,
		} );

		document.removeEventListener( 'data-machine-map-recenter', recenter );
		document.removeEventListener(
			'data-machine-map-set-user-location',
			userLocation
		);
	} );

	it( 'falls back to a full page load of the scoped URL when navigation fails', async () => {
		global.__ecRouter.navigate.mockImplementationOnce( () =>
			Promise.reject( new Error( 'Offline' ) )
		);
		loadNearMe( geolocate() );
		await flush();

		expect( router.pageLoader.load ).toHaveBeenCalledWith( scopedUrl );
		expect( results().classList.contains( 'is-location-pending' ) ).toBe(
			true
		);
	} );

	it( 'accepts an explicit area search after geolocation fails', () => {
		const ui = loadNearMe( deny() );

		document.dispatchEvent(
			new CustomEvent( 'data-machine-map-bounds-changed', {
				detail: { authority: 'manual-search' },
			} )
		);
		expect( ui.status ).toBe( 'Loading events for that area...' );

		document
			.querySelector( '.data-machine-events-calendar' )
			.dispatchEvent(
				new CustomEvent( 'data-machine-calendar-content-updated' )
			);
		expect( results().classList.contains( 'is-location-pending' ) ).toBe(
			false
		);
		expect( ui.citiesDisplay ).toBe( 'none' );
	} );

	it( 'ignores map moves that are not a user or search authority', () => {
		const ui = loadNearMe( deny() );

		document.dispatchEvent(
			new CustomEvent( 'data-machine-map-bounds-changed', {
				detail: { authority: 'pan' },
			} )
		);
		document
			.querySelector( '.data-machine-events-calendar' )
			.dispatchEvent(
				new CustomEvent( 'data-machine-calendar-content-updated' )
			);

		expect( ui.status ).toBe( fallbackMessage );
		expect( results().classList.contains( 'is-location-pending' ) ).toBe(
			true
		);
	} );

	describe( 'scoped results timeout', () => {
		it( 'falls back to the city grid with a retry link when scoped results never arrive', async () => {
			jest.useFakeTimers();
			const ui = loadNearMe( geolocate() );
			await flush();

			jest.advanceTimersByTime( 9999 );
			expect( ui.status ).toBe( 'Found you! Loading nearby events...' );

			jest.advanceTimersByTime( 1 );
			expect( ui.status ).toBe( timeoutMessage );
			expect( ui.spinnerDisplay ).toBe( 'none' );
			expect( ui.citiesDisplay ).toBe( 'block' );
			expect( ui.retryUrl ).toBe( scopedUrl );
			expect(
				results().classList.contains( 'is-location-pending' )
			).toBe( true );
		} );

		it( 'honors the server timeout when provided', async () => {
			jest.useFakeTimers();
			const ui = loadNearMe( geolocate(), { timeoutMs: 5000 } );
			await flush();

			expect( global.__ecRouter.navigate.mock.calls[ 0 ][ 1 ].timeout ).toBe(
				15000
			);
			jest.advanceTimersByTime( 4999 );
			expect( ui.status ).not.toBe( timeoutMessage );

			jest.advanceTimersByTime( 1 );
			expect( ui.status ).toBe( timeoutMessage );
		} );

		it( 'clears the timer and reveals results when the scoped document renders in time', async () => {
			jest.useFakeTimers();
			global.__ecRouter.navigate.mockImplementationOnce( async () =>
				swapToScopedResults()
			);
			const ui = loadNearMe( geolocate() );
			await flush();

			jest.advanceTimersByTime( 60000 );
			expect( ui.status ).not.toBe( timeoutMessage );
			expect( ui.retryUrl ).toBe( '' );
			expect(
				results().classList.contains( 'is-location-pending' )
			).toBe( false );
			expect( ui.citiesDisplay ).toBe( 'none' );
		} );

		it( 'waits for data-machine-map-ready before recentering an uninitialized map', async () => {
			const recenter = jest.fn();
			document.addEventListener( 'data-machine-map-recenter', recenter );
			document
				.querySelector( '.data-machine-events-map-root' )
				.setAttribute( 'data-initialized', '0' );
			global.__ecRouter.navigate.mockImplementationOnce( async () =>
				swapToScopedResults()
			);
			loadNearMe( geolocate() );
			await flush();

			expect( recenter ).not.toHaveBeenCalled();
			// Data attributes are set so a map that initializes now picks
			// up the center on init.
			expect(
				document.querySelector( '.data-machine-events-map-root' )
					.dataset.centerLat
			).toBe( '32.776500' );

			document
				.querySelector( '.data-machine-events-map-root' )
				.dispatchEvent(
					new CustomEvent( 'data-machine-map-ready', {
						bubbles: true,
					} )
				);

			expect( recenter ).toHaveBeenCalledTimes( 1 );
			expect( recenter.mock.calls[ 0 ][ 0 ].detail.authority ).toBe(
				'user-location'
			);
			document.removeEventListener( 'data-machine-map-recenter', recenter );
		} );
	} );
} );

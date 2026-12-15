/* global afterEach, beforeEach, describe, expect, it, jest */

let visibility;

beforeEach( () => {
	jest.useFakeTimers();
	visibility = jest.spyOn( document, 'visibilityState', 'get' );
	visibility.mockReturnValue( 'visible' );
} );

afterEach( () => {
	jest.useRealTimers();
	jest.restoreAllMocks();
	delete global.ecViewTracking;
} );

const startTracker = ( config, beaconAccepted = true ) => {
	global.ecViewTracking = config;
	global.Blob = class Blob {
		constructor( parts ) {
			this.body = parts.join( '' );
		}
	};
	Object.defineProperty( global.navigator, 'sendBeacon', {
		configurable: true,
		value: jest.fn( () => beaconAccepted ),
	} );
	Object.defineProperty( document, 'referrer', {
		configurable: true,
		value: '',
	} );

	jest.isolateModules( () => require( './view-tracking' ) );

	return global.navigator.sendBeacon;
};

const runTracker = ( config ) => {
	const beacon = startTracker( config );
	jest.advanceTimersByTime( 10000 );
	return JSON.parse( beacon.mock.calls[ 0 ][ 1 ].body );
};

const routeConfig = {
	postId: 0,
	sourcePath: '/locations/charleston/',
	routeFamily: 'archive',
	proof: 'a'.repeat( 64 ),
	endpoint:
		'/wp-json/wp-abilities/v1/abilities/extrachill/track-page-view/run',
};

describe( 'pageview engagement gate', () => {
	const setVisibility = ( state ) => {
		visibility.mockReturnValue( state );
		document.dispatchEvent( new Event( 'visibilitychange' ) );
	};

	it( 'accumulates only visible dwell and sends once for a passive view', () => {
		setVisibility( 'hidden' );
		const beacon = startTracker( routeConfig );
		jest.advanceTimersByTime( 20000 );
		expect( beacon ).not.toHaveBeenCalled();

		setVisibility( 'visible' );
		jest.advanceTimersByTime( 4000 );
		setVisibility( 'hidden' );
		jest.advanceTimersByTime( 20000 );
		expect( beacon ).not.toHaveBeenCalled();

		setVisibility( 'visible' );
		jest.advanceTimersByTime( 5999 );
		expect( beacon ).not.toHaveBeenCalled();
		jest.advanceTimersByTime( 1 );
		expect( beacon ).toHaveBeenCalledTimes( 1 );

		setVisibility( 'hidden' );
		setVisibility( 'visible' );
		jest.advanceTimersByTime( 10000 );
		expect( beacon ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [ 'pointerdown', 'keydown', 'wheel', 'touchstart' ] )(
		'requires 1.5s of visible dwell even after trusted %s',
		( type ) => {
			const listeners = jest.spyOn( window, 'addEventListener' );
			const beacon = startTracker( routeConfig );
			const [ , interact ] = listeners.mock.calls.find(
				( [ eventType ] ) => eventType === type
			);
			// jsdom dispatch cannot produce trusted input; exercise the wired callback.
			interact( { isTrusted: true } );
			jest.advanceTimersByTime( 1499 );
			expect( beacon ).not.toHaveBeenCalled();
			jest.advanceTimersByTime( 1 );
			expect( beacon ).toHaveBeenCalledTimes( 1 );
		}
	);

	it( 'does not shorten the dwell for synthetic events', () => {
		const beacon = startTracker( routeConfig );
		window.dispatchEvent( new Event( 'pointerdown' ) );
		jest.advanceTimersByTime( 9999 );
		expect( beacon ).not.toHaveBeenCalled();
		jest.advanceTimersByTime( 1 );
		expect( beacon ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'uses keepalive when the view qualifies on hide and Beacon declines it', () => {
		const fetch = jest.fn().mockResolvedValue( {} );
		const originalFetch = window.fetch;
		window.fetch = fetch;
		const now = jest
			.spyOn( window.performance, 'now' )
			.mockReturnValue( 0 );

		try {
			const beacon = startTracker( routeConfig, false );
			// Advance visible time without firing the dwell timer.
			now.mockReturnValue( 10000 );
			setVisibility( 'hidden' );
			expect( beacon ).toHaveBeenCalledTimes( 1 );
			expect( fetch ).toHaveBeenCalledTimes( 1 );
			expect( fetch ).toHaveBeenCalledWith(
				routeConfig.endpoint,
				expect.objectContaining( { method: 'POST', keepalive: true } )
			);
		} finally {
			window.fetch = originalFetch;
		}
	} );
} );

describe( 'anonymous pageview payload', () => {
	beforeEach( () => {
		delete window.matchMedia;
	} );

	afterEach( () => {
		delete global.ecViewTracking;
		jest.restoreAllMocks();
	} );

	it.each( [
		[ 'location archive', routeConfig ],
		[ 'query scope and search', routeConfig ],
		[ 'back navigation cached config', { ...routeConfig, postId: '0' } ],
	] )( 'omits route-level post_id for %s', ( label, config ) => {
		const payload = runTracker( config );

		expect( label ).toBeTruthy();
		expect( payload.input ).toEqual( {
			source_path: '/locations/charleston/',
			route_family: 'archive',
			proof: 'a'.repeat( 64 ),
		} );
	} );

	it( 'normalizes a cached singular post ID to an integer', () => {
		const payload = runTracker( {
			...routeConfig,
			postId: '236584',
			sourcePath: '/events/charleston-indie-night/',
			routeFamily: 'singular',
		} );

		expect( payload.input.post_id ).toBe( 236584 );
	} );
} );

describe( 'browser automation signal', () => {
	afterEach( () => {
		delete global.ecViewTracking;
		delete global.navigator.webdriver;
	} );

	it.each( [
		[ true, { automation: 'webdriver' } ],
		[ false, {} ],
		[ undefined, {} ],
	] )(
		'only sends the positive WebDriver signal (%s)',
		( value, expected ) => {
			Object.defineProperty( global.navigator, 'webdriver', {
				configurable: true,
				value,
			} );
			const { input } = runTracker( routeConfig );
			expect( input ).toEqual( {
				source_path: routeConfig.sourcePath,
				route_family: routeConfig.routeFamily,
				proof: routeConfig.proof,
				...expected,
			} );
		}
	);
} );

describe( 'campaign attribution', () => {
	afterEach( () => {
		delete global.ecViewTracking;
		window.history.replaceState( {}, '', '/' );
		jest.restoreAllMocks();
	} );

	it( 'forwards utm_source, utm_medium and utm_campaign from the landing URL', () => {
		window.history.replaceState(
			{},
			'',
			'/events/?utm_source=newsletter&utm_medium=email&utm_campaign=learn-ai&utm_content=footer&email=user@example.com'
		);

		const payload = runTracker( routeConfig );

		expect( payload.input.utm_source ).toBe( 'newsletter' );
		expect( payload.input.utm_medium ).toBe( 'email' );
		expect( payload.input.utm_campaign ).toBe( 'learn-ai' );
		expect( payload.input ).not.toHaveProperty( 'utm_content' );
		expect( payload.input ).not.toHaveProperty( 'email' );
	} );

	it( 'sends no campaign fields for untagged landings', () => {
		window.history.replaceState( {}, '', '/events/' );

		const payload = runTracker( routeConfig );

		expect( payload.input ).not.toHaveProperty( 'utm_source' );
		expect( payload.input ).not.toHaveProperty( 'utm_campaign' );
	} );
} );

describe( 'display preferences', () => {
	afterEach( () => {
		delete window.matchMedia;
		delete global.ecViewTracking;
		jest.restoreAllMocks();
	} );

	it.each( [
		[ true, true, 'more' ],
		[ false, false, 'less' ],
		[ false, true, 'no-preference' ],
	] )(
		'detects dark=%s, reduced motion=%s, contrast=%s',
		( dark, reduce, contrast ) => {
			const preferences = {
				'(prefers-color-scheme: dark)': dark,
				'(prefers-reduced-motion: reduce)': reduce,
				[ `(prefers-contrast: ${ contrast })` ]: true,
			};
			window.matchMedia = jest.fn( ( query ) => ( {
				matches: preferences[ query ] === true,
			} ) );
			const { input } = runTracker( routeConfig );
			expect( input.color_scheme ).toBe( dark ? 'dark' : 'light' );
			expect( input.reduced_motion ).toBe( reduce );
			expect( input.contrast ).toBe( contrast );
		}
	);

	it( 'omits preferences without matchMedia', () => {
		delete window.matchMedia;
		const { input } = runTracker( routeConfig );
		expect( input ).not.toHaveProperty( 'color_scheme' );
		expect( input ).not.toHaveProperty( 'reduced_motion' );
		expect( input ).not.toHaveProperty( 'contrast' );
	} );
} );

describe( 'client-side visitor cookie mint', () => {
	let cookieJar;
	let cookieSetter;

	const runMintTracker = ( config, navigatorOverrides = {} ) => {
		global.ecViewTracking = config;
		global.Blob = class Blob {
			constructor( parts ) {
				this.body = parts.join( '' );
			}
		};
		Object.defineProperty( global.navigator, 'sendBeacon', {
			configurable: true,
			value: jest.fn( () => true ),
		} );
		Object.defineProperty( document, 'referrer', {
			configurable: true,
			value: '',
		} );
		Object.keys( navigatorOverrides ).forEach( ( key ) => {
			Object.defineProperty( global.navigator, key, {
				configurable: true,
				value: navigatorOverrides[ key ],
			} );
			Object.defineProperty( window, key, {
				configurable: true,
				value: navigatorOverrides[ key ],
			} );
		} );

		jest.isolateModules( () => require( './view-tracking' ) );
		jest.advanceTimersByTime( 10000 );
	};

	const mintConfig = {
		...routeConfig,
		cookieName: 'ec_vid',
		cookieDomain: '.extrachill.com',
		cookieMaxAge: 31557600,
	};

	const UUID_V4_PATTERN =
		/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

	beforeEach( () => {
		cookieJar = '';
		cookieSetter = jest.fn( ( value ) => {
			cookieJar = cookieJar ? cookieJar + '; ' + value : value;
		} );
		Object.defineProperty( document, 'cookie', {
			configurable: true,
			get: () => cookieJar,
			set: cookieSetter,
		} );
	} );

	afterEach( () => {
		delete global.ecViewTracking;
		delete document.cookie;
		// defineProperty() overrides are not jest mocks; reset them manually
		// so an opt-out fixture never leaks into a later test.
		[ 'globalPrivacyControl', 'doNotTrack' ].forEach( ( key ) => {
			delete global.navigator[ key ];
			delete global[ key ];
		} );
		jest.restoreAllMocks();
	} );
	it( 'mints a UUIDv4 cookie when none exists', () => {
		runMintTracker( mintConfig );

		expect( cookieSetter ).toHaveBeenCalledTimes( 1 );
		const written = cookieSetter.mock.calls[ 0 ][ 0 ];
		const match = written.match( /^ec_vid=([^;]+);/ );
		expect( match ).not.toBeNull();
		expect( match[ 1 ] ).toMatch( UUID_V4_PATTERN );
	} );

	it( 'preserves the network-root cookie attributes', () => {
		runMintTracker( mintConfig );

		const written = cookieSetter.mock.calls[ 0 ][ 0 ];
		expect( written ).toContain( 'domain=.extrachill.com' );
		expect( written ).toContain( 'path=/' );
		expect( written ).toContain( 'max-age=31557600' );
		expect( written ).toContain( 'Secure' );
		expect( written ).toContain( 'SameSite=Lax' );
	} );

	it( 'never re-mints when a visitor cookie already exists', () => {
		cookieJar = 'ec_vid=123e4567-e89b-42d3-a456-426614174000';

		runMintTracker( mintConfig );

		expect( cookieSetter ).not.toHaveBeenCalled();
		expect( cookieJar ).toBe(
			'ec_vid=123e4567-e89b-42d3-a456-426614174000'
		);
	} );

	it.each( [
		[ 'GPC', 'globalPrivacyControl', true ],
		[ 'DNT', 'doNotTrack', '1' ],
	] )(
		'does not mint for a %s opt-out browser',
		( label, property, value ) => {
			expect( label ).toBeTruthy();
			runMintTracker( mintConfig, { [ property ]: value } );

			expect( cookieSetter ).not.toHaveBeenCalled();
			expect( cookieJar ).not.toContain( 'ec_vid=' );
		}
	);

	it( 'does not mint when the server supplies no first-party cookie domain', () => {
		runMintTracker( { ...mintConfig, cookieDomain: '' } );

		expect( cookieSetter ).not.toHaveBeenCalled();
	} );

	it( 'does not mint when the platform has no CSPRNG', () => {
		const originalCrypto = window.crypto;
		Object.defineProperty( window, 'crypto', {
			configurable: true,
			value: undefined,
		} );

		try {
			runMintTracker( mintConfig );
		} finally {
			Object.defineProperty( window, 'crypto', {
				configurable: true,
				value: originalCrypto,
			} );
		}

		expect( cookieSetter ).not.toHaveBeenCalled();
	} );

	it( 'mints before the pageview beacon fires so the first pageview carries identity', () => {
		let mintedBeforeBeacon = false;
		global.Blob = class Blob {
			constructor( parts ) {
				this.body = parts.join( '' );
			}
		};
		Object.defineProperty( global.navigator, 'sendBeacon', {
			configurable: true,
			value: jest.fn( () => {
				mintedBeforeBeacon = /ec_vid=[0-9a-f-]{36}/.test( cookieJar );
				return true;
			} ),
		} );
		Object.defineProperty( document, 'referrer', {
			configurable: true,
			value: '',
		} );
		global.ecViewTracking = mintConfig;

		jest.isolateModules( () => require( './view-tracking' ) );

		expect( mintedBeforeBeacon ).toBe( false );
		jest.advanceTimersByTime( 10000 );
		expect( mintedBeforeBeacon ).toBe( true );
	} );
} );

/**
 * `extrachill/events` piece: Near Me browser geolocation.
 *
 * Replaces the classic Near Me script. inc/core/near-me.php renders the
 * detect UI from `state.nearMe` (status text, loading/spinner/city-grid
 * visibility, retry link) inside the `extrachill-events/near-me` router region.
 *
 * - On hydration the store asks the browser for its location.
 * - Granted: `actions.useLocation` navigates, through the Interactivity
 *   router, to the server-rendered `/near-me/?lat=&lng=` URL (replacing the
 *   history entry), which swaps the detect region and the calendar region
 *   with nearby results. The map is not a region: it is recentered on the
 *   user, which keeps the viewport-is-the-radius geo-sync behavior.
 * - The navigation is bounded: if scoped results have not rendered in time,
 *   the city grid and a retry link (a plain link to the scoped URL) appear. A
 *   failed navigation falls back to a full page load of the scoped URL.
 * - Denied or unavailable: the city grid fallback, unless the account market
 *   already scopes the server-rendered results.
 * - An explicit map area search while results are pending reveals the
 *   calendar once it reports updated content.
 */
/**
 * External dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Sibling events piece, resolved through the script module import map.
import { navigateCalendar } from 'extrachill-events/calendar-router';
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store } from '@wordpress/interactivity';

const MESSAGES = {
	found: 'Found you! Loading nearby events...',
	area: 'Loading events for that area...',
	fallback: "We couldn't determine your location. Choose a city or search an area.",
	timeout: "We found you, but couldn't load nearby shows. Pick a city below or try again.",
};

let awaitingScopedResults = false;
let scopedResultsTimer = null;
let waitingForMapReady = false;
let pendingUserCenter = null;
// Geolocation runs once per page load, not again when the router swaps the
// Near Me region in (which re-runs its init).
let detected = false;

/**
 * Whether the current URL already carries coordinates.
 *
 * @return {boolean} True for `?lat=&lng=` URLs.
 */
function urlHasLocation() {
	const params = new URL( window.location.href ).searchParams;
	return params.has( 'lat' ) && params.has( 'lng' );
}

/**
 * Near Me UI state.
 *
 * @return {Object} `state.nearMe`.
 */
function nearMe() {
	if ( ! state.nearMe ) {
		state.nearMe = {};
	}
	return state.nearMe;
}

/**
 * Localized message.
 *
 * @param {string} key Message key.
 * @return {string} Message.
 */
function message( key ) {
	return nearMe().messages?.[ key ] || MESSAGES[ key ];
}

function resultsElement() {
	return document.querySelector( '.near-me-results' );
}

function mapRoot() {
	return document.querySelector( '.data-machine-events-map-root' );
}

function showLoading( text ) {
	const ui = nearMe();
	ui.loadingDisplay = 'flex';
	ui.spinnerDisplay = 'block';
	ui.status = text;
}

function showFallback() {
	const ui = nearMe();
	ui.loadingDisplay = 'flex';
	ui.spinnerDisplay = 'none';
	ui.status = message( 'fallback' );
	ui.citiesDisplay = 'block';
}

function hideDetectUI() {
	nearMe().detectDisplay = 'none';
	// The map container's viewport changes when the detect UI hides.
	// Leaflet needs to recalculate its size to enable proper interaction.
	window.dispatchEvent( new Event( 'resize' ) );
}

function clearScopedResultsTimer() {
	if ( scopedResultsTimer ) {
		clearTimeout( scopedResultsTimer );
		scopedResultsTimer = null;
	}
}

/**
 * Degrade to the city grid with a retry link to the scoped URL.
 *
 * @param {string} retryUrl Scoped URL; loading it renders nearby results server-side.
 */
function showScopedResultsTimeout( retryUrl ) {
	scopedResultsTimer = null;
	// Stop reacting to stray content updates: whatever loads next was not
	// confirmed as nearby results.
	awaitingScopedResults = false;
	const ui = nearMe();
	ui.spinnerDisplay = 'none';
	ui.status = message( 'timeout' );
	ui.retryUrl = retryUrl;
	ui.citiesDisplay = 'block';
}

function startScopedResultsTimer( retryUrl ) {
	clearScopedResultsTimer();
	const timeout = nearMe().timeoutMs > 0 ? nearMe().timeoutMs : 10000;
	scopedResultsTimer = setTimeout( () => showScopedResultsTimeout( retryUrl ), timeout );
}

function isPending() {
	return !! resultsElement()?.classList.contains( 'is-location-pending' );
}

function revealScopedResults() {
	clearScopedResultsTimer();
	awaitingScopedResults = false;
	resultsElement()?.classList.remove( 'is-location-pending' );
	const ui = nearMe();
	ui.pending = false;
	ui.citiesDisplay = 'none';
	ui.retryUrl = '';
	hideDetectUI();
}

function recenterMap( lat, lng ) {
	document.dispatchEvent(
		new CustomEvent( 'data-machine-map-recenter', {
			detail: {
				lat: parseFloat( lat ),
				lng: parseFloat( lng ),
				zoom: 12,
				authority: 'user-location',
			},
		} )
	);

	// Add the blue dot marker for user location.
	document.dispatchEvent(
		new CustomEvent( 'data-machine-map-set-user-location', {
			detail: {
				lat: parseFloat( lat ),
				lng: parseFloat( lng ),
			},
		} )
	);
}

/**
 * Center the map on the user, now or once the map reports it is ready.
 *
 * Recenter events dispatched before the map attaches its listeners are
 * dropped, so an uninitialized map is recentered on data-machine-map-ready.
 *
 * @param {string} lat Latitude.
 * @param {string} lng Longitude.
 */
function centerMapOnUser( lat, lng ) {
	const root = mapRoot();
	if ( ! root ) {
		return;
	}
	// The map reads these on init.
	root.dataset.centerLat = lat;
	root.dataset.centerLon = lng;
	root.dataset.userLat = lat;
	root.dataset.userLon = lng;

	if ( root.dataset.initialized === '1' ) {
		recenterMap( lat, lng );
	} else {
		waitingForMapReady = true;
		pendingUserCenter = { lat, lng };
	}
}

function onBoundsChanged( event ) {
	if ( ! isPending() || ! [ 'manual-search', 'user-location' ].includes( event.detail?.authority ) ) {
		return;
	}
	awaitingScopedResults = true;
	showLoading( message( 'area' ) );
}

function onContentUpdated( event ) {
	if ( awaitingScopedResults && event.target?.closest?.( '.near-me-results' ) ) {
		revealScopedResults();
	}
}

function onMapReady( event ) {
	if ( ! waitingForMapReady || ! event.target?.classList?.contains( 'data-machine-events-map-root' ) ) {
		return;
	}
	waitingForMapReady = false;
	if ( pendingUserCenter ) {
		recenterMap( pendingUserCenter.lat, pendingUserCenter.lng );
		pendingUserCenter = null;
	}
}

export const { state, actions, callbacks } = store( 'extrachill/events', {
	actions: {
		/** Ask the browser for its location. */
		detectLocation() {
			if ( ! navigator.geolocation ) {
				showFallback();
				return;
			}
			nearMe().loadingDisplay = 'flex';
			navigator.geolocation.getCurrentPosition(
				( position ) => actions.useLocation( position ),
				() => actions.locationUnavailable(),
				{
					enableHighAccuracy: true,
					timeout: 10000,
					maximumAge: 300000,
				}
			);
		},

		/**
		 * Location granted: navigate to the server-rendered nearby results.
		 *
		 * @param {GeolocationPosition} position Browser position.
		 */
		*useLocation( position ) {
			const lat = position.coords.latitude.toFixed( 6 );
			const lng = position.coords.longitude.toFixed( 6 );
			const url = new URL( nearMe().pageUrl || window.location.href, window.location.href );
			url.searchParams.set( 'lat', lat );
			url.searchParams.set( 'lng', lng );
			const href = url.toString();

			awaitingScopedResults = true;
			showLoading( message( 'found' ) );
			startScopedResultsTimer( href );

			const timeoutMs = nearMe().timeoutMs > 0 ? nearMe().timeoutMs : 10000;
			// The timer above owns the visible timeout; the router only
			// reloads the scoped URL when the document never arrives.
			const rendered = yield* navigateCalendar( href, { replace: true, timeout: timeoutMs * 3 } );
			if ( ! rendered ) {
				return;
			}
			revealScopedResults();
			centerMapOnUser( lat, lng );
		},

		/** Location denied, unavailable or timed out. */
		locationUnavailable() {
			// The server-rendered calendar/map already use the account market.
			// Keep that result instead of dropping to anonymous city discovery.
			if ( nearMe().hasAccountMarket ) {
				hideDetectUI();
				return;
			}
			showFallback();
		},
	},
	callbacks: {
		/**
		 * Hydration: wire the map and calendar signals, then geolocate.
		 *
		 * @return {Function|undefined} Cleanup.
		 */
		initNearMe() {
			// Coordinates in the URL: the server already rendered nearby results.
			if ( nearMe().hasLocation || urlHasLocation() ) {
				nearMe().detectDisplay = 'none';
				return undefined;
			}
			if ( detected ) {
				return undefined;
			}
			detected = true;

			document.addEventListener( 'data-machine-map-bounds-changed', onBoundsChanged );
			document.addEventListener( 'data-machine-calendar-content-updated', onContentUpdated, true );
			document.addEventListener( 'data-machine-map-ready', onMapReady );

			actions.detectLocation();

			return () => {
				clearScopedResultsTimer();
				document.removeEventListener( 'data-machine-map-bounds-changed', onBoundsChanged );
				document.removeEventListener( 'data-machine-calendar-content-updated', onContentUpdated, true );
				document.removeEventListener( 'data-machine-map-ready', onMapReady );
			};
		},
	},
} );

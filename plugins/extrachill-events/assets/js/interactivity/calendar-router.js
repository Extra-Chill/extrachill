/**
 * `extrachill/events` piece: calendar navigation through the Interactivity router.
 *
 * Replaces the classic discovery scope-tab script, which fetched calendar HTML
 * from REST and patched the page by hand. Discovery scope tabs (and the Near
 * Me location step, see near-me-location.js) now navigate to real,
 * server-rendered URLs with core's `@wordpress/interactivity-router`:
 *
 * - inc/core/interactivity-calendar-router.php wraps the calendar block in the
 *   `extrachill-events/calendar` region and the discovery H1 + tabs in the
 *   `extrachill-events/discovery-header` region, so the title, active tab,
 *   `aria-current` and results all come from the server for the URL.
 * - The router pushes history and handles back/forward itself.
 * - While a document loads, the calendar root is `aria-busy` and the results
 *   carry the calendar's `loading` class; a failed load falls back to a full
 *   page load of the same URL.
 * - After every swap (click or history) the region watch re-initialises the
 *   Data Machine calendar modules by dispatching the same
 *   `data-machine-calendar-content-updated` event the REST swap dispatched,
 *   which also keeps the calendar analytics listener on its existing hook.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getElement, getServerState, withSyncEvent } from '@wordpress/interactivity';

export const CALENDAR_REGION = 'extrachill-events/calendar';

const syncEvent = typeof withSyncEvent === 'function' ? withSyncEvent : ( callback ) => callback;

// The latest navigation wins; older ones never touch state or fall back.
let navigation = 0;
// Key of the calendar results the page last initialised.
let syncedKey;
// Restore focus to the active scope tab when a swap took it from the tabs.
let focusScopeAfterSwap = false;

/** Full page load, the fallback when the router cannot render a document. */
export const pageLoader = {
	/**
	 * @param {string} href Destination.
	 */
	load( href ) {
		window.location.assign( href );
	},
};

/**
 * The routed calendar root, if the page has one.
 *
 * @return {HTMLElement|null} Calendar element.
 */
export function calendarElement() {
	return document.querySelector( `[data-wp-router-region="${ CALENDAR_REGION }"] .data-machine-events-calendar` );
}

/**
 * Key of the calendar results currently in the document.
 *
 * @param {HTMLElement|null} calendar Calendar element.
 * @return {string} Key, or ''.
 */
function resultsKey( calendar ) {
	return calendar?.querySelector( '.data-machine-events-content' )?.getAttribute( 'data-wp-key' ) || '';
}

/**
 * Re-initialise the calendar after the router swapped its results.
 *
 * Runs once per results key, however many times it is called. A Load More
 * button the calendar built from the previous page's pagination is not part
 * of the server markup, so it is removed before the calendar re-hydrates the
 * fresh pagination on `data-machine-calendar-content-updated`.
 *
 * @return {boolean} True when the calendar was re-initialised.
 */
export function syncCalendar() {
	const calendar = calendarElement();
	const key = resultsKey( calendar );
	if ( ! calendar || key === syncedKey ) {
		return false;
	}
	syncedKey = key;
	calendar.querySelectorAll( '.data-machine-events-load-more-nav' ).forEach( ( nav ) => nav.remove() );
	calendar.dispatchEvent(
		new CustomEvent( 'data-machine-calendar-content-updated', {
			bubbles: true,
			detail: { calendar },
		} )
	);
	return true;
}

/**
 * Navigate to a server-rendered calendar URL with the Interactivity router.
 *
 * Delegate with `yield*` from a store action.
 *
 * @param {string}  href            Destination.
 * @param {Object}  options         Options.
 * @param {boolean} options.replace Replace the history entry instead of pushing one.
 * @param {number}  options.timeout Router timeout in milliseconds.
 * @return {Object} Generator that resolves true once the destination rendered.
 */
export function* navigateCalendar( href, { replace = false, timeout } = {} ) {
	const token = ++navigation;
	state.calendarLoading = true;
	try {
		// eslint-disable-next-line import/no-unresolved -- Core script module, loaded on first navigation.
		const router = yield import( '@wordpress/interactivity-router' );
		const options = { loadingAnimation: false, replace };
		if ( timeout ) {
			options.timeout = timeout;
		}
		// The router reloads the page itself when the document is not a
		// usable HTML response or does not arrive in time.
		yield router.actions.navigate( href, options );
		if ( token !== navigation ) {
			return false;
		}
		syncCalendar();
		return true;
	} catch {
		if ( token === navigation ) {
			pageLoader.load( href );
		}
		return false;
	} finally {
		if ( token === navigation ) {
			state.calendarLoading = false;
		}
	}
}

/**
 * Whether a click on a link should stay a plain browser navigation.
 *
 * @param {MouseEvent}        event Click event.
 * @param {HTMLAnchorElement} link  Link.
 * @return {boolean} True for modified, non-primary, cross-origin or unrouted clicks.
 */
export function isPlainNavigation( event, link ) {
	return (
		! link ||
		! calendarElement() ||
		event.defaultPrevented ||
		( event.button ?? 0 ) !== 0 ||
		event.metaKey ||
		event.ctrlKey ||
		event.shiftKey ||
		event.altKey ||
		link.hasAttribute( 'download' ) ||
		( !! link.target && link.target !== '_self' ) ||
		link.origin !== window.location.origin
	);
}

/**
 * Mark a scope tab active right away; the swapped header confirms it.
 *
 * @param {HTMLAnchorElement} link Clicked tab.
 */
function markActiveTab( link ) {
	const nav = link.closest( '.discovery-scope-nav' );
	nav?.querySelectorAll( 'li' ).forEach( ( item ) => {
		item.classList.remove( 'active' );
		item.querySelector( 'a' )?.removeAttribute( 'aria-current' );
	} );
	link.closest( 'li' )?.classList.add( 'active' );
	link.setAttribute( 'aria-current', 'page' );
}

export const { state, actions, callbacks } = store( 'extrachill/events', {
	state: {
		calendarLoading: false,
		/** `aria-busy` of the calendar while a calendar document loads. */
		get calendarBusy() {
			return state.calendarLoading ? 'true' : null;
		},
	},
	actions: {
		/**
		 * Scope tab click: navigate to the scoped discovery URL.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		navigateScope: syncEvent( function* ( event ) {
			const link = getElement().ref?.closest?.( 'a[href]' );
			if ( isPlainNavigation( event, link ) ) {
				return;
			}
			event.preventDefault();
			const nav = link.closest( '.discovery-scope-nav' );
			focusScopeAfterSwap = !! nav && nav.contains( link.ownerDocument.activeElement );
			markActiveTab( link );
			yield* navigateCalendar( link.href );
		} ),
	},
	callbacks: {
		/**
		 * Calendar region watch. Runs on hydration and after every router
		 * swap, including back/forward (the server state changes with each
		 * document): re-initialises the calendar for new results and
		 * restores focus to the active scope tab.
		 */
		syncCalendarRegion() {
			// Reading per-document server state subscribes this watch to swaps.
			if ( typeof getServerState === 'function' ) {
				// eslint-disable-next-line no-unused-expressions -- The read is the subscription.
				getServerState()?.calendarKey;
			}
			if ( undefined === syncedKey ) {
				// First paint: the calendar initialises itself.
				syncedKey = resultsKey( calendarElement() );
				return;
			}
			syncCalendar();
			if ( focusScopeAfterSwap ) {
				focusScopeAfterSwap = false;
				document.querySelector( '.discovery-scope-nav a[aria-current="page"]' )?.focus( { preventScroll: true } );
			}
		},
	},
} );

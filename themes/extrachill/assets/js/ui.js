/**
 * Extra Chill UI Interactivity store (`extrachill/ui`).
 *
 * One store for the theme's generic, server-rendered UI pieces. Each piece
 * keeps its state in the `data-wp-context` the PHP renderer prints, so the
 * first paint is complete before this module hydrates.
 *
 * Pieces:
 * - Responsive tabs (`extrachill_ui_tabs()`): desktop tablist plus a mobile
 *   accordion at the bp-md breakpoint, roving-tabindex keyboard support and
 *   optional hash deep-linking.
 *
 * Root tabs context: { activeTab, expanded, tabs, idPrefix, deepLink }.
 * Every tab button and accordion item adds { tabId } on top of it.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getContext, getElement } from '@wordpress/interactivity';

const ARROW_OPEN = '▲';
const ARROW_CLOSED = '▼';

/**
 * DOM id of a tab's panel, which is also its deep-link hash.
 *
 * @param {Object} context Tabs context.
 * @param {string} tabId   Tab id.
 * @return {string} Panel id.
 */
function panelId( context, tabId ) {
	return `${ context.idPrefix }${ tabId }`;
}

/**
 * Reflect the open tab in the URL without adding history entries.
 *
 * @param {Object}      context Tabs context.
 * @param {string|null} tabId   Open tab, or null to clear this set's hash.
 */
function writeHash( context, tabId ) {
	if ( ! context.deepLink || typeof window === 'undefined' ) {
		return;
	}

	const { history, location } = window;
	if ( ! history || typeof history.replaceState !== 'function' ) {
		return;
	}

	const base = `${ location.pathname }${ location.search }`;
	if ( tabId ) {
		history.replaceState( null, '', `${ base }#${ panelId( context, tabId ) }` );
	} else if ( location.hash.replace( /^#/, '' ).startsWith( context.idPrefix ) ) {
		history.replaceState( null, '', base );
	}
}

/**
 * Resolve the tab the current hash points at, if it belongs to this set.
 *
 * @param {Object} context Tabs context.
 * @return {string|null} Tab id.
 */
function tabFromHash( context ) {
	if ( ! context.deepLink || typeof window === 'undefined' ) {
		return null;
	}

	const hash = decodeURIComponent( window.location.hash.replace( /^#/, '' ) );
	if ( ! context.idPrefix || ! hash.startsWith( context.idPrefix ) ) {
		return null;
	}

	const tabId = hash.slice( context.idPrefix.length );
	return context.tabs.includes( tabId ) ? tabId : null;
}

/**
 * Open a tab (desktop selection and expanded accordion item).
 *
 * @param {Object}  context    Tabs context.
 * @param {string}  tabId      Tab to open.
 * @param {boolean} updateHash Whether to deep-link the selection.
 */
function openTab( context, tabId, updateHash ) {
	context.activeTab = tabId;
	context.expanded = true;
	if ( updateHash ) {
		writeHash( context, tabId );
	}
}

/**
 * Tab index reached by a tablist navigation key, or null for other keys.
 *
 * @param {string} key     KeyboardEvent key.
 * @param {number} current Current tab index.
 * @param {number} count   Number of tabs.
 * @return {number|null} Next index.
 */
function nextTabIndex( key, current, count ) {
	switch ( key ) {
		case 'ArrowRight':
			return ( current + 1 ) % count;
		case 'ArrowLeft':
			return ( current - 1 + count ) % count;
		case 'Home':
			return 0;
		case 'End':
			return count - 1;
		default:
			return null;
	}
}

export const { state, actions, callbacks } = store( 'extrachill/ui', {
	state: {
		get isTabActive() {
			const context = getContext();
			return context.activeTab === context.tabId;
		},
		get isPanelOpen() {
			const context = getContext();
			return context.activeTab === context.tabId && !! context.expanded;
		},
		get tabIndex() {
			return state.isTabActive ? '0' : '-1';
		},
		get accordionArrow() {
			return state.isPanelOpen ? ARROW_OPEN : ARROW_CLOSED;
		},
	},
	actions: {
		/** Desktop tab click: select the tab. */
		selectTab() {
			const context = getContext();
			openTab( context, context.tabId, true );
		},

		/** Mobile accordion trigger: open the item, or collapse it when open. */
		toggleAccordion() {
			const context = getContext();
			if ( context.activeTab === context.tabId && context.expanded ) {
				context.expanded = false;
				writeHash( context, null );
				return;
			}

			openTab( context, context.tabId, true );

			const { ref } = getElement();
			if ( ref && typeof window !== 'undefined' && typeof window.requestAnimationFrame === 'function' ) {
				window.requestAnimationFrame( () => {
					ref.scrollIntoView?.( { behavior: 'smooth', block: 'nearest' } );
				} );
			}
		},

		/**
		 * Tablist keyboard support: Left/Right wrap, Home/End jump, and focus
		 * follows selection (roving tabindex).
		 *
		 * @param {KeyboardEvent} event Keydown event.
		 */
		handleTabKeydown( event ) {
			const context = getContext();
			const count = context.tabs.length;
			const next = nextTabIndex( event.key, context.tabs.indexOf( context.tabId ), count );
			if ( null === next || ! count ) {
				return;
			}

			event.preventDefault();
			const tabId = context.tabs[ next ];
			openTab( context, tabId, true );

			if ( typeof document !== 'undefined' ) {
				document.getElementById( `${ panelId( context, tabId ) }-tab` )?.focus();
			}
		},
	},
	callbacks: {
		/** Open the tab named by the URL hash (on hydration and hashchange). */
		syncFromHash() {
			const context = getContext();
			const tabId = tabFromHash( context );
			if ( tabId ) {
				openTab( context, tabId, false );
			}
		},
	},
} );

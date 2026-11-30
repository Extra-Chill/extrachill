/**
 * `extrachill/ui` nav piece (`extrachill_ui_header_search()`).
 *
 * Header search overlay: the toggle opens the dialog and focuses the search
 * field; the close button, Escape and a click on the backdrop close it and
 * return focus to the toggle. The body carries `search-overlay-open` while
 * the overlay is open so the page behind it does not scroll.
 *
 * Global state: { searchOpen } (shared by the toggle and panel roots).
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import * as interactivity from '@wordpress/interactivity';

const { store, getElement } = interactivity;

// Actions that call preventDefault() need the event synchronously (WP 6.8+).
const withSyncEvent = interactivity.withSyncEvent || ( ( callback ) => callback );

let wasOpen = false;

export const { state, actions, callbacks } = store( 'extrachill/ui', {
	state: {
		searchOpen: false,
	},
	actions: {
		/**
		 * Toggle click: open the overlay.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		openSearch: withSyncEvent( ( event ) => {
			event.preventDefault();
			state.searchOpen = true;
		} ),

		/**
		 * Close button: close the overlay.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		closeSearch: withSyncEvent( ( event ) => {
			event.preventDefault();
			state.searchOpen = false;
		} ),

		/**
		 * Panel click: close when the backdrop itself was clicked.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		closeSearchOnBackdrop( event ) {
			const { ref } = getElement();
			if ( ref && event.target === ref ) {
				state.searchOpen = false;
			}
		},

		/**
		 * Document keydown: Escape closes an open overlay.
		 *
		 * @param {KeyboardEvent} event Keydown event.
		 */
		closeSearchOnEscape( event ) {
			if ( 'Escape' === event.key && state.searchOpen ) {
				state.searchOpen = false;
			}
		},
	},
	callbacks: {
		/**
		 * Panel watch: after each render, sync the body scroll lock and move
		 * focus into the field on open or back to the toggle on close.
		 */
		syncSearchPanel() {
			const open = !! state.searchOpen;
			const { ref } = getElement();
			if ( typeof document === 'undefined' || ! ref ) {
				return;
			}

			document.body?.classList.toggle( 'search-overlay-open', open );

			if ( open ) {
				ref.querySelector( 'input[type="search"]' )?.focus();
			} else if ( wasOpen ) {
				document.querySelector( `[aria-controls="${ ref.id }"]` )?.focus();
			}
			wasOpen = open;
		},
	},
} );

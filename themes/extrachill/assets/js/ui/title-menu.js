/**
 * `extrachill/ui` title-menu piece (`extrachill_ui_site_title()`).
 *
 * A plain click on the site title opens or closes the panel under the
 * masthead. Any other click (a pick, the page, another header control) and
 * Escape close it. Modified clicks keep the link's browser behavior.
 *
 * Global state: { titleMenuOpen } (shared by the title and panel roots).
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import * as interactivity from '@wordpress/interactivity';

const { store, getElement } = interactivity;

// Actions that call preventDefault() need the event synchronously (WP 6.8+).
const withSyncEvent = interactivity.withSyncEvent || ( ( callback ) => callback );

export const { state, actions } = store( 'extrachill/ui', {
	state: {
		titleMenuOpen: false,
	},
	actions: {
		/**
		 * Title click: toggle the menu instead of going home.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		toggleTitleMenu: withSyncEvent( ( event ) => {
			if ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
				return;
			}
			event.preventDefault();
			state.titleMenuOpen = ! state.titleMenuOpen;
		} ),

		/**
		 * Document click: close unless the click landed on the title.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		closeTitleMenuOnOutsideClick( event ) {
			const { ref } = getElement();
			if ( state.titleMenuOpen && ! ref?.contains( event.target ) ) {
				state.titleMenuOpen = false;
			}
		},

		/**
		 * Document keydown: Escape closes the menu and returns focus to the title.
		 *
		 * @param {KeyboardEvent} event Keydown event.
		 */
		closeTitleMenuOnEscape( event ) {
			if ( 'Escape' !== event.key || ! state.titleMenuOpen ) {
				return;
			}

			const { ref } = getElement();
			const panel = ref?.ownerDocument.getElementById( ref.getAttribute( 'aria-controls' ) );
			if ( panel?.contains( ref.ownerDocument.activeElement ) ) {
				ref.focus();
			}
			state.titleMenuOpen = false;
		},
	},
} );

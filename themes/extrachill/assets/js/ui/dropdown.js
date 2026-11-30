/**
 * `extrachill/ui` dropdown piece (`extrachill_ui_dropdown()`).
 *
 * Mini dropdown disclosure: the toggle opens and closes the menu, any click
 * outside the toggle (a menu pick, the page or another dropdown's toggle)
 * closes it, and Escape closes it and returns focus to the toggle when focus
 * was inside the dropdown.
 *
 * Dropdown context: { open }. The wrapper binds aria-expanded to it, which
 * is what the `.ec-mini-dropdown[aria-expanded="true"]` styles key off.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getContext, getElement } from '@wordpress/interactivity';

export const { actions } = store( 'extrachill/ui', {
	actions: {
		/** Toggle click: open the menu, or close it when open. */
		toggleDropdown() {
			const context = getContext();
			context.open = ! context.open;
		},

		/**
		 * Document click: close unless the click landed on this toggle.
		 *
		 * @param {MouseEvent} event Click event.
		 */
		closeDropdownOnOutsideClick( event ) {
			const context = getContext();
			if ( ! context.open ) {
				return;
			}

			const { ref } = getElement();
			if ( ref && event.target && ref.contains( event.target ) ) {
				return;
			}

			context.open = false;
		},

		/**
		 * Document keydown: Escape closes the menu and restores focus.
		 *
		 * @param {KeyboardEvent} event Keydown event.
		 */
		closeDropdownOnEscape( event ) {
			const context = getContext();
			if ( 'Escape' !== event.key || ! context.open ) {
				return;
			}

			context.open = false;

			const { ref } = getElement();
			const dropdown = ref?.parentElement;
			if ( ref && dropdown?.contains( ref.ownerDocument?.activeElement ) ) {
				ref.focus();
			}
		},
	},
} );

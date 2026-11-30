/**
 * Modal piece of the `extrachill/ui` Interactivity store.
 *
 * Rendered by extrachill_ui_modal(); triggers carry the attributes from
 * extrachill_ui_modal_trigger_attributes(). Dialogs are keyed by DOM id in
 * `state.modals`, so a trigger anywhere on the page can open a dialog
 * rendered anywhere else, and plugin stores can read the open state and the
 * trigger's payload (`state.modals[ id ].payload`) or open and close a dialog
 * with `actions.openModalById()` / `actions.closeModalById()`.
 *
 * Mechanics owned here: open, close (button, backdrop, Escape), Tab focus
 * trap, initial focus, focus return to the trigger and body scroll locking.
 *
 * Dialog context: { modalId, focusSelector?, autoOpen?, escapeUnless? }.
 * Trigger context: { modalId, modalPayload? }.
 */
/**
 * WordPress dependencies
 */
// eslint-disable-next-line import/no-unresolved -- Core serves @wordpress/interactivity as a script module; nothing is bundled.
import { store, getContext, getElement, withSyncEvent } from '@wordpress/interactivity';

const FOCUSABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, [tabindex]';

// Actions that call event.preventDefault() must run synchronously.
const syncEvent = typeof withSyncEvent === 'function' ? withSyncEvent : ( callback ) => callback;

/** Element to refocus when a dialog closes, keyed by dialog id. */
const returnFocus = new Map();
/** Last open state syncModalFocus acted on, keyed by dialog id. */
const focusSynced = new Map();

let lockedCount = 0;
let previousOverflow = '';

/**
 * Whether an element can take focus inside an open dialog.
 *
 * @param {Element} element  Candidate.
 * @param {boolean} rendered Also require a rendered box (skips display:none).
 * @return {boolean} Focusable.
 */
function isFocusable( element, rendered ) {
	if ( element.disabled || element.tabIndex < 0 || element.closest( '[hidden]' ) ) {
		return false;
	}
	return ! rendered || typeof element.getClientRects !== 'function' || element.getClientRects().length > 0;
}

/**
 * Focusable controls of a dialog, in DOM order.
 *
 * @param {Element} root Dialog root.
 * @return {Element[]} Controls.
 */
function focusableControls( root ) {
	return root ? Array.from( root.querySelectorAll( FOCUSABLE ) ).filter( ( element ) => isFocusable( element, true ) ) : [];
}

function lockScroll() {
	if ( typeof document === 'undefined' || ! document.body ) {
		return;
	}
	if ( 0 === lockedCount ) {
		previousOverflow = document.body.style.overflow;
	}
	lockedCount += 1;
	document.body.style.overflow = 'hidden';
}

function unlockScroll() {
	lockedCount = Math.max( 0, lockedCount - 1 );
	if ( 0 === lockedCount && typeof document !== 'undefined' && document.body ) {
		document.body.style.overflow = previousOverflow;
	}
}

/**
 * Trigger that opened a dialog, falling back to the first control for it.
 *
 * @param {string} modalId Dialog id.
 * @return {Element|null} Trigger.
 */
function triggerFor( modalId ) {
	const recorded = returnFocus.get( modalId );
	returnFocus.delete( modalId );
	if ( recorded ) {
		return recorded;
	}
	if ( typeof document === 'undefined' ) {
		return null;
	}
	return document.querySelector( `[aria-controls="${ modalId }"]` );
}

export const { state, actions, callbacks } = store( 'extrachill/ui', {
	state: {
		modals: {},
		get isModalOpen() {
			const { modalId } = getContext();
			return !! state.modals[ modalId ]?.open;
		},
	},
	actions: {
		/**
		 * Open a dialog by id (for plugin stores and programmatic use).
		 *
		 * @param {string}       modalId Dialog id.
		 * @param {Object}       payload Data for the dialog's owner.
		 * @param {Element|null} trigger Element to refocus on close.
		 */
		openModalById( modalId, payload = {}, trigger = null ) {
			if ( ! modalId ) {
				return;
			}
			if ( ! state.modals[ modalId ] ) {
				state.modals[ modalId ] = { open: false };
			}
			const modal = state.modals[ modalId ];
			modal.payload = { ...( payload || {} ) };
			if ( trigger ) {
				returnFocus.set( modalId, trigger );
			}
			if ( ! modal.open ) {
				modal.open = true;
				lockScroll();
			}
		},

		/**
		 * Close a dialog by id.
		 *
		 * @param {string} modalId Dialog id.
		 */
		closeModalById( modalId ) {
			const modal = state.modals[ modalId ];
			if ( ! modal || ! modal.open ) {
				return;
			}
			modal.open = false;
			unlockScroll();
		},

		/** Trigger click: open the dialog named in the trigger's context. */
		openModal: syncEvent( ( event ) => {
			const context = getContext();
			event?.preventDefault?.();
			const { ref } = getElement();
			actions.openModalById( context.modalId, context.modalPayload, ref );
		} ),

		/** Close button and backdrop click. */
		closeModal() {
			actions.closeModalById( getContext().modalId );
		},

		/**
		 * Document keydown while a dialog is open: Escape closes it, Tab and
		 * Shift+Tab wrap focus inside it.
		 *
		 * @param {KeyboardEvent} event Keydown event.
		 */
		handleModalKeydown: syncEvent( ( event ) => {
			const context = getContext();
			if ( ! state.modals[ context.modalId ]?.open ) {
				return;
			}

			if ( 'Escape' === event.key ) {
				const root = typeof document !== 'undefined' ? document.documentElement : null;
				if ( context.escapeUnless && root?.matches?.( context.escapeUnless ) ) {
					return;
				}
				event.preventDefault();
				actions.closeModalById( context.modalId );
				return;
			}

			if ( 'Tab' !== event.key ) {
				return;
			}

			const { ref } = getElement();
			const controls = focusableControls( ref );
			if ( ! controls.length ) {
				event.preventDefault();
				return;
			}

			const first = controls[ 0 ];
			const last = controls[ controls.length - 1 ];
			const active = ref.ownerDocument?.activeElement;
			const outside = ! active || ! ref.contains( active );

			if ( event.shiftKey && ( active === first || outside ) ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && ( active === last || outside ) ) {
				event.preventDefault();
				first.focus();
			}
		} ),
	},
	callbacks: {
		/** Register the dialog and honour `autoOpen` on hydration. */
		initModal() {
			const context = getContext();
			if ( ! state.modals[ context.modalId ] ) {
				state.modals[ context.modalId ] = { open: false };
			}
			if ( context.autoOpen ) {
				actions.openModalById( context.modalId );
			}
		},

		/** Move focus into the dialog on open and back to the trigger on close. */
		syncModalFocus() {
			const context = getContext();
			const open = !! state.modals[ context.modalId ]?.open;
			if ( open === ( focusSynced.get( context.modalId ) || false ) ) {
				return;
			}
			focusSynced.set( context.modalId, open );

			if ( ! open ) {
				triggerFor( context.modalId )?.focus?.();
				return;
			}

			const { ref } = getElement();
			if ( ! ref ) {
				return;
			}
			const preferred = context.focusSelector
				? Array.from( ref.querySelectorAll( context.focusSelector ) ).find( ( element ) => isFocusable( element, false ) )
				: null;
			( preferred || ref.querySelector( '[data-modal-close]' ) )?.focus?.();
		},
	},
} );

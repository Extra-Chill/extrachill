/**
 * Behavior tests for the modal piece of the `extrachill/ui` store
 * (assets/js/ui/modal.js).
 *
 * `@wordpress/interactivity` is a core script module, so a resolve hook swaps
 * in a minimal double. Elements are small fakes that track focus.
 */
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { register } from 'node:module';

const interactivityDouble = `
export function store( namespace, definition ) {
	globalThis.__ecStores = globalThis.__ecStores || {};
	globalThis.__ecStores[ namespace ] = definition;
	return definition;
}
export function getContext() { return globalThis.__ecContext; }
export function getElement() { return { ref: globalThis.__ecElement || null }; }
export function withSyncEvent( callback ) { callback.sync = true; return callback; }
`;
const loader = `
const target = ${ JSON.stringify( 'data:text/javascript,' + encodeURIComponent( interactivityDouble ) ) };
export async function resolve( specifier, context, next ) {
	if ( specifier === '@wordpress/interactivity' ) {
		return { url: target, shortCircuit: true };
	}
	return next( specifier, context );
}
`;
register( 'data:text/javascript,' + encodeURIComponent( loader ) );

const documentElementClasses = new Set();
globalThis.document = {
	activeElement: null,
	body: { style: { overflow: 'auto' } },
	documentElement: {
		matches: ( selector ) => documentElementClasses.has( selector.replace( /^\./, '' ) ),
	},
	triggers: {},
	querySelector( selector ) {
		const match = selector.match( /^\[aria-controls="(.+)"\]$/ );
		return match ? this.triggers[ match[ 1 ] ] || null : null;
	},
};

/**
 * Fake focusable element.
 *
 * @param {string} name  Debug name.
 * @param {Object} props Overrides (disabled, tabIndex, hidden, rendered, matches).
 */
function control( name, props = {} ) {
	return {
		name,
		disabled: false,
		tabIndex: 0,
		hidden: false,
		rendered: true,
		matches: [],
		...props,
		ownerDocument: document,
		focus() {
			document.activeElement = this;
		},
		closest( selector ) {
			return '[hidden]' === selector && this.hidden ? this : null;
		},
		getClientRects() {
			return { length: this.rendered ? 1 : 0 };
		},
	};
}

/**
 * Fake dialog root.
 *
 * @param {Object[]} controls Focusable descendants in DOM order.
 */
function dialog( controls ) {
	return {
		ownerDocument: document,
		querySelectorAll( selector ) {
			return controls.filter( ( element ) => ! selector.startsWith( 'input[type=' ) || element.matches.includes( selector ) || element.matches.includes( 'any' ) );
		},
		querySelector( selector ) {
			return '[data-modal-close]' === selector ? controls.find( ( element ) => element.isClose ) || null : null;
		},
		contains: ( element ) => controls.includes( element ),
	};
}

function within( context, element, callback ) {
	globalThis.__ecContext = context;
	globalThis.__ecElement = element;
	return callback();
}

function keydown( key, shiftKey = false ) {
	const event = {
		key,
		shiftKey,
		prevented: false,
		preventDefault() {
			this.prevented = true;
		},
	};
	return event;
}

const source = await readFile( new URL( '../assets/js/ui/modal.js', import.meta.url ), 'utf8' );
const { state, actions, callbacks } = await import( 'data:text/javascript,' + encodeURIComponent( source ) );
assert.ok( globalThis.__ecStores[ 'extrachill/ui' ], 'The piece must merge into the extrachill/ui store' );
assert.equal( actions.openModal.sync, true, 'openModal prevents link navigation, so it must be a sync event handler' );
assert.equal( actions.handleModalKeydown.sync, true, 'handleModalKeydown prevents Tab and Escape defaults, so it must be a sync event handler' );

// Dialog fixture: close button, email field, a hidden-section button, a disabled button and a copy button.
const close = control( 'close', { isClose: true } );
const email = control( 'email', { matches: [ 'input[type="email"]' ] } );
const hiddenButton = control( 'hidden', { hidden: true } );
const disabled = control( 'disabled', { disabled: true } );
const collapsed = control( 'collapsed', { rendered: false } );
const copy = control( 'copy' );
const root = dialog( [ close, email, hiddenButton, disabled, collapsed, copy ] );
const dialogContext = { modalId: 'extrch-subscribe-modal', focusSelector: 'input[type="email"]' };
const trigger = control( 'trigger' );
const triggerContext = { modalId: 'extrch-subscribe-modal', modalPayload: { url: 'https://extrachill.link/band', title: 'Band' } };

// Hydration registers the dialog closed and moves no focus.
within( dialogContext, root, () => callbacks.initModal() );
assert.deepEqual( state.modals[ 'extrch-subscribe-modal' ], { open: false } );
within( dialogContext, root, () => {
	assert.equal( state.isModalOpen, false );
	callbacks.syncModalFocus();
} );
assert.equal( document.activeElement, null, 'A closed dialog does not steal focus on hydration' );

// Trigger opens the dialog, records the payload, prevents navigation and locks scroll.
{
	const click = keydown( 'click' );
	within( triggerContext, trigger, () => actions.openModal( click ) );
	assert.equal( click.prevented, true, 'Link triggers keep their no-JS href but do not navigate' );
	assert.equal( state.modals[ 'extrch-subscribe-modal' ].open, true );
	assert.deepEqual( state.modals[ 'extrch-subscribe-modal' ].payload, triggerContext.modalPayload );
	assert.notEqual( state.modals[ 'extrch-subscribe-modal' ].payload, triggerContext.modalPayload, 'The payload is copied out of the trigger context' );
	assert.equal( document.body.style.overflow, 'hidden' );
	within( dialogContext, root, () => assert.equal( state.isModalOpen, true ) );

	within( dialogContext, root, () => callbacks.syncModalFocus() );
	assert.equal( document.activeElement, email, 'focusSelector picks the initial focus' );
	within( dialogContext, root, () => callbacks.syncModalFocus() );
	assert.equal( document.activeElement, email, 'Re-running the watch without a state change does nothing' );
}

// Focus trap: Tab wraps at both edges and skips hidden, disabled and unrendered controls.
{
	copy.focus();
	const tab = keydown( 'Tab' );
	within( dialogContext, root, () => actions.handleModalKeydown( tab ) );
	assert.equal( tab.prevented, true );
	assert.equal( document.activeElement, close, 'Tab on the last control wraps to the first' );

	const shiftTab = keydown( 'Tab', true );
	within( dialogContext, root, () => actions.handleModalKeydown( shiftTab ) );
	assert.equal( document.activeElement, copy, 'Shift+Tab on the first control wraps to the last' );

	email.focus();
	const middle = keydown( 'Tab' );
	within( dialogContext, root, () => actions.handleModalKeydown( middle ) );
	assert.equal( middle.prevented, false, 'Tab inside the dialog keeps native order' );

	document.activeElement = trigger;
	const outside = keydown( 'Tab' );
	within( dialogContext, root, () => actions.handleModalKeydown( outside ) );
	assert.equal( document.activeElement, close, 'Focus that escaped the dialog is pulled back in' );

	const other = keydown( 'Enter' );
	within( dialogContext, root, () => actions.handleModalKeydown( other ) );
	assert.equal( other.prevented, false, 'Other keys keep their default behavior' );
}

// Escape closes, returns focus to the trigger and restores scroll.
{
	const escape = keydown( 'Escape' );
	within( dialogContext, root, () => actions.handleModalKeydown( escape ) );
	assert.equal( escape.prevented, true );
	assert.equal( state.modals[ 'extrch-subscribe-modal' ].open, false );
	assert.equal( document.body.style.overflow, 'auto', 'The previous body overflow is restored' );
	within( dialogContext, root, () => callbacks.syncModalFocus() );
	assert.equal( document.activeElement, trigger, 'Focus returns to the trigger' );

	const closedKey = keydown( 'Escape' );
	within( dialogContext, root, () => actions.handleModalKeydown( closedKey ) );
	assert.equal( closedKey.prevented, false, 'A closed dialog ignores the document keyboard' );
}

// Close button and backdrop both run closeModal; closing twice is harmless.
{
	within( triggerContext, trigger, () => actions.openModal( keydown( 'click' ) ) );
	within( dialogContext, root, () => actions.closeModal() );
	assert.equal( state.modals[ 'extrch-subscribe-modal' ].open, false );
	within( dialogContext, root, () => actions.closeModal() );
	assert.equal( document.body.style.overflow, 'auto', 'A second close does not unbalance the scroll lock' );
	within( dialogContext, root, () => callbacks.syncModalFocus() );
}

// Without focusSelector the close button takes focus.
{
	const shareRoot = dialog( [ close, copy ] );
	const shareContext = { modalId: 'extrch-share-modal' };
	within( shareContext, shareRoot, () => callbacks.initModal() );
	actions.openModalById( 'extrch-share-modal', { title: 'Band' }, trigger );
	within( shareContext, shareRoot, () => callbacks.syncModalFocus() );
	assert.equal( document.activeElement, close );
	actions.closeModalById( 'extrch-share-modal' );
	within( shareContext, shareRoot, () => callbacks.syncModalFocus() );
	assert.equal( document.activeElement, trigger, 'Programmatic close also returns focus' );
}

// Auto-open on hydration, an Escape guard, and focus return to the dialog's trigger.
{
	const composerTrigger = control( 'composer-trigger' );
	document.triggers[ 'new-topic-modal' ] = composerTrigger;
	const title = control( 'title', { matches: [ 'any' ] } );
	const composer = dialog( [ close, title ] );
	const composerContext = {
		modalId: 'new-topic-modal',
		autoOpen: true,
		focusSelector: 'input[type="text"]:not(:disabled), textarea:not(:disabled)',
		escapeUnless: '.blocks-everywhere-editor-is-fullscreen',
	};
	within( composerContext, composer, () => callbacks.initModal() );
	assert.equal( state.modals[ 'new-topic-modal' ].open, true, 'autoOpen opens on hydration' );
	assert.equal( document.body.style.overflow, 'hidden' );
	within( composerContext, composer, () => callbacks.syncModalFocus() );
	assert.equal( document.activeElement, title );

	documentElementClasses.add( 'blocks-everywhere-editor-is-fullscreen' );
	const guarded = keydown( 'Escape' );
	within( composerContext, composer, () => actions.handleModalKeydown( guarded ) );
	assert.equal( guarded.prevented, false, 'Escape is left to the fullscreen editor' );
	assert.equal( state.modals[ 'new-topic-modal' ].open, true );

	documentElementClasses.clear();
	within( composerContext, composer, () => actions.handleModalKeydown( keydown( 'Escape' ) ) );
	assert.equal( state.modals[ 'new-topic-modal' ].open, false );
	within( composerContext, composer, () => callbacks.syncModalFocus() );
	assert.equal( document.activeElement, composerTrigger, 'An auto-opened dialog returns focus to its trigger' );
	assert.equal( document.body.style.overflow, 'auto' );
}

// Nested locks: scroll unlocks only when the last open dialog closes.
{
	actions.openModalById( 'a' );
	actions.openModalById( 'b' );
	actions.closeModalById( 'a' );
	assert.equal( document.body.style.overflow, 'hidden' );
	actions.closeModalById( 'b' );
	assert.equal( document.body.style.overflow, 'auto' );
	actions.openModalById( '' );
	assert.equal( state.modals[ '' ], undefined, 'A missing id opens nothing' );
}

console.log( 'extrachill/ui modal piece opens, traps focus, closes by Escape/backdrop/button and returns focus.' );

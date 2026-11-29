/**
 * Behavior tests for the `extrachill/ui` Interactivity store (assets/js/ui.js).
 *
 * `@wordpress/interactivity` is a core script module, so a resolve hook swaps
 * in a minimal double whose context mimics the runtime's inheritance: child
 * contexts read parent props and write inherited props back to the parent.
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

const replaced = [];
const focused = [];
const frames = [];
globalThis.window = {
	location: { pathname: '/shop/record/', search: '?ref=1', hash: '' },
	history: {
		replaceState( _state, _title, url ) {
			replaced.push( url );
			const hashIndex = url.indexOf( '#' );
			window.location.hash = hashIndex >= 0 ? url.slice( hashIndex ) : '';
		},
	},
	requestAnimationFrame( callback ) {
		frames.push( callback );
	},
};
globalThis.document = {
	getElementById( id ) {
		return { focus: () => focused.push( id ) };
	},
};

// Import the source as a data: module so Node needs no package type hint.
const source = await readFile( new URL( '../assets/js/ui.js', import.meta.url ), 'utf8' );
const { state, actions, callbacks } = await import( 'data:text/javascript,' + encodeURIComponent( source ) );
assert.ok( globalThis.__ecStores[ 'extrachill/ui' ], 'The store must be registered under extrachill/ui' );

function rootContext( overrides = {} ) {
	return {
		activeTab: 'description',
		expanded: true,
		tabs: [ 'description', 'additional_information', 'reviews' ],
		idPrefix: 'tab-',
		deepLink: true,
		...overrides,
	};
}

function childContext( parent, own ) {
	return new Proxy( own, {
		get: ( target, key ) => ( key in target ? target[ key ] : parent[ key ] ),
		set: ( target, key, value ) => {
			if ( key in target ) {
				target[ key ] = value;
			} else {
				parent[ key ] = value;
			}
			return true;
		},
	} );
}

function within( context, callback ) {
	globalThis.__ecContext = context;
	return callback();
}

// Derived state.
{
	const root = rootContext();
	within( childContext( root, { tabId: 'description' } ), () => {
		assert.equal( state.isTabActive, true );
		assert.equal( state.isPanelOpen, true );
		assert.equal( state.tabIndex, '0' );
		assert.equal( state.accordionArrow, '▲' );
	} );
	within( childContext( root, { tabId: 'reviews' } ), () => {
		assert.equal( state.isTabActive, false );
		assert.equal( state.isPanelOpen, false );
		assert.equal( state.tabIndex, '-1' );
		assert.equal( state.accordionArrow, '▼' );
	} );
}

// Select tab: activates, expands and deep-links via replaceState.
{
	const root = rootContext( { expanded: false } );
	within( childContext( root, { tabId: 'reviews' } ), () => actions.selectTab() );
	assert.equal( root.activeTab, 'reviews' );
	assert.equal( root.expanded, true );
	assert.equal( replaced.at( -1 ), '/shop/record/?ref=1#tab-reviews' );
}

// Deep linking can be disabled.
{
	const before = replaced.length;
	const root = rootContext( { deepLink: false } );
	within( childContext( root, { tabId: 'reviews' } ), () => actions.selectTab() );
	assert.equal( root.activeTab, 'reviews' );
	assert.equal( replaced.length, before, 'deepLink:false must not touch the URL' );
}

// Keyboard navigation: arrows wrap, Home/End jump, focus follows selection.
{
	const root = rootContext();
	const keydown = ( tabId, key ) => {
		let prevented = false;
		within( childContext( root, { tabId } ), () => actions.handleTabKeydown( {
			key,
			preventDefault: () => {
				prevented = true;
			},
		} ) );
		return prevented;
	};

	assert.equal( keydown( 'description', 'ArrowRight' ), true );
	assert.equal( root.activeTab, 'additional_information' );
	assert.equal( focused.at( -1 ), 'tab-additional_information-tab' );

	keydown( 'description', 'ArrowLeft' );
	assert.equal( root.activeTab, 'reviews', 'ArrowLeft wraps to the last tab' );

	keydown( 'reviews', 'ArrowRight' );
	assert.equal( root.activeTab, 'description', 'ArrowRight wraps to the first tab' );

	keydown( 'description', 'End' );
	assert.equal( root.activeTab, 'reviews' );
	keydown( 'reviews', 'Home' );
	assert.equal( root.activeTab, 'description' );
	assert.equal( focused.at( -1 ), 'tab-description-tab' );

	assert.equal( keydown( 'description', 'Enter' ), false, 'Other keys keep their default behavior' );
	assert.equal( root.activeTab, 'description' );
}

// Accordion toggle: opens another item, collapses the open one.
{
	const root = rootContext();
	const scrolled = [];
	globalThis.__ecElement = { scrollIntoView: ( options ) => scrolled.push( options ) };

	within( childContext( root, { tabId: 'reviews' } ), () => actions.toggleAccordion() );
	assert.equal( root.activeTab, 'reviews' );
	assert.equal( root.expanded, true );
	frames.splice( 0 ).forEach( ( frame ) => frame() );
	assert.deepEqual( scrolled, [ { behavior: 'smooth', block: 'nearest' } ], 'Opening scrolls the trigger into view' );

	within( childContext( root, { tabId: 'reviews' } ), () => actions.toggleAccordion() );
	assert.equal( root.activeTab, 'reviews', 'Collapsing keeps the desktop selection' );
	assert.equal( root.expanded, false );
	assert.equal( window.location.hash, '', 'Collapsing clears this set\'s hash' );
	within( childContext( root, { tabId: 'reviews' } ), () => {
		assert.equal( state.isTabActive, true );
		assert.equal( state.isPanelOpen, false );
	} );

	within( childContext( root, { tabId: 'reviews' } ), () => actions.toggleAccordion() );
	assert.equal( root.expanded, true, 'A collapsed item reopens' );
	globalThis.__ecElement = null;
}

// Hash sync: known tabs open, foreign or unknown hashes are ignored.
{
	const root = rootContext( { expanded: false } );
	window.location.hash = '#tab-additional_information';
	within( root, () => callbacks.syncFromHash() );
	assert.equal( root.activeTab, 'additional_information' );
	assert.equal( root.expanded, true );

	window.location.hash = '#tab-missing';
	within( root, () => callbacks.syncFromHash() );
	assert.equal( root.activeTab, 'additional_information' );

	window.location.hash = '#artist-section-shows';
	within( root, () => callbacks.syncFromHash() );
	assert.equal( root.activeTab, 'additional_information' );
}

console.log( 'extrachill/ui store selects tabs, navigates by keyboard, toggles the accordion and syncs the hash.' );

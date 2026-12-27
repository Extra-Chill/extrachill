/**
 * Behavior tests for the theme chrome pieces of the `extrachill/ui` store:
 * dropdown (assets/js/ui/dropdown.js), nav (header search) and back-to-top.
 */
import assert from 'node:assert/strict';
import { loadPiece, run, event } from './support/interactivity-double.mjs';

const { actions: dropdown } = await loadPiece( 'dropdown' );
const nav = await loadPiece( 'nav' );
const backToTop = await loadPiece( 'back-to-top' );
const header = await loadPiece( 'header' );
const titleMenu = await loadPiece( 'title-menu' );
assert.ok( globalThis.__ecStores[ 'extrachill/ui' ], 'Pieces register under extrachill/ui' );

/**
 * Minimal element double.
 *
 * @param {Object} props Extra properties.
 * @return {Object} Element.
 */
function element( props = {} ) {
	const el = {
		children: [],
		focused: 0,
		contains( node ) {
			return node === el || el.children.some( ( child ) => child === node || child.contains?.( node ) );
		},
		focus( options ) {
			el.focused++;
			el.focusOptions = options;
			globalThis.document.activeElement = el;
		},
		...props,
	};
	return el;
}

globalThis.document = { activeElement: null };

// Title menu: plain click toggles, modified clicks stay links, outside click and Escape close.
{
	const { state, actions } = titleMenu;
	const pick = element();
	const panel = element( { children: [ pick ] } );
	const ownerDocument = { activeElement: null, getElementById: ( id ) => ( id === 'title-menu' ? panel : null ) };
	const title = element( { ownerDocument, getAttribute: () => 'title-menu' } );
	const scope = { context: {}, element: title };

	assert.equal( actions.toggleTitleMenu.sync, true, 'preventDefault() needs the synchronous event' );
	const newTab = event( { target: title, ctrlKey: true } );
	await run( scope, actions.toggleTitleMenu, newTab );
	assert.equal( newTab.defaultPrevented, false, 'Open in a new tab still goes home' );
	assert.equal( state.titleMenuOpen, false );

	const click = event( { target: title } );
	await run( scope, actions.toggleTitleMenu, click );
	await run( scope, actions.closeTitleMenuOnOutsideClick, click );
	assert.equal( click.defaultPrevented, true );
	assert.equal( state.titleMenuOpen, true, 'The same click does not close the menu again' );

	await run( scope, actions.closeTitleMenuOnOutsideClick, event( { target: pick } ) );
	assert.equal( state.titleMenuOpen, false, 'A pick closes the menu' );

	state.titleMenuOpen = true;
	ownerDocument.activeElement = pick;
	await run( scope, actions.closeTitleMenuOnEscape, event( { key: 'a' } ) );
	assert.equal( state.titleMenuOpen, true );
	await run( scope, actions.closeTitleMenuOnEscape, event( { key: 'Escape' } ) );
	assert.equal( state.titleMenuOpen, false );
	assert.equal( title.focused, 1, 'Escape returns focus to the title' );
}

// Dropdown: toggle, outside click, Escape.
{
	const wrapper = element();
	const toggle = element( { parentElement: wrapper, ownerDocument: globalThis.document } );
	const item = element();
	wrapper.children.push( toggle, item );
	const other = element();
	const context = { open: false };
	const scope = { context, element: toggle };

	await run( scope, dropdown.toggleDropdown );
	assert.equal( context.open, true, 'The toggle opens the menu' );

	await run( scope, dropdown.closeDropdownOnOutsideClick, event( { target: toggle } ) );
	assert.equal( context.open, true, 'Clicks on the toggle itself are left to the toggle' );

	await run( scope, dropdown.closeDropdownOnOutsideClick, event( { target: item } ) );
	assert.equal( context.open, false, 'A menu pick closes the menu' );

	await run( scope, dropdown.toggleDropdown );
	await run( scope, dropdown.closeDropdownOnOutsideClick, event( { target: other } ) );
	assert.equal( context.open, false, 'Clicking elsewhere (or another toggle) closes the menu' );

	await run( scope, dropdown.toggleDropdown );
	await run( scope, dropdown.toggleDropdown );
	assert.equal( context.open, false, 'The toggle closes an open menu' );

	await run( scope, dropdown.toggleDropdown );
	await run( scope, dropdown.closeDropdownOnEscape, event( { key: 'Enter' } ) );
	assert.equal( context.open, true, 'Other keys keep the menu open' );

	document.activeElement = item;
	await run( scope, dropdown.closeDropdownOnEscape, event( { key: 'Escape' } ) );
	assert.equal( context.open, false, 'Escape closes the menu' );
	assert.equal( toggle.focused, 1, 'Escape returns focus to the toggle when focus was inside' );

	await run( scope, dropdown.toggleDropdown );
	document.activeElement = other;
	await run( scope, dropdown.closeDropdownOnEscape, event( { key: 'Escape' } ) );
	assert.equal( context.open, false );
	assert.equal( toggle.focused, 1, 'Escape does not steal focus from elsewhere on the page' );

	await run( scope, dropdown.closeDropdownOnEscape, event( { key: 'Escape' } ) );
	assert.equal( toggle.focused, 1, 'Escape on a closed menu is a no-op' );
}

// Nav: header search overlay.
{
	const bodyClasses = new Set();
	const input = element();
	const searchToggle = element();
	const panel = element( {
		id: 'header-search-panel',
		querySelector: ( selector ) => ( selector === 'input[type="search"]' ? input : null ),
	} );
	globalThis.document = {
		activeElement: null,
		body: { classList: { toggle: ( name, on ) => ( on ? bodyClasses.add( name ) : bodyClasses.delete( name ) ) } },
		querySelector: ( selector ) => ( selector === '[aria-controls="header-search-panel"]' ? searchToggle : null ),
	};
	const { state, actions, callbacks } = nav;
	const panelScope = { context: {}, element: panel };
	const sync = () => run( panelScope, callbacks.syncSearchPanel );

	await sync();
	assert.equal( input.focused + searchToggle.focused, 0, 'The initial closed render moves no focus' );
	assert.equal( bodyClasses.has( 'search-overlay-open' ), false );

	const open = event();
	await run( { context: {}, element: searchToggle }, actions.openSearch, open );
	assert.equal( open.defaultPrevented, true );
	assert.equal( state.searchOpen, true, 'The toggle opens the overlay' );
	await sync();
	assert.equal( input.focused, 1, 'Opening focuses the search field' );
	assert.equal( bodyClasses.has( 'search-overlay-open' ), true, 'Opening locks page scroll' );

	await run( panelScope, actions.closeSearchOnBackdrop, event( { target: input } ) );
	assert.equal( state.searchOpen, true, 'Clicks inside the dialog keep it open' );
	await run( panelScope, actions.closeSearchOnBackdrop, event( { target: panel } ) );
	assert.equal( state.searchOpen, false, 'A backdrop click closes the overlay' );
	await sync();
	assert.equal( searchToggle.focused, 1, 'Closing returns focus to the toggle' );
	assert.equal( bodyClasses.has( 'search-overlay-open' ), false, 'Closing unlocks page scroll' );

	await run( panelScope, actions.closeSearchOnEscape, event( { key: 'Escape' } ) );
	await sync();
	assert.equal( searchToggle.focused, 1, 'Escape on a closed overlay does nothing' );

	state.searchOpen = true;
	await sync();
	await run( panelScope, actions.closeSearchOnEscape, event( { key: 'a' } ) );
	assert.equal( state.searchOpen, true, 'Other keys keep the overlay open' );
	await run( panelScope, actions.closeSearchOnEscape, event( { key: 'Escape' } ) );
	assert.equal( state.searchOpen, false, 'Escape closes the overlay' );
	await sync();
	assert.equal( searchToggle.focused, 2 );

	state.searchOpen = true;
	const close = event();
	await run( panelScope, actions.closeSearch, close );
	assert.equal( close.defaultPrevented, true );
	assert.equal( state.searchOpen, false, 'The close button closes the overlay' );
}

// Back to top.
{
	const { state, actions, callbacks } = backToTop;
	const scrolled = [];
	let reduceMotion = false;
	const listeners = {};
	const masthead = {
		focus( options ) {
			this.focusOptions = options;
		},
		addEventListener( type, listener, options ) {
			listeners[ type ] = { listener, options };
		},
		removeAttribute( name ) {
			if ( 'tabindex' === name ) {
				delete this.tabIndex;
			}
		},
	};
	globalThis.window = {
		scrollY: 0,
		innerHeight: 800,
		scrollTo: ( options ) => scrolled.push( options ),
		matchMedia: ( query ) => ( { matches: '(prefers-reduced-motion: reduce)' === query && reduceMotion } ),
	};
	globalThis.document = { getElementById: ( id ) => ( 'masthead' === id ? masthead : null ) };

	const context = { backToTopVisible: false };
	const scope = { context };
	const at = async ( scrollY, innerHeight = 800 ) => {
		window.scrollY = scrollY;
		window.innerHeight = innerHeight;
		await run( scope, callbacks.updateBackToTop );
		return context.backToTopVisible;
	};

	assert.equal( await at( 0 ), false, 'Hidden at the top' );
	assert.equal( await at( 800 ), false, 'Hidden within the first viewport' );
	assert.equal( await at( 801 ), true, 'Shown past the first viewport' );
	assert.equal( await at( 500, 300 ), false, 'Short viewports wait for 600px' );
	assert.equal( await at( 601, 300 ), true );

	await run( scope, () => {
		assert.equal( state.isBackToTopHidden, false );
		assert.equal( state.backToTopTabIndex, '0' );
	} );
	await at( 0 );
	await run( scope, () => {
		assert.equal( state.isBackToTopHidden, true, 'Hidden button is aria-hidden' );
		assert.equal( state.backToTopTabIndex, '-1', 'Hidden button leaves the tab order' );
	} );

	await run( scope, actions.scrollToTop );
	assert.deepEqual( scrolled.at( -1 ), { top: 0, behavior: 'smooth' } );
	assert.equal( masthead.tabIndex, -1, 'The masthead becomes focusable' );
	assert.deepEqual( masthead.focusOptions, { preventScroll: true }, 'Focus moves without a second scroll' );
	assert.deepEqual( listeners.blur.options, { once: true } );
	listeners.blur.listener();
	assert.equal( 'tabIndex' in masthead, false, 'Blur removes the temporary tabindex' );

	reduceMotion = true;
	await run( scope, actions.scrollToTop );
	assert.deepEqual( scrolled.at( -1 ), { top: 0, behavior: 'auto' }, 'Reduced motion jumps instantly' );

	globalThis.document = { getElementById: () => null };
	await run( scope, actions.scrollToTop );
	assert.equal( scrolled.length, 3, 'Scrolling works without a masthead' );
}

// Header: hide on scroll down, show on scroll up.
{
	const classList = () => {
		const names = new Set();
		return {
			contains: ( name ) => names.has( name ),
			add: ( name ) => names.add( name ),
			remove: ( name ) => names.delete( name ),
			toggle: ( name, on ) => ( on ? names.add( name ) : names.delete( name ) ),
		};
	};
	let expanded = null;
	const wrapper = { offsetHeight: 71, classList: classList(), querySelector: () => expanded };
	const body = { classList: classList() };
	globalThis.document = { body, documentElement: { scrollHeight: 5000 } };
	globalThis.window = { scrollY: 0, innerHeight: 800 };
	const hiddenAt = async ( scrollY ) => {
		window.scrollY = scrollY;
		await run( { context: {}, element: { parentElement: wrapper } }, header.callbacks.updateHeader );
		return wrapper.classList.contains( 'is-scrolled-away' );
	};

	assert.equal( await hiddenAt( 0 ), false, 'Shown at the top' );
	assert.equal( await hiddenAt( 60 ), false, 'Shown within its own height' );
	assert.equal( await hiddenAt( 400 ), true, 'Scrolling down hides it' );
	assert.equal( await hiddenAt( 396 ), true, 'Jitter does not reveal it' );
	assert.equal( await hiddenAt( 391 ), false, 'Slow upward scrolling adds up and reveals it' );
	assert.equal( await hiddenAt( 395 ), false );
	assert.equal( await hiddenAt( 400 ), true, 'Slow downward scrolling adds up and hides it' );

	assert.equal( await hiddenAt( 4200 ), true );
	assert.equal( await hiddenAt( 4260 ), true );
	assert.equal( await hiddenAt( 4200 ), true, 'Bottom overscroll bounce does not reveal it' );
	assert.equal( await hiddenAt( -40 ), false, 'Top overscroll keeps it shown' );

	expanded = {};
	assert.equal( await hiddenAt( 600 ), false, 'An open menu keeps it shown' );
	expanded = null;
	body.classList.add( 'search-overlay-open' );
	assert.equal( await hiddenAt( 900 ), false, 'The search overlay keeps it shown' );
	body.classList.remove( 'search-overlay-open' );
	assert.equal( await hiddenAt( 1000 ), true );
}

console.log( 'extrachill/ui chrome pieces: dropdown disclosure, header search overlay and back-to-top behave as before.' );

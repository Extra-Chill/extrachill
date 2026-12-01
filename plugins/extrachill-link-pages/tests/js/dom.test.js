/**
 * External dependencies
 */
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const assert = require( 'node:assert/strict' );

function classes( initial = [] ) {
	const values = new Set( initial );
	return {
		add: ( value ) => values.add( value ),
		remove: ( value ) => values.delete( value ),
		contains: ( value ) => values.has( value ),
	};
}

const interactivityDouble = `
export function store( namespace, definition = {} ) {
	const stores = ( globalThis.__ecStores = globalThis.__ecStores || {} );
	const target = ( stores[ namespace ] = stores[ namespace ] || { state: {}, actions: {}, callbacks: {} } );
	Object.defineProperties( target.state, Object.getOwnPropertyDescriptors( definition.state || {} ) );
	Object.assign( target.actions, definition.actions || {} );
	Object.assign( target.callbacks, definition.callbacks || {} );
	return target;
}
export function getElement() { return { ref: globalThis.__ecElement || null }; }
export function getServerState() { return globalThis.__ecServerState || {}; }
export function withSyncEvent( callback ) { callback.sync = true; return callback; }
`;

// Core's router, as the store uses it: actions.navigate( href, options ).
const routerDouble = `
export const actions = {
	navigate: ( ...args ) => globalThis.__ecRouter.navigate( ...args ),
};
`;

/**
 * Load the Link Page store as an ES module against a JSDOM document, with a
 * double of `@wordpress/interactivity` and of the theme's `extrachill/ui`
 * modal state (the theme tests own the modal mechanics).
 *
 * @param {string} body         Body markup.
 * @param {Object} options      Document options.
 * @param {string} options.head Extra head markup.
 * @param {string} options.url  Document URL.
 * @return {Promise<Object>} Store, ui double, window and recorded calls.
 */
async function loadStore( body, { head = '', url = 'https://example.com/page' } = {} ) {
	const { JSDOM, VirtualConsole } = require( 'jsdom' );
	const { register } = require( 'node:module' );
	if ( ! globalThis.__ecLoaderRegistered ) {
		const target =
			'data:text/javascript,' + encodeURIComponent( interactivityDouble );
		const router =
			'data:text/javascript,' + encodeURIComponent( routerDouble );
		const loader = `export async function resolve( specifier, context, next ) {
			if ( specifier === '@wordpress/interactivity' ) {
				return { url: ${ JSON.stringify( target ) }, shortCircuit: true };
			}
			if ( specifier === '@wordpress/interactivity-router' ) {
				return { url: ${ JSON.stringify( router ) }, shortCircuit: true };
			}
			return next( specifier, context );
		}`;
		register( 'data:text/javascript,' + encodeURIComponent( loader ) );
		globalThis.__ecLoaderRegistered = true;
	}

	const calls = { closed: [], beacons: [], fetches: [], navigations: [] };
	const virtualConsole = new VirtualConsole();
	// JSDOM reports full page loads (location.assign) as not implemented.
	virtualConsole.on( 'jsdomError', ( error ) => calls.navigations.push( error.message ) );
	const { window } = new JSDOM( `<!DOCTYPE html><title>Doc Title</title>${ head }<body>${ body }</body>`, {
		url,
		runScripts: 'outside-only',
		virtualConsole,
	} );
	globalThis.__ecServerState = {};
	globalThis.window = window;
	globalThis.document = window.document;
	Object.defineProperty( globalThis, 'navigator', {
		configurable: true,
		value: {
			sendBeacon: ( url, blob ) => calls.beacons.push( { url, blob } ),
		},
	} );
	globalThis.__ecStores = {
		'extrachill/ui': {
			state: { modals: {} },
			actions: {
				closeModalById: ( id ) => {
					calls.closed.push( id );
					globalThis.__ecStores[ 'extrachill/ui' ].state.modals[ id ].open = false;
				},
			},
			callbacks: {},
		},
	};
	const source = fs.readFileSync( 'assets/js/link-page-store.js', 'utf8' );
	// A unique comment makes each import a fresh module instance.
	const module = await import(
		'data:text/javascript,' +
			encodeURIComponent( `${ source }\n// ${ Math.random() }` )
	);
	return { module, ui: globalThis.__ecStores[ 'extrachill/ui' ], window, calls };
}

const tick = () => new Promise( ( resolve ) => setImmediate( resolve ) );

async function testSharing() {
	const { module, ui, window, calls } = await loadStore(
		'<div class="extrch-link-page-profile-img"><img src="https://cdn.example/band.jpg"></div>'
	);
	const { state, actions, callbacks } = module;
	window.document.body.dataset.extrchTrackingClickUrl =
		'https://example.com/track';
	window.document.body.dataset.extrchLinkPageId = '40';

	assert.equal( actions.submitSubscribe.sync, true );

	// Without a payload the page URL and document title are shared.
	assert.equal( state.shareUrl, 'https://example.com/page' );
	assert.equal( state.shareTitle, 'Doc Title' );

	ui.state.modals[ module.SHARE_MODAL ] = {
		open: true,
		payload: { url: 'https://extrachill.link/band', title: 'The Band & Co' },
	};
	assert.equal( state.shareTitle, 'The Band & Co' );
	assert.equal( state.shareDisplayUrl, 'extrachill.link/band' );
	assert.equal(
		state.facebookUrl,
		'https://www.facebook.com/sharer/sharer.php?u=https%3A%2F%2Fextrachill.link%2Fband'
	);
	assert.match( state.twitterUrl, /text=The%20Band%20%26%20Co$/ );
	assert.match( state.linkedinUrl, /url=https%3A%2F%2Fextrachill\.link%2Fband&title=/ );
	assert.equal(
		state.emailUrl,
		'mailto:?subject=The%20Band%20%26%20Co&body=https%3A%2F%2Fextrachill.link%2Fband'
	);
	assert.equal( state.shareImage, 'https://cdn.example/band.jpg' );
	assert.equal( state.shareImageHidden, false );

	// The fallback links show until native share is available.
	assert.equal( state.nativeShareHidden, true );
	assert.equal( state.fallbackShareHidden, false );

	// Copy link: clipboard, feedback, tracking; feedback clears on close.
	let copied;
	navigator.clipboard = {
		writeText: async ( url ) => {
			copied = url;
		},
	};
	state.copyLabel = 'Copy Link';
	assert.equal( state.copyText, 'Copy Link' );
	await actions.copyLink();
	assert.equal( copied, 'https://extrachill.link/band' );
	assert.equal( state.copyText, 'Copied!' );
	assert.equal( calls.beacons.length, 1 );
	const tracked = JSON.parse( await calls.beacons[ 0 ].blob.text() );
	assert.deepEqual(
		{ ...tracked },
		{
			click_type: 'share',
			link_page_id: '40',
			share_destination: 'copy_link',
			source_url: 'https://example.com/page',
			destination_url: 'https://extrachill.link/band',
		}
	);
	navigator.clipboard.writeText = async () => {
		throw new Error( 'denied' );
	};
	await actions.copyLink();
	assert.equal( state.copyText, 'Error' );
	callbacks.resetShare();
	assert.equal( state.copyText, 'Error', 'Open dialogs keep their feedback' );
	ui.state.modals[ module.SHARE_MODAL ].open = false;
	callbacks.resetShare();
	assert.equal( state.copyText, 'Copy Link', 'Closing resets the copy label' );

	// Fallback share links record their destination.
	globalThis.__ecElement = { dataset: { shareOption: 'facebook' } };
	actions.trackShareOption();
	globalThis.__ecElement = null;
	assert.equal(
		JSON.parse( await calls.beacons.at( -1 ).blob.text() ).share_destination,
		'facebook'
	);

	// Native share closes the dialog through the theme store on success only.
	ui.state.modals[ module.SHARE_MODAL ].open = true;
	let shared;
	navigator.share = async ( data ) => {
		shared = data;
	};
	assert.equal( state.nativeShareHidden, false );
	assert.equal( state.fallbackShareHidden, true );
	await actions.nativeShare();
	assert.deepEqual( shared, {
		title: 'The Band & Co',
		url: 'https://extrachill.link/band',
	} );
	assert.deepEqual( calls.closed, [ module.SHARE_MODAL ] );
	ui.state.modals[ module.SHARE_MODAL ].open = true;
	navigator.share = async () => {
		throw new Error( 'AbortError' );
	};
	await actions.nativeShare();
	assert.deepEqual( calls.closed, [ module.SHARE_MODAL ], 'A dismissed share sheet leaves the dialog open' );

	// Default profile images are not shown.
	const { module: fresh } = await loadStore(
		'<div class="extrch-link-page-profile-img"><img src="https://cdn.example/default.png"></div>'
	);
	assert.equal( fresh.state.shareImageHidden, true );
}

const subscribeForm = ( endpoint, inDialog ) => {
	const form = `<form class="extrch-subscribe-form" data-subscribe-api-url="${ endpoint }">
		<input type="email">
		<button type="submit">Subscribe</button>
		<div class="extrch-form-message" data-subscribe-message role="status"></div>
	</form>`;
	return inDialog
		? `<div id="extrch-subscribe-modal" role="dialog">${ form }</div>`
		: form;
};

function submitEvent( form ) {
	return {
		target: form,
		prevented: false,
		preventDefault() {
			this.prevented = true;
		},
	};
}

async function testSubscribe() {
	// Success inside a dialog: posts, reports, resets and closes after 2s.
	{
		const { module, ui, window, calls } = await loadStore(
			subscribeForm( 'https://api.example/form-endpoint', true )
		);
		const form = window.document.querySelector( 'form' );
		form.querySelector( 'input' ).value = 'fan@example.com';
		window.document.body.dataset.extrchSubscribeApiUrl =
			'https://api.example/body-endpoint';
		ui.state.modals[ 'extrch-subscribe-modal' ] = { open: true };
		globalThis.fetch = async ( url, options ) => {
			calls.fetches.push( { url, options } );
			return {
				ok: true,
				json: async () => ( { message: 'Thank you for subscribing!' } ),
			};
		};
		const timers = [];
		const realTimeout = globalThis.setTimeout;
		globalThis.setTimeout = ( callback, delay ) => {
			timers.push( { callback, delay } );
			return timers.length;
		};
		globalThis.__ecElement = form;
		const event = submitEvent( form );
		await module.actions.submitSubscribe( event );
		globalThis.__ecElement = null;
		globalThis.setTimeout = realTimeout;

		assert.equal( event.prevented, true );
		assert.equal( calls.fetches[ 0 ].url, 'https://api.example/form-endpoint', 'The per-form endpoint wins over the body fallback' );
		assert.equal( calls.fetches[ 0 ].options.method, 'POST' );
		assert.equal( calls.fetches[ 0 ].options.body, JSON.stringify( { email: 'fan@example.com' } ) );
		assert.equal( form.querySelector( '[role="status"]' ).textContent, 'Thank you for subscribing!' );
		assert.equal( form.querySelector( 'input' ).value, '' );
		assert.equal( form.hasAttribute( 'aria-busy' ), false );
		assert.equal( form.querySelector( 'button' ).disabled, false );
		assert.equal( timers.length, 1 );
		assert.equal( timers.at( -1 ).delay, 2000 );
		timers.at( -1 ).callback();
		assert.deepEqual( calls.closed, [ 'extrch-subscribe-modal' ] );

		// Closing the dialog resets the modal form and its message.
		ui.state.modals[ 'extrch-subscribe-modal' ].open = true;
		globalThis.__ecElement = form;
		module.callbacks.resetSubscribeOnClose();
		form.querySelector( 'input' ).value = 'typed@example.com';
		ui.state.modals[ 'extrch-subscribe-modal' ].open = false;
		module.callbacks.resetSubscribeOnClose();
		globalThis.__ecElement = null;
		assert.equal( form.querySelector( 'input' ).value, '', 'Closing resets the form' );
		assert.equal( form.querySelector( '[role="status"]' ).textContent, '' );
	}

	// Error response: reports the endpoint message.
	{
		const { module, window } = await loadStore(
			subscribeForm( 'https://api.example/subscribe', false )
		);
		const form = window.document.querySelector( 'form' );
		form.querySelector( 'input' ).value = 'fan@example.com';
		globalThis.fetch = async () => ( {
			ok: false,
			json: async () => ( { message: 'You are already subscribed.' } ),
		} );
		await module.subscribe( form );
		assert.equal( form.querySelector( '[role="status"]' ).textContent, 'You are already subscribed.' );
		assert.equal( form.querySelector( '[role="status"]' ).style.color, 'red' );
	}

	// No endpoint anywhere: fails accessibly and never posts.
	{
		const { module, window } = await loadStore( subscribeForm( '', false ) );
		const form = window.document.querySelector( 'form' );
		form.querySelector( 'input' ).value = 'fan@example.com';
		let posted = false;
		globalThis.fetch = async () => {
			posted = true;
		};
		await module.subscribe( form );
		assert.equal( posted, false );
		assert.equal( form.querySelector( '[role="status"]' ).textContent, 'Subscribing is temporarily unavailable.' );
		assert.equal( form.querySelector( 'button' ).disabled, false );
	}

	// Body fallback endpoint (custom domains) and an empty email.
	{
		const { module, window } = await loadStore( subscribeForm( '', false ) );
		const form = window.document.querySelector( 'form' );
		form.querySelector( 'input' ).value = 'fan@example.com';
		window.document.body.dataset.extrchSubscribeApiUrl = 'https://custom.example/body-endpoint';
		let url;
		globalThis.fetch = async ( target ) => {
			url = target;
			return { ok: true, json: async () => ( {} ) };
		};
		await module.subscribe( form );
		assert.equal( url, 'https://custom.example/body-endpoint' );
		assert.equal( form.querySelector( '[role="status"]' ).textContent, 'Success!' );
		await module.subscribe( form );
		assert.equal( form.querySelector( '[role="status"]' ).textContent, 'Please enter your email address.' );
	}
	await tick();
}

function testYoutubeToggle() {
	let handler;
	let prevented = 0;
	let inserted;
	const parent = {
		nextElementSibling: null,
		parentNode: {
			insertBefore( node ) {
				inserted = node;
				parent.nextElementSibling = node;
				node.parentNode = this;
			},
			removeChild( node ) {
				if ( inserted === node ) {
					inserted = null;
					parent.nextElementSibling = null;
				}
			},
		},
	};
	const link = {
		href: 'https://youtu.be/abcdefghijk',
		closest: ( selector ) => ( selector.includes( 'links' ) ? {} : parent ),
	};
	const body = {
		addEventListener( type, callback ) {
			if ( 'click' === type ) {
				handler = callback;
			}
		},
	};
	const document = {
		body,
		readyState: 'complete',
		addEventListener() {},
		querySelectorAll: () => [],
		createElement: () => {
			const classList = classes();
			const node = {
				classList,
				innerHTML: '',
				offsetHeight: 1,
				parentNode: null,
			};
			Object.defineProperty( node, 'className', {
				set: ( value ) =>
					value
						.split( /\s+/ )
						.filter( Boolean )
						.forEach( ( name ) => classList.add( name ) ),
			} );
			return node;
		},
	};
	const event = {
		target: {
			closest: ( selector ) =>
				selector.startsWith( 'a.' ) ? link : null,
		},
		preventDefault: () => {
			++prevented;
		},
	};
	vm.runInNewContext(
		fs.readFileSync( 'assets/js/link-page-youtube-embed.js', 'utf8' ),
		{
			document,
			window: {},
			setTimeout: ( callback ) => callback(),
			console,
		}
	);
	handler( event );
	assert.equal( prevented, 1 );
	assert.match( inserted.innerHTML, /youtube\.com\/embed\/abcdefghijk/ );
	assert.equal( inserted.classList.contains( 'video-visible' ), true );
	handler( event );
	assert.equal(
		inserted,
		null,
		'Second click must close and remove the active embed.'
	);
}

/**
 * Drive a generator action the way the Interactivity runtime does: each
 * yielded promise resolves into the next step.
 *
 * @param {Generator} generator Action generator.
 * @return {Promise<*>} Settles when the action finishes.
 */
async function run( generator ) {
	let step = generator.next();
	while ( ! step.done ) {
		try {
			step = generator.next( await step.value );
		} catch ( error ) {
			step = generator.throw( error );
		}
	}
	return step.value;
}

function click( init = {} ) {
	return {
		button: 0,
		defaultPrevented: false,
		...init,
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
}

async function testTabNavigation() {
	const base = 'https://example.com/band/';
	const links = `${ base }links/`;
	const writing = `${ base }writing/`;
	// Server markup of templates/link-page.php for one tab document.
	const tabs = ( isWriting ) => `
		<nav class="extrch-link-page-tabs" data-wp-watch="callbacks.syncTabPage" data-wp-on-window--popstate="actions.rememberTabFocus">
			<a href="${ links }" ${ isWriting ? '' : 'aria-current="page"' } data-wp-on--click="actions.navigateTab">Links</a>
			<a href="${ writing }" ${ isWriting ? 'aria-current="page"' : '' } data-wp-on--click="actions.navigateTab">Writing</a>
		</nav>
		<div class="extrch-link-page-tab-content" data-wp-key="tab-${ isWriting ? 'b' : 'a' }">${
			isWriting
				? '<div class="extrch-link-button-wrapper"><a href="https://example.com/story"><span class="extrch-link-page-link-text">Read story</span></a><button type="button" class="extrch-share-trigger extrch-share-item-trigger">Share</button></div>'
				: 'Original links'
		}</div>`;
	// `tabView` names the tab a document's URL routes to (null at the page URL).
	const serverState = ( isWriting, url = isWriting ? writing : base ) => ( {
		pageShareUrl: isWriting ? writing.slice( 0, -1 ) : base.slice( 0, -1 ),
		canonicalUrl: isWriting ? writing : base,
		tabView: { [ links ]: { id: 'a', slug: 'links' }, [ writing ]: { id: 'b', slug: 'writing' } }[ url ] || null,
	} );
	const { module, ui, window, calls } = await loadStore(
		`<div class="extrch-link-page-content-wrapper">
			<button type="button" class="extrch-share-trigger extrch-share-page-trigger">Share page</button>
			<div class="extrch-link-page-tabs-region" data-wp-interactive="extrachill-link-pages" data-wp-router-region="extrch-link-page-tabs">${ tabs( false ) }</div>
		</div>`,
		{ head: `<link rel="canonical" href="${ base }">`, url: base }
	);
	const { state, actions, callbacks } = module;
	const doc = window.document;
	const region = doc.querySelector( '[data-wp-router-region]' );
	const nav = () => region.querySelector( 'nav' );
	const current = () => region.querySelector( '[aria-current="page"]' );
	const canonical = () => doc.querySelector( 'link[rel="canonical"]' ).getAttribute( 'href' );

	// The router swaps the region from the fetched document, sets the title,
	// pushes history and publishes that document's server state; the nav's
	// watch then runs (the test calls it like the runtime does).
	const swap = ( url ) => {
		const isWriting = url === writing;
		region.innerHTML = tabs( isWriting );
		doc.title = isWriting ? 'Writing | Band' : 'Band';
		globalThis.__ecServerState = serverState( isWriting, url );
	};
	const watch = () => {
		globalThis.__ecElement = nav();
		callbacks.syncTabPage();
		globalThis.__ecElement = null;
	};
	const navigations = [];
	let release;
	globalThis.__ecRouter = {
		navigate: ( url, options ) => {
			navigations.push( { url, options } );
			return new Promise( ( resolve ) => {
				release = () => {
					swap( url );
					window.history.pushState( null, '', url );
					resolve();
				};
			} );
		},
	};

	doc.body.dataset.extrchLinkPageId = '40';
	doc.body.dataset.extrchTrackingClickUrl = '/click';
	const tabViews = () => Promise.all(
		calls.beacons.filter( ( beacon ) => beacon.url === '/click' ).map( async ( beacon ) => JSON.parse( await beacon.blob.text() ) )
	);

	// Hydration: the page share trigger shares the tab URL from state.
	globalThis.__ecServerState = serverState( false );
	watch();
	assert.deepEqual( await tabViews(), [], 'The page URL is not a tab view' );
	ui.state.modals[ module.SHARE_MODAL ] = { open: false, payload: { title: 'Band' } };
	assert.equal( state.shareUrl, 'https://example.com/band' );
	assert.equal( doc.activeElement, doc.body, 'Hydration does not move focus' );

	// Modified, non-primary and cross-origin clicks stay browser navigations.
	const writingLink = region.querySelector( `a[href="${ writing }"]` );
	for ( const init of [ { metaKey: true }, { ctrlKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 } ] ) {
		const event = click( init );
		globalThis.__ecElement = writingLink;
		await run( actions.navigateTab( event ) );
		assert.equal( event.defaultPrevented, false );
	}
	assert.equal( navigations.length, 0 );

	// A tab click navigates through the router; content is busy until done.
	writingLink.focus();
	let event = click();
	globalThis.__ecElement = writingLink;
	let pending = run( actions.navigateTab( event ) );
	globalThis.__ecElement = null;
	assert.equal( event.defaultPrevented, true );
	assert.equal( state.tabBusy, 'true' );
	await tick();
	assert.deepEqual( navigations, [ { url: writing, options: { loadingAnimation: false } } ] );
	release();
	await pending;
	assert.equal( state.tabBusy, null );
	watch();
	assert.equal( current().textContent, 'Writing' );
	assert.equal( window.location.href, writing );
	assert.equal( doc.title, 'Writing | Band' );
	assert.equal( canonical(), writing, 'The canonical link follows the tab' );
	assert.equal( state.canonicalUrl, writing );
	assert.equal( doc.activeElement, current(), 'Focus returns to the active tab after the swap' );

	// The router switch records exactly one tab view, keyed by the tab ID.
	watch();
	assert.deepEqual( await tabViews(), [
		{ click_type: 'link_page_tab_view', link_page_id: '40', tab_id: 'b', source_url: writing },
	], 'One tab view per router switch' );

	// The page share URL is state, so the header trigger shares the new tab.
	assert.equal( state.shareUrl, 'https://example.com/band/writing' );
	// Item triggers in the swapped content carry their own payload.
	ui.state.modals[ module.SHARE_MODAL ] = { open: true, payload: { url: 'https://example.com/story', title: 'Read story' } };
	assert.equal( state.shareUrl, 'https://example.com/story' );
	ui.state.modals[ module.SHARE_MODAL ] = { open: false, payload: { title: 'Band' } };

	// Delegated click tracking sees links in the swapped content.
	let tracked;
	window.fetch = async ( url, options ) => {
		tracked = JSON.parse( options.body );
	};
	window.eval( fs.readFileSync( 'assets/js/link-page-public-tracking.js', 'utf8' ) );
	const story = region.querySelector( '.extrch-link-page-tab-content a' );
	story.addEventListener( 'click', ( clickEvent ) => clickEvent.preventDefault() );
	story.click();
	assert.equal( tracked.click_type, 'link_page_link' );
	assert.equal( tracked.element_text, 'Read story' );
	assert.equal( tracked.source_url, writing );

	// A tab link is navigation, never a `link_page_link` click.
	tracked = undefined;
	const tabLink = nav().querySelector( `a[href="${ links }"]` );
	tabLink.addEventListener( 'click', ( clickEvent ) => clickEvent.preventDefault() );
	tabLink.click();
	assert.equal( tracked, undefined, 'Tab clicks do not send link_page_link' );

	// A feed thumbnail that fails to load is removed, including in swapped content.
	region.querySelector( '.extrch-link-page-tab-content' ).insertAdjacentHTML(
		'beforeend',
		'<a class="extrch-link-page-feed-card" href="https://example.com/post"><img class="extrch-link-page-feed-image" alt=""><img class="other" alt=""><span>Post</span></a>'
	);
	const feedCard = region.querySelector( '.extrch-link-page-feed-card' );
	feedCard.querySelector( '.other' ).dispatchEvent( new window.Event( 'error' ) );
	feedCard.querySelector( '.extrch-link-page-feed-image' ).dispatchEvent( new window.Event( 'error' ) );
	assert.equal( feedCard.querySelector( '.extrch-link-page-feed-image' ), null );
	assert.notEqual( feedCard.querySelector( '.other' ), null, 'Only feed thumbnails are removed' );

	// History: focus inside the tabs is restored after the router re-renders.
	current().focus();
	globalThis.__ecElement = nav();
	actions.rememberTabFocus();
	globalThis.__ecElement = null;
	swap( links );
	watch();
	assert.equal( current().textContent, 'Links' );
	assert.equal( canonical(), base );
	assert.equal( state.shareUrl, 'https://example.com/band' );
	assert.equal( doc.activeElement, current() );
	// Going back to another tab is a new view of that tab.
	assert.deepEqual( ( await tabViews() ).map( ( view ) => view.tab_id ), [ 'b', 'a' ] );

	// Races: only the latest click clears the busy state.
	const releases = [];
	globalThis.__ecRouter.navigate = ( url ) =>
		new Promise( ( resolve ) => releases.push( () => {
			swap( url );
			resolve();
		} ) );
	globalThis.__ecElement = region.querySelector( `a[href="${ writing }"]` );
	const first = run( actions.navigateTab( click() ) );
	globalThis.__ecElement = region.querySelector( `a[href="${ links }"]` );
	const second = run( actions.navigateTab( click() ) );
	globalThis.__ecElement = null;
	await tick();
	releases[ 0 ]();
	await first;
	assert.equal( state.tabBusy, 'true', 'A superseded navigation leaves the newer one busy' );
	releases[ 1 ]();
	await second;
	assert.equal( state.tabBusy, null );

	// If the router cannot load, the tab falls back to a full page load.
	globalThis.__ecRouter.navigate = async () => {
		throw new Error( 'router unavailable' );
	};
	globalThis.__ecElement = region.querySelector( `a[href="${ links }"]` );
	event = click();
	pending = run( actions.navigateTab( event ) );
	globalThis.__ecElement = null;
	await pending;
	assert.equal( event.defaultPrevented, true );
	assert.equal( state.tabBusy, null );
	assert.ok( calls.navigations.some( ( message ) => /navigation/i.test( message ) ), 'Falls back to location.assign' );
	window.close();
}

async function testTabViewOnTabUrlLoad() {
	const writing = 'https://example.com/band/writing/';
	const { module, window, calls } = await loadStore(
		'<nav class="extrch-link-page-tabs"><a href="https://example.com/band/links/">Links</a><a href="' + writing + '" aria-current="page">Writing</a></nav>',
		{ url: writing }
	);
	window.document.body.dataset.extrchLinkPageId = '40';
	window.document.body.dataset.extrchTrackingClickUrl = '/click';
	globalThis.__ecServerState = { tabView: { id: 'b', slug: 'writing' } };
	globalThis.__ecElement = window.document.querySelector( 'nav' );
	// Hydration runs the watch; a re-run for the same document is not a new view.
	module.callbacks.syncTabPage();
	module.callbacks.syncTabPage();
	globalThis.__ecElement = null;
	const views = await Promise.all( calls.beacons.map( async ( beacon ) => JSON.parse( await beacon.blob.text() ) ) );
	assert.deepEqual( views, [
		{ click_type: 'link_page_tab_view', link_page_id: '40', tab_id: 'b', source_url: writing },
	], 'A full load of a tab URL records one tab view' );
	window.close();
}

( async () => {
	await testSharing();
	await testSubscribe();
	await testTabNavigation();
	await testTabViewOnTabUrlLoad();
	testYoutubeToggle();
	// eslint-disable-next-line no-console
	console.log( 'Standalone public DOM behavior passes.' );
} )().catch( ( error ) => {
	// eslint-disable-next-line no-console
	console.error( error );
	process.exitCode = 1;
} );

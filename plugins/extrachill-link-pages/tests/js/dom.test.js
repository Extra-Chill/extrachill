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
export function withSyncEvent( callback ) { callback.sync = true; return callback; }
`;

/**
 * Load the Link Page store as an ES module against a JSDOM document, with a
 * double of `@wordpress/interactivity` and of the theme's `extrachill/ui`
 * modal state (the theme tests own the modal mechanics).
 *
 * @param {string} body Body markup.
 * @return {Promise<Object>} Store, ui double, window and recorded calls.
 */
async function loadStore( body ) {
	const { JSDOM } = require( 'jsdom' );
	const { register } = require( 'node:module' );
	if ( ! globalThis.__ecLoaderRegistered ) {
		const target =
			'data:text/javascript,' + encodeURIComponent( interactivityDouble );
		const loader = `export async function resolve( specifier, context, next ) {
			if ( specifier === '@wordpress/interactivity' ) {
				return { url: ${ JSON.stringify( target ) }, shortCircuit: true };
			}
			return next( specifier, context );
		}`;
		register( 'data:text/javascript,' + encodeURIComponent( loader ) );
		globalThis.__ecLoaderRegistered = true;
	}

	const { window } = new JSDOM( `<!DOCTYPE html><title>Doc Title</title><body>${ body }</body>`, {
		url: 'https://example.com/page',
	} );
	const calls = { closed: [], beacons: [], fetches: [] };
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

( async () => {
	await testSharing();
	await testSubscribe();
	testYoutubeToggle();
	// eslint-disable-next-line no-console
	console.log( 'Standalone public DOM behavior passes.' );
} )().catch( ( error ) => {
	// eslint-disable-next-line no-console
	console.error( error );
	process.exitCode = 1;
} );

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

function loadModal( template, script, triggers, setup = () => {} ) {
	const { JSDOM } = require( 'jsdom' );
	const html = fs
		.readFileSync( template, 'utf8' )
		.replace( /<\?php[\s\S]*?\?>/g, '' );
	const { window } = new JSDOM( triggers + html, {
		url: 'https://example.com/page',
		runScripts: 'outside-only',
	} );
	setup( window );
	window.eval( fs.readFileSync( script, 'utf8' ) );
	window.document.dispatchEvent( new window.Event( 'DOMContentLoaded' ) );
	return window;
}

async function testSharing() {
	let shared;
	let copied;
	const window = loadModal(
		'templates/share-modal.php',
		'assets/js/extrch-share-modal.js',
		'<button class="extrch-share-trigger" data-share-title="Page">Share</button>' +
			'<button class="extrch-share-trigger extrch-bell-page-trigger">Bell</button>',
		( win ) => {
			win.navigator.clipboard = {
				writeText: async ( url ) => {
					copied = url;
				},
			};
		}
	);
	const doc = window.document;
	const modal = doc.querySelector( '.ec-modal[role="dialog"]' );
	const close = modal.querySelector( '.ec-modal__header [data-modal-close]' );
	const trigger = doc.querySelector( '.extrch-share-trigger' );
	const copy = modal.querySelector( '[data-share-copy]' );
	assert.equal( modal.hidden, true );
	doc.querySelector( '.extrch-bell-page-trigger' ).click();
	assert.equal( modal.hidden, true );
	trigger.click();
	assert.equal( modal.hidden, false );
	assert.equal( doc.activeElement, close );
	assert.equal(
		doc.getElementById( modal.getAttribute( 'aria-labelledby' ) )
			.textContent,
		'Page'
	);
	assert.equal(
		modal.querySelector( '[data-share-fallback]' ).hidden,
		false
	);
	assert.match(
		modal.querySelector( '[data-share-option="facebook"]' ).href,
		/example.com%2Fpage/
	);
	close.dispatchEvent(
		new window.KeyboardEvent( 'keydown', {
			key: 'Tab',
			shiftKey: true,
			bubbles: true,
		} )
	);
	assert.equal( doc.activeElement, copy );
	copy.click();
	await Promise.resolve();
	assert.equal( copied, 'https://example.com/page' );
	doc.dispatchEvent(
		new window.KeyboardEvent( 'keydown', { key: 'Escape' } )
	);
	assert.equal( modal.hidden, true );
	assert.equal( doc.activeElement, trigger );
	window.close();

	const nativeWindow = loadModal(
		'templates/share-modal.php',
		'assets/js/extrch-share-modal.js',
		'<button class="extrch-share-trigger" data-share-title="Page">Share</button>',
		( win ) => {
			win.navigator.share = async ( data ) => {
				shared = data.url;
			};
		}
	);
	const nativeDoc = nativeWindow.document;
	nativeDoc.querySelector( '.extrch-share-trigger' ).click();
	assert.equal(
		nativeDoc.querySelector( '[data-share-fallback]' ).hidden,
		true
	);
	nativeDoc.querySelector( '[data-share-native] button' ).click();
	await new Promise( ( resolve ) => setImmediate( resolve ) );
	assert.equal( shared, 'https://example.com/page' );
	assert.equal( nativeDoc.querySelector( '.ec-modal' ).hidden, true );
	nativeWindow.close();
}

function testSubscribeModal() {
	const window = loadModal(
		'templates/components/subscribe-modal.php',
		'assets/js/link-page-subscribe.js',
		'<button class="extrch-subscribe-icon-trigger">Subscribe</button>'
	);
	const doc = window.document;
	const modal = doc.querySelector( '.ec-modal[role="dialog"]' );
	const panel = modal.querySelector( '.ec-modal__content' );
	const input = modal.querySelector( '.ec-modal__body input[type="email"]' );
	const trigger = doc.querySelector( '.extrch-subscribe-icon-trigger' );
	assert.equal( panel.getAttribute( 'data-bg-type' ), 'color' );
	assert.equal( modal.hidden, true );
	doc.body.style.overflow = 'auto';
	trigger.click();
	assert.equal( modal.hidden, false );
	assert.equal( doc.activeElement, input );
	input.value = 'fan@example.com';
	modal.querySelector( '.ec-modal__backdrop' ).click();
	assert.equal( input.value, '' );
	assert.equal( modal.hidden, true );
	assert.equal( doc.activeElement, trigger );
	assert.equal( doc.body.style.overflow, 'auto' );
	trigger.click();
	modal.querySelector( '.ec-modal__header [data-modal-close]' ).click();
	assert.equal( modal.hidden, true );
	window.close();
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
	testSubscribeModal();
	testYoutubeToggle();
	// eslint-disable-next-line no-console
	console.log( 'Standalone public DOM behavior passes.' );
} )().catch( ( error ) => {
	// eslint-disable-next-line no-console
	console.error( error );
	process.exitCode = 1;
} );

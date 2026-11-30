/**
 * Share flow through the `extrachill/ui` share and dropdown pieces:
 * native share success, cancellation, menu fallback, copy actions and the
 * share funnel analytics.
 */
const assert = require( 'node:assert/strict' );
const path = require( 'node:path' );
const { pathToFileURL } = require( 'node:url' );

const page = 'https://events.extrachill.com/events/meetup/';
const title = 'Meet & Greet';
const nativeUrl = page + '?utm_source=native&utm_medium=share&utm_campaign=share';
const copyUrl = page + '?utm_source=copy_link&utm_medium=share&utm_campaign=share';

const labels = { copyLink: 'Copy Link', copyMarkdown: 'Copy Markdown', copied: 'Copied!', loading: 'Loading...' };

async function main() {
	const { loadPiece, run, event } = await import( pathToFileURL( path.join( __dirname, 'support/interactivity-double.mjs' ) ).href );
	const { actions: share } = await loadPiece( 'share' );
	const { actions: dropdown } = await loadPiece( 'dropdown' );

	function fixture( shareApi, extra = {} ) {
		const beacons = [];
		const copied = [];
		const fetched = [];
		const timers = [];
		globalThis.setTimeout = ( callback ) => timers.push( callback );
		globalThis.window = {
			location: { href: page },
			navigator: {
				...shareApi,
				clipboard: { writeText: async ( text ) => copied.push( text ) },
				sendBeacon( endpoint, data ) {
					assert.equal( endpoint, '/wp-json/extrachill/v1/analytics/click' );
					beacons.push( data );
					return true;
				},
			},
			fetch: async ( url, options ) => {
				fetched.push( { url, options } );
				return { ok: true, json: async () => ( { markdown: '# Meet & Greet' } ) };
			},
			...extra,
		};

		const context = {
			open: false,
			shareTitle: title,
			shareUrl: nativeUrl,
			copyUrl,
			postId: '42',
			blogId: '7',
			sharePending: false,
			copyLinkText: labels.copyLink,
			copyMarkdownText: labels.copyMarkdown,
			labels,
		};
		const toggle = { contains: ( node ) => node === toggle };
		const option = ( destination ) => ( { dataset: { shareDestination: destination } } );

		return {
			context,
			timers,
			copied,
			fetched,
			/** Click the toggle: its own action, then the document listener. */
			clickToggle() {
				const click = event( { target: toggle } );
				const pending = run( { context, element: toggle }, share.toggleShare, click );
				run( { context, element: toggle }, dropdown.closeDropdownOnOutsideClick, click );
				return { click, pending };
			},
			/** Pick a menu option: its action, then the document listener closes the menu. */
			pick( destination, action = share.trackShareDestination ) {
				const link = option( destination );
				const click = event( { target: link } );
				const pending = run( { context, element: link }, action, click );
				run( { context, element: toggle }, dropdown.closeDropdownOnOutsideClick, click );
				return { click, pending };
			},
			payloads: () => Promise.all( beacons.map( async ( blob ) => JSON.parse( await blob.text() ) ) ),
		};
	}

	const destinations = async ( flow ) => ( await flow.payloads() ).map( ( payload ) => payload.share_destination );

	// Native share success: the sheet starts inside the click and the menu stays closed.
	{
		let resolveShare;
		const flow = fixture( {
			share( data ) {
				assert.equal( data.title, title );
				assert.equal( data.url, nativeUrl );
				return new Promise( ( resolve ) => {
					resolveShare = resolve;
				} );
			},
		} );
		const first = flow.clickToggle();
		assert.equal( typeof resolveShare, 'function', 'native sheet starts within the click' );
		assert.equal( first.click.defaultPrevented, true, 'a started native share consumes the click' );
		assert.equal( flow.context.open, false, 'native share does not open the menu' );
		assert.equal( flow.context.sharePending, true );

		const second = flow.clickToggle();
		assert.equal( second.click.defaultPrevented, true, 'clicks while the sheet is open are swallowed' );
		await second.pending;

		resolveShare();
		await first.pending;
		assert.equal( flow.context.sharePending, false );
		assert.equal( flow.context.open, false );
		const payloads = await flow.payloads();
		assert.deepEqual( payloads.map( ( payload ) => payload.share_destination ), [ 'toggle', 'native' ] );
		assert.equal( payloads[ 1 ].destination_url, nativeUrl );
		assert.equal( payloads[ 0 ].click_type, 'share' );
		assert.equal( payloads[ 0 ].source_url, page );
	}

	// Cancelled native sheet: tracked separately, menu stays closed.
	{
		const flow = fixture( { share: () => Promise.reject( { name: 'AbortError' } ) } );
		await flow.clickToggle().pending;
		assert.equal( flow.context.open, false );
		assert.equal( flow.context.sharePending, false );
		assert.deepEqual( await destinations( flow ), [ 'toggle', 'native_cancelled' ] );
	}

	// Fallback menu: no API, rejected share, synchronous failure, canShare refusal.
	const fallbackApis = [
		{},
		{ share: () => Promise.reject( new Error( 'Not allowed' ) ) },
		{
			share() {
				throw new Error( 'Unavailable' );
			},
		},
		{ canShare: () => false, share: () => Promise.resolve() },
	];
	for ( const api of fallbackApis ) {
		const flow = fixture( api );
		await flow.clickToggle().pending;
		assert.equal( flow.context.open, true, 'the menu opens when native share is unavailable' );

		const closing = flow.clickToggle();
		await closing.pending;
		assert.equal( flow.context.open, false, 'the toggle closes an open menu' );
		assert.equal( closing.click.defaultPrevented, false );

		await flow.clickToggle().pending;
		assert.equal( flow.context.open, true );
		await flow.pick( 'twitter' ).pending;
		assert.equal( flow.context.open, false, 'a menu pick closes the menu' );
		assert.deepEqual( await destinations( flow ), [ 'toggle', 'toggle', 'twitter' ], 'closing clicks are not counted' );
	}

	// Copy Link: copies the attributed URL and confirms in the label.
	{
		const flow = fixture( {} );
		const { click, pending } = flow.pick( 'copy_link', share.copyShareLink );
		assert.equal( click.defaultPrevented, true );
		await new Promise( ( resolve ) => setImmediate( resolve ) );
		assert.deepEqual( flow.copied, [ copyUrl ] );
		assert.equal( flow.context.copyLinkText, 'Copied!' );
		flow.timers.splice( 0 ).forEach( ( callback ) => callback() );
		await pending;
		assert.equal( flow.context.copyLinkText, 'Copy Link' );
		const payloads = await flow.payloads();
		assert.deepEqual( payloads.map( ( payload ) => payload.share_destination ), [ 'copy_link' ] );
		assert.equal( payloads[ 0 ].destination_url, copyUrl );
	}

	// Copy Link without clipboard access: silent, label unchanged.
	{
		const flow = fixture( {} );
		delete window.navigator.clipboard;
		await flow.pick( 'copy_link', share.copyShareLink ).pending;
		assert.equal( flow.context.copyLinkText, 'Copy Link' );
	}

	// Copy Markdown: fetches the export for this post and blog, then copies it.
	{
		const flow = fixture( {} );
		const { click, pending } = flow.pick( 'copy_markdown', share.copyShareMarkdown );
		assert.equal( click.defaultPrevented, true );
		assert.equal( flow.context.copyMarkdownText, 'Loading...' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );
		assert.equal( flow.fetched[ 0 ].url, '/wp-json/extrachill/v1/tools/markdown-export?post_id=42&blog_id=7' );
		assert.equal( flow.fetched[ 0 ].options.credentials, 'same-origin' );
		assert.deepEqual( flow.copied, [ '# Meet & Greet' ] );
		assert.equal( flow.context.copyMarkdownText, 'Copied!' );
		flow.timers.splice( 0 ).forEach( ( callback ) => callback() );
		await pending;
		assert.equal( flow.context.copyMarkdownText, 'Copy Markdown' );
		assert.deepEqual( await destinations( flow ), [ 'copy_markdown' ] );
	}

	// Copy Markdown failure: the label resets without a "Copied!" flash.
	{
		const flow = fixture( {}, { fetch: async () => ( { ok: false } ) } );
		await flow.pick( 'copy_markdown', share.copyShareMarkdown ).pending;
		assert.deepEqual( flow.copied, [] );
		assert.equal( flow.context.copyMarkdownText, 'Copy Markdown' );
	}

	process.stdout.write( 'Share flow covers native success, cancellation, fallback menu, copy actions and analytics.\n' );
}

main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );

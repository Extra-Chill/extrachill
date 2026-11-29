const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const assert = require( 'node:assert/strict' );

const source = fs.readFileSync( __dirname + '/../../assets/js/link-page-edit-button.js', 'utf8' );
const origin = 'https://links.example';

async function run( { referrer = '', status = 401, cookie = '', attempted = false, knownEditor = false, canEdit = true, cookieAfterProbe } = {} ) {
	const requests = [];
	const navigations = [];
	const buttons = [];
	const document = {
		readyState: 'complete',
		referrer,
		cookie,
		body: {
			dataset: {
				extrchPermissionsApiUrl: origin + '/permissions',
				extrchSessionUrl: origin + '/session',
				extrchSessionHandoffUrl: origin + '/handoff',
				extrchNetworkUrl: 'https://example.com/',
				extrchEditorCookie: 'editor_hint',
				extrchSignedOutCookie: '__Host-signed_out',
			},
			appendChild: ( button ) => buttons.push( button ),
		},
		createElement: () => ( { setAttribute() {} } ),
	};
	const window = {
		location: { origin, pathname: '/band', assign: ( url ) => navigations.push( url ) },
		sessionStorage: { getItem: () => attempted ? '1' : null, setItem() {}, removeItem() {} },
		localStorage: { getItem: () => knownEditor ? '1' : null, setItem() {}, removeItem() {} },
	};
	const fetch = async ( url, options ) => {
		requests.push( { url, options } );
		if ( cookieAfterProbe ) {
			document.cookie = cookieAfterProbe;
		}
		return url.endsWith( '/session' )
			? { status, ok: status === 200, json: async () => ( { token: 'bearer-token', expires_at: 0 } ) }
			: { ok: true, json: async () => ( { can_edit: canEdit, manage_url: origin + '/edit?link_page=42' } ) };
	};
	vm.runInNewContext( source, { window, document, fetch, URL } );
	await new Promise( setImmediate );
	return { requests, navigations, buttons };
}

async function verify() {
	for ( const referrer of [ '', 'https://other.example/', 'https://example.com.evil.net/' ] ) {
		const result = await run( { referrer } );
		assert.equal( result.navigations.length, 0 );
		// Anonymous visitors without an editor signal make no session request.
		assert.equal( result.requests.length, 0 );
		assert.equal( result.buttons.length, 0 );
	}
	const referrer = 'https://artist.example.com/manage/';
	const result = await run( { referrer } );
	assert.equal( new URL( result.navigations[ 0 ] ).searchParams.get( 'return' ), origin + '/band' );
	assert.equal( ( await run( { referrer, attempted: true } ) ).navigations.length, 0 );
	assert.equal( ( await run( { cookie: 'editor_hint=1' } ) ).navigations.length, 1 );
	for ( const marker of [ '1', '1780000000' ] ) {
		const signedOut = await run( { referrer, knownEditor: true, cookie: 'editor_hint=1; __Host-signed_out=' + marker } );
		assert.equal( signedOut.requests.length, 0 );
		assert.equal( signedOut.navigations.length, 0 );
	}
	const logoutDuringProbe = await run( { referrer, cookieAfterProbe: '__Host-signed_out=1780000000' } );
	assert.equal( logoutDuringProbe.requests.length, 1 );
	assert.equal( logoutDuringProbe.navigations.length, 0 );
	const notHint = await run( { cookie: 'not_editor_hint=1' } );
	assert.equal( notHint.navigations.length, 0 );
	assert.equal( notHint.requests.length, 0 );
	const signedIn = await run( { status: 200, cookie: 'editor_hint=1' } );
	assert.equal( signedIn.requests[ 0 ].options.credentials, 'same-origin' );
	assert.equal( signedIn.requests[ 0 ].options.headers[ 'X-EC-Link-Session' ], '1' );
	assert.equal( signedIn.requests[ 1 ].url, origin + '/permissions' );
	assert.equal( signedIn.requests[ 1 ].options.credentials, 'omit' );
	assert.equal( signedIn.requests[ 1 ].options.headers.Authorization, 'Bearer bearer-token' );
	assert.equal( signedIn.buttons[ 0 ].href, origin + '/edit?link_page=42' );
	assert.equal( signedIn.navigations.length, 0 );
	assert.equal( ( await run( { status: 200, cookie: 'editor_hint=1', canEdit: false } ) ).buttons.length, 0 );
}

verify().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );

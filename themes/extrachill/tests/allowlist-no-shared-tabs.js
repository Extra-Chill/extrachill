/**
 * Guard: legacy vanilla UI primitives stay deleted.
 *
 * - The shared tabs primitive is gone; every tab consumer renders through
 *   extrachill_ui_tabs().
 * - The vanilla modal scripts and their handles are gone; every modal opens and
 *   closes through the `extrachill/ui` modal piece (extrachill_ui_modal()).
 */
const assert = require( 'node:assert/strict' );
const { execFileSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const monorepo = path.join( __dirname, '../../..' );
const self = path.relative( monorepo, __filename );

// Only this guard may name the legacy primitive.
const allowList = new Set( [ self ] );
// Matches shared-tabs, shared-tab-*, sharedTab*, shared_tabs; not "shared-table".
const legacy = /shared[-_]?tab(?!le)/i;
const sourceFile = /\.(php|js|mjs|cjs|jsx|ts|tsx|css|scss)$/;

const files = execFileSync( 'git', [ 'ls-files', '-z', '--cached', '--others', '--exclude-standard' ], { cwd: monorepo, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 } )
	.split( '\0' )
	.filter( ( file ) => sourceFile.test( file ) && ! allowList.has( file ) && ! /(^|\/)(node_modules|vendor)\//.test( file ) );

assert.ok( files.length > 0, 'The monorepo source listing must not be empty' );

const offenders = files.filter( ( file ) => {
	const absolute = path.join( monorepo, file );
	return fs.existsSync( absolute ) && legacy.test( fs.readFileSync( absolute, 'utf8' ) );
} );
assert.deepEqual( offenders, [], `Legacy shared tabs references remain:\n${ offenders.join( '\n' ) }` );

for ( const deleted of [ 'themes/extrachill/assets/js/shared-tabs.js', 'themes/extrachill/assets/css/shared-tabs.css', 'packages/components/src/initResponsiveTabsDom.ts' ] ) {
	assert.equal( fs.existsSync( path.join( monorepo, deleted ) ), false, `${ deleted } must stay deleted` );
}

const read = ( file ) => fs.readFileSync( path.join( monorepo, file ), 'utf8' );
for ( const consumer of [
	'plugins/extrachill-shop/woocommerce/single-product/tabs/tabs.php',
	'plugins/extrachill-artist-platform/inc/artist-profiles/frontend/section-registry.php',
] ) {
	assert.ok( read( consumer ).includes( 'extrachill_ui_tabs(' ), `${ consumer } must render tabs through extrachill_ui_tabs()` );
}
assert.ok( ! /initResponsiveTabsDom/.test( read( 'packages/components/src/index.tsx' ) ), 'initResponsiveTabsDom must not be exported' );

const deletedModalScripts = [
	'plugins/extrachill-link-pages/assets/js/extrch-share-modal.js',
	'plugins/extrachill-link-pages/assets/js/link-page-subscribe.js',
	'plugins/extrachill-artist-platform/inc/link-pages/live/assets/js/extrch-share-modal.js',
	'plugins/extrachill-artist-platform/inc/link-pages/live/assets/js/link-page-subscribe.js',
	'plugins/extrachill-community/inc/home/assets/js/new-topic-modal.js',
];
for ( const deleted of deletedModalScripts ) {
	assert.equal( fs.existsSync( path.join( monorepo, deleted ) ), false, `${ deleted } must stay deleted` );
}

// Script handles and file names of the vanilla modal scripts, as PHP registers them.
const legacyModalHandle = /wp_(?:enqueue|register)_script\(\s*'(?:extrachill-subscribe|extrachill-new-topic-modal|extrch-subscribe|extrch-share-modal)'|(?:extrch-share-modal|link-page-subscribe|new-topic-modal)\.js/;
const modalOffenders = files.filter( ( file ) => {
	const absolute = path.join( monorepo, file );
	// Test suites may name the deleted files to assert they stay gone.
	return file.endsWith( '.php' ) && ! /\/tests\//.test( file ) && fs.existsSync( absolute ) && legacyModalHandle.test( read( file ) );
} );
assert.deepEqual( modalOffenders, [], `Vanilla modal script handles remain:\n${ modalOffenders.join( '\n' ) }` );

// Link pages wrap the renderer in ec_link_page_modal(), which guards the theme call.
assert.ok( read( 'plugins/extrachill-link-pages/inc/public-runtime.php' ).includes( 'return extrachill_ui_modal( $args );' ), 'ec_link_page_modal() must delegate to extrachill_ui_modal()' );
for ( const [ consumer, renderer ] of [
	[ 'plugins/extrachill-link-pages/templates/share-modal.php', 'ec_link_page_modal(' ],
	[ 'plugins/extrachill-link-pages/templates/components/subscribe-modal.php', 'ec_link_page_modal(' ],
	[ 'plugins/extrachill-community/inc/home/new-topic-modal.php', 'extrachill_ui_modal(' ],
] ) {
	assert.ok( read( consumer ).includes( renderer ), `${ consumer } must render its dialog through ${ renderer })` );
}

console.log( 'No shared tabs or vanilla modal scripts remain; tabs and modals render through extrachill/ui.' );

/**
 * Guard: the vanilla theme chrome scripts (mini dropdown, header search,
 * share, back-to-top) stay deleted, nothing registers or enqueues their
 * handles, and their markup renders through the `extrachill/ui` pieces.
 */
const assert = require( 'node:assert/strict' );
const { execFileSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const monorepo = path.join( __dirname, '../../..' );
const self = path.relative( monorepo, __filename );
const read = ( file ) => fs.readFileSync( path.join( monorepo, file ), 'utf8' );

const deleted = [
	'themes/extrachill/assets/js/mini-dropdown.js',
	'themes/extrachill/assets/js/nav-menu.js',
	'themes/extrachill/assets/js/share.js',
	'themes/extrachill/assets/js/back-to-top.js',
	'themes/extrachill/inc/core/back-to-top.php',
];
for ( const file of deleted ) {
	assert.equal( fs.existsSync( path.join( monorepo, file ) ), false, `${ file } must stay deleted` );
}

// Only this guard may name the legacy scripts and handles.
const allowList = new Set( [ self ] );
const legacy = [
	/assets\/js\/(mini-dropdown|nav-menu|share|back-to-top)\.js/,
	/['"]extrachill-(mini-dropdown|nav-menu|share|back-to-top)['"]/,
	/extrachill_(enqueue_navigation_assets|register_mini_dropdown|register_share_assets)\b/,
];
const sourceFile = /\.(php|js|mjs|cjs|jsx|ts|tsx)$/;

const files = execFileSync( 'git', [ 'ls-files', '-z', '--cached', '--others', '--exclude-standard' ], { cwd: monorepo, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 } )
	.split( '\0' )
	.filter( ( file ) => sourceFile.test( file ) && ! allowList.has( file ) && ! /(^|\/)(node_modules|vendor|build|dist)\//.test( file ) );

assert.ok( files.length > 0, 'The monorepo source listing must not be empty' );

const offenders = files.filter( ( file ) => {
	const absolute = path.join( monorepo, file );
	if ( ! fs.existsSync( absolute ) ) {
		return false;
	}
	const source = fs.readFileSync( absolute, 'utf8' );
	return legacy.some( ( pattern ) => pattern.test( source ) );
} );
assert.deepEqual( offenders, [], `Legacy chrome script references remain:\n${ offenders.join( '\n' ) }` );

// Every consumer renders through the extrachill/ui pieces.
const consumers = {
	'themes/extrachill/inc/core/templates/share.php': 'extrachill_ui_dropdown(',
	'plugins/extrachill-network/inc/theme/network-dropdown.php': 'extrachill_ui_dropdown(',
	'themes/extrachill/inc/header/header-search.php': 'extrachill_ui_header_search(',
	'themes/extrachill/inc/components/ui-back-to-top.php': 'extrachill_ui_enqueue_piece( \'back-to-top\' )',
};
for ( const [ file, needle ] of Object.entries( consumers ) ) {
	assert.ok( read( file ).includes( needle ), `${ file } must render through ${ needle }` );
}

// Nothing else hand-writes dropdown markup that no script would drive.
const handWritten = files.filter( ( file ) => /\.php$/.test( file ) && ! /(^|\/)tests\//.test( file ) && /class=["']ec-mini-dropdown["'\s]/.test( fs.readFileSync( path.join( monorepo, file ), 'utf8' ) ) );
assert.deepEqual( handWritten, [], `Render ec-mini-dropdown markup with extrachill_ui_dropdown():\n${ handWritten.join( '\n' ) }` );

console.log( 'Vanilla chrome scripts and handles are gone; dropdown, share, header search and back-to-top render through extrachill/ui.' );

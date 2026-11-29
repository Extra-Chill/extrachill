/**
 * Guard: the legacy shared tabs primitive stays deleted, and every tab
 * consumer renders through extrachill_ui_tabs().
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

console.log( 'No shared tabs references remain; tab consumers render through extrachill_ui_tabs().' );

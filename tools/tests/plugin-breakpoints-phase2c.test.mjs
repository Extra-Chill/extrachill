import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath( new URL( '../../', import.meta.url ) );
const { categories: { breakpoint } } = JSON.parse( readFileSync( join( root, 'packages/tokens/tokens.json' ), 'utf8' ) );
const below = ( value ) => `${ parseInt( value, 10 ) - 1 }px`;
const allowed = {
	'min-width': new Set( Object.values( breakpoint ).map( ( { value } ) => value ) ),
	'max-width': new Set( [ breakpoint['bp-sm'].value, below( breakpoint['bp-md'].value ), below( breakpoint['bp-lg'].value ) ] ),
};
const sassTokens = new Map( Object.entries( breakpoint ).flatMap( ( [ name, { value } ] ) => [
	[ `bp.$${ name }`, value ],
	[ `bp.$${ name }-below`, below( value ) ],
] ) );
const breakpointImport = '@use "@extrachill/tokens/css/_breakpoints.scss" as bp;';
const ignoredDirectories = new Set( [ 'build', 'dist', 'node_modules', 'vendor' ] );

function* stylesheets( directory ) {
	for ( const entry of readdirSync( directory, { withFileTypes: true } ) ) {
		const path = join( directory, entry.name );
		if ( entry.isDirectory() && ! entry.name.startsWith( '.' ) && ! ignoredDirectories.has( entry.name ) ) {
			yield* stylesheets( path );
		} else if ( entry.isFile() && /\.(?:css|scss)$/.test( entry.name ) ) {
			yield path;
		}
	}
}

for ( const name of [ 'analytics', 'blog', 'content-blocks', 'docs', 'network', 'news-wire', 'shop', 'studio', 'users' ] ) {
	test( `extrachill-${ name } uses the shared viewport breakpoints`, () => {
		for ( const path of stylesheets( join( root, 'plugins', `extrachill-${ name }` ) ) ) {
			const source = readFileSync( path, 'utf8' ).replace( /\/\*[\s\S]*?\*\//g, '' );
			for ( const [ , query ] of source.matchAll( /@media\s+([^{}]+)\{/g ) ) {
				for ( const [ , feature, value ] of query.matchAll( /\(\s*((?:min|max)-width)\s*:\s*([^)]*?)\s*\)/g ) ) {
					const width = path.endsWith( '.scss' ) && source.includes( breakpointImport ) ? sassTokens.get( value ) ?? value : value;
					assert.ok( allowed[ feature ].has( width ), `${ relative( root, path ) }: nonstandard ${ feature }: ${ value }` );
				}
			}
		}
	} );
}

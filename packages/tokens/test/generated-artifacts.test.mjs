/**
 * The committed CSS and theme.json are generated from tokens.json. These
 * tests fail when someone edits tokens.json without regenerating (or edits a
 * generated file by hand), and run the cross-format consistency validator.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROJECT = join( dirname( fileURLToPath( import.meta.url ) ), '..' );

function run( script, args = [] ) {
	return execFileSync( process.execPath, [ join( PROJECT, 'scripts', script ), ...args ], {
		cwd: PROJECT,
		encoding: 'utf-8',
	} );
}

function committed( file ) {
	return readFileSync( join( PROJECT, 'css', file ), 'utf-8' );
}

const REGENERATE = 'Regenerate with `npm run generate` and commit the result.';

test( 'css/tokens.css and css/tokens-dark.css match tokens.json', () => {
	const dir = mkdtempSync( join( tmpdir(), 'ec-tokens-' ) );
	try {
		// The generator resolves --out against the package root.
		const out = relative( PROJECT, dir );
		run( 'generate-tokens-css.mjs', [ '--out', join( out, 'tokens.css' ), '--out-dark', join( out, 'tokens-dark.css' ) ] );
		assert.equal( readFileSync( join( dir, 'tokens.css' ), 'utf-8' ), committed( 'tokens.css' ), `css/tokens.css is stale. ${ REGENERATE }` );
		assert.equal( readFileSync( join( dir, 'tokens-dark.css' ), 'utf-8' ), committed( 'tokens-dark.css' ), `css/tokens-dark.css is stale. ${ REGENERATE }` );
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

for ( const [ script, file ] of [
	[ 'generate-root-css.mjs', 'root.css' ],
	[ 'generate-breakpoints-scss.mjs', '_breakpoints.scss' ],
	[ 'generate-taxonomy-badges-css.mjs', 'taxonomy-badges.css' ],
	[ 'generate-theme-json.mjs', 'theme.json' ],
] ) {
	test( `css/${ file } matches tokens.json`, () => {
		assert.equal( run( script ), committed( file ), `css/${ file } is stale. ${ REGENERATE }` );
	} );
}

function luminance( hex ) {
	assert.match( hex, /^#[\da-f]{6}$/i, 'Badge colors must be opaque sRGB hex values' );
	const channels = hex.slice( 1 ).match( /../g ).map( ( byte ) => {
		const value = parseInt( byte, 16 ) / 255;
		return value <= 0.04045 ? value / 12.92 : ( ( value + 0.055 ) / 1.055 ) ** 2.4;
	} );
	return 0.2126 * channels[ 0 ] + 0.7152 * channels[ 1 ] + 0.0722 * channels[ 2 ];
}

const { categories } = JSON.parse( readFileSync( join( PROJECT, 'tokens.json' ), 'utf-8' ) );
const badges = categories[ 'taxonomy-badge' ];

test( 'published JS entry points expose canonical breakpoints and extended spacing', () => {
	execFileSync( 'npm', [ 'run', 'build' ], { cwd: PROJECT, stdio: 'pipe' } );
	const imports = [
		[ '--input-type=module', 'import * as tokens from "@extrachill/tokens";' ],
		[ '--input-type=commonjs', 'const tokens = require("@extrachill/tokens");' ],
	];
	for ( const [ mode, load ] of imports ) {
		const output = execFileSync( process.execPath, [ mode, '-e', `${ load }
			console.log(JSON.stringify({ breakpoints: tokens.breakpoints, spacing: tokens.spacing }));` ], {
			cwd: PROJECT,
			encoding: 'utf-8',
		} );
		const { breakpoints, spacing } = JSON.parse( output );
		assert.deepEqual( breakpoints, { bpSm: '480px', bpMd: '768px', bpLg: '1024px' } );
		for ( const [ name, key, value, px ] of [
			[ 'spacing-2xl', 'spacing2xl', '3rem', 48 ],
			[ 'spacing-3xl', 'spacing3xl', '4rem', 64 ],
		] ) {
			assert.equal( spacing[ key ].cssVar, `--${ name }` );
			assert.equal( spacing[ key ].value, value );
			assert.equal( spacing[ key ].px, px );
		}
	}
} );

test( 'all badge palette and override pairs meet WCAG AA (4.5:1)', () => {
	const paletteKeys = Object.keys( badges ).filter( ( key ) => key.startsWith( 'palette-' ) );
	assert.deepEqual( paletteKeys.sort(), Array.from( { length: 16 }, ( _, i ) => `palette-${ i }` ).sort() );
	for ( const [ name, { bg, text } ] of Object.entries( badges ) ) {
		const colors = [ luminance( bg ), luminance( text ) ];
		const ratio = ( Math.max( ...colors ) + 0.05 ) / ( Math.min( ...colors ) + 0.05 );
		assert.ok( ratio >= 4.5, `${ name } contrast is ${ ratio.toFixed( 3 ) }:1` );
	}
} );

test( 'curated badge overrides win over palette slots at equal specificity', () => {
	const rules = [ ...committed( 'taxonomy-badges.css' ).matchAll(
		/^\.taxonomy-badge\.([\w-]+),\n\.taxonomy-badge\.\1:hover \{\n    background-color: var\(--badge-([\w-]+)-bg\);\n    color: var\(--badge-\2-text\);\n\}/gm
	) ];
	const selectors = rules.map( ( [ , selector ] ) => selector );
	const paletteSelectors = Array.from( { length: 16 }, ( _, i ) => `badge-palette-${ i }` );
	assert.deepEqual( selectors.slice( 0, 16 ), paletteSelectors );
	assert.deepEqual( rules.map( ( [ , , key ] ) => key ).sort(), Object.keys( badges ).sort() );
	for ( const [ , selector, key ] of rules ) {
		const expected = key.startsWith( 'palette-' ) ? `badge-${ key }`
			: key.startsWith( 'category-' ) ? `${ key }-badge` : key;
		assert.equal( selector, expected );
	}
	assert.ok( selectors.slice( 16 ).includes( 'festival-bonnaroo' ) );
	assert.ok( ! selectors.includes( 'location-oklahoma-city' ) );
	assert.ok( ! selectors.includes( 'venue-badge' ) );
} );

test( 'tokens.json, CSS and theme.json agree (scripts/validate.mjs)', () => {
	run( 'validate.mjs' );
} );

test( 'validator rejects incorrect body and mono generic font fallbacks', () => {
	const dir = mkdtempSync( join( tmpdir(), 'ec-tokens-' ) );
	try {
		mkdirSync( join( dir, 'scripts' ) );
		const validator = join( dir, 'scripts', 'validate.mjs' );
		cpSync( join( PROJECT, 'scripts', 'validate.mjs' ), validator );
		cpSync( join( PROJECT, 'css' ), join( dir, 'css' ), { recursive: true } );
		const tokens = JSON.parse( readFileSync( join( PROJECT, 'tokens.json' ), 'utf-8' ) );
		tokens.categories.typography[ 'font-family-body' ].value = "'Helvetica', 'Open Sans', serif";
		tokens.categories.typography[ 'font-family-mono' ].value = "'Helvetica', Arial, sans-serif";
		writeFileSync( join( dir, 'tokens.json' ), JSON.stringify( tokens ) );

		const result = spawnSync( process.execPath, [ validator ], { encoding: 'utf-8' } );
		assert.equal( result.status, 1 );
		assert.match( result.stderr, /"font-family-body" must end in the unquoted generic sans-serif/ );
		assert.match( result.stderr, /"font-family-mono" must end in the unquoted generic monospace/ );
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
} );

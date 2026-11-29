/** Generate taxonomy-badges.css from the paired badge tokens in tokens.json. */
import { readFileSync, writeFileSync } from 'fs';
import { join, dirname } from 'path';

const PROJECT = join( dirname( new URL( import.meta.url ).pathname ), '..' );
const tokensJson = JSON.parse( readFileSync( join( PROJECT, 'tokens.json' ), 'utf-8' ) );
const badges = Object.entries( tokensJson.categories[ 'taxonomy-badge' ] );
const isPalette = ( [ key ] ) => /^palette-\d+$/.test( key );

const lines = [
	'/*',
	' * Taxonomy Badge Colors',
	' * Generated from @extrachill/tokens — DO NOT EDIT MANUALLY.',
	' * Source: tokens.json > categories > taxonomy-badge',
	' */',
	'',
];

function renderRule( key, selector ) {
	lines.push(
		`.taxonomy-badge.${ selector },`,
		`.taxonomy-badge.${ selector }:hover {`,
		`    background-color: var(--badge-${ key }-bg);`,
		`    color: var(--badge-${ key }-text);`,
		'}'
	);
}

lines.push( '/* === Generated Palette Slots === */' );
for ( const [ key ] of badges.filter( isPalette ) ) {
	renderRule( key, `badge-${ key }` );
}

// Term overrides come last to win over slots at equal specificity, including on hover.
lines.push( '', '/* === Curated Term Overrides === */' );
for ( const [ key ] of badges.filter( ( badge ) => ! isPalette( badge ) ) ) {
	renderRule( key, key.startsWith( 'category-' ) ? `${ key }-badge` : key );
}

const output = lines.join( '\n' ) + '\n';
const outFlag = process.argv.indexOf( '--out' );
if ( outFlag !== -1 && process.argv[ outFlag + 1 ] ) {
	const outPath = join( PROJECT, process.argv[ outFlag + 1 ] );
	writeFileSync( outPath, output, 'utf-8' );
	console.log( `✅ Generated ${ outPath } (${ badges.length } pairs)` );
} else {
	process.stdout.write( output );
}

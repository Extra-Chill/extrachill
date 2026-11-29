const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const theme = path.join( __dirname, '..' );
const read = ( file ) => fs.readFileSync( path.join( theme, file ), 'utf8' );
const { breakpoint, spacing } = require( '../../../packages/tokens/tokens.json' ).categories;
const medium = breakpoint['bp-md'].value;
const belowMedium = `${ parseInt( medium, 10 ) - 1 }px`;
const widths = new Set( Object.values( breakpoint ).flatMap( ( { value } ) => [
	`min-width: ${ value }`,
	`max-width: ${ parseInt( value, 10 ) - 1 }px`,
] ) );
widths.add( `max-width: ${ breakpoint['bp-sm'].value }` );

// Only this grid has a layout-specific threshold outside the scale.
for ( const file of [ 'style.css', ...fs.readdirSync( path.join( theme, 'assets/css' ) )
	.filter( ( name ) => name.endsWith( '.css' ) )
	.map( ( name ) => `assets/css/${ name }` ) ] ) {
	const css = read( file ).replace( /\/\*[\s\S]*?\*\//g, '' );
	for ( const [ , query ] of css.matchAll( /@media\s+([^{}]+)\{/g ) ) {
		for ( const [ , direction, value ] of query.matchAll( /\(\s*((?:min|max)-width)\s*:\s*([^)]*?)\s*\)/g ) ) {
			if ( file === 'assets/css/single-post.css' && query.trim() === '(max-width: 900px)' ) {
				continue;
			}
			assert.ok( widths.has( `${ direction }: ${ value }` ), `${ file }: nonstandard ${ direction }: ${ value }` );
		}
	}
}

assert.ok( read( 'style.css' ).includes( `@media screen and (max-width: ${ belowMedium })` ) );
const desktop = `(min-width: ${ medium })`;
const componentStyles = fs.readFileSync( path.join( theme, '../../packages/components/styles/components.scss' ), 'utf8' );
assert.ok( componentStyles.includes( `@media ${ desktop }` ), 'Server-rendered tabs must switch layouts at bp-md' );
assert.ok( componentStyles.includes( `@media (max-width: ${ belowMedium })` ), 'Server-rendered tabs must use the accordion below bp-md' );

const reference = read( 'design-system.html' );
for ( const [ name, { value } ] of Object.entries( breakpoint ) ) {
	assert.ok( reference.includes( `<dt><code>${ name }</code> — ${ value }</dt>` ), `Missing ${ name } in the design system` );
}

const presets = JSON.parse( read( 'theme.json' ) ).settings.spacing.spacingSizes;
for ( const name of [ 'spacing-2xl', 'spacing-3xl' ] ) {
	assert.equal( presets.find( ( { slug } ) => slug === name )?.size, spacing[ name ].value );
}
console.log( 'Theme breakpoint queries, responsive tabs, design reference, and spacing presets match the tokens.' );

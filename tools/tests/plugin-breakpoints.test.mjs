import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { extname } from 'node:path';
import { test } from 'node:test';

const root = new URL( '../../', import.meta.url );
const read = ( file ) => readFileSync( new URL( file, root ), 'utf8' );
const { breakpoint } = JSON.parse( read( 'packages/tokens/tokens.json' ) ).categories;
const { value: small } = breakpoint['bp-sm'];
const { value: medium } = breakpoint['bp-md'];
const { value: large } = breakpoint['bp-lg'];
const below = ( value ) => `${ parseInt( value, 10 ) - 1 }px`;
const allowed = {
	'min-width': new Set( [ small, medium, large ] ),
	'max-width': new Set( [ small, below( medium ), below( large ) ] ),
};
const mediaQueries = ( css ) => Array.from(
	css.replace( /\/\*[\s\S]*?\*\//g, '' ).matchAll( /@media\s*([^{}]+)\{/g ),
	( [ , query ] ) => query.trim().replace( /\s*:\s*/g, ': ' )
);

const stylesheets = {
	community: [ 'inc/assets/css/', 'src/' ],
	newsletter: [ 'assets/css/' ],
	contact: [ 'src/', 'assets/' ],
};
const newsletterAdmin = 'plugins/extrachill-newsletter/assets/css/admin.css';

for ( const [ plugin, directories ] of Object.entries( stylesheets ) ) {
	test( `${ plugin } media queries use the breakpoint scale`, () => {
		for ( const directory of directories ) {
			const path = `plugins/extrachill-${ plugin }/${ directory }`;
			for ( const name of readdirSync( new URL( path, root ), { recursive: true } ) ) {
				if ( ! [ '.css', '.scss' ].includes( extname( name ) ) ) {
					continue;
				}

				const file = path + name;
				const css = read( file );
				for ( const query of mediaQueries( css ) ) {
					for ( const [ , direction, width ] of query.matchAll( /\(\s*((?:min|max)-width): ([^)]+)\)/g ) ) {
						if ( file === newsletterAdmin && query === '(max-width: 782px)' ) {
							assert.match( css, /\/\*[^\n]*WordPress admin bar[^\n]*\*\/\s*@media \(max-width: 782px\)/ );
							continue;
						}
						assert.ok( allowed[ direction ].has( width.trim() ), `${ file }: ${ query }` );
					}
				}
			}
		}
	} );
}

test( 'newsletter forms switch between mobile and desktop at bp-md', () => {
	const queries = mediaQueries( read( 'plugins/extrachill-newsletter/assets/css/newsletter-forms.css' ) );
	assert.ok( queries.includes( `(max-width: ${ below( medium ) })` ) );
	assert.ok( queries.includes( `(min-width: ${ medium })` ) );
} );

test( 'shipped contact CSS uses the same mobile query as the source', () => {
	const path = 'plugins/extrachill-contact/';
	const source = mediaQueries( read( `${ path }src/ContactForm.css` ) );
	const built = mediaQueries( read( `${ path }assets/contact-form.css` ) );
	assert.ok( source.includes( `(max-width: ${ below( medium ) })` ) );
	assert.deepEqual( built, source );
} );

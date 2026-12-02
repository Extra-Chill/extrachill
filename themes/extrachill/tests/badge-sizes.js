/**
 * Guard: the badge size scale is a token-only primitive that mirrors buttons.
 *
 * - .badge-small|medium|large pair with .taxonomy-badge, live in both the
 *   generator (build-taxonomy-badges.js) and the checked-in CSS, and use tokens.
 * - Medium equals the default .taxonomy-badge size, so unsized markup is medium.
 * - Large needs no media query to read big at phone width.
 * - .ec-badge--lg ships beside --sm/--md and maps to the same tokens as large.
 * - The Local Scene city badge is the one consumer of .badge-large, with no
 *   one-off override in the events calendar CSS.
 */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const monorepo = path.join( __dirname, '../../..' );
const read = ( file ) => fs.readFileSync( path.join( monorepo, file ), 'utf8' );

const rule = ( css, selector ) => {
	const escaped = selector.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
	const match = css.match( new RegExp( `(?:^|\\n)${ escaped }\\s*\\{([^}]*)\\}` ) );
	assert.ok( match, `${ selector } must be defined` );
	const decls = {};
	for ( const line of match[ 1 ].split( ';' ) ) {
		const [ prop, ...value ] = line.split( ':' );
		if ( prop.trim() ) {
			decls[ prop.trim() ] = value.join( ':' ).trim();
		}
	}
	return decls;
};

const tokenOnly = ( decls, where ) => {
	for ( const prop of [ 'font-size', 'padding' ] ) {
		assert.ok( decls[ prop ], `${ where } must set ${ prop }` );
		assert.doesNotMatch( decls[ prop ], /\d+(px|rem|em)\b(?![^(]*\))/, `${ where } ${ prop } must use tokens, got "${ decls[ prop ] }"` );
		assert.match( decls[ prop ], /var\(--(font-size|spacing)-/, `${ where } ${ prop } must use a token` );
	}
};

const sources = {
	generator: read( 'themes/extrachill/scripts/build-taxonomy-badges.js' ),
	css: read( 'themes/extrachill/assets/css/taxonomy-badges.css' ),
};

for ( const [ name, css ] of Object.entries( sources ) ) {
	const base = rule( css, '.taxonomy-badge' );
	const small = rule( css, '.taxonomy-badge.badge-small' );
	const medium = rule( css, '.taxonomy-badge.badge-medium' );
	const large = rule( css, '.taxonomy-badge.badge-large' );

	assert.equal( base[ 'border-radius' ], 'var(--border-radius-pill)', `${ name }: badges stay pills` );
	tokenOnly( small, `${ name } .badge-small` );
	tokenOnly( medium, `${ name } .badge-medium` );
	tokenOnly( large, `${ name } .badge-large` );

	assert.equal( medium[ 'font-size' ], base[ 'font-size' ], `${ name }: medium font matches the default badge` );
	assert.equal( medium.padding, base.padding, `${ name }: medium padding matches the default badge` );
	assert.notEqual( small[ 'font-size' ], base[ 'font-size' ], `${ name }: small is a step down` );
	assert.equal( large[ 'font-size' ], 'var(--font-size-lg)', `${ name }: large is a clear step up` );
	assert.equal( large[ 'border-radius' ], undefined, `${ name }: large keeps the pill radius` );

	const sizeBlock = css.slice( css.indexOf( '.taxonomy-badge.badge-small' ), css.indexOf( '.taxonomy-badge.badge-large' ) + 200 );
	assert.doesNotMatch( sizeBlock, /@media/, `${ name }: sizes need no media query` );
}

assert.ok( sources.css.startsWith( sources.generator.split( '`' )[ 1 ] ), 'taxonomy-badges.css base section must match build-taxonomy-badges.js baseStyles' );

const scss = read( 'packages/components/styles/components.scss' );
const lg = rule( scss, '.ec-badge--lg' );
assert.match( lg[ 'font-size' ], /^var\(--font-size-lg[,)]/, '.ec-badge--lg maps to --font-size-lg' );
assert.match( lg.padding, /^var\(--spacing-sm[,)].*var\(--spacing-md[,)]/, '.ec-badge--lg maps to the large badge spacing' );
assert.match( read( 'packages/components/src/Badge.tsx' ), /size\?: 'sm' \| 'md' \| 'lg'/, 'Badge accepts size="lg"' );

const market = read( 'plugins/extrachill-events/inc/core/account-market.php' );
const primary = market.slice( market.indexOf( 'events-primary-market__eyebrow' ), market.indexOf( 'events-primary-market__links' ) );
const primaryBadges = primary.match( /class="taxonomy-badge[^"]*"/g ) || [];
assert.equal( primaryBadges.length, 2, 'The Local Scene badge renders as a link or a span' );
for ( const badge of primaryBadges ) {
	assert.match( badge, /\bbadge-large\b/, 'The Local Scene badge uses .badge-large' );
}
const otherBadges = market.replace( primary, '' ).match( /class="taxonomy-badge[^"]*"/g ) || [];
assert.ok( otherBadges.length > 0, 'Other location badges are still rendered' );
for ( const badge of otherBadges ) {
	assert.doesNotMatch( badge, /badge-(small|medium|large)/, 'Other badges keep the default size' );
}

const calendar = read( 'plugins/extrachill-events/assets/css/calendar.css' );
assert.doesNotMatch( calendar, /events-primary-market[^{]*taxonomy-badge|badge-large/, 'No one-off override for the Local Scene badge' );

const designSystem = read( 'themes/extrachill/scripts/build-design-system.js' );
for ( const cls of [ 'badge-small', 'badge-medium', 'badge-large' ] ) {
	assert.match( designSystem, new RegExp( `class="taxonomy-badge ${ cls }"` ), `Design system page shows .${ cls }` );
}

console.log( 'badge-sizes: ok' );

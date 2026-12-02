/**
 * Guard: search inputs are pills network-wide, owned by the theme's shared rule.
 *
 * - The shared `input[type="search"], .ec-search-box input` rule sets
 *   --border-radius-pill; other input types keep --border-radius-sm.
 * - Theme search surfaces that restyle the radius (header panel, 404, filter
 *   bar) use the pill too, so nothing fights the shared rule.
 * - The design-system page documents it.
 */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const theme = path.join( __dirname, '..' );
const read = ( file ) => fs.readFileSync( path.join( theme, file ), 'utf8' );

const block = ( css, selector ) => {
	const start = css.indexOf( `${ selector } {` );
	assert.notEqual( start, -1, `${ selector } must be defined` );
	return css.slice( start, css.indexOf( '}', start ) );
};

const style = read( 'style.css' );

const shared = block( style, 'input[type="search"],\n.ec-search-box input' );
assert.match( shared, /border-radius:\s*var\(--border-radius-pill\)/, 'Shared search rule must be a pill' );

const generic = block( style, 'input[type="text"], input[type="email"], input[type="url"], input[type="password"], input[type="number"], input[type="date"], input[type="time"], input[type="search"]' );
assert.match( generic, /border-radius:\s*var\(--border-radius-sm\)/, 'Other inputs keep --border-radius-sm' );

for ( const scope of [ '.header-search-panel', '.error-404' ] ) {
	const input = block( style, `${ scope } .search-wrap input.s` );
	const button = block( style, `${ scope } .search-wrap button` );
	assert.match( input, /border-radius:\s*var\(--border-radius-pill\) 0 0 var\(--border-radius-pill\)/, `${ scope } search input rounds its outer end as a pill` );
	assert.match( button, /border-radius:\s*0 var\(--border-radius-pill\) var\(--border-radius-pill\) 0/, `${ scope } search button closes the pill` );
}

const filterBar = read( 'assets/css/filter-bar.css' );
assert.match( block( filterBar, '.filter-bar-search input[type="text"]' ), /border-radius:\s*var\(--border-radius-pill\)/, 'Filter bar search input is a pill' );
assert.match( block( filterBar, '.filter-bar-search button' ), /border-radius:\s*var\(--border-radius-pill\)/, 'Filter bar search button matches the pill' );

// No theme search selector may set a non-pill radius.
for ( const [ file, css ] of [ [ 'style.css', style ], [ 'assets/css/filter-bar.css', filterBar ] ] ) {
	const rules = css.match( /[^{}]*\{[^}]*\}/g ) || [];
	for ( const rule of rules ) {
		const [ selector ] = rule.split( '{' );
		if ( ! /search/i.test( selector ) || ! /(input|\.s\b|button)/.test( selector ) || /panel__inner|scope|close|toggle|result|svg|input\[type="email"\]/.test( selector ) ) {
			continue;
		}
		const radius = rule.match( /border-radius:\s*([^;]+);/ );
		if ( radius ) {
			assert.match( radius[ 1 ], /border-radius-pill|^0$/, `${ file }: ${ selector.trim() } must not fight the search pill (got "${ radius[ 1 ] }")` );
		}
	}
}

assert.match( read( 'scripts/build-design-system.js' ), /Search input<\/h3>/, 'Design system page documents the search pill' );

// The calendar block (data-machine-events) reads a host-overridable search radius.
const calendarCss = fs.readFileSync( path.join( theme, '../../plugins/extrachill-events/assets/css/calendar.css' ), 'utf8' );
assert.match( block( calendarCss, '.data-machine-events-calendar' ), /--data-machine-search-radius:\s*var\(--border-radius-pill\)/, 'Calendar search is a pill' );

console.log( 'search-pill: ok' );

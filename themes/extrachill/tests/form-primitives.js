/**
 * Guard: the host-screen form primitives (extrachill#2185) live in the theme
 * stylesheet and use tokens only.
 *
 * - .ec-fields-success outlines entry fields (text, email, file, select,
 *   textarea, ...) in var(--success-color), and keeps it on focus with the
 *   shared focus ring.
 * - .ec-button-row is a wrapping flex row with a token gap.
 */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const css = fs.readFileSync( path.join( __dirname, '../style.css' ), 'utf8' );

const block = ( selectorStart ) => {
	const start = css.indexOf( selectorStart );
	assert.ok( start >= 0, `${ selectorStart } must be defined` );
	const open = css.indexOf( '{', start );
	const close = css.indexOf( '}', open );
	return {
		selectors: css.slice( start, open ),
		body: css.slice( open + 1, close ),
	};
};

const fields = block( '.ec-fields-success input[type="text"],' );
for ( const field of [
	'input[type="text"]',
	'input[type="email"]',
	'input[type="file"]',
	'select',
	'textarea',
] ) {
	assert.ok(
		fields.selectors.includes( `.ec-fields-success ${ field }` ),
		`.ec-fields-success outlines ${ field }`
	);
}
assert.match( fields.body, /border:\s*2px solid var\(--success-color\)/ );

const focus = block( '.ec-fields-success input[type="text"]:focus,' );
assert.match( focus.body, /var\(--success-color\)/, 'Focus stays green.' );
assert.match( focus.body, /box-shadow:\s*var\(--focus-box-shadow\)/ );

const row = block( '.ec-button-row {' );
assert.match( row.body, /display:\s*flex/ );
assert.match( row.body, /flex-wrap:\s*wrap/ );
assert.match( row.body, /gap:\s*var\(--spacing-sm\)/ );

for ( const rule of [ fields.body, focus.body, row.body ] ) {
	assert.doesNotMatch( rule, /#[0-9a-f]{3,6}\b/i, 'Tokens only, no hex.' );
}

// eslint-disable-next-line no-console
console.log( 'form-primitives: ok' );

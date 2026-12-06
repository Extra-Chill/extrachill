/* global describe, it, expect */
/**
 * Guard: the Review pane styles itself only with theme design-system classes.
 */

/**
 * External dependencies
 */
import fs from 'node:fs';
import path from 'node:path';

const ALLOWED_CLASSES = new Set( [
	'notice',
	'notice-error',
	'notice-info',
	'notice-success',
	'button-primary',
	'button-secondary',
	'button-tertiary',
	'button-success',
	'button-danger',
	'button-small',
	'button-medium',
	'ec-button-row',
	'ec-form-stack',
	'ec-surface-card',
	'ec-card-padding',
	'entry-content',
] );

const SOURCES = [ 'index.tsx', 'claims.tsx' ];
const read = ( file ) => fs.readFileSync( path.join( __dirname, file ), 'utf8' );
const themeCss = path.resolve( __dirname, '../../../../../../../themes/extrachill/style.css' );

const classNamesIn = ( source ) => {
	const names = [];
	for ( const match of source.matchAll( /className=(?:"([^"]*)"|\{\s*`([^`]*)`\s*\})/g ) ) {
		const value = ( match[ 1 ] ?? match[ 2 ] ).replace( /\$\{[^}]*\}/g, '' );
		names.push( ...value.split( /\s+/ ).filter( Boolean ) );
	}
	return names;
};

describe( 'Review pane design-system classes', () => {
	it( 'uses only allow-listed theme classes', () => {
		for ( const file of SOURCES ) {
			const used = classNamesIn( read( file ) );
			expect( used.length ).toBeGreaterThan( 0 );
			const unknown = used
				.filter( ( name ) => ! name.endsWith( '-' ) )
				.filter( ( name ) => ! ALLOWED_CLASSES.has( name ) );
			expect( { file, unknown } ).toEqual( { file, unknown: [] } );
		}
	} );

	it( 'builds notice tones only from theme notice modifiers', () => {
		const source = read( 'claims.tsx' );
		expect( source ).toContain( "type NoticeTone = 'error' | 'info' | 'success';" );
		expect( source ).toContain( 'className={ `notice notice-${ notice.tone }` }' );
	} );

	it( 'does not use non-existent button classes', () => {
		for ( const file of SOURCES ) {
			expect( classNamesIn( read( file ) ) ).not.toContain( 'btn' );
			expect( read( file ) ).not.toContain( 'notice-warning' );
		}
	} );

	( fs.existsSync( themeCss ) ? it : it.skip )( 'every allow-listed class is defined by the theme', () => {
		const css = fs.readFileSync( themeCss, 'utf8' );
		for ( const name of ALLOWED_CLASSES ) {
			expect( { name, defined: new RegExp( `\\.${ name }\\b` ).test( css ) } ).toEqual( { name, defined: true } );
		}
	} );
} );

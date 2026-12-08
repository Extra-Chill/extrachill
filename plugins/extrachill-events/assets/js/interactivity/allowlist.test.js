/**
 * Guard (extrachill#2020, #2030): the classic scripts migrated onto the
 * `extrachill/events` Interactivity store stay deleted, their handles are
 * never enqueued again, and every store piece the PHP enqueues exists as a
 * script module that registers the shared namespace.
 */
/* global describe, expect, it */

/**
 * External dependencies
 */
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const plugin = path.join( __dirname, '../../..' );
const self = path.relative( plugin, __filename );

/** Classic file => retired script handle. */
const MIGRATED = {
	'assets/js/event-digest-offer.js': 'extrachill-events-event-digest-offer',
	'assets/js/local-scene-digest.js': 'extrachill-events-local-scene-digest',
	// extrachill#2029: scope tabs and Near Me run on the Interactivity router.
	'assets/js/discovery.js': 'extrachill-events-discovery',
	'assets/js/near-me.js': 'extrachill-events-near-me',
	'assets/js/rsvp-pass.js': 'extrachill-events-rsvp-pass',
	'assets/js/guest-list-management.js': 'ec-guest-list-management',
	'assets/js/guest-digest.js': 'extrachill-events-guest-digest',
	'assets/js/vendor-application.js': 'extrachill-events-vendor-application',
};

function sourceFiles( dir ) {
	return fs
		.readdirSync( dir, { withFileTypes: true } )
		.flatMap( ( entry ) => {
			if (
				[ 'node_modules', 'vendor', 'build', '.git' ].includes(
					entry.name
				)
			) {
				return [];
			}
			const absolute = path.join( dir, entry.name );
			if ( entry.isDirectory() ) {
				return sourceFiles( absolute );
			}
			return /\.(php|js|mjs|cjs|json|md)$/.test( entry.name )
				? [ absolute ]
				: [];
		} );
}

const files = sourceFiles( plugin ).filter(
	( file ) => path.relative( plugin, file ) !== self
);

describe( 'extrachill/events migration allow-list', () => {
	it( 'keeps the migrated classic scripts deleted', () => {
		Object.keys( MIGRATED ).forEach( ( file ) => {
			expect( fs.existsSync( path.join( plugin, file ) ) ).toBe( false );
			expect(
				fs.existsSync(
					path.join( plugin, file.replace( /\.js$/, '.test.js' ) )
				)
			).toBe( false );
		} );
	} );

	it( 'never references the retired files or enqueues their handles', () => {
		const offenders = files.filter( ( file ) => {
			const source = fs.readFileSync( file, 'utf8' );
			return Object.entries( MIGRATED ).some(
				( [ classic, handle ] ) =>
					source.includes( classic ) ||
					new RegExp(
						`wp_(?:enqueue|register)_script\\(\\s*'${ handle }'`
					).test( source )
			);
		} );
		expect(
			offenders.map( ( file ) => path.relative( plugin, file ) )
		).toEqual( [] );
	} );

	it( 'backs every enqueued piece with a module on the shared namespace', () => {
		const pieces = new Set();
		files
			.filter( ( file ) => file.endsWith( '.php' ) )
			.forEach( ( file ) => {
				const source = fs.readFileSync( file, 'utf8' );
				for ( const match of source.matchAll(
					/extrachill_events_interactivity_enqueue\(\s*'([a-z0-9-]+)'\s*[,)]/g
				) ) {
					pieces.add( match[ 1 ] );
				}
			} );

		expect( [ ...pieces ].sort() ).toEqual( [
			'calendar-router',
			'digest-offer',
			'door-camera',
			'guest-digest',
			'guest-list-management',
			'near-me-location',
			'rsvp-pass',
			'subscription-toggle',
		] );
		pieces.forEach( ( piece ) => {
			const module = path.join(
				plugin,
				'assets/js/interactivity',
				`${ piece }.js`
			);
			const source = fs.readFileSync( module, 'utf8' );
			expect( source ).toMatch( /from '@wordpress\/interactivity'/ );
			expect( source ).toMatch( /store\( 'extrachill\/events'/ );
		} );
	} );

	it( 'routes discovery scope tabs and Near Me through the Interactivity router', () => {
		const read = ( file ) =>
			fs.readFileSync( path.join( plugin, file ), 'utf8' );
		const router = read( 'assets/js/interactivity/calendar-router.js' );
		expect( router ).toMatch(
			/import\( '@wordpress\/interactivity-router' \)/
		);
		expect( router ).not.toMatch( /wp-json|innerHTML|pushState/ );
		expect( read( 'assets/js/interactivity/near-me-location.js' ) ).toMatch(
			/from 'extrachill-events\/calendar-router'/
		);
		expect( read( 'inc/core/interactivity-calendar-router.php' ) ).toMatch(
			/data-wp-router-region/
		);
		expect( read( 'inc/core/discovery-pages.php' ) ).toMatch(
			/data-wp-on--click="actions\.navigateScope"/
		);
	} );
} );

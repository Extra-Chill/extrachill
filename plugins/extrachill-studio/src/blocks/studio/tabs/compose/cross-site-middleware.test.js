/* global describe, it, expect, jest, beforeEach */
/**
 * Internal dependencies
 */
import { registerComposeInstance } from './cross-site-middleware';

const mockMiddlewares = [];

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: { use: ( middleware ) => mockMiddlewares.push( middleware ) },
} ) );

function dispatch( options ) {
	const next = jest.fn( ( finalOptions ) => finalOptions );
	mockMiddlewares.forEach( ( middleware ) => {
		middleware( options, next );
	} );
	return next.mock.calls[ 0 ][ 0 ];
}

describe( 'cross-site compose middleware media routes', () => {
	let dispose;

	beforeEach( () => {
		if ( dispose ) {
			dispose();
		}
		dispose = null;
	} );

	it( 'rewrites media upload and hydrate to the compose proxy while live', () => {
		dispose = registerComposeInstance();
		expect( mockMiddlewares ).toHaveLength( 1 );

		expect( dispatch( { path: '/wp/v2/media', method: 'POST' } ).path ).toBe(
			'/extrachill/v1/studio/compose/media'
		);
		expect(
			dispatch( { path: '/wp/v2/media/325?context=edit', method: 'GET' } )
				.path
		).toBe( '/extrachill/v1/studio/compose/media/325?context=edit' );
	} );

	it( 'leaves media routes local when no compose instance is live', () => {
		registerComposeInstance()();
		expect( dispatch( { path: '/wp/v2/media', method: 'POST' } ).path ).toBe(
			'/wp/v2/media'
		);
	} );
} );

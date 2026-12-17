/* global expect, it */

/**
 * Internal dependencies
 */
import { initialShopTab } from './sellers';

it.each( [
	[ '?seller=venue:24&tab=payments', '', 'payments' ],
	[ '?seller=venue:24', '#payments', 'payments' ],
	[ '?tab=payments', '#orders', 'payments' ],
	[ '?tab=invalid', '#payments', 'payments' ],
	[ '?tab=invalid', '#invalid', 'products' ],
	[ '?seller=venue:24', '', 'products' ],
] )( 'selects the initial tab for %s%s', ( search, hash, expected ) => {
	expect( initialShopTab( { search, hash } ) ).toBe( expected );
} );

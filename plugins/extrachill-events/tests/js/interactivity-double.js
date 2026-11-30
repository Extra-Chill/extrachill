/**
 * Test double of `@wordpress/interactivity` for `extrachill/events` pieces.
 *
 * Mirrors the runtime behavior the pieces rely on: same-namespace stores
 * merge into one object, and generator actions run asynchronously (each
 * yielded promise resumes the generator), returning a promise.
 */

const stores = {};

function run( iterator ) {
	return new Promise( ( resolve, reject ) => {
		const step = ( method, value ) => {
			let result;
			try {
				result = iterator[ method ]( value );
			} catch ( error ) {
				reject( error );
				return;
			}
			if ( result.done ) {
				resolve( result.value );
				return;
			}
			Promise.resolve( result.value ).then(
				( next ) => step( 'next', next ),
				( error ) => step( 'throw', error )
			);
		};
		step( 'next' );
	} );
}

function wrap( action ) {
	return function ( ...args ) {
		const result = action.apply( this, args );
		return result &&
			typeof result.next === 'function' &&
			typeof result.throw === 'function'
			? run( result )
			: result;
	};
}

module.exports = {
	store( namespace, definition = {} ) {
		const target = ( stores[ namespace ] = stores[ namespace ] || {
			state: {},
			actions: {},
			callbacks: {},
		} );
		Object.defineProperties(
			target.state,
			Object.getOwnPropertyDescriptors( definition.state || {} )
		);
		Object.entries( definition.actions || {} ).forEach(
			( [ name, action ] ) => {
				target.actions[ name ] = wrap( action );
			}
		);
		Object.assign( target.callbacks, definition.callbacks || {} );
		return target;
	},
	getElement: () => ( { ref: global.__ecElement || null } ),
	getContext: () => global.__ecContext,
	getServerState: () => global.__ecServerState || {},
	withSyncEvent: ( callback ) => callback,
	withScope: ( callback ) => callback,
	stores,
};

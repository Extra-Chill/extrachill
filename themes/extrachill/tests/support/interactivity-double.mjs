/**
 * Load `extrachill/ui` piece modules against a minimal
 * `@wordpress/interactivity` double.
 *
 * Core serves `@wordpress/interactivity` as a script module, so a resolve
 * hook swaps in a double: getContext() returns globalThis.__ecContext,
 * getElement() returns { ref: globalThis.__ecElement }, and store() records
 * each definition (pieces merge under one namespace) and returns it.
 */
import { readFile } from 'node:fs/promises';
import { register } from 'node:module';

const interactivityDouble = `
export function store( namespace, definition ) {
	globalThis.__ecStores = globalThis.__ecStores || {};
	globalThis.__ecStores[ namespace ] = { ...( globalThis.__ecStores[ namespace ] || {} ), ...definition };
	return definition;
}
export function getContext() { return globalThis.__ecContext; }
export function getElement() { return { ref: globalThis.__ecElement || null }; }
export function withSyncEvent( callback ) { callback.sync = true; return callback; }
`;
const loader = `
const target = ${ JSON.stringify( 'data:text/javascript,' + encodeURIComponent( interactivityDouble ) ) };
export async function resolve( specifier, context, next ) {
	if ( specifier === '@wordpress/interactivity' ) {
		return { url: target, shortCircuit: true };
	}
	return next( specifier, context );
}
`;

let registered = false;

/**
 * Import a piece module (assets/js/ui/<piece>.js) under the double.
 *
 * @param {string} piece Piece slug.
 * @return {Promise<Object>} Module exports.
 */
export async function loadPiece( piece ) {
	if ( ! registered ) {
		register( 'data:text/javascript,' + encodeURIComponent( loader ) );
		registered = true;
	}

	// Import the source as a data: module so Node needs no package type hint.
	const source = await readFile( new URL( `../../assets/js/ui/${ piece }.js`, import.meta.url ), 'utf8' );
	return import( 'data:text/javascript,' + encodeURIComponent( source ) );
}

/**
 * Run an action within a context and element, like the runtime's scope.
 * Generator actions are driven to completion: the part before the first
 * yield runs synchronously (inside the click), the rest after each await.
 *
 * @param {Object}   scope         Scope.
 * @param {Object}   scope.context Directive context.
 * @param {Object}   scope.element Element ref.
 * @param {Function} action        Action.
 * @param {...*}     args          Action arguments.
 * @return {Promise<*>} Action result.
 */
export function run( { context, element = null }, action, ...args ) {
	globalThis.__ecContext = context;
	globalThis.__ecElement = element;
	const result = action( ...args );
	if ( ! result || typeof result.next !== 'function' ) {
		return Promise.resolve( result );
	}

	const step = ( method, value ) => {
		globalThis.__ecContext = context;
		globalThis.__ecElement = element;
		const { done, value: yielded } = result[ method ]( value );
		if ( done ) {
			return Promise.resolve( yielded );
		}
		return Promise.resolve( yielded ).then(
			( resolved ) => step( 'next', resolved ),
			( error ) => step( 'throw', error )
		);
	};

	try {
		return step( 'next' );
	} catch ( error ) {
		return Promise.reject( error );
	}
}

/**
 * A click/keydown event double.
 *
 * @param {Object} props Event properties.
 * @return {Object} Event.
 */
export function event( props = {} ) {
	return {
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
		...props,
	};
}

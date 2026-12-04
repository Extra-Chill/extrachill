/* global afterEach, beforeEach, expect, jest, test */

/**
 * External dependencies
 */
import { act } from 'react';

/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import ProductsTab from './ProductsTab';
import { updateShopProduct } from '../api';

jest.mock(
	'@extrachill/components',
	() => ( {
		ActionRow: ( { children } ) => <div>{ children }</div>,
		Badge: ( { children } ) => <span>{ children }</span>,
		FieldGroup: ( { label, htmlFor, help, children } ) => (
			<div>
				<label htmlFor={ htmlFor }>{ label }</label>
				{ children }
				{ help }
			</div>
		),
		InlineStatus: ( { children } ) => <div>{ children }</div>,
		Panel: ( { children } ) => <section>{ children }</section>,
		PanelHeader: ( { actions } ) => <div>{ actions }</div>,
	} ),
	{ virtual: true }
);
jest.mock( './DraggableList', () => () => null );
jest.mock( '../api', () => ( { updateShopProduct: jest.fn() } ) );

const product = {
	id: 42,
	name: 'Merch',
	price: '25.00',
	sale_price: '20.00',
	status: 'draft',
};

let container;
let root;

beforeEach( () => {
	globalThis.IS_REACT_ACT_ENVIRONMENT = true;
	container = document.createElement( 'div' );
	root = createRoot( container );
	act( () => {
		root.render(
			<ProductsTab
				seller={ { id: 1 } }
				products={ [ product ] }
				onRefresh={ jest.fn() }
			/>
		);
	} );
} );

afterEach( () => {
	act( () => root.unmount() );
	delete globalThis.IS_REACT_ACT_ENVIRONMENT;
	jest.clearAllMocks();
} );

const button = ( text ) =>
	Array.from( container.querySelectorAll( 'button' ) ).find(
		( element ) => element.textContent.trim() === text
	);

const input = ( label ) =>
	Array.from( container.querySelectorAll( 'label' ) ).find(
		( element ) => element.textContent === label
	)?.control;

const editProduct = () =>
	act( () => {
		container
			.querySelector( '.dashicons-edit' )
			.closest( 'button' )
			.click();
	} );

test( 'new products start collapsed', () => {
	act( () => button( 'Add Product' ).click() );
	expect( input( 'Price' ) ).toBeTruthy();
	expect( input( 'Reduced price' ) ).toBeUndefined();
	expect( button( 'Reduce price' ).getAttribute( 'aria-expanded' ) ).toBe(
		'false'
	);

	act( () => button( 'Reduce price' ).click() );
	expect( input( 'Reduced price' ).value ).toBe( '' );
	expect( container.textContent ).toContain(
		'Buyers see the regular price crossed out.'
	);
} );

test( 'Cancel discards a removed reduced price', () => {
	editProduct();
	act( () => button( 'Remove reduced price' ).click() );
	expect( input( 'Reduced price' ) ).toBeUndefined();

	act( () => button( 'Cancel' ).click() );
	editProduct();
	expect( input( 'Reduced price' ).value ).toBe( '20.00' );
} );

test( 'editing a product with a sale starts expanded', () => {
	editProduct();

	expect( input( 'Reduced price' ).value ).toBe( '20.00' );
	expect(
		button( 'Remove reduced price' ).getAttribute( 'aria-expanded' )
	).toBe( 'true' );
} );

test( 'removing a reduced price collapses the field and saves the clearing value', async () => {
	editProduct();
	act( () => button( 'Remove reduced price' ).click() );

	expect( input( 'Reduced price' ) ).toBeUndefined();
	expect( button( 'Reduce price' ) ).toBeTruthy();

	await act( async () => button( 'Save Changes' ).click() );
	expect( updateShopProduct ).toHaveBeenCalledWith(
		42,
		expect.objectContaining( { price: 25, sale_price: 0 } )
	);
} );

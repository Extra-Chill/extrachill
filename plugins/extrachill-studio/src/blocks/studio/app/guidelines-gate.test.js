/* global describe, it, expect, jest, beforeEach, afterEach */
/**
 * External dependencies
 */
import { act } from 'react';
import { createRoot } from 'react-dom/client';
/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
/**
 * Internal dependencies
 */
import GuidelinesGate, {
	DEFAULT_GUIDELINES_URL,
	GUIDELINES_ABILITY_PATH,
} from './guidelines-gate';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

global.IS_REACT_ACT_ENVIRONMENT = true;

describe( 'Contributor guidelines gate', () => {
	let container;
	let root;

	beforeEach( () => {
		apiFetch.mockReset();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
	} );

	const renderGate = ( props ) =>
		act( () => {
			root.render( <GuidelinesGate { ...props } /> );
		} );

	const agreeButton = () =>
		Array.from( container.querySelectorAll( 'button' ) ).find( ( b ) =>
			/I agree|Saving/.test( b.textContent )
		);

	it( 'summarizes the core rules and links the guidelines docs', () => {
		renderGate( { onAcknowledged: jest.fn() } );
		expect( container.textContent ).toContain( 'Extra Chill gets coverage' );
		expect( container.textContent ).toContain( 'within a week' );
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			DEFAULT_GUIDELINES_URL
		);
		expect( container.querySelectorAll( 'button' ) ).toHaveLength( 1 );
		expect( agreeButton().className ).toContain( 'button-primary' );
	} );

	it( 'uses the server-provided guidelines URL', () => {
		renderGate( {
			guidelinesUrl: 'https://docs.example.test/guidelines/',
			onAcknowledged: jest.fn(),
		} );
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'https://docs.example.test/guidelines/'
		);
	} );

	it( 'records the acknowledgement via the ability with one click', async () => {
		apiFetch.mockResolvedValue( { acknowledged: true } );
		const onAcknowledged = jest.fn();
		renderGate( { onAcknowledged } );

		await act( async () => {
			agreeButton().click();
		} );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: GUIDELINES_ABILITY_PATH,
			method: 'POST',
			data: { input: {} },
		} );
		expect( onAcknowledged ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the gate and shows an error when saving fails', async () => {
		apiFetch.mockRejectedValue( new Error( 'nope' ) );
		const onAcknowledged = jest.fn();
		renderGate( { onAcknowledged } );

		await act( async () => {
			agreeButton().click();
		} );

		expect( onAcknowledged ).not.toHaveBeenCalled();
		expect( container.querySelector( '[role="alert"]' ) ).not.toBeNull();
		expect( agreeButton().disabled ).toBe( false );
	} );
} );

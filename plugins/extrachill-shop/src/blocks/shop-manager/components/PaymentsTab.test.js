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
import PaymentsTab from './PaymentsTab';

jest.mock(
	'@extrachill/components',
	() => ( {
		ActionRow: ( { children } ) => <div>{ children }</div>,
		InlineStatus: ( { children } ) => <div>{ children }</div>,
		Panel: ( { children } ) => <section>{ children }</section>,
	} ),
	{ virtual: true }
);

const payoutSetupDocsUrl =
	'https://docs.example.test/shop/connecting-your-payout-account';
const feesDocsUrl = 'https://docs.example.test/shop/fees-payouts-and-taxes';

let container;
let root;

beforeEach( () => {
	globalThis.IS_REACT_ACT_ENVIRONMENT = true;
	container = document.createElement( 'div' );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	delete globalThis.IS_REACT_ACT_ENVIRONMENT;
} );

const renderPayments = ( status ) => {
	act( () => {
		root.render(
			<PaymentsTab
				seller={ { type: 'venue' } }
				status={ status }
				fees={ { merch_summary: 'Merch fee' } }
				payoutSetupDocsUrl={ payoutSetupDocsUrl }
				feesDocsUrl={ feesDocsUrl }
			/>
		);
	} );
};

const payoutHelpLink = () =>
	container.querySelector(
		'a[data-ec-track="docs-help-connecting-your-payout-account"]'
	);

const feesHelpLink = () =>
	container.querySelector( 'a[data-ec-track="docs-help-fees-payouts-and-taxes"]' );

test( 'renders tracked payout setup help next to Connect payouts', () => {
	renderPayments( { connected: false, can_receive_payments: false } );

	const link = payoutHelpLink();
	expect( link.href ).toBe( payoutSetupDocsUrl );
	expect( link.textContent ).toBe( 'How does this work?' );
	expect( link.previousElementSibling.textContent ).toBe( 'Connect payouts' );
	expect( feesHelpLink().href ).toBe( feesDocsUrl );
} );

test( 'keeps the tracked fees guide visible after payout setup', () => {
	renderPayments( { connected: true, can_receive_payments: true } );

	expect( payoutHelpLink() ).toBeNull();
	expect( feesHelpLink().href ).toBe( feesDocsUrl );
	expect( feesHelpLink().textContent ).toBe( 'Fees, payouts and taxes' );
} );

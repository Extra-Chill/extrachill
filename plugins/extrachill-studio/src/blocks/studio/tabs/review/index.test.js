/* global describe, it, expect, jest, beforeEach, afterEach */
/* eslint-disable no-undef -- Homeboy's file-scoped ESLint runner does not load the Jest environment. */

/**
 * WordPress dependencies
 */
import { createElement, createRoot } from '@wordpress/element';

/**
 * External dependencies
 */
import { act } from 'react';

window.IS_REACT_ACT_ENVIRONMENT = true;

const mockApiFetch = jest.fn();

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: ( ...args ) => mockApiFetch( ...args ),
} ) );

jest.mock( '@extrachill/components', () => {
	const { createElement: element } = require( '@wordpress/element' );
	return {
		Tabs: ( { tabs, active, onChange } ) =>
			element(
				'div',
				{ role: 'tablist' },
				tabs.map( ( tab ) =>
					element(
						'button',
						{
							key: tab.id,
							type: 'button',
							role: 'tab',
							'aria-selected': active === tab.id,
							onClick: () => onChange( tab.id ),
						},
						tab.label
					)
				)
			),
	};
}, { virtual: true } );

/**
 * Internal dependencies
 */
import ReviewPane from './index';

const CLAIMS_ROUTE = '/extrachill/v1/team-claims/run';

const UNVERIFIED = "Not verified by link. Check for an Instagram DM from the band's real account, or confirm with someone who knows them.";

const artistClaim = {
	id: 7,
	status: 'pending',
	version: 3,
	claim_type: 'artist',
	team_name: 'The Fakes',
	team_url: 'https://events.example/artist/the-fakes/',
	claimant_name: 'Casey',
	claimant_email: 'casey@thefakes.example',
	evidence_url: 'https://thefakes.example/press',
	evidence_signals: { email_domain_matches_url: true, slug_in_url: false, email_on_evidence_page: true },
	created_at: '2026-11-15 12:00:00',
};

const venueClaim = {
	id: 9,
	status: 'pending',
	version: 1,
	claim_type: 'venue',
	team_name: 'The Room',
	team_url: 'https://events.example/venue/the-room/',
	claimant_name: 'Riley',
	claimant_email: 'riley@example.org',
	created_at: '2026-11-14 12:00:00',
};

let root;
let container;
let pendingClaims;

const flush = async () => {
	await act( async () => {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	} );
};

const render = async ( context ) => {
	await act( async () => {
		root.render( createElement( ReviewPane, { context } ) );
	} );
	await flush();
};

const button = ( label, scope = container ) =>
	[ ...scope.querySelectorAll( 'button' ) ].find(
		( item ) => item.textContent === label
	);

const claimRow = ( id ) =>
	container.querySelector( `[data-claim-id="${ id }"]` );

const claimCalls = ( action ) =>
	mockApiFetch.mock.calls
		.map( ( [ options ] ) => options )
		.filter(
			( options ) =>
				options.path === CLAIMS_ROUTE && options.data.action === action
		);

beforeEach( () => {
	pendingClaims = { artist: [ artistClaim ], venue: [ venueClaim ] };
	mockApiFetch.mockImplementation( ( options ) => {
		if ( options.path === CLAIMS_ROUTE && options.data.action === 'list' ) {
			return Promise.resolve( pendingClaims[ options.data.type ] );
		}
		if ( options.path === CLAIMS_ROUTE ) {
			return Promise.resolve( { status: options.data.input.decision } );
		}
		return Promise.resolve( [] );
	} );
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
	mockApiFetch.mockReset();
} );

describe( 'Studio Review pane claims queue', () => {
	it( 'renders only the queues the user can access', async () => {
		await render( { canReviewSubmissions: true, canReviewClaims: false } );
		expect( container.querySelector( '[role="tablist"]' ) ).toBeNull();
		expect( claimCalls( 'list' ) ).toHaveLength( 0 );

		await render( { canReviewSubmissions: false, canReviewClaims: true } );
		expect( container.querySelector( '[role="tablist"]' ) ).toBeNull();
		expect( container.textContent ).toContain( 'The Fakes' );
	} );

	it( 'renders nothing without either permission', async () => {
		await render( { canReviewSubmissions: false, canReviewClaims: false } );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'switches between submissions and claims', async () => {
		await render( { canReviewSubmissions: true, canReviewClaims: true } );
		expect( container.textContent ).toContain( 'No pending submissions.' );

		await act( async () => button( 'Claims' ).click() );
		await flush();

		expect( claimCalls( 'list' ).map( ( call ) => call.data ) ).toEqual( [
			{ type: 'artist', action: 'list', input: { status: 'pending' } },
			{ type: 'venue', action: 'list', input: { status: 'pending' } },
		] );
		const row = claimRow( 7 );
		expect( row.textContent ).toContain( 'artist' );
		expect( row.querySelector( 'a[href="https://events.example/artist/the-fakes/"]' ).textContent ).toBe( 'The Fakes' );
		expect( row.textContent ).toContain( 'Casey' );
		expect( row.textContent ).toContain( 'casey@thefakes.example' );
		expect( row.querySelector( 'a[href="https://thefakes.example/press"]' ) ).not.toBeNull();
		expect( row.textContent ).toContain( 'Claim #7' );
		expect( row.textContent ).toContain( 'Signals: Email domain matches URL · Claimant email appears on evidence page' );
		expect( row.textContent ).not.toContain( 'Name appears in URL' );
		expect( row.textContent ).not.toContain( UNVERIFIED );
		expect( row.textContent ).not.toContain( 'Instagram' );
		expect( row.textContent ).toContain( '2026-11-15 12:00:00' );
		expect( claimRow( 9 ).textContent ).toContain( 'None provided' );
		expect( claimRow( 9 ).textContent ).not.toContain( 'Signals' );
		expect( claimRow( 9 ).textContent ).not.toContain( 'Instagram' );
	} );

	it( 'says how to verify an artist when no signal matched or no link was given', async () => {
		const none = { ...artistClaim, evidence_signals: { slug_in_url: false, email_on_evidence_page: false } };
		const noLink = { ...none, id: 8, evidence_url: '', known_instagram_url: 'https://www.instagram.com/thefakes/' };
		pendingClaims = { artist: [ none, noLink ], venue: [] };
		await render( { canReviewClaims: true } );

		expect( claimRow( 7 ).textContent ).toContain( UNVERIFIED );
		expect( claimRow( 7 ).textContent ).not.toContain( 'Signals' );
		expect( claimRow( 7 ).textContent ).not.toContain( 'Instagram we have on file' );
		expect( claimRow( 8 ).textContent ).toContain( UNVERIFIED );
		expect( claimRow( 8 ).textContent ).toContain( 'Instagram we have on file: https://www.instagram.com/thefakes/' );
		expect( claimRow( 8 ).querySelector( 'a[href="https://www.instagram.com/thefakes/"]' ) ).not.toBeNull();
	} );

	it( 'opens the claims queue on a deep-linked claim and marks it', async () => {
		await render( { canReviewSubmissions: true, canReviewClaims: true, focusClaimId: 9 } );

		expect( claimRow( 9 ).getAttribute( 'aria-current' ) ).toBe( 'true' );
		expect( claimRow( 9 ).textContent ).toContain( 'Linked claim' );
		expect( claimRow( 7 ).getAttribute( 'aria-current' ) ).toBeNull();
	} );

	it( 'approves with the expected version and refreshes the list', async () => {
		await render( { canReviewClaims: true } );
		pendingClaims = { artist: [], venue: [ venueClaim ] };

		await act( async () => button( 'Approve', claimRow( 7 ) ).click() );
		await flush();

		expect( claimCalls( 'review' ).map( ( call ) => call.data ) ).toEqual( [
			{
				type: 'artist',
				action: 'review',
				input: { claim_id: 7, decision: 'approved', expected_version: 3 },
			},
		] );
		expect( claimCalls( 'list' ) ).toHaveLength( 4 );
		expect( claimRow( 7 ) ).toBeNull();
		expect( container.querySelector( '.notice.notice-success' ).textContent ).toContain( 'Approved the claim on The Fakes.' );
	} );

	it( 'rejects with a reason', async () => {
		await render( { canReviewClaims: true } );

		await act( async () => button( 'Reject', claimRow( 9 ) ).click() );
		const textarea = claimRow( 9 ).querySelector( 'textarea' );
		const setValue = Object.getOwnPropertyDescriptor( HTMLTextAreaElement.prototype, 'value' ).set;
		act( () => {
			setValue.call( textarea, '  No proof of ownership. ' );
			textarea.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );
		await act( async () => button( 'Confirm rejection', claimRow( 9 ) ).click() );
		await flush();

		expect( claimCalls( 'review' )[ 0 ].data ).toEqual( {
			type: 'venue',
			action: 'review',
			input: {
				claim_id: 9,
				decision: 'rejected',
				expected_version: 1,
				reason: 'No proof of ownership.',
			},
		} );
	} );

	it( 'shows errors in a notice and refreshes after a version conflict', async () => {
		await render( { canReviewClaims: true } );
		mockApiFetch.mockImplementationOnce( () =>
			Promise.reject( { message: 'Stale.', data: { status: 409 } } )
		);

		await act( async () => button( 'Approve', claimRow( 7 ) ).click() );
		await flush();

		const notice = container.querySelector( '.notice.notice-error' );
		expect( notice.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( notice.textContent ).toContain( 'This claim changed since it loaded.' );
		expect( claimCalls( 'list' ) ).toHaveLength( 4 );

		mockApiFetch.mockImplementationOnce( () =>
			Promise.reject( { message: 'You are not authorized.', data: { status: 403 } } )
		);
		await act( async () => button( 'Approve', claimRow( 7 ) ).click() );
		await flush();
		expect( container.querySelector( '.notice.notice-error' ).textContent ).toContain( 'You are not authorized.' );
	} );
} );

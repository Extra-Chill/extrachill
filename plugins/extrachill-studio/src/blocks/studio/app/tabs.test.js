/* global describe, it, expect */
/**
 * Internal dependencies
 */
import { getFocusClaimId, getInitialStudioTab, getStudioTabs } from './tabs';

const ids = ( tabs ) => tabs.map( ( tab ) => tab.id );

describe( 'Studio tabs', () => {
	it( 'shows Review when either review permission is granted', () => {
		expect( ids( getStudioTabs() ) ).not.toContain( 'review' );
		expect( ids( getStudioTabs( { canReviewSubmissions: true } ) ) ).toContain( 'review' );
		expect( ids( getStudioTabs( { canReviewClaims: true } ) ) ).toContain( 'review' );
		expect( ids( getStudioTabs( { canReviewSubmissions: true, canReviewClaims: true } ) ).filter( ( id ) => id === 'review' ) ).toHaveLength( 1 );
	} );

	it( 'opens the ?tab= tab only when it is available', () => {
		const tabs = getStudioTabs( { canReviewClaims: true } );
		expect( getInitialStudioTab( tabs, '?tab=review&claim=12' ) ).toBe( 'review' );
		expect( getInitialStudioTab( getStudioTabs(), '?tab=review' ) ).toBe( 'compose' );
		expect( getInitialStudioTab( tabs, '?tab=nope' ) ).toBe( 'compose' );
		expect( getInitialStudioTab( tabs, '' ) ).toBe( 'compose' );
	} );

	it( 'reads a positive claim deep-link id', () => {
		expect( getFocusClaimId( '?tab=review&claim=12' ) ).toBe( 12 );
		expect( getFocusClaimId( '?claim=0' ) ).toBe( 0 );
		expect( getFocusClaimId( '?claim=abc' ) ).toBe( 0 );
		expect( getFocusClaimId( '' ) ).toBe( 0 );
	} );
} );

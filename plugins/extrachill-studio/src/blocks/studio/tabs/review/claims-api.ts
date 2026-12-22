/**
 * Team claim ability calls for the Studio Review pane.
 *
 * Claims are owned by the artist and events sites. Studio posts every call to
 * the `extrachill/v1/team-claims/run` bridge in extrachill-api, which forwards to the
 * owner site's `/wp-abilities/v1` run endpoint for the matching
 * `list-*-claims` / `review-*-claim` ability under the current user.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

export type ClaimType = 'artist' | 'venue';

export const CLAIM_TYPES: ClaimType[] = [ 'artist', 'venue' ];

export type ClaimDecision = 'approved' | 'rejected';

export interface ClaimRow {
	id: number;
	type: ClaimType;
	status: string;
	version: number;
	claim_type?: string;
	team_name?: string;
	team_url?: string;
	claimant_name?: string;
	claimant_email?: string;
	evidence_url?: string;
	evidence_signals?: Record< string, boolean >;
	/** Artist claims only: from a source other than the claimant. */
	known_instagram_url?: string;
	created_at?: string;
	review_reason?: string;
}

export interface ClaimError {
	status: number;
	message: string;
}

type RawClaim = Omit< ClaimRow, 'type' >;

const runClaimAbility = < T, >(
	type: ClaimType,
	action: 'list' | 'review',
	input: Record< string, unknown >
): Promise< T > =>
	apiFetch( {
		path: '/extrachill/v1/team-claims/run',
		method: 'POST',
		data: { type, action, input },
	} );

/**
 * List pending claims of every type, newest first.
 */
export const listPendingClaims = async (): Promise< ClaimRow[] > => {
	const lists = await Promise.all(
		CLAIM_TYPES.map( async ( type ) => {
			const rows = await runClaimAbility< RawClaim[] >( type, 'list', {
				status: 'pending',
			} );
			return ( Array.isArray( rows ) ? rows : [] ).map(
				( row ): ClaimRow => ( { ...row, type } )
			);
		} )
	);
	return lists
		.flat()
		.sort( ( a, b ) =>
			( b.created_at || '' ).localeCompare( a.created_at || '' )
		);
};

/**
 * Approve or reject one claim at the version the reviewer saw.
 *
 * @param claim    The claim row being decided.
 * @param decision Approve or reject.
 * @param reason   Optional reason, stored on the claim and emailed on rejection.
 */
export const reviewClaim = (
	claim: ClaimRow,
	decision: ClaimDecision,
	reason = ''
): Promise< unknown > => {
	const input: Record< string, unknown > = {
		claim_id: claim.id,
		decision,
		expected_version: claim.version,
	};
	if ( reason.trim() ) {
		input.reason = reason.trim();
	}
	return runClaimAbility( claim.type, 'review', input );
};

/**
 * Normalize an apiFetch rejection.
 *
 * @param error    The thrown value.
 * @param fallback Message when the error carries none.
 */
export const claimError = ( error: unknown, fallback: string ): ClaimError => {
	const value = ( error || {} ) as {
		message?: string;
		data?: { status?: number };
	};
	return {
		status: Number( value.data?.status || 0 ),
		message: value.message || fallback,
	};
};

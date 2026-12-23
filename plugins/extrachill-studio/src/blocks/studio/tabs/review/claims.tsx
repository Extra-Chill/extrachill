/**
 * External dependencies
 */
import type { ReactElement } from 'react';

/**
 * WordPress dependencies
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	claimError,
	listPendingClaims,
	reviewClaim,
	type ClaimDecision,
	type ClaimRow,
} from './claims-api';

type NoticeTone = 'error' | 'info' | 'success';

interface Notice {
	tone: NoticeTone;
	message: string;
}

const SIGNAL_LABELS: Record< string, string > = {
	email_domain_matches_url: __( 'Email domain matches URL', 'extrachill-studio' ),
	url_matches_known_link: __( 'URL matches a known link', 'extrachill-studio' ),
	slug_in_url: __( 'Name appears in URL', 'extrachill-studio' ),
	email_on_evidence_page: __( 'Claimant email appears on evidence page', 'extrachill-studio' ),
};

const typeLabel = ( claim: ClaimRow ): string =>
	claim.claim_type || claim.type;

// The signals that matched, or how to verify the artist when none did.
const signalText = ( signals: ClaimRow[ 'evidence_signals' ] ): string => {
	const matched = Object.entries( signals || {} )
		.filter( ( [ , passed ] ) => passed )
		.map( ( [ key ] ) => SIGNAL_LABELS[ key ] || key );
	return matched.length
		? sprintf(
				/* translators: %s: list of matched signals. */
				__( 'Signals: %s', 'extrachill-studio' ),
				matched.join( ' · ' )
		  )
		: __(
				"Not verified by link. Check for an Instagram DM from the band's real account, or confirm with someone who knows them.",
				'extrachill-studio'
		  );
};

interface ClaimsQueueProps {
	focusClaimId?: number;
}

export default function ClaimsQueue( {
	focusClaimId = 0,
}: ClaimsQueueProps ): ReactElement {
	const [ claims, setClaims ] = useState< ClaimRow[] >( [] );
	const [ loading, setLoading ] = useState( true );
	const [ notice, setNotice ] = useState< Notice | null >( null );
	const [ busyId, setBusyId ] = useState( 0 );
	const [ rejectingId, setRejectingId ] = useState( 0 );
	const [ reason, setReason ] = useState( '' );

	const refresh = useCallback( async (): Promise< void > => {
		setLoading( true );
		try {
			setClaims( await listPendingClaims() );
		} catch ( error ) {
			setNotice( {
				tone: 'error',
				message: claimError(
					error,
					__( 'Unable to load claims.', 'extrachill-studio' )
				).message,
			} );
		} finally {
			setLoading( false );
		}
	}, [] );

	useEffect( () => {
		void refresh();
	}, [ refresh ] );

	const decide = async (
		claim: ClaimRow,
		decision: ClaimDecision,
		decisionReason = ''
	): Promise< void > => {
		setBusyId( claim.id );
		setNotice( {
			tone: 'info',
			message: __( 'Saving decision…', 'extrachill-studio' ),
		} );
		try {
			await reviewClaim( claim, decision, decisionReason );
			setNotice( {
				tone: 'success',
				message:
					decision === 'approved'
						? sprintf(
								/* translators: %s: claimed artist or venue name. */
								__( 'Approved the claim on %s.', 'extrachill-studio' ),
								claim.team_name || `#${ claim.id }`
						  )
						: sprintf(
								/* translators: %s: claimed artist or venue name. */
								__( 'Rejected the claim on %s.', 'extrachill-studio' ),
								claim.team_name || `#${ claim.id }`
						  ),
			} );
			setRejectingId( 0 );
			setReason( '' );
		} catch ( error ) {
			const details = claimError(
				error,
				__( 'Unable to save the decision.', 'extrachill-studio' )
			);
			setNotice( {
				tone: 'error',
				message:
					details.status === 409
						? __(
								'This claim changed since it loaded. The list has been refreshed.',
								'extrachill-studio'
						  )
						: details.message,
			} );
		} finally {
			setBusyId( 0 );
		}
		await refresh();
	};

	let body: ReactElement;
	if ( loading && ! claims.length ) {
		body = <p role="status">{ __( 'Loading…', 'extrachill-studio' ) }</p>;
	} else if ( ! claims.length ) {
		body = <p>{ __( 'No pending claims.', 'extrachill-studio' ) }</p>;
	} else {
		body = (
			<ul>
				{ claims.map( ( claim ) => {
					const focused = claim.id === focusClaimId;
					const busy = busyId === claim.id;
					return (
						<li
							key={ `${ claim.type }-${ claim.id }` }
							className="ec-surface-card ec-card-padding"
							aria-current={ focused ? 'true' : undefined }
							data-claim-id={ claim.id }
						>
							<p>
								<strong>{ typeLabel( claim ) }</strong>
								{ ' · ' }
								{ claim.team_url ? (
									<a href={ claim.team_url }>
										{ claim.team_name || `#${ claim.id }` }
									</a>
								) : (
									claim.team_name || `#${ claim.id }`
								) }
								{ ' · ' }
								{ sprintf(
									/* translators: %d: claim number. */
									__( 'Claim #%d', 'extrachill-studio' ),
									claim.id
								) }
								{ focused && (
									<>
										{ ' · ' }
										{ __( 'Linked claim', 'extrachill-studio' ) }
									</>
								) }
							</p>
							<p>
								{ claim.claimant_name || __( 'Unknown claimant', 'extrachill-studio' ) }
								{ claim.claimant_email && (
									<>
										{ ' · ' }
										<a href={ `mailto:${ claim.claimant_email }` }>
											{ claim.claimant_email }
										</a>
									</>
								) }
							</p>
							<p>
								{ __( 'Evidence:', 'extrachill-studio' ) }{ ' ' }
								{ claim.evidence_url ? (
									<a
										href={ claim.evidence_url }
										rel="noopener noreferrer nofollow"
										target="_blank"
									>
										{ claim.evidence_url }
									</a>
								) : (
									__( 'None provided', 'extrachill-studio' )
								) }
							</p>
							{ claim.type === 'artist' && (
								<p>{ signalText( claim.evidence_signals ) }</p>
							) }
							{ claim.type === 'artist' && claim.known_instagram_url && (
								<p>
									{ __( 'Instagram we have on file:', 'extrachill-studio' ) }{ ' ' }
									<a
										href={ claim.known_instagram_url }
										rel="noopener noreferrer nofollow"
										target="_blank"
									>
										{ claim.known_instagram_url }
									</a>
								</p>
							) }
							<p>
								{ __( 'Submitted:', 'extrachill-studio' ) }{ ' ' }
								{ claim.created_at || '—' }
							</p>
							{ rejectingId === claim.id ? (
								<form
									className="ec-form-stack"
									onSubmit={ ( event ) => {
										event.preventDefault();
										void decide( claim, 'rejected', reason );
									} }
								>
									<label htmlFor={ `ec-claim-reason-${ claim.id }` }>
										{ __( 'Reason (sent to the claimant)', 'extrachill-studio' ) }
									</label>
									<textarea
										id={ `ec-claim-reason-${ claim.id }` }
										maxLength={ 1000 }
										value={ reason }
										onChange={ ( event ) => setReason( event.target.value ) }
									/>
									<div className="ec-button-row">
										<button
											type="submit"
											className="button-danger button-small"
											disabled={ busy }
										>
											{ __( 'Confirm rejection', 'extrachill-studio' ) }
										</button>
										<button
											type="button"
											className="button-secondary button-small"
											disabled={ busy }
											onClick={ () => {
												setRejectingId( 0 );
												setReason( '' );
											} }
										>
											{ __( 'Cancel', 'extrachill-studio' ) }
										</button>
									</div>
								</form>
							) : (
								<div className="ec-button-row">
									<button
										type="button"
										className="button-success button-small"
										disabled={ busy }
										onClick={ () => void decide( claim, 'approved' ) }
									>
										{ __( 'Approve', 'extrachill-studio' ) }
									</button>
									<button
										type="button"
										className="button-danger button-small"
										disabled={ busy }
										onClick={ () => {
											setRejectingId( claim.id );
											setReason( '' );
										} }
									>
										{ __( 'Reject', 'extrachill-studio' ) }
									</button>
								</div>
							) }
						</li>
					);
				} ) }
			</ul>
		);
	}

	return (
		<section aria-label={ __( 'Review claims', 'extrachill-studio' ) }>
			{ notice && (
				<div
					className={ `notice notice-${ notice.tone }` }
					role={ notice.tone === 'error' ? 'alert' : 'status' }
				>
					<p>{ notice.message }</p>
				</div>
			) }
			{ body }
		</section>
	);
}

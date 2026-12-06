/**
 * External dependencies
 */
import type { ReactElement } from 'react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const GUIDELINES_ABILITY_PATH =
	'/wp-abilities/v1/abilities/extrachill/acknowledge-contributor-guidelines/run';

export const DEFAULT_GUIDELINES_URL =
	'https://docs.extrachill.com/studio/contributor-guidelines/';

/**
 * Record the current user's acknowledgement through the Studio ability.
 */
export const acknowledgeGuidelines = (): Promise< unknown > =>
	apiFetch( {
		path: GUIDELINES_ABILITY_PATH,
		method: 'POST',
		data: { input: {} },
	} );

interface GuidelinesGateProps {
	guidelinesUrl?: string;
	onAcknowledged: () => void;
}

/**
 * One-screen, one-click contributor guidelines acknowledgement.
 *
 * @param {GuidelinesGateProps} props Gate props.
 */
export default function GuidelinesGate( {
	guidelinesUrl,
	onAcknowledged,
}: GuidelinesGateProps ): ReactElement {
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	const agree = async (): Promise< void > => {
		setSaving( true );
		setError( '' );
		try {
			await acknowledgeGuidelines();
			onAcknowledged();
		} catch {
			setError(
				__(
					'Could not save your agreement. Please try again.',
					'extrachill-studio'
				)
			);
			setSaving( false );
		}
	};

	return (
		<section
			className="ec-surface-card ec-card-padding"
			aria-label={ __( 'Contributor guidelines', 'extrachill-studio' ) }
		>
			<h2>{ __( 'Before you start', 'extrachill-studio' ) }</h2>
			<p>
				{ __(
					'Studio is for Extra Chill contributors. By using it, you agree to the contributor guidelines:',
					'extrachill-studio'
				) }
			</p>
			<ul>
				<li>
					{ __(
						'If you get in on the Extra Chill name (press passes, guest lists, interviews, free music or merch), Extra Chill gets coverage.',
						'extrachill-studio'
					) }
				</li>
				<li>
					{ __(
						'Submit at least one real paragraph through Studio within a week.',
						'extrachill-studio'
					) }
				</li>
			</ul>
			<p>
				<a
					href={ guidelinesUrl || DEFAULT_GUIDELINES_URL }
					target="_blank"
					rel="noreferrer"
				>
					{ __(
						'Read the full contributor guidelines',
						'extrachill-studio'
					) }
				</a>
			</p>
			{ error && (
				<p className="notice notice-error" role="alert">
					{ error }
				</p>
			) }
			<button
				type="button"
				className="button-primary button-medium"
				onClick={ () => void agree() }
				disabled={ saving }
			>
				{ saving
					? __( 'Saving…', 'extrachill-studio' )
					: __( 'I agree', 'extrachill-studio' ) }
			</button>
		</section>
	);
}

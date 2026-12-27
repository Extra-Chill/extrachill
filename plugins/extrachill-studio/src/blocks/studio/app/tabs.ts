/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
/**
 * Internal dependencies
 */
import type { StudioTab } from '../types/studio';

/**
 * Options controlling which Studio tabs are available to the current user.
 */
export interface StudioTabOptions {
	/**
	 * Whether the user may access the shared brand social accounts. When
	 * false, the Socials tab is dropped from the tab list. Defaults to true
	 * so unconfigured callers see the full surface.
	 */
	canBrandSocials?: boolean;
	canReviewSubmissions?: boolean;
	canReviewClaims?: boolean;
}

/**
 * Resolve the tab to open first from a `?tab=` query value, falling back to
 * the first available tab when the value is missing or not accessible.
 *
 * @param tabs   Tabs available to the current user.
 * @param search The location query string.
 */
export const getInitialStudioTab = (
	tabs: StudioTab[],
	search: string
): string => {
	const requested = new URLSearchParams( search ).get( 'tab' );
	const match = tabs.find( ( tab ) => tab.id === requested );
	return match?.id || tabs[ 0 ]?.id || 'compose';
};

/**
 * Read a positive `?claim=` deep-link ID, or 0.
 *
 * @param search The location query string.
 */
export const getFocusClaimId = ( search: string ): number => {
	const id = Number.parseInt( new URLSearchParams( search ).get( 'claim' ) || '', 10 );
	return Number.isInteger( id ) && id > 0 ? id : 0;
};

export const getStudioTabs = (
	options: StudioTabOptions = {}
): StudioTab[] => {
	const {
		canBrandSocials = true,
		canReviewSubmissions = false,
		canReviewClaims = false,
	} = options;

	const tabs: StudioTab[] = [
		{
			id: 'compose',
			pane: 'compose',
			label: __( 'Blog', 'extrachill-studio' ),
			preview: __(
				'Draft and submit blog posts using the block editor.',
				'extrachill-studio'
			),
		},
		{
			id: 'my-articles',
			pane: 'my-articles',
			label: __( 'My Articles', 'extrachill-studio' ),
			preview: __( 'Check article status and views.', 'extrachill-studio' ),
		},
		{
			id: 'socials',
			pane: 'socials',
			label: __( 'Socials', 'extrachill-studio' ),
			preview: __(
				'Publish and manage posts across social platforms.',
				'extrachill-studio'
			),
		},
		{
			id: 'transcribe',
			pane: 'transcribe',
			label: __( 'Transcribe', 'extrachill-studio' ),
			preview: __(
				'Transcribe audio with Whisper.',
				'extrachill-studio'
			),
		},
		{
			id: 'qr-codes',
			pane: 'qr-codes',
			label: __( 'QR Codes', 'extrachill-studio' ),
			preview: __(
				'Generate downloadable QR codes for any URL.',
				'extrachill-studio'
			),
		},
		{
			// Visible to ALL team members — no extra feature gate. The server
			// only emits Studio markup to team/admins, so the tab (and the
			// team-readable analytics behind it) is inherently private.
			id: 'network',
			pane: 'network',
			label: __( 'Network', 'extrachill-studio' ),
			preview: __(
				'Platform health — traffic, growth, retention, and conversion.',
				'extrachill-studio'
			),
		},
	];

	if ( canReviewSubmissions || canReviewClaims ) {
		tabs.push( {
			id: 'review',
			pane: 'review',
			label: __( 'Review', 'extrachill-studio' ),
			preview: __(
				'Read pending article submissions and review artist and venue claims.',
				'extrachill-studio'
			),
		} );
	}

	return tabs.filter( ( tab ) => tab.id !== 'socials' || canBrandSocials );
};

/**
 * Shared types for the Studio block.
 */

export interface StudioContext {
	userName: string;
	siteName: string;
	siteUrl: string;
	restNonce: string;
	socialsApiBase: string;
	headline: string;
	description: string;
	/** Allowed social platform slugs. Empty array = show all. */
	socialPlatforms: string[];
	/** Whether the user may access the shared brand social accounts. */
	canBrandSocials: boolean;
	canReviewSubmissions?: boolean;
	/** Whether the user acknowledged the current contributor guidelines. */
	guidelinesAcknowledged?: boolean;
	/** Public docs URL for the contributor guidelines. */
	guidelinesUrl?: string;
	/** Whether the user holds review_team_claims (artist/venue claims queue). */
	canReviewClaims?: boolean;
	/** Claim ID from a `?claim=` deep link, highlighted in the claims queue. */
	focusClaimId?: number;
	networkSites: StudioSite[];
}

export interface StudioSite {
	id: number;
	name: string;
	url: string;
	host: string;
}

export interface StudioTab {
	id: string;
	pane: string;
	label: string;
	preview: string;
}

export interface StudioPaneProps {
	context: StudioContext;
}

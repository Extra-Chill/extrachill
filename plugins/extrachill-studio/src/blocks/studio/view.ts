/**
 * WordPress dependencies
 */
import { createElement, useState } from '@wordpress/element';
/**
 * External dependencies
 */
import type { ComponentType, ReactElement } from 'react';
import {
	BlockShell,
	BlockShellHeader,
	BlockShellInner,
	ResponsiveTabs,
} from '@extrachill/components';
import '@extrachill/components/styles/components.scss';

/**
 * Internal dependencies
 */
import { mountComponent } from './app/mount';
import { getFocusClaimId, getInitialStudioTab, getStudioTabs } from './app/tabs';
import GuidelinesGate from './app/guidelines-gate';
import type { StudioContext, StudioPaneProps } from './types/studio';
import ComposePane from './tabs/compose';
import MyArticlesPane from './tabs/my-articles';
import NetworkPane from './tabs/network';
import ReviewPane from './tabs/review';
import QrCodesPane from './tabs/qr-codes';
import SocialsPane from './tabs/socials';
import TranscribePane from './tabs/transcribe';

const ROOT_SELECTOR = '[data-ec-studio-root]';

const STUDIO_PANES: Record< string, ComponentType< StudioPaneProps > > = {
	compose: ComposePane,
	'my-articles': MyArticlesPane,
	network: NetworkPane,
	review: ReviewPane,
	'qr-codes': QrCodesPane,
	socials: SocialsPane,
	transcribe: TranscribePane,
};

const StudioApp = ( { context }: { context: StudioContext } ): ReactElement => {
	const tabs = getStudioTabs( {
		canBrandSocials: context.canBrandSocials,
		canReviewSubmissions: context.canReviewSubmissions,
		canReviewClaims: context.canReviewClaims,
	} );
	// Open the requested tab from a deep link when the user can see it.
	const [ activeTab, setActiveTab ] = useState( () =>
		getInitialStudioTab( tabs, window.location.search )
	);
	const [ acknowledged, setAcknowledged ] = useState(
		context.guidelinesAcknowledged !== false
	);
	const renderPanel = ( id: string ): ReactElement => {
		const ActivePane = STUDIO_PANES[ id ] || ComposePane;
		return createElement( ActivePane, { context } );
	};

	return createElement( BlockShell, {
		children: createElement( BlockShellInner, {
			maxWidth: 'wide',
			children: [
				createElement( BlockShellHeader, {
					key: 'header',
					title: context.headline || 'Studio',
					description: context.description,
				} ),
				acknowledged ? createElement( ResponsiveTabs, {
					key: 'tabs',
					tabs,
					active: activeTab,
					onChange: setActiveTab,
					renderPanel,
					showDesktopTabs: true,
					// Broadcast the active Studio tab into the shared
					// client-context registry so Roadie's chat knows
					// which tab the team member is on. Generic — handled
					// entirely by ResponsiveTabs; Studio just names the
					// surface. The Compose pane layers its richer
					// draft-specific context on top at higher priority.
					contextSurface: 'studio',
				} ) : createElement( GuidelinesGate, {
					key: 'guidelines',
					guidelinesUrl: context.guidelinesUrl,
					onAcknowledged: () => setAcknowledged( true ),
				} ),
			],
		} ),
	} );
};

const initRoot = ( root: HTMLElement ): void => {
	if ( ! root || root.dataset.ecStudioMounted === 'true' ) {
		return;
	}

	root.dataset.ecStudioMounted = 'true';

	let socialPlatforms: string[] = [];
	let networkSites: StudioContext[ 'networkSites' ] = [];
	try {
		socialPlatforms = JSON.parse( root.dataset.socialPlatforms || '[]' );
	} catch {
		socialPlatforms = [];
	}
	try {
		networkSites = JSON.parse( root.dataset.networkSites || '[]' );
	} catch {
		networkSites = [];
	}

	const context: StudioContext = {
		userName: root.dataset.userName || '',
		siteName: root.dataset.siteName || '',
		siteUrl: root.dataset.siteUrl || '',
		restNonce: root.dataset.restNonce || '',
		socialsApiBase: root.dataset.socialsApiBase || '',
		headline: root.dataset.headline || '',
		description: root.dataset.description || '',
		socialPlatforms,
		canBrandSocials: root.dataset.canBrandSocials === 'true',
		canReviewSubmissions: root.dataset.canReviewSubmissions === 'true',
		guidelinesAcknowledged: root.dataset.guidelinesAcknowledged !== 'false',
		guidelinesUrl: root.dataset.guidelinesUrl || '',
		canReviewClaims: root.dataset.canReviewClaims === 'true',
		focusClaimId: getFocusClaimId( window.location.search ),
		networkSites,
	};

	const appMount = root.querySelector< HTMLElement >(
		'[data-ec-studio-app]'
	);
	mountComponent( appMount, createElement( StudioApp, { context } ) );
};

const init = (): void => {
	document
		.querySelectorAll< HTMLElement >( ROOT_SELECTOR )
		.forEach( initRoot );
};

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}

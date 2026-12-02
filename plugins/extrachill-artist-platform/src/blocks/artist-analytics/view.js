/**
 * Artist Analytics Block - Frontend Entry
 *
 * Mounts the React analytics app when the block is rendered on the frontend.
 */

/**
 * WordPress dependencies
 */
import apiFetch, {
	createRootURLMiddleware,
	createNonceMiddleware,
} from '@wordpress/api-fetch';
import { createRoot } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';
/**
 * Internal dependencies
 */
import { AnalyticsProvider } from './context/AnalyticsContext';
import Analytics from './components/Analytics';

// Configure apiFetch with REST root and nonce from localized config
const config = window.ecArtistAnalyticsConfig || {};
if ( config.restUrl ) {
	apiFetch.use( createRootURLMiddleware( config.restUrl ) );
}
if ( config.nonce ) {
	apiFetch.use( createNonceMiddleware( config.nonce ) );
}

const pageConfig = window.ecLinkPageAnalyticsConfig;

async function getPageAnalytics( linkPageId, range ) {
	const headers = {};
	if ( pageConfig.tokenUrl ) {
		const response = await fetch( pageConfig.tokenUrl, {
			headers: { 'X-EC-Link-Session': '1' },
			cache: 'no-store',
		} );
		if ( ! response.ok ) {
			throw new Error(
				'Your session has ended. Reload the page to sign in.'
			);
		}
		const { token } = await response.json();
		headers.Authorization = `Bearer ${ token }`;
	} else if ( pageConfig.nonce ) {
		headers[ 'X-WP-Nonce' ] = pageConfig.nonce;
	}
	const input = {
		link_page_id: linkPageId,
		...( typeof range === 'number' ? { date_range: range } : range ),
	};
	const response = await fetch(
		addQueryArgs( pageConfig.endpoint, { input } ),
		{
			headers,
			credentials: pageConfig.tokenUrl ? 'omit' : 'same-origin',
			cache: 'no-store',
		}
	);
	const data = await response.json();
	if ( ! response.ok ) {
		throw new Error( data.message || 'Failed to load analytics' );
	}
	return data;
}

window.addEventListener( 'DOMContentLoaded', () => {
	const pageContainer = document.getElementById(
		'ec-link-page-analytics-root'
	);
	if ( pageContainer && pageConfig?.linkPageId ) {
		createRoot( pageContainer ).render(
			<AnalyticsProvider>
				<Analytics
					page={ pageConfig }
					loadPageAnalytics={ getPageAnalytics }
				/>
			</AnalyticsProvider>
		);
	}

	const container = document.getElementById( 'ec-artist-analytics-root' );

	if ( ! container ) {
		return;
	}

	const artistId = parseInt( container.dataset.artistId, 10 ) || 0;

	const root = createRoot( container );
	root.render(
		<AnalyticsProvider initialArtistId={ artistId }>
			<Analytics />
		</AnalyticsProvider>
	);
} );

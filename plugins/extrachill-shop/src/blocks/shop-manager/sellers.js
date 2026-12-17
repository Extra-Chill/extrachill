/**
 * Seller reference helpers.
 */

export const SELLER_TYPE_LABELS = {
	artist: 'Artist',
	venue: 'Venue',
	promoter: 'Promoter',
};

export const SELLER_HOME_LABELS = {
	artist: 'Manage Artist',
	venue: 'Venue Settings',
	promoter: 'Promoter Settings',
};

export const sellerHomeLabel = ( seller ) =>
	SELLER_HOME_LABELS[ seller?.type ] || 'Back';

export const sellerKey = ( seller ) =>
	seller ? `${ seller.type }:${ Number( seller.id ) }` : '';

export const sellerLabel = ( seller ) => {
	const type = SELLER_TYPE_LABELS[ seller?.type ] || seller?.type || '';
	const name = seller?.name || `#${ seller?.id }`;
	return `${ name } (${ type })`;
};

export const initialShopTab = ( { search, hash } ) => {
	const tabs = [ 'products', 'orders', 'shipping', 'payments' ];
	const queryTab = new URLSearchParams( search ).get( 'tab' );
	const hashTab = hash.slice( 1 );
	return (
		[ queryTab, hashTab ].find( ( tab ) => tabs.includes( tab ) ) ||
		'products'
	);
};

export const sellerUrl = ( pageUrl, seller ) => {
	const url = new URL(
		pageUrl || window.location.href,
		window.location.href
	);
	url.searchParams.set( 'seller', sellerKey( seller ) );
	return url.toString();
};

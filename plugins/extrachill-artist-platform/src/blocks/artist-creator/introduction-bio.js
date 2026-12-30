const escapeText = ( text ) =>
	text
		.replaceAll( '&', '&amp;' )
		.replaceAll( '<', '&lt;' )
		.replaceAll( '>', '&gt;' )
		.replaceAll( '"', '&quot;' );

// Keep confirmed links on the profile without provisioning a Link Page.
export const introductionBio = ( bio, links ) => {
	const urls = links
		.split( '\n' )
		.map( ( url ) => url.trim() )
		.filter( Boolean );
	const anchors = [ ...new Set( urls ) ].map( ( url ) => {
		if ( ! /^https?:\/\//i.test( url ) ) {
			throw new Error( 'Use full https:// or http:// links.' );
		}
		const href = escapeText( new URL( url ).href );
		return `<a href="${ href }">${ href }</a>`;
	} );
	return [ escapeText( bio.trim() ), anchors.join( '\n' ) ]
		.filter( Boolean )
		.join( '\n\n' );
};

/**
 * Build the same taxonomy badge classes as the PHP theme for Events blocks.
 *
 * @param {string} taxonomy Taxonomy slug.
 * @param {string} slug     Raw term slug.
 * @return {string} Space-separated badge classes.
 */
/* eslint-disable no-bitwise -- CRC32B uses bitwise operations to match PHP. */
export function taxonomyBadgeClasses( taxonomy, slug ) {
	const base = `taxonomy-badge ${ taxonomy }-badge`;
	if ( ! slug ) {
		return base;
	}

	// CRC32B of taxonomy:slug, modulo 16. Match the theme's PHP helper.
	let crc = -1;
	for ( const byte of new TextEncoder().encode(
		`${ taxonomy }:${ slug }`
	) ) {
		crc ^= byte;
		for ( let bit = 0; bit < 8; bit++ ) {
			crc = ( crc >>> 1 ) ^ ( crc & 1 ? 0xedb88320 : 0 );
		}
	}

	// Like WordPress sanitize_html_class(), remove %xx escapes, then strip
	// anything other than ASCII letters, digits, underscores and hyphens.
	const classSlug = slug
		.replace( /%[a-f\d]{2}/gi, '' )
		.replace( /[^\w-]/g, '' );
	const termClass = `${ taxonomy }-${ classSlug }${ taxonomy === 'category' ? '-badge' : '' }`;
	return `${ base } ${ termClass } badge-palette-${ ~crc & 15 }`;
}

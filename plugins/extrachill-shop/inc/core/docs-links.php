<?php
/**
 * Links from Shop screens to their Extra Chill docs pages.
 *
 * @package ExtraChillShop
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL of a Shop doc on the docs site.
 *
 * @param string $slug Doc page slug under the Shop section.
 * @return string
 */
function extrachill_shop_docs_url( string $slug ): string {
	$base = function_exists( 'ec_get_site_url' ) ? ec_get_site_url( 'docs' ) : '';
	if ( ! is_string( $base ) || '' === $base ) {
		$base = 'https://docs.extrachill.com';
	}

	return untrailingslashit( $base ) . '/shop/' . trim( sanitize_title( $slug ), '/' );
}

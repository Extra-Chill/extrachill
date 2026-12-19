<?php
/**
 * Links from Events screens to their Extra Chill docs pages.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL of a doc on the Extra Chill docs site.
 *
 * @param string $slug    Doc page slug.
 * @param string $section Docs section slug.
 * @return string
 */
function extrachill_events_docs_url( string $slug, string $section = 'events-calendar' ): string {
	$base = ec_get_site_url( 'docs' );
	if ( ! is_string( $base ) || '' === $base ) {
		$base = 'https://docs.extrachill.com';
	}

	return untrailingslashit( $base ) . '/' . sanitize_title( $section ) . '/' . trim( sanitize_title( $slug ), '/' );
}

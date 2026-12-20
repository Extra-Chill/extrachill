<?php
/**
 * Network font preloads.
 *
 * Overrides the theme's `extrachill_preload_fonts` list on every site with the
 * two brand faces used above the fold.
 *
 * @package ExtraChill\Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'extrachill_preload_fonts', 'extrachill_network_preload_fonts' );

function extrachill_network_preload_fonts( $fonts ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter contract; the incoming value is intentionally overridden.
	return array(
		array(
			'url'  => get_template_directory_uri() . '/assets/fonts/WilcoLoftSans-Treble.woff2',
			'as'   => 'font',
			'type' => 'font/woff2',
		),
		array(
			'url'  => get_template_directory_uri() . '/assets/fonts/Lobster2.woff2',
			'as'   => 'font',
			'type' => 'font/woff2',
		),
	);
}

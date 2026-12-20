<?php
/**
 * Festival Wire Post Meta
 *
 * Hides author name from Festival Wire post meta display.
 * Filters extrachill_post_meta_parts to remove 'author' element.
 *
 * @package ExtraChillNewsWire
 * @since 0.3.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/post-types.php';

add_filter( 'extrachill_post_meta_parts', 'festival_wire_hide_author_from_meta', 10, 3 );

function festival_wire_hide_author_from_meta( $parts, $post_id, $post_type ) {
	if ( ec_news_wire_is_wire_post_type( $post_type ) ) {
		$author_key = array_search( 'author', $parts, true );
		if ( false !== $author_key ) {
			unset( $parts[ $author_key ] );
		}
	}
	return $parts;
}

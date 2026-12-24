<?php
/**
 * Badge selection for News Wire cards.
 *
 * @package ExtraChillNewsWire
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Choose the few badges that say what a story is about.
 *
 * Festival stories show festival, lead artist and location. Other stories show
 * wire topic and lead artist. A story with none of those shows its first
 * available badge. The story page shows the full set.
 *
 * @param int $post_id Story ID.
 * @return list<array{taxonomy:string,slug:string,name:string,url:string}> At most 3 badges.
 */
function ec_news_wire_card_badges( int $post_id ): array {
	if ( ! function_exists( 'extrachill_collect_taxonomy_badges' ) ) {
		return array();
	}

	// One term per taxonomy. Artists lead with their stored billing order.
	$badges      = extrachill_collect_taxonomy_badges( $post_id, array(), 0, 1 );
	$by_taxonomy = array_column( $badges, null, 'taxonomy' );
	$wanted      = isset( $by_taxonomy['festival'] )
		? array( 'festival', 'artist', 'location' )
		: array( EC_NEWS_WIRE_TOPIC_TAXONOMY, 'artist' );

	$selected = array();
	foreach ( $wanted as $taxonomy ) {
		if ( isset( $by_taxonomy[ $taxonomy ] ) ) {
			$selected[] = $by_taxonomy[ $taxonomy ];
		}
	}

	return $selected ? $selected : array_slice( $badges, 0, 1 );
}

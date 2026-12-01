<?php
/**
 * Extra Chill platform adapters for the generic Link Page feed.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** Register Extra Chill platform feed sources. */
function ec_register_link_page_platform_feed_sources() {
	ec_register_link_page_section_source(
		'shows',
		array(
			'label'      => 'Upcoming Shows',
			'feed_items' => 'ec_link_page_shows_feed_items',
			'order'      => 'upcoming',
		)
	);
	$id = array(
		'type'    => 'integer',
		'minimum' => 1,
	);
	ec_register_link_page_section_source(
		'extra_chill_coverage',
		array(
			'label'         => 'Extra Chill coverage',
			'display_label' => 'Extra Chill',
			'feed_items'    => 'ec_link_page_coverage_feed_items',
			'feed_schema'   => array(
				'author_id'      => $id + array( 'description' => 'Main-site author user ID. Omit to filter by artist only.' ),
				'artist_term_id' => $id + array( 'description' => 'Canonical artist taxonomy term ID. When both filters are omitted, use the owning artist.' ),
			),
		)
	);
}
add_action( 'plugins_loaded', 'ec_register_link_page_platform_feed_sources', 30 );
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'ec_link_page_initial_feed_preset', static fn( $preset, $reference ) => ec_link_page_feed_artist_term( $reference ) ? 'news' : $preset, 10, 2 );
}

/** Use the canonical artist binding, not a mutable display name or slug. */
function ec_link_page_feed_artist_term( $reference ) {
	$owner = ec_parse_link_page_owner_reference( $reference );
	if ( ! is_array( $owner ) || 'post' !== $owner['kind'] || 'artist_profile' !== $owner['subtype'] || ! function_exists( 'ec_get_blog_id' ) || (int) ec_get_blog_id( 'artist' ) !== $owner['blog_id'] || ! function_exists( 'ec_get_artist_identity' ) ) {
		return 0;
	}
	$identity = ec_get_artist_identity( array( 'profile_id' => $owner['object_id'] ) );
	return ! empty( $identity['binding_valid'] ) && 'publish' === ( $identity['status'] ?? '' ) ? (int) $identity['term_id'] : 0;
}

/** Read upcoming shows through the same canonical Events adapter as the managed section. */
function ec_link_page_shows_feed_items( $context, $config, $limit ) {
	$term = ec_link_page_feed_artist_term( $context['owner_reference'] );
	if ( ! $term ) {
		return array();
	}
	$input = array(
		'artist_term_id' => $term,
		'scope'          => 'upcoming',
		'limit'          => $limit,
		'allow_mapping'  => false,
	);
	if ( function_exists( 'extrachill_events_ability_events_by_artist' ) ) {
		$result = extrachill_events_ability_events_by_artist( $input );
	} elseif ( function_exists( 'ec_cross_site_rest_request' ) ) {
		$result = ec_cross_site_rest_request( 'events', 'POST', '/wp-abilities/v1/abilities/extrachill-events/events-by-artist/run', array( 'body' => array( 'input' => $input ) ) );
	} else {
		return array();
	}
	return is_array( $result ) ? array_map(
		static fn( $show ) => array(
			'title'      => $show['title'] ?? '',
			'url'        => $show['permalink'] ?? '',
			'date'       => $show['date_iso'] ?? '',
			'excerpt'    => $show['venue_name'] ?? '',
			'ticket_url' => $show['ticket_url'] ?? '',
		),
		$result['upcoming'] ?? array()
	) : array();
}

/** Read published, non-password-protected coverage from the canonical main site. */
function ec_link_page_coverage_feed_items( $context, $config, $limit ) {
	$blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0;
	$author  = (int) ( $config['author_id'] ?? 0 );
	$term    = (int) ( $config['artist_term_id'] ?? 0 );
	if ( ! $author && ! $term ) {
		$term = ec_link_page_feed_artist_term( $context['owner_reference'] );
	}
	if ( ! $blog_id || ( ! $author && ! $term ) || ! function_exists( 'ec_with_blog' ) ) {
		return array();
	}
	return ec_with_blog(
		$blog_id,
		static function () use ( $author, $term, $limit ) {
			$args = array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => $limit,
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
			);
			if ( $author ) {
				$args['author'] = $author;
			}
			if ( $term ) {
				$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Bounded public coverage query.
					array(
						'taxonomy' => 'artist',
						'field'    => 'term_id',
						'terms'    => array( $term ),
					),
				);
			}
			return array_map(
				static fn( $post ) => array(
					'title' => get_the_title( $post ),
					'url'   => get_permalink( $post ),
					'date'  => get_post_time( DATE_ATOM, true, $post ),
					'image' => (string) get_the_post_thumbnail_url( $post, 'medium' ),
				),
				get_posts( $args )
			);
		}
	);
}

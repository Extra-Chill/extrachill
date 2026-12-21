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
			'label'       => 'Upcoming Shows',
			'icon'        => 'fas fa-ticket',
			'description' => 'Your upcoming shows from the Extra Chill calendar.',
			'feed_items'  => 'ec_link_page_shows_feed_items',
			'connect'     => 'ec_link_page_shows_connect',
			'order'       => 'upcoming',
		)
	);
	ec_register_link_page_section_source(
		'products',
		array(
			'label'         => 'Shop products',
			'display_label' => 'Shop',
			'icon'          => 'fas fa-bag-shopping',
			'description'   => 'Your merch from the Extra Chill shop.',
			'feed_items'    => 'ec_link_page_products_feed_items',
			// Products have no meaningful publish-date order; list the newest first.
			'order'         => 'newest',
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
			'icon'          => 'fas fa-newspaper',
			'description'   => 'Articles from Extra Chill about you or written by you.',
			'feed_items'    => 'ec_link_page_coverage_feed_items',
			'auto_config'   => 'ec_link_page_coverage_auto_config',
			'feed_schema'   => array(
				'author_id'      => $id + array(
					'label'       => 'Author',
					'ui'          => 'auto',
					'description' => 'Main-site author user ID. When omitted on save, resolved from the page owner unless the page belongs to an artist.',
				),
				'artist_term_id' => $id + array(
					'label'       => 'Artist',
					'ui'          => 'auto',
					'description' => 'Canonical artist taxonomy term ID. When both filters are omitted, use the owning artist.',
				),
			),
		)
	);
}
add_action( 'plugins_loaded', 'ec_register_link_page_platform_feed_sources', 30 );
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'ec_link_page_preset_action', 'ec_link_page_platform_preset_action', 10, 3 );
}

/**
 * Point an empty Shows or Shop suggestion at the place that fills it.
 *
 * Artist pages only: Shop opens the seller's shop manager (listing and
 * payouts), Shows opens Manage Artist. URL helpers come from Users, which
 * extrachill_shop_get_shop_manager_url() also delegates to.
 *
 * @param array|null $action    Current action.
 * @param string     $preset    Preset key.
 * @param string     $reference Page owner reference.
 * @return array|null
 */
function ec_link_page_platform_preset_action( $action, $preset, $reference ) {
	if ( null !== $action ) {
		return $action;
	}
	$owner = ec_parse_link_page_owner_reference( $reference );
	// Same seller rule as extrachill_shop_link_page_owner_seller(); the shop
	// plugin is not loaded on the sites where the editor runs.
	if ( ! is_array( $owner ) || 'post' !== $owner['kind'] || 'artist_profile' !== $owner['subtype']
		|| ( function_exists( 'ec_get_blog_id' ) && (int) ec_get_blog_id( 'artist' ) !== $owner['blog_id'] ) ) {
		return null;
	}
	if ( 'shop' === $preset && function_exists( 'ec_get_shop_manager_url' ) ) {
		$url = (string) ec_get_shop_manager_url(
			array(
				'type' => 'artist',
				'id'   => (int) $owner['object_id'],
			)
		);
		return '' === $url ? null : array(
			'url'   => $url,
			'label' => 'List your first item',
		);
	}
	if ( 'shows' === $preset && function_exists( 'ec_get_artist_manage_url' ) ) {
		$url = (string) ec_get_artist_manage_url();
		return '' === $url ? null : array(
			'url'   => $url,
			'label' => 'Add a show',
		);
	}
	return null;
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

/**
 * Resolve omitted `ui: auto` coverage fields from the page owner at save time.
 *
 * Artist-owned pages keep both filters omitted so rendering follows the
 * canonical artist binding. Other post owners resolve `author_id` to the
 * owner post's author (users are network-wide), filterable through
 * `ec_link_page_owner_author_id`.
 *
 * @param array $context Save context with `owner_reference`.
 * @param array $source  Source configuration being saved.
 * @return array<string, int>
 */
function ec_link_page_coverage_auto_config( $context, $source ) {
	if ( ! empty( $source['author_id'] ) || ! empty( $source['artist_term_id'] ) ) {
		return array();
	}
	$reference = (string) ( $context['owner_reference'] ?? '' );
	if ( '' === $reference || ec_link_page_feed_artist_term( $reference ) ) {
		return array();
	}
	$author = ec_link_page_owner_author_id( $reference );
	return $author ? array( 'author_id' => $author ) : array();
}

/** Return the user who authored a post owner, or 0. */
function ec_link_page_owner_author_id( $reference ) {
	$owner  = ec_parse_link_page_owner_reference( $reference );
	$author = 0;
	if ( is_array( $owner ) && 'post' === $owner['kind'] ) {
		if ( get_current_blog_id() === $owner['blog_id'] ) {
			$author = (int) get_post_field( 'post_author', $owner['object_id'] );
		} else {
			$post   = get_blog_post( $owner['blog_id'], $owner['object_id'] );
			$author = $post ? (int) $post->post_author : 0;
		}
	}
	/**
	 * Filter the main-site author resolved for a Link Page owner.
	 *
	 * @param int    $author    Resolved user ID, or 0.
	 * @param string $reference Owner reference.
	 */
	return max( 0, (int) apply_filters( 'ec_link_page_owner_author_id', $author, $reference ) );
}

/**
 * Link an artist owner to their Events calendar when Upcoming Shows is added.
 *
 * Rendering reads shows through the read-only owner adapter, which never
 * creates the canonical artist ↔ Events artist mapping. The artist profile's
 * shows section creates it lazily on its first view, so a Link Page could
 * stay empty until someone opened the profile. Adding the section is the
 * owner's explicit, authorized save, so it asks the Events-owned
 * `events-by-artist` adapter (which owns the mapping rules) to resolve the
 * artist once. Failure never blocks the save: the section simply stays empty
 * until Events can resolve the artist.
 *
 * @param array $source  Source being saved.
 * @param array $context Save context with `owner_reference`.
 * @return array The unchanged source.
 */
function ec_link_page_shows_connect( $source, $context ) {
	$artist_term_id = ec_link_page_feed_artist_term( (string) ( $context['owner_reference'] ?? '' ) );
	if ( $artist_term_id > 0 && function_exists( 'ec_cross_site_rest_request' ) ) {
		ec_cross_site_rest_request(
			'events',
			'POST',
			'/wp-abilities/v1/abilities/extrachill-events/events-by-artist/run',
			array(
				'body' => array(
					'input' => array(
						'artist_term_id' => $artist_term_id,
						'scope'          => 'upcoming',
						'limit'          => 1,
					),
				),
			)
		);
	}
	return $source;
}

/** Read upcoming shows for the page owner through the Events adapter. */
function ec_link_page_shows_feed_items( $context, $config, $limit ) {
	$input = array(
		'owner_reference' => (string) ( $context['owner_reference'] ?? '' ),
		'limit'           => $limit,
	);
	if ( function_exists( 'extrachill_events_ability_upcoming_shows_for_owner' ) ) {
		$result = extrachill_events_ability_upcoming_shows_for_owner( $input );
	} elseif ( function_exists( 'ec_cross_site_rest_request' ) ) {
		$result = ec_cross_site_rest_request( 'events', 'GET', '/wp-abilities/v1/abilities/extrachill-events/upcoming-shows-for-owner/run', array( 'query' => array( 'input' => $input ) ) );
	} else {
		return array();
	}
	if ( ! is_array( $result ) ) {
		return array();
	}
	$owner_type = (string) ( $result['owner_type'] ?? '' );
	return array_map(
		static function ( $show ) use ( $owner_type ) {
			$show = is_array( $show ) ? $show : array();
			// Events owns the offer copy ("Buy tickets — USD 30.00", "Sold out",
			// "Cancelled"); an open offer links to the show's checkout.
			$offer = is_array( $show['ticket_offer'] ?? null ) ? $show['ticket_offer'] : array();
			$item  = array(
				'title'   => $show['title'] ?? '',
				'url'     => $show['permalink'] ?? '',
				'date'    => $show['date_iso'] ?? '',
				'excerpt' => ec_link_page_show_subtitle( $show, $owner_type ),
			);
			if ( is_string( $offer['label'] ?? null ) && '' !== $offer['label'] ) {
				$item['status'] = $offer['label'];
				$item['url']    = is_string( $offer['url'] ?? null ) && '' !== $offer['url'] ? $offer['url'] : $item['url'];
			}
			return $item;
		},
		$result['upcoming'] ?? array()
	);
}

/**
 * Subtitle for one show row; the date is already shown beside it.
 *
 * Venue pages would repeat the owner as the venue name, so they show the
 * start time and lineup instead. Artist and promoter pages show the venue.
 *
 * @param array  $show       Show from `extrachill-events/upcoming-shows-for-owner`.
 * @param string $owner_type `artist`, `venue` or `promoter`.
 * @return string
 */
function ec_link_page_show_subtitle( array $show, $owner_type ) {
	if ( 'venue' !== $owner_type ) {
		return ! empty( $show['venue_name'] ) ? (string) $show['venue_name'] : (string) ( $show['date_display'] ?? '' );
	}
	$title   = strtolower( trim( (string) ( $show['title'] ?? '' ) ) );
	$artists = array_filter(
		array_map( 'strval', is_array( $show['artist_names'] ?? null ) ? $show['artist_names'] : array() ),
		// A title that is just the artist name says it already.
		static fn( $name ) => '' !== trim( $name ) && strtolower( trim( $name ) ) !== $title
	);
	$parts = array_filter( array( trim( (string) ( $show['time_display'] ?? '' ) ), implode( ', ', $artists ) ), static fn( $part ) => '' !== $part );
	return implode( ' · ', $parts );
}

/**
 * Read the owner's purchasable products through the shop's canonical adapter.
 *
 * The shop is loaded only on its own site, so other sites read through the
 * `extrachill-shop/link-page-products` ability. The seller always comes from
 * the page owner, never from the section config.
 *
 * @param array $context Feed context with `owner_reference`.
 * @param array $config  Source config (unused: the seller is the owner).
 * @param int   $limit   Maximum items.
 * @return array<int,array>
 */
function ec_link_page_products_feed_items( $context, $config, $limit ) {
	unset( $config );
	$reference = (string) ( $context['owner_reference'] ?? '' );
	if ( '' === $reference ) {
		return array();
	}
	if ( function_exists( 'extrachill_shop_link_page_products_feed_items' ) ) {
		$items = extrachill_shop_link_page_products_feed_items( $context, array(), $limit );
	} elseif ( function_exists( 'ec_cross_site_rest_request' ) ) {
		$result = ec_cross_site_rest_request(
			'shop',
			'GET',
			'/wp-abilities/v1/abilities/extrachill-shop/link-page-products/run',
			array(
				'query' => array(
					'input' => array(
						'owner_reference' => $reference,
						'limit'           => max( 1, min( 25, (int) $limit ) ),
					),
				),
			)
		);
		$items  = is_array( $result ) ? ( $result['items'] ?? array() ) : array();
	} else {
		return array();
	}
	return is_array( $items ) ? array_values( array_filter( $items, 'is_array' ) ) : array();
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

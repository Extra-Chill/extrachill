<?php
/**
 * Feed section configuration and read-only platform source projection.
 *
 * @package ExtraChillLinkPages
 */

defined( 'ABSPATH' ) || exit;

/** Source descriptors shared by the editor and ability schema. */
function ec_link_page_feed_sources() {
	return array_values( array_filter( ec_link_page_section_source_registry()->snapshot(), static fn( $source ) => is_callable( $source['feed_items'] ?? null ) ) );
}

/**
 * Feed sources an owner can turn on with one switch.
 *
 * A source qualifies when it asks the owner for nothing: every required field
 * is resolved by the platform (`ui: auto` or `hidden`), so its items come from
 * the page owner alone (shows, shop products, coverage). Sources that need
 * typed input, such as `rss`, stay in the Layout builder.
 *
 * @return array[] Registry descriptors.
 */
function ec_link_page_toggle_sources() {
	return array_values(
		array_filter(
			ec_link_page_feed_sources(),
			static function ( $source ) {
				foreach ( (array) ( $source['feed_schema'] ?? array() ) as $field ) {
					if ( ! empty( $field['required'] ) && empty( $field['ui'] ) ) {
						return false;
					}
				}
				return true;
			}
		)
	);
}

/**
 * Whether a save changes only feed sections that read one-switch sources.
 *
 * Every feed section the save adds, removes or changes must read only
 * ec_link_page_toggle_sources(), before and after. Unchanged feed sections
 * (including an RSS feed made in the Layout builder) are ignored.
 *
 * @param mixed $stored   Stored `_link_page_links`.
 * @param mixed $incoming Incoming sections.
 * @return bool
 */
function ec_link_page_feed_change_is_toggle_only( $stored, $incoming ) {
	if ( ! is_array( $incoming ) ) {
		return false;
	}
	$toggles   = array_column( ec_link_page_toggle_sources(), 'id' );
	$free      = static function ( $section ) use ( $toggles ) {
		foreach ( (array) ( $section['source_config']['sources'] ?? array() ) as $source ) {
			if ( ! is_array( $source ) || ! in_array( (string) ( $source['type'] ?? '' ), $toggles, true ) ) {
				return false;
			}
		}
		return true;
	};
	$shape     = static fn( $section ) => array(
		(string) ( $section['section_title'] ?? '' ),
		$section['source_config'] ?? null,
	);
	$before    = array();
	$after     = array();
	$stored_id = array();
	foreach ( ec_link_page_existing_sections( $stored ) as $section ) {
		if ( is_array( $section ) && 'feed' === ( $section['type'] ?? '' ) ) {
			$before[ (string) ( $section['id'] ?? '' ) ] = $section;
		}
		if ( is_array( $section ) ) {
			$stored_id[ (string) ( $section['id'] ?? '' ) ] = 'feed' === ( $section['type'] ?? '' );
		}
	}
	foreach ( $incoming as $section ) {
		if ( ! is_array( $section ) ) {
			continue;
		}
		$id      = (string) ( $section['id'] ?? '' );
		$is_feed = 'feed' === ( $section['type'] ?? '' );
		if ( ! empty( $stored_id[ $id ] ) && ! $is_feed ) {
			return false; // A feed turned into a manual section is layout authoring.
		}
		if ( $is_feed ) {
			$after[ $id ] = $section;
		}
	}
	foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $id ) {
		$old = $before[ $id ] ?? null;
		$new = $after[ $id ] ?? null;
		if ( $old && $new && $shape( $old ) === $shape( $new ) ) {
			continue;
		}
		if ( ( $old && ! $free( $old ) ) || ( $new && ! $free( $new ) ) ) {
			return false;
		}
	}
	return true;
}

/** Register the external source; it reads only items stored by background ingestion. */
function ec_register_link_page_feed_sources() {
	ec_register_link_page_section_source(
		'rss',
		array(
			'label'       => 'RSS / Atom',
			'icon'        => 'fas fa-rss',
			'description' => 'Posts from any blog, newsletter or podcast. Paste the site address and its feed is found for you.',
			'feed_items'  => 'ec_link_page_rss_feed_items',
			'connect'     => 'ec_connect_link_page_rss_source',
			'status'      => 'ec_link_page_rss_source_status',
			'feed_schema' => array(
				'url'      => array(
					'type'        => 'string',
					'format'      => 'uri',
					'label'       => 'Website or feed URL',
					'description' => 'Absolute HTTP(S) site or RSS/Atom URL. A site address is replaced by the feed it advertises when saved. Polled hourly in the background; never fetched while a page renders.',
					'required'    => true,
				),
				'label'    => array(
					'type'        => 'string',
					'label'       => 'Source label',
					'description' => 'Optional source label shown when items span sources. Defaults to the feed host without www.',
					'maxLength'   => 100,
				),
				'site_url' => array(
					'type'        => 'string',
					'format'      => 'uri',
					'ui'          => 'hidden',
					'description' => 'Site address the feed URL was discovered from. Set when the feed section is saved.',
				),
			),
		)
	);
}
add_action( 'plugins_loaded', 'ec_register_link_page_feed_sources', 30 );

/** Validate the nested feed config at the persistence boundary. */
function ec_sanitize_link_page_feed_config( $config ) {
	$schema = ec_link_page_feed_config_schema();
	$valid  = rest_validate_value_from_schema( $config, $schema, 'source_config' );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$config = rest_sanitize_value_from_schema( $config, $schema, 'source_config' );
	if ( is_wp_error( $config ) ) {
		return $config;
	}
	$config += array(
		'limit'   => 10,
		'sources' => array(),
	);
	foreach ( $config['sources'] as &$source ) {
		foreach ( array( 'url', 'site_url' ) as $url_field ) {
			if ( isset( $source[ $url_field ] ) ) {
				$source[ $url_field ] = ec_link_page_thumbnail_url( $source[ $url_field ] );
				if ( ! $source[ $url_field ] || ! wp_parse_url( $source[ $url_field ], PHP_URL_HOST ) ) {
					return new WP_Error( 'invalid_link_page_feed_url', 'The feed URL must be an absolute HTTP(S) URL.', array( 'status' => 400 ) );
				}
			}
		}
	}
	unset( $source );
	$order = ec_link_page_feed_order( $config['sources'] );
	return is_wp_error( $order ) ? $order : $config;
}

/** Return a feed source's declared item order: `upcoming` or `newest`. Unknown sources default to `newest`. */
function ec_link_page_feed_source_order( $type ) {
	$descriptor = ec_link_page_section_source_registry()->get( $type );
	return 'upcoming' === ( $descriptor['order'] ?? 'newest' ) ? 'upcoming' : 'newest';
}

/** Resolve one feed section's order; a section cannot mix upcoming and newest-first sources. */
function ec_link_page_feed_order( $sources ) {
	$orders = array();
	foreach ( is_array( $sources ) ? $sources : array() as $source ) {
		$orders[ ec_link_page_feed_source_order( is_array( $source ) ? ( $source['type'] ?? '' ) : '' ) ] = true;
	}
	if ( count( $orders ) > 1 ) {
		return new WP_Error( 'mixed_link_page_feed_order', 'A feed section cannot mix upcoming sources (such as shows, listed soonest first) with newest-first sources. Put them in separate sections.', array( 'status' => 400 ) );
	}
	return $orders ? (string) key( $orders ) : 'newest';
}

/**
 * Merge only valid dated public items, with deterministic order for equal dates.
 *
 * Groups from `upcoming` sources sort soonest first and drop items dated before
 * today; `newest` groups sort newest first. A legacy section that still mixes
 * both lists its upcoming items first instead of interleaving them.
 */
function ec_merge_link_page_feed_items( array $groups, $limit = 10, $today = null ) {
	if ( ! is_string( $today ) ) {
		$today = function_exists( 'current_datetime' ) ? current_datetime()->format( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	}
	$items = array();
	foreach ( $groups as $source_index => $group ) {
		$order = 'upcoming' === ( $group['order'] ?? 'newest' ) ? 'upcoming' : 'newest';
		foreach ( $group['items'] as $item ) {
			$date = strtotime( $item['date'] ?? '' );
			$url  = ec_link_page_thumbnail_url( $item['url'] ?? '' );
			if ( false === $date || ! $url || empty( $item['title'] ) ) {
				continue;
			}
			// The item's own calendar day, in the offset it was published with.
			$day = date_create( (string) $item['date'] );
			$day = $day ? $day->format( 'Y-m-d' ) : gmdate( 'Y-m-d', $date );
			if ( 'upcoming' === $order && $day < $today ) {
				continue;
			}
			$items[] = array(
				'title'             => $item['title'],
				'url'               => $url,
				'date'              => $date,
				'day'               => $day,
				'image'             => ec_link_page_thumbnail_url( $item['image'] ?? '' ),
				'excerpt'           => $item['excerpt'] ?? '',
				// Optional formatted price (shown in place of the date) and stock flag.
				'price'             => is_scalar( $item['price'] ?? null ) ? (string) $item['price'] : '',
				'regular_price'     => is_scalar( $item['regular_price'] ?? null ) ? (string) $item['regular_price'] : '',
				'in_stock'          => ! isset( $item['in_stock'] ) || (bool) $item['in_stock'],
				'presale_ships_by'  => is_string( $item['presale_ships_by'] ?? null ) ? $item['presale_ships_by'] : '',
				'presale_remaining' => max( 0, (int) ( $item['presale_remaining'] ?? 0 ) ),
				// Optional short status line, such as a show's ticket offer.
				'status'            => is_string( $item['status'] ?? null ) ? $item['status'] : '',
				'order'             => $order,
				'source'            => $group['label'],
				'source_index'      => $source_index,
			);
		}
	}
	usort(
		$items,
		static function ( $left, $right ) {
			if ( $left['order'] !== $right['order'] ) {
				return 'upcoming' === $left['order'] ? -1 : 1;
			}
			return 'upcoming' === $left['order'] ? $left['date'] <=> $right['date'] : $right['date'] <=> $left['date'];
		}
	);
	return array_slice( $items, 0, max( 1, min( 25, (int) $limit ) ) );
}

/** Resolve visible feed sections only. RSS reads stored items; there is no render-time network path. */
function ec_render_link_page_feed( $section, $link_page_id ) {
	$config    = $section['source_config'] ?? array();
	$limit     = max( 1, min( 25, (int) ( $config['limit'] ?? 10 ) ) );
	$owner     = ec_get_link_page_owner( $link_page_id );
	$reference = is_array( $owner ) ? $owner['reference'] : '';
	$groups    = array();
	foreach ( $config['sources'] ?? array() as $source ) {
		$descriptor = ec_link_page_section_source_registry()->get( $source['type'] );
		if ( ! is_callable( $descriptor['feed_items'] ?? null ) ) {
			continue;
		}
		$context = array(
			'owner_reference' => $reference,
			'link_page_id'    => (int) $link_page_id,
		);
		$items   = ec_invoke_link_page_section_source_callback( $descriptor['feed_items'], array( $context, $source, $limit ) );
		if ( is_array( $items ) ) {
			$groups[] = array(
				'items' => $items,
				'order' => ec_link_page_feed_source_order( $source['type'] ),
				'label' => 'rss' === $source['type'] ? ec_link_page_rss_source_label( $link_page_id, $source ) : ( $descriptor['display_label'] ?? $descriptor['label'] ),
			);
		}
	}
	$items = ec_merge_link_page_feed_items( $groups, $limit );
	if ( ! $items ) {
		return '';
	}
	$show_sources = count( array_unique( array_column( $items, 'source_index' ) ) ) > 1;
	ob_start();
	require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/components/feed.php';
	return ob_get_clean();
}

/**
 * Count the items one configured source would show, capped at `$limit`.
 *
 * Calls the source's `feed_items` callback (RSS reads stored items only;
 * nothing is fetched). Results are remembered for the request, so the tab
 * bar, route and editor checks share one read per source.
 *
 * @param int    $link_page_id    Link Page ID.
 * @param string $owner_reference Page owner reference.
 * @param mixed  $source          Configured source.
 * @param int    $limit           Maximum items to ask for.
 * @return int
 */
function ec_link_page_feed_source_item_count( $link_page_id, $owner_reference, $source, $limit = 1 ) {
	$descriptor = is_array( $source ) ? ec_link_page_section_source_registry()->get( (string) ( $source['type'] ?? '' ) ) : null;
	if ( ! is_callable( $descriptor['feed_items'] ?? null ) ) {
		return 0;
	}
	$limit = max( 1, min( 25, (int) $limit ) );
	$key   = (int) $link_page_id . '|' . $owner_reference . '|' . wp_json_encode( $source );
	$memo  = $GLOBALS['ec_link_page_feed_item_counts'][ $key ] ?? null;
	// A smaller earlier read still answers when it was not full.
	if ( is_array( $memo ) && ( $memo['limit'] >= $limit || $memo['count'] < $memo['limit'] ) ) {
		return min( $memo['count'], $limit );
	}
	$context = array(
		'owner_reference' => (string) $owner_reference,
		'link_page_id'    => (int) $link_page_id,
	);
	$items   = ec_invoke_link_page_section_source_callback( $descriptor['feed_items'], array( $context, $source, $limit ) );
	$count   = is_array( $items ) ? min( $limit, count( array_filter( $items, 'is_array' ) ) ) : 0;
	$GLOBALS['ec_link_page_feed_item_counts'][ $key ] = array(
		'count' => $count,
		'limit' => $limit,
	);
	return $count;
}
